<?php
// central_api/services/RoleService.php

require_once __DIR__ . '/../repositories/RoleRepository.php';
require_once __DIR__ . '/../includes/RbacContext.php';
require_once __DIR__ . '/../services/oms/OmsDb.php';

class RoleService {
    private PDO $db;
    private RoleRepository $roleRepository;

    public function __construct($db) {
        $this->db = $db;
        $this->roleRepository = new RoleRepository($db);
    }

    public function getAllRoles() {
        return $this->roleRepository->findAll();
    }

    public function getRole($id) {
        return $this->roleRepository->findById($id);
    }

    public function createRole($data) {
        $name = trim((string) ($data['name'] ?? ''));
        $slug = trim((string) ($data['slug'] ?? $this->generateSlug($name)));
        $permissions = isset($data['permissions'])
            ? json_encode(array_values(array_unique(array_filter((array) $data['permissions'], 'is_string'))), JSON_UNESCAPED_UNICODE)
            : '[]';
        $allowed_categories = isset($data['allowed_categories']) && is_array($data['allowed_categories']) && count($data['allowed_categories']) > 0
            ? json_encode(array_values($data['allowed_categories']))
            : null;
        $description = trim((string) ($data['description'] ?? ''));
        $extra = $this->extractPolicyFields($data, null);

        $newId = $this->roleRepository->create($name, $slug, $permissions, $description, $allowed_categories, $extra);
        $this->syncRolesToSandboxIfPresent();
        return $newId;
    }

    public function updateRole($id, $data) {
        $existing = $this->roleRepository->findById($id);
        if (!$existing) return false;

        if ($existing['slug'] === 'admin' && isset($data['slug']) && $data['slug'] !== 'admin') {
            throw new Exception("شناسه سیستمی نقش مدیر کل قابل تغییر نیست.");
        }

        $name = isset($data['name']) ? trim((string) $data['name']) : $existing['name'];
        $slug = ($existing['slug'] === 'admin') ? 'admin' : (isset($data['slug']) ? trim((string) $data['slug']) : $existing['slug']);
        $permissions = isset($data['permissions'])
            ? json_encode(array_values(array_unique(array_filter((array) $data['permissions'], 'is_string'))), JSON_UNESCAPED_UNICODE)
            : $existing['permissions'];
        $allowed_categories = array_key_exists('allowed_categories', $data)
            ? (is_array($data['allowed_categories']) && count($data['allowed_categories']) > 0 ? json_encode(array_values($data['allowed_categories'])) : null)
            : ($existing['allowed_categories'] ?? null);
        $description = array_key_exists('description', $data) ? trim((string) $data['description']) : ($existing['description'] ?? '');
        $extra = $this->extractPolicyFields($data, $existing);

        $ok = $this->roleRepository->update($id, $name, $slug, $permissions, $description, $allowed_categories, $extra);
        if ($ok) {
            $this->syncRolesToSandboxIfPresent();
        }
        return $ok;
    }

    public function deleteRole($id) {
        $existing = $this->roleRepository->findById($id);
        if ($existing && $existing['slug'] === 'admin') {
            throw new Exception("نقش مدیر کل قابل حذف نیست.");
        }
        $ok = $this->roleRepository->delete($id);
        if ($ok) {
            $this->syncRolesToSandboxIfPresent();
        }
        return $ok;
    }

    private function extractPolicyFields(array $data, ?array $existing): array {
        $fieldPermsJson = $existing['field_permissions'] ?? null;
        if (array_key_exists('field_permissions', $data)) {
            if ($data['field_permissions'] === null) {
                $fieldPermsJson = null;
            } else {
                $decoded = RbacContext::decodeFieldPermissions($data['field_permissions']);
                $fieldPermsJson = json_encode($decoded, JSON_UNESCAPED_UNICODE);
            }
        }

        $allowedLocsJson = $existing['allowed_location_codes'] ?? null;
        if (array_key_exists('allowed_location_codes', $data)) {
            $locs = RbacContext::decodeAllowedLocationCodes($data['allowed_location_codes']);
            $allowedLocsJson = $locs ? json_encode($locs, JSON_UNESCAPED_UNICODE) : null;
        }

        $policy = strtoupper(trim((string) ($data['access_policy'] ?? ($existing['access_policy'] ?? 'ONLINE'))));
        if (!in_array($policy, ['ONLINE', 'SHOP_NETWORK_ONLY', 'TRUSTED_DEVICE'], true)) {
            $policy = 'ONLINE';
        }

        $storeCode = array_key_exists('allowed_store_code', $data)
            ? (trim((string) $data['allowed_store_code']) !== '' ? strtoupper(trim((string) $data['allowed_store_code'])) : null)
            : ($existing['allowed_store_code'] ?? null);

        $staticIps = array_key_exists('allowed_static_ips', $data)
            ? (trim((string) $data['allowed_static_ips']) !== '' ? trim((string) $data['allowed_static_ips']) : null)
            : ($existing['allowed_static_ips'] ?? null);

        $reqTrusted = array_key_exists('require_trusted_device', $data)
            ? (!empty($data['require_trusted_device']) ? 1 : 0)
            : (int) ($existing['require_trusted_device'] ?? 0);

        $whEnabled = array_key_exists('work_hours_enabled', $data)
            ? (!empty($data['work_hours_enabled']) ? 1 : 0)
            : (int) ($existing['work_hours_enabled'] ?? 0);

        $whStart = array_key_exists('work_hours_start', $data)
            ? (trim((string) $data['work_hours_start']) !== '' ? $this->normalizeTime((string) $data['work_hours_start']) : null)
            : ($existing['work_hours_start'] ?? null);

        $whEnd = array_key_exists('work_hours_end', $data)
            ? (trim((string) $data['work_hours_end']) !== '' ? $this->normalizeTime((string) $data['work_hours_end']) : null)
            : ($existing['work_hours_end'] ?? null);

        return [
            'field_permissions' => $fieldPermsJson,
            'allowed_location_codes' => $allowedLocsJson,
            'access_policy' => $policy,
            'allowed_store_code' => $storeCode,
            'allowed_static_ips' => $staticIps,
            'require_trusted_device' => $reqTrusted,
            'work_hours_enabled' => $whEnabled,
            'work_hours_start' => $whStart,
            'work_hours_end' => $whEnd,
        ];
    }

