<?php
/**
 * pachin_ui/crm_service.php
 * هسته یکپارچه مدیریت مشتریان و سفارشات چندکاناله (Omnichannel CRM Service)
 */

require_once __DIR__ . '/config.php';

/**
 * ثبت یا به‌روزرسانی سفارش و مشتری در پایگاه داده مرکزی CRM
 * 
 * @param string $channel       نام کانال (snapp_shop, basalam, woocommerce, telegram, bale, instagram, in_person, manual)
 * @param string $orderNumber   شماره سفارش
 * @param array  $customerData  ['phone', 'full_name', 'province', 'city', 'address_area', 'tags', 'notes']
 * @param array  $orderData     ['total_price', 'shipping_method', 'tracking_code', 'destination_address', 'items_summary', 'status', 'created_at']
 * @param array  $metaData      فیلدهای خاص کانال ورودی (پیک، چت‌آیدی، شناسه باسلام و...)
 * @return array ['customer_id', 'order_id']
 */
function crm_record_order($channel, $orderNumber, $customerData = [], $orderData = [], $metaData = []) {
    $db = get_snapp_db();
    
    $phone = trim($customerData['phone'] ?? '');
    $fullName = trim($customerData['full_name'] ?? 'مشتری نامشخص');
    $province = trim($customerData['province'] ?? '');
    $city = trim($customerData['city'] ?? '');
    $addressArea = trim($customerData['address_area'] ?? '');
    
    $totalPrice = intval($orderData['total_price'] ?? 0);
    $shippingMethod = trim($orderData['shipping_method'] ?? '');
    $trackingCode = trim($orderData['tracking_code'] ?? '');
    $destinationAddress = trim($orderData['destination_address'] ?? $addressArea);
    $itemsSummary = trim($orderData['items_summary'] ?? '');
    $status = trim($orderData['status'] ?? 'completed');
    $orderDate = $orderData['created_at'] ?? date('Y-m-d H:i:s');
    
    // اگر شهر خالی بود و اسنپ بود، پیش‌فرض تهران است
    if (empty($city) && $channel === 'snapp_shop') {
        $city = 'تهران';
        $province = 'تهران';
    }

    $customerId = null;

    // ۱. پیدا کردن یا ساخت مشتری
    if (!empty($phone)) {
        // جستجوی مشتری با شماره موبایل
        $stmtFind = $db->prepare("SELECT id, channels_used, total_orders_count, total_spent FROM crm_customers WHERE phone = ? LIMIT 1");
        $stmtFind->execute([$phone]);
        $existing = $stmtFind->fetch();

        if ($existing) {
            $customerId = $existing['id'];
            
            // به‌روزرسانی کانال‌های استفاده‌شده
            $channelsList = array_filter(array_map('trim', explode(',', $existing['channels_used'] ?? '')));
            if (!in_array($channel, $channelsList)) {
                $channelsList[] = $channel;
            }
            $newChannelsStr = implode(',', $channelsList);

            // به‌روزرسانی مشخصات مشتری
            $stmtUpd = $db->prepare("UPDATE crm_customers SET 
                full_name = IF(full_name = 'مشتری نامشخص' OR full_name = 'مشتری اسنپ‌شاپ' OR full_name = '' OR full_name IS NULL, ?, full_name),
                city = IF(city IS NULL OR city = '', ?, city),
                address_area = IF(address_area IS NULL OR address_area = '', ?, address_area),
                channels_used = ?,
                total_orders_count = total_orders_count + 1,
                total_spent = total_spent + ?,
                last_order_date = ?
                WHERE id = ?");
            $stmtUpd->execute([$fullName, $city, $addressArea, $newChannelsStr, $totalPrice, $orderDate, $customerId]);
        } else {
            // ساخت مشتری جدید
            $stmtIns = $db->prepare("INSERT INTO crm_customers 
                (phone, full_name, province, city, address_area, first_channel, channels_used, total_orders_count, total_spent, first_order_date, last_order_date, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?)");
            $stmtIns->execute([$phone, $fullName, $province, $city, $addressArea, $channel, $channel, $totalPrice, $orderDate, $orderDate, $orderDate]);
            $customerId = $db->lastInsertId();
        }
    } else {
        // در صورتی که تلفن نبود (ثبت موقت با نام)
        $stmtIns = $db->prepare("INSERT INTO crm_customers 
            (full_name, province, city, address_area, first_channel, channels_used, total_orders_count, total_spent, first_order_date, last_order_date, created_at)
            VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?)");
        $stmtIns->execute([$fullName, $province, $city, $addressArea, $channel, $channel, $totalPrice, $orderDate, $orderDate, $orderDate]);
        $customerId = $db->lastInsertId();
    }

    // ۲. ثبت رکورد در جدول سفارش‌ها (crm_orders)
    $orderId = null;
    if ($customerId && !empty($orderNumber)) {
        // جلوگیری از ثبت تکراری سفارش یکسان در همان کانال
        $stmtCheck = $db->prepare("SELECT id FROM crm_orders WHERE channel = ? AND order_number = ? LIMIT 1");
        $stmtCheck->execute([$channel, $orderNumber]);
        $existingOrder = $stmtCheck->fetch();

        $metaJson = !empty($metaData) ? json_encode($metaData, JSON_UNESCAPED_UNICODE) : null;

        if ($existingOrder) {
            $orderId = $existingOrder['id'];
            $stmtUpdOrd = $db->prepare("UPDATE crm_orders SET 
                tracking_code = IF(? != '', ?, tracking_code),
                shipping_method = IF(? != '', ?, shipping_method),
                destination_address = IF(? != '', ?, destination_address),
                total_price = ?,
                items_summary = IF(? != '', ?, items_summary),
                status = ?,
                meta_data = ?
                WHERE id = ?");
            $stmtUpdOrd->execute([
                $trackingCode, $trackingCode,
                $shippingMethod, $shippingMethod,
                $destinationAddress, $destinationAddress,
                $totalPrice,
                $itemsSummary, $itemsSummary,
                $status,
                $metaJson,
                $orderId
            ]);
        } else {
            $stmtInsOrd = $db->prepare("INSERT INTO crm_orders 
                (customer_id, channel, order_number, tracking_code, shipping_method, destination_address, total_price, items_summary, status, meta_data, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmtInsOrd->execute([
                $customerId, $channel, $orderNumber, $trackingCode, 
                $shippingMethod, $destinationAddress, $totalPrice, 
                $itemsSummary, $status, $metaJson, $orderDate
            ]);
            $orderId = $db->lastInsertId();
        }
    }

    return [
        'customer_id' => $customerId,
        'order_id' => $orderId
    ];
}

/**
 * دریافت آمار جامع داشبورد CRM
 */
function crm_get_stats() {
    $db = get_snapp_db();
    
    // تعداد کل مشتریان یکتا
    $totalCustomers = $db->query("SELECT COUNT(*) FROM crm_customers")->fetchColumn();
    
    // تعداد کل سفارشات ثبت شده
    $totalOrders = $db->query("SELECT COUNT(*) FROM crm_orders")->fetchColumn();
    
    // مجموع مبالغ فروش
    $totalRevenue = $db->query("SELECT SUM(total_price) FROM crm_orders")->fetchColumn() ?: 0;
    
    // تفکیک بر اساس کانال‌ها
    $channelsCount = $db->query("SELECT channel, COUNT(*) as count, SUM(total_price) as revenue FROM crm_orders GROUP BY channel")->fetchAll(PDO::FETCH_ASSOC);
    
    $channelMap = [
        'snapp_shop' => ['title' => 'اسنپ‌شاپ', 'icon' => 'bi-bicycle', 'color' => '#10b981', 'count' => 0, 'revenue' => 0],
        'basalam' => ['title' => 'باسلام', 'icon' => 'bi-shop', 'color' => '#f97316', 'count' => 0, 'revenue' => 0],
        'woocommerce' => ['title' => 'ووکامرس / سایت', 'icon' => 'bi-globe2', 'color' => '#6366f1', 'count' => 0, 'revenue' => 0],
        'telegram' => ['title' => 'تلگرام', 'icon' => 'bi-telegram', 'color' => '#0ea5e9', 'count' => 0, 'revenue' => 0],
        'bale' => ['title' => 'پیام‌رسان بله', 'icon' => 'bi-chat-dots-fill', 'color' => '#14b8a6', 'count' => 0, 'revenue' => 0],
        'instagram' => ['title' => 'اینستاگرام', 'icon' => 'bi-instagram', 'color' => '#ec4899', 'count' => 0, 'revenue' => 0],
        'in_person' => ['title' => 'فروش حضوری', 'icon' => 'bi-person-badge', 'color' => '#8b5cf6', 'count' => 0, 'revenue' => 0],
        'manual' => ['title' => 'دستی / متفرقه', 'icon' => 'bi-journal-text', 'color' => '#64748b', 'count' => 0, 'revenue' => 0],
    ];

    foreach ($channelsCount as $c) {
        $ch = $c['channel'];
        if (isset($channelMap[$ch])) {
            $channelMap[$ch]['count'] = intval($c['count']);
            $channelMap[$ch]['revenue'] = intval($c['revenue']);
        }
    }

    return [
        'total_customers' => intval($totalCustomers),
        'total_orders' => intval($totalOrders),
        'total_revenue' => intval($totalRevenue),
        'channels' => $channelMap
    ];
}

/**
 * دریافت پروفایل کامل ۳۶۰ درجه یک مشتری به همراه تاریخچه تمام سفارش‌ها
 */
function crm_get_customer_profile($customerId) {
    $db = get_snapp_db();
    
    $stmt = $db->prepare("SELECT * FROM crm_customers WHERE id = ? LIMIT 1");
    $stmt->execute([$customerId]);
    $customer = $stmt->fetch();
    
    if (!$customer) return null;
    
    // دریافت تمام سفارش‌های این مشتری به همراه جزئیات
    $stmtOrd = $db->prepare("SELECT * FROM crm_orders WHERE customer_id = ? ORDER BY created_at DESC");
    $stmtOrd->execute([$customerId]);
    $orders = $stmtOrd->fetchAll(PDO::FETCH_ASSOC);

    // تبدیل meta_data از JSON به آرایه
    foreach ($orders as &$ord) {
        if (!empty($ord['meta_data'])) {
            $ord['meta'] = json_decode($ord['meta_data'], true);
        } else {
            $ord['meta'] = [];
        }
    }

    return [
        'customer' => $customer,
        'orders' => $orders
    ];
}
