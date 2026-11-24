<?php
/**
 * pachin_ui/snapp_action.php
 * موتور پردازش و ارتباط با وب‌سرویس اسنپ‌شاپ (POP - Proof of Pickup)
 */

session_start();
header('Content-Type: application/json; charset=utf-8');
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, X-Api-Key");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once 'config.php';

$action = $_GET['action'] ?? $_POST['action'] ?? '';

// بررسی دسترسی (عملیات ذخیره توکن از بوک‌مارکلت معاف است اگر توکن معتبر باشد)
if ($action !== 'save_config' && !isset($_SESSION['user_id']) && !isset($_SESSION['user_role'])) {
    $apiKey = $_SERVER['HTTP_X_API_KEY'] ?? '';
    if ($apiKey !== UI_API_KEY) {
        http_response_code(401);
        echo json_encode(['success' => false, 'message' => 'دسترسی غیرمجاز است. لطفاً وارد سیستم شوید.']);
        exit();
    }
}


/**
 * تولید شناسه تصادفی UUID v4
 */
function generate_uuid() {
    return sprintf(
        '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
        mt_rand(0, 0xffff), mt_rand(0, 0xffff),
        mt_rand(0, 0xffff),
        mt_rand(0, 0x0fff) | 0x4000,
        mt_rand(0, 0x3fff) | 0x8000,
        mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff)
    );
}

/**
 * دیکود کردن اطلاعات Payload از JWT
 */
function decode_jwt_payload($jwt) {
    if (empty($jwt)) return null;
    $parts = explode('.', $jwt);
    if (count($parts) !== 3) return null;
    $payload = base64_decode(strtr($parts[1], '-_', '+/'));
    return json_decode($payload, true);
}

/**
 * ارسال درخواست به سرور اسنپ‌شاپ با cURL
 */
function snapp_http_request($method, $path, $data = null) {
    $config = get_snapp_config();
    $token = trim($config['token'] ?? '');
    $sellerCode = trim($config['seller_code'] ?? 'DoG2mo');
    
    if (empty($token)) {
        return [
            'status' => 401,
            'success' => false,
            'message' => 'توکن اسنپ‌شاپ تنظیم نشده است. لطفاً از دکمه تنظیمات توکن را وارد نمایید.'
        ];
    }

    $url = rtrim(SNAPPSHOP_API_BASE, '/') . '/' . ltrim($path, '/');
    
    $headers = [
        'Accept: application/json',
        'Content-Type: application/json',
        'Authorization: Bearer ' . $token,
        'snappshop-seller-code: ' . $sellerCode,
        'x-client-type: seller',
        'uuid: ' . generate_uuid(),
        'Origin: https://seller.snappshop.ir',
        'Referer: https://seller.snappshop.ir/',
        'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36'
    ];

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);

    if (strtoupper($method) === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        if ($data !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, is_string($data) ? $data : json_encode($data));
        }
    } elseif (strtoupper($method) === 'PUT') {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PUT');
        if ($data !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, is_string($data) ? $data : json_encode($data));
        }
    }

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($curlError) {
        return [
            'status' => 500,
            'success' => false,
            'message' => 'خطا در ارتباط با سرور اسنپ‌شاپ: ' . $curlError
        ];
    }

    $decoded = json_decode($response, true);

    return [
        'status' => $httpCode,
        'success' => ($httpCode >= 200 && $httpCode < 300),
        'data' => $decoded,
        'raw' => $response
    ];
}

/**
 * دریافت نام محصول از سرویس مرکزی پاچین (central_api) با استفاده از کد SKU
 * این تابع بدون کوئری مستقیم به دیتابیس و از طریق اندپوینت رسمی /variants.php عمل می‌کند.
 *
 * @param string $sku کد SKU محصول
 * @return string|null نام محصول در پاچین یا null
 */
function get_pachin_product_title_by_sku($sku) {
    static $cache = [];
    $sku = trim((string)$sku);
    if (empty($sku) || $sku === '-') {
        return null;
    }

    if (array_key_exists($sku, $cache)) {
        return $cache[$sku];
    }

    try {
        require_once __DIR__ . '/api_client.php';
        $res = api_get('/variants.php', ['sku' => $sku]);
        if (!empty($res) && is_array($res) && isset($res[0]['full_name'])) {
            $cache[$sku] = trim((string)$res[0]['full_name']);
            return $cache[$sku];
        }
    } catch (Exception $e) {
        // در صورت عدم دسترسی موقت به سرویس central_api، مقدار null برمی‌گردد
    }

    $cache[$sku] = null;
    return null;
}