    private function normalizeTime(string $t): ?string {
        $t = trim($t);
        if (preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $t, $m)) {
            $h = min(23, max(0, (int) $m[1]));
            $i = min(59, max(0, (int) $m[2]));
            $s = min(59, max(0, (int) ($m[3] ?? 0)));
            return sprintf('%02d:%02d:%02d', $h, $i, $s);
        }
        return null;
    }

    public function syncRolesToSandboxIfPresent(): void {
        try {
            $currentDb = (string) $this->db->query('SELECT DATABASE()')->fetchColumn();
            $sbName = OmsDb::SANDBOX_DB_NAME;
            if ($currentDb === $sbName || $currentDb !== DB_NAME) {
                return;
            }
            $chk = $this->db->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = :sn");
            $chk->execute([':sn' => $sbName]);
            if ((int) $chk->fetchColumn() <= 0) {
                return;
            }
            $rows = $this->db->query("SELECT * FROM roles")->fetchAll(PDO::FETCH_ASSOC);
            $sbDb = (new Database($sbName))->getConnection();
            $sbDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $upsert = $sbDb->prepare("
                INSERT INTO roles (
                    id, name, slug, permissions, field_permissions, description,
                    allowed_categories, allowed_location_codes, access_policy,
                    allowed_store_code, allowed_static_ips, require_trusted_device,
                    work_hours_enabled, work_hours_start, work_hours_end
                ) VALUES (
                    :id, :name, :slug, :permissions, :field_permissions, :description,
                    :allowed_categories, :allowed_location_codes, :access_policy,
                    :allowed_store_code, :allowed_static_ips, :require_trusted_device,
                    :work_hours_enabled, :work_hours_start, :work_hours_end
                ) ON DUPLICATE KEY UPDATE
                    name = VALUES(name),
                    slug = VALUES(slug),
                    permissions = VALUES(permissions),
                    field_permissions = VALUES(field_permissions),
                    description = VALUES(description),
                    allowed_categories = VALUES(allowed_categories),
                    allowed_location_codes = VALUES(allowed_location_codes),
                    access_policy = VALUES(access_policy),
                    allowed_store_code = VALUES(allowed_store_code),
                    allowed_static_ips = VALUES(allowed_static_ips),
                    require_trusted_device = VALUES(require_trusted_device),
                    work_hours_enabled = VALUES(work_hours_enabled),
                    work_hours_start = VALUES(work_hours_start),
                    work_hours_end = VALUES(work_hours_end)
            ");
            foreach ($rows as $r) {
                $upsert->execute([
                    ':id' => (int) $r['id'],
                    ':name' => $r['name'],
                    ':slug' => $r['slug'],
                    ':permissions' => $r['permissions'],
                    ':field_permissions' => $r['field_permissions'],
                    ':description' => $r['description'],
                    ':allowed_categories' => $r['allowed_categories'],
                    ':allowed_location_codes' => $r['allowed_location_codes'],
                    ':access_policy' => $r['access_policy'] ?? 'ONLINE',
                    ':allowed_store_code' => $r['allowed_store_code'],
                    ':allowed_static_ips' => $r['allowed_static_ips'],
                    ':require_trusted_device' => (int) ($r['require_trusted_device'] ?? 0),
                    ':work_hours_enabled' => (int) ($r['work_hours_enabled'] ?? 0),
                    ':work_hours_start' => $r['work_hours_start'],
                    ':work_hours_end' => $r['work_hours_end'],
                ]);
            }
        } catch (Throwable $e) {
            error_log('Sandbox role sync warning: ' . $e->getMessage());
        }
    }

    private function generateSlug($string) {
        $slug = strtolower(trim(preg_replace('/[^A-Za-z0-9-]+/', '-', $string), '-'));
        return $slug !== '' ? $slug : ('role_' . time());
    }
}
