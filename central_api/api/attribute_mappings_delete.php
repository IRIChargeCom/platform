<?php
header("Content-Type: application/json; charset=UTF-8");

require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../repositories/AttributeMappingRepository.php';
require_once __DIR__ . '/auth_check.php';

check_api_key([UI_API_KEY]);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Method Not Allowed"]);
    exit();
}

$data = json_decode(file_get_contents('php://input'), true);

if (!isset($data['mapping_id'])) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "Invalid input data: mapping_id is required."]);
    exit();
}

try {
    $database = new Database();
    $db = $database->getConnection();
    $repository = new AttributeMappingRepository($db);

    $result = $repository->delete((int)$data['mapping_id']);

    if ($result) {
        http_response_code(200);
        echo json_encode(["success" => true, "message" => "Mapping deleted successfully."]);
    } else {
        http_response_code(404);
        echo json_encode(["success" => false, "message" => "Mapping not found or could not be deleted."]);
    }

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Internal Server Error: " . $e->getMessage()]);
}
?>