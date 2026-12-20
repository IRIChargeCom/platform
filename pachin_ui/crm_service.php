<?php
/**
 * pachin_ui/crm_service.php
 * هسته یکپارچه مدیریت مشتریان و سفارشات چندکاناله (Omnichannel CRM Service)
 */

if (!function_exists('get_snapp_db')) {
    require_once __DIR__ . '/config.php';
}

/**
 * تبدیل ارقام فارسی/عربی به انگلیسی، حذف فاصله و خط تیره و اعتبارسنجی موبایل ایران (^09\d{9}$)
 */
function crm_normalize_mobile($raw): string {
    $persian = ['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'];
    $arabic  = ['٠','١','٢','٣','٤','٥','٦','٧','٨','٩'];
    $latin   = ['0','1','2','3','4','5','6','7','8','9'];
    $str = str_replace(array_merge($persian, $arabic), array_merge($latin, $latin), trim((string)$raw));
    return preg_replace('/[\s\-ـ]+/u', '', $str);
}

function crm_validate_iranian_mobile($raw, bool $allowEmpty = true): string {
    $normalized = crm_normalize_mobile($raw);
    if ($normalized === '') {
        if ($allowEmpty) {
            return '';
        }
        throw new InvalidArgumentException('شماره موبایل مشتری الزامی است.');
    }
    if (!preg_match('/^09\d{9}$/', $normalized)) {
        throw new InvalidArgumentException('شماره موبایل نامعتبر است؛ باید ۱۱ رقم و با 09 شروع شود (مثلاً 09123456789).');
    }
    return $normalized;
}

/**
 * ثبت یا به‌روزرسانی سفارش و مشتری در پایگاه داده مرکزی CRM
 * 
 * @param string $channel       نام کانال (snapp_shop, basalam, woocommerce, telegram, bale, instagram, in_person, manual)
 * @param string $orderNumber   شماره سفارش
 * @param array  $customerData  ['phone', 'full_name', 'province', 'city', 'address_area', 'tags', 'notes']
 * @param array  $orderData     ['total_price', 'shipping_method', 'tracking_code', 'destination_address', 'items_summary', 'status', 'created_at', 'delivered_at']
 * @param array  $metaData      فیلدهای خاص کانال ورودی (پیک، چت‌آیدی، شناسه باسلام و...)
 * @param PDO|null $db          اتصال دیتابیس (برای جداسازی محیط واقعی و شبیه‌سازی)
 * @return array ['customer_id', 'order_id']
 */
