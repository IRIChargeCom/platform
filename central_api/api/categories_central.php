<?php
header("Content-Type: application/json; charset=UTF-8");

require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../repositories/CategoryRepository.php';
require_once __DIR__ . '/auth_check.php';

// Authenticate
check_api_key([UI_API_KEY]);

try {
    $database = new Database();
    $db = $database->getConnection();

    $repository = new CategoryRepository($db);
    
    $categories = $repository->findAll();

    http_response_code(200);
    echo json_encode(["success" => true, "data" => $categories]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Internal Server Error: " . $e->getMessage()]);
}
?>