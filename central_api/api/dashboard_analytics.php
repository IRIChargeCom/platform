<?php
// central_api/api/dashboard_analytics.php

require_once __DIR__ . '/cors.php';
header('Content-Type: application/json; charset=UTF-8');
require_once __DIR__ . '/auth_check.php';
check_api_key([UI_API_KEY]);
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../includes/RbacContext.php';
require_once __DIR__ . '/../services/SalesAnalyticsService.php';

try {
    $db = (new Database())->getConnection();
    $rbac = RbacContext::fromRequest($db, true);

    if (!$rbac->getFieldPermission('show_prices')) {
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'error' => 'دسترسی به آمار مالی و تحلیل فروش در این نقش مجاز نیست.'
        ], JSON_UNESCAPED_UNICODE);
        exit();
    }

    $isAuthorized = $rbac->isSuperAdmin()
        || $rbac->hasPermission('berelian_settlement', ['pezhvak_ledger'])
        || $rbac->hasPermission('accounting_documents')
        || $rbac->hasPermission('view_purchase_price');

    if (!$isAuthorized) {
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'error' => 'شما مجوز مشاهده بخش تحلیل فروش برلیان را ندارید.'
        ], JSON_UNESCAPED_UNICODE);
        exit();
    }

    $period = isset($_GET['period']) ? trim((string)$_GET['period']) : 'current_month';
    $warehouseId = (isset($_GET['warehouse_id']) && $_GET['warehouse_id'] !== '' && (int)$_GET['warehouse_id'] > 0)
        ? (int)$_GET['warehouse_id']
        : null;

    $deductReturns = true;
    if (isset($_GET['deduct_returns'])) {
        $rawDeduct = strtolower(trim((string)$_GET['deduct_returns']));
        $deductReturns = !in_array($rawDeduct, ['0', 'false', 'no', 'off'], true);
    }

    $service = new SalesAnalyticsService($db);
    $data = $service->getAnalytics($period, $warehouseId, $deductReturns);

    echo json_encode([
        'success' => true,
        'data' => $data,
    ], JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE);
}
