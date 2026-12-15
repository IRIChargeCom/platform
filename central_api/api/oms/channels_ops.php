<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../services/oms/Phase4OpsService.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = strtolower(trim((string) ($_GET['action'] ?? '')));
$body = ($method === 'POST') ? oms_read_json_body() : [];
if ($action === '' && isset($body['action'])) {
    $action = strtolower(trim((string) $body['action']));
}
if ($action === '') {
    $action = ($method === 'GET') ? 'list' : 'create_order';
}

$notifyFastPush = ($action === 'create_order');

oms_handle_endpoint(function (PDO $db, RbacContext $rbac) use ($method, $action, $body): array {
    $svc = new Phase4OpsService($db);
    $headerActorId = $rbac->getUserId() ?? (!empty($_SERVER['HTTP_X_USER_ID']) ? (int) $_SERVER['HTTP_X_USER_ID'] : null);
    $headerUsername = $rbac->getUsername() ?? (!empty($_SERVER['HTTP_X_USERNAME']) ? trim((string) $_SERVER['HTTP_X_USERNAME']) : null);

    if ($method === 'GET') {
        if ($action === 'orders') {
            $rbac->requirePermission('oms_station_2_manual_order', ['oms_station_2', 'oms_station_3'], 'شما مجوز مشاهده سفارشات دستی را ندارید.');
            return $svc->listRecentOrdersForReturns([
                'q' => $_GET['q'] ?? '',
                'channel_code' => $_GET['channel_code'] ?? '',
                'limit' => $_GET['limit'] ?? 40,
            ]);
        }
        $rbac->requirePermission('oms_hub', ['oms_station_2_manual_order', 'oms_station_2', 'berelian_settlement'], 'شما مجوز دسترسی به کانال‌های فروش را ندارید.');
        $activeOnly = !empty($_GET['active_only']);
        return ['channels' => $svc->listSalesChannels($activeOnly)];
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
        switch ($action) {
            case 'save':
                $rbac->requirePermission('berelian_settlement', [], 'فقط مدیر یا حسابدار مجاز به تغییر کانال‌های فروش است.');
                return $svc->saveSalesChannel($body, [
                    'actor_id' => $body['actor_id'] ?? null,
                    'actor_username' => $body['actor_username'] ?? null,
                ]);
            case 'create_order':
                $rbac->requirePermission('oms_station_2_manual_order', ['oms_station_2'], 'شما مجوز ثبت سفارش دستی/حضوری را ندارید.');
                if (!$rbac->getFieldPermission('show_sales_source')) {
                    if (strtoupper(trim((string) ($body['channel_code'] ?? ''))) === 'ONLINE' || empty($body['channel_code'])) {
                        $body['channel_code'] = 'ONLINE_IN_STORE';
                    }
                }
                if (isset($body['source_location_id']) && $body['source_location_id'] !== '' && (int) $body['source_location_id'] > 0) {
                    if (!$rbac->getFieldPermission('allow_manual_warehouse_override')) {
                        throw new OmsDomainException('تغییر دستی انبار برای گروه کاربری شما مجاز نیست.', 403, 'FIELD_PERMISSION_DENIED');
                    }
                    $rbac->requireLocationAccess($db, (int) $body['source_location_id']);
                } elseif ($rbac->getAllowedLocationCodes() !== null) {
                    $defaultLocId = $rbac->resolveDefaultAllowedLocationId($db);
                    if ($defaultLocId !== null) {
                        $body['source_location_id'] = $defaultLocId;
                    }
                }
                if (!empty($body['items']) && is_array($body['items'])) {
                    foreach ($body['items'] as &$it) {
                        if (isset($it['source_location_id']) && (int) $it['source_location_id'] > 0) {
                            if (!$rbac->getFieldPermission('allow_manual_warehouse_override')) {
                                throw new OmsDomainException('تغییر دستی انبار برای گروه کاربری شما مجاز نیست.', 403, 'FIELD_PERMISSION_DENIED');
                            }
                            $rbac->requireLocationAccess($db, (int) $it['source_location_id']);
                        } elseif ($rbac->getAllowedLocationCodes() !== null && isset($body['source_location_id'])) {
                            $it['source_location_id'] = (int) $body['source_location_id'];
                        }
                    }
                    unset($it);
                }
                return $svc->createManualChannelOrder($body);
            default:
                throw new OmsValidationException("عملیات نامعتبر در بخش کانال‌های فروش: {$action}");
        }
    }

    throw new OmsValidationException("متد درخواست نامعتبر است: {$method}");
}, $notifyFastPush);
