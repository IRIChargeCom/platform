<?php
header("Content-Type: application/json; charset=UTF-8");

require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../repositories/CategoryMappingRepository.php';
require_once __DIR__ . '/auth_check.php';

check_api_key([UI_API_KEY]);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Method Not Allowed"]);
    exit();
}

$data = json_decode(file_get_contents('php://input'), true);

if (
    !isset($data['central_category_id']) || !isset($data['central_category_name']) ||
    !isset($data['woocommerce_category_id']) || !isset($data['woocommerce_category_name'])
) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "Invalid input data."]);
    exit();
}

try {
    $database = new Database();
    $db = $database->getConnection();
    $repository = new CategoryMappingRepository($db);

    $result = $repository->create($data);

    if ($result) {
        http_response_code(201);
        echo json_encode(["success" => true, "message" => "Mapping created successfully."]);
    } else {
        throw new Exception("Failed to create mapping in repository.");
    }

} catch (Exception $e) {
    // Check for unique constraint violation
    if (strpos($e->getMessage(), 'UNIQUE constraint failed') !== false || strpos($e->getMessage(), 'Duplicate entry') !== false || strpos($e->getMessage(), 'از قبل وجود دارد') !== false) {
        http_response_code(409); // Conflict
        echo json_encode(["success" => false, "message" => "Error: A mapping for this central category already exists."]);
    } else {
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Internal Server Error: " . $e->getMessage()]);
    }
}
?>