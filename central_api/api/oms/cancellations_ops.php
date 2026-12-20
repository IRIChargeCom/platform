<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../services/oms/CancellationTrackingService.php';

oms_handle_endpoint(function (PDO $db, RbacContext $rbac): array {
    $svc = new CancellationTrackingService($db);
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $action = strtolower(trim((string) ($_GET['action'] ?? 'list')));

    $actorId = $rbac->getUserId() ?? (!empty($_SERVER['HTTP_X_USER_ID']) ? (int) $_SERVER['HTTP_X_USER_ID'] : null);
    $actorUsername = $rbac->getUsername() ?? (!empty($_SERVER['HTTP_X_USERNAME']) ? trim((string) $_SERVER['HTTP_X_USERNAME']) : null);
    $showPhone = $rbac->getFieldPermission('show_customer_phone');

    if ($method === 'GET') {
        $rbac->requirePermission('oms_hub', ['oms_station_1', 'oms_station_2', 'oms_station_3', 'oms_station_4', 'snapp_orders', 'orders_manage']);
        if ($action === 'summary') {
            return $svc->getSummaryCounts();
        }
        return $svc->listAlerts([
            'cancel_stage' => $_GET['cancel_stage'] ?? '',
            'vendor_id' => $_GET['vendor_id'] ?? 0,
            'followup_status' => $_GET['followup_status'] ?? '',
            'search' => $_GET['search'] ?? '',
            'limit' => $_GET['limit'] ?? 150,
        ], $showPhone);
    }

    if ($method === 'POST') {
        $body = oms_read_json_body();
        $postAction = strtolower(trim((string) ($_GET['action'] ?? ($body['action'] ?? ''))));
        $actorId = $actorId ?? (isset($body['actor_id']) ? (int) $body['actor_id'] : null);
        $actorUsername = $actorUsername ?? (isset($body['actor_username']) ? trim((string) $body['actor_username']) : null);

        switch ($postAction) {
            case 'sync_now':
                $rbac->requirePermission('oms_hub', ['oms_station_1', 'oms_station_2', 'oms_station_3', 'oms_station_4', 'snapp_orders', 'orders_manage']);
                $vendorId = isset($body['vendor_id']) ? (int) $body['vendor_id'] : 0;
                $maxPages = isset($body['max_pages']) ? (int) $body['max_pages'] : CancellationTrackingService::DEFAULT_MAX_PAGES_PER_SYNC;
                if ($vendorId > 0) {
                    return $svc->syncVendorCancellations($vendorId, true, $maxPages, true);
                }
                $vendors = $db->query("SELECT id FROM oms_vendors WHERE is_active = 1 ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
                $results = [];
                $errors = [];
                $syncedVendors = 0;
                $skippedCooldown = 0;
                $enrichedCount = 0;
                $historyPages = 0;
                $anyHasMore = false;
                $totalAlerts = 0;
                foreach ($vendors as $vid) {
                    try {
                        $r = $svc->syncVendorCancellations((int) $vid, true, $maxPages, true);
                        $results[] = $r;
                        if (!empty($r['cooldown'])) {
                            $skippedCooldown++;
                        } else {
                            $syncedVendors++;
                        }
                        if (!empty($r['has_more'])) {
                            $anyHasMore = true;
                        }
                        $totalAlerts += (int) ($r['alerts_created'] ?? 0);
                        $enrichedCount += (int) ($r['enriched_count'] ?? $r['sku_enriched_count'] ?? 0);
                        $historyPages += (int) ($r['history_pages'] ?? 0);
                    } catch (Throwable $e) {
                        $errors[] = ['vendor_id' => (int) $vid, 'error' => $e->getMessage()];
                    }
                }
                return [
                    'vendors' => $results,
                    'synced_vendors' => $syncedVendors,
                    'skipped_cooldown' => $skippedCooldown,
                    'errors' => $errors,
                    'alerts_created' => $totalAlerts,
                    'enriched_count' => $enrichedCount,
                    'history_pages' => $historyPages,
                    'has_more' => $anyHasMore,
                    'counts' => $svc->getSummaryCounts(),
                ];

            case 'log_followup':
                $rbac->requirePermission('oms_hub', ['oms_station_2', 'oms_station_3', 'oms_station_4', 'snapp_orders', 'orders_manage']);
                return $svc->logFollowup(
                    (int) ($body['alert_id'] ?? 0),
                    (string) ($body['customer_reason_code'] ?? ''),
                    (string) ($body['followup_note'] ?? ''),
                    (string) ($body['followup_status'] ?? 'CALLED_WAITING_RETURN'),
                    $actorId,
                    $actorUsername
                );

            case 'move_to_returns':
                $rbac->requirePermission('oms_hub', ['oms_station_2', 'oms_station_3', 'oms_station_4', 'orders_manage']);
                return $svc->moveToReturns(
                    (int) ($body['alert_id'] ?? 0),
                    $actorId,
                    $actorUsername,
                    isset($body['note']) ? (string) $body['note'] : null
                );

            case 'escalate_to_claim':
                $rbac->requirePermission('oms_station_4', ['oms_station_3', 'warehouse_management', 'orders_manage']);
                return $svc->escalateToClaim(
                    (int) ($body['alert_id'] ?? 0),
                    $actorId,
                    $actorUsername,
                    isset($body['note']) ? (string) $body['note'] : null
                );

            case 'resolve':
                $rbac->requirePermission('oms_hub', ['oms_station_2', 'oms_station_3', 'oms_station_4', 'orders_manage']);
                return $svc->resolveAlert(
                    (int) ($body['alert_id'] ?? 0),
                    (string) ($body['followup_note'] ?? ($body['note'] ?? '')),
                    $actorId,
                    $actorUsername
                );

            case 'ack_pre_handover':
                $rbac->requirePermission('oms_hub', ['oms_station_1', 'oms_station_2', 'orders_manage']);
                return $svc->acknowledgePreHandover(
                    (int) ($body['alert_id'] ?? 0),
                    $actorId,
                    $actorUsername
                );

            case 'save_customer_mobile':
                $rbac->requirePermission('oms_hub', ['oms_station_2', 'oms_station_3', 'oms_station_4', 'orders_manage']);
                return $svc->saveCustomerMobile(
                    (string) ($body['order_number'] ?? ''),
                    (int) ($body['vendor_id'] ?? 0),
                    (string) ($body['customer_mobile'] ?? '')
                );

            default:
                throw new OmsValidationException("عملیات POST نامعتبر است: {$postAction}");
        }
    }

    throw new OmsValidationException("متد درخواست نامعتبر است: {$method}");
}, true, false);
