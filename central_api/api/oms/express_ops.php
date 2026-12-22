<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../services/oms/Phase4OpsService.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = strtolower(trim((string) ($_GET['action'] ?? '')));
$body = ($method === 'POST') ? oms_read_json_body() : [];
if ($action === '' && isset($body['action'])) {
    $action = strtolower(trim((string) $body['action']));
}

$notifyFastPush = in_array($action, ['scan', 'correct_mistake', 'undo_pick'], true);

oms_handle_endpoint(function (PDO $db, RbacContext $rbac) use ($method, $action, $body): array {
    $svc = new Phase4OpsService($db);
    $headerActorId = $rbac->getUserId() ?? (!empty($_SERVER['HTTP_X_USER_ID']) ? (int) $_SERVER['HTTP_X_USER_ID'] : null);
    $headerUsername = $rbac->getUsername() ?? (!empty($_SERVER['HTTP_X_USERNAME']) ? trim((string) $_SERVER['HTTP_X_USERNAME']) : null);

    if ($method === 'GET') {
        $rbac->requirePermission('oms_station_2', ['oms_station_2_express_pop', 'oms_station_2_manual_order', 'oms_station_2_print'], 'شما مجوز دسترسی به ایستگاه ۲ را ندارید.');
        if ($action === 'unit_history') {
            $uid = (int) ($_GET['unit_id'] ?? 0);
            $rbac->requireUnitLocationAccess($db, $uid);
            return $svc->getUnitActorHistory($uid);
        }
        if ($action === 'snapp_details') {
            if (!$rbac->getFieldPermission('show_sales_source')) {
                throw new OmsDomainException('مشاهده جزئیات کانال فروش برای گروه کاربری شما مجاز نیست.', 403, 'FIELD_PERMISSION_DENIED');
            }
            $uid = (int) ($_GET['unit_id'] ?? 0);
            $rbac->requireUnitLocationAccess($db, $uid);
            return $svc->fetchExpressSnappDetails($uid);
        }
        $vendorId = isset($_GET['vendor_id']) && $_GET['vendor_id'] !== '' ? (int) $_GET['vendor_id'] : null;
        return $svc->getExpressQueue($vendorId);
    }

    if ($method === 'POST') {
        if ($rbac->getUserId() !== null) {
            $body['actor_id'] = $rbac->getUserId();
            $body['actor_username'] = $rbac->getUsername();
        } else {
            if (!isset($body['actor_id']) && $headerActorId !== null) {
                $body['actor_id'] = $headerActorId;
            }
            if (!isset($body['actor_username']) && $headerUsername !== null) {
                $body['actor_username'] = $headerUsername;
            }
        }

        if ($action === 'print_initial') {
            $rbac->requirePermission('oms_station_2_print', ['oms_station_2', 'oms_station_1', 'oms_hub'], 'شما مجوز چاپ برچسب/فیش را ندارید.');
        } else {
            $rbac->requirePermission('oms_station_2_express_pop', ['oms_station_2'], 'شما مجوز عملیات تحویل اکسپرس و بسته‌بندی ایستگاه ۲ را ندارید.');
        }

        if (isset($body['unit_id']) && (int) $body['unit_id'] > 0) {
            $rbac->requireUnitLocationAccess($db, (int) $body['unit_id']);
        }
        if (!empty($body['unit_ids']) && is_array($body['unit_ids'])) {
            foreach ($body['unit_ids'] as $uid) {
                $rbac->requireUnitLocationAccess($db, (int) $uid);
            }
        }
        if (!empty($body['allow_no_barcode']) && !$rbac->getFieldPermission('allow_without_barcode')) {
            throw new OmsDomainException('ثبت بدون بارکد برای گروه کاربری شما مجاز نیست.', 403, 'FIELD_PERMISSION_DENIED');
        }
        if (!empty($body['free_substitution']) && !$rbac->getFieldPermission('allow_free_substitution')) {
            throw new OmsDomainException('جایگزینی آزاد کالا برای گروه کاربری شما مجاز نیست.', 403, 'FIELD_PERMISSION_DENIED');
        }
        if (isset($body['source_location_id']) && $body['source_location_id'] !== '' && (int) $body['source_location_id'] > 0) {
            if (!$rbac->getFieldPermission('allow_manual_warehouse_override')) {
                throw new OmsDomainException('تغییر دستی انبار برای گروه کاربری شما مجاز نیست.', 403, 'FIELD_PERMISSION_DENIED');
            }
            $rbac->requireLocationAccess($db, (int) $body['source_location_id']);
        } elseif ($rbac->getAllowedLocationCodes() !== null && $action === 'scan') {
            // Bind scan source location to user's allowed warehouse when warehouse-scoped
            $allowedLocId = $rbac->resolveDefaultAllowedLocationId($db);
            if ($allowedLocId !== null) {
                $body['source_location_id'] = $allowedLocId;
            }
        }

        switch ($action) {
            case 'scan':
                return $svc->expressScanBox($body);
            case 'basket_check':
                return $svc->expressBasketCheckUnit($body);
            case 'print_initial':
                return $svc->enqueueStation2InitialLabelsAndReceipt($body);
            case 'approve_express':
                return $svc->expressApproveOrder($body);
            case 'verify_pop':
                $checkOrderNum = trim((string) ($body['order_number'] ?? ''));
                if ($checkOrderNum === '' && !empty($body['unit_id'])) {
                    $uOrdStmt = $db->prepare("SELECT order_number FROM oms_units WHERE id = :id LIMIT 1");
                    $uOrdStmt->execute([':id' => (int) $body['unit_id']]);
                    $checkOrderNum = trim((string) ($uOrdStmt->fetchColumn() ?: ''));
                }
                if ($checkOrderNum !== '') {
                    require_once __DIR__ . '/../../services/oms/CancellationTrackingService.php';
                    $openCancel = (new CancellationTrackingService($db))->getOpenCancelInfoForOrder($checkOrderNum);
                    if ($openCancel) {
                        throw new OmsDomainException(
                            "این سفارش ({$checkOrderNum}) توسط اسنپ‌شاپ لغو شده است — تحویل به پیک مسدود شد. لطفاً کالا را به قفسه برگردانید.",
                            409,
                            'ORDER_CANCELED_BLOCKED'
                        );
                    }
                }
                return $svc->expressVerifyPop($body);
            case 'correct_mistake':
                return $svc->expressCorrectMistake($body);
            case 'undo_pick':
                return $svc->undoPickAndStage($body);
            case 'update_crm':
                return $svc->updateOrderCustomerCrm($body);
            default:
                throw new OmsValidationException("عملیات نامعتبر در ایستگاه ۲: {$action}");
        }
    }

    throw new OmsValidationException("متد درخواست پشتیبانی نمی‌شود: {$method}");
}, $notifyFastPush);
