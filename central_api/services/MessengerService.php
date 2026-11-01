<?php
// E:\proje\my_api\central_api\services\MessengerService.php

class MessengerService {
    private string $tgRelayUrl;
    private string $tgRelaySecret;
    private string $tgBotToken;
    private string $tgDefaultChatId;

    private string $baleBotToken;
    private string $baleDefaultChatId;

    private string $eitaaApiToken;
    private string $eitaaDefaultChatId;

    private string $rubikaBotToken;
    private string $rubikaDefaultChatId;

    public function __construct() {
        // Load configurations
        $this->tgRelayUrl = defined('TELEGRAM_RELAY_URL') ? TELEGRAM_RELAY_URL : '';
        $this->tgRelaySecret = defined('TELEGRAM_RELAY_SECRET') ? TELEGRAM_RELAY_SECRET : '';
        $this->tgBotToken = defined('TELEGRAM_BOT_TOKEN') ? TELEGRAM_BOT_TOKEN : '';
        $this->tgDefaultChatId = defined('TELEGRAM_CHAT_ID') ? TELEGRAM_CHAT_ID : '';

        $this->baleBotToken = defined('BALE_BOT_TOKEN') ? BALE_BOT_TOKEN : '';
        $this->baleDefaultChatId = defined('BALE_NOTIFICATION_CHAT_ID') ? BALE_NOTIFICATION_CHAT_ID : '';

        $this->eitaaApiToken = defined('EITAA_API_TOKEN') ? EITAA_API_TOKEN : '';
        $this->eitaaDefaultChatId = defined('EITAA_NOTIFICATION_CHAT_ID') ? EITAA_NOTIFICATION_CHAT_ID : '';

        $this->rubikaBotToken = defined('RUBIKA_BOT_TOKEN') ? RUBIKA_BOT_TOKEN : '';
        $this->rubikaDefaultChatId = defined('RUBIKA_NOTIFICATION_CHAT_ID') ? RUBIKA_NOTIFICATION_CHAT_ID : '';
    }

    /**
     * Sends a text message to a specific messenger.
     */
    public function sendMessage($message, $chatId = null, $type = 'telegram', $parseMode = 'HTML', ?array $keyboard = null) {
        $chatId = $chatId ?? $this->getDefaultChatId($type);

        if ($type === 'telegram') {
            $payload = [
                'method' => 'sendMessage',
                'chat_id' => $chatId,
                'text' => $message,
                'parse_mode' => $parseMode
            ];
            if ($keyboard) {
                $payload['reply_markup'] = $keyboard;
            }
            return $this->_sendTelegramRequest($payload);
        }

        if ($type === 'bale' || $type === 'rubika') {
            $token = ($type === 'bale') ? $this->baleBotToken : $this->rubikaBotToken;
            $baseUrl = ($type === 'bale') 
                ? "https://tapi.bale.ai/bot{$token}/sendMessage"
                : "https://botapi.rubika.ir/v3/{$token}/sendMessage";
            
            // Rubika API does not support HTML correctly, so we must strip tags
            if ($type === 'rubika' && $parseMode === 'HTML') {
                $message = strip_tags(str_replace(['<br>', '<br/>', '</p>'], "\n", $message));
                $parseMode = null; 
            }

            $payload = [
                'chat_id' => $chatId,
                'text' => $message
            ];
            if ($parseMode) {
                $payload['parse_mode'] = $parseMode;
            }
            if ($keyboard) {
                if ($type === 'rubika') {
                    // Rubika does not support keyboards in channels or groups (causes INVALID_INPUT error)
                    $isUserChat = !(strpos((string)$chatId, 'c') === 0 || strpos((string)$chatId, 'g') === 0);
                    if ($isUserChat) {
                        $rubikaKeyboard = $this->_convertTelegramKeyboardToRubika($keyboard);
                        if ($rubikaKeyboard) {
                            $payload = array_merge($payload, $rubikaKeyboard);
                        }
                    }
                } else {
                    $payload['reply_markup'] = $keyboard;
                }
            }
            return $this->_sendDirectJsonRequest($baseUrl, $payload);
        }

        if ($type === 'eitaa') {
            // EitaaYar sendMessage method
            $url = "https://eitaayar.ir/api/{$this->eitaaApiToken}/sendMessage";
            $payload = [
                'chat_id' => $chatId,
                'text' => $message,
                'pin' => 0
            ];
            // Eitaa doesn't support HTML markup in the same Telegram format sometimes or keyboards, 
            // but EitaaYar supports simple HTML. We send payload as post fields.
            return $this->_sendEitaaRequest($url, $payload);
        }

        return ['success' => false, 'error' => "Unsupported messenger type: {$type}"];
    }

    /**
     * Sends a single photo.
     * For Bale/Rubika: uses local file download + upload to avoid issues with Persian URLs and WebP.
     */
    public function sendPhoto($photoUrl, $caption = '', $chatId = null, $type = 'telegram', $parseMode = 'HTML', ?array $keyboard = null) {
        $chatId = $chatId ?? $this->getDefaultChatId($type);

        if ($type === 'telegram') {
            $payload = [
                'method' => 'sendPhoto',
                'chat_id' => $chatId,
                'photo' => $photoUrl,
                'caption' => $caption,
                'parse_mode' => $parseMode
            ];
            if ($keyboard) {
                $payload['reply_markup'] = $keyboard;
            }
            return $this->_sendTelegramRequest($payload);
        }

        if ($type === 'bale' || $type === 'rubika') {
            $token = ($type === 'bale') ? $this->baleBotToken : $this->rubikaBotToken;
            
            // Rubika API does not support HTML properly, so we strip tags for the caption
            $finalCaption = $caption;
            $finalParseMode = $parseMode;
            if ($type === 'rubika') {
                $finalCaption = strip_tags(str_replace(['<br>', '<br/>', '</p>'], "\n", $caption));
                $finalParseMode = 'Text'; 
            }

            // ۱. تلاش اول: ارسال تصویر فیزیکی لوکال (پایدارترین حالت در صورت کشش سرور پیام‌رسان)
            if ($type === 'rubika') {
                $res = $this->_sendRubikaFileUpload($token, $photoUrl, $finalCaption, $chatId, $keyboard);
            } else {
                $baseUrl = "https://tapi.bale.ai/bot{$token}/sendPhoto";
                $res = $this->_sendBaleRubikaFileUpload($baseUrl, $photoUrl, $finalCaption, $chatId, $finalParseMode, $keyboard);
            }
            
            // ۲. خودترمیمی خودکار (Self-Healing Fallback): فقط برای پیام‌رسان روبیکا
            // چون روبیکا HTML را نمی‌فهمد، لینک مخفی ارسال نمی‌کنیم و فقط یک متن تمیز حاوی لینک مستقیم خرید/عکس می‌فرستیم
            if (!$res['success'] && $type === 'rubika') {
                $errorMsg = $res['error'] ?? 'Unknown Error';
                error_log("MessengerService: sendPhoto failed for Rubika (Error: {$errorMsg}). Retrying via Plain Text fallback...");
                
                // ارسال متن تمیز بدون عکس (چون آپلود عکس در روبیکا با شکست مواجه شده است)
                $fallbackMessage = "🖼 <b>تصویر محصول:</b>\n" . $photoUrl . "\n\n" . $finalCaption;
                $fallbackMessage = strip_tags($fallbackMessage); // اطمینان صد در صد از حذف تگ‌ها
                
                $fallbackRes = $this->sendMessage($fallbackMessage, $chatId, $type, null, $keyboard);
                
                if ($fallbackRes['success']) {
                    error_log("MessengerService: Fallback Plain Text message sent successfully to Rubika! ✅");
                    return [
                        'success' => true,
                        'data' => $fallbackRes['data'] ?? [],
                        'was_fallback' => true,
                        'original_error' => $errorMsg
                    ];
                }
            }
            
            return $res;
        }

        if ($type === 'eitaa') {
            // EitaaYar requires file upload. We download the photo locally, send it, and delete it.
            $url = "https://eitaayar.ir/api/{$this->eitaaApiToken}/sendFile";
            return $this->_sendEitaaFileRequest($url, $photoUrl, $caption, $chatId);
        }

        return ['success' => false, 'error' => "Unsupported messenger type: {$type}"];
    }

