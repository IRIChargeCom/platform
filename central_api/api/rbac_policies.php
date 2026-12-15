<?php
/**
 * Contextual Gear-Icon RBAC Policies & Trusted Device Management API.
 *
 * Strictly restricted to verified True Super Admin (`admin`) sessions.
 */

ini_set('display_errors', 0);
error_reporting(E_ALL);

require_once __DIR__ . '/cors.php';
header('Content-Type: application/json; charset=UTF-8');

require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../includes/RbacContext.php';
require_once __DIR__ . '/../services/RoleService.php';
require_once __DIR__ . '/../services/oms/OmsLocationService.php';

check_api_key([UI_API_KEY]);

try {
    $database = new Database();
    $db = $database->getConnection();
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $rbac = RbacContext::fromRequest($db, true);
    if (!$rbac->isTrueSuperAdmin() && !$rbac->isSystemContext()) {
        throw new OmsDomainException(
            'تنظیمات سریع دسترسی (⚙️) و مدیریت دستگاه‌های مجاز فقط برای مدیر کل (admin) مجاز است.',
            403,
            'ADMIN_ONLY'
        );
    }

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $roleService = new RoleService($db);
    $locService = new OmsLocationService($db);

    if ($method === 'GET') {
        $action = strtolower(trim((string) ($_GET['action'] ?? 'list')));

        if ($action === 'trusted_devices') {
            $stmt = $db->query("
                SELECT td.id, td.user_id, td.role_id, td.device_label, td.approved_by,
                       td.created_at, td.last_used_at, td.revoked_at,
                       r.name AS role_name, r.slug AS role_slug,
                       u.username AS target_username,
                       adm.username AS approved_by_username
                FROM trusted_devices td
                LEFT JOIN roles r ON r.id = td.role_id
                LEFT JOIN users u ON u.id = td.user_id
                LEFT JOIN users adm ON adm.id = td.approved_by
                ORDER BY (td.revoked_at IS NULL) DESC, td.id DESC
                LIMIT 100
            ");
            echo json_encode([
                'success' => true,
                'devices' => $stmt->fetchAll(PDO::FETCH_ASSOC),
            ], JSON_UNESCAPED_UNICODE);
            exit();
        }

        if ($action === 'heartbeats') {
            $hbs = $db->query("SELECT store_code, public_ip, updated_at, agent_label FROM store_network_heartbeats ORDER BY updated_at DESC")
                ->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode(['success' => true, 'heartbeats' => $hbs], JSON_UNESCAPED_UNICODE);
            exit();
        }

        $roles = $roleService->getAllRoles();
        $formattedRoles = [];
        foreach ($roles as $r) {
            $formattedRoles[] = [
                'id' => (int) $r['id'],
                'name' => (string) $r['name'],
                'slug' => (string) $r['slug'],
                'description' => (string) ($r['description'] ?? ''),
                'permissions' => RbacContext::decodePermissions($r['permissions'] ?? '[]'),
                'field_permissions' => RbacContext::decodeFieldPermissions($r['field_permissions'] ?? null),
                'allowed_location_codes' => RbacContext::decodeAllowedLocationCodes($r['allowed_location_codes'] ?? null),
                'access_policy' => (string) ($r['access_policy'] ?? 'ONLINE'),
                'allowed_store_code' => $r['allowed_store_code'] ?? null,
                'allowed_static_ips' => $r['allowed_static_ips'] ?? null,
                'require_trusted_device' => (int) ($r['require_trusted_device'] ?? 0),
                'work_hours_enabled' => (int) ($r['work_hours_enabled'] ?? 0),
                'work_hours_start' => $r['work_hours_start'] ?? null,
                'work_hours_end' => $r['work_hours_end'] ?? null,
            ];
        }

        $allLocs = $locService->getPhysicalWarehouses();
        $warehouses = array_values(array_filter($allLocs, static function (array $l): bool {
            return in_array($l['location_type'], ['PHYSICAL_OWN', 'PHYSICAL_CONSIGNMENT_IN'], true);
        }));

        echo json_encode([
            'success' => true,
            'roles' => $formattedRoles,
            'warehouses' => $warehouses,
            'client_ip' => $rbac->getClientIp(),
        ], JSON_UNESCAPED_UNICODE);
        exit();
    }

    if ($method === 'POST') {
        $body = json_decode((string) file_get_contents('php://input'), true) ?: [];
        $action = strtolower(trim((string) ($_GET['action'] ?? ($body['action'] ?? 'save_section_policies'))));

        if ($action === 'save_section_policies') {
            $updates = isset($body['updates']) && is_array($body['updates']) ? $body['updates'] : [];
            if (empty($updates)) {
                throw new OmsValidationException('هیچ تغییری برای ذخیره ارسال نشده است.');
            }

            $updatedCount = 0;
            foreach ($updates as $upd) {
                $roleId = (int) ($upd['role_id'] ?? 0);
                if ($roleId <= 0) {
                    continue;
                }
                $existing = $roleService->getRole($roleId);
                if (!$existing || ($existing['slug'] ?? '') === 'admin') {
                    continue;
                }

                $perms = RbacContext::decodePermissions($existing['permissions'] ?? '[]');
                if (!empty($upd['permissions_patch']) && is_array($upd['permissions_patch'])) {
                    foreach ($upd['permissions_patch'] as $permKey => $grant) {
                        $permKey = trim((string) $permKey);
                        if ($permKey === '') {
                            continue;
                        }
                        if ($grant) {
                            if (!in_array($permKey, $perms, true)) {
                                $perms[] = $permKey;
                            }
                        } else {
                            $perms = array_values(array_filter($perms, static fn(string $p): bool => $p !== $permKey));
                        }
                    }
                }

                $fieldPerms = RbacContext::decodeFieldPermissions($existing['field_permissions'] ?? null);
                if (!empty($upd['field_permissions_patch']) && is_array($upd['field_permissions_patch'])) {
                    foreach ($upd['field_permissions_patch'] as $fKey => $fVal) {
                        if (array_key_exists($fKey, RbacContext::DEFAULT_FIELD_PERMISSIONS)) {
                            $fieldPerms[$fKey] = (bool) $fVal;
                        }
                    }
                }

                $payload = [
                    'name' => $existing['name'],
                    'slug' => $existing['slug'],
                    'permissions' => array_values(array_unique($perms)),
                    'field_permissions' => $fieldPerms,
                ];

                if (array_key_exists('allowed_location_codes', $upd)) {
                    $payload['allowed_location_codes'] = $upd['allowed_location_codes'];
                }

                $roleService->updateRole($roleId, $payload);
                $updatedCount++;
            }

            echo json_encode([
                'success' => true,
                'updated_count' => $updatedCount,
                'message' => 'تنظیمات دسترسی با موفقیت ذخیره شد و بلافاصله اعمال گردید.',
            ], JSON_UNESCAPED_UNICODE);
            exit();
        }

        if ($action === 'approve_device') {
            $roleId = isset($body['role_id']) && (int) $body['role_id'] > 0 ? (int) $body['role_id'] : null;
            $userId = isset($body['user_id']) && (int) $body['user_id'] > 0 ? (int) $body['user_id'] : null;
            $label = trim((string) ($body['device_label'] ?? 'دستگاه تاییدشده فروشگاه'));
            if ($roleId === null && $userId === null) {
                throw new OmsValidationException('انتخاب گروه کاربری یا کاربر الزامی است.');
            }
            if ($label === '') {
                $label = 'دستگاه فروشگاه (' . date('Y-m-d H:i') . ')';
            }

            $rawToken = bin2hex(random_bytes(32));
            $tokenHash = hash('sha256', $rawToken);
            $stmt = $db->prepare("
                INSERT INTO trusted_devices (user_id, role_id, device_label, token_hash, approved_by)
                VALUES (:uid, :rid, :lbl, :th, :adm)
            ");
            $stmt->execute([
                ':uid' => $userId,
                ':rid' => $roleId,
                ':lbl' => mb_substr($label, 0, 120, 'UTF-8'),
                ':th' => $tokenHash,
                ':adm' => $rbac->getUserId(),
            ]);
            $devId = (int) $db->lastInsertId();

            echo json_encode([
                'success' => true,
                'device_id' => $devId,
                'raw_token' => $rawToken,
                'device_label' => $label,
                'message' => 'دستگاه با موفقیت تایید و ثبت شد.',
            ], JSON_UNESCAPED_UNICODE);
            exit();
        }

        if ($action === 'revoke_device') {
            $deviceId = (int) ($body['device_id'] ?? 0);
            if ($deviceId <= 0) {
                throw new OmsValidationException('شناسه دستگاه نامعتبر است.');
            }

            $devStmt = $db->prepare("SELECT id, user_id, role_id FROM trusted_devices WHERE id = :id LIMIT 1");
            $devStmt->execute([':id' => $deviceId]);
            $dev = $devStmt->fetch(PDO::FETCH_ASSOC);
            if (!$dev) {
                throw new OmsNotFoundException('دستگاه مورد نظر یافت نشد.');
            }

            $db->prepare("UPDATE trusted_devices SET revoked_at = NOW() WHERE id = :id")
                ->execute([':id' => $deviceId]);

            // Immediately terminate active sessions of affected user/role
            if ($dev['user_id'] !== null) {
                $db->prepare("DELETE FROM user_sessions WHERE user_id = :uid")
                    ->execute([':uid' => (int) $dev['user_id']]);
            } elseif ($dev['role_id'] !== null) {
                $db->prepare("
                    DELETE s FROM user_sessions s
                    INNER JOIN users u ON u.id = s.user_id
                    WHERE u.role_id = :rid
                ")->execute([':rid' => (int) $dev['role_id']]);
            }

            echo json_encode([
                'success' => true,
                'message' => 'مجوز دستگاه لغو شد و نشست‌های فعال آن فوراً بسته شدند.',
            ], JSON_UNESCAPED_UNICODE);
            exit();
        }

        throw new OmsValidationException("عملیات نامعتبر: {$action}");
    }

    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method Not Allowed'], JSON_UNESCAPED_UNICODE);
} catch (OmsDomainException $e) {
    http_response_code($e->getHttpStatus());
    echo json_encode([
        'success' => false,
        'error_code' => $e->getErrorCode(),
        'message' => $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE);
}
