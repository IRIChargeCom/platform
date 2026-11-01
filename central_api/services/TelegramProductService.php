<?php
/**
 * TelegramProductService
 * 
 * Handles all messenger-related logic for products across Telegram, Bale, Eitaa, and Rubika.
 * Supports grouping variants, dynamic pricing policies, allowed categories filtering, 
 * caption toggles, watermarking, inline keyboards, and message queuing.
 */

require_once __DIR__ . '/MessengerService.php';
require_once __DIR__ . '/ImageProcessor.php';
require_once __DIR__ . '/MessengerDebugLogger.php';
require_once __DIR__ . '/../repositories/InventoryRepository.php';
require_once __DIR__ . '/../repositories/TelegramPostRepository.php';
require_once __DIR__ . '/../repositories/ProductImageRepository.php';

class TelegramProductService {
    private PDO $db;
    private MessengerService $messengerService;
    private InventoryRepository $inventoryRepository;
    private TelegramPostRepository $telegramPostRepository;
    private ProductImageRepository $productImageRepository;

    public function __construct($db) {
        $this->db = $db;
        $this->messengerService = new MessengerService();
        $this->inventoryRepository = new InventoryRepository($db);
        $this->telegramPostRepository = new TelegramPostRepository($db);
        $this->productImageRepository = new ProductImageRepository($db);
    }

