<?php
// central_api/api/accounting_documents.php

header("Content-Type: application/json; charset=UTF-8");
require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';

check_api_key([UI_API_KEY]);

try {
    $database = new Database();
    $db = $database->getConnection();

    // Helper functions for Jalali Date
    if (!function_exists('format_jalali_from_int')) {
        function format_jalali_from_int($intDate) {
            if (empty($intDate) || strlen((string)$intDate) !== 8) {
                return 'نامشخص';
            }
            $dateStr = (string)$intDate;
            $y = substr($dateStr, 0, 4);
            $m = substr($dateStr, 4, 2);
            $d = substr($dateStr, 6, 2);
            return "$y/$m/$d";
        }
    }

    if (!function_exists('gregorian_to_jalali')) {
        function gregorian_to_jalali($gy, $gm, $gd, $mod = '') {
            $g_d_m = array(0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334);
            if ($gy > 1600) {
                $jy = 979;
                $gy -= 1600;
            } else {
                $jy = 0;
                $gy -= 621;
            }
            $gy2 = ($gm > 2) ? ($gy + 1) : $gy;
            $days = (365 * $gy) + ((int)(($gy2 + 3) / 4)) - ((int)(($gy2 + 99) / 100)) + ((int)(($gy2 + 399) / 400)) - 80 + $gd + $g_d_m[$gm - 1];
            $jy += 33 * ((int)($days / 12053));
            $days %= 12053;
            $jy += 4 * ((int)($days / 1461));
            $days %= 1461;
            if ($days > 365) {
                $jy += (int)(($days - 1) / 365);
                $days = ($days - 1) % 365;
            }
            $jm = ($days < 186) ? 1 + (int)($days / 31) : 7 + (int)(($days - 186) / 30);
            $jd = 1 + (($days < 186) ? ($days % 31) : (($days - 186) % 30));
            return ($mod == '') ? array($jy, $jm, $jd) : $jy . $mod . $jm . $mod . $jd;
        }
    }

    if (!function_exists('format_jalali_datetime')) {
        function format_jalali_datetime($mysql_datetime) {
            if (empty($mysql_datetime) || $mysql_datetime === '0000-00-00 00:00:00' || $mysql_datetime === '0000-00-00') {
                return 'نامعتبر';
            }
            $timestamp = strtotime($mysql_datetime);
            if ($timestamp === false) return 'نامعتبر';
            $g_y = date('Y', $timestamp);
            $g_m = date('n', $timestamp);
            $g_d = date('j', $timestamp);
            $time = date('H:i', $timestamp);
            list($j_y, $j_m, $j_d) = gregorian_to_jalali($g_y, $g_m, $g_d);
            $j_m = str_pad($j_m, 2, '0', STR_PAD_LEFT);
            $j_d = str_pad($j_d, 2, '0', STR_PAD_LEFT);
            return "$j_y/$j_m/$j_d $time";
        }
    }

    // --- Details View ---
    if (isset($_GET['code']) && isset($_GET['type'])) {
        $docCode = (int)$_GET['code'];
        $docType = $_GET['type'];

        $stmt = $db->prepare("
            SELECT snapshot_data FROM accounting_document_snapshots
            WHERE document_code = :doc_code AND document_type = :doc_type
            LIMIT 1
        ");
        $stmt->execute([':doc_code' => $docCode, ':doc_type' => $docType]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Document not found']);
            exit();
        }

        $snapshot = json_decode($row['snapshot_data'], true);
        if (isset($snapshot['Header']['Date'])) {
            $snapshot['Header']['JalaliDate'] = format_jalali_from_int($snapshot['Header']['Date']);
        }

        $items = $snapshot['Items'] ?? [];
        $docWhId = isset($items[0]['WarehouseId']) ? (int)$items[0]['WarehouseId'] : (isset($snapshot['Header']['WarehouseId']) ? (int)$snapshot['Header']['WarehouseId'] : 1);
        $snapshot['Header']['WarehouseId'] = $docWhId;

        // Enrich items with ProductName from product_variants
        if (isset($snapshot['Items']) && is_array($snapshot['Items'])) {
            foreach ($snapshot['Items'] as &$item) {
                $sku = $item['SKU'] ?? '';
                $itemCode = $item['ItemCode'] ?? null;
                $fullName = null;

                if (!empty($sku)) {
                    $pStmt = $db->prepare("SELECT full_name FROM product_variants WHERE sku = :sku LIMIT 1");
                    $pStmt->execute([':sku' => $sku]);
                    $fullName = $pStmt->fetchColumn();
                }

                if (!$fullName && $itemCode !== null) {
                    $pStmt = $db->prepare("SELECT full_name FROM product_variants WHERE ItemCode = :item_code LIMIT 1");
                    $pStmt->execute([':item_code' => $itemCode]);
                    $fullName = $pStmt->fetchColumn();
                }

                $item['ProductName'] = $fullName ? $fullName : 'کالای تعریف نشده در پاچین';
            }
        }

        echo json_encode([
            'success' => true,
            'data' => $snapshot
        ]);
        exit();
    }

    // --- List View ---
    $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
    $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 20;
    $offset = ($page - 1) * $limit;
    $search = isset($_GET['search']) ? $_GET['search'] : '';
    $typeFilter = isset($_GET['doc_type']) ? $_GET['doc_type'] : '';
    $customerFilter = isset($_GET['customer']) ? $_GET['customer'] : '';
    $fromDateFilter = isset($_GET['from_date']) ? (int)$_GET['from_date'] : 0;
    $toDateFilter = isset($_GET['to_date']) ? (int)$_GET['to_date'] : 0;
    $warehouseFilter = isset($_GET['warehouse_id']) ? (int)$_GET['warehouse_id'] : 0;

    $whereClause = "WHERE 1=1";
    $params = [];

    if (!empty($search)) {
        // Search by InvoiceNumber in JSON, or document_code
        $whereClause .= " AND (s.document_code = :search_code OR JSON_UNQUOTE(JSON_EXTRACT(s.snapshot_data, '$.Header.InvoiceNumber')) LIKE :search_inv)";
        $params[':search_code'] = (int)$search;
        $params[':search_inv'] = "%$search%";
    }

    if (!empty($typeFilter)) {
        $whereClause .= " AND s.document_type = :doc_type";
        $params[':doc_type'] = $typeFilter;
    }

    if (!empty($customerFilter)) {
        $whereClause .= " AND JSON_UNQUOTE(JSON_EXTRACT(s.snapshot_data, '$.Header.CustomerCode')) = :customer";
        $params[':customer'] = $customerFilter;
    }

    if ($fromDateFilter > 0) {
        $whereClause .= " AND CAST(JSON_UNQUOTE(JSON_EXTRACT(s.snapshot_data, '$.Header.Date')) AS UNSIGNED) >= :from_date";
        $params[':from_date'] = $fromDateFilter;
    }

    if ($toDateFilter > 0) {
        $whereClause .= " AND CAST(JSON_UNQUOTE(JSON_EXTRACT(s.snapshot_data, '$.Header.Date')) AS UNSIGNED) <= :to_date";
        $params[':to_date'] = $toDateFilter;
    }

    if ($warehouseFilter > 0) {
        $whereClause .= " AND CAST(COALESCE(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(s.snapshot_data, '$.Items[0].WarehouseId')), 'null'), JSON_UNQUOTE(JSON_EXTRACT(s.snapshot_data, '$.Header.WarehouseId'))) AS UNSIGNED) = :warehouse_id";
        $params[':warehouse_id'] = $warehouseFilter;
    }

    // Get Total Count
    $countQuery = "SELECT COUNT(*) FROM accounting_document_snapshots s $whereClause";
    $countStmt = $db->prepare($countQuery);
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();

    // Get Paginated Rows
    $query = "
        SELECT s.id, s.document_code, s.document_type, s.snapshot_data, s.last_updated_at, w.name AS warehouse_name
        FROM accounting_document_snapshots s
        LEFT JOIN warehouses w ON w.id = CAST(COALESCE(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(s.snapshot_data, '$.Items[0].WarehouseId')), 'null'), JSON_UNQUOTE(JSON_EXTRACT(s.snapshot_data, '$.Header.WarehouseId'))) AS UNSIGNED)
        $whereClause 
        ORDER BY s.last_updated_at DESC 
        LIMIT :limit OFFSET :offset
    ";
    $stmt = $db->prepare($query);
    foreach ($params as $key => $val) {
        $stmt->bindValue($key, $val);
    }
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $documents = [];
    foreach ($rows as $row) {
        $snapshot = json_decode($row['snapshot_data'], true);
        if (!$snapshot) continue;

        $header = $snapshot['Header'] ?? [];
        $items = $snapshot['Items'] ?? [];

        // Determine user-friendly Persian type label
        $typeLabel = 'سند ناشناخته';
        $typeClass = 'bg-secondary';
        switch ($row['document_type']) {
            case 'khoroj_order':
                $typeLabel = 'پیش‌فاکتور فروش (رزرو)';
                $typeClass = 'bg-warning text-dark';
                break;
            case 'khoroj':
                $status = isset($header['Status']) ? $header['Status'] : '';
                if (str_contains($status, 'مرجوع') || str_contains($status, 'برگشت')) {
                    $typeLabel = 'برگشت از خرید (خروجی)';
                    $typeClass = 'bg-danger';
                } else {
                    $typeLabel = 'فاکتور فروش (کاهش موجودی)';
                    $typeClass = 'bg-danger';
                }
                break;
            case 'vorod_order':
                $typeLabel = 'سفارش خرید';
                $typeClass = 'bg-info text-dark';
                break;
            case 'vorod':
                $status = isset($header['Status']) ? $header['Status'] : '';
                if (str_contains($status, 'مرجوع') || str_contains($status, 'برگشت') || str_contains($status, 'فروش')) {
                    $typeLabel = 'برگشت از فروش (ورودی)';
                    $typeClass = 'bg-success';
                } else {
                    $typeLabel = 'فاکتور خرید (افزایش موجودی)';
                    $typeClass = 'bg-success';
                }
                break;
        }

        $docWhId = isset($items[0]['WarehouseId']) ? (int)$items[0]['WarehouseId'] : (isset($header['WarehouseId']) ? (int)$header['WarehouseId'] : 1);
        $documents[] = [
            'id' => $row['id'],
            'document_code' => $row['document_code'],
            'document_type' => $row['document_type'],
            'type_label' => $typeLabel,
            'type_class' => $typeClass,
            'last_updated_at' => format_jalali_datetime($row['last_updated_at']),
            'invoice_number' => $header['InvoiceNumber'] ?? $row['document_code'],
            'customer_code' => $header['CustomerCode'] ?? '-',
            'date' => isset($header['Date']) ? format_jalali_from_int($header['Date']) : '-',
            'total_amount' => $header['TotalAmount'] ?? 0,
            'warehouse_id' => $docWhId,
            'warehouse_name' => $row['warehouse_name'] ?? 'انبار کد ' . $docWhId,
            'status_text' => $header['Status'] ?? '-',
            'items_count' => count($items)
        ];
    }

    echo json_encode([
        'success' => true,
        'data' => $documents,
        'pagination' => [
            'total' => $total,
            'page' => $page,
            'pages' => ceil($total / $limit)
        ]
    ]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