/**
 * دریافت نام محصولات از سرویس central_api و الصاق آن به اقلام سفارش
 *
 * @param array $items لیست اقلام کالا
 * @return array لیست اقلام کالا غنی‌شده با نام محصول در پاچین (pachin_title)
 */
function enrich_items_with_pachin_names($items) {
    if (empty($items) || !is_array($items)) {
        return $items;
    }

    foreach ($items as &$item) {
        $inv = $item['vendor_inventory'] ?? [];
        $sku = trim((string)($item['sku'] ?? $inv['sku'] ?? $item['code'] ?? $item['barcode'] ?? ''));
        $pachinTitle = get_pachin_product_title_by_sku($sku);
        if (!empty($pachinTitle)) {
            $item['pachin_title'] = $pachinTitle;
        } else {
            $item['pachin_title'] = null;
        }
    }
    unset($item);

    return $items;
}

/**
 * پیمایش عمیق در ساختار داده سفارشات و الصاق نام‌های پاچین به اقلام
 */
function enrich_batch_data_with_pachin_names($batchData) {
    if (empty($batchData)) return $batchData;

    if (is_array($batchData)) {
        // در صورتی که ساختار بازگشتی آرایه‌ای از سفارش‌ها یا بسته‌ها باشد
        if (isset($batchData[0])) {
            foreach ($batchData as &$singleBatch) {
                $singleBatch = enrich_batch_data_with_pachin_names($singleBatch);
            }
            unset($singleBatch);
            return $batchData;
        }

        // در صورتی که دیتای سفارش داخل کلید data باشد
        if (isset($batchData['data']) && is_array($batchData['data'])) {
            $batchData['data'] = enrich_batch_data_with_pachin_names($batchData['data']);
        }

        // بررسی کلیدهای استاندارد اقلام کالا
        foreach (['items', 'order_items', 'products'] as $key) {
            if (isset($batchData[$key]) && is_array($batchData[$key])) {
                $batchData[$key] = enrich_items_with_pachin_names($batchData[$key]);
            }
        }
    }

    return $batchData;
}

// -------------------------------------------------------------
// پردازش دستورات (Actions)
// -------------------------------------------------------------

