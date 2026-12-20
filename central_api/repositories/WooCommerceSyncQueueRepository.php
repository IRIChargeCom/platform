<?php
// repositories/WooCommerceSyncQueueRepository.php
require_once __DIR__ . '/../includes/sync_dry_run.php';

class WooCommerceSyncQueueRepository {
    private PDO $conn;

    public function __construct($db) {
        $this->conn = $db;
    }

    /**
     * Adds a new item to the WooCommerce sync queue.
     * @param string $sku SKU of the product.
     * @param array $payload Full product data as an array.
     * @return bool
     */
    public function enqueueProduct(string $sku, array $payload): bool {
        if (is_external_sync_dry_run()) {
            log_external_sync_dry_run('woocommerce', 'ENQUEUE_PRODUCT', $sku, $payload);
            return true;
        }
        // To prevent duplicates, first check if a PENDING item with this SKU already exists.
        $checkQuery = "SELECT id FROM woocommerce_sync_queue WHERE sku = :sku AND status = 'PENDING'";
        $checkStmt = $this->conn->prepare($checkQuery);
        $checkStmt->bindParam(':sku', $sku);
        $checkStmt->execute();
        if ($checkStmt->fetch()) {
            // An item with this SKU is already pending, do nothing.
            return true;
        }

        $query = "INSERT INTO woocommerce_sync_queue (sku, payload, status) VALUES (:sku, :payload, 'PENDING')
                  ON DUPLICATE KEY UPDATE payload = VALUES(payload), status = 'PENDING', attempts = 0, last_error = NULL, updated_at = CURRENT_TIMESTAMP";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':sku', $sku);
        $jsonPayload = json_encode($payload);
        $stmt->bindParam(':payload', $jsonPayload);
        return $stmt->execute();
    }

    /**
     * Enqueues a DELETE task for a WooCommerce product.
     * @param string $sku
     * @param int $wooId
     * @return bool
     */
    public function enqueueDelete(string $sku, int $wooId): bool {
        if (is_external_sync_dry_run()) {
            log_external_sync_dry_run('woocommerce', 'ENQUEUE_DELETE', $sku, ['action' => 'DELETE', 'woo_id' => $wooId]);
            return true;
        }
        $payload = json_encode(['action' => 'DELETE', 'woo_id' => $wooId]);
        $query = "INSERT INTO woocommerce_sync_queue (sku, payload, status) VALUES (:sku, :payload, 'PENDING')
                  ON DUPLICATE KEY UPDATE payload = VALUES(payload), status = 'PENDING', attempts = 0, last_error = NULL, updated_at = CURRENT_TIMESTAMP";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':sku', $sku);
        $stmt->bindParam(':payload', $payload);
        return $stmt->execute();
    }

