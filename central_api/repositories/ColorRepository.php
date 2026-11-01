<?php
// repositories/ColorRepository.php

class ColorRepository {
    private PDO $conn;

    public function __construct($db) {
        $this->conn = $db;
    }

    /**
     * تمام رنگ‌ها را از دیتابیس می‌خواند
     * @return array
     */
    public function findAll(string $search = '', int $limit = 10, int $offset = 0): array {
        $query = "SELECT id, name, code, hex_code FROM colors";
        $params = [];

        if (!empty($search)) {
            $query .= " WHERE name LIKE :search OR code LIKE :search";
            $params[':search'] = "%$search%";
        }

        $query .= " ORDER BY name ASC LIMIT :limit OFFSET :offset";
        
        $stmt = $this->conn->prepare($query);

        foreach ($params as $key => &$val) {
            $stmt->bindParam($key, $val);
        }

        $stmt->bindParam(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindParam(':offset', $offset, PDO::PARAM_INT);

        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * تعداد کل رنگ‌ها را (با قابلیت فیلتر جستجو) شمارش می‌کند
     * @param string $search
     * @return int
     */
    public function countAll(string $search = ''): int {
        $query = "SELECT COUNT(id) FROM colors";
        $params = [];

        if (!empty($search)) {
            $query .= " WHERE name LIKE :search OR code LIKE :search";
            $params[':search'] = "%$search%";
        }

        $stmt = $this->conn->prepare($query);

        foreach ($params as $key => &$val) {
            $stmt->bindParam($key, $val);
        }

        $stmt->execute();
        return (int)$stmt->fetchColumn();
    }

    /**
     * یک رنگ را با شناسه آن پیدا می‌کند
     * @param int $id
     * @return Color|null
     */
    public function findById(int $id): ?Color {
        $query = "SELECT id, name, code, hex_code FROM colors WHERE id = :id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row) {
            $color = new Color();
            $color->id = (int)$row['id'];
            $color->name = $row['name'];
            $color->code = (int)$row['code'];
            $color->hex_code = $row['hex_code'];
            return $color;
        }
        return null;
    }

    /**
     * یک رنگ را با نام آن پیدا می‌کند
     * @param string $name
     * @return Color|null
     */
    public function findByName(string $name): ?Color {
        $query = "SELECT id, name, code, hex_code FROM colors WHERE name = :name LIMIT 1";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':name', $name);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row) {
            $color = new Color();
            $color->id = (int)$row['id'];
            $color->name = $row['name'];
            $color->code = (int)$row['code'];
            $color->hex_code = $row['hex_code'];
            return $color;
        }
        return null;
    }

    /**
     * یک رنگ را با کد آن پیدا می‌کند
     * @param int $code
     * @return Color|null
     */
    public function findByCode(int $code): ?Color {
        $query = "SELECT id, name, code, hex_code FROM colors WHERE code = :code LIMIT 1";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':code', $code, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($row) {
            $color = new Color();
            $color->id = (int)$row['id'];
            $color->name = $row['name'];
            $color->code = (int)$row['code'];
            $color->hex_code = $row['hex_code'];
            return $color;
        }
        return null;
    }

    /**
     * یک رنگ جدید در دیتابیس ایجاد می‌کند
     * @param Color $color
     * @return Color|null
     */
    public function create(Color $color): ?Color {
        $query = "INSERT INTO colors (name, code, hex_code) VALUES (:name, :code, :hex_code)";
        $stmt = $this->conn->prepare($query);

        $stmt->bindParam(':name', $color->name);
        $stmt->bindParam(':code', $color->code, PDO::PARAM_INT);
        $stmt->bindParam(':hex_code', $color->hex_code);

        if ($stmt->execute()) {
            $color->id = (int)$this->conn->lastInsertId();
            return $color;
        }
        return null;
    }

    /**
     * یک رنگ موجود را در دیتابیس به‌روزرسانی می‌کند
     * @param Color $color
     * @return bool
     */
    public function update(Color $color): bool {
        $query = "UPDATE colors SET name = :name, code = :code, hex_code = :hex_code WHERE id = :id";
        $stmt = $this->conn->prepare($query);

        $stmt->bindParam(':id', $color->id, PDO::PARAM_INT);
        $stmt->bindParam(':name', $color->name);
        $stmt->bindParam(':code', $color->code, PDO::PARAM_INT);
        $stmt->bindParam(':hex_code', $color->hex_code);

        return $stmt->execute();
    }

    /**
     * یک رنگ را با شناسه آن از دیتابیس حذف می‌کند
     * @param int $id
     * @return bool
     */
    public function delete(int $id): bool {
        $query = "DELETE FROM colors WHERE id = :id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':id', $id, PDO::PARAM_INT);
        return $stmt->execute();
    }

    /**
     * بزرگترین کد عددی استفاده شده را برمی‌گرداند
     * @return int
     */
    public function getMaxCode(): int {
        $query = "SELECT MAX(code) FROM colors";
        $stmt = $this->conn->query($query);
        return (int)$stmt->fetchColumn();
    }
}
?>
