<?php
// repositories/ModelRepository.php

class ModelRepository {
    private PDO $conn;

    public function __construct($db) {
        $this->conn = $db;
    }

    /**
     * یک مدل را با شناسه آن پیدا می‌کند
     * @param int $id
     * @return Model|null
     */
    public function findById(int $id): ?Model {
        $query = "SELECT id, brand_id, name, code FROM models WHERE id = :id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row) {
            $model = new Model();
            $model->id = (int)$row['id'];
            $model->brand_id = (int)$row['brand_id'];
            $model->name = $row['name'];
            $model->code = (int)$row['code'];
            return $model;
        }
        return null;
    }

    /**
     * یک مدل را با ترکیب برند و کد مدل پیدا می‌کند
     * @param int $brand_id
     * @param int $code
     * @return Model|null
     */
    public function findByBrandAndCode(int $brand_id, int $code): ?Model {
        $query = "SELECT id, brand_id, name, code FROM models WHERE brand_id = :brand_id AND code = :code LIMIT 1";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':brand_id', $brand_id, PDO::PARAM_INT);
        $stmt->bindParam(':code', $code, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row) {
            $model = new Model();
            $model->id = (int)$row['id'];
            $model->brand_id = (int)$row['brand_id'];
            $model->name = $row['name'];
            $model->code = (int)$row['code'];
            return $model;
        }
        return null;
    }

    /**
     * تمام مدل‌های مربوط به یک برند خاص را پیدا می‌کند
     * @param int $brand_id شناسه برند
     * @return array لیستی از اشیاء Model
     */
    public function findAllByBrand(int $brand_id): array {
        $query = "SELECT id, brand_id, name, code FROM models WHERE brand_id = :brand_id ORDER BY code ASC";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':brand_id', $brand_id, PDO::PARAM_INT);
        $stmt->execute();
        
        $models = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $model = new Model();
            $model->id = (int)$row['id'];
            $model->brand_id = (int)$row['brand_id'];
            $model->name = $row['name'];
            $model->code = (int)$row['code'];
            $models[] = $model;
        }
        return $models;
    }

    /**
     * بزرگترین کد مدل استفاده شده برای یک برند را پیدا می‌کند
     * @param int $brand_id شناسه برند
     * @return int آخرین کد استفاده شده یا 9 اگر هیچ کدی وجود نداشته باشد (تا اولین کد 10 باشد)
     */
    public function findMaxCodeForBrand(int $brand_id): int {
        $query = "SELECT MAX(code) as max_code FROM models WHERE brand_id = :brand_id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':brand_id', $brand_id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row && $row['max_code'] !== null ? (int)$row['max_code'] : 9;
    }

    /**
     * یک مدل جدید در دیتابیس ایجاد می‌کند
     * @param Model $model شیء مدل که باید brand_id, name, و code در آن تنظیم شده باشد
     * @return Model|null شیء مدل ایجاد شده با id یا null در صورت شکست
     */
    public function create(Model $model): ?Model {
        $query = "INSERT INTO models (brand_id, name, code) VALUES (:brand_id, :name, :code)";
        $stmt = $this->conn->prepare($query);

        $stmt->bindParam(':brand_id', $model->brand_id, PDO::PARAM_INT);
        $stmt->bindParam(':name', $model->name);
        $stmt->bindParam(':code', $model->code, PDO::PARAM_INT);

        if ($stmt->execute()) {
            $model->id = (int)$this->conn->lastInsertId();
            return $model;
        }
        return null;
    }

    /**
     * یک مدل موجود را آپدیت می‌کند
     * @param Model $model
     * @return bool
     */
    public function update(Model $model): bool {
        $query = "UPDATE models SET name = :name, brand_id = :brand_id, code = :code WHERE id = :id";
        $stmt = $this->conn->prepare($query);

        $stmt->bindParam(':id', $model->id, PDO::PARAM_INT);
        $stmt->bindParam(':brand_id', $model->brand_id, PDO::PARAM_INT);
        $stmt->bindParam(':name', $model->name);
        $stmt->bindParam(':code', $model->code, PDO::PARAM_INT);

        return $stmt->execute();
    }

    /**
     * یک مدل را با شناسه آن حذف می‌کند
     * @param int $id
     * @return bool
     */
    public function delete(int $id): bool {
        $query = "DELETE FROM models WHERE id = :id";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':id', $id, PDO::PARAM_INT);
        return $stmt->execute();
    }

    /**
     * تمام مدل‌ها را پیدا می‌کند
     * @return array لیستی از اشیاء Model
     */
    public function findAll(): array {
        $query = "SELECT id, brand_id, name, code FROM models ORDER BY name ASC";
        $stmt = $this->conn->prepare($query);
        $stmt->execute();
        
        $models = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $model = new Model();
            $model->id = (int)$row['id'];
            $model->brand_id = (int)$row['brand_id'];
            $model->name = $row['name'];
            $model->code = (int)$row['code'];
            $models[] = $model;
        }
        return $models;
    }
    /**
     * جدیدترین مدل‌ها را پیدا می‌کند
     * @param int $limit تعداد مدل‌های مورد نظر
     * @return array لیستی از اشیاء Model
     */
    public function findLatest(int $limit): array {
        $limit = max(1, (int)$limit); // Ensure limit is a positive integer
        $query = "SELECT id, brand_id, name, code FROM models ORDER BY id DESC"; // No LIMIT in SQL
        $stmt = $this->conn->query($query);
        
        $models = [];
        $count = 0; // Counter for PHP-side limit
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if ($count >= $limit) {
                break; // Stop if limit is reached
            }
            $model = new Model();
            $model->id = (int)$row['id'];
            $model->brand_id = (int)$row['brand_id'];
            $model->name = $row['name'];
            $model->code = (int)$row['code'];
            $models[] = $model;
            $count++;
        }
        return $models;
    }

    /**
     * جستجوی مدل‌ها بر اساس نام و فیلتر اختیاری برند و دسته‌بندی
     * با پشتیبانی از حروف فارسی و عربی (ی و ک)
     * @param string $term عبارت جستجو
     * @param int|null $brand_id شناسه برند (اختیاری)
     * @param int|null $category_id شناسه دسته‌بندی (اختیاری)
     * @return array
     */
    public function search(string $term, ?int $brand_id = null, int|array|null $category_id = null): array {
        // نرمال‌سازی سمت دیتابیس: تبدیل همه ی/ک های عربی به فارسی برای مقایسه
        // این کار باعث می‌شود جستجو مستقل از نوع ذخیره‌سازی کار کند
        $query = "SELECT m.id, m.brand_id, m.name, m.code 
                  FROM models m 
                  LEFT JOIN brands b ON m.brand_id = b.id 
                  WHERE REPLACE(REPLACE(m.name, 'ي', 'ی'), 'ك', 'ک') LIKE :term";
        
        if ($brand_id) {
            $query .= " AND m.brand_id = :brand_id";
        }
        $categoryIds = [];
        if (is_array($category_id)) {
            $categoryIds = array_values(array_unique(array_filter(array_map('intval', $category_id), fn($id) => $id > 0)));
            if (!empty($categoryIds)) {
                $placeholders = [];
                foreach ($categoryIds as $idx => $cid) {
                    $placeholders[] = ":cat_id_$idx";
                }
                $query .= " AND b.category_id IN (" . implode(',', $placeholders) . ")";
            }
        } elseif ($category_id) {
            $query .= " AND b.category_id = :category_id";
        }
        
        $query .= " ORDER BY m.name ASC LIMIT 50";

        $stmt = $this->conn->prepare($query);
        
        // نرمال‌سازی عبارت جستجو به فارسی استاندارد
        $term = str_replace(['ي', 'ك'], ['ی', 'ک'], $term);
        $searchTerm = "%" . $term . "%";
        
        $stmt->bindParam(':term', $searchTerm);
        
        if ($brand_id) {
            $stmt->bindParam(':brand_id', $brand_id, PDO::PARAM_INT);
        }
        if (!empty($categoryIds)) {
            foreach ($categoryIds as $idx => $cid) {
                $stmt->bindValue(":cat_id_$idx", $cid, PDO::PARAM_INT);
            }
        } elseif ($category_id && !is_array($category_id)) {
            $stmt->bindParam(':category_id', $category_id, PDO::PARAM_INT);
        }
        
        $stmt->execute();
        
        $models = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $model = new Model();
            $model->id = (int)$row['id'];
            $model->brand_id = (int)$row['brand_id'];
            $model->name = $row['name'];
            $model->code = (int)$row['code'];
            $models[] = $model;
        }
        return $models;
    }
}
?>