    /**
     * Fetches queue items for sending to WooCommerce.
     * @param int $limit Maximum number of items to fetch.
     * @return array List of queue items.
     */
    public function getPendingOrFailedItems(int $limit = 10): array {
        $query = "SELECT id, sku, payload, attempts FROM woocommerce_sync_queue WHERE status IN ('PENDING', 'FAILED') ORDER BY attempts ASC, created_at ASC LIMIT :limit";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Updates the status of an item in the queue.
     * @param int $id Queue item ID.
     * @param string $status New status (SENT, FAILED).
     * @param string|null $errorMessage Error message if any.
     * @return bool
     */
    public function updateItemStatus(int $id, string $status, ?string $errorMessage = null): bool {
        $query = "UPDATE woocommerce_sync_queue SET status = :status, updated_at = CURRENT_TIMESTAMP";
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
     * Deletes an item from the queue by its ID.
     * @param int $id Queue item ID.
     * @return bool
     */
    public function deleteItem(int $id): bool {
        $query = "DELETE FROM woocommerce_sync_queue WHERE id = :id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':id', $id, PDO::PARAM_INT);
        return $stmt->execute();
    }

    public function updateItemWithWooCommerceId(int $id, int $wooProductId): bool {
        $query = "UPDATE woocommerce_sync_queue SET status = 'SYNCED', woocommerce_product_id = :woo_product_id, updated_at = CURRENT_TIMESTAMP, attempts = 0, last_error = NULL WHERE id = :id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':woo_product_id', $wooProductId, PDO::PARAM_INT);
        $stmt->bindParam(':id', $id, PDO::PARAM_INT);
        return $stmt->execute();
    }

    /**
     * Deletes an item from the queue by its SKU.
     * @param string $sku Product SKU.
     * @return bool
     */
    public function deleteItemBySku(string $sku): bool {
        $query = "DELETE FROM woocommerce_sync_queue WHERE sku = :sku";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':sku', $sku);
        return $stmt->execute();
    }

    /**
     * Deletes multiple items from the queue by their SKUs.
     * @param array $skus An array of product SKUs.
     * @return bool
     */
    public function deleteItemsBySku(array $skus): bool {
        if (empty($skus)) {
            return true;
        }
        $placeholders = implode(',', array_fill(0, count($skus), '?'));
        $query = "DELETE FROM woocommerce_sync_queue WHERE sku IN ($placeholders)";
        
        $stmt = $this->conn->prepare($query);
        
        return $stmt->execute($skus);
    }

    // --- NEW METHODS FOR UI ---

    /**
     * Finds all queue items with filtering, sorting, and pagination.
     * @param array $filters
     * @return array
     */
    public function findAll(array $filters = []): array {
        $query = "SELECT * FROM woocommerce_sync_queue";
        $where = [];
        $params = [];

        if (!empty($filters['search'])) {
            $where[] = "sku LIKE :search";
            $params[':search'] = '%' . $filters['search'] . '%';
        }
        if (!empty($filters['status'])) {
            $where[] = "status = :status";
            $params[':status'] = $filters['status'];
        }

        if (!empty($where)) {
            $query .= " WHERE " . implode(' AND ', $where);
        }

        $query .= " ORDER BY created_at DESC";

        if (isset($filters['limit'])) {
            $query .= " LIMIT :limit OFFSET :offset";
            $params[':limit'] = (int)$filters['limit'];
            $params[':offset'] = (int)$filters['offset'];
        }

        $stmt = $this->conn->prepare($query);
        foreach ($params as $key => &$val) {
            $type = (is_int($val)) ? PDO::PARAM_INT : PDO::PARAM_STR;
            $stmt->bindParam($key, $val, $type);
        }
        
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Counts all queue items with optional filtering.
     * @param array $filters
     * @return int
     */
    public function countAll(array $filters = []): int {
        $query = "SELECT COUNT(*) FROM woocommerce_sync_queue";
        $where = [];
        $params = [];

        if (!empty($filters['search'])) {
            $where[] = "sku LIKE :search";
            $params[':search'] = '%' . $filters['search'] . '%';
        }
        if (!empty($filters['status'])) {
            $where[] = "status = :status";
            $params[':status'] = $filters['status'];
        }

        if (!empty($where)) {
            $query .= " WHERE " . implode(' AND ', $where);
        }

        $stmt = $this->conn->prepare($query);
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    }

    /**
     * Resets a failed item to PENDING status to be processed again.
     * @param int $id The ID of the queue item.
     * @return bool
     */
    public function retryItem(int $id): bool {
        $query = "UPDATE woocommerce_sync_queue 
                  SET status = 'PENDING', attempts = 0, last_error = NULL, updated_at = CURRENT_TIMESTAMP 
                  WHERE id = :id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':id', $id, PDO::PARAM_INT);
        return $stmt->execute();
    }

    /**
     * Deletes all items from the queue.
     * @return bool
     */
    public function clearAll(): bool {
        $query = "DELETE FROM woocommerce_sync_queue";
        $stmt = $this->conn->prepare($query);
        return $stmt->execute();
    }
}