<?php
// repositories/BrandRepository.php

class BrandRepository {
    private PDO $conn;

    public function __construct($db) {
        $this->conn = $db;
    }

    /**
     * یک برند را با شناسه (ID) آن پیدا می‌کند
     * @param int $id شناسه برند
     * @return array|null آرایه‌ای از اطلاعات برند یا null در صورت عدم وجود
     */
    public function findById(int $id): ?array {
        // این متد برای گرفتن اطلاعات یک برند خاص از روی شناسه آن استفاده می‌شود
        $query = "SELECT id, name, short_name, code, show_in_title, category_id FROM brands WHERE id = :id LIMIT 1";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * تمام برندها را از دیتابیس می‌خواند
     * @return array
     */
    public function findAll(): array {
        $query = "SELECT id, name, short_name, code, show_in_title, category_id FROM brands ORDER BY name ASC";
        $stmt = $this->conn->prepare($query);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * تمام برندهای مربوط به یک دسته‌بندی خاص را پیدا می‌کند
     * @param int $category_id شناسه دسته‌بندی
     * @return array
     */
    public function findAllByCategory(int $category_id): array {
        $query = "SELECT id, name, short_name, code, show_in_title, category_id FROM brands WHERE category_id = :category_id ORDER BY name ASC";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':category_id', $category_id, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * یک برند را با نام آن پیدا می‌کند
     * @param string $name
     * @return array|null
     */
    public function findByName(string $name): ?array {
        $query = "SELECT id, name, short_name, code, show_in_title, category_id FROM brands WHERE name = :name LIMIT 1";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':name', $name);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * یک برند را با کد آن پیدا می‌کند
     * @param string $code
     * @return array|null
     */
    public function findByCode(string $code): ?array {
        $query = "SELECT id, name, short_name, code, show_in_title, category_id FROM brands WHERE code = :code LIMIT 1";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':code', $code);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * یک برند جدید در دیتابیس ایجاد می‌کند
     * @param Brand $brand شیء برند شامل name, code, category_id
     * @return Brand|null شیء برند ایجاد شده با id یا null در صورت شکست
     */
    public function create(Brand $brand): ?Brand {
        $query = "INSERT INTO brands (name, short_name, code, show_in_title, category_id) VALUES (:name, :short_name, :code, :show_in_title, :category_id)";
        $stmt = $this->conn->prepare($query);

        $shortName = ($brand->short_name !== null && trim($brand->short_name) !== '') ? trim($brand->short_name) : null;
        $showInTitle = (int)$brand->show_in_title ? 1 : 0;

        $stmt->bindParam(':name', $brand->name);
        $stmt->bindValue(':short_name', $shortName, $shortName !== null ? PDO::PARAM_STR : PDO::PARAM_NULL);
        $stmt->bindParam(':code', $brand->code);
        $stmt->bindValue(':show_in_title', $showInTitle, PDO::PARAM_INT);
        $stmt->bindParam(':category_id', $brand->category_id, PDO::PARAM_INT);

        if ($stmt->execute()) {
            $brand->id = (int)$this->conn->lastInsertId();
            return $brand;
        }
        return null;
    }

    /**
     * یک برند موجود را آپدیت می‌کند
     * @param Brand $brand
     * @return bool
     */
    public function update(Brand $brand): bool {
        $query = "UPDATE brands SET name = :name, short_name = :short_name, code = :code, show_in_title = :show_in_title, category_id = :category_id WHERE id = :id";
        $stmt = $this->conn->prepare($query);

        $shortName = ($brand->short_name !== null && trim($brand->short_name) !== '') ? trim($brand->short_name) : null;
        $showInTitle = (int)$brand->show_in_title ? 1 : 0;

        $stmt->bindParam(':id', $brand->id, PDO::PARAM_INT);
        $stmt->bindParam(':name', $brand->name);
        $stmt->bindValue(':short_name', $shortName, $shortName !== null ? PDO::PARAM_STR : PDO::PARAM_NULL);
        $stmt->bindParam(':code', $brand->code);
        $stmt->bindValue(':show_in_title', $showInTitle, PDO::PARAM_INT);
        $stmt->bindParam(':category_id', $brand->category_id, PDO::PARAM_INT);

        return $stmt->execute();
    }

    /**
     * یک برند را با شناسه آن حذف می‌کند
     * @param int $id
     * @return bool
     */
    public function delete(int $id): bool {
        $query = "DELETE FROM brands WHERE id = :id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':id', $id, PDO::PARAM_INT);
        return $stmt->execute();
    }
}
?>
