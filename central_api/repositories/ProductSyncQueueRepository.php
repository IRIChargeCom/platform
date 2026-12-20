<?php
// repositories/ProductSyncQueueRepository.php
require_once __DIR__ . '/../includes/sync_dry_run.php';

class ProductSyncQueueRepository {
    private $conn;

    public function __construct(PDO $db) {
        $this->conn = $db;
    }

    public function enqueueProduct(string $sku, string $status, string $payload): bool {
        if (is_external_sync_dry_run()) {
            $decoded = json_decode($payload, true);
            log_external_sync_dry_run(
                'berelian',
                $status,
                $sku,
                is_array($decoded) ? $decoded : ['raw_payload' => $payload]
            );
            return true;
        }
        try {
            $query = "INSERT INTO product_sync_queue (sku, payload, status, created_at, updated_at) VALUES (:sku, :payload, :status, NOW(), NOW())";
            $stmt = $this->conn->prepare($query);
            $params = [
                ':sku' => $sku,
                ':payload' => $payload,
                ':status' => $status
            ];
            return $stmt->execute($params);
        } catch (Exception $e) {
            error_log("ERROR in enqueueProduct: " . $e->getMessage());
            throw $e;
        }
    }

    public function enqueueOrUpdateProduct(string $sku, array $payload, string $status): bool {
        if (is_external_sync_dry_run()) {
            log_external_sync_dry_run('berelian', $status, $sku, $payload);
            return true;
        }
        try {
            $stmt = $this->conn->prepare(
                "SELECT id FROM product_sync_queue
                 WHERE sku = :sku
                   AND COALESCE(
                       JSON_UNQUOTE(JSON_EXTRACT(
                           CASE WHEN JSON_VALID(payload) THEN payload ELSE '{}' END,
                           '$.task_type'
                       )),
                       ''
                   ) <> 'PENDING_ORDER_PROFORMA'
                 ORDER BY id DESC
                 LIMIT 1 FOR UPDATE"
            );
            $stmt->execute([':sku' => $sku]);
            $existing_id = $stmt->fetchColumn();

            $jsonPayload = json_encode($payload);

            if ($existing_id) {
                $update_query = "UPDATE product_sync_queue SET payload = ?, status = ?, updated_at = NOW(), attempts = 0, last_error = NULL WHERE id = ?";
                $update_stmt = $this->conn->prepare($update_query);
                $params = [$jsonPayload, $status, $existing_id];
                $result = $update_stmt->execute($params);
            } else {
                $insert_query = "INSERT INTO product_sync_queue (sku, payload, status, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())";
                $insert_stmt = $this->conn->prepare($insert_query);
                $params = [$sku, $jsonPayload, $status];
                $result = $insert_stmt->execute($params);
            }
            return $result;
        } catch (Exception $e) {
            error_log("ERROR in enqueueOrUpdateProduct: " . $e->getMessage());
            throw $e;
        }
    }

    public function getPendingOrFailedItems(int $limit = 10): array {
        $query = "SELECT id, sku, payload, attempts FROM product_sync_queue WHERE status IN ('PENDING', 'FAILED', 'PENDING_STOCK_ADJUSTMENT') ORDER BY attempts ASC, created_at ASC LIMIT :limit";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function updateItemStatus(int $id, string $status, ?string $errorMessage = null): bool {
        $query = "UPDATE product_sync_queue SET status = :status, updated_at = CURRENT_TIMESTAMP";
        $params = [':status' => $status, ':id' => $id];
        if ($status === 'FAILED') {
            $query .= ", attempts = attempts + 1, last_error = :last_error";
            $params[':last_error'] = $errorMessage;
        }
        $query .= " WHERE id = :id";
        $stmt = $this->conn->prepare($query);
        return $stmt->execute($params);
    }

    public function deleteItem(int $id): bool {
        $query = "DELETE FROM product_sync_queue WHERE id = :id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':id', $id, PDO::PARAM_INT);
        return $stmt->execute();
    }

    public function deleteItemBySku(string $sku): bool {
        $query = "DELETE FROM product_sync_queue 
                  WHERE sku = :sku 
                    AND status NOT IN ('PENDING_RETAIL_PURCHASE', 'PENDING_ORDER_PROFORMA')";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':sku', $sku);
        return $stmt->execute();
    }

    public function findById(int $id) {
        $query = "SELECT id, sku, payload, status as task_type FROM product_sync_queue WHERE id = :id LIMIT 1";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function findBySku(string $sku) {
        $query = "SELECT * FROM product_sync_queue WHERE sku = :sku LIMIT 1";
        $stmt = $this->conn->prepare($query);
        $stmt->execute([':sku' => $sku]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function getAndMarkPendingItems(int $limit = 10, string $markStatus = 'SYNCING', bool $includeOrderProforma = false): array {
        // The transaction is managed by the calling Service.
        // Only the local-agent pull endpoint opts into order-proforma work. The legacy
        // cron processor must not claim these tasks by SKU or retry them as stock adjustments.
        try {
            $extraOrderStatus = $includeOrderProforma ? ", 'PENDING_ORDER_PROFORMA'" : "";
            $excludeOrderProforma = $includeOrderProforma ? "" :
                " AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(CASE WHEN JSON_VALID(payload) THEN payload ELSE '{}' END, '$.task_type')), '') <> 'PENDING_ORDER_PROFORMA'";

            // Explicitly list statuses to avoid picking up 'WOOCOMMERCE_SYNC' or other queues.
            $query = "SELECT id, sku, payload, status, attempts FROM product_sync_queue
                      WHERE (
                          status IN ('PENDING_CREATE', 'PENDING_UPDATE', 'PENDING_STOCK_ADJUSTMENT', 'PENDING_RETAIL_PURCHASE'$extraOrderStatus, 'FAILED')
                          OR (
                              status = 'SYNCING'
                              AND updated_at < NOW() - INTERVAL 30 MINUTE
                          )
                      )$excludeOrderProforma
                      ORDER BY
                        CASE
                            WHEN status = 'PENDING_ORDER_PROFORMA' THEN 0
                            WHEN status IN ('PENDING_CREATE', 'PENDING_UPDATE') THEN 1
                            WHEN status = 'PENDING_STOCK_ADJUSTMENT' THEN 2
                            WHEN status = 'PENDING_RETAIL_PURCHASE' THEN 3
                            ELSE 4
                        END ASC,
                        attempts ASC, 
                        created_at ASC 
                      LIMIT :limit FOR UPDATE";
                      
            $stmt = $this->conn->prepare($query);
            $stmt->bindParam(':limit', $limit, PDO::PARAM_INT);
            $stmt->execute();
            $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if (empty($items)) {
                return [];
            }

            foreach ($items as $key => $item) {
                $items[$key]['original_status'] = $item['status'];
            }

            $ids = array_column($items, 'id');
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $updateQuery = "UPDATE product_sync_queue SET status = ?, updated_at = CURRENT_TIMESTAMP WHERE id IN ($placeholders)";
            $updateStmt = $this->conn->prepare($updateQuery);
            $updateStmt->bindValue(1, $markStatus, PDO::PARAM_STR);
            foreach ($ids as $index => $id) {
                $updateStmt->bindValue(($index + 2), $id, PDO::PARAM_INT);
            }
            $updateStmt->execute();

            return $items;
        } catch (Exception $e) {
            error_log("Error in getAndMarkPendingItems: " . $e->getMessage());
            throw $e;
        }
    }
}
?>