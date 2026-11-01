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

    public function create($name, $slug, $permissions, $description, $allowed_categories = null) {
        $query = "INSERT INTO roles (name, slug, permissions, description, allowed_categories) VALUES (:name, :slug, :permissions, :description, :allowed_categories)";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':name', $name);
        $stmt->bindParam(':slug', $slug);
        $stmt->bindParam(':permissions', $permissions);
        $stmt->bindParam(':description', $description);
        $stmt->bindParam(':allowed_categories', $allowed_categories);
        
        if ($stmt->execute()) {
            return $this->conn->lastInsertId();
        }
        return false;
    }

    public function update($id, $name, $slug, $permissions, $description, $allowed_categories = null) {
        $query = "UPDATE roles SET name = :name, slug = :slug, permissions = :permissions, description = :description, allowed_categories = :allowed_categories WHERE id = :id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':id', $id);
        $stmt->bindParam(':name', $name);
        $stmt->bindParam(':slug', $slug);
        $stmt->bindParam(':permissions', $permissions);
        $stmt->bindParam(':description', $description);
        $stmt->bindParam(':allowed_categories', $allowed_categories);
        return $stmt->execute();
    }

    public function delete($id) {
        // Prevent deleting admin role (id 1 usually, or by slug)
        // Let's rely on Service logic for safety, but DB constraint helps too.
        $query = "DELETE FROM roles WHERE id = :id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':id', $id);
        return $stmt->execute();
    }
}
?>