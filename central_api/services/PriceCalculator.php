<?php
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/CurrencyService.php';

class PriceCalculator {
    private $conn;
    private $currencyService;

    public function __construct() {
        $database = new Database();
        $this->conn = $database->getConnection();
        $this->currencyService = new CurrencyService();
    }

    /**
     * Calculate and cache price for a specific product and profile
     * @param int $productId
     * @param int $profileId
     * @param float $baseCostForeign Cost in foreign currency (e.g. 10 USD)
     * @return float Calculated Toman Price
     */
    public function calculateAndCache($productId, $profileId, $baseCostForeign) {
        // 1. Get Profile Details
        $profile = $this->getProfile($profileId);
        if (!$profile) {
            throw new Exception("Profile not found: $profileId");
        }

        // 2. Get Exchange Rate
        $rate = $this->currencyService->getRate($profile['currency_code']);

        // 3. Formula: (Base * Rate * Markup) + Fixed
        // Markup is percentage (e.g. 20 means 1.20)
        $markupMultiplier = 1 + ($profile['markup_percent'] / 100);
        
        $baseToman = $baseCostForeign * $rate;
        $finalToman = ($baseToman * $markupMultiplier) + $profile['fixed_cost'];
        
        // Rounding strategy (e.g. round to nearest 1000)
        $roundedToman = round($finalToman / 1000) * 1000;

        // 4. Cache Result
        $this->cachePrice($productId, $profileId, $baseCostForeign, $roundedToman);

        return $roundedToman;
    }

    private function getProfile($id) {
        $stmt = $this->conn->prepare("SELECT * FROM pricing_profiles WHERE id = :id");
        $stmt->bindParam(':id', $id);
        $stmt->execute();
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    private function cachePrice($productId, $profileId, $baseCost, $finalPrice) {
        $sql = "INSERT INTO product_prices 
                (product_id, profile_id, base_cost_foreign, calculated_toman_price, last_calculated_at)
                VALUES (:pid, :prid, :base, :price, NOW())
                ON DUPLICATE KEY UPDATE 
                base_cost_foreign = :base, 
                calculated_toman_price = :price,
                last_calculated_at = NOW()";
        
        $stmt = $this->conn->prepare($sql);
        $stmt->bindParam(':pid', $productId);
        $stmt->bindParam(':prid', $profileId);
        $stmt->bindParam(':base', $baseCost);
        $stmt->bindParam(':price', $finalPrice);
        $stmt->execute();

        // Trigger Sync Queue (e.g. update WooCommerce)
        $this->queueForSync($productId, $finalPrice);
    }

    private function queueForSync($productId, $price) {
        // This would insert into sync_queue
        // For simplicity, we just log it here or call SyncService if implemented
        // INSERT INTO sync_queue (entity_type, entity_id, target_system, operation, payload) ...
    }

    /**
     * Recalculate ALL prices for a specific profile (e.g. when currency changes)
     */
    public function recalculateProfile($profileId) {
        // 1. Get all products linked to this profile
        $stmt = $this->conn->prepare("SELECT product_id, base_cost_foreign FROM product_prices WHERE profile_id = :id");
        $stmt->bindParam(':id', $profileId);
        $stmt->execute();
        
        $count = 0;
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $this->calculateAndCache($row['product_id'], $profileId, $row['base_cost_foreign']);
            $count++;
        }
        return $count;
    }
}
