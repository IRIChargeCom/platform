<?php
// central_api/api/roles.php

ini_set('display_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/cors.php';
header("Content-Type: application/json; charset=UTF-8");
require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/RoleService.php';

try {
    $database = new Database();
    $db = $database->getConnection();
    $roleService = new RoleService($db);
    $method = $_SERVER['REQUEST_METHOD'];
    $id = isset($_GET['id']) ? (int)$_GET['id'] : null;

    switch ($method) {
        case 'GET':
            if ($id) {
                $result = $roleService->getRole($id);
                if ($result) {
                    // Decode permissions for frontend
                    $result['permissions'] = json_decode($result['permissions']);
                    $result['allowed_categories'] = json_decode($result['allowed_categories'] ?? '[]');
                    echo json_encode($result);
                } else {
                    http_response_code(404);
                    echo json_encode(['message' => 'نقش یافت نشد.']);
                }
            } else {
                $roles = $roleService->getAllRoles();
                // Decode permissions for each role
                foreach ($roles as &$role) {
                    $role['permissions'] = json_decode($role['permissions']);
                    $role['allowed_categories'] = json_decode($role['allowed_categories'] ?? '[]');
                }
                echo json_encode($roles);
            }
            break;

        case 'POST':
            $data = json_decode(file_get_contents("php://input"), true);
            if (empty($data['name']) || empty($data['slug'])) {
                http_response_code(400);
                echo json_encode(['message' => 'نام و شناسه (slug) الزامی است.']);
                break;
            }
            $newId = $roleService->createRole($data);
            if ($newId) {
                http_response_code(201);
                echo json_encode(['id' => $newId, 'message' => 'نقش جدید ایجاد شد.']);
            } else {
                http_response_code(500);
                echo json_encode(['message' => 'خطا در ایجاد نقش.']);
            }
            break;

        case 'PUT':
            if (!$id) {
                http_response_code(400);
                echo json_encode(['message' => 'ID الزامی است.']);
                break;
            }
            $data = json_decode(file_get_contents("php://input"), true);
            if ($roleService->updateRole($id, $data)) {
                echo json_encode(['message' => 'نقش بروزرسانی شد.']);
            } else {
                http_response_code(500);
                echo json_encode(['message' => 'خطا در بروزرسانی نقش.']);
            }
            break;

        case 'DELETE':
            if (!$id) {
                http_response_code(400);
                echo json_encode(['message' => 'ID الزامی است.']);
                break;
            }
            if ($roleService->deleteRole($id)) {
                echo json_encode(['message' => 'نقش حذف شد.']);
            } else {
                http_response_code(500);
                echo json_encode(['message' => 'خطا در حذف نقش.']);
            }
            break;
    }

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['message' => $e->getMessage()]);
}
?>