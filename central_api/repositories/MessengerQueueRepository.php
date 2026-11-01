<?php
/**
 * MessengerQueueRepository
 * 
 * Handles all direct database operations for the messenger_queue table.
 * Designed to be modular for future use by MCP servers or other agents.
 */
class MessengerQueueRepository {
    private PDO $db;

    public function __construct(PDO $db) {
        $this->db = $db;
    }

    /**
     * Get queue items with advanced filtering and pagination.
     * 
     * @param array $filters Array of filters (sku, status, messenger_type, channel_id, date_from, date_to, category)
     * @param int $limit Number of items to return
     * @param int $offset Offset for pagination
     * @return array ['items' => [...], 'total' => int]
     */
    public function getQueueItems(array $filters, int $limit, int $offset): array {
        $query = "SELECT mq.id, mq.channel_id, mq.sku, mq.action, mq.status, mq.error_message, mq.attempts, mq.created_at, mq.updated_at,
                         mc.name AS channel_name, mc.messenger_type, mc.chat_id, mq.payload
                  FROM messenger_queue mq
                  LEFT JOIN telegram_channels mc ON mq.channel_id = mc.id
                  WHERE 1=1";
                  
        $countQuery = "SELECT COUNT(mq.id) 
                       FROM messenger_queue mq
                       LEFT JOIN telegram_channels mc ON mq.channel_id = mc.id
                       WHERE 1=1";

        $params = [];
        $whereClauses = "";

        if (!empty($filters['sku'])) {
            $whereClauses .= " AND mq.sku LIKE :sku";
            $params[':sku'] = '%' . $filters['sku'] . '%';
        }

        if (!empty($filters['status'])) {
            $whereClauses .= " AND mq.status = :status";
            $params[':status'] = $filters['status'];
        }

        if (!empty($filters['messenger_type'])) {
            $whereClauses .= " AND mc.messenger_type = :messenger_type";
            $params[':messenger_type'] = $filters['messenger_type'];
        }

        if (!empty($filters['channel_id'])) {
            $whereClauses .= " AND mq.channel_id = :channel_id";
            $params[':channel_id'] = $filters['channel_id'];
        }

        if (!empty($filters['date_from'])) {
            $whereClauses .= " AND DATE(mq.created_at) >= :date_from";
            $params[':date_from'] = $filters['date_from'];
        }

        if (!empty($filters['date_to'])) {
            $whereClauses .= " AND DATE(mq.created_at) <= :date_to";
            $params[':date_to'] = $filters['date_to'];
        }
        
        // Category filtering (JSON extraction). Payload contains product data where category might exist.
        // Assuming payload -> data -> categories is an array of categories, or payload string matching.
        if (!empty($filters['category'])) {
            $whereClauses .= " AND mq.payload LIKE :category";
            $params[':category'] = '%' . $filters['category'] . '%';
        }

        // Execute Count Query
        $stmtCount = $this->db->prepare($countQuery . $whereClauses);
        foreach ($params as $key => $val) {
            $stmtCount->bindValue($key, $val);
        }
        $stmtCount->execute();
        $totalItems = (int)$stmtCount->fetchColumn();

        // Execute Main Query
        $query .= $whereClauses . " ORDER BY mq.updated_at DESC LIMIT :limit OFFSET :offset";
        $stmt = $this->db->prepare($query);
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        
        $stmt->execute();
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'total' => $totalItems,
            'items' => $items
        ];
    }

    /**
     * Get specific items by their IDs.
     * Useful for bulk immediate retry or deletion.
     * 
     * @param array $ids Array of queue item IDs
     * @return array List of items
     */
    public function getItemsByIds(array $ids): array {
        if (empty($ids)) return [];
        
        $placeholders = str_repeat('?,', count($ids) - 1) . '?';
        $query = "SELECT mq.*, mc.messenger_type, mc.name AS channel_name, mc.chat_id 
                  FROM messenger_queue mq
                  LEFT JOIN telegram_channels mc ON mq.channel_id = mc.id
                  WHERE mq.id IN ($placeholders)";
                  
        $stmt = $this->db->prepare($query);
        $stmt->execute($ids);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Delete multiple queue items by ID.
     * 
     * @param array $ids Array of queue item IDs to delete
     * @return int Number of deleted rows
     */
    public function deleteItems(array $ids): int {
        if (empty($ids)) return 0;
        
        $placeholders = str_repeat('?,', count($ids) - 1) . '?';
        $stmt = $this->db->prepare("DELETE FROM messenger_queue WHERE id IN ($placeholders)");
        $stmt->execute($ids);
        return $stmt->rowCount();
    }

    /**
     * Bulk update the status of given items (e.g., from 'failed' to 'pending').
     * Resets the attempts counter to 0 for retries.
     * 
     * @param array $ids Array of queue item IDs
     * @param string $newStatus The new status to set (e.g., 'pending')
     * @return int Number of affected rows
     */
    public function updateStatusBulk(array $ids, string $newStatus): int {
        if (empty($ids)) return 0;
        
        $placeholders = str_repeat('?,', count($ids) - 1) . '?';
        $stmt = $this->db->prepare("UPDATE messenger_queue SET status = ?, attempts = 0, updated_at = NOW() WHERE id IN ($placeholders)");
        
        $params = [$newStatus];
        foreach ($ids as $id) {
            $params[] = $id;
        }
        
        $stmt->execute($params);
        return $stmt->rowCount();
    }
}