function crm_record_order($channel, $orderNumber, $customerData = [], $orderData = [], $metaData = [], ?PDO $db = null) {
    if ($db === null) {
        $db = get_snapp_db();
    }
    
    $phone = crm_normalize_mobile($customerData['phone'] ?? '');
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

    // بررسی تکراری بودن سفارش پیش از افزایش آمار مشتری
    $isNewOrder = true;
    $existingOrder = null;
    if (!empty($orderNumber)) {
        $stmtCheck = $db->prepare("SELECT id, customer_id FROM crm_orders WHERE channel = ? AND order_number = ? LIMIT 1");
        $stmtCheck->execute([$channel, $orderNumber]);
        $existingOrder = $stmtCheck->fetch();
        if ($existingOrder) {
            $isNewOrder = false;
        }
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

            // به‌روزرسانی مشخصات مشتری (افزایش شمارنده فقط برای سفارش جدید)
            $countDelta = $isNewOrder ? 1 : 0;
            $spentDelta = $isNewOrder ? $totalPrice : 0;
            $stmtUpd = $db->prepare("UPDATE crm_customers SET 
                full_name = IF(full_name = 'مشتری نامشخص' OR full_name = 'مشتری اسنپ‌شاپ' OR full_name = '' OR full_name IS NULL, ?, full_name),
                city = IF(city IS NULL OR city = '', ?, city),
                address_area = IF(? != '', ?, address_area),
                channels_used = ?,
                total_orders_count = total_orders_count + ?,
                total_spent = total_spent + ?,
                last_order_date = ?
                WHERE id = ?");
            $stmtUpd->execute([$fullName, $city, $addressArea, $addressArea, $newChannelsStr, $countDelta, $spentDelta, $orderDate, $customerId]);
        } else {
            // ساخت مشتری جدید
            $stmtIns = $db->prepare("INSERT INTO crm_customers 
                (phone, full_name, province, city, address_area, first_channel, channels_used, total_orders_count, total_spent, first_order_date, last_order_date, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?)");
            $stmtIns->execute([$phone, $fullName, $province, $city, $addressArea, $channel, $channel, $totalPrice, $orderDate, $orderDate, $orderDate]);
            $customerId = $db->lastInsertId();
        }
    } elseif ($existingOrder && !empty($existingOrder['customer_id'])) {
        $customerId = (int)$existingOrder['customer_id'];
        if ($addressArea !== '') {
            $db->prepare("UPDATE crm_customers SET address_area = ?, updated_at = NOW() WHERE id = ?")
               ->execute([$addressArea, $customerId]);
        }
    } else {
        // در صورتی که تلفن نبود (ثبت موقت با نام و phone = NULL برای جلوگیری از تداخل UNIQUE)
        $stmtIns = $db->prepare("INSERT INTO crm_customers 
            (phone, full_name, province, city, address_area, first_channel, channels_used, total_orders_count, total_spent, first_order_date, last_order_date, created_at)
            VALUES (NULL, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?)");
        $stmtIns->execute([$fullName, $province, $city, $addressArea, $channel, $channel, $totalPrice, $orderDate, $orderDate, $orderDate]);
        $customerId = $db->lastInsertId();
    }

    // ۲. ثبت رکورد در جدول سفارش‌ها (crm_orders)
    $orderId = null;
    if ($customerId && !empty($orderNumber)) {
        $metaJson = !empty($metaData) ? json_encode($metaData, JSON_UNESCAPED_UNICODE) : null;

        if ($existingOrder) {
            $orderId = $existingOrder['id'];
            $oldCustId = (int)($existingOrder['customer_id'] ?? 0);
            $stmtUpdOrd = $db->prepare("UPDATE crm_orders SET 
                customer_id = ?,
                tracking_code = IF(? != '', ?, tracking_code),
                shipping_method = IF(? != '', ?, shipping_method),
                destination_address = IF(? != '', ?, destination_address),
                total_price = IF(? > 0, ?, total_price),
                items_summary = IF(? != '', ?, items_summary),
                status = ?,
                meta_data = COALESCE(?, meta_data)
                WHERE id = ?");
            $stmtUpdOrd->execute([
                $customerId,
                $trackingCode, $trackingCode,
                $shippingMethod, $shippingMethod,
                $destinationAddress, $destinationAddress,
                $totalPrice, $totalPrice,
                $itemsSummary, $itemsSummary,
                $status,
                $metaJson,
                $orderId
            ]);
            if ($oldCustId > 0 && $oldCustId !== (int)$customerId) {
                crm_recalc_customer_totals($db, $oldCustId);
                crm_recalc_customer_totals($db, (int)$customerId);
            }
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

/**
 * بازمحاسبه تعداد و جمع مبالغ سفارش‌های یک مشتری در CRM
 */
function crm_recalc_customer_totals(PDO $db, $customerId) {
    $customerId = intval($customerId);
    if ($customerId <= 0) return;

    $stmtAgg = $db->prepare("SELECT COUNT(*) AS cnt, COALESCE(SUM(total_price), 0) AS sum_price, MAX(created_at) AS last_dt FROM crm_orders WHERE customer_id = ? AND COALESCE(status, '') <> 'canceled'");
    $stmtAgg->execute([$customerId]);
    $agg = $stmtAgg->fetch();

    $stmtUpd = $db->prepare("UPDATE crm_customers SET total_orders_count = ?, total_spent = ?, last_order_date = COALESCE(?, last_order_date), updated_at = NOW() WHERE id = ?");
    $stmtUpd->execute([
        intval($agg['cnt'] ?? 0),
        intval($agg['sum_price'] ?? 0),
        $agg['last_dt'] ?: null,
        $customerId
    ]);
}

/**
 * ثبت یا ویرایش یکپارچه اطلاعات مشتری و سفارش اسنپ‌شاپ در snapp_customers و CRM مرکزی
 * اگر سفارش قبلاً خارج از سیستم (پنل اسنپ یا ووکامرس) تایید/تحویل شده باشد، رکوردهای CRM را می‌سازد.
 */
function crm_upsert_snapp_customer_order(PDO $db, array $data) {
    $orderNumber   = trim($data['order_number'] ?? '');
    $customerPhone = crm_normalize_mobile($data['customer_phone'] ?? '');
    $addressArea   = trim($data['address_area'] ?? '');
    $notes         = array_key_exists('notes', $data) && $data['notes'] !== null ? trim((string)$data['notes']) : null;
    $deliveredAt   = trim((string)($data['delivered_at'] ?? ''));

    $trackingId    = trim($data['tracking_id'] ?? '');
    $customerName  = trim($data['customer_name'] ?? '');
    $bikerName     = trim($data['biker_name'] ?? '');
    $bikerPhone    = trim($data['biker_phone'] ?? '');
    $deliveryCode  = trim($data['delivery_code'] ?? '');
    $totalPrice    = intval($data['total_price'] ?? 0);
    $itemsSummary  = trim($data['items_summary'] ?? '');
    $sellerCode    = trim($data['seller_code'] ?? '');
    $panelLabel    = trim($data['panel_label'] ?? '');

    // ۱. ثبت یا به‌روزرسانی در جدول اختصاصی snapp_customers (بررسی موجودیت به جای تکیه بر کلید غیریکتا)
    $stmtFindSnapp = $db->prepare("SELECT * FROM snapp_customers WHERE order_number = ? ORDER BY id DESC LIMIT 1");
    $stmtFindSnapp->execute([$orderNumber]);
    $existingSnapp = $stmtFindSnapp->fetch();

    if ($existingSnapp) {
        if ($notes !== null) {
            $stmtSnappUpd = $db->prepare("UPDATE snapp_customers SET
                customer_phone = ?,
                address_area = ?,
                notes = ?,
                tracking_id = IF(? != '' AND (tracking_id IS NULL OR tracking_id = ''), ?, tracking_id),
                customer_name = IF(? != '' AND (customer_name IS NULL OR customer_name = '' OR customer_name = 'مشتری اسنپ'), ?, customer_name),
                biker_name = IF(? != '' AND (biker_name IS NULL OR biker_name = ''), ?, biker_name),
                biker_phone = IF(? != '' AND (biker_phone IS NULL OR biker_phone = ''), ?, biker_phone),
                delivery_code = IF(? != '' AND (delivery_code IS NULL OR delivery_code = ''), ?, delivery_code),
                total_price = IF(? > 0 AND (total_price IS NULL OR total_price = 0), ?, total_price),
                items_summary = IF(? != '' AND (items_summary IS NULL OR items_summary = ''), ?, items_summary)
                WHERE id = ?");
            $stmtSnappUpd->execute([
                $customerPhone, $addressArea, $notes,
                $trackingId, $trackingId,
                $customerName, $customerName,
                $bikerName, $bikerName,
                $bikerPhone, $bikerPhone,
                $deliveryCode, $deliveryCode,
                $totalPrice, $totalPrice,
                $itemsSummary, $itemsSummary,
                $existingSnapp['id']
            ]);
        } else {
            $stmtSnappUpd = $db->prepare("UPDATE snapp_customers SET
                customer_phone = ?,
                address_area = ?,
                tracking_id = IF(? != '' AND (tracking_id IS NULL OR tracking_id = ''), ?, tracking_id),
                customer_name = IF(? != '' AND (customer_name IS NULL OR customer_name = '' OR customer_name = 'مشتری اسنپ'), ?, customer_name),
                biker_name = IF(? != '' AND (biker_name IS NULL OR biker_name = ''), ?, biker_name),
                biker_phone = IF(? != '' AND (biker_phone IS NULL OR biker_phone = ''), ?, biker_phone),
                delivery_code = IF(? != '' AND (delivery_code IS NULL OR delivery_code = ''), ?, delivery_code),
                total_price = IF(? > 0 AND (total_price IS NULL OR total_price = 0), ?, total_price),
                items_summary = IF(? != '' AND (items_summary IS NULL OR items_summary = ''), ?, items_summary)
                WHERE id = ?");
            $stmtSnappUpd->execute([
                $customerPhone, $addressArea,
                $trackingId, $trackingId,
                $customerName, $customerName,
                $bikerName, $bikerName,
                $bikerPhone, $bikerPhone,
                $deliveryCode, $deliveryCode,
                $totalPrice, $totalPrice,
                $itemsSummary, $itemsSummary,
                $existingSnapp['id']
            ]);
        }
    } else {
        $stmtSnappIns = $db->prepare("INSERT INTO snapp_customers
            (order_number, tracking_id, customer_name, customer_phone, address_area, biker_name, biker_phone, delivery_code, total_price, items_summary, notes, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())");
        $stmtSnappIns->execute([
            $orderNumber, $trackingId, $customerName ?: 'مشتری اسنپ‌شاپ', $customerPhone,
            $addressArea, $bikerName, $bikerPhone, $deliveryCode,
            $totalPrice, $itemsSummary, $notes ?? ''
        ]);
    }

    // تکمیل متادیتا از ردیف قبلی snapp_customers در صورت خالی بودن ورودی
    if ($existingSnapp) {
        if ($trackingId === '') $trackingId = trim($existingSnapp['tracking_id'] ?? '');
        if ($customerName === '') $customerName = trim($existingSnapp['customer_name'] ?? '');
        if ($bikerName === '') $bikerName = trim($existingSnapp['biker_name'] ?? '');
        if ($bikerPhone === '') $bikerPhone = trim($existingSnapp['biker_phone'] ?? '');
        if ($deliveryCode === '') $deliveryCode = trim($existingSnapp['delivery_code'] ?? '');
        if ($totalPrice <= 0) $totalPrice = intval($existingSnapp['total_price'] ?? 0);
        if ($itemsSummary === '') $itemsSummary = trim($existingSnapp['items_summary'] ?? '');
        if ($notes === null) $notes = trim($existingSnapp['notes'] ?? '');
    }

    // ۲. به‌روزرسانی یا ایجاد رکورد در جداول CRM مرکزی (crm_orders و crm_customers)
    $stmtOrd = $db->prepare("SELECT id, customer_id, meta_data FROM crm_orders WHERE order_number = ? AND channel = 'snapp_shop' LIMIT 1");
    $stmtOrd->execute([$orderNumber]);
    $orderRow = $stmtOrd->fetch();

    $phoneNullable = ($customerPhone !== '') ? $customerPhone : null;

    if ($orderRow) {
        $existingMeta = json_decode((string)($orderRow['meta_data'] ?? ''), true);
        if (!is_array($existingMeta)) {
            $existingMeta = [];
        }
        if ($bikerName !== '') $existingMeta['biker_name'] = $bikerName;
        if ($bikerPhone !== '') $existingMeta['biker_phone'] = $bikerPhone;
        if ($deliveryCode !== '') $existingMeta['delivery_code'] = $deliveryCode;
        if ($deliveredAt !== '') $existingMeta['delivered_at'] = $deliveredAt;
        if ($sellerCode !== '') $existingMeta['seller_code'] = $sellerCode;
        if ($panelLabel !== '') $existingMeta['panel_label'] = $panelLabel;
        $mergedMetaJson = !empty($existingMeta) ? json_encode($existingMeta, JSON_UNESCAPED_UNICODE) : null;

        $stmtUpdOrd = $db->prepare("UPDATE crm_orders SET
            destination_address = ?,
            tracking_code = IF(? != '' AND (tracking_code IS NULL OR tracking_code = ''), ?, tracking_code),
            items_summary = IF(? != '' AND (items_summary IS NULL OR items_summary = ''), ?, items_summary),
            total_price = IF(? > 0 AND (total_price IS NULL OR total_price = 0), ?, total_price),
            meta_data = COALESCE(?, meta_data)
            WHERE id = ?");
        $stmtUpdOrd->execute([
            $addressArea,
            $trackingId, $trackingId,
            $itemsSummary, $itemsSummary,
            $totalPrice, $totalPrice,
            $mergedMetaJson,
            $orderRow['id']
        ]);

        $oldCustomerId = intval($orderRow['customer_id'] ?? 0);
        $finalCustomerId = $oldCustomerId;

        if ($phoneNullable !== null) {
            $stmtOwner = $db->prepare("SELECT id, channels_used FROM crm_customers WHERE phone = ? LIMIT 1");
            $stmtOwner->execute([$phoneNullable]);
            $phoneOwner = $stmtOwner->fetch();

            if ($phoneOwner && intval($phoneOwner['id']) !== $oldCustomerId) {
                // شماره متعلق به مشتری دیگری در CRM است: سفارش را به پروفایل صاحب شماره منتقل کن تا خطای تکراری رخ ندهد
                $newCustomerId = intval($phoneOwner['id']);
                $stmtRelink = $db->prepare("UPDATE crm_orders SET customer_id = ? WHERE id = ?");
                $stmtRelink->execute([$newCustomerId, $orderRow['id']]);

                $channelsList = array_filter(array_map('trim', explode(',', $phoneOwner['channels_used'] ?? '')));
                if (!in_array('snapp_shop', $channelsList)) {
                    $channelsList[] = 'snapp_shop';
                }
                $stmtUpdOwner = $db->prepare("UPDATE crm_customers SET
                    address_area = IF(? != '', ?, address_area),
                    full_name = IF(? != '' AND (full_name IS NULL OR full_name = '' OR full_name = 'مشتری نامشخص' OR full_name = 'مشتری اسنپ‌شاپ'), ?, full_name),
                    channels_used = ?,
                    updated_at = NOW()
                    WHERE id = ?");
                $stmtUpdOwner->execute([
                    $addressArea, $addressArea,
                    $customerName, $customerName,
                    implode(',', $channelsList),
                    $newCustomerId
                ]);

                if ($oldCustomerId > 0) crm_recalc_customer_totals($db, $oldCustomerId);
                crm_recalc_customer_totals($db, $newCustomerId);
                $finalCustomerId = $newCustomerId;
            } elseif ($oldCustomerId > 0) {
                $stmtUpdCust = $db->prepare("UPDATE crm_customers SET
                    phone = ?,
                    address_area = ?,
                    full_name = IF(? != '' AND (full_name IS NULL OR full_name = '' OR full_name = 'مشتری نامشخص' OR full_name = 'مشتری اسنپ‌شاپ'), ?, full_name),
                    updated_at = NOW()
                    WHERE id = ?");
                $stmtUpdCust->execute([$phoneNullable, $addressArea, $customerName, $customerName, $oldCustomerId]);
            }
        } elseif ($oldCustomerId > 0) {
            $stmtUpdCust = $db->prepare("UPDATE crm_customers SET phone = NULL, address_area = ?, updated_at = NOW() WHERE id = ?");
            $stmtUpdCust->execute([$addressArea, $oldCustomerId]);
        }

        return [
            'created_crm_order' => false,
            'order_id'          => intval($orderRow['id']),
            'customer_id'       => $finalCustomerId,
        ];
    }

    // اگر سفارش قبلاً خارج از snapp.php تایید/تحویل شده و در CRM وجود ندارد، رکورد CRM را ایجاد کن
    $recorded = crm_record_order(
        'snapp_shop',
        $orderNumber,
        [
            'phone'        => $customerPhone,
            'full_name'    => $customerName ?: 'مشتری اسنپ‌شاپ',
            'city'         => 'تهران',
            'province'     => 'تهران',
            'address_area' => $addressArea,
        ],
        [
            'total_price'         => $totalPrice,
            'shipping_method'     => 'پیک اکسپرس اسنپ',
            'tracking_code'       => $trackingId,
            'destination_address' => $addressArea,
            'items_summary'       => $itemsSummary,
            'status'              => 'completed',
            'created_at'          => $deliveredAt !== '' ? $deliveredAt : date('Y-m-d H:i:s'),
        ],
        [
            'biker_name'    => $bikerName,
            'biker_phone'   => $bikerPhone,
            'delivery_code' => $deliveryCode,
            'delivered_at'  => $deliveredAt !== '' ? $deliveredAt : date('Y-m-d H:i:s'),
            'source_note'   => $notes ?? '',
            'seller_code'   => $sellerCode,
            'panel_label'   => $panelLabel ?: 'پنل اسنپ‌شاپ اصلی',
        ],
        $db
    );

    return [
        'created_crm_order' => true,
        'order_id'          => intval($recorded['order_id'] ?? 0),
        'customer_id'       => intval($recorded['customer_id'] ?? 0),
    ];
}

/**
 * استخراج دسته‌جمعی اطلاعات ذخیره‌شده CRM/اسنپ برای لیستی از سفارش‌ها (بر اساس order_number و tracking_id)
 * خروجی به صورت آرایه‌ای کلیدگذاری‌شده با order_number است.
 */
function crm_get_saved_snapp_map(PDO $db, array $orderPairs) {
    $orderNums = [];
    $trackingIds = [];
    foreach ($orderPairs as $p) {
        $on = trim((string)($p['order_number'] ?? ''));
        $tr = trim((string)($p['tracking_id'] ?? ''));
        if ($on !== '') $orderNums[$on] = true;
        if ($tr !== '') $trackingIds[$tr] = true;
    }
    $orderNumList = array_keys($orderNums);
    $trackingList = array_keys($trackingIds);
    if (empty($orderNumList) && empty($trackingList)) {
        return [];
    }

    $resultMap = [];
    $allLookupTokens = array_values(array_unique(array_merge($orderNumList, $trackingList)));
    $placeholders = implode(',', array_fill(0, count($allLookupTokens), '?'));

    // ۱. جستجو در snapp_customers
    $stmtSn = $db->prepare("SELECT order_number, tracking_id, customer_phone, address_area, notes
                            FROM snapp_customers
                            WHERE order_number IN ($placeholders) OR tracking_id IN ($placeholders)
                            ORDER BY id DESC");
    $stmtSn->execute(array_merge($allLookupTokens, $allLookupTokens));
    $snRows = $stmtSn->fetchAll(PDO::FETCH_ASSOC);

    // ۲. جستجو در crm_orders + crm_customers (اولویت با کانال snapp_shop سپس سایر کانال‌ها)
    $stmtCrm = $db->prepare("SELECT o.order_number, o.tracking_code, o.channel, o.destination_address, c.phone AS customer_phone, c.address_area
                             FROM crm_orders o
                             LEFT JOIN crm_customers c ON c.id = o.customer_id
                             WHERE o.order_number IN ($placeholders) OR o.tracking_code IN ($placeholders)
                             ORDER BY (o.channel = 'snapp_shop') DESC, o.id DESC");
    $stmtCrm->execute(array_merge($allLookupTokens, $allLookupTokens));
    $crmRows = $stmtCrm->fetchAll(PDO::FETCH_ASSOC);

    foreach ($orderPairs as $p) {
        $on = trim((string)($p['order_number'] ?? ''));
        $tr = trim((string)($p['tracking_id'] ?? ''));
        if ($on === '') continue;

        $phone = '';
        $area  = '';
        $notes = '';
        $hasSnappRow = false;
        $hasCrmOrder = false;

        foreach ($snRows as $sr) {
            if ($sr['order_number'] === $on || ($tr !== '' && $sr['tracking_id'] === $tr)) {
                $hasSnappRow = true;
                if ($phone === '' && !empty($sr['customer_phone'])) $phone = trim($sr['customer_phone']);
                if ($area === '' && !empty($sr['address_area'])) $area = trim($sr['address_area']);
                if ($notes === '' && !empty($sr['notes'])) $notes = trim($sr['notes']);
            }
        }

        foreach ($crmRows as $cr) {
            if ($cr['order_number'] === $on || ($tr !== '' && $cr['tracking_code'] === $tr)) {
                if ($cr['channel'] === 'snapp_shop') {
                    $hasCrmOrder = true;
                }
                if ($phone === '' && !empty($cr['customer_phone'])) $phone = trim($cr['customer_phone']);
                if ($area === '') {
                    $area = trim($cr['address_area'] ?? '') ?: trim($cr['destination_address'] ?? '');
                }
            }
        }

        $resultMap[$on] = [
            'customer_phone' => $phone,
            'address_area'   => $area,
            'notes'          => $notes,
            'crm_registered' => $hasCrmOrder || ($hasSnappRow && ($phone !== '' || $area !== '')),
        ];
    }

    return $resultMap;
}

/**
 * به‌روزرسانی شماره موبایل و محله مشتری برای یک سفارش در CRM (برای ویرایش بعدی از ایستگاه ۲)
 */
function crm_update_order_contact(PDO $db, string $channel, string $orderNumber, array $data): array {
    $customerPhone = crm_validate_iranian_mobile($data['customer_phone'] ?? '', true);
    $addressArea   = trim((string)($data['address_area'] ?? ''));
    $customerName  = trim((string)($data['customer_name'] ?? ''));
    $deliveredAt   = trim((string)($data['delivered_at'] ?? ''));

    if ($channel === 'snapp_shop') {
        return crm_upsert_snapp_customer_order($db, [
            'order_number'   => $orderNumber,
            'customer_phone' => $customerPhone,
            'address_area'   => $addressArea,
            'customer_name'  => $customerName,
            'delivered_at'   => $deliveredAt,
            'biker_name'     => trim((string)($data['biker_name'] ?? '')),
            'biker_phone'    => trim((string)($data['biker_phone'] ?? '')),
            'total_price'    => intval($data['total_price'] ?? 0),
            'items_summary'  => trim((string)($data['items_summary'] ?? '')),
        ]);
    }

    return crm_record_order(
        $channel,
        $orderNumber,
        [
            'phone'        => $customerPhone,
            'full_name'    => $customerName ?: 'مشتری',
            'address_area' => $addressArea,
        ],
        [
            'destination_address' => $addressArea,
            'items_summary'       => trim((string)($data['items_summary'] ?? '')),
            'total_price'         => intval($data['total_price'] ?? 0),
            'created_at'          => $deliveredAt !== '' ? $deliveredAt : date('Y-m-d H:i:s'),
        ],
        array_filter([
            'delivered_at' => $deliveredAt !== '' ? $deliveredAt : null,
            'biker_name'   => trim((string)($data['biker_name'] ?? '')) ?: null,
            'biker_phone'  => trim((string)($data['biker_phone'] ?? '')) ?: null,
        ], static fn($v) => $v !== null),
        $db
    );
}
