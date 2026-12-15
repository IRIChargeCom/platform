<?php
header("Content-Type: application/json");

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/cors.php';
check_api_key([UI_API_KEY]);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method Not Allowed']);
    exit();
}

try {
    $database = new Database();
    $db = $database->getConnection();

    if ($db === null) {
        throw new Exception('Database connection error');
    }

    // Reset items that are 'FAILED'.
    // We try to intelligently restore the status based on payload content.
    // If it looks like a stock adjustment, set PENDING_STOCK_ADJUSTMENT.
    // Otherwise set to PENDING (which handles both CREATE and UPDATE in ProductService).
    
    // We can't easily do JSON inspection in all MySQL versions reliably in a single UPDATE if JSON type isn't used or if syntax varies.
    // However, we can use LIKE for a simple heuristic since we control the payload structure.
    
    $query = "UPDATE product_sync_queue 
              SET status = CASE 
                  WHEN payload LIKE '%\"adjustment_type\"%' THEN 'PENDING_STOCK_ADJUSTMENT'
                  ELSE 'PENDING' 
              END,
              updated_at = NOW(), 
              attempts = 0,
              last_error = NULL
              WHERE status = 'FAILED'";
    
    $stmt = $db->prepare($query);
    $stmt->execute();
    
    $reset_count = $stmt->rowCount();

    http_response_code(200);
    echo json_encode([
        'success' => true, 
        'message' => "تعداد " . $reset_count . " آیتم ناموفق (FAILED) برای تلاش مجدد بازنشانی شدند."
    ]);

} catch (Exception $e) {
    error_log("reset_failed_items.php Error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'An internal server error occurred.']);
}
?>
