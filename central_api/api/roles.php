<?php
// central_api/api/roles.php

ini_set('display_errors', 0);
error_reporting(E_ALL);

require_once __DIR__ . '/cors.php';
header("Content-Type: application/json; charset=UTF-8");
require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/RoleService.php';
require_once __DIR__ . '/../includes/RbacContext.php';

check_api_key([UI_API_KEY]);

$formatRoleForOutput = static function (array $role): array {
    $role['id'] = (int) $role['id'];
    $role['permissions'] = RbacContext::decodePermissions($role['permissions'] ?? '[]');
    $role['field_permissions'] = RbacContext::decodeFieldPermissions($role['field_permissions'] ?? null);
    $role['allowed_categories'] = json_decode($role['allowed_categories'] ?? '[]', true) ?: [];
    $role['allowed_location_codes'] = RbacContext::decodeAllowedLocationCodes($role['allowed_location_codes'] ?? null);
    $role['access_policy'] = $role['access_policy'] ?? 'ONLINE';
    $role['require_trusted_device'] = (int) ($role['require_trusted_device'] ?? 0);
    $role['work_hours_enabled'] = (int) ($role['work_hours_enabled'] ?? 0);
    return $role;
};

try {
    $database = new Database();
    $db = $database->getConnection();
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $rbac = RbacContext::fromRequest($db, false);
    if (!$rbac->isSystemContext()) {
        $rbac->requirePermission('roles_manage', ['users_manage', 'users_roles'], 'شما مجوز مدیریت نقش‌ها را ندارید.');
    }

    $roleService = new RoleService($db);
    $method = $_SERVER['REQUEST_METHOD'];
    $id = isset($_GET['id']) ? (int)$_GET['id'] : null;

    switch ($method) {
        case 'GET':
            if ($id) {
                $result = $roleService->getRole($id);
                if ($result) {
                    echo json_encode($formatRoleForOutput($result), JSON_UNESCAPED_UNICODE);
                } else {
                    http_response_code(404);
                    echo json_encode(['message' => 'نقش یافت نشد.'], JSON_UNESCAPED_UNICODE);
                }
            } else {
                $roles = $roleService->getAllRoles();
                foreach ($roles as &$role) {
                    $role = $formatRoleForOutput($role);
                }
                unset($role);
                echo json_encode($roles, JSON_UNESCAPED_UNICODE);
            }
            break;

        case 'POST':
            $data = json_decode(file_get_contents("php://input"), true) ?: [];
            if (empty($data['name']) || empty($data['slug'])) {
                http_response_code(400);
                echo json_encode(['message' => 'نام و شناسه (slug) الزامی است.'], JSON_UNESCAPED_UNICODE);
                break;
            }
            $newId = $roleService->createRole($data);
            if ($newId) {
                http_response_code(201);
                echo json_encode(['id' => (int) $newId, 'message' => 'نقش جدید ایجاد شد.'], JSON_UNESCAPED_UNICODE);
            } else {
                http_response_code(500);
                echo json_encode(['message' => 'خطا در ایجاد نقش.'], JSON_UNESCAPED_UNICODE);
            }
            break;

        case 'PUT':
            if (!$id) {
                http_response_code(400);
                echo json_encode(['message' => 'ID الزامی است.'], JSON_UNESCAPED_UNICODE);
                break;
            }
            $data = json_decode(file_get_contents("php://input"), true) ?: [];
            if ($roleService->updateRole($id, $data)) {
                echo json_encode(['message' => 'نقش بروزرسانی شد.'], JSON_UNESCAPED_UNICODE);
            } else {
                http_response_code(500);
                echo json_encode(['message' => 'خطا در بروزرسانی نقش.'], JSON_UNESCAPED_UNICODE);
            }
            break;

        case 'DELETE':
            if (!$id) {
                http_response_code(400);
                echo json_encode(['message' => 'ID الزامی است.'], JSON_UNESCAPED_UNICODE);
                break;
            }
            if ($roleService->deleteRole($id)) {
                echo json_encode(['message' => 'نقش حذف شد.'], JSON_UNESCAPED_UNICODE);
            } else {
                http_response_code(500);
                echo json_encode(['message' => 'خطا در حذف نقش.'], JSON_UNESCAPED_UNICODE);
            }
            break;
    }

} catch (OmsDomainException $e) {
    http_response_code($e->getHttpStatus());
    echo json_encode([
        'success' => false,
        'error_code' => $e->getErrorCode(),
        'message' => $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
