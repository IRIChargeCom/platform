<?php
/**
 * PricingProfileRepository — تعامل با جدول pricing_profiles
 */

class PricingProfileRepository {
    private PDO $conn;

    public function __construct(PDO $db) {
        $this->conn = $db;
    }

    public function findById(int $id): ?array {
        $stmt = $this->conn->prepare("SELECT * FROM pricing_profiles WHERE id = :id LIMIT 1");
        $stmt->bindParam(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function findAll(bool $activeOnly = false): array {
        $where = $activeOnly ? "WHERE is_active = 1" : "";
        $stmt = $this->conn->query("
            SELECT pp.*, c.exchange_rate 
            FROM pricing_profiles pp
            LEFT JOIN currencies c ON pp.currency_code = c.code
            {$where}
            ORDER BY pp.name ASC
        ");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function create(array $data): int {
        $stmt = $this->conn->prepare("
            INSERT INTO pricing_profiles (name, markup_percent, fixed_cost, discount_percent, discount_fixed, currency_code, is_active)
            VALUES (:name, :markup, :fixed_cost, :discount_pct, :discount_fixed, :currency, :active)
        ");
        $stmt->execute([
            ':name' => $data['name'],
            ':markup' => $data['markup_percent'] ?? 0,
            ':fixed_cost' => $data['fixed_cost'] ?? 0,
            ':discount_pct' => $data['discount_percent'] ?? 0,
            ':discount_fixed' => $data['discount_fixed'] ?? 0,
            ':currency' => $data['currency_code'] ?? 'USD',
            ':active' => $data['is_active'] ?? 1,
        ]);
        return (int)$this->conn->lastInsertId();
    }

    public function update(int $id, array $data): bool {
        $stmt = $this->conn->prepare("
            UPDATE pricing_profiles 
            SET name = :name, 
                markup_percent = :markup, 
                fixed_cost = :fixed_cost,
                discount_percent = :discount_pct, 
                discount_fixed = :discount_fixed,
                currency_code = :currency, 
                is_active = :active
            WHERE id = :id
        ");
        return $stmt->execute([
            ':id' => $id,
            ':name' => $data['name'],
            ':markup' => $data['markup_percent'] ?? 0,
            ':fixed_cost' => $data['fixed_cost'] ?? 0,
            ':discount_pct' => $data['discount_percent'] ?? 0,
            ':discount_fixed' => $data['discount_fixed'] ?? 0,
            ':currency' => $data['currency_code'] ?? 'USD',
            ':active' => $data['is_active'] ?? 1,
        ]);
    }

    public function delete(int $id): bool {
        $stmt = $this->conn->prepare("DELETE FROM pricing_profiles WHERE id = :id");
        return $stmt->execute([':id' => $id]);
    }

    public function toggleActive(int $id, bool $active): bool {
        $stmt = $this->conn->prepare("UPDATE pricing_profiles SET is_active = :active WHERE id = :id");
        return $stmt->execute([':id' => $id, ':active' => $active ? 1 : 0]);
    }

    /**
     * محاسبه قیمت نهایی بر اساس پروفایل
     * 
     * فرمول: (basePrice * exchangeRate + fixedCost) * (1 + markup/100) - discountFixed - (result * discountPercent/100)
     */
    public function calculatePrice(array $profile, float $foreignBasePrice): float {
        $exchangeRate = (float)($profile['exchange_rate'] ?? 1);
        $baseToman = $foreignBasePrice * $exchangeRate;
        $withCost = $baseToman + (float)($profile['fixed_cost'] ?? 0);
        $withMarkup = $withCost * (1 + (float)($profile['markup_percent'] ?? 0) / 100);
        $withDiscountFixed = $withMarkup - (float)($profile['discount_fixed'] ?? 0);
        $finalPrice = $withDiscountFixed * (1 - (float)($profile['discount_percent'] ?? 0) / 100);
        return round(max(0, $finalPrice));
    }

    /**
     * محاسبه معکوس قیمت ارزی از روی قیمت تومانی نهایی داده شده
     * 
     * فرمول معکوس:
     * finalPrice = withDiscountFixed * (1 - discountPercent/100)
     * => withDiscountFixed = finalPrice / (1 - discountPercent/100)
     * 
     * withDiscountFixed = withMarkup - discountFixed
     * => withMarkup = withDiscountFixed + discountFixed
     * 
     * withMarkup = withCost * (1 + markupPercent/100)
     * => withCost = withMarkup / (1 + markupPercent/100)
     * 
     * withCost = baseToman + fixedCost
     * => baseToman = withCost - fixedCost
     * 
     * baseToman = foreignBasePrice * exchangeRate
     * => foreignBasePrice = baseToman / exchangeRate
     */
    public function calculateReversePrice(array $profile, float $finalTomanPrice): float {
        $exchangeRate = (float)($profile['exchange_rate'] ?? 1);
        if ($exchangeRate <= 0) return 0;

        $discountPct = (float)($profile['discount_percent'] ?? 0);
        $discountFixed = (float)($profile['discount_fixed'] ?? 0);
        $markupPct = (float)($profile['markup_percent'] ?? 0);
        $fixedCost = (float)($profile['fixed_cost'] ?? 0);

        // Step 1: Reverse Discount Percent
        $withDiscountFixed = $discountPct < 100 ? ($finalTomanPrice / (1 - $discountPct / 100)) : $finalTomanPrice;

        // Step 2: Reverse Discount Fixed
        $withMarkup = $withDiscountFixed + $discountFixed;

        // Step 3: Reverse Markup
        $withCost = $withMarkup / (1 + $markupPct / 100);

        // Step 4: Reverse Fixed Cost
        $baseToman = $withCost - $fixedCost;

        // Step 5: Reverse Exchange Rate
        $foreignBasePrice = $baseToman / $exchangeRate;

        // Optionally, round to 2 decimal places to match typical currency
        return round(max(0, $foreignBasePrice), 2);
    }
}
?>
