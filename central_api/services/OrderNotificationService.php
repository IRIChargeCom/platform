<?php
// E:\proje\my_api\central_api\services\OrderNotificationService.php

require_once __DIR__ . '/MessengerService.php';
require_once __DIR__ . '/../repositories/OrderRepository.php';
require_once __DIR__ . '/../repositories/OrderItemRepository.php';
require_once __DIR__ . '/../repositories/ProductVariantRepository.php';

class OrderNotificationService {
    private PDO $db;
    private OrderRepository $orderRepository;
    private OrderItemRepository $orderItemRepository;
    private ProductVariantRepository $productVariantRepository;
    private MessengerService $messengerService;

    public function __construct(PDO $db) {
        $this->db = $db;
        $this->orderRepository = new OrderRepository($db);
        $this->orderItemRepository = new OrderItemRepository($db);
        $this->productVariantRepository = new ProductVariantRepository($db);
        $this->messengerService = new MessengerService();
    }

    /**
     * Formats and sends an order notification to all configured managers' chat channels.
     */
    public function notifyOrder(int $orderId, ?stdClass $webhookRawData = null): bool {
        try {
            // 1. Check if already notified to avoid duplicate alerts
            $stmt = $this->db->prepare("SELECT `is_notified`, `total_amount`, `current_status`, `order_date`, `snapp_order_number`, `snapp_buyer_name`, `snapp_delivery_type` FROM `orders` WHERE `id` = :id LIMIT 1");
            $stmt->execute(['id' => $orderId]);
            $orderRow = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$orderRow) {
                error_log("OrderNotificationService: Order #{$orderId} not found in DB.");
                return false;
            }

            if ((int)$orderRow['is_notified'] === 1) {
                error_log("OrderNotificationService: Order #{$orderId} was already notified. Skipping.");
                return true;
            }

            // 2. Fetch order items
            $items = $this->orderItemRepository->findByOrderId($orderId);
            if (empty($items) && $webhookRawData && isset($webhookRawData->line_items)) {
                // If items not yet saved in DB but available in webhook raw data, fallback to raw
                $items = [];
                foreach ($webhookRawData->line_items as $li) {
                    $items[] = [
                        'sku' => $li->sku ?? '',
                        'quantity' => $li->quantity ?? 1,
                        'price_per_item' => $li->price ?? 0
                    ];
                }
            }

            // 3. Format the order message
            $message = $this->formatOrderMessage($orderId, $orderRow, $items, $webhookRawData);

            // 4. Send to all configured messengers
            $notifiedSuccessfully = false;

            // Telegram
            if (defined('TELEGRAM_BOT_TOKEN') && !empty(TELEGRAM_BOT_TOKEN) && defined('TELEGRAM_CHAT_ID') && !empty(TELEGRAM_CHAT_ID)) {
                $res = $this->messengerService->sendMessage($message, TELEGRAM_CHAT_ID, 'telegram');
                if ($res['success']) $notifiedSuccessfully = true;
            }

            // Bale
            if (defined('BALE_BOT_TOKEN') && !empty(BALE_BOT_TOKEN) && defined('BALE_NOTIFICATION_CHAT_ID') && !empty(BALE_NOTIFICATION_CHAT_ID)) {
                $res = $this->messengerService->sendMessage($message, BALE_NOTIFICATION_CHAT_ID, 'bale');
                if ($res['success']) $notifiedSuccessfully = true;
            }

            // Eitaa
            if (defined('EITAA_API_TOKEN') && !empty(EITAA_API_TOKEN) && defined('EITAA_NOTIFICATION_CHAT_ID') && !empty(EITAA_NOTIFICATION_CHAT_ID)) {
                $res = $this->messengerService->sendMessage($message, EITAA_NOTIFICATION_CHAT_ID, 'eitaa');
                if ($res['success']) $notifiedSuccessfully = true;
            }

            // Rubika
            if (defined('RUBIKA_BOT_TOKEN') && !empty(RUBIKA_BOT_TOKEN) && defined('RUBIKA_NOTIFICATION_CHAT_ID') && !empty(RUBIKA_NOTIFICATION_CHAT_ID)) {
                $res = $this->messengerService->sendMessage($message, RUBIKA_NOTIFICATION_CHAT_ID, 'rubika');
                if ($res['success']) $notifiedSuccessfully = true;
            }

            // 5. Send support notification (price-free version with SKU)
            $supportMessage = $this->formatSupportMessage($orderId, $orderRow, $items, $webhookRawData);

            // Telegram Support
            if (defined('TELEGRAM_SUPPORT_CHAT_ID') && !empty(TELEGRAM_SUPPORT_CHAT_ID)) {
                $supRes = $this->messengerService->sendMessage($supportMessage, TELEGRAM_SUPPORT_CHAT_ID, 'telegram');
                if ($supRes['success']) error_log("OrderNotificationService: Support notified via Telegram for Order #{$orderId}");
            }

            // Bale Support
            if (defined('BALE_SUPPORT_CHAT_ID') && !empty(BALE_SUPPORT_CHAT_ID)) {
                $supRes = $this->messengerService->sendMessage($supportMessage, BALE_SUPPORT_CHAT_ID, 'bale');
                if ($supRes['success']) error_log("OrderNotificationService: Support notified via Bale for Order #{$orderId}");
            }

            // Eitaa Support
            if (defined('EITAA_SUPPORT_CHAT_ID') && !empty(EITAA_SUPPORT_CHAT_ID)) {
                $supRes = $this->messengerService->sendMessage($supportMessage, EITAA_SUPPORT_CHAT_ID, 'eitaa');
                if ($supRes['success']) error_log("OrderNotificationService: Support notified via Eitaa for Order #{$orderId}");
            }

            // Rubika Support
            if (defined('RUBIKA_SUPPORT_CHAT_ID') && !empty(RUBIKA_SUPPORT_CHAT_ID)) {
                $supRes = $this->messengerService->sendMessage($supportMessage, RUBIKA_SUPPORT_CHAT_ID, 'rubika');
                if ($supRes['success']) error_log("OrderNotificationService: Support notified via Rubika for Order #{$orderId}");
            }

            // 6. Update DB flag if successfully sent to at least one channel
            if ($notifiedSuccessfully) {
                $upStmt = $this->db->prepare("UPDATE `orders` SET `is_notified` = 1 WHERE `id` = :id");
                $upStmt->execute(['id' => $orderId]);
                error_log("OrderNotificationService: Order #{$orderId} successfully notified and flagged.");
            }

            return $notifiedSuccessfully;

        } catch (Throwable $e) {
            error_log("OrderNotificationService Error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Formats the order notification in standard beautiful Persian layout.
     */
    private function formatOrderMessage(int $orderId, array $orderRow, array $items, ?stdClass $raw = null): string {
        $customerName = "";
        $phone = "";
        
        $bObj = ($raw && isset($raw->billing)) ? (is_object($raw->billing) ? (array)$raw->billing : (array)$raw->billing) : [];
        $sObj = ($raw && isset($raw->shipping)) ? (is_object($raw->shipping) ? (array)$raw->shipping : (array)$raw->shipping) : [];
        $addrSource = !empty($sObj['address_1']) ? $sObj : $bObj;

        if (!empty($bObj['first_name']) || !empty($bObj['last_name'])) {
            $customerName = trim(($bObj['first_name'] ?? '') . ' ' . ($bObj['last_name'] ?? ''));
        }
        if (!empty($bObj['phone'])) {
            $phone = trim($bObj['phone']);
        } elseif (!empty($sObj['phone'])) {
            $phone = trim($sObj['phone']);
        }

        // اگر نام خریدار اسنپ یا باسلام صریحاً ارسال شده بود
        $snappOrderNum = $orderRow['snapp_order_number'] ?? '';
        $snappBuyerName = $orderRow['snapp_buyer_name'] ?? '';
        $snappDeliveryType = $orderRow['snapp_delivery_type'] ?? '';

        if (!empty($snappBuyerName)) {
            $customerName = $snappBuyerName;
        }

        if (empty($customerName) || $customerName === "مشتری مهمان") {
            $customerName = "مشتری سایت";
        }

        // ساخت آدرس کامل
        $addressParts = [];
        $state = $addrSource['state'] ?? ($bObj['state'] ?? '');
        $city = $addrSource['city'] ?? ($bObj['city'] ?? '');
        $addr = $addrSource['address_1'] ?? ($bObj['address_1'] ?? '');
        $postcode = $addrSource['postcode'] ?? ($bObj['postcode'] ?? '');

        if (!empty($state)) $addressParts[] = trim($state);
        if (!empty($city) && $city !== $state) $addressParts[] = trim($city);
        if (!empty($addr)) $addressParts[] = trim($addr);
        if (!empty($postcode)) $addressParts[] = "کد پستی: " . trim($postcode);
        $fullAddress = implode('، ', $addressParts);

        $channelSuffix = "ویانزا";
        if (!empty($snappOrderNum)) {
            $channelSuffix = $snappOrderNum;
        }

        $dateStr = $orderRow['order_date'] ?? date('Y-m-d H:i:s');
        
        $msg = "<b>🛒 ثبت سفارش جدید در سایت پچین</b>\n\n";
        $msg .= "🆔 شماره سفارش: <code>#{$orderId} ({$channelSuffix})</code>\n";
        $msg .= "👤 نام خریدار: <b>{$customerName}</b>\n";
        if (!empty($phone)) {
            $msg .= "📞 تلفن تماس: <code>{$phone}</code>\n";
        }
        if (!empty($fullAddress)) {
            $msg .= "📍 آدرس خریدار: <code>{$fullAddress}</code>\n";
        }
        $msg .= "📅 تاریخ ثبت: <code>{$dateStr}</code>\n";
        
        // نوع ارسال اسنپ‌شاپ
        $cleanDeliveryType = strtoupper(trim($snappDeliveryType));
        if ($cleanDeliveryType === 'EXPRESS') {
            $msg .= "🏍️ نوع ارسال: <b>ارسال با پیک (اکسپرس اسنپ)</b>\n";
        } elseif ($cleanDeliveryType === 'NORMAL' || $cleanDeliveryType === 'REGULAR' || $cleanDeliveryType === 'WAREHOUSE') {
            $msg .= "🏢 نوع ارسال: <b>ارسال به انبار اسنپ (عادی)</b>\n";
        }

        $msg .= "🚦 وضعیت سفارش: <b>" . $this->translateStatus($orderRow['current_status']) . "</b>\n\n";
        
        $msg .= "📦 <b>اقلام سفارش:</b>\n";
        
        $totalAmount = (float)$orderRow['total_amount'];
        $index = 1;

        foreach ($items as $item) {
            $sku = $item['sku'] ?? '';
            $qty = $item['quantity'] ?? 1;
            $price = (float)($item['price_per_item'] ?? 0);
            $rawProdName = $item['product_name'] ?? '';
            
            // استخراج نام کامل محصول، رنگ و سایز از دیتابیس یا متن خام ووکامرس
            $varRow = null;
            try {
                $varRow = $this->productVariantRepository->findBySku($sku);
            } catch (Throwable $e) {
                $varRow = null;
            }

            $prodName = '';
            if ($varRow) {
                $prodName = $varRow['full_name'] ?? '';
                $details = [];
                if (!empty($varRow['color_name'])) $details[] = "رنگ: " . $varRow['color_name'];
                if (!empty($varRow['size'])) $details[] = "سایز: " . $varRow['size'];
                if (!empty($details)) {
                    $prodName .= " (" . implode(' - ', $details) . ")";
                }
            }

            if (empty($prodName) && !empty($rawProdName)) {
                $prodName = $rawProdName;
            }
            if (empty($prodName)) {
                $prodName = $sku;
            }

            $msg .= "  {$index}. {$prodName}\n";
            if (!empty($sku) && $sku !== 'no-sku') {
                $msg .= "      🏷 کد کالا (SKU): <code>{$sku}</code>\n";
            }
            $msg .= "      تعداد: <b>{$qty} عدد</b> | قیمت واحد: <b>" . number_format($price) . " تومان</b>\n";
            $index++;
        }
        
        $msg .= "\n💰 <b>جمع کل فاکتور:</b> <b>" . number_format($totalAmount) . " تومان</b>\n\n";
        $msg .= "🌐 <a href='https://1dafe.ir/wp-admin/post.php?post={$orderId}&action=edit'>مدیریت سفارش در وردپرس</a>";

        return $msg;
    }

    /**
     * Formats the support notification: no prices, with SKU, with full customer name & address.
     */
    private function formatSupportMessage(int $orderId, array $orderRow, array $items, ?stdClass $raw = null): string {
        $customerName = "";
        $phone = "";
        
        $bObj = ($raw && isset($raw->billing)) ? (is_object($raw->billing) ? (array)$raw->billing : (array)$raw->billing) : [];
        $sObj = ($raw && isset($raw->shipping)) ? (is_object($raw->shipping) ? (array)$raw->shipping : (array)$raw->shipping) : [];
        $addrSource = !empty($sObj['address_1']) ? $sObj : $bObj;

        if (!empty($bObj['first_name']) || !empty($bObj['last_name'])) {
            $customerName = trim(($bObj['first_name'] ?? '') . ' ' . ($bObj['last_name'] ?? ''));
        }
        if (!empty($bObj['phone'])) {
            $phone = trim($bObj['phone']);
        } elseif (!empty($sObj['phone'])) {
            $phone = trim($sObj['phone']);
        }

        $snappOrderNum = $orderRow['snapp_order_number'] ?? '';
        $snappBuyerName = $orderRow['snapp_buyer_name'] ?? '';
        $snappDeliveryType = $orderRow['snapp_delivery_type'] ?? '';

        if (!empty($snappBuyerName)) {
            $customerName = $snappBuyerName;
        }

        if (empty($customerName) || $customerName === "مشتری مهمان") {
            $customerName = "مشتری سایت";
        }

        // ساخت آدرس کامل
        $addressParts = [];
        $state = $addrSource['state'] ?? ($bObj['state'] ?? '');
        $city = $addrSource['city'] ?? ($bObj['city'] ?? '');
        $addr = $addrSource['address_1'] ?? ($bObj['address_1'] ?? '');
        $postcode = $addrSource['postcode'] ?? ($bObj['postcode'] ?? '');

        if (!empty($state)) $addressParts[] = trim($state);
        if (!empty($city) && $city !== $state) $addressParts[] = trim($city);
        if (!empty($addr)) $addressParts[] = trim($addr);
        if (!empty($postcode)) $addressParts[] = "کد پستی: " . trim($postcode);
        $fullAddress = implode('، ', $addressParts);

        $channelSuffix = "ویانزا";
        if (!empty($snappOrderNum)) {
            $channelSuffix = $snappOrderNum;
        }

        $dateStr = $orderRow['order_date'] ?? date('Y-m-d H:i:s');
        
        $msg = "<b>📦 اطلاعیه سفارش برای آماده‌سازی</b>\n\n";
        $msg .= "🆔 شماره سفارش: <code>#{$orderId} ({$channelSuffix})</code>\n";
        $msg .= "👤 نام خریدار: <b>{$customerName}</b>\n";
        if (!empty($phone)) {
            $msg .= "📞 تلفن تماس: <code>{$phone}</code>\n";
        }
        if (!empty($fullAddress)) {
            $msg .= "📍 آدرس تحویل: <code>{$fullAddress}</code>\n";
        }
        $msg .= "📅 تاریخ ثبت: <code>{$dateStr}</code>\n";

        // نوع ارسال اسنپ‌شاپ
        $cleanDeliveryType = strtoupper(trim($snappDeliveryType));
        if ($cleanDeliveryType === 'EXPRESS') {
            $msg .= "🏍️ نوع ارسال: <b>ارسال با پیک (اکسپرس اسنپ)</b>\n";
        } elseif ($cleanDeliveryType === 'NORMAL' || $cleanDeliveryType === 'REGULAR' || $cleanDeliveryType === 'WAREHOUSE') {
            $msg .= "🏢 نوع ارسال: <b>ارسال به انبار اسنپ (عادی)</b>\n";
        }

        $msg .= "🚦 وضعیت سفارش: <b>" . $this->translateStatus($orderRow['current_status']) . "</b>\n\n";
        
        $msg .= "📦 <b>اقلام سفارش:</b>\n";
        
        $index = 1;
        foreach ($items as $item) {
            $sku = $item['sku'] ?? '';
            $qty = $item['quantity'] ?? 1;
            $rawProdName = $item['product_name'] ?? '';
            
            // استخراج نام کامل محصول، رنگ و سایز از دیتابیس یا متن خام ووکامرس
            $varRow = null;
            try {
                $varRow = $this->productVariantRepository->findBySku($sku);
            } catch (Throwable $e) {
                $varRow = null;
            }

            $prodName = '';
            if ($varRow) {
                $prodName = $varRow['full_name'] ?? '';
                $details = [];
                if (!empty($varRow['color_name'])) $details[] = "رنگ: " . $varRow['color_name'];
                if (!empty($varRow['size'])) $details[] = "سایز: " . $varRow['size'];
                if (!empty($details)) {
                    $prodName .= " (" . implode(' - ', $details) . ")";
                }
            }

            if (empty($prodName) && !empty($rawProdName)) {
                $prodName = $rawProdName;
            }
            if (empty($prodName)) {
                $prodName = $sku;
            }

            $msg .= "  {$index}. {$prodName}\n";
            $msg .= "      🏷 SKU: <code>{$sku}</code> | تعداد: <b>{$qty} عدد</b>\n";
            $index++;
        }

        return $msg;
    }

    private function translateStatus(string $status): string {
        switch (strtolower($status)) {
            case 'pending': return '⏳ در انتظار پرداخت';
            case 'processing': return '⚙️ در حال پردازش';
            case 'on-hold': return '⏸️ در انتظار بررسی';
            case 'completed': return '✅ تکمیل شده';
            case 'cancelled': return '❌ لغو شده';
            case 'refunded': return '🔄 مسترد شده';
            case 'failed': return '⚠️ ناموفق';
            default: return $status;
        }
    }
}
