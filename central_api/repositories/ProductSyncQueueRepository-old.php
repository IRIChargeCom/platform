<?php
// repositories/ProductSyncQueueRepository.php

class ProductSyncQueueRepository {
    private PDO $conn;

    public function __construct($db) {
        $this->conn = $db;
    }

    /**
     * Inserts a new product into the sync queue or updates it if it already exists.
     * This is used to queue products for creation (PENDING_CREATE) or update (PENDING_UPDATE).
     * @param string $sku The product's SKU, which is the unique key.
     * @param array $payload The full product data.
     * @param string $status The desired status (e.g., 'PENDING_CREATE', 'PENDING_UPDATE').
     * @return bool True on success, false on failure.
     */
    public function enqueueOrUpdateProduct(string $sku, array $payload, string $status): bool {
        try {
            // Check if a record with the SKU already exists
            $stmt = $this->conn->prepare("SELECT id FROM product_sync_queue WHERE sku = :sku FOR UPDATE");
            $stmt->execute([':sku' => $sku]);
            $existing_id = $stmt->fetchColumn();

            $jsonPayload = json_encode($payload);

            if ($existing_id) {
                // --- UPDATE existing record ---
                $update_query = "UPDATE product_sync_queue SET 
                                 payload = ?, 
                                 status = ?, 
                                 updated_at = NOW(), 
                                 attempts = 0, 
                                 last_error = NULL 
                               WHERE id = ?";
                $update_stmt = $this->conn->prepare($update_query);
                $params = [
                    $jsonPayload,
                    $status,
                    $existing_id
                ];
                error_log("DEBUG: Updating queue item #{$existing_id} with status: {$status}");
                $result = $update_stmt->execute($params);

            } else {
                // --- INSERT new record ---
                $insert_query = "INSERT INTO product_sync_queue (sku, payload, status, created_at, updated_at) 
                                 VALUES (?, ?, ?, NOW(), NOW())";
                $insert_stmt = $this->conn->prepare($insert_query);
                $params = [
                    $sku,
                    $jsonPayload,
                    $status
                ];
                error_log("DEBUG: Inserting new queue item for SKU {$sku} with status: {$status}");
                $result = $insert_stmt->execute($params);
            }

            error_log("DEBUG: enqueueOrUpdateProduct - Execute Result: " . ($result ? 'true' : 'false'));
            return $result;

        } catch (Exception $e) {
            error_log("ERROR in enqueueOrUpdateProduct: " . $e->getMessage());
            throw $e;
        }
    }

    /**
     * آیتم‌های صف را برای ارسال واکشی می‌کند.
     * @param int $limit حداکثر تعداد آیتم برای واکشی.
     * @return array لیستی از آیتم‌های صف.
     */
    public function getPendingOrFailedItems(int $limit = 10): array {
        $query = "SELECT id, sku, payload, attempts FROM product_sync_queue WHERE status IN ('PENDING', 'FAILED', 'PENDING_STOCK_ADJUSTMENT') ORDER BY attempts ASC, created_at ASC LIMIT :limit";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * وضعیت یک آیتم در صف را به‌روزرسانی می‌کند.
     * @param int $id شناسه آیتم صف.
     * @param string $status وضعیت جدید (SENT, FAILED).
     * @param string|null $errorMessage پیام خطا در صورت وجود.
     * @return bool
     */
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

    /**
     * یک آیتم را از صف حذف می‌کند.
     * @param int $id شناسه آیتم صف.
     * @return bool
     */
    public function deleteItem(int $id): bool {
        $query = "DELETE FROM product_sync_queue WHERE id = :id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':id', $id, PDO::PARAM_INT);
        return $stmt->execute();
    }

    public function findBySku(string $sku)
    {
        $query = "SELECT * FROM product_sync_queue WHERE sku = :sku LIMIT 1";
        $stmt = $this->conn->prepare($query);
        $stmt->execute([':sku' => $sku]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /**
     * یک آیتم را از صف بر اساس SKU حذف می‌کند.
     * @param string $sku SKU محصول.
     * @return bool
     */
    public function deleteItemBySku(string $sku): bool {
        $query = "DELETE FROM product_sync_queue WHERE sku = :sku";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':sku', $sku);
        return $stmt->execute();
    }

    /**
     * Finds a queue item by its SKU.
     * @param string $sku
     * @return array|false
     */
    public function findBySku(string $sku)
    {
        $query = "SELECT * FROM product_sync_queue WHERE sku = :sku LIMIT 1";
        $stmt = $this->conn->prepare($query);
        $stmt->execute([':sku' => $sku]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /**
     * Fetches pending or failed queue items and immediately marks them as SYNCING.
     * This is used for local API pull mechanism to prevent duplicate processing.
     * @param int $limit Maximum number of items to fetch.
     * @param string $markStatus The status to mark items as (e.g., 'SYNCING').
     * @return array List of queue items.
     */
    public function getAndMarkPendingItems(int $limit = 10, string $markStatus = 'SYNCING'): array {
        // The transaction is now managed by the calling Service.
        try {
            $query = "SELECT id, sku, payload, status, attempts FROM product_sync_queue 
                      WHERE (status LIKE 'PENDING%' OR status = 'FAILED' OR status IS NULL OR status = '')
                      OR (status = 'SYNCING' AND updated_at < NOW() - INTERVAL 30 MINUTE) 
                      ORDER BY attempts ASC, created_at ASC LIMIT :limit FOR UPDATE";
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
            // Error is re-thrown to be caught by the service layer, which will handle the rollback.
            error_log("Error in getAndMarkPendingItems: " . $e->getMessage());
            throw $e;
        }
    }
}
?>
