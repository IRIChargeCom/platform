<?php
/**
 * SyncQueueRepository.php — Phase 4: Unified Sync Queue Data Access
 * 
 * Manages the `sync_queue` table which holds pending price and inventory
 * updates destined for WooCommerce (and potentially other systems).
 * 
 * Producers: PackPricingService, RetailDeductionService
 * Consumer:  SyncQueueWorker
 */
class SyncQueueRepository
{
    private PDO $conn;

    public function __construct(PDO $db)
    {
        $this->conn = $db;
    }

    /**
     * Fetch pending or failed items for a specific target system.
     * Orders by attempts ASC (retry least-attempted first), then FIFO.
     *
     * @param  string $targetSystem  e.g. 'woocommerce', 'accounting', 'telegram'
     * @param  int    $limit         Max items to fetch
     * @return array
     */
    public function getPendingItems(string $targetSystem, int $limit = 10): array
    {
        $stmt = $this->conn->prepare("
            SELECT id, entity_type, entity_id, target_system, operation, payload, attempts, status
            FROM sync_queue
            WHERE target_system = :target
              AND status IN ('pending', 'failed')
            ORDER BY attempts ASC, created_at ASC
            LIMIT :limit
        ");
        $stmt->bindValue(':target', $targetSystem, PDO::PARAM_STR);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Mark an item as currently being processed (prevents double-pickup).
     */
    public function markProcessing(int $id): bool
    {
        $stmt = $this->conn->prepare("
            UPDATE sync_queue
            SET status = 'processing'
            WHERE id = :id AND status IN ('pending', 'failed')
        ");
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->rowCount() > 0;
    }

    /**
     * Mark an item as successfully completed.
     */
    public function markCompleted(int $id): bool
    {
        $stmt = $this->conn->prepare("
            UPDATE sync_queue
            SET status = 'completed', processed_at = NOW(), last_error = NULL
            WHERE id = :id
        ");
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        return $stmt->execute();
    }

    /**
     * Mark an item as failed, incrementing attempt counter.
     */
    public function markFailed(int $id, string $error): bool
    {
        $stmt = $this->conn->prepare("
            UPDATE sync_queue
            SET status = 'failed',
                attempts = attempts + 1,
                last_error = :error
            WHERE id = :id
        ");
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->bindValue(':error', $error, PDO::PARAM_STR);
        return $stmt->execute();
    }

    /**
     * Delete a completed or obsolete item.
     */
    public function deleteItem(int $id): bool
    {
        $stmt = $this->conn->prepare("DELETE FROM sync_queue WHERE id = :id");
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        return $stmt->execute();
    }

    /**
     * Clean up old completed items (housekeeping).
     *
     * @param  int $daysOld  Delete completed items older than N days
     * @return int Number of deleted rows
     */
    public function cleanupCompleted(int $daysOld = 7): int
    {
        $stmt = $this->conn->prepare("
            DELETE FROM sync_queue
            WHERE status = 'completed'
              AND processed_at < DATE_SUB(NOW(), INTERVAL :days DAY)
        ");
        $stmt->bindValue(':days', $daysOld, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->rowCount();
    }

    /**
     * Count items by status for dashboard/monitoring.
     *
     * @param  string $targetSystem
     * @return array  e.g. ['pending' => 5, 'failed' => 2, 'completed' => 100]
     */
    public function countByStatus(string $targetSystem): array
    {
        $stmt = $this->conn->prepare("
            SELECT status, COUNT(*) as count
            FROM sync_queue
            WHERE target_system = :target
            GROUP BY status
        ");
        $stmt->bindValue(':target', $targetSystem, PDO::PARAM_STR);
        $stmt->execute();
        
        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[$row['status']] = (int) $row['count'];
        }
        return $result;
    }

    // --- UI Methods ---

    /**
     * Paginated list with filters for admin UI.
     */
    public function findAll(array $filters = []): array
    {
        $query = "SELECT * FROM sync_queue";
        $where = [];
        $params = [];

        if (!empty($filters['target_system'])) {
            $where[] = "target_system = :target";
            $params[':target'] = $filters['target_system'];
        }
        if (!empty($filters['entity_type'])) {
            $where[] = "entity_type = :etype";
            $params[':etype'] = $filters['entity_type'];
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
            $params[':limit'] = (int) $filters['limit'];
            $params[':offset'] = (int) ($filters['offset'] ?? 0);
        }

        $stmt = $this->conn->prepare($query);
        foreach ($params as $k => &$v) {
            $type = is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR;
            $stmt->bindParam($k, $v, $type);
        }
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Retry a failed item (reset to pending).
     */
    public function retryItem(int $id): bool
    {
        $stmt = $this->conn->prepare("
            UPDATE sync_queue
            SET status = 'pending', attempts = 0, last_error = NULL
            WHERE id = :id
        ");
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        return $stmt->execute();
    }
}