    /**
     * Sends an album of photos.
     */
    public function sendAlbum(array $photoUrls, $caption = '', $chatId = null, $type = 'telegram', $parseMode = 'HTML') {
        $chatId = $chatId ?? $this->getDefaultChatId($type);

        if (empty($photoUrls)) {
            return ['success' => false, 'error' => 'Photo URLs array is empty.'];
        }

        // Telegram supports media groups via relay
        if ($type === 'telegram') {
            $media = [];
            foreach ($photoUrls as $index => $url) {
                $item = [
                    'type' => 'photo',
                    'media' => $url
                ];
                if ($index === 0 && !empty($caption)) {
                    $item['caption'] = $caption;
                    $item['parse_mode'] = $parseMode;
                }
                $media[] = $item;
            }

            $payload = [
                'method' => 'sendMediaGroup',
                'chat_id' => $chatId,
                'media' => $media
            ];
            return $this->_sendTelegramRequest($payload);
        }

        // پیام‌رسان بله (Bale): ارسال کل عکس‌ها به صورت یک آلبوم/گالری واحد متصل به هم (sendMediaGroup)
        if ($type === 'bale') {
            // ۱. تلاش اول: ارسال به صورت JSON با لینک‌های مستقیم URL (پایدارترین و سبک‌ترین حالت بدون سربار آپلود)
            $mediaUrls = [];
            $canUseUrlMethod = true;
            
            foreach ($photoUrls as $url) {
                $publicUrl = self::_localPathToUrl($url);
                if ($publicUrl) {
                    $mediaUrls[] = $publicUrl;
                } else {
                    $canUseUrlMethod = false;
                    break;
                }
            }
            
            if ($canUseUrlMethod && !empty($mediaUrls)) {
                $media = [];
                foreach ($mediaUrls as $index => $url) {
                    $item = [
                        'type' => 'photo',
                        'media' => $url
                    ];
                    if ($index === 0 && !empty($caption)) {
                        $item['caption'] = $caption;
                        $item['parse_mode'] = $parseMode;
                    }
                    $media[] = $item;
                }
                
                $payload = [
                    'chat_id' => $chatId,
                    'media' => $media
                ];
                
                $apiUrl = "https://tapi.bale.ai/bot{$this->baleBotToken}/sendMediaGroup";
                $res = $this->_sendDirectJsonRequest($apiUrl, $payload);
                
                if ($res['success']) {
                    error_log("MessengerService: Bale sendMediaGroup succeeded via JSON URL method! ✅");
                    return $res;
                } else {
                    $errorMsg = $res['error'] ?? 'Unknown Error';
                    error_log("MessengerService: Bale sendMediaGroup via JSON URL failed: {$errorMsg}. Trying multipart upload fallback...");
                }
            }
            
            // ۲. تلاش دوم (Fallback): ارسال به صورت فایل‌های فیزیکی لوکال (Multipart Upload)
            $tempDir = __DIR__ . '/../temp';
            if (!is_dir($tempDir)) {
                @mkdir($tempDir, 0755, true);
            }
            
            $media = [];
            $postFields = [
                'chat_id' => $chatId
            ];
            
            $tempFiles = [];
            $processedCount = 0;
            
            foreach ($photoUrls as $index => $url) {
                // پیدا کردن تصویر به صورت محلی یا دانلود
                $localPath = self::_urlToLocalPath($url);
                $tempFile = null;
                
                if ($localPath && file_exists($localPath)) {
                    $extension = strtolower(pathinfo($localPath, PATHINFO_EXTENSION) ?: 'jpg');
                    $tempFile = $tempDir . '/bale_alb_' . uniqid() . '.' . $extension;
                    copy($localPath, $tempFile);
                } elseif (file_exists($url)) {
                    $extension = strtolower(pathinfo($url, PATHINFO_EXTENSION) ?: 'jpg');
                    $tempFile = $tempDir . '/bale_alb_' . uniqid() . '.' . $extension;
                    copy($url, $tempFile);
                } else {
                    $extension = strtolower(pathinfo(parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
                    if (empty($extension)) $extension = 'jpg';
                    $tempFile = $tempDir . '/bale_alb_' . uniqid() . '.' . $extension;
                    
                    $fileContent = self::_downloadImage($url);
                    if ($fileContent !== false) {
                        file_put_contents($tempFile, $fileContent);
                    } else {
                        continue; // اگر دانلود نشد این تصویر را رد کن
                    }
                }
                
                // تبدیل فایل WebP به JPEG (چون پیام‌رسان‌ها در آلبوم WebP قبول نمی‌کنند)
                $actualExt = strtolower(pathinfo($tempFile, PATHINFO_EXTENSION));
                if ($actualExt === 'webp' && function_exists('imagecreatefromwebp')) {
                    $jpegPath = $tempDir . '/bale_conv_' . uniqid() . '.jpg';
                    $img = @imagecreatefromwebp($tempFile);
                    if ($img) {
                        imagejpeg($img, $jpegPath, 90);
                        imagedestroy($img);
                        if (file_exists($tempFile)) {
                            @unlink($tempFile);
                        }
                        $tempFile = $jpegPath;
                    }
                }
                
                $tempFiles[] = $tempFile;
                
                $fieldName = "photo_" . $processedCount;
                $mimeType = @mime_content_type($tempFile) ?: 'image/jpeg';
                $postFields[$fieldName] = new CURLFile($tempFile, $mimeType, basename($tempFile));
                
                $mediaItem = [
                    'type' => 'photo',
                    'media' => "attach://" . $fieldName
                ];
                
                // فقط تصویر اول کپشن و مشخصات را داشته باشد تا آلبوم یک متن واحد بگیرد
                if ($processedCount === 0 && !empty($caption)) {
                    $mediaItem['caption'] = $caption;
                    $mediaItem['parse_mode'] = $parseMode;
                }
                
                $media[] = $mediaItem;
                $processedCount++;
                
                if ($processedCount >= 10) break; // تلگرام و بله حداکثر ۱۰ عکس در هر آلبوم اجازه می‌دهند
            }
            
            if (empty($media)) {
                return ['success' => false, 'error' => 'هیچ عکسی برای آلبوم بله پردازش نشد.'];
            }
            
            $postFields['media'] = json_encode($media);
            
            $apiUrl = "https://tapi.bale.ai/bot{$this->baleBotToken}/sendMediaGroup";
            
            $ch = curl_init($apiUrl);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $postFields);
            curl_setopt($ch, CURLOPT_TIMEOUT, 45);
            
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            curl_close($ch);
            
            // پاکسازی فوری فایل‌های موقت
            foreach ($tempFiles as $file) {
                if (file_exists($file)) {
                    @unlink($file);
                }
            }
            
            $decoded = json_decode($response, true);
            if (!$error && $httpCode >= 200 && $httpCode < 300 && isset($decoded['ok']) && $decoded['ok'] === true) {
                return ['success' => true, 'data' => $decoded['result'] ?? []];
            } else {
                $errorMsg = $decoded['description'] ?? $error ?? 'Unknown Error';
                error_log("MessengerService: Bale sendMediaGroup multipart failed: {$errorMsg}. Falling back to one-by-one.");
                // ۳. تلاش سوم (Fallback آخر): در صورت بروز خطا در متد آلبوم، به حالت ارسال تکی تک‌تک تصاویر سوئیچ می‌کنیم تا فرآیند خراب نشود
                $success = false;
                $dataList = [];
                $lastError = 'No photos sent.';
                foreach ($photoUrls as $index => $url) {
                    $cap = ($index === 0) ? $caption : '';
                    $res = $this->sendPhoto($url, $cap, $chatId, 'bale', $parseMode);
                    if ($res['success']) {
                        $success = true;
                        $dataList[] = $res['data'];
                    } else {
                        $lastError = $res['error'] ?? 'Bale single photo upload failed.';
                    }
                    if ($index < count($photoUrls) - 1) {
                        usleep(500000);
                    }
                }
                return ['success' => $success, 'data' => $dataList, 'error' => $success ? null : $lastError];
            }
        }

        // پیام‌رسان روبیکا (Rubika): به صورت پیش‌فرض تکی ارسال می‌کند (متد آلبوم فیزیکی در روبیکا پشتیبانی نمی‌شود)
        if ($type === 'rubika') {
            $success = false;
            $dataList = [];
            $lastError = 'No photos sent.';
            foreach ($photoUrls as $index => $url) {
                $cap = ($index === 0) ? $caption : '';
                $res = $this->sendPhoto($url, $cap, $chatId, 'rubika', $parseMode);
                if ($res['success']) {
                    $success = true;
                    $dataList[] = $res['data'];
                } else {
                    $lastError = $res['error'] ?? 'Rubika single photo upload failed.';
                }
                if ($index < count($photoUrls) - 1) {
                    usleep(500000);
                }
            }
            return ['success' => $success, 'data' => $dataList, 'error' => $success ? null : $lastError];
        }

        if ($type === 'eitaa') {
            // Eitaa doesn't support albums (MediaGroup). 
            $success = false;
            $dataList = [];
            $lastError = 'No photos sent.';
            foreach ($photoUrls as $index => $url) {
                $cap = ($index === 0) ? $caption : '';
                $res = $this->sendPhoto($url, $cap, $chatId, 'eitaa');
                if ($res['success']) {
                    $success = true;
                    $dataList[] = $res['data'];
                } else {
                    $lastError = $res['error'] ?? 'Eitaa single photo upload failed.';
                }
                if ($index < count($photoUrls) - 1) {
                    usleep(500000);
                }
            }
            return ['success' => $success, 'data' => $dataList, 'error' => $success ? null : $lastError];
        }

        return ['success' => false, 'error' => "Unsupported messenger type: {$type}"];
    }

    /**
     * Deletes a message.
     */
    public function deleteMessage($messageId, $chatId = null, $type = 'telegram') {
        $chatId = $chatId ?? $this->getDefaultChatId($type);

        if ($type === 'telegram') {
            $payload = [
                'method' => 'deleteMessage',
                'chat_id' => $chatId,
                'message_id' => $messageId
            ];
            return $this->_sendTelegramRequest($payload);
        }

        if ($type === 'bale' || $type === 'rubika') {
            $token = ($type === 'bale') ? $this->baleBotToken : $this->rubikaBotToken;
            $url = ($type === 'bale') 
                ? "https://tapi.bale.ai/bot{$token}/deleteMessage"
                : "https://botapi.rubika.ir/v3/{$token}/deleteMessage";
            
            $payload = [
                'chat_id' => $chatId,
                'message_id' => $messageId
            ];
            $result = $this->_sendDirectJsonRequest($url, $payload);
            
            // Rubika's deleteMessage API is unreliable and often returns errors even for valid requests.
            // Treat Rubika delete failures as soft-success to prevent blocking the queue.
            if (!$result['success'] && $type === 'rubika') {
                $errDetail = $result['error'] ?? 'Unknown';
                error_log("MessengerService: Rubika deleteMessage failed for message_id {$messageId} (Error: {$errDetail}). Treating as soft-success to unblock queue.");
                return ['success' => true, 'message' => "Rubika delete soft-failed: {$errDetail}", 'was_soft_fail' => true];
            }
            
            return $result;
        }

        if ($type === 'eitaa') {
            // Eitaa doesn't support deleting messages. Return successful mock to prevent crashes.
            return ['success' => true, 'message' => 'Delete message ignored (not supported by Eitaa).'];
        }

        return ['success' => false, 'error' => "Unsupported messenger type: {$type}"];
    }

    /**
     * Edits the text of a message.
     */
    public function editMessageText($messageId, $text, $chatId = null, $type = 'telegram', ?array $keyboard = null, $parseMode = 'HTML') {
        $chatId = $chatId ?? $this->getDefaultChatId($type);

        if ($type === 'telegram') {
            $payload = [
                'method' => 'editMessageText',
                'chat_id' => $chatId,
                'message_id' => $messageId,
                'text' => $text,
                'parse_mode' => $parseMode
            ];
            if ($keyboard) {
                $payload['reply_markup'] = $keyboard;
            }
            return $this->_sendTelegramRequest($payload);
        }

        if ($type === 'bale' || $type === 'rubika') {
            $token = ($type === 'bale') ? $this->baleBotToken : $this->rubikaBotToken;
            $url = ($type === 'bale') 
                ? "https://tapi.bale.ai/bot{$token}/editMessageText"
                : "https://botapi.rubika.ir/v3/{$token}/editMessageText";
            
            if ($type === 'rubika' && $parseMode === 'HTML') {
                $text = strip_tags(str_replace(['<br>', '<br/>', '</p>'], "\n", $text));
                $parseMode = null;
            }

            $payload = [
                'chat_id' => $chatId,
                'message_id' => $messageId,
                'text' => $text
            ];
            if ($parseMode) {
                $payload['parse_mode'] = $parseMode;
            }
            if ($keyboard) {
                if ($type === 'rubika') {
                    // Rubika does not support keyboards in channels or groups (causes INVALID_INPUT error)
                    $isUserChat = !(strpos((string)$chatId, 'c') === 0 || strpos((string)$chatId, 'g') === 0);
                    if ($isUserChat) {
                        $rubikaKeyboard = $this->_convertTelegramKeyboardToRubika($keyboard);
                        if ($rubikaKeyboard) {
                            $payload = array_merge($payload, $rubikaKeyboard);
                        }
                    }
                } else {
                    $payload['reply_markup'] = $keyboard;
                }
            }
            return $this->_sendDirectJsonRequest($url, $payload);
        }

        if ($type === 'eitaa') {
            // Eitaa doesn't support editing text. Return failure or ignore.
            return ['success' => false, 'error' => 'Edit message is not supported by Eitaa.'];
        }

        return ['success' => false, 'error' => "Unsupported messenger type: {$type}"];
    }

    /**
     * Answers a callback query (stops the loading spinner in Telegram/Bale/Rubika).
     */
    public function answerCallbackQuery($callbackQueryId, $text = '', $showAlert = false, $type = 'telegram') {
        if (empty($callbackQueryId)) {
            return ['success' => false, 'error' => 'Callback query ID is empty.'];
        }

        if ($type === 'telegram') {
            $payload = [
                'method' => 'answerCallbackQuery',
                'callback_query_id' => $callbackQueryId,
                'text' => $text,
                'show_alert' => $showAlert
            ];
            return $this->_sendTelegramRequest($payload);
        }

        if ($type === 'bale' || $type === 'rubika') {
            $token = ($type === 'bale') ? $this->baleBotToken : $this->rubikaBotToken;
            $url = ($type === 'bale') 
                ? "https://tapi.bale.ai/bot{$token}/answerCallbackQuery"
                : "https://botapi.rubika.ir/v3/{$token}/answerCallbackQuery";
            
            $payload = [
                'callback_query_id' => $callbackQueryId,
                'text' => $text,
                'show_alert' => $showAlert
            ];
            return $this->_sendDirectJsonRequest($url, $payload);
        }

        return ['success' => false];
    }

    /**
     * Edits the caption of a media message.
     */
    public function editMessageCaption($messageId, $caption, $chatId = null, $type = 'telegram', $parseMode = 'HTML', ?array $keyboard = null) {
        $chatId = $chatId ?? $this->getDefaultChatId($type);

        if ($type === 'telegram') {
            $payload = [
                'method' => 'editMessageCaption',
                'chat_id' => $chatId,
                'message_id' => $messageId,
                'caption' => $caption,
                'parse_mode' => $parseMode
            ];
            if ($keyboard) {
                $payload['reply_markup'] = $keyboard;
            }
            return $this->_sendTelegramRequest($payload);
        }

        if ($type === 'bale' || $type === 'rubika') {
            $token = ($type === 'bale') ? $this->baleBotToken : $this->rubikaBotToken;
            $url = ($type === 'bale') 
                ? "https://tapi.bale.ai/bot{$token}/editMessageCaption"
                : "https://botapi.rubika.ir/v3/{$token}/editMessageCaption";
            
            if ($type === 'rubika' && $parseMode === 'HTML') {
                $caption = strip_tags(str_replace(['<br>', '<br/>', '</p>'], "\n", $caption));
                $parseMode = null;
            }

            $payload = [
                'chat_id' => $chatId,
                'message_id' => $messageId,
                'caption' => $caption
            ];
            if ($parseMode) {
                $payload['parse_mode'] = $parseMode;
            }
            if ($keyboard) {
                if ($type === 'rubika') {
                    // Rubika does not support keyboards in channels or groups (causes INVALID_INPUT error)
                    $isUserChat = !(strpos((string)$chatId, 'c') === 0 || strpos((string)$chatId, 'g') === 0);
                    if ($isUserChat) {
                        $rubikaKeyboard = $this->_convertTelegramKeyboardToRubika($keyboard);
                        if ($rubikaKeyboard) {
                            $payload = array_merge($payload, $rubikaKeyboard);
                        }
                    }
                } else {
                    $payload['reply_markup'] = $keyboard;
                }
            }
            return $this->_sendDirectJsonRequest($url, $payload);
        }

        if ($type === 'eitaa') {
            // Eitaa doesn't support editing caption.
            return ['success' => false, 'error' => 'Edit caption is not supported by Eitaa.'];
        }

        return ['success' => false, 'error' => "Unsupported messenger type: {$type}"];
    }

    /**
     * Get default chat ID from config.
     */
    private function getDefaultChatId(string $type): string {
        switch ($type) {
            case 'telegram': return $this->tgDefaultChatId;
            case 'bale': return $this->baleDefaultChatId;
            case 'eitaa': return $this->eitaaDefaultChatId;
            case 'rubika': return $this->rubikaDefaultChatId;
            default: return '';
        }
    }

    // ──────────────────────────────────────────────
    //  PRIVATE CURL REQUEST METHODS
    // ──────────────────────────────────────────────

    /**
     * Sends request to Telegram via Relay.
     */
    private function _sendTelegramRequest(array $payload) {
        if (empty($this->tgRelayUrl) || empty($this->tgBotToken)) {
            return ['success' => false, 'error' => 'Telegram configuration is missing.'];
        }
        if (empty($payload['chat_id'])) {
            return ['success' => false, 'error' => 'Chat ID is missing.'];
        }

        $method = $payload['method'] ?? 'sendMessage';
        unset($payload['method']);

        $ch = curl_init($this->tgRelayUrl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'X-RELAY-SECRET: ' . $this->tgRelaySecret,
            'X-Bot-Token: ' . $this->tgBotToken,
            'X-Telegram-Method: ' . $method
        ]);
        curl_setopt($ch, CURLOPT_TIMEOUT, 20);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($error) {
            error_log("MessengerService Telegram Relay CURL Error: $error | Payload: " . json_encode($payload, JSON_UNESCAPED_UNICODE));
            return ['success' => false, 'error' => 'Curl Error: ' . $error];
        }

        $decoded = json_decode($response, true);
        if ($httpCode >= 200 && $httpCode < 300 && isset($decoded['ok']) && $decoded['ok'] === true) {
            return ['success' => true, 'data' => $decoded['result']];
        } else {
            $err = $decoded['description'] ?? 'Telegram API Error';
            $rawResp = is_array($decoded) ? json_encode($decoded, JSON_UNESCAPED_UNICODE) : $response;
            error_log("MessengerService Telegram API Error: Code $httpCode | Error: $err | Payload: " . json_encode($payload, JSON_UNESCAPED_UNICODE) . " | Response: $rawResp");
            return ['success' => false, 'error' => $err, 'response' => $decoded ?? $response];
        }
    }

