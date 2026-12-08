<?php
/**
 * pachin_ui/crm_action.php
 * کنترلر ایجکس مدیریت باشگاه مشتریان و CRM چندکاناله
 */

session_start();
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/crm_service.php';

// کنترل دسترسی
if (!isset($_SESSION['user_id']) && !isset($_SESSION['user_role'])) {
    $apiKey = $_SERVER['HTTP_X_API_KEY'] ?? '';
    if ($apiKey !== UI_API_KEY) {
        http_response_code(401);
        echo json_encode(['success' => false, 'message' => 'دسترسی غیرمجاز است.']);
        exit();
    }
}

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$db = get_snapp_db();

switch ($action) {

    // ۱. دریافت آمار داشبورد
    case 'get_stats':
        try {
            $stats = crm_get_stats();
            echo json_encode(['success' => true, 'data' => $stats]);
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        break;

    // ۲. دریافت لیست فیلترشده مشتریان
    case 'get_customers':
        try {
            $search = trim($_GET['search'] ?? '');
            $channel = trim($_GET['channel'] ?? '');
            $city = trim($_GET['city'] ?? '');
            $minOrders = intval($_GET['min_orders'] ?? 0);
            $page = max(1, intval($_GET['page'] ?? 1));
            $limit = max(10, min(100, intval($_GET['limit'] ?? 20)));
            $offset = ($page - 1) * $limit;

            $where = [];
            $params = [];

            if (!empty($search)) {
                $where[] = "(c.full_name LIKE ? OR c.phone LIKE ? OR c.address_area LIKE ? OR EXISTS (SELECT 1 FROM crm_orders o WHERE o.customer_id = c.id AND (o.order_number LIKE ? OR o.tracking_code LIKE ?)))";
                $st = "%{$search}%";
                $params[] = $st; $params[] = $st; $params[] = $st; $params[] = $st; $params[] = $st;
            }

            if (!empty($channel)) {
                $where[] = "FIND_IN_SET(?, c.channels_used) > 0";
                $params[] = $channel;
            }

            if (!empty($city)) {
                $where[] = "(c.city LIKE ? OR c.address_area LIKE ?)";
                $params[] = "%{$city}%";
                $params[] = "%{$city}%";
            }

            if ($minOrders > 0) {
                $where[] = "c.total_orders_count >= ?";
                $params[] = $minOrders;
            }

            $whereSql = !empty($where) ? "WHERE " . implode(" AND ", $where) : "";

            // Count
            $countStmt = $db->prepare("SELECT COUNT(*) FROM crm_customers c {$whereSql}");
            $countStmt->execute($params);
            $total = $countStmt->fetchColumn();

            // Rows
            $stmt = $db->prepare("SELECT c.* FROM crm_customers c {$whereSql} ORDER BY c.last_order_date DESC, c.id DESC LIMIT {$limit} OFFSET {$offset}");
            $stmt->execute($params);
            $customers = $stmt->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode([
                'success' => true,
                'data' => $customers,
                'total' => intval($total),
                'page' => $page,
                'limit' => $limit,
                'total_pages' => ceil($total / $limit)
            ]);
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => 'خطا در واکشی اطلاعات: ' . $e->getMessage()]);
        }
        break;

    // ۳. دریافت پرونده و پروفایل ۳۶۰ درجه مشتری
    case 'get_customer_profile':
        try {
            $id = intval($_GET['id'] ?? 0);
            if ($id <= 0) {
                echo json_encode(['success' => false, 'message' => 'شناسه مشتری نامعتبر است.']);
                exit();
            }

            $profile = crm_get_customer_profile($id);
            if (!$profile) {
                echo json_encode(['success' => false, 'message' => 'مشتری یافت نشد.']);
                exit();
            }

            echo json_encode(['success' => true, 'data' => $profile]);
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        break;

    // ۴. ذخیره یا ویرایش مشخصات مشتری
    case 'save_customer':
        try {
            $id = intval($_POST['id'] ?? 0);
            $fullName = trim($_POST['full_name'] ?? '');
            $phone = trim($_POST['phone'] ?? '');
            $province = trim($_POST['province'] ?? '');
            $city = trim($_POST['city'] ?? '');
            $addressArea = trim($_POST['address_area'] ?? '');
            $tags = trim($_POST['tags'] ?? '');
            $notes = trim($_POST['notes'] ?? '');

            if (empty($fullName) && empty($phone)) {
                echo json_encode(['success' => false, 'message' => 'حداقل نام یا شماره تلفن مشتری الزامی است.']);
                exit();
            }

            if ($id > 0) {
                $stmt = $db->prepare("UPDATE crm_customers SET 
                    full_name = ?, phone = ?, province = ?, city = ?, 
                    address_area = ?, tags = ?, notes = ? WHERE id = ?");
                $stmt->execute([$fullName, $phone, $province, $city, $addressArea, $tags, $notes, $id]);
                echo json_encode(['success' => true, 'message' => 'مشخصات مشتری به‌روزرسانی شد.']);
            } else {
                $stmt = $db->prepare("INSERT INTO crm_customers 
                    (full_name, phone, province, city, address_area, tags, notes, first_channel, channels_used, total_orders_count, total_spent, first_order_date, last_order_date, created_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, 'manual', 'manual', 0, 0, NOW(), NOW(), NOW())");
                $stmt->execute([$fullName, $phone, $province, $city, $addressArea, $tags, $notes]);
                echo json_encode(['success' => true, 'message' => 'مشتری جدید با موفقیت ثبت شد.', 'id' => $db->lastInsertId()]);
            }
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => 'خطا: ' . $e->getMessage()]);
        }
        break;

    // ۵. ثبت سفارش دستی / تلفنی / حضوری برای مشتری
    case 'add_manual_order':
        try {
            $channel = trim($_POST['channel'] ?? 'in_person');
            $orderNumber = trim($_POST['order_number'] ?? ('ORD-' . date('Ymd-His')));
            $phone = trim($_POST['phone'] ?? '');
            $fullName = trim($_POST['full_name'] ?? 'مشتری حضوری');
            $address = trim($_POST['address'] ?? '');
            $totalPrice = intval($_POST['total_price'] ?? 0);
            $itemsSummary = trim($_POST['items_summary'] ?? '');
            $shippingMethod = trim($_POST['shipping_method'] ?? 'تحویل حضوری');
            $trackingCode = trim($_POST['tracking_code'] ?? '');
            $notes = trim($_POST['notes'] ?? '');

            $res = crm_record_order($channel, $orderNumber, [
                'phone' => $phone,
                'full_name' => $fullName,
                'address_area' => $address,
                'notes' => $notes
            ], [
                'total_price' => $totalPrice,
                'shipping_method' => $shippingMethod,
                'tracking_code' => $trackingCode,
                'destination_address' => $address,
                'items_summary' => $itemsSummary,
                'created_at' => date('Y-m-d H:i:s')
            ], [
                'manual_note' => $notes,
                'registered_by' => $_SESSION['user_id'] ?? 'admin'
            ]);

            echo json_encode([
                'success' => true,
                'message' => 'سفارش با موفقیت در پرونده مشتری ثبت شد.',
                'customer_id' => $res['customer_id']
            ]);
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => 'خطا در ثبت سفارش: ' . $e->getMessage()]);
        }
        break;

    // ۶. خروجی اکسل / CSV با پشتیبانی کامل از زبان فارسی
    case 'export_csv':
        try {
            $search = trim($_GET['search'] ?? '');
            $channel = trim($_GET['channel'] ?? '');
            $city = trim($_GET['city'] ?? '');
            $minOrders = intval($_GET['min_orders'] ?? 0);

            $where = [];
            $params = [];

            if (!empty($search)) {
                $where[] = "(c.full_name LIKE ? OR c.phone LIKE ? OR c.address_area LIKE ?)";
                $st = "%{$search}%";
                $params[] = $st; $params[] = $st; $params[] = $st;
            }
            if (!empty($channel)) {
                $where[] = "FIND_IN_SET(?, c.channels_used) > 0";
                $params[] = $channel;
            }
            if (!empty($city)) {
                $where[] = "(c.city LIKE ? OR c.address_area LIKE ?)";
                $params[] = "%{$city}%"; $params[] = "%{$city}%";
            }
            if ($minOrders > 0) {
                $where[] = "c.total_orders_count >= ?";
                $params[] = $minOrders;
            }

            $whereSql = !empty($where) ? "WHERE " . implode(" AND ", $where) : "";

            $stmt = $db->prepare("SELECT c.id, c.full_name, c.phone, c.city, c.address_area, c.channels_used, c.total_orders_count, c.total_spent, c.first_order_date, c.last_order_date FROM crm_customers c {$whereSql} ORDER BY c.id DESC");
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename=crm_customers_' . date('Y-m-d') . '.csv');
            
            echo "\xEF\xBB\xBF"; // UTF-8 BOM
            $output = fopen('php://output', 'w');
            fputcsv($output, ['شناسه', 'نام و نام خانوادگی', 'شماره موبایل', 'شهر/استان', 'محدوده آدرس / محله', 'کانال‌های خرید', 'تعداد سفارشات', 'مجموع خرید (تومان)', 'اولین خرید', 'آخرین خرید']);

            $channelTranslations = [
                'snapp_shop' => 'اسنپ‌شاپ',
                'basalam' => 'باسلام',
                'woocommerce' => 'ووکامرس/سایت',
                'telegram' => 'تلگرام',
                'bale' => 'بله',
                'instagram' => 'اینستاگرام',
                'in_person' => 'حضوری',
                'manual' => 'دستی'
            ];

            foreach ($rows as $row) {
                $chs = explode(',', $row['channels_used'] ?? '');
                $chFa = array_map(function($c) use ($channelTranslations) {
                    return $channelTranslations[trim($c)] ?? $c;
                }, $chs);
                $row['channels_used'] = implode(' + ', $chFa);

                fputcsv($output, $row);
            }
            fclose($output);
            exit();
        } catch (Exception $e) {
            echo "خطا در دانلود فایل: " . $e->getMessage();
            exit();
        }
        break;

    // ۷. دریافت سفارش‌های اسنپ از CRM (جایگزین snapp_customers قدیمی) — با پشتیبانی چندپنلی
    case 'get_snapp_orders':
        try {
            $search      = trim($_GET['search'] ?? '');
            $sellerCode  = trim($_GET['seller_code'] ?? '');   // فیلتر بر اساس کد پنل اسنپ
            $page        = max(1, intval($_GET['page'] ?? 1));
            $limit       = 20;
            $offset      = ($page - 1) * $limit;

            $where  = ["o.channel = 'snapp_shop'"];
            $params = [];

            if (!empty($search)) {
                $where[] = "(c.full_name LIKE ? OR c.phone LIKE ? OR c.address_area LIKE ? OR o.order_number LIKE ? OR o.tracking_code LIKE ?)";
                $st = "%{$search}%";
                $params[] = $st; $params[] = $st; $params[] = $st; $params[] = $st; $params[] = $st;
            }

            // فیلتر چندپنلی: seller_code داخل meta_data JSON ذخیره شده
            if (!empty($sellerCode)) {
                $where[] = "JSON_UNQUOTE(JSON_EXTRACT(o.meta_data, '$.seller_code')) = ?";
                $params[] = $sellerCode;
            }

            $whereSql = "WHERE " . implode(" AND ", $where);

            // Count
            $countStmt = $db->prepare(
                "SELECT COUNT(*) FROM crm_orders o 
                 LEFT JOIN crm_customers c ON c.id = o.customer_id 
                 {$whereSql}"
            );
            $countStmt->execute($params);
            $total = $countStmt->fetchColumn();

            // Rows — join با مشتریان برای نام و تلفن
            $stmt = $db->prepare(
                "SELECT o.id, o.order_number, o.tracking_code, o.total_price, 
                        o.items_summary, o.destination_address, o.created_at, o.meta_data,
                        c.id AS customer_id, c.full_name AS customer_name, c.phone AS customer_phone, c.address_area
                 FROM crm_orders o
                 LEFT JOIN crm_customers c ON c.id = o.customer_id
                 {$whereSql}
                 ORDER BY o.created_at DESC
                 LIMIT {$limit} OFFSET {$offset}"
            );
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // تبدیل meta_data و استخراج اطلاعات پیک + کد پنل
            foreach ($rows as &$row) {
                $meta = [];
                if (!empty($row['meta_data'])) {
                    $meta = json_decode($row['meta_data'], true) ?: [];
                }
                $row['biker_name']    = $meta['biker_name']    ?? '';
                $row['biker_phone']   = $meta['biker_phone']   ?? '';
                $row['delivery_code'] = $meta['delivery_code'] ?? '';
                $row['seller_code']   = $meta['seller_code']   ?? '';   // کد پنل برای تشخیص چندپنلی
                $row['panel_label']   = $meta['panel_label']   ?? ($row['seller_code'] ? "پنل {$row['seller_code']}" : 'اسنپ‌شاپ');
                $row['source_note']   = $meta['source_note']   ?? '';
                unset($row['meta_data']);   // حذف JSON خام از پاسخ
            }
            unset($row);

            echo json_encode([
                'success'     => true,
                'data'        => $rows,
                'total'       => intval($total),
                'page'        => $page,
                'total_pages' => max(1, ceil($total / $limit))
            ]);
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => 'خطا در واکشی سفارش‌های اسنپ: ' . $e->getMessage()]);
        }
        break;

    // ویرایش یا ثبت مشخصات مشتری و آدرس سفارش اسنپ (ساخت رکورد CRM در صورت نبودن)
    case 'update_customer':
        try {
            $orderNumber = trim($_POST['order_number'] ?? '');
            $customerPhone = trim($_POST['customer_phone'] ?? '');
            $addressArea = trim($_POST['address_area'] ?? '');

            if (empty($orderNumber)) {
                echo json_encode(['success' => false, 'message' => 'شماره سفارش الزامی است.']);
                exit();
            }

            $snappCfg = get_snapp_config($_POST['panel_id'] ?? null ?: null);
            $upsertRes = crm_upsert_snapp_customer_order($db, [
                'order_number'   => $orderNumber,
                'customer_phone' => $customerPhone,
                'address_area'   => $addressArea,
                'notes'          => isset($_POST['notes']) ? trim($_POST['notes']) : null,
                'tracking_id'    => $_POST['tracking_id'] ?? '',
                'customer_name'  => $_POST['customer_name'] ?? '',
                'biker_name'     => $_POST['biker_name'] ?? '',
                'biker_phone'    => $_POST['biker_phone'] ?? '',
                'total_price'    => $_POST['total_price'] ?? 0,
                'items_summary'  => $_POST['items_summary'] ?? '',
                'seller_code'    => $snappCfg['seller_code'] ?? '',
                'panel_label'    => $snappCfg['panel_label'] ?? 'پنل اسنپ‌شاپ اصلی',
            ]);

            echo json_encode([
                'success' => true,
                'message' => !empty($upsertRes['created_crm_order'])
                    ? 'سفارش و مشخصات مشتری با موفقیت در CRM ثبت شد.'
                    : 'مشخصات با موفقیت به‌روزرسانی شد.',
                'created_crm_order' => !empty($upsertRes['created_crm_order']),
                'data' => [
                    'order_number'   => $orderNumber,
                    'customer_phone' => $customerPhone,
                    'address_area'   => $addressArea
                ]
            ]);
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => 'خطا: ' . $e->getMessage()]);
        }
        break;

    default:
        echo json_encode(['success' => false, 'message' => 'عملیات نامعتبر است.']);
        break;
}
