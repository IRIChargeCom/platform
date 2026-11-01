<?php
// E:\proje\my_api\central_api\services\MessengerQueueWorker.php

require_once __DIR__ . '/TelegramProductService.php';
require_once __DIR__ . '/MessengerDebugLogger.php';

class MessengerQueueWorker {
    private PDO $db;
    private TelegramProductService $productService;
    private int $batchLimit = 2; // Process 2 items per run (as requested)
    private int $sleepSeconds = 3; // Rate limiting delay between messages

    public function __construct(PDO $db) {
        $this->db = $db;
        $this->productService = new TelegramProductService($db);
    }

    /**
     * Processes the pending queue.
     * Call this from cron_master.php or Process CLI script.
     */
    public function processQueue(): array {
        $started = time();
        $processed = 0;
        $successCount = 0;
        $failedCount = 0;

        try {
            // Find pending items that are ready to send
            $stmt = $this->db->prepare("
                SELECT * FROM `messenger_queue` FORCE INDEX (`idx_status_scheduled`)
                WHERE `status` = 'pending' 
                  AND (`scheduled_at` IS NULL OR `scheduled_at` <= NOW()) 
                ORDER BY `id` ASC 
                LIMIT :limit
            ");
            $queueSelectStartedAt = microtime(true);
            MessengerDebugLogger::log(
                'QUEUE_SELECT_START',
                'N/A',
                'Starting pending messenger_queue SELECT.',
                ['batch_limit' => $this->batchLimit, 'status_filter' => 'pending']
            );

            $stmt->bindValue(':limit', $this->batchLimit, PDO::PARAM_INT);
            $stmt->execute();
            $selectExecuteElapsed = round(microtime(true) - $queueSelectStartedAt, 3);
            MessengerDebugLogger::log(
                'QUEUE_SELECT_EXECUTE_DONE',
                'N/A',
                'Pending messenger_queue SELECT execute() completed.',
                ['execute_elapsed_seconds' => $selectExecuteElapsed]
            );

            $fetchAllStartedAt = microtime(true);
            MessengerDebugLogger::log(
                'QUEUE_FETCH_ALL_START',
                'N/A',
                'Starting fetchAll() for pending messenger_queue rows.'
            );
            $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
            MessengerDebugLogger::log(
                'QUEUE_FETCH_ALL_DONE',
                'N/A',
                'fetchAll() for pending messenger_queue rows completed.',
                [
                    'fetch_all_elapsed_seconds' => round(microtime(true) - $fetchAllStartedAt, 3),
                    'items_count' => count($items),
                    'total_select_elapsed_seconds' => round(microtime(true) - $queueSelectStartedAt, 3),
                ]
            );

            if (empty($items)) {
                return ['success' => true, 'processed' => 0, 'message' => 'پیامی در صف انتظار نیست.'];
            }

            MessengerDebugLogger::log('QUEUE_WORKER_START', 'N/A', "Found " . count($items) . " pending items in `messenger_queue`. Starting batch processing.");

            foreach ($items as $item) {
                $sku = $item['sku'];
                $action = $item['action'];
                
                MessengerDebugLogger::log('QUEUE_ITEM_START', $sku, "Processing queue item ID {$item['id']} (Action: '{$action}').");

                // Update status to processing to avoid double runs
                $updateStmt = $this->db->prepare("UPDATE `messenger_queue` SET `status` = 'processing' WHERE `id` = :id");
                $updateStmt->execute(['id' => $item['id']]);

                // Fetch Channel configuration
                $chanStmt = $this->db->prepare("SELECT * FROM `telegram_channels` WHERE `id` = :cid LIMIT 1");
                $chanStmt->execute(['cid' => $item['channel_id']]);
                $channel = $chanStmt->fetch(PDO::FETCH_ASSOC);

                if (!$channel || $channel['is_active'] == 0) {
                    $errMsg = "Destination channel not found or is inactive (Channel ID: {$item['channel_id']})";
                    $this->markAsFailed($item['id'], $errMsg);
                    MessengerDebugLogger::log('QUEUE_ITEM_FAIL', $sku, $errMsg);
                    $failedCount++;
                    continue;
                }

                // Decode payload
                $payload = json_encode([]);
                try {
                    $payload = json_decode($item['payload'], true);
                } catch (Throwable $e) {
                    $errMsg = "Failed to decode payload in queue: " . $e->getMessage();
                    $this->markAsFailed($item['id'], $errMsg);
                    MessengerDebugLogger::log('QUEUE_ITEM_FAIL', $sku, $errMsg);
                    $failedCount++;
                    continue;
                }

                $data = $payload['data'] ?? [];
                $wooResponse = $payload['wooResponse'] ?? [];
                $post = $payload['post'] ?? null;

                $success = false;
                $errorMsg = '';

                try {
                    if ($action === 'broadcast') {
                        $success = $this->productService->sendToSingleChannel($data, $wooResponse, $sku, $channel);
                    } 
                    elseif ($action === 'update') {
                        if ($post) {
                            $this->productService->updateSingleChannelPost($post, $data, $wooResponse, $channel);
                            $success = true; // Service handles its internal logging and self-healing
                        } else {
                            $success = false;
                            $errorMsg = "اطلاعات پست قبلی در صف یافت نشد.";
                        }
                    } 
                    elseif ($action === 'delete') {
                        if ($post) {
                            // Support both single post (has 'message_id' key) and array of posts (album + follow-up)
                            $postsToDelete = isset($post['message_id']) ? [$post] : $post;
                            $allDeleted = true;
                            foreach ($postsToDelete as $singlePost) {
                                if (!empty($singlePost['message_id'])) {
                                    $res = $this->productService->deleteSinglePostDirectly($singlePost, $channel);
                                    if (!$res) {
                                        $allDeleted = false;
                                        MessengerDebugLogger::log('QUEUE_DELETE_PARTIAL_FAIL', $sku, "Failed to delete message_id {$singlePost['message_id']} from channel {$channel['name']}.");
                                    }
                                }
                            }
                            $success = $allDeleted;
                        } else {
                            $success = false;
                            $errorMsg = "اطلاعات پست جهت حذف یافت نشد.";
                        }
                    }

                    if ($success) {
                        $this->markAsSent($item['id']);
                        MessengerDebugLogger::log('QUEUE_ITEM_SUCCESS', $sku, "Successfully processed queue item ID {$item['id']}.");
                        $successCount++;
                    } else {
                        $err = !empty($errorMsg) ? $errorMsg : "Failed to process queue item.";
                        $this->markAsFailed($item['id'], $err);
                        MessengerDebugLogger::log('QUEUE_ITEM_FAIL', $sku, "Failed to process queue item ID {$item['id']}: {$err}");
                        $failedCount++;
                    }

                } catch (Throwable $ex) {
                    $this->markAsFailed($item['id'], "خطای سیستمی در پردازشگر: " . $ex->getMessage());
                    MessengerDebugLogger::log('QUEUE_ITEM_FATAL_ERROR', $sku, "Fatal exception while processing queue item ID {$item['id']}: " . $ex->getMessage(), ['trace' => $ex->getTraceAsString()]);
                    $failedCount++;
                }

                $processed++;

                // Rate limiting sleep to prevent messenger flooding
                if ($processed < count($items)) {
                    sleep($this->sleepSeconds);
                }
            }

            return [
                'success' => true,
                'processed' => $processed,
                'success_count' => $successCount,
                'failed_count' => $failedCount,
                'message' => "تعداد $processed پیام پردازش شد. ($successCount موفق، $failedCount ناموفق)"
            ];

        } catch (Throwable $e) {
            error_log("MessengerQueueWorker Fatal Error: " . $e->getMessage());
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    private function markAsSent(int $id) {
        $stmt = $this->db->prepare("
            UPDATE `messenger_queue` 
            SET `status` = 'sent', `processed_at` = NOW() 
            WHERE `id` = :id
        ");
        $stmt->execute(['id' => $id]);
    }

    private function markAsFailed(int $id, string $errorMessage) {
        $stmt = $this->db->prepare("
            UPDATE `messenger_queue` 
            SET `status` = 'failed', `error_message` = :err, `processed_at` = NOW() 
            WHERE `id` = :id
        ");
        $stmt->execute(['id' => $id, 'err' => $errorMessage]);
    }
}