    /**
     * Sends a direct JSON request to Bale or Rubika (Direct connection from Iran host).
     */
    private function _sendDirectJsonRequest(string $url, array $payload) {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        curl_setopt($ch, CURLOPT_TIMEOUT, 20);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($error) {
            error_log("MessengerService CURL Error for URL $url: $error | Payload: " . json_encode($payload, JSON_UNESCAPED_UNICODE));
            return ['success' => false, 'error' => 'Curl Error: ' . $error];
        }

        $decoded = json_decode($response, true);
        $isOk = ($httpCode >= 200 && $httpCode < 300) && 
                ((isset($decoded['ok']) && $decoded['ok'] === true) || 
                 (isset($decoded['status']) && strtoupper($decoded['status']) === 'OK'));

        if ($isOk) {
            $data = $decoded['result'] ?? $decoded['data'] ?? [];
            return ['success' => true, 'data' => $data];
        } else {
            $err = $decoded['description'] ?? $decoded['message'] ?? 'API Error';
            $rawResp = is_array($decoded) ? json_encode($decoded, JSON_UNESCAPED_UNICODE) : $response;
            error_log("MessengerService API Error for URL $url: Code $httpCode | Error: $err | Payload: " . json_encode($payload, JSON_UNESCAPED_UNICODE) . " | Response: $rawResp");
            return ['success' => false, 'error' => $err, 'response' => $decoded ?? $response];
        }
    }

