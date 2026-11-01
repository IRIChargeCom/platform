<?php
/**
 * ===================================================================
 * API واردکننده انبوه محصولات
 * ===================================================================
 */

// 1. Prevent HTML error output interfering with JSON
ini_set('display_errors', 0); 
ini_set('log_errors', 1);
error_reporting(E_ALL);

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: POST");

// Function to safely exit with JSON
function sendJson($data, $code = 200) {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit();
}

try {
    // Configs
    require_once __DIR__ . '/../config/config.php';
    require_once __DIR__ . '/../config/Database.php';
    require_once __DIR__ . '/../services/ProductService.php';

    // --- API Key Check ---
    $headers = getallheaders();
    $apiKey = $headers['X-Api-Key'] ?? $headers['x-api-key'] ?? null;
    
    // Allow local checks or specific keys
    if ($apiKey === null || ($apiKey !== UI_API_KEY && $apiKey !== GOOGLE_SHEET_IMPORTER_API_KEY)) {
        sendJson(["message" => "Unauthorized. Invalid API Key."], 401);
    }

    // --- DB Connection ---
    $database = new Database();
    $db = $database->getConnection();
    if ($db === null) {
        sendJson(["message" => "Database connection failed."], 500);
    }
    
    $productService = new ProductService($db);
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'POST') {
        // Read Raw Input
        $rawInput = file_get_contents("php://input");
        
        // DEBUG LOGGING (Check error_log file on server to see what arrived)
        error_log("Product Importer Received Raw Data: " . substr($rawInput, 0, 500) . "..."); 

        $data = json_decode($rawInput);
        
        if (json_last_error() !== JSON_ERROR_NONE) {
            sendJson(["message" => "Invalid JSON Format: " . json_last_error_msg()], 400);
        }

        if (empty($data) || !is_array($data)) {
            sendJson(["message" => "Invalid data structure. Expected array of objects."], 400);
        }

        // Product Editor uses explicit scopes so Parent and Variant updates cannot be mixed.
        if (count($data) === 1 && isset($data[0]->edit_scope)) {
            $editData = (array)$data[0];

            if ($editData['edit_scope'] === 'parent') {
                $result = $productService->updateParentForEditor($editData);
            } elseif ($editData['edit_scope'] === 'variant') {
                $result = $productService->updateVariantForEditor($editData);
            } else {
                sendJson(["message" => "edit_scope نامعتبر است."], 400);
            }

            if (isset($result['success']) && $result['success']) {
                sendJson($result, 200);
            }

            error_log("Product Editor update failed: " . json_encode($result));
            sendJson($result, 400);
        }

        // Process normal imports/creates.
        $result = $productService->importProductsBatch($data);

        if (isset($result['success']) && $result['success']) {
            sendJson($result, 200);
        } else {
            error_log("Import Failed: " . json_encode($result));
            sendJson($result, 500);
        }

    } else {
        sendJson(["message" => "Method not allowed."], 405);
    }

} catch (Throwable $e) {
    // Catch Fatal Errors too
    error_log("CRITICAL API ERROR: " . $e->getMessage() . " in " . $e->getFile());
    sendJson([
        "message" => "Internal Server Error", 
        "error" => $e->getMessage() // You can remove this in production for security
    ], 500);
}

// Helper if getallheaders missing
if (!function_exists('getallheaders')) {
    function getallheaders() {
        $headers = [];
        foreach ($_SERVER as $name => $value) {
            if (substr($name, 0, 5) == 'HTTP_') {
                $headers[str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($name, 5)))))] = $value;
            }
        }
        return $headers;
    }
}
?>