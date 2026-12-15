<?php
/**
 * API تولید توضیحات محصول با هوش مصنوعی
 */

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: POST");
header("Access-Control-Max-Age: 3600");
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With");

require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/cors.php';
check_api_key([UI_API_KEY]);
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../services/AIService.php';

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'POST') {
    $data = json_decode(file_get_contents("php://input"));

    if (empty($data->product_name)) {
        http_response_code(400);
        echo json_encode(["message" => "نام محصول الزامی است."]);
        exit();
    }

    $brand = $data->brand ?? '';
    $model = $data->model ?? '';
    $category = $data->category ?? '';
    $gender = $data->gender ?? '';
    $age_group = $data->age_group ?? '';
    $tags = $data->tags ?? '';
    $productName = $data->product_name;

    try {
        $aiService = new AIService();
        $description = $aiService->generateProductDescription($productName, $brand, $model, $category, $gender, $age_group, $tags);
        
        http_response_code(200);
        echo json_encode([
            "success" => true,
            "description" => $description
        ]);

    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode([
            "success" => false, 
            "message" => "خطا در تولید متن: " . $e->getMessage()
        ]);
    }

} else {
    http_response_code(405);
    echo json_encode(["message" => "Method not allowed."]);
}
?>