    /**
     * Sends a direct HTTP Post request to EitaaYar API.
     */
    private function _sendEitaaRequest(string $url, array $fields) {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($fields));
        curl_setopt($ch, CURLOPT_TIMEOUT, 25);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($error) {
            return ['success' => false, 'error' => 'Curl Error: ' . $error];
        }

        $decoded = json_decode($response, true);
        if ($httpCode >= 200 && $httpCode < 300 && isset($decoded['ok']) && $decoded['ok'] === true) {
            return ['success' => true, 'data' => $decoded['result'] ?? []];
        } else {
            return ['success' => false, 'error' => $decoded['description'] ?? 'EitaaYar Error', 'response' => $decoded ?? $response];
        }
    }

    /**
     * Handles file download and upload to EitaaYar using CURLFile.
     */
    private function _sendEitaaFileRequest(string $url, string $fileUrl, string $caption, string $chatId) {
        $tempDir = __DIR__ . '/../temp';
        if (!is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }

        // Try to resolve URL to local file path first
        $localPath = self::_urlToLocalPath($fileUrl);
        
        if ($localPath && file_exists($localPath)) {
            // Read directly from filesystem — fast and reliable
            $tempFile = $tempDir . '/eitaa_temp_' . uniqid() . '.' . strtolower(pathinfo($localPath, PATHINFO_EXTENSION) ?: 'jpg');
            copy($localPath, $tempFile);
        } else {
            // Fallback: Download via HTTP (with URL-encoding for Persian filenames)
            $extension = pathinfo(parse_url($fileUrl, PHP_URL_PATH), PATHINFO_EXTENSION);
            if (empty($extension)) $extension = 'jpg';
            $tempFile = $tempDir . '/eitaa_temp_' . uniqid() . '.' . $extension;

            $fileContent = self::_downloadImage($fileUrl);
            if ($fileContent === false) {
                return ['success' => false, 'error' => "Failed to download image from: {$fileUrl}"];
            }
            file_put_contents($tempFile, $fileContent);
        }

        // Prepare CURLFile for upload
        $cfile = new CURLFile($tempFile, mime_content_type($tempFile), basename($tempFile));

        $fields = [
            'chat_id' => $chatId,
            'file' => $cfile,
            'caption' => $caption
        ];

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $fields);
        curl_setopt($ch, CURLOPT_TIMEOUT, 35);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if (file_exists($tempFile)) {
            @unlink($tempFile);
        }

        if ($error) {
            return ['success' => false, 'error' => 'Curl Error during upload: ' . $error];
        }

        $decoded = json_decode($response, true);
        if ($httpCode >= 200 && $httpCode < 300 && isset($decoded['ok']) && $decoded['ok'] === true) {
            return ['success' => true, 'data' => $decoded['result'] ?? []];
        } else {
            return ['success' => false, 'error' => $decoded['description'] ?? 'EitaaYar File Upload Error', 'response' => $decoded ?? $response];
        }
    }

    /**
     * Handles Rubika's 2-step media upload (requestSendFile -> upload to storage -> sendFile with file_id).
     */
    private function _sendRubikaFileUpload(string $token, string $photoSource, string $caption, string $chatId, ?array $keyboard = null) {
        $tempDir = __DIR__ . '/../temp';
        if (!is_dir($tempDir)) {
            @mkdir($tempDir, 0755, true);
        }

        $isLocalFile = false;
        $tempFile = null;

        // 1. Check if photoSource is already a local file
        if (file_exists($photoSource)) {
            $isLocalFile = true;
            $tempFile = $photoSource;
        } else {
            // 2. Try to resolve URL to local path
            $localPath = self::_urlToLocalPath($photoSource);

            if ($localPath && file_exists($localPath)) {
                $extension = strtolower(pathinfo($localPath, PATHINFO_EXTENSION) ?: 'jpg');
                $tempFile = $tempDir . '/rubika_temp_' . uniqid() . '.' . $extension;
                copy($localPath, $tempFile);
            } else {
                // 3. Fallback: Download via HTTP
                $extension = strtolower(pathinfo(parse_url($photoSource, PHP_URL_PATH), PATHINFO_EXTENSION));
                if (empty($extension)) $extension = 'jpg';
                $tempFile = $tempDir . '/rubika_temp_' . uniqid() . '.' . $extension;

                $fileContent = self::_downloadImage($photoSource);
                if ($fileContent === false) {
                    return ['success' => false, 'error' => "Failed to download image from: {$photoSource}"];
                }
                file_put_contents($tempFile, $fileContent);
            }
        }

        // 4. Convert WebP to JPEG
        $actualExt = strtolower(pathinfo($tempFile, PATHINFO_EXTENSION));
        if ($actualExt === 'webp' && function_exists('imagecreatefromwebp')) {
            $jpegPath = $tempDir . '/rubika_conv_' . uniqid() . '.jpg';
            $img = @imagecreatefromwebp($tempFile);
            if ($img) {
                imagejpeg($img, $jpegPath, 90);
                imagedestroy($img);
                if (!$isLocalFile && file_exists($tempFile)) {
                    @unlink($tempFile);
                }
                $tempFile = $jpegPath;
                $isLocalFile = false;
            }
        }

        // 5. Step A: requestSendFile
        $reqUrl = "https://botapi.rubika.ir/v3/{$token}/requestSendFile";
        $reqRes = $this->_sendDirectJsonRequest($reqUrl, ['type' => 'Image']);
        if (!$reqRes['success']) {
            if (!$isLocalFile && file_exists($tempFile)) {
                @unlink($tempFile);
            }
            return $reqRes;
        }
        $uploadUrl = $reqRes['data']['upload_url'] ?? '';
        if (empty($uploadUrl)) {
            if (!$isLocalFile && file_exists($tempFile)) {
                @unlink($tempFile);
            }
            return ['success' => false, 'error' => 'No upload_url received from requestSendFile'];
        }

        // 6. Step B: Upload file to uploadUrl using multipart CURL with application/octet-stream
        $mimeType = @mime_content_type($tempFile) ?: 'image/jpeg';
        $extension = strtolower(pathinfo($tempFile, PATHINFO_EXTENSION) ?: 'jpg');
        $cfile = new CURLFile($tempFile, 'application/octet-stream', 'photo_' . time() . '.' . $extension);

        $ch = curl_init($uploadUrl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, ['file' => $cfile]);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        $uploadResponse = curl_exec($ch);
        $uploadHttpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $uploadError = curl_error($ch);
        curl_close($ch);

        if (!$isLocalFile && file_exists($tempFile)) {
            @unlink($tempFile);
        }

        if ($uploadError) {
            return ['success' => false, 'error' => 'Upload Curl Error: ' . $uploadError];
        }

        if ($uploadHttpCode !== 200) {
            return ['success' => false, 'error' => "Upload failed with HTTP Code {$uploadHttpCode}: " . substr($uploadResponse, 0, 200)];
        }

        $uploadDecoded = json_decode($uploadResponse, true);
        $fileId = $uploadDecoded['data']['file_id'] ?? '';
        if (empty($fileId)) {
            return ['success' => false, 'error' => 'Upload succeeded but no file_id returned. Response: ' . $uploadResponse];
        }

        // 7. Step C: Send the message using sendFile
        $sendUrl = "https://botapi.rubika.ir/v3/{$token}/sendFile";
        $payload = [
            'chat_id' => $chatId,
            'file_id' => $fileId,
            'text' => $caption
        ];

        if ($keyboard) {
            // Rubika does not support keyboards in channels or groups
            $isUserChat = !(strpos((string)$chatId, 'c') === 0 || strpos((string)$chatId, 'g') === 0);
            if ($isUserChat) {
                $rubikaKeyboard = $this->_convertTelegramKeyboardToRubika($keyboard);
                if ($rubikaKeyboard) {
                    $payload = array_merge($payload, $rubikaKeyboard);
                }
            }
        }

        return $this->_sendDirectJsonRequest($sendUrl, $payload);
    }

    /**
     * Downloads a photo locally (or uses an already-local file) and uploads it to Bale/Rubika as multipart CURLFile.
     * This avoids issues with Persian filenames in URLs, WebP format not being supported, 
     * and Bale/Rubika servers failing to fetch external URLs.
     * Also converts WebP to JPEG on-the-fly if GD is available.
     */
    private function _sendBaleRubikaFileUpload(string $apiUrl, string $photoSource, string $caption, string $chatId, string $parseMode = 'HTML', ?array $keyboard = null) {
        $tempDir = __DIR__ . '/../temp';
        if (!is_dir($tempDir)) {
            @mkdir($tempDir, 0755, true);
        }

        $isLocalFile = false;
        $tempFile = null;

        // 1. Check if photoSource is already a local file (e.g. from watermark processing)
        if (file_exists($photoSource)) {
            $isLocalFile = true;
            $tempFile = $photoSource;
        } else {
            // 2. Try to resolve URL to local filesystem path (avoids HTTP self-referencing)
            $localPath = self::_urlToLocalPath($photoSource);

            if ($localPath && file_exists($localPath)) {
                // Read directly from filesystem — fast and reliable
                $extension = strtolower(pathinfo($localPath, PATHINFO_EXTENSION) ?: 'jpg');
                $tempFile = $tempDir . '/bale_temp_' . uniqid() . '.' . $extension;
                copy($localPath, $tempFile);
            } else {
                // 3. Fallback: Download via HTTP (with URL-encoding for Persian filenames)
                $extension = strtolower(pathinfo(parse_url($photoSource, PHP_URL_PATH), PATHINFO_EXTENSION));
                if (empty($extension)) $extension = 'jpg';
                $tempFile = $tempDir . '/bale_temp_' . uniqid() . '.' . $extension;

                $fileContent = self::_downloadImage($photoSource);
                if ($fileContent === false) {
                    return ['success' => false, 'error' => "Failed to download image from: {$photoSource}"];
                }
                file_put_contents($tempFile, $fileContent);
            }
        }

        // 4. Convert WebP to JPEG if needed (Bale may not support WebP)
        $actualExt = strtolower(pathinfo($tempFile, PATHINFO_EXTENSION));
        if ($actualExt === 'webp' && function_exists('imagecreatefromwebp')) {
            $jpegPath = $tempDir . '/bale_conv_' . uniqid() . '.jpg';
            $img = @imagecreatefromwebp($tempFile);
            if ($img) {
                imagejpeg($img, $jpegPath, 90);
                imagedestroy($img);
                if (!$isLocalFile && file_exists($tempFile)) {
                    @unlink($tempFile);
                }
                $tempFile = $jpegPath;
                $isLocalFile = false;
            }
        }

        // 5. Prepare multipart CURLFile upload
        $mimeType = @mime_content_type($tempFile) ?: 'image/jpeg';
        $extension = strtolower(pathinfo($tempFile, PATHINFO_EXTENSION) ?: 'jpg');
        // Use clean ASCII filename (e.g. photo_123456.jpg) to avoid Persian character failures on Rubika
        $cfile = new CURLFile($tempFile, $mimeType, 'photo_' . time() . '.' . $extension);

        $fields = [
            'chat_id' => $chatId,
            'photo' => $cfile,
            'caption' => $caption
        ];
        if ($parseMode) {
            $fields['parse_mode'] = $parseMode;
        }
        if ($keyboard) {
            if (str_contains($apiUrl, 'rubika.ir')) {
                // Rubika does not support keyboards in channels or groups (causes INVALID_INPUT error)
                $isUserChat = !(strpos((string)$chatId, 'c') === 0 || strpos((string)$chatId, 'g') === 0);
                if ($isUserChat) {
                    $rubikaKeyboard = $this->_convertTelegramKeyboardToRubika($keyboard);
                    if ($rubikaKeyboard) {
                        foreach ($rubikaKeyboard as $key => $val) {
                            $fields[$key] = is_array($val) ? json_encode($val) : $val;
                        }
                    }
                }
            } else {
                $fields['reply_markup'] = json_encode($keyboard);
            }
        }

        $ch = curl_init($apiUrl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $fields);
        curl_setopt($ch, CURLOPT_TIMEOUT, 35);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        // 6. Clean up temp file (only if we created it, not if it was a pre-existing local file)
        if (!$isLocalFile && file_exists($tempFile)) {
            @unlink($tempFile);
        }

        if ($error) {
            error_log("MessengerService CURL File Upload Error for URL $apiUrl: $error. Photo Source: $photoSource");
            return ['success' => false, 'error' => 'Curl Error during upload: ' . $error];
        }

        $decoded = json_decode($response, true);
        if ($httpCode >= 200 && $httpCode < 300 && isset($decoded['ok']) && $decoded['ok'] === true) {
            return ['success' => true, 'data' => $decoded['result'] ?? []];
        } else {
            $err = $decoded['description'] ?? 'Bale/Rubika File Upload Error';
            $rawResp = is_array($decoded) ? json_encode($decoded, JSON_UNESCAPED_UNICODE) : $response;
            error_log("MessengerService File Upload API Error for URL $apiUrl: Code $httpCode | Error: $err | Photo Source: $photoSource | Response: $rawResp");
            return ['success' => false, 'error' => $err, 'response' => $decoded ?? $response];
        }
    }

    /**
     * Converts a site URL to a local filesystem path.
     * e.g., "https://1dafe.ir/wp-content/uploads/2025/12/image.webp"
     *     → "/home/dafeir/public_html/wp-content/uploads/2025/12/image.webp"
     * 
     * Returns null if the URL doesn't match the site or the local file doesn't exist.
     */
    public static function _urlToLocalPath(string $url): ?string {
        // Get the site's base URL from config
        $siteUrl = defined('WOOCOMMERCE_API_URL') ? rtrim(WOOCOMMERCE_API_URL, '/') : '';
        if (empty($siteUrl)) return null;

        // Check if the URL belongs to our site
        $parsedSite = parse_url($siteUrl);
        $parsedUrl = parse_url($url);
        
        if (!$parsedSite || !$parsedUrl) return null;
        
        $siteHost = $parsedSite['host'] ?? '';
        $urlHost = $parsedUrl['host'] ?? '';
        
        // Strip 'www.' for comparison
        $siteHost = preg_replace('/^www\./', '', $siteHost);
        $urlHost = preg_replace('/^www\./', '', $urlHost);
        
        if ($siteHost !== $urlHost) return null;
        
        // Get the path portion of the URL (URL-decoded for Persian filenames)
        $urlPath = urldecode($parsedUrl['path'] ?? '');
        if (empty($urlPath)) return null;

        // Try DOCUMENT_ROOT first
        if (isset($_SERVER['DOCUMENT_ROOT']) && !empty($_SERVER['DOCUMENT_ROOT'])) {
            $localPath = rtrim($_SERVER['DOCUMENT_ROOT'], '/') . $urlPath;
            if (file_exists($localPath)) return $localPath;
        }

        // Fallback: try known hosting paths
        $knownRoots = [
            '/home/dafeir/public_html',
            '/var/www/html',
            '/var/www/public_html',
        ];
        foreach ($knownRoots as $root) {
            $localPath = $root . $urlPath;
            if (file_exists($localPath)) return $localPath;
        }

        return null;
    }

    /**
     * Converts a local filesystem path to a public site URL.
     * e.g., "/home/dafeir/public_html/central_api/temp/wm_image.jpg"
     *     → "https://1dafe.ir/central_api/temp/wm_image.jpg"
     */
    public static function _localPathToUrl(string $path): ?string {
        // Uniform directory separators
        $path = str_replace('\\', '/', realpath($path) ?: $path);
        
        // If it's already a public URL, return it
        if (preg_match('/^https?:\/\//i', $path)) {
            return $path;
        }
        
        $siteUrl = defined('WOOCOMMERCE_API_URL') ? rtrim(WOOCOMMERCE_API_URL, '/') : '';
        if (empty($siteUrl)) {
            $protocol = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ? 'https' : 'http';
            $host = $_SERVER['HTTP_HOST'] ?? '1dafe.ir';
            $siteUrl = "{$protocol}://{$host}";
        }
        
        $docRoot = null;
        if (isset($_SERVER['DOCUMENT_ROOT']) && !empty($_SERVER['DOCUMENT_ROOT'])) {
            $docRoot = str_replace('\\', '/', realpath($_SERVER['DOCUMENT_ROOT']) ?: $_SERVER['DOCUMENT_ROOT']);
        }
        
        $knownRoots = [
            '/home/dafeir/public_html',
            '/var/www/html',
            '/var/www/public_html',
        ];
        
        if ($docRoot) {
            array_unshift($knownRoots, $docRoot);
        }
        
        foreach ($knownRoots as $root) {
            $root = str_replace('\\', '/', realpath($root) ?: $root);
            if (strpos($path, $root) === 0) {
                $relative = substr($path, strlen($root));
                return $siteUrl . '/' . ltrim($relative, '/');
            }
        }
        
        // Fallback: If we couldn't match a docRoot, try to deduce it by extracting 'central_api'
        $centralApiPos = strrpos($path, '/central_api/');
        if ($centralApiPos !== false) {
            $relative = substr($path, $centralApiPos);
            return $siteUrl . $relative;
        }
        
        return null;
    }

    /**
     * Downloads an image from a URL with proper handling for Persian filenames.
     * First tries the raw URL, then tries with URL-encoded path component.
     * 
     * @param string $url The image URL
     * @return string|false The image contents, or false on failure.
     */
    public static function _downloadImage(string $url) {
        // First try: raw URL (works for ASCII filenames)
        $content = @file_get_contents($url);
        if ($content !== false) return $content;

        // Second try: URL-encode only the filename part (for Persian filenames)
        $parsed = parse_url($url);
        if ($parsed && isset($parsed['path'])) {
            $pathParts = explode('/', $parsed['path']);
            // URL-encode only the last segment (filename)
            $pathParts[count($pathParts) - 1] = rawurlencode(urldecode($pathParts[count($pathParts) - 1]));
            $encodedPath = implode('/', $pathParts);
            
            $encodedUrl = ($parsed['scheme'] ?? 'https') . '://' . ($parsed['host'] ?? '');
            if (isset($parsed['port'])) $encodedUrl .= ':' . $parsed['port'];
            $encodedUrl .= $encodedPath;
            if (isset($parsed['query'])) $encodedUrl .= '?' . $parsed['query'];
            
            $content = @file_get_contents($encodedUrl);
            if ($content !== false) return $content;
        }

        // Third try: use cURL with longer timeout (more resilient than file_get_contents)
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 20);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        $content = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        
        if ($content !== false && $httpCode >= 200 && $httpCode < 300) {
            return $content;
        }

        return false;
    }

    /**
     * Converts a Telegram keyboard structure (inline or reply) to Rubika's keypad structure.
     */
    private function _convertTelegramKeyboardToRubika(?array $keyboard): ?array {
        if (!$keyboard) return null;
        
        // 1. Inline Keyboard mapping
        if (isset($keyboard['inline_keyboard'])) {
            $rubikaRows = [];
            $btnIdCounter = 1;
            foreach ($keyboard['inline_keyboard'] as $row) {
                $rubikaRow = [];
                foreach ($row as $btn) {
                    $rubikaBtn = [
                        'button_text' => $btn['text'] ?? ''
                    ];
                    
                    if (isset($btn['url'])) {
                        // به‌جای دکمه لینک مستقیم که در روبیکا پایدار نیست و توسط کلاینت‌ها نادیده گرفته می‌شود،
                        // آن را به دکمه تعاملی (Simple) تبدیل می‌کنیم و آدرس را درون ID کدگذاری می‌کنیم.
                        $rubikaBtn['type'] = 'Simple';
                        $rubikaBtn['id'] = 'url_' . $btn['url'];
                    } elseif (isset($btn['callback_data'])) {
                        $rubikaBtn['type'] = 'Simple';
                        // مهم: id را برابر callback_data قرار می‌دهیم تا پس از کلیک بتوان آن را شناسایی کرد
                        $rubikaBtn['id'] = $btn['callback_data'];
                    } elseif (isset($btn['copy_text'])) {
                        // CopyTextButton - ساپورت نمی‌شود در روبیکا، به Simple تبدیل می‌کنیم
                        $rubikaBtn['type'] = 'Simple';
                        $rubikaBtn['id'] = 'rbtn_' . $btnIdCounter++;
                    } else {
                        $rubikaBtn['type'] = 'Simple';
                        $rubikaBtn['id'] = 'rbtn_' . $btnIdCounter++;
                    }
                    $rubikaRow[] = $rubikaBtn;
                }
                if (!empty($rubikaRow)) {
                    $rubikaRows[] = ['buttons' => $rubikaRow]; // keypads are rows containing buttons list
                }
            }
            return [
                'inline_keypad' => [
                    'rows' => $rubikaRows
                ]
            ];
        }
        
        // 2. Reply Keyboard mapping
        if (isset($keyboard['keyboard'])) {
            $rubikaRows = [];
            $btnIdCounter = 1;
            foreach ($keyboard['keyboard'] as $row) {
                $rubikaRow = [];
                foreach ($row as $btn) {
                    if (is_string($btn)) {
                        $rubikaRow[] = [
                            'id' => 'rbtn_' . $btnIdCounter++,
                            'type' => 'Simple',
                            'button_text' => $btn
                        ];
                    } elseif (is_array($btn)) {
                        $rubikaBtn = [
                            'button_text' => $btn['text'] ?? ''
                        ];
                        if (!empty($btn['request_contact'])) {
                            $rubikaBtn['type'] = 'AskMyPhoneNumber';
                            $rubikaBtn['id'] = 'phone_' . $btnIdCounter++;
                        } elseif (!empty($btn['request_location'])) {
                            $rubikaBtn['type'] = 'AskMyLocation';
                            $rubikaBtn['id'] = 'loc_' . $btnIdCounter++;
                        } else {
                            $rubikaBtn['type'] = 'Simple';
                            $rubikaBtn['id'] = 'rbtn_' . $btnIdCounter++;
                        }
                        $rubikaRow[] = $rubikaBtn;
                    }
                }
                if (!empty($rubikaRow)) {
                    $rubikaRows[] = ['buttons' => $rubikaRow];
                }
            }
            return [
                'chat_keypad_type' => 'New',
                'chat_keypad' => [
                    'rows' => $rubikaRows,
                    'resize_keyboard' => $keyboard['resize_keyboard'] ?? true,
                    'one_time_keyboard' => $keyboard['one_time_keyboard'] ?? false
                ]
            ];
        }

        // 3. Remove Keyboard mapping
        if (isset($keyboard['remove_keyboard']) && $keyboard['remove_keyboard'] === true) {
            return [
                'chat_keypad_type' => 'Remove'
            ];
        }
        
        return null;
    }
}
