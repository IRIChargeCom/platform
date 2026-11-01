<?php
// central_api/services/RoleService.php

require_once __DIR__ . '/../repositories/RoleRepository.php';

class RoleService {
    private RoleRepository $roleRepository;

    public function __construct($db) {
        $this->roleRepository = new RoleRepository($db);
    }

    public function getAllRoles() {
        return $this->roleRepository->findAll();
    }

    public function getRole($id) {
        return $this->roleRepository->findById($id);
    }

    public function createRole($data) {
        $name = $data['name'];
        $slug = $data['slug'] ?? $this->generateSlug($name);
        $permissions = isset($data['permissions']) ? json_encode($data['permissions']) : '[]';
        $allowed_categories = isset($data['allowed_categories']) ? json_encode($data['allowed_categories']) : null;
        $description = $data['description'] ?? '';

        return $this->roleRepository->create($name, $slug, $permissions, $description, $allowed_categories);
    }

    public function updateRole($id, $data) {
        $existing = $this->roleRepository->findById($id);
        if (!$existing) return false;

        // Prevent changing slug of 'admin' to ensure system stability
        if ($existing['slug'] === 'admin' && isset($data['slug']) && $data['slug'] !== 'admin') {
            throw new Exception("شناسه سیستمی نقش مدیر کل قابل تغییر نیست.");
        }

        $name = $data['name'];
        $slug = $data['slug'];
        $permissions = isset($data['permissions']) ? json_encode($data['permissions']) : $existing['permissions'];
        $allowed_categories = isset($data['allowed_categories']) ? json_encode($data['allowed_categories']) : ($existing['allowed_categories'] ?? null);
        $description = $data['description'] ?? $existing['description'];

        return $this->roleRepository->update($id, $name, $slug, $permissions, $description, $allowed_categories);
    }

    public function deleteRole($id) {
        $existing = $this->roleRepository->findById($id);
        if ($existing && $existing['slug'] === 'admin') {
            throw new Exception("نقش مدیر کل قابل حذف نیست.");
        }
        return $this->roleRepository->delete($id);
    }

    private function generateSlug($string) {
        return strtolower(trim(preg_replace('/[^A-Za-z0-9-]+/', '-', $string)));
    }
}
?>