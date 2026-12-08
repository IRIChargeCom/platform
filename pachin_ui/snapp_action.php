<?php
/**
 * pachin_ui/snapp_action.php
 * موتور پردازش و ارتباط با وب‌سرویس رسمی اتوماسیون اسنپ‌شاپ (SnappShop Seller API v2.5.0)
 * (کدهای قدیمی توکن وب ۷ روزه جهت نگهداری در snapp_web_legacy.php آرشیو شده‌اند)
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

// بررسی دسترسی
if (!isset($_SESSION['user_id']) && !isset($_SESSION['user_role'])) {
    $apiKey = $_SERVER['HTTP_X_API_KEY'] ?? '';
    if ($apiKey !== UI_API_KEY) {
        http_response_code(401);
        echo json_encode(['success' => false, 'message' => 'دسترسی غیرمجاز است. لطفاً وارد سیستم شوید.']);
        exit();
    }
}

/**
 * دیکود کردن اطلاعات Payload از JWT (در صورت JWT بودن توکن API)
 */
function decode_jwt_payload($jwt) {
    if (empty($jwt)) return null;
    $parts = explode('.', $jwt);
    if (count($parts) !== 3) return null;
    $payload = base64_decode(strtr($parts[1], '-_', '+/'));
    return json_decode($payload, true);
}

/**
 * ارسال درخواست به API رسمی اتوماسیون اسنپ‌شاپ با cURL
 */
