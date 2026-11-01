<?php
header("Content-Type: application/json; charset=UTF-8");
require_once __DIR__ . '/cors.php'; // Added CORS support

require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../repositories/AttributeMappingRepository.php';
require_once __DIR__ . '/auth_check.php';

check_api_key([UI_API_KEY]);

try {
    $database = new Database();
    $db = $database->getConnection();
    $repository = new AttributeMappingRepository($db);
    
    $mappings = $repository->findAll();

    http_response_code(200);
    echo json_encode(["success" => true, "data" => $mappings]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Internal Server Error: " . $e->getMessage()]);
}
?>