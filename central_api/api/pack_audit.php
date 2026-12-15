<?php
/**
 * API ممیزی بسته (Pack Audit)
 * 
 * GET /api/pack_audit.php?pack_id=5  → لیست تمام تغییرات تکی از یک بسته خاص
 * 
 * مخصوص ادمین: نشان می‌دهد قبلاً چه سایز/رنگ‌هایی از بسته کم شده
 * (برای دکمه "چشم/Audit" در صفحه فاکتور)
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/cors.php';
require_once __DIR__ . '/auth_check.php';
check_api_key([UI_API_KEY]);
require_once __DIR__ . '/../services/BulkPackService.php';

try {
    $db = new PDO(
        "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
        DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        echo json_encode(['success' => false, 'message' => 'Only GET allowed'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $packId = (int)($_GET['pack_id'] ?? 0);
    if ($packId <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'pack_id الزامی است.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $service = new BulkPackService($db);
    $auditData = $service->getPackAudit($packId);

    echo json_encode([
        'success' => true,
        'data'    => $auditData,
    ], JSON_UNESCAPED_UNICODE);

} catch (Exception $e) {
    http_response_code($e->getMessage() === 'بسته یافت نشد.' ? 404 : 500);
    echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