switch ($action) {

    // دریافت وضعیت تمام پنل‌ها و پنل فعال فعلی
    case 'get_config':
    case 'get_panels':
        $full = get_snapp_full_config();
        $activePanelId = $full['active_panel'] ?? 'panel_default';
        $activeConfig = get_snapp_config($activePanelId);
        
        $panelsList = [];
        foreach ($full['panels'] as $pId => $pCfg) {
            $token = $pCfg['token'] ?? '';
            $payload = decode_jwt_payload($token);
            $pStatus = 'not_set';
            $pRemainingDays = 0;
            $pRemainingHours = 0;
            $pExpiresFormatted = '-';

            if (!empty($token) && $payload && isset($payload['exp'])) {
                $exp = $payload['exp'];
                $diff = $exp - time();
                $pExpiresFormatted = date('Y/m/d H:i', $exp);
                if ($diff > 0) {
                    $pStatus = 'active';
                    $pRemainingDays = floor($diff / 86400);
                    $pRemainingHours = floor(($diff % 86400) / 3600);
                } else {
                    $pStatus = 'expired';
                }
            } elseif (!empty($token)) {
                $pStatus = 'active_unknown_exp';
            }

            $panelsList[] = [
                'id' => $pId,
                'is_active' => ($pId === $activePanelId),
                'seller_code' => $pCfg['seller_code'] ?? 'DoG2mo',
                'panel_label' => $pCfg['panel_label'] ?? 'پنل اسنپ‌شاپ',
                'status' => $pStatus,
                'expires_at' => $pExpiresFormatted,
                'remaining_days' => $pRemainingDays,
                'remaining_hours' => $pRemainingHours,
                'updated_at' => $pCfg['token_updated_at'] ?? '-',
                'masked_token' => !empty($token) ? substr($token, 0, 15) . '...' . substr($token, -10) : ''
            ];
        }

        // اطلاعات پنل فعال برای سازگاری عقب‌رو
        $activeToken = $activeConfig['token'] ?? '';
        $activePayload = decode_jwt_payload($activeToken);
        $status = 'not_set';
        $remainingDays = 0;
        $remainingHours = 0;
        $expiresFormatted = '-';

        if (!empty($activeToken) && $activePayload && isset($activePayload['exp'])) {
            $exp = $activePayload['exp'];
            $diff = $exp - time();
            $expiresFormatted = date('Y/m/d H:i', $exp);
            if ($diff > 0) {
                $status = 'active';
                $remainingDays = floor($diff / 86400);
                $remainingHours = floor(($diff % 86400) / 3600);
            } else {
                $status = 'expired';
            }
        } elseif (!empty($activeToken)) {
            $status = 'active_unknown_exp';
        }

        echo json_encode([
            'success' => true,
            'active_panel' => $activePanelId,
            'panels' => $panelsList,
            'seller_code' => $activeConfig['seller_code'] ?? 'DoG2mo',
            'panel_label' => $activeConfig['panel_label'] ?? 'پنل اسنپ‌شاپ اصلی',
            'status' => $status,
            'expires_at' => $expiresFormatted,
            'remaining_days' => $remainingDays,
            'remaining_hours' => $remainingHours,
            'updated_at' => $activeConfig['token_updated_at'] ?? '-',
            'masked_token' => !empty($activeToken) ? substr($activeToken, 0, 15) . '...' . substr($activeToken, -10) : ''
        ]);
        break;

    // تغییر پنل فعال
    case 'set_active_panel':
        $targetPanelId = trim($_POST['panel_id'] ?? $_GET['panel_id'] ?? '');
        $full = get_snapp_full_config();
        if (isset($full['panels'][$targetPanelId])) {
            $full['active_panel'] = $targetPanelId;
            save_snapp_full_config($full);
            echo json_encode(['success' => true, 'message' => 'پنل فعال تغییر یافت.', 'active_panel' => $targetPanelId]);
        } else {
            echo json_encode(['success' => false, 'message' => 'شناسه پنل یافت نشد.']);
        }
        break;

    // حذف یک پنل
    case 'delete_panel':
        $targetPanelId = trim($_POST['panel_id'] ?? '');
        $full = get_snapp_full_config();
        if (count($full['panels']) <= 1) {
            echo json_encode(['success' => false, 'message' => 'حداقل یک پنل باید در سیستم باقی بماند.']);
            exit();
        }
        if (isset($full['panels'][$targetPanelId])) {
            unset($full['panels'][$targetPanelId]);
            if ($full['active_panel'] === $targetPanelId) {
                $full['active_panel'] = array_key_first($full['panels']);
            }
            save_snapp_full_config($full);
            echo json_encode(['success' => true, 'message' => 'پنل با موفقیت حذف شد.']);
        } else {
            echo json_encode(['success' => false, 'message' => 'پنل موردنظر یافت نشد.']);
        }
        break;

    // ذخیره، ایجاد یا به‌روزرسانی پنل
    case 'save_config':
        $panelId = trim($_POST['panel_id'] ?? '');
        $token = trim($_POST['token'] ?? '');
        $sellerCode = trim($_POST['seller_code'] ?? 'DoG2mo');
        $panelLabel = trim($_POST['panel_label'] ?? '');

        if (empty($panelId)) {
            // ساخت شناسه جدید برای پنل تازه
            $panelId = 'panel_' . substr(md5(uniqid(rand(), true)), 0, 8);
        }

        if (empty($token)) {
            echo json_encode(['success' => false, 'message' => 'توکن نمی‌تواند خالی باشد.']);
            exit();
        }

        // پاکسازی کلمه Bearer در صورت کپی شدن
        if (stripos($token, 'Bearer ') === 0) {
            $token = trim(substr($token, 7));
        }

        $payload = decode_jwt_payload($token);
        $expiresAt = $payload['exp'] ?? null;

        $saveData = [
            'id' => $panelId,
            'seller_code' => $sellerCode,
            'token' => $token,
            'token_updated_at' => date('Y-m-d H:i:s'),
            'token_expires_at' => $expiresAt
        ];
        if (!empty($panelLabel)) {
            $saveData['panel_label'] = $panelLabel;
        }

        $full = get_snapp_full_config();
        $full['panels'][$panelId] = array_merge($full['panels'][$panelId] ?? [], $saveData);
        // اگر پنل جدید است یا کاربر خواسته، به عنوان فعال ست می‌شود
        if (!empty($_POST['make_active']) || empty($full['active_panel'])) {
            $full['active_panel'] = $panelId;
        }

        $saved = save_snapp_full_config($full);

        if ($saved) {
            echo json_encode([
                'success' => true,
                'message' => 'اطلاعات پنل با موفقیت ذخیره شد.',
                'panel_id' => $panelId,
                'expires_at' => $expiresAt ? date('Y/m/d H:i', $expiresAt) : 'نامشخص'
            ]);
        } else {
            echo json_encode(['success' => false, 'message' => 'خطا در ذخیره فایل تنظیمات.']);
        }
        break;

    // استعلام و جستجوی بسته / سفارش برای تحویل (با منطق فال‌بک هوشمند)
    case 'search_batch':
        $query = trim($_POST['query'] ?? $_GET['query'] ?? '');
        $panelId = trim($_POST['panel_id'] ?? $_GET['panel_id'] ?? '');
        $config = get_snapp_config($panelId ?: null);
        $sellerCode = $config['seller_code'] ?? 'DoG2mo';

        if (empty($query)) {
            echo json_encode(['success' => false, 'message' => 'شماره سفارش الزامی است.']);
            exit();
        }

        // مرحله ۱: استعلام مستقیم از اندپوینت دسته‌ای تحویل پیک (POP Batches)
        $path = "{$sellerCode}/orders/express/pop/batches/?query=" . urlencode($query);
        $result = snapp_http_request('GET', $path);

        if ($result['status'] === 401) {
            echo json_encode([
                'success' => false,
                'is_unauthorized' => true,
                'message' => 'توکن اسنپ‌شاپ منقضی شده است. لطفاً توکن جدید را در بخش تنظیمات وارد کنید.'
            ]);
            exit();
        }

        // اگر نتیجه در pop batches یافت شد و آرایه خالی نبود
        $batchData = null;
        if ($result['success'] && !empty($result['data'])) {
            $raw = $result['data'];
            $itemsArr = is_array($raw) ? (isset($raw[0]) ? $raw : ($raw['data'] ?? [])) : [];
            if (!empty($itemsArr)) {
                $batchData = $raw;
            }
        }

        // مرحله ۲: اگر در POP Batches نبود (مثلاً سفارش قبلاً تحویل شده یا فرمت بازگشتی تفاوت دارد)
        // از لیست سفارشات اکسپرس فروشگاه استعلام می‌کنیم
        if (empty($batchData)) {
            $expOrdersRes = snapp_http_request('GET', "{$sellerCode}/orders/express?page=1");
            if ($expOrdersRes['success'] && !empty($expOrdersRes['data']['data'])) {
                foreach ($expOrdersRes['data']['data'] as $order) {
                    $orderNum = (string)($order['order_number'] ?? '');
                    $trackingId = (string)($order['tracking_id'] ?? '');
                    if ($orderNum === $query || $trackingId === $query) {
                        // استعلام جزئیات کامل این سفارش با ID داخلی اسنپ
                        $orderInternalId = $order['id'] ?? '';
                        $detailRes = snapp_http_request('GET', "{$sellerCode}/orders/express/{$orderInternalId}");
                        if ($detailRes['success'] && !empty($detailRes['data'])) {
                            $batchData = $detailRes['data'];
                        } else {
                            $batchData = $order; // دیتای موجود از لیست
                        }
                        break;
                    }
                }
            }
        }

        if (empty($batchData)) {
            echo json_encode([
                'success' => false,
                'message' => 'سفارش یا مرسوله‌ای با شماره ' . htmlspecialchars($query) . ' در اسنپ‌شاپ یافت نشد.',
                'raw' => $result
            ]);
            exit();
        }

        // تطبیق کد SKU اقلام با دیتابیس پاچین و الصاق نام‌های تعریف‌شده در پاچین
        $batchData = enrich_batch_data_with_pachin_names($batchData);

        // استخراج اطلاعات ذخیره‌شده قبلی مشتری (در صورت وجود در دیتابیس لوکال)
        try {
            $db = get_snapp_db();
            $searchOrderNum = $batchData['order_number'] ?? $query;
            $searchTrackingId = $batchData['tracking_id'] ?? $query;
            $stmtSaved = $db->prepare("SELECT customer_phone, address_area, notes FROM snapp_customers WHERE order_number = ? OR tracking_id = ? LIMIT 1");
            $stmtSaved->execute([$searchOrderNum, $searchTrackingId]);
            $savedCustomer = $stmtSaved->fetch();

            if (!$savedCustomer) {
                $stmtCrm = $db->prepare("SELECT c.phone AS customer_phone, c.address_area, o.destination_address 
                                          FROM crm_orders o 
                                          LEFT JOIN crm_customers c ON c.id = o.customer_id 
                                          WHERE (o.order_number = ? OR o.tracking_code = ?) AND o.channel = 'snapp_shop' LIMIT 1");
                $stmtCrm->execute([$searchOrderNum, $searchTrackingId]);
                $crmRow = $stmtCrm->fetch();
                if ($crmRow) {
                    $savedCustomer = [
                        'customer_phone' => $crmRow['customer_phone'] ?? '',
                        'address_area'   => $crmRow['address_area'] ?: ($crmRow['destination_address'] ?? ''),
                        'notes'          => ''
                    ];
                }
            }

            if ($savedCustomer) {
                $batchData['saved_customer_phone'] = $savedCustomer['customer_phone'] ?? '';
                $batchData['saved_address_area']   = $savedCustomer['address_area'] ?? '';
                $batchData['saved_notes']          = $savedCustomer['notes'] ?? '';
            }
        } catch (Exception $e) {
            // خطا در دیتابیس لوکال مانع از نمایش اطلاعات اصلی سفارش نمی‌شود
        }

        echo json_encode([
            'success' => true,
            'data' => $batchData
        ]);
        break;

    // ثبت و تایید کد تحویل به پیک (Verify POP Code)
    case 'verify_pickup':
        $batchToken = trim($_POST['batch_token'] ?? '');
        $code = trim($_POST['code'] ?? '');
        $panelId = trim($_POST['panel_id'] ?? '');
        $config = get_snapp_config($panelId ?: null);
        $sellerCode = $config['seller_code'] ?? 'DoG2mo';

        if (empty($batchToken) || empty($code)) {
            echo json_encode(['success' => false, 'message' => 'شناسه مرسوله (Batch) یا کد تحویل خالی است.']);
            exit();
        }

        $path = "{$sellerCode}/orders/express/{$batchToken}/pop/verify";
        $payload = ['code' => (string)$code];

        $result = snapp_http_request('POST', $path, $payload);

        if ($result['status'] === 401) {
            echo json_encode([
                'success' => false,
                'is_unauthorized' => true,
                'message' => 'توکن اسنپ‌شاپ نامعتبر یا منقضی شده است.'
            ]);
            exit();
        }

        if ($result['status'] === 200 || $result['status'] === 204) {
            // ذخیره اطلاعات مشتری و پیک در دیتابیس (بانک اطلاعات مشتریان)
            try {
                $db = get_snapp_db();
                $orderNumber = trim($_POST['order_number'] ?? '');
                $trackingId = trim($_POST['tracking_id'] ?? '');
                $customerName = trim($_POST['customer_name'] ?? '');
                $customerPhone = trim($_POST['customer_phone'] ?? '');
                $addressArea = trim($_POST['address_area'] ?? '');
                $bikerName = trim($_POST['biker_name'] ?? '');
                $bikerPhone = trim($_POST['biker_phone'] ?? '');
                $totalPrice = intval($_POST['total_price'] ?? 0);
                $itemsSummary = trim($_POST['items_summary'] ?? '');
                $notes = trim($_POST['notes'] ?? '');

                if (!empty($orderNumber)) {
                    // ۱. ذخیره در جدول قدیمی snapp_customers (سازگاری با سیستم قبلی)
                    $stmt = $db->prepare("INSERT INTO snapp_customers 
                        (order_number, tracking_id, customer_name, customer_phone, address_area, biker_name, biker_phone, delivery_code, total_price, items_summary, notes, created_at)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
                        ON DUPLICATE KEY UPDATE 
                        customer_phone = VALUES(customer_phone),
                        address_area = VALUES(address_area),
                        biker_name = VALUES(biker_name),
                        biker_phone = VALUES(biker_phone),
                        delivery_code = VALUES(delivery_code),
                        notes = VALUES(notes)");
                    $stmt->execute([
                        $orderNumber, $trackingId, $customerName, $customerPhone, 
                        $addressArea, $bikerName, $bikerPhone, $code, 
                        $totalPrice, $itemsSummary, $notes
                    ]);

                    // ۲. ثبت یکپارچه در CRM مرکزی (omnichannel)
                    require_once __DIR__ . '/crm_service.php';
                    $snappCfg = get_snapp_config($panelId ?: null);
                    crm_record_order(
                        'snapp_shop',
                        $orderNumber,
                        [
                            'phone'        => $customerPhone,
                            'full_name'    => $customerName,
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
                            'created_at'          => date('Y-m-d H:i:s'),
                        ],
                        [
                            'biker_name'    => $bikerName,
                            'biker_phone'   => $bikerPhone,
                            'delivery_code' => $code,
                            'source_note'   => $notes,
                            // شناسه پنل اسنپ برای پشتیبانی از چندین فروشگاه / چند حساب
                            'seller_code'   => $snappCfg['seller_code'] ?? '',
                            'panel_label'   => $snappCfg['panel_label'] ?? 'پنل اسنپ‌شاپ اصلی',
                        ]
                    );
                }
            } catch (Exception $e) {
                // خطای ذخیره در دیتابیس مانع از پاسخ تایید تحویل اسنپ نمی‌شود
                error_log("Snapp CRM DB Error: " . $e->getMessage());
            }

            echo json_encode([
                'success' => true,
                'message' => 'تحویل به پیک با موفقیت در اسنپ‌شاپ تایید و در بانک مشتریان ذخیره شد.',
                'data' => $result['data']
            ]);
        } else {
            $errMsg = $result['data']['message'] ?? $result['data']['error'] ?? 'کد تحویل نامعتبر است یا در تایید خطا رخ داد.';
            echo json_encode([
                'success' => false,
                'message' => $errMsg,
                'status_code' => $result['status'],
                'data' => $result['data']
            ]);
        }
        break;

    // دریافت لیست مشتریان ذخیره شده (بانک اطلاعات مشتریان اسنپ)
    case 'get_saved_customers':
        try {
            $db = get_snapp_db();
            $search = trim($_GET['search'] ?? '');
            $page = max(1, intval($_GET['page'] ?? 1));
            $limit = 20;
            $offset = ($page - 1) * $limit;

            $whereSql = "";
            $params = [];
            if (!empty($search)) {
                $whereSql = "WHERE customer_name LIKE ? OR customer_phone LIKE ? OR address_area LIKE ? OR order_number LIKE ? OR tracking_id LIKE ?";
                $term = "%{$search}%";
                $params = [$term, $term, $term, $term, $term];
            }

            $countStmt = $db->prepare("SELECT COUNT(*) FROM snapp_customers {$whereSql}");
            $countStmt->execute($params);
            $totalCount = $countStmt->fetchColumn();

            $stmt = $db->prepare("SELECT * FROM snapp_customers {$whereSql} ORDER BY id DESC LIMIT {$limit} OFFSET {$offset}");
            $stmt->execute($params);
            $customers = $stmt->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode([
                'success' => true,
                'data' => $customers,
                'total' => $totalCount,
                'page' => $page,
                'total_pages' => ceil($totalCount / $limit)
            ]);
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => 'خطا در ارتباط با دیتابیس: ' . $e->getMessage()]);
        }
        break;

    // خروجی اکسل / CSV از مشتریان
    case 'export_customers_csv':
        try {
            $db = get_snapp_db();
            $stmt = $db->query("SELECT order_number, tracking_id, customer_name, customer_phone, address_area, biker_name, biker_phone, total_price, items_summary, created_at FROM snapp_customers ORDER BY id DESC");
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename=snapp_customers_' . date('Y-m-d') . '.csv');
            
            // UTF-8 BOM for Persian Excel support
            echo "\xEF\xBB\xBF";
            $output = fopen('php://output', 'w');
            fputcsv($output, ['شماره سفارش', 'کد پیک (رهگیری)', 'نام خریدار', 'شماره موبایل مشتری', 'محدوده آدرس / محله', 'نام پیک', 'شماره پیک', 'مبلغ (تومان)', 'اقلام سفارش', 'تاریخ ثبت']);
            
            foreach ($rows as $row) {
                fputcsv($output, $row);
            }
            fclose($output);
            exit();
        } catch (Exception $e) {
            echo "خطا در استخراج فایل: " . $e->getMessage();
            exit();
        }
        break;


    // دریافت لیست سفارش‌های اکسپرس اخیر و در انتظار تحویل
    case 'get_express_orders':
        $page = intval($_GET['page'] ?? 1);
        $panelId = trim($_GET['panel_id'] ?? $_POST['panel_id'] ?? '');
        $config = get_snapp_config($panelId ?: null);
        $sellerCode = $config['seller_code'] ?? 'DoG2mo';

        $path = "{$sellerCode}/orders/express?page=" . $page;
        $result = snapp_http_request('GET', $path);

        if ($result['status'] === 401) {
            echo json_encode([
                'success' => false,
                'is_unauthorized' => true,
                'message' => 'توکن اسنپ‌شاپ منقضی شده است.'
            ]);
            exit();
        }

        if (!$result['success']) {
            echo json_encode(['success' => false, 'message' => 'خطا در دریافت لیست سفارش‌ها از اسنپ‌شاپ.']);
            exit();
        }

        $expressOrders = $result['data']['data'] ?? [];
        // تطبیق اقلام سفارش‌های اکسپرس با دیتابیس پاچین
        $expressOrders = enrich_batch_data_with_pachin_names($expressOrders);

        echo json_encode([
            'success' => true,
            'data' => $expressOrders,
            'meta' => $result['data']['meta'] ?? []
        ]);
        break;

    // ویرایش مشخصات مشتری (شماره موبایل و محدوده آدرس)
    case 'update_customer':
        try {
            $db = get_snapp_db();
            $orderNumber = trim($_POST['order_number'] ?? '');
            $customerPhone = trim($_POST['customer_phone'] ?? '');
            $addressArea = trim($_POST['address_area'] ?? '');
            $notes = isset($_POST['notes']) ? trim($_POST['notes']) : null;

            if (empty($orderNumber)) {
                echo json_encode(['success' => false, 'message' => 'شماره سفارش الزامی است.']);
                exit();
            }

            // ۱. به‌روزرسانی جدول اختصاصی snapp_customers
            if ($notes !== null) {
                $stmtSnapp = $db->prepare("UPDATE snapp_customers SET customer_phone = ?, address_area = ?, notes = ? WHERE order_number = ?");
                $stmtSnapp->execute([$customerPhone, $addressArea, $notes, $orderNumber]);
            } else {
                $stmtSnapp = $db->prepare("UPDATE snapp_customers SET customer_phone = ?, address_area = ? WHERE order_number = ?");
                $stmtSnapp->execute([$customerPhone, $addressArea, $orderNumber]);
            }

            // ۲. به‌روزرسانی در جداول CRM مرکزی (crm_orders و crm_customers)
            $stmtOrd = $db->prepare("SELECT id, customer_id FROM crm_orders WHERE order_number = ? AND channel = 'snapp_shop' LIMIT 1");
            $stmtOrd->execute([$orderNumber]);
            $orderRow = $stmtOrd->fetch();

            if ($orderRow) {
                // به‌روزرسانی آدرس مقصد در سفارش CRM
                $stmtUpdOrd = $db->prepare("UPDATE crm_orders SET destination_address = ? WHERE id = ?");
                $stmtUpdOrd->execute([$addressArea, $orderRow['id']]);

                // به‌روزرسانی شماره تلفن و محدوده در پروفایل مشتری CRM
                if (!empty($orderRow['customer_id'])) {
                    $stmtUpdCust = $db->prepare("UPDATE crm_customers SET phone = ?, address_area = ?, updated_at = NOW() WHERE id = ?");
                    $stmtUpdCust->execute([$customerPhone, $addressArea, $orderRow['customer_id']]);
                }
            }

            echo json_encode([
                'success' => true,
                'message' => 'اطلاعات مشتری (شماره موبایل و محدوده آدرس) با موفقیت به‌روزرسانی شد.',
                'data' => [
                    'order_number'   => $orderNumber,
                    'customer_phone' => $customerPhone,
                    'address_area'   => $addressArea
                ]
            ]);
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => 'خطا در ویرایش اطلاعات: ' . $e->getMessage()]);
        }
        break;


    default:
        echo json_encode(['success' => false, 'message' => 'عملیات نامعتبر است.']);
        break;
}
