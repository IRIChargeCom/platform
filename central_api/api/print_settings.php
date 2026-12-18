<?php
// central_api/api/print_settings.php

require_once __DIR__ . '/cors.php';
header('Content-Type: application/json; charset=UTF-8');
require_once __DIR__ . '/auth_check.php';

$allowedKeys = array_filter([
    defined('UI_API_KEY') ? UI_API_KEY : null,
    defined('LOCAL_AGENT_API_KEY') ? LOCAL_AGENT_API_KEY : null,
]);
check_api_key($allowedKeys);

require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../includes/RbacContext.php';
require_once __DIR__ . '/../services/PrintSettingsService.php';

try {
    $db = (new Database())->getConnection();
    $rbac = RbacContext::fromRequest($db, false);

    $service = new PrintSettingsService($db);
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET') {
        if (!$rbac->isSystemContext()) {
            $allowed = $rbac->isSuperAdmin()
                || $rbac->hasPermission('print_queue', ['oms_station_2_print', 'oms_hub', 'settings_manage', 'warehouse_management', 'oms_station_1', 'oms_station_2', 'orders_manage']);
            if (!$allowed) {
                http_response_code(403);
                echo json_encode(['success' => false, 'message' => 'شما مجوز مشاهده تنظیمات چاپ را ندارید.'], JSON_UNESCAPED_UNICODE);
                exit();
            }
        }

        $data = $service->getUnifiedSettings();
        echo json_encode([
            'success'        => true,
            'print_settings' => $data['print_settings'],
            'label_settings' => $data['label_settings'],
            'agent_status'   => $data['agent_status'],
        ], JSON_UNESCAPED_UNICODE);
        exit();
    }

    if ($method === 'POST') {
        if (!$rbac->isSystemContext()) {
            $allowed = $rbac->isSuperAdmin()
                || $rbac->hasPermission('oms_station_2_print', ['print_queue', 'settings_manage', 'warehouse_management', 'oms_hub']);
            if (!$allowed) {
                http_response_code(403);
                echo json_encode(['success' => false, 'message' => 'شما مجوز ویرایش تنظیمات چاپ را ندارید.'], JSON_UNESCAPED_UNICODE);
                exit();
            }
        }

        $raw = file_get_contents('php://input');
        $body = json_decode((string)$raw, true);
        if (!is_array($body)) {
            $body = $_POST ?: [];
        }

        $action = strtolower(trim((string)($_GET['action'] ?? ($body['action'] ?? 'save'))));

        if ($action === 'test_print') {
            $testRes = $service->enqueueTestPrint([
                'id'       => $rbac->getUserId(),
                'username' => $rbac->getUsername() ?? 'مدیر',
            ]);
            echo json_encode([
                'success' => true,
                'message' => 'تست چاپ (فیش ۵۷mm + ۱ بارکد نمونه) در صف چاپگر ثبت شد.',
                'data'    => $testRes,
            ], JSON_UNESCAPED_UNICODE);
            exit();
        }

        $saved = $service->saveUnifiedSettings($body);
        echo json_encode([
            'success'        => true,
            'message'        => 'تنظیمات چاپ با موفقیت ذخیره شد.',
            'print_settings' => $saved['print_settings'],
            'label_settings' => $saved['label_settings'],
            'agent_status'   => $saved['agent_status'],
        ], JSON_UNESCAPED_UNICODE);
        exit();
    }

    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'متد درخواست مجاز نیست.'], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