    /**
     * Broadcasts a product. Handles variable products by grouping them.
     */
    public function broadcastProduct(array $productData, array $wooResponse, bool $forceResend = false, bool $useQueue = true) {
        $sku = $productData['sku'] ?? 'N/A';
        MessengerDebugLogger::log('BROADCAST_START', $sku, "Starting product broadcast process. forceResend=" . ($forceResend ? 'true' : 'false') . ", useQueue=" . ($useQueue ? 'true' : 'false'), [
            'product_id' => $productData['product_id'] ?? null,
            'ItemCode' => $productData['ItemCode'] ?? null,
            'base_selling_price' => $productData['base_selling_price'] ?? null
        ]);

        $parentId = $productData['product_id'] ?? null;
        $isVariant = !empty($parentId);
        
        $masterData = $productData;
        $uniqueKey = $productData['sku']; 

        if ($isVariant) {
            $variants = $this->getAllVariants($parentId);
            if (!empty($variants)) {
                $masterData = $this->consolidateData($variants, $productData);
                $uniqueKey = "PARENT-" . $parentId;
                MessengerDebugLogger::log('BROADCAST_CONSOLIDATED', $sku, "Product is a variant. Consolidated {$uniqueKey} with " . count($variants) . " total variants.");
            }
        }

        // Get existing posts to determine if we should update or recreate
        $existingPosts = $this->telegramPostRepository->findBySku($uniqueKey);
        
        // بررسی زمان ایجاد محصول در دیتابیس برای تشخیص جدید بودن واقعی آن
        $isBrandNew = false;
        if (!empty($parentId)) {
            try {
                $stmtTime = $this->db->prepare("SELECT created_at FROM products WHERE id = :id LIMIT 1");
                $stmtTime->execute(['id' => $parentId]);
                $createdAt = $stmtTime->fetchColumn();
                if ($createdAt) {
                    $createdTimestamp = strtotime($createdAt);
                    // اگر محصول در ۲۴ ساعت گذشته تعریف شده باشد
                    if (time() - $createdTimestamp < 86400) {
                        $isBrandNew = true;
                    }
                }
            } catch (Exception $e) {
                error_log("Failed to check created_at for product {$parentId}: " . $e->getMessage());
            }
        }
        
        $isFirstBroadcast = empty($existingPosts) && $isBrandNew;
        
        // بررسی وضعیت شارژ مجدد محصول (افزایش موجودی در ۲۴ ساعت گذشته)
        $isRestocked = false;
        if (!$isFirstBroadcast && !empty($parentId)) {
            try {
                // دریافت کلیه SKUهای مربوط به این محصول
                $stmtSkus = $this->db->prepare("SELECT sku FROM product_variants WHERE product_id = :pid");
                $stmtSkus->execute(['pid' => $parentId]);
                $variantSkus = $stmtSkus->fetchAll(PDO::FETCH_COLUMN);
                
                if (!empty($variantSkus)) {
                    $placeholders = implode(',', array_fill(0, count($variantSkus), '?'));
                    $stmtMove = $this->db->prepare("
                        SELECT COUNT(*) 
                        FROM inventory_movements 
                        WHERE sku IN ($placeholders) 
                          AND quantity_change > 0 
                          AND created_at >= NOW() - INTERVAL 24 HOUR
                    ");
                    $stmtMove->execute($variantSkus);
                    $isRestocked = ((int)$stmtMove->fetchColumn()) > 0;
                }
            } catch (Exception $e) {
                error_log("Failed to check restock status for product {$parentId}: " . $e->getMessage());
            }
        }
        
        if (!empty($existingPosts)) {
            MessengerDebugLogger::log('BROADCAST_RECREATE', $sku, "Recreate requested (delete & repost) for {$uniqueKey}. Deleting " . count($existingPosts) . " existing posts from messengers.", ['posts' => $existingPosts]);
            
            // Group posts by channel_id to send all message_ids in one delete operation
            // This prevents deduplication from discarding extra message_ids (album + follow-up)
            $postsByChannel = [];
            foreach ($existingPosts as $post) {
                $postsByChannel[$post['channel_id']][] = $post;
            }

            foreach ($postsByChannel as $channelId => $channelPosts) {
                if ($useQueue) {
                    // Send all posts for this channel as a single enqueue (array of posts)
                    $this->enqueueMessage('delete', $uniqueKey, $channelId, [], [], $channelPosts);
                } else {
                    $chatId = $this->telegramPostRepository->findChannelChatId($channelId);
                    if ($chatId) {
                        foreach ($channelPosts as $post) {
                            $this->messengerService->deleteMessage($post['message_id'], $chatId, $post['messenger_type'] ?? 'telegram');
                        }
                    }
                }
                // ALWAYS delete the database records immediately, so subsequent variants do not see them as "existing" posts!
                foreach ($channelPosts as $post) {
                    $this->telegramPostRepository->delete($post['id']);
                }
            }
            // Continue to broadcast as new
        }

        // Skip first broadcast if price is 0 (product just created, no price yet)
        $effectivePrice = (float)($masterData['base_selling_price'] ?? 0);
        $maxPrice = (float)($masterData['max_price'] ?? 0);
        if ($isFirstBroadcast && $effectivePrice <= 0 && $maxPrice <= 0) {
            MessengerDebugLogger::log('BROADCAST_SKIP_ZERO_PRICE', $sku, "Skipped first broadcast for {$uniqueKey}: price is 0. Will broadcast when price is set via update.");
            return;
        }

        // Pass is_first_broadcast and is_restocked flags to caption builder via data
        $masterData['_is_first_broadcast'] = $isFirstBroadcast;
        $masterData['_is_restocked'] = $isRestocked;

        MessengerDebugLogger::log('BROADCAST_NEW', $sku, "Broadcasting new post for {$uniqueKey} to matching channels. isFirstBroadcast=" . ($isFirstBroadcast ? 'true' : 'false'));
        $this->sendToAllMatchingChannels($masterData, $wooResponse, $uniqueKey, $useQueue);
    }

    /**
     * Sends a product post to all channels that match its rules and allowed categories.
     */
    private function sendToAllMatchingChannels($data, $wooResponse, $uniqueKey, bool $useQueue = true) {
        $sku = $data['sku'] ?? $uniqueKey;
        $stmt = $this->db->query("SELECT * FROM telegram_channels WHERE is_active = 1");
        $channels = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($channels)) {
            MessengerDebugLogger::log('CHANNELS_EMPTY', $sku, "No active messenger channels found in `telegram_channels` table.");
            return;
        }

        MessengerDebugLogger::log('CHANNELS_FOUND', $sku, "Found " . count($channels) . " active channels in DB. Checking matching rules for each channel.");

        foreach ($channels as $channel) {
            $chanName = $channel['name'] ?? 'ID ' . $channel['id'];
            
            // 1. Allowed Categories Check
            if (!empty($channel['allowed_categories'])) {
                $allowedCats = array_map('trim', explode(',', $channel['allowed_categories']));
                $productCatId = $data['category_id'] ?? null;
                if ($productCatId === null || !in_array((string)$productCatId, $allowedCats)) {
                    MessengerDebugLogger::log('CHANNEL_SKIP_CATEGORY', $sku, "Skipped channel '{$chanName}'. Product category ID '{$productCatId}' is not in allowed categories list: [{$channel['allowed_categories']}].");
                    continue;
                }
            }

            // 2. Compatibility: Check old telegram rules if no categories filter is defined on the channel
            if (empty($channel['allowed_categories'])) {
                $ruleStmt = $this->db->prepare("SELECT * FROM telegram_rules WHERE channel_id = :cid AND is_active = 1");
                $ruleStmt->execute(['cid' => $channel['id']]);
                $rules = $ruleStmt->fetchAll(PDO::FETCH_ASSOC);

                $shouldSend = false;
                if (empty($rules)) {
                    $shouldSend = true;
                } else {
                    foreach ($rules as $rule) {
                        if ($this->checkRuleMatch($rule, $data)) {
                            $shouldSend = true;
                            break;
                        }
                    }
                }

                if (!$shouldSend) {
                    MessengerDebugLogger::log('CHANNEL_SKIP_RULE', $sku, "Skipped channel '{$chanName}' based on legacy rules matching (no category restriction but custom rules are present and none matched).");
                    continue;
                }
            }

            // Check if already sent to this specific channel
            if ($this->telegramPostRepository->findBySkuAndChannel($uniqueKey, $channel['id'])) {
                MessengerDebugLogger::log('CHANNEL_SKIP_DUPLICATE', $sku, "Skipped channel '{$chanName}'. This product SKU is already recorded as sent to this channel in `telegram_posts` table.");
                continue;
            }

            // 3. Dispatch / Queue Logic
            if ($useQueue) {
                MessengerDebugLogger::log('CHANNEL_ENQUEUED', $sku, "Successfully enqueued broadcast to `messenger_queue` for channel '{$chanName}' (Type: {$channel['messenger_type']}).");
                $this->enqueueMessage('broadcast', $uniqueKey, $channel['id'], $data, $wooResponse);
            } else {
                MessengerDebugLogger::log('CHANNEL_SEND_IMMEDIATE', $sku, "Sending product to channel '{$chanName}' immediately (Type: {$channel['messenger_type']}).");
                $this->sendToSingleChannel($data, $wooResponse, $uniqueKey, $channel);
            }
        }
    }

