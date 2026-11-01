<?php
/**
 * MessengerQueueService
 * 
 * Handles business logic for the messenger queue. 
 * Connects the repository to the action execution (like immediate retries).
 * Designed for use in Central API and future MCP agents.
 */
class MessengerQueueService {
    private MessengerQueueRepository $repository;
    private TelegramProductService $productService;

    public function __construct(MessengerQueueRepository $repository, TelegramProductService $productService) {
        $this->repository = $repository;
        $this->productService = $productService;
    }

    /**
     * Get paginated queue items with filters.
     */
    public function getQueue(array $filters, int $limit, int $offset): array {
        return $this->repository->getQueueItems($filters, $limit, $offset);
    }

    /**
     * Bulk delete items from the queue.
     * 
     * @param array $ids Array of item IDs
     * @return int Number of deleted items
     */
    public function bulkDelete(array $ids): int {
        return $this->repository->deleteItems($ids);
    }

    /**
     * Bulk retry items by setting their status back to pending.
     * The background worker will pick them up automatically.
     * 
     * @param array $ids Array of item IDs
     * @return int Number of items updated
     */
    public function bulkRetryNormal(array $ids): int {
        return $this->repository->updateStatusBulk($ids, 'pending');
    }

    /**
     * Immediately execute the action for the selected queue items, bypassing the wait.
     * 
     * @param array $ids Array of item IDs
     * @return array Results of the execution ['success' => [...], 'failed' => [...]]
     */
    public function bulkRetryImmediate(array $ids): array {
        $items = $this->repository->getItemsByIds($ids);
        $results = [
            'success' => [],
            'failed' => []
        ];

        foreach ($items as $item) {
            $itemId = $item['id'];
            $action = $item['action'];
            $payload = json_decode($item['payload'], true);
            $sku = $item['sku'];
            
            $data = $payload['data'] ?? [];
            $wooResponse = $payload['wooResponse'] ?? [];
            $post = $payload['post'] ?? null;
            
            // Construct the channel array exactly as TelegramProductService expects it
            $channel = [
                'id' => $item['channel_id'],
                'name' => $item['channel_name'],
                'messenger_type' => $item['messenger_type'],
                'chat_id' => $item['chat_id']
            ];

            try {
                $success = false;
                if ($action === 'broadcast') {
                    $success = $this->productService->sendToSingleChannel($data, $wooResponse, $sku, $channel);
                } elseif ($action === 'delete' && $post) {
                    $success = $this->productService->deleteSinglePostDirectly($post, $channel);
                }
                
                if ($success) {
                    // Mark as sent and remove from queue
                    $this->repository->updateStatusBulk([$itemId], 'sent');
                    $this->repository->deleteItems([$itemId]); // Auto-clean sent items
                    $results['success'][] = $itemId;
                } else {
                    $results['failed'][] = [
                        'id' => $itemId,
                        'reason' => 'Execution failed internally. Check messenger logs.'
                    ];
                }
            } catch (Exception $e) {
                $results['failed'][] = [
                    'id' => $itemId,
                    'reason' => $e->getMessage()
                ];
            }
        }

        return $results;
    }
}
