<?php
// central_api/repositories/RoleRepository.php

class RoleRepository {
    private PDO $conn;

    public function __construct($db) {
        $this->conn = $db;
    }

    public function findAll() {
        $query = "SELECT * FROM roles ORDER BY id ASC";
        $stmt = $this->conn->prepare($query);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findById($id) {
        $query = "SELECT * FROM roles WHERE id = :id LIMIT 1";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':id', $id);
        $stmt->execute();
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function findBySlug(string $slug) {
        $stmt = $this->conn->prepare("SELECT * FROM roles WHERE slug = :slug LIMIT 1");
        $stmt->execute([':slug' => $slug]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function create($name, $slug, $permissions, $description, $allowed_categories = null, array $extra = []) {
        $query = "INSERT INTO roles (
                    name, slug, permissions, field_permissions, description,
                    allowed_categories, allowed_location_codes, access_policy,
                    allowed_store_code, allowed_static_ips, require_trusted_device,
                    work_hours_enabled, work_hours_start, work_hours_end
                  ) VALUES (
                    :name, :slug, :permissions, :field_permissions, :description,
                    :allowed_categories, :allowed_location_codes, :access_policy,
                    :allowed_store_code, :allowed_static_ips, :require_trusted_device,
                    :work_hours_enabled, :work_hours_start, :work_hours_end
                  )";
        $stmt = $this->conn->prepare($query);
        $stmt->execute([
            ':name' => $name,
            ':slug' => $slug,
            ':permissions' => $permissions,
            ':field_permissions' => $extra['field_permissions'] ?? null,
            ':description' => $description,
            ':allowed_categories' => $allowed_categories,
            ':allowed_location_codes' => $extra['allowed_location_codes'] ?? null,
            ':access_policy' => $extra['access_policy'] ?? 'ONLINE',
            ':allowed_store_code' => $extra['allowed_store_code'] ?? null,
            ':allowed_static_ips' => $extra['allowed_static_ips'] ?? null,
            ':require_trusted_device' => (int) ($extra['require_trusted_device'] ?? 0),
            ':work_hours_enabled' => (int) ($extra['work_hours_enabled'] ?? 0),
            ':work_hours_start' => $extra['work_hours_start'] ?? null,
            ':work_hours_end' => $extra['work_hours_end'] ?? null,
        ]);
        return $this->conn->lastInsertId();
    }

    public function update($id, $name, $slug, $permissions, $description, $allowed_categories = null, array $extra = []) {
        $query = "UPDATE roles SET
                    name = :name,
                    slug = :slug,
                    permissions = :permissions,
                    field_permissions = :field_permissions,
                    description = :description,
                    allowed_categories = :allowed_categories,
                    allowed_location_codes = :allowed_location_codes,
                    access_policy = :access_policy,
                    allowed_store_code = :allowed_store_code,
                    allowed_static_ips = :allowed_static_ips,
                    require_trusted_device = :require_trusted_device,
                    work_hours_enabled = :work_hours_enabled,
                    work_hours_start = :work_hours_start,
                    work_hours_end = :work_hours_end
                  WHERE id = :id";
        $stmt = $this->conn->prepare($query);
        return $stmt->execute([
            ':id' => (int) $id,
            ':name' => $name,
            ':slug' => $slug,
            ':permissions' => $permissions,
            ':field_permissions' => $extra['field_permissions'] ?? null,
            ':description' => $description,
            ':allowed_categories' => $allowed_categories,
            ':allowed_location_codes' => $extra['allowed_location_codes'] ?? null,
            ':access_policy' => $extra['access_policy'] ?? 'ONLINE',
            ':allowed_store_code' => $extra['allowed_store_code'] ?? null,
            ':allowed_static_ips' => $extra['allowed_static_ips'] ?? null,
            ':require_trusted_device' => (int) ($extra['require_trusted_device'] ?? 0),
            ':work_hours_enabled' => (int) ($extra['work_hours_enabled'] ?? 0),
            ':work_hours_start' => $extra['work_hours_start'] ?? null,
            ':work_hours_end' => $extra['work_hours_end'] ?? null,
        ]);
    }

    public function delete($id) {
        $query = "DELETE FROM roles WHERE id = :id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':id', $id);
        return $stmt->execute();
    }
}