    /**
     * Sends a product post to a single channel immediately.
     */
    public function sendToSingleChannel($data, $wooResponse, $uniqueKey, $channel) {
        $sku = $data['sku'] ?? $uniqueKey;
        $messenger = $channel['messenger_type'] ?? 'telegram';
        $chanName = $channel['name'] ?? 'ID ' . $channel['id'];
        
        MessengerDebugLogger::log('PREPARE_SEND', $sku, "Preparing message and media for channel '{$chanName}' (Type: {$messenger}).");

        $caption = $this->buildTelegramCaption($data, $wooResponse, $channel);
        $photoUrls = $this->extractPhotoUrls($wooResponse, $data['sku'] ?? '', 4, $data['product_id'] ?? null); 

        // Generate Inline Keyboard (Keyboards/Dکمه شیشه‌ای)
        $keyboard = null;
        if ($channel['use_inline_keyboard'] == 1 && in_array($messenger, ['telegram', 'bale', 'rubika'])) {
            $purchaseLink = $this->generatePurchaseLink($data, $wooResponse, $channel);
            $deepLink = $this->generateDeepLink($data['product_id'] ?? $data['woocommerce_product_id'] ?? 0, $messenger);
            $keyboard = [
                'inline_keyboard' => [
                    [
                        ['text' => '🛒 خرید آنلاین محصول', 'url' => $purchaseLink],
                        ['text' => '🔑 مشاهده قیمت', 'url' => $deepLink]
                    ]
                ]
            ];
            MessengerDebugLogger::log('PREPARE_KEYBOARD', $sku, "Generated inline keyboard for channel '{$chanName}' (Purchase Link: {$purchaseLink}, Deep Link: {$deepLink}).");
        }

        // Apply dynamic PNG GD watermarking if enabled
        $tempFiles = [];
        if ($channel['use_watermark'] == 1 && !empty($channel['watermark_path']) && !empty($photoUrls)) {
            MessengerDebugLogger::log('PREPARE_WATERMARK_START', $sku, "Watermark is enabled. Path: '{$channel['watermark_path']}'. Preparing to process " . count($photoUrls) . " images.");
            $watermarkedUrls = [];
            $tempDir = __DIR__ . '/../temp';
            if (!is_dir($tempDir)) {
                mkdir($tempDir, 0755, true);
            }

            foreach ($photoUrls as $index => $url) {
                $extension = strtolower(pathinfo(parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
                if (empty($extension)) $extension = 'jpg';
                $tempPath = $tempDir . '/wm_' . uniqid() . '_' . $index . '.' . $extension;
                
                // Draw watermark onto image
                if (ImageProcessor::applyWatermark($url, $channel['watermark_path'], $tempPath, 3, 20)) {
                    $watermarkedUrls[] = $tempPath;
                    $tempFiles[] = $tempPath;
                    MessengerDebugLogger::log('PREPARE_WATERMARK_SUCCESS', $sku, "Successfully applied watermark on image index {$index}.", ['original' => $url, 'temp' => $tempPath]);
                } else {
                    $watermarkedUrls[] = $url; // Fallback to original URL if GD fails
                    MessengerDebugLogger::log('PREPARE_WATERMARK_FAIL', $sku, "Failed to apply watermark on image index {$index}. Falling back to original URL.", ['url' => $url]);
                }
            }
            $photoUrls = $watermarkedUrls;
        }

        $result = ['success' => false];

        MessengerDebugLogger::log('SEND_REQUEST_START', $sku, "Sending payload to messenger '{$messenger}' (Chat ID: {$channel['chat_id']}). Images count: " . count($photoUrls));

        if (count($photoUrls) > 1) {
            // ۱. بخش اول: ارسال کل عکس‌ها به صورت آلبوم بدون توضیحات
            $albumRes = $this->messengerService->sendAlbum($photoUrls, '', $channel['chat_id'], $messenger);
            
            if ($albumRes['success']) {
                // ۲. بخش دوم: ارسال توضیحات کامل به همراه دکمه‌های شیشه‌ای به عنوان یک پیام جداگانه
                $textRes = $this->messengerService->sendMessage($caption, $channel['chat_id'], $messenger, 'HTML', $keyboard);
                
                $result = ['success' => true];
                $combinedData = [];
                
                // جمع‌آوری پیام‌های آلبوم
                if (is_array($albumRes['data'])) {
                    if (isset($albumRes['data']['message_id'])) {
                        $combinedData[] = $albumRes['data'];
                    } else {
                        foreach ($albumRes['data'] as $msg) {
                            $combinedData[] = $msg;
                        }
                    }
                }
                
                // جمع‌آوری پیام متنی توضیحات
                if ($textRes['success'] && isset($textRes['data'])) {
                    $combinedData[] = $textRes['data'];
                }
                
                $result['data'] = $combinedData;
            } else {
                $result = $albumRes;
            }
        } elseif (count($photoUrls) === 1) {
            $result = $this->messengerService->sendPhoto($photoUrls[0], $caption, $channel['chat_id'], $messenger, 'HTML', $keyboard);
        } else {
            $result = $this->messengerService->sendMessage($caption, $channel['chat_id'], $messenger, 'HTML', $keyboard);
        }

        // Clean up temp watermarked files immediately
        foreach ($tempFiles as $tempFile) {
            if (file_exists($tempFile)) {
                @unlink($tempFile);
            }
        }

        if ($result['success']) {
            $messageIds = [];
            
            if (isset($result['data']['message_id'])) {
                $messageIds[] = $result['data']['message_id'];
            } 
            elseif (is_array($result['data'])) {
                foreach ($result['data'] as $msg) {
                    if (isset($msg['message_id'])) {
                        $messageIds[] = $msg['message_id'];
                    }
                }
            }

            $hasMedia = count($photoUrls) > 0;

            foreach ($messageIds as $mid) {
                $this->telegramPostRepository->save($uniqueKey, $channel['id'], $mid, $hasMedia, $messenger);
                MessengerDebugLogger::log('SEND_REQUEST_SUCCESS', $sku, "Successfully sent product to channel '{$chanName}'! Message ID recorded: {$mid}.", ['response_data' => $result['data'] ?? null]);
            }
            return true;
        } else {
            MessengerDebugLogger::log('SEND_REQUEST_FAIL', $sku, "Failed to send product to channel '{$chanName}' (Type: {$messenger})! API Error Details: " . ($result['error'] ?? 'Unknown'), ['raw_response' => $result['response'] ?? null]);
            return false;
        }
    }

    /**
     * Updates an existing product message or enqueues the update.
     */
    public function updateProductMessage(string $sku, array $productData, array $wooResponse = [], bool $useQueue = true): bool { 
        // به جای ادیت درجا، پست قبلی را پاک کرده و مجدداً ارسال می‌کنیم (مطابق خواسته کاربر)
        $this->broadcastProduct($productData, $wooResponse, true, $useQueue);
        return true;
    }

    /**
     * Updates a single post immediately.
     */
    public function updateSingleChannelPost($post, $productData, $wooResponse, $channel) {
        $messenger = $channel['messenger_type'] ?? 'telegram';
        $caption = $this->buildTelegramCaption($productData, $wooResponse, $channel);
        $photoUrls = $this->extractPhotoUrls($wooResponse, $productData['sku'] ?? '', 4, $productData['product_id'] ?? null); 
        $hasImages = !empty($photoUrls);

        $chatId = $channel['chat_id'];
        
        // Generate Inline Keyboard (Keyboards)
        $keyboard = null;
        if ($channel['use_inline_keyboard'] == 1 && in_array($messenger, ['telegram', 'bale', 'rubika'])) {
            $purchaseLink = $this->generatePurchaseLink($productData, $wooResponse, $channel);
            $deepLink = $this->generateDeepLink($productData['product_id'] ?? $productData['woocommerce_product_id'] ?? 0, $messenger);
            $keyboard = [
                'inline_keyboard' => [
                    [
                        ['text' => '🛒 خرید آنلاین محصول', 'url' => $purchaseLink],
                        ['text' => '🔑 مشاهده قیمت', 'url' => $deepLink]
                    ]
                ]
            ];
        }

        // Standard Edit Logic (Smart Toggle between Text and Caption)
        error_log("MSG-DEBUG: Editing message {$post['message_id']} for {$channel['name']} (Media: " . ($post['has_media'] ? 'Yes' : 'No') . ")");
        
        if ($messenger === 'eitaa') {
            // Eitaa doesn't support edit. 
            // Fallback: Delete old post and send new! (Eitaa delete doesn't work, so it just posts again).
            // This ensures Eitaa channel always has fresh information.
            $this->messengerService->deleteMessage($post['message_id'], $chatId, 'eitaa');
            $this->telegramPostRepository->delete($post['id']);
            $this->sendToSingleChannel($productData, $wooResponse, "PARENT-" . ($productData['product_id'] ?? 0), $channel);
            return;
        }

        if (isset($post['has_media']) && $post['has_media'] == 1) {
            $response = $this->messengerService->editMessageCaption($post['message_id'], $caption, $chatId, $messenger, 'HTML', $keyboard);
        } else {
            $response = $this->messengerService->editMessageText($post['message_id'], $caption, $chatId, $messenger, $keyboard, 'HTML');
        }
        
        // Stale post cleanup & self-healing
        if (!$response['success']) {
            $error = $response['error'] ?? '';
            error_log("MSG-DEBUG: Edit failed. Error: $error");

            if (stripos($error, 'message to edit not found') !== false || 
                stripos($error, 'message not found') !== false ||
                stripos($error, 'MESSAGE_ID_INVALID') !== false) {
                
                error_log("MSG-DEBUG: Message missing! Self-healing triggered. Re-broadcasting...");
                
                $this->telegramPostRepository->delete($post['id']);
                $this->sendToSingleChannel($productData, $wooResponse, "PARENT-" . ($productData['product_id'] ?? 0), $channel);
            }
        }
    }

    /**
     * Deletes a single post from messenger directly.
     */
    public function deleteSinglePostDirectly(array $post, array $channel): bool {
        $chatId = $channel['chat_id'];
        $messenger = $channel['messenger_type'] ?? 'telegram';
        $res = $this->messengerService->deleteMessage($post['message_id'], $chatId, $messenger);
        return (bool)($res['success'] ?? false);
    }

    /**
     * Deletes product posts from messengers or enqueues deletion.
     */
    public function deleteProductPosts(string $sku, bool $useQueue = true): bool {
        $parentId = null;
        
        $stmt = $this->db->prepare("SELECT product_id FROM product_variants WHERE sku = :sku LIMIT 1");
        $stmt->execute(['sku' => $sku]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $parentId = $row['product_id'];
        }

        $keys = [$sku];
        if ($parentId) {
            $keys[] = "PARENT-" . $parentId;
        }

        foreach ($keys as $key) {
            $posts = $this->telegramPostRepository->findBySku($key);
            if (empty($posts)) continue;

            error_log("MSG-DEBUG: Deleting posts for $key...");
            foreach ($posts as $post) {
                if ($useQueue) {
                    $this->enqueueMessage('delete', $key, $post['channel_id'], [], [], $post);
                } else {
                    $chatId = $this->telegramPostRepository->findChannelChatId($post['channel_id']);
                    if ($chatId) {
                        $this->messengerService->deleteMessage($post['message_id'], $chatId, $post['messenger_type'] ?? 'telegram');
                    }
                    $this->telegramPostRepository->delete($post['id']);
                }
            }
        }

        return true;
    }

    // ──────────────────────────────────────────────
    //  QUEUE AND UTILITY METHODS
    // ──────────────────────────────────────────────

    private function enqueueMessage(string $action, string $sku, int $channelId, array $data, array $wooResponse, $post = null) {
        // $post can be a single post array or an array of posts (for batch delete)
        $payload = json_encode([
            'data' => $data,
            'wooResponse' => $wooResponse,
            'post' => $post
        ], JSON_UNESCAPED_UNICODE);

        // Serialize concurrent requests using a MySQL lock
        $lockName = "pachin_enqueue_" . $channelId . "_" . md5($sku) . "_" . $action;
        $lockStmt = $this->db->prepare("SELECT GET_LOCK(:lockName, 5)");
        $lockStmt->execute(['lockName' => $lockName]);

        try {
            // Check if there is already a pending message for this SKU, channel and action in the queue
            $check = $this->db->prepare("
                SELECT `id` FROM `messenger_queue` 
                WHERE `channel_id` = :channel_id 
                  AND `sku` = :sku 
                  AND `action` = :action 
                  AND `status` = 'pending'
                LIMIT 1
            ");
            $check->execute([
                'channel_id' => $channelId,
                'sku' => $sku,
                'action' => $action
            ]);
            $existingId = $check->fetchColumn();

            if ($existingId) {
                // Overwrite the payload of the existing pending item with the latest data and refresh the timestamp
                $stmt = $this->db->prepare("
                    UPDATE `messenger_queue` 
                    SET `payload` = :payload, `created_at` = NOW() 
                    WHERE `id` = :id
                ");
                $stmt->execute([
                    'payload' => $payload,
                    'id' => $existingId
                ]);
                error_log("MSG-QUEUE: SKU $sku already exists in queue as pending. Updated payload for ID $existingId instead of duplicate insert.");
                return;
            }

            $stmt = $this->db->prepare("
                INSERT INTO `messenger_queue` 
                    (`channel_id`, `sku`, `action`, `payload`, `status`, `created_at`) 
                VALUES 
                    (:channel_id, :sku, :action, :payload, 'pending', NOW())
            ");
            $stmt->execute([
                'channel_id' => $channelId,
                'sku' => $sku,
                'action' => $action,
                'payload' => $payload
            ]);
            error_log("MSG-QUEUE: SKU $sku queued with action '$action' for channel ID $channelId.");
        } finally {
            $unlockStmt = $this->db->prepare("SELECT RELEASE_LOCK(:lockName)");
            $unlockStmt->execute(['lockName' => $lockName]);
        }
    }

    /**
     * Resolves and calculates the price of a product for a specific channel.
     */
    private function calculateChannelPrice($data, $channel) {
        $policy = $channel['price_policy'] ?? 'default';
        $value = (float)($channel['price_value'] ?? 0);

        // Min and Max prices for consolidated variable products
        $minPrice = (float)($data['min_price'] ?? $data['base_selling_price'] ?? 0);
        $maxPrice = (float)($data['max_price'] ?? $data['base_selling_price'] ?? 0);

        $wholesaleMin = (float)($data['min_wholesale_price'] ?? $data['wholesale_selling_price'] ?? 0);
        $wholesaleMax = (float)($data['max_wholesale_price'] ?? $data['wholesale_selling_price'] ?? 0);

        $applyPolicy = function(float $price) use ($policy, $value, $data) {
            if ($price <= 0) return 0.0;
            switch ($policy) {
                case 'wholesale':
                    return (float)($data['wholesale_selling_price'] ?? $price);
                case 'retail_plus_percent':
                    return $price * (1 + $value / 100);
                case 'retail_minus_percent':
                    return $price * (1 - $value / 100);
                case 'wholesale_plus_percent':
                    $wPrice = (float)($data['wholesale_selling_price'] ?? $price);
                    return $wPrice * (1 + $value / 100);
                case 'wholesale_minus_percent':
                    $wPrice = (float)($data['wholesale_selling_price'] ?? $price);
                    return $wPrice * (1 - $value / 100);
                case 'default':
                default:
                    return $price;
            }
        };

        // If it's a price range
        if ($minPrice < $maxPrice) {
            $finalMin = $applyPolicy($minPrice);
            $finalMax = $applyPolicy($maxPrice);
            
            // Round to nearest 1,000 Tomans
            $finalMin = round($finalMin / 1000) * 1000;
            $finalMax = round($finalMax / 1000) * 1000;

            if ($finalMin < $finalMax) {
                return number_format($finalMin) . ' تا ' . number_format($finalMax);
            }
            return number_format($finalMax);
        }

        // Single price
        $finalPrice = $applyPolicy($minPrice);
        $finalPrice = round($finalPrice / 1000) * 1000;
        return number_format($finalPrice);
    }

    /**
     * Generates either WooCommerce direct link or short link based on settings.
     */
    private function generatePurchaseLink($data, $wooResponse, $channel) {
        $linkType = $channel['link_type'] ?? 'short';
        $wooId = $data['woocommerce_product_id'] ?? 0;

        if ($linkType === 'short' && $wooId > 0) {
            return "https://1dafe.ir/?p=" . $wooId;
        }

        $link = $wooResponse['permalink'] ?? '#';
        if ($link === '#' || empty($link)) {
            $linkName = $data['model_name'] . ' ' . $data['brand_name'];
            if (empty($data['model_name'])) $linkName = $data['full_name'] ?? 'product';
            $slug = urlencode(str_replace(' ', '-', trim($linkName)));
            $link = 'https://1dafe.ir/product/' . $slug . '/';
        }
        return $link;
    }

    /**
     * Generates a deep link to start the bot in private chat with a specific product ID.
     */
    private function generateDeepLink($productId, $messenger) {
        $productId = (int)$productId;
        if ($messenger === 'telegram') {
            $botUser = defined('TELEGRAM_BOT_USERNAME') ? TELEGRAM_BOT_USERNAME : 'Vianza_bot';
            return "https://t.me/{$botUser}?start=stock_check_{$productId}";
        } else {
            // استفاده از آدرس ریدایرکت برای بله و روبیکا جهت دور زدن محدودیت لینک‌های محلی در دکمه‌ها
            return "https://1dafe.ir/central_api/api/bot_redirect.php?pid={$productId}&type={$messenger}";
        }
    }

    /**
     * Dynamically builds the caption string based on channel options.
     */
    private function buildTelegramCaption($data, $wooResponse, $channel = null) {
        $options = [];
        if ($channel && !empty($channel['caption_options'])) {
            $options = json_decode($channel['caption_options'], true);
        }

        // Load Default Toggle Fallbacks
        $showTags = $options['show_tags'] ?? 1;
        $showCategory = $options['show_category'] ?? 1;
        $showGender = $options['show_gender'] ?? 1;
        $showAgeGroup = $options['show_age_group'] ?? 1;
        $showVariantsStock = $options['show_variants_stock'] ?? 1;
        $showTotalStock = $options['show_total_stock'] ?? 1;
        $showShortDescription = $options['show_short_description'] ?? 0;

        $name = $data['parent_name'] ?? ($data['full_name'] ?? 'محصول جدید');
        if (!empty($data['model_name']) && !empty($data['brand_name'])) {
            $name = $data['model_name'] . ' ' . $data['brand_name'];
        }

        $brand = $data['brand_name'] ?? '';
        $isFirstBroadcast = !empty($data['_is_first_broadcast']);
        $isRestocked = !empty($data['_is_restocked']);
        
        // Title: show badge only on first broadcast of brand new product, or if restocked
        $titleEmoji = '';
        if ($isFirstBroadcast) {
            $titleEmoji = '🆕 محصول جدید ! ';
        } elseif ($isRestocked) {
            $titleEmoji = '⚡️ شارژ مجدد ! ';
        }
        $caption = "<b>" . $titleEmoji . $name . "</b>\n\n";

        // Category
        if ($showCategory == 1 && !empty($data['category_name'])) {
            $caption .= "📁 دسته‌بندی: " . $data['category_name'] . "\n";
        }

        // Brand
        if ($brand) {
            $caption .= "🏷 برند: #" . $brand . "\n";
        }
        
        // Gender and Age Group
        $tagsStr = "";
        if ($showGender == 1 && !empty($data['gender'])) {
            $tagsStr .= "#" . str_replace(' ', '_', $data['gender']) . " ";
        }
        if ($showAgeGroup == 1 && !empty($data['age_group'])) {
            $tagsStr .= "#" . str_replace(' ', '_', $data['age_group']) . " ";
        }
        if (!empty($tagsStr)) {
            $caption .= $tagsStr . "\n";
        }

        // WooCommerce short description
        if ($showShortDescription == 1) {
            $shortDesc = $wooResponse['short_description'] ?? ($data['description'] ?? '');
            if (!empty($shortDesc)) {
                // Strip HTML tags for clean telegram presentation
                $cleanDesc = trim(strip_tags($shortDesc));
                if (!empty($cleanDesc)) {
                    $caption .= "📝 توضیحات: " . mb_substr($cleanDesc, 0, 150) . (mb_strlen($cleanDesc) > 150 ? '...' : '') . "\n\n";
                }
            }
        }

        // Price Policy application
        $priceStr = $channel ? $this->calculateChannelPrice($data, $channel) : ($data['price_display'] ?? number_format($data['base_selling_price'] ?? 0));
        $messenger = $channel['messenger_type'] ?? 'telegram';
        if ($channel && in_array($messenger, ['telegram', 'bale', 'rubika'])) {
            $caption .= "💰 <b>قیمت:</b> جهت مشاهده قیمت لحظه‌ای و موجودی، دکمه زیر را لمس کنید.\n\n";
        } else {
            $caption .= "💰 قیمت: <b>" . $priceStr . " تومان</b>\n\n";
        }

        // Load variants once if it's a variable product
        $variants = !empty($data['product_id']) ? $this->getAllVariants($data['product_id']) : [];

        // Calculate Total Stock dynamically to ensure it is always 100% accurate
        $totalStock = 0;
        if (!empty($variants)) {
            foreach ($variants as $v) {
                $totalStock += $this->calculateSkuStock($v['sku']);
            }
        } else {
            $totalStock = $this->calculateSkuStock($data['sku'] ?? '');
        }

        // Zero-stock variants breakdown handling
        if ($showVariantsStock == 1 && !empty($variants)) {
            $stockLines = [];
            foreach ($variants as $v) {
                $vStock = $this->calculateSkuStock($v['sku']);
                
                // Filter: ONLY display variants with stock > 0 to keep it extremely clean!
                if ($vStock > 0) {
                    $variantDesc = "";
                    if (!empty($v['color_name'])) $variantDesc .= $v['color_name'] . ' ';
                    if (!empty($v['size'])) $variantDesc .= 'سایز ' . $v['size'];
                    
                    $stockLines[] = "🔸 " . trim($variantDesc) . ": <b>" . $vStock . " عدد</b>";
                }
            }
            if (!empty($stockLines)) {
                $caption .= "🎨 تنوع‌های موجود در انبار:\n" . implode("\n", $stockLines) . "\n\n";
            }
        }

        // Total stock text
        if ($showTotalStock == 1) {
            if ($totalStock <= 0) {
                if ($isFirstBroadcast) {
                    // First broadcast: product just listed, stock not yet available
                    $caption .= "📦 <b>به‌زودی موجود می‌شود</b>\n";
                } else {
                    // Update: stock ran out after being available
                    $caption .= "🚫 <b>ناموجود شد</b>\n";
                }
            } else {
                $caption .= "📦 موجودی کل: <b>" . $totalStock . " عدد</b>\n";
            }
        }

        // WooCommerce Product tags
        if ($showTags == 1 && !empty($wooResponse['tags']) && is_array($wooResponse['tags'])) {
            $tagList = [];
            foreach ($wooResponse['tags'] as $t) {
                if (isset($t['name'])) {
                    $tagList[] = "#" . str_replace(' ', '_', $t['name']);
                }
            }
            if (!empty($tagList)) {
                $caption .= "\n" . implode(' ', $tagList) . "\n";
            }
        }

        // Purchase Link (If inline keyboard is NOT used or if it is Eitaa)
        $purchaseLink = $channel ? $this->generatePurchaseLink($data, $wooResponse, $channel) : '#';
        $messenger = $channel['messenger_type'] ?? 'telegram';
        $isInlineKeyboardEnabled = $channel && $channel['use_inline_keyboard'] == 1;

        if (!$isInlineKeyboardEnabled || $messenger === 'eitaa') {
            $caption .= "\n🛒 <a href='" . $purchaseLink . "'>خرید آنلاین و مشاهده جزئیات</a>\n";
        }
        
        $caption .= "\n@VianzaShop"; 
        
        return $caption;
    }

    private function getAllVariants($parentId) {
        $stmt = $this->db->prepare("SELECT pv.*, c.name as color_name, m.name as model_name, b.name as brand_name 
                                    FROM product_variants pv 
                                    LEFT JOIN colors c ON pv.color_id = c.id
                                    LEFT JOIN products p ON pv.product_id = p.id
                                    LEFT JOIN models m ON p.model_id = m.id
                                    LEFT JOIN brands b ON p.brand_id = b.id
                                    WHERE pv.product_id = :pid");
        $stmt->execute(['pid' => $parentId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Calculates stock of a variant SKU, summing up only allowed warehouses and treating negatives as 0.
     */
    private function calculateSkuStock(string $sku): int {
        $inv = $this->inventoryRepository->getInventoryBySku($sku);
        $stock = 0;
        if ($inv) {
            foreach ($inv as $warehouseInv) {
                $whId = (int)$warehouseInv['warehouse_id'];
                if (!defined('ALLOWED_WOO_WAREHOUSES') || in_array($whId, ALLOWED_WOO_WAREHOUSES)) {
                    $stock += (int)$warehouseInv['quantity'];
                }
            }
        }
        return max(0, $stock);
    }

    /**
     * Consolidates variant ranges (min/max prices) and options.
     */
    private function consolidateData($variants, $currentVariant) {
        $master = $currentVariant;
        $colors = [];
        $sizes = [];
        $totalStock = 0;
        $minPrice = 999999999.0;
        $maxPrice = 0.0;

        $minWholesale = 999999999.0;
        $maxWholesale = 0.0;

        foreach ($variants as $v) {
            if (!empty($v['color_name'])) $colors[] = $v['color_name'];
            if (!empty($v['size'])) $sizes[] = $v['size'];
            
            $totalStock += $this->calculateSkuStock($v['sku']);
            
            $price = (float)$v['base_selling_price'];
            if ($price > 0) {
                if ($price < $minPrice) $minPrice = $price;
                if ($price > $maxPrice) $maxPrice = $price;
            }

            $wPrice = (float)$v['wholesale_selling_price'];
            if ($wPrice > 0) {
                if ($wPrice < $minWholesale) $minWholesale = $wPrice;
                if ($wPrice > $maxWholesale) $maxWholesale = $wPrice;
            }
        }

        $master['consolidated_colors'] = array_unique($colors);
        $master['consolidated_sizes'] = array_unique($sizes);
        $master['stock_quantity'] = $totalStock; 
        
        $master['min_price'] = ($minPrice < 999999999.0) ? $minPrice : 0.0;
        $master['max_price'] = $maxPrice;

        $master['min_wholesale_price'] = ($minWholesale < 999999999.0) ? $minWholesale : 0.0;
        $master['max_wholesale_price'] = $maxWholesale;

        if ($minPrice < $maxPrice) {
            $master['price_display'] = number_format($minPrice) . ' تا ' . number_format($maxPrice);
        } elseif ($maxPrice > 0) {
            $master['price_display'] = number_format($maxPrice);
        } else {
            $master['price_display'] = '0';
        }

        return $master;
    }

    private function checkRuleMatch($rule, $data) {
        $val = $rule['rule_value'];
        switch ($rule['rule_type']) {
            case 'CATEGORY':
                return isset($data['category_id']) && $data['category_id'] == $val;
            case 'SALES_TYPE':
                return isset($data['sales_type']) && $data['sales_type'] === $val;
            case 'BRAND':
                return (isset($data['brand_id']) && $data['brand_id'] == $val) || 
                       (isset($data['brand_name']) && stripos($data['brand_name'], $val) !== false);
            case 'TAG':
                return isset($data['tags']) && is_array($data['tags']) && in_array($val, $data['tags']);
            default:
                return false;
        }
    }

    private function extractPhotoUrls($wooResponse, $sku, $limit = 4, $productId = null) {
        $urls = [];

        // اگر شناسه محصول پدر (product_id) وجود داشته باشد، تصاویر تمام واریانت‌های آن را جمع‌آوری می‌کنیم
        if (!empty($productId)) {
            try {
                $stmt = $this->db->prepare("SELECT sku FROM product_variants WHERE product_id = :pid");
                $stmt->execute(['pid' => $productId]);
                $skus = $stmt->fetchAll(PDO::FETCH_COLUMN);
                
                if (!empty($skus)) {
                    $placeholders = implode(',', array_fill(0, count($skus), '?'));
                    $stmtImgs = $this->db->prepare("
                        SELECT DISTINCT image_url 
                        FROM product_images 
                        WHERE sku IN ($placeholders) 
                        ORDER BY sort_order ASC 
                        LIMIT ?
                    ");
                    foreach ($skus as $idx => $s) {
                        $stmtImgs->bindValue($idx + 1, $s);
                    }
                    $stmtImgs->bindValue(count($skus) + 1, $limit, PDO::PARAM_INT);
                    $stmtImgs->execute();
                    $urls = $stmtImgs->fetchAll(PDO::FETCH_COLUMN);
                    
                    if (!empty($urls)) {
                        return $urls;
                    }
                }
            } catch (Exception $e) {
                error_log("Failed to extract photo URLs by product_id {$productId}: " . $e->getMessage());
            }
        }

        if (!empty($sku)) {
            $dbImages = $this->productImageRepository->getImages($sku, $limit);
            if (!empty($dbImages)) {
                return $dbImages;
            }
        }

        if (!empty($wooResponse['images'])) {
            foreach ($wooResponse['images'] as $img) {
                if (isset($img['src'])) {
                    $urls[] = $img['src'];
                    if (count($urls) >= $limit) break;
                }
            }
        }
        
        return $urls;
    }
}