function snapp_http_request($method, $path, $data = null, $panelId = null) {
    $config = get_snapp_config($panelId ?: null);
    $token = trim($config['token'] ?? '');
    $userAgent = trim($config['api_user_agent'] ?? '');

    if (empty($token)) {
        return [
            'status' => 401,
            'success' => false,
            'message' => 'توکن API اتوماسیون برای این پنل تنظیم نشده است. لطفاً از بخش تنظیمات فروشگاه‌های اسنپ‌شاپ در ووکامرس بررسی کنید.'
        ];
    }

    $base = defined('SNAPPSHOP_AUTOMATION_API_BASE') ? SNAPPSHOP_AUTOMATION_API_BASE : SNAPPSHOP_API_BASE;
    $url = rtrim($base, '/') . '/' . ltrim($path, '/');

    $headers = [
        'Accept: application/json',
        'Content-Type: application/json',
        'Authorization: Bearer ' . $token,
        'User-Agent: ' . ($userAgent !== '' ? $userAgent : 'SnappShop-Automation/2.5')
    ];

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
    curl_setopt($ch, CURLOPT_TIMEOUT, 25);

    $upperMethod = strtoupper($method);
    if ($upperMethod === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $data !== null ? (is_string($data) ? $data : json_encode($data)) : '{}');
    } elseif (in_array($upperMethod, ['PUT', 'PATCH', 'DELETE'], true)) {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $upperMethod);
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

    // دریافت وضعیت تمام پنل‌ها و پنل فعال فعلی (متصل به API اتوماسیون ووکامرس)
    case 'get_config':
    case 'get_panels':
        $full = get_snapp_full_config();
        $activePanelId = $full['active_panel'] ?? array_key_first($full['panels']);
        $activeConfig = get_snapp_config($activePanelId);

        $buildPanelStatus = function($pId, $pCfg, $isActive) {
            $token = trim($pCfg['token'] ?? '');
            $payload = decode_jwt_payload($token);
            $pStatus = empty($token) ? 'not_set' : 'active';
            $pRemainingDays = null;
            $pRemainingHours = 0;
            $pExpiresFormatted = 'بلندمدت (API رسمی)';

            if (!empty($token) && $payload && isset($payload['exp'])) {
                $exp = intval($payload['exp']);
                $diff = $exp - time();
                $pExpiresFormatted = date('Y/m/d H:i', $exp);
                if ($diff > 0) {
                    $pRemainingDays = intval(floor($diff / 86400));
                    $pRemainingHours = intval(floor(($diff % 86400) / 3600));
                } else {
                    $pStatus = 'expired';
                    $pRemainingDays = 0;
                }
            }

            return [
                'id'              => $pId,
                'is_active'       => $isActive,
                'seller_code'     => $pCfg['seller_code'] ?? 'DoG2mo',
                'panel_label'     => $pCfg['panel_label'] ?? 'پنل اسنپ‌شاپ',
                'api_user_agent'  => $pCfg['api_user_agent'] ?? '',
                'managed_by'      => $pCfg['managed_by'] ?? 'local_json',
                'status'          => $pStatus,
                'expires_at'      => $pExpiresFormatted,
                'remaining_days'  => $pRemainingDays,
                'remaining_hours' => $pRemainingHours,
                'has_user_agent'  => !empty($pCfg['api_user_agent']),
                'updated_at'      => $pCfg['token_updated_at'] ?? '-',
            ];
        };

        $panelsList = [];
        $activeSummary = null;
        foreach ($full['panels'] as $pId => $pCfg) {
            $item = $buildPanelStatus($pId, $pCfg, $pId === $activePanelId);
            $panelsList[] = $item;
            if ($pId === $activePanelId) {
                $activeSummary = $item;
            }
        }
        if (!$activeSummary) {
            $activeSummary = $buildPanelStatus($activePanelId, $activeConfig, true);
        }

        echo json_encode([
            'success'         => true,
            'auth_mode'       => 'automation_api',
            'source'          => $full['source'] ?? 'standalone_json',
            'active_panel'    => $activePanelId,
            'panels'          => $panelsList,
            'seller_code'     => $activeSummary['seller_code'],
            'panel_label'     => $activeSummary['panel_label'],
            'status'          => $activeSummary['status'],
            'expires_at'      => $activeSummary['expires_at'],
            'remaining_days'  => $activeSummary['remaining_days'],
            'remaining_hours' => $activeSummary['remaining_hours'],
            'updated_at'      => $activeSummary['updated_at'],
        ]);
        break;

    // تغییر پنل فعال (پشتیبانی از حالت 'all' برای نمایش یکپارچه تمام پنل‌ها)
    case 'set_active_panel':
        $targetPanelId = trim($_POST['panel_id'] ?? $_GET['panel_id'] ?? '');
        $full = get_snapp_full_config();
        if ($targetPanelId === 'all' || isset($full['panels'][$targetPanelId])) {
            save_snapp_json_data($full['panels'], $targetPanelId);
            echo json_encode(['success' => true, 'message' => 'پنل فعال تغییر یافت.', 'active_panel' => $targetPanelId]);
        } else {
            echo json_encode(['success' => false, 'message' => 'شناسه پنل یافت نشد.']);
        }
        break;

    // افزودن یا ویرایش مستقل پنل API اتوماسیون (قابل استفاده بدون نیاز به دسترسی SQL ووکامرس)
    case 'save_panel':
        $panelId = trim($_POST['panel_id'] ?? '');
        $panelLabel = trim($_POST['panel_label'] ?? '');
        $sellerCode = trim($_POST['seller_code'] ?? '');
        $apiUserAgent = trim($_POST['api_user_agent'] ?? '');
        $token = trim($_POST['token'] ?? '');

        if (stripos($token, 'Bearer ') === 0) {
            $token = trim(substr($token, 7));
        }

        if ($panelLabel === '' || $sellerCode === '') {
            echo json_encode(['success' => false, 'message' => 'نام پنل و کد فروشندگی (Vendor ID) الزامی هستند.']);
            exit();
        }

        $full = get_snapp_full_config();
        if ($panelId !== '' && isset($full['panels'][$panelId]) && ($full['panels'][$panelId]['managed_by'] ?? '') === 'wsc_vendors') {
            echo json_encode([
                'success' => false,
                'message' => 'این پنل هم‌اکنون به صورت خودکار از دیتابیس ووکامرس همگام می‌شود. برای ویرایش آن از بخش ووکامرس اقدام کنید یا یک پنل مستقل جدید بسازید.'
            ]);
            exit();
        }

        $localData = get_local_snapp_json_data();
        $localPanels = $localData['panels'];

        if ($panelId === '') {
            if ($token === '') {
                echo json_encode(['success' => false, 'message' => 'برای ساخت پنل جدید، وارد کردن توکن API الزامی است.']);
                exit();
            }
            $panelId = 'panel_' . substr(md5(uniqid('', true)), 0, 8);
        } else {
            // حفظ توکن قبلی در ویرایش اگر فیلد توکن خالی گذاشته شده باشد
            if ($token === '' && isset($localPanels[$panelId]['token'])) {
                $token = $localPanels[$panelId]['token'];
            }
            if ($token === '') {
                echo json_encode(['success' => false, 'message' => 'توکن API نمی‌تواند خالی باشد.']);
                exit();
            }
        }

        // حذف پنل نمونه پیش‌فرض خالی در صورت ثبت اولین پنل واقعی
        if (isset($localPanels['panel_default']) && empty($localPanels['panel_default']['token']) && $panelId !== 'panel_default') {
            unset($localPanels['panel_default']);
        }

        $localPanels[$panelId] = [
            'id'               => $panelId,
            'seller_code'      => $sellerCode,
            'panel_label'      => $panelLabel,
            'api_user_agent'   => $apiUserAgent,
            'token'            => $token,
            'auth_mode'        => 'automation_api',
            'managed_by'       => 'local_json',
            'token_updated_at' => date('Y-m-d H:i:s'),
            'token_expires_at' => null,
        ];

        $mergedForSave = array_merge($full['panels'], $localPanels);
        save_snapp_json_data($mergedForSave, $panelId);

        echo json_encode([
            'success'  => true,
            'message'  => 'پنل API اتوماسیون با موفقیت ذخیره و فعال شد.',
            'panel_id' => $panelId,
        ]);
        break;

    // حذف پنل مستقل از snapp_config.json
    case 'delete_panel':
        $targetPanelId = trim($_POST['panel_id'] ?? '');
        $full = get_snapp_full_config();

        if (!isset($full['panels'][$targetPanelId])) {
            echo json_encode(['success' => false, 'message' => 'پنل موردنظر یافت نشد.']);
            exit();
        }
        if (($full['panels'][$targetPanelId]['managed_by'] ?? '') === 'wsc_vendors') {
            echo json_encode(['success' => false, 'message' => 'پنل همگام‌شده از دیتابیس ووکامرس را باید از داخل خود ووکامرس غیرفعال کنید.']);
            exit();
        }
        if (count($full['panels']) <= 1) {
            echo json_encode(['success' => false, 'message' => 'حداقل یک پنل باید در سیستم باقی بماند.']);
            exit();
        }

        $panels = $full['panels'];
        unset($panels[$targetPanelId]);
        $nextActive = ($full['active_panel'] === $targetPanelId) ? array_key_first($panels) : $full['active_panel'];
        save_snapp_json_data($panels, $nextActive);

        echo json_encode(['success' => true, 'message' => 'پنل مستقل با موفقیت حذف شد.']);
        break;

    // استعلام و جستجوی سفارش اکسپرس از API اتوماسیون (پشتیبانی از یک پنل یا جستجو بین تمام پنل‌ها)
    case 'search_batch':
        $query = trim($_POST['query'] ?? $_GET['query'] ?? '');
        $panelId = trim($_POST['panel_id'] ?? $_GET['panel_id'] ?? '');

        if (empty($query)) {
            echo json_encode(['success' => false, 'message' => 'شماره سفارش یا کد رهگیری الزامی است.']);
            exit();
        }

        $full = get_snapp_full_config();
        $targetPanels = [];
        if ($panelId !== '' && $panelId !== 'all' && isset($full['panels'][$panelId])) {
            $targetPanels[$panelId] = $full['panels'][$panelId];
        } else {
            foreach ($full['panels'] as $pId => $pCfg) {
                if (!empty($pCfg['token'])) {
                    $targetPanels[$pId] = $pCfg;
                }
            }
        }

        if (empty($targetPanels)) {
            echo json_encode([
                'success' => false,
                'is_unauthorized' => true,
                'message' => 'هیچ پنل فعالی با توکن معتبر یافت نشد.'
            ]);
            exit();
        }

        $batchData = null;
        $lastResult = null;
        $unauthorizedCount = 0;

        // مرحله ۱: استعلام مستقیم جزئیات با order_number در پنل(های) هدف
        foreach ($targetPanels as $pId => $pCfg) {
            $pSellerCode = $pCfg['seller_code'] ?? 'DoG2mo';
            $detailPath = "vendors/{$pSellerCode}/orders/express/" . urlencode($query);
            $result = snapp_http_request('GET', $detailPath, null, $pId);
            $lastResult = $result;

            if ($result['status'] === 401) {
                $unauthorizedCount++;
                continue;
            }
            if ($result['success'] && !empty($result['data']['data']) && is_array($result['data']['data'])) {
                $batchData = $result['data']['data'];
                $batchData['_panel_id'] = $pId;
                $batchData['_panel_label'] = $pCfg['panel_label'] ?? $pSellerCode;
                $batchData['_seller_code'] = $pSellerCode;
                break;
            }
        }

        // مرحله ۲: اگر کاربر کد رهگیری (tracking_id) اسکن کرده باشد، جستجو در لیست سفارش‌های اکسپرس
        if (empty($batchData)) {
            foreach ($targetPanels as $pId => $pCfg) {
                $pSellerCode = $pCfg['seller_code'] ?? 'DoG2mo';
                for ($pageNum = 1; $pageNum <= 2; $pageNum++) {
                    $listRes = snapp_http_request('GET', "vendors/{$pSellerCode}/orders/express?page={$pageNum}&per_page=50", null, $pId);
                    if ($listRes['status'] === 401) {
                        $unauthorizedCount++;
                        break;
                    }
                    $listData = $listRes['data']['data'] ?? [];
                    if (empty($listData)) break;

                    foreach ($listData as $order) {
                        $orderNum = (string)($order['order_number'] ?? '');
                        $trackingId = (string)($order['tracking_id'] ?? '');
                        if ($orderNum === $query || $trackingId === $query) {
                            if ($orderNum !== '') {
                                $fullDetail = snapp_http_request('GET', "vendors/{$pSellerCode}/orders/express/" . urlencode($orderNum), null, $pId);
                                $batchData = ($fullDetail['success'] && !empty($fullDetail['data']['data']))
                                    ? $fullDetail['data']['data']
                                    : $order;
                            } else {
                                $batchData = $order;
                            }
                            $batchData['_panel_id'] = $pId;
                            $batchData['_panel_label'] = $pCfg['panel_label'] ?? $pSellerCode;
                            $batchData['_seller_code'] = $pSellerCode;
                            break 3;
                        }
                    }

                    $hasNext = !empty($listRes['data']['meta']['pagination']['links']['next']);
                    if (!$hasNext) break;
                }
            }
        }

        if (empty($batchData)) {
            if ($unauthorizedCount === count($targetPanels)) {
                echo json_encode([
                    'success' => false,
                    'is_unauthorized' => true,
                    'message' => 'توکن API اتوماسیون نامعتبر یا منقضی شده است.'
                ]);
                exit();
            }
            echo json_encode([
                'success' => false,
                'message' => 'سفارشی با شماره ' . htmlspecialchars($query) . ' در سفارش‌های اکسپرس یافت نشد.',
                'raw' => $lastResult
            ]);
            exit();
        }

        // تطبیق کد SKU اقلام با دیتابیس پاچین و الصاق نام‌های تعریف‌شده در پاچین (نام پاچین + نام اسنپ)
        $batchData = enrich_batch_data_with_pachin_names($batchData);

        // استخراج اطلاعات ذخیره‌شده قبلی مشتری (از جدول اختصاصی و CRM مرکزی)
        try {
            $db = get_snapp_db();
            require_once __DIR__ . '/crm_service.php';
            $searchOrderNum = trim((string)($batchData['order_number'] ?? $query));
            $searchTrackingId = trim((string)($batchData['tracking_id'] ?? $query));
            $savedMap = crm_get_saved_snapp_map($db, [[
                'order_number' => $searchOrderNum,
                'tracking_id'  => $searchTrackingId,
            ]]);
            $savedInfo = $savedMap[$searchOrderNum] ?? null;

            $batchData['saved_customer_phone'] = $savedInfo['customer_phone'] ?? '';
            $batchData['saved_address_area']   = $savedInfo['address_area'] ?? '';
            $batchData['saved_notes']          = $savedInfo['notes'] ?? '';
            $batchData['saved_crm_registered'] = !empty($savedInfo['crm_registered']);
        } catch (Exception $e) {
            // خطا در دیتابیس لوکال مانع از نمایش اطلاعات اصلی سفارش نمی‌شود
        }

        echo json_encode([
            'success' => true,
            'data' => $batchData
        ]);
        break;

    // تایید سفارش اکسپرس و درخواست پیک از طریق API اتوماسیون
    case 'approve_express_order':
        $orderNumber = trim($_POST['order_number'] ?? '');
        $pickupTime = trim($_POST['pickup_time'] ?? '');
        $panelId = trim($_POST['panel_id'] ?? '');
        $config = get_snapp_config($panelId ?: null);
        $sellerCode = $config['seller_code'] ?? 'DoG2mo';

        if (empty($orderNumber)) {
            echo json_encode(['success' => false, 'message' => 'شماره سفارش الزامی است.']);
            exit();
        }

        $path = "vendors/{$sellerCode}/orders/express/" . urlencode($orderNumber) . "/approve";
        $payload = ($pickupTime !== '') ? ['pickup_time' => $pickupTime] : null;
        $result = snapp_http_request('POST', $path, $payload, $panelId);

        if ($result['status'] === 401) {
            echo json_encode([
                'success' => false,
                'is_unauthorized' => true,
                'message' => 'توکن API اتوماسیون نامعتبر است.'
            ]);
            exit();
        }

        if ($result['success']) {
            $assignedTime = $result['data']['data']['pickup_time'] ?? ($pickupTime ?: '');
            echo json_encode([
                'success' => true,
                'message' => 'سفارش با موفقیت تایید و پیک درخواست شد.' . ($assignedTime ? " (زمان تحویل به پیک: {$assignedTime})" : ''),
                'data' => $result['data']['data'] ?? []
            ]);
        } else {
            $errMsg = $result['data']['message'] ?? $result['message'] ?? 'خطا در تایید سفارش اکسپرس.';
            echo json_encode([
                'success' => false,
                'message' => $errMsg,
                'status_code' => $result['status'],
                'data' => $result['data'] ?? null
            ]);
        }
        break;

    // ثبت و تایید کد تحویل به پیک (Verify POP Code) از طریق API اتوماسیون
    case 'verify_pickup':
        $orderNumber = trim($_POST['order_number'] ?? $_POST['batch_token'] ?? '');
        $code = trim($_POST['code'] ?? '');
        $panelId = trim($_POST['panel_id'] ?? '');
        $config = get_snapp_config($panelId ?: null);
        $sellerCode = $config['seller_code'] ?? 'DoG2mo';

        if (empty($orderNumber) || empty($code)) {
            echo json_encode(['success' => false, 'message' => 'شماره سفارش یا کد تحویل پیک خالی است.']);
            exit();
        }

        $path = "vendors/{$sellerCode}/orders/express/" . urlencode($orderNumber) . "/verify-pop";
        $payload = ['code' => (string)$code];

        $result = snapp_http_request('POST', $path, $payload, $panelId);

        if ($result['status'] === 401) {
            echo json_encode([
                'success' => false,
                'is_unauthorized' => true,
                'message' => 'توکن API اتوماسیون نامعتبر یا منقضی شده است.'
            ]);
            exit();
        }

        if ($result['status'] === 200 || $result['status'] === 204) {
            // ذخیره اطلاعات مشتری و پیک در دیتابیس (بانک اطلاعات مشتریان و CRM مرکزی)
            try {
                $db = get_snapp_db();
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
                    require_once __DIR__ . '/crm_service.php';
                    $snappCfg = get_snapp_config($panelId ?: null);
                    crm_upsert_snapp_customer_order($db, [
                        'order_number'   => $orderNumber,
                        'tracking_id'    => $trackingId,
                        'customer_name'  => $customerName,
                        'customer_phone' => $customerPhone,
                        'address_area'   => $addressArea,
                        'biker_name'     => $bikerName,
                        'biker_phone'    => $bikerPhone,
                        'delivery_code'  => $code,
                        'total_price'    => $totalPrice,
                        'items_summary'  => $itemsSummary,
                        'notes'          => $notes,
                        'seller_code'    => $snappCfg['seller_code'] ?? '',
                        'panel_label'    => $snappCfg['panel_label'] ?? 'پنل اسنپ‌شاپ اصلی',
                    ]);
                }
            } catch (Exception $e) {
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


    // دریافت لیست سفارش‌های اکسپرس از API اتوماسیون (پشتیبانی از همه پنل‌ها هم‌زمان یا فیلتر یک پنل خاص)
    case 'get_express_orders':
        $page = max(1, intval($_GET['page'] ?? 1));
        $perPage = min(50, max(10, intval($_GET['per_page'] ?? 30)));
        $statusFilter = trim($_GET['status'] ?? '');
        $pickupTime = trim($_GET['pickup_time'] ?? '');
        $panelId = trim($_GET['panel_id'] ?? $_POST['panel_id'] ?? '');

        $queryParts = [
            'page=' . $page,
            'per_page=' . $perPage,
        ];
        $allowedStatuses = ['pending', 'approved', 'delivered', 'canceled', 'nfc', 'auto_nfc'];
        if ($statusFilter !== '' && $statusFilter !== 'all') {
            foreach (explode(',', $statusFilter) as $st) {
                $st = trim($st);
                if (in_array($st, $allowedStatuses, true)) {
                    $queryParts[] = 'status[]=' . urlencode($st);
                }
            }
        }
        if ($pickupTime !== '') {
            $queryParts[] = 'pickup_time=' . urlencode($pickupTime);
        }
        $qs = implode('&', $queryParts);

        $full = get_snapp_full_config();
        $targetPanels = [];
        if ($panelId !== '' && $panelId !== 'all' && isset($full['panels'][$panelId])) {
            $targetPanels[$panelId] = $full['panels'][$panelId];
        } else {
            foreach ($full['panels'] as $pId => $pCfg) {
                if (!empty($pCfg['token'])) {
                    $targetPanels[$pId] = $pCfg;
                }
            }
        }

        if (empty($targetPanels)) {
            echo json_encode([
                'success' => false,
                'is_unauthorized' => true,
                'message' => 'هیچ پنل فعالی با توکن معتبر یافت نشد.'
            ]);
            exit();
        }

        $expressOrders = [];
        $panelErrors = [];
        $unauthorizedCount = 0;

        foreach ($targetPanels as $pId => $pCfg) {
            $pSellerCode = $pCfg['seller_code'] ?? 'DoG2mo';
            $pLabel = $pCfg['panel_label'] ?? $pSellerCode;
            $path = "vendors/{$pSellerCode}/orders/express?{$qs}";
            $result = snapp_http_request('GET', $path, null, $pId);

            if ($result['status'] === 401) {
                $unauthorizedCount++;
                $panelErrors[] = "{$pLabel}: توکن نامعتبر یا منقضی است.";
                continue;
            }
            if (!$result['success']) {
                $panelErrors[] = "{$pLabel}: " . ($result['data']['message'] ?? $result['message'] ?? 'خطا در دریافت سفارش‌ها');
                continue;
            }

            $rows = $result['data']['data'] ?? [];
            foreach ($rows as $row) {
                $row['_panel_id'] = $pId;
                $row['_panel_label'] = $pLabel;
                $row['_seller_code'] = $pSellerCode;
                $expressOrders[] = $row;
            }
        }

        if (empty($expressOrders) && $unauthorizedCount === count($targetPanels)) {
            echo json_encode([
                'success' => false,
                'is_unauthorized' => true,
                'message' => 'توکن API اتوماسیون نامعتبر یا منقضی شده است.'
            ]);
            exit();
        }

        // مرتب‌سازی یکپارچه سفارش‌های تمام پنل‌ها بر اساس جدیدترین زمان ثبت
        if (count($targetPanels) > 1 && count($expressOrders) > 1) {
            usort($expressOrders, function($a, $b) {
                return strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? ''));
            });
        }

        // تطبیق اقلام سفارش‌های اکسپرس با دیتابیس پاچین
        $expressOrders = enrich_batch_data_with_pachin_names($expressOrders);

        // استخراج وضعیت ثبت در CRM و شماره/محدوده ذخیره‌شده برای هر سفارش
        try {
            if (!empty($expressOrders)) {
                $db = get_snapp_db();
                require_once __DIR__ . '/crm_service.php';
                $orderPairs = [];
                foreach ($expressOrders as $eo) {
                    $orderPairs[] = [
                        'order_number' => $eo['order_number'] ?? '',
                        'tracking_id'  => $eo['tracking_id'] ?? '',
                    ];
                }
                $savedMap = crm_get_saved_snapp_map($db, $orderPairs);
                foreach ($expressOrders as &$eo) {
                    $on = trim((string)($eo['order_number'] ?? ''));
                    $info = $savedMap[$on] ?? null;
                    $eo['saved_customer_phone'] = $info['customer_phone'] ?? '';
                    $eo['saved_address_area']   = $info['address_area'] ?? '';
                    $eo['saved_notes']          = $info['notes'] ?? '';
                    $eo['saved_crm_registered'] = !empty($info['crm_registered']);
                }
                unset($eo);
            }
        } catch (Exception $e) {
            // خطای خواندن CRM مانع نمایش لیست سفارش‌ها نمی‌شود
        }

        echo json_encode([
            'success' => true,
            'data' => $expressOrders,
            'meta' => $result['data']['meta'] ?? []
        ]);
        break;

    // ثبت یا ویرایش مشخصات مشتری (شماره موبایل و محدوده آدرس) + ثبت خودکار در CRM در صورت نبودن
    case 'update_customer':
        try {
            $db = get_snapp_db();
            require_once __DIR__ . '/crm_service.php';

            $orderNumber = trim($_POST['order_number'] ?? '');
            $customerPhone = trim($_POST['customer_phone'] ?? '');
            $addressArea = trim($_POST['address_area'] ?? '');
            $notes = isset($_POST['notes']) ? trim($_POST['notes']) : null;
            $panelId = trim($_POST['panel_id'] ?? '');

            if (empty($orderNumber)) {
                echo json_encode(['success' => false, 'message' => 'شماره سفارش الزامی است.']);
                exit();
            }

            $snappCfg = get_snapp_config($panelId ?: null);
            $upsertRes = crm_upsert_snapp_customer_order($db, [
                'order_number'   => $orderNumber,
                'customer_phone' => $customerPhone,
                'address_area'   => $addressArea,
                'notes'          => $notes,
                'tracking_id'    => $_POST['tracking_id'] ?? '',
                'customer_name'  => $_POST['customer_name'] ?? '',
                'biker_name'     => $_POST['biker_name'] ?? '',
                'biker_phone'    => $_POST['biker_phone'] ?? '',
                'total_price'    => $_POST['total_price'] ?? 0,
                'items_summary'  => $_POST['items_summary'] ?? '',
                'seller_code'    => $snappCfg['seller_code'] ?? '',
                'panel_label'    => $snappCfg['panel_label'] ?? 'پنل اسنپ‌شاپ اصلی',
            ]);

            $createdNew = !empty($upsertRes['created_crm_order']);
            echo json_encode([
                'success' => true,
                'message' => $createdNew
                    ? 'سفارش و مشخصات مشتری با موفقیت در CRM ثبت شد.'
                    : 'اطلاعات مشتری (شماره موبایل و محدوده آدرس) با موفقیت به‌روزرسانی شد.',
                'created_crm_order' => $createdNew,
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
