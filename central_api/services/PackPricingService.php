<?php
/**
 * PackPricingService.php — Phase 2: Per-Pack Dynamic Pricing Engine
 * 
 * Recalculates `calculated_toman_price` for all active bulk_packs
 * when a currency rate changes or a pack is manually updated.
 * 
 * Formula:
 *   baseToman      = foreign_base_price * exchange_rate
 *   profit         = baseToman * (markup_percent / 100)
 *   subtotal       = baseToman + profit + fixed_cost
 *   discount       = subtotal * (discount_percent / 100)
 *   finalPrice     = subtotal - discount - discount_fixed
 *   roundedPrice   = round(finalPrice / 1000) * 1000   ← Iranian Market Rounding
 * 
 * After update, each affected pack is queued in `sync_queue` for WooCommerce.
 */
class PackPricingService
{
    private PDO $pdo;

    /** How many packs to process in a single batch (shared-hosting safe) */
    private int $batchSize = 100;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    // ──────────────────────────────────────────────
    //  PUBLIC API
    // ──────────────────────────────────────────────

    /**
     * Recalculate prices for ALL active packs that use a given currency.
     * Call this after updating the exchange_rate in `currencies`.
     *
     * @param  string $currencyCode  e.g. 'USD', 'AED'
     * @param  bool   $applyDownward Whether to apply price drops to existing stock
     * @return array  ['updated' => int, 'queued' => int]
     * @throws Exception on fatal errors
     */
    public function recalculateByCurrency(string $currencyCode, bool $applyDownward = false): array
    {
        // 1. Get the current exchange rate
        $rate = $this->getExchangeRate($currencyCode);
        if ($rate <= 0) {
            throw new \InvalidArgumentException("Exchange rate for '{$currencyCode}' is zero or missing.");
        }

        // 2. Count total eligible packs (for progress / logging)
        $countStmt = $this->pdo->prepare("
            SELECT COUNT(*) 
            FROM bulk_packs bp
            INNER JOIN pricing_profiles pp ON bp.pricing_profile_id = pp.id
            WHERE bp.currency_code = :cc
              AND bp.status = 'active'
              AND bp.deleted_at IS NULL
        ");
        $countStmt->execute([':cc' => $currencyCode]);
        $totalPacks = (int) $countStmt->fetchColumn();

        if ($totalPacks === 0) {
            return ['updated' => 0, 'queued' => 0];
        }

        // 3. Process in batches
        $updated = 0;
        $queued  = 0;
        $offset  = 0;

        while ($offset < $totalPacks) {
            $result  = $this->processBatch($currencyCode, $rate, $offset, $applyDownward);
            $updated += $result['updated'];
            $queued  += $result['queued'];
            $offset  += $this->batchSize;
        }

        return ['updated' => $updated, 'queued' => $queued];
    }

    /**
     * Recalculate price for a SINGLE pack (e.g. after editing its foreign_base_price).
     *
     * @param  int $packId  bulk_packs.id
     * @return float  The new calculated_toman_price
     * @throws Exception
     */
    public function recalculateSinglePack(int $packId): float
    {
        // 1. Fetch pack + profile + currency in one query
        $stmt = $this->pdo->prepare("
            SELECT bp.id,
                   bp.foreign_base_price,
                   bp.currency_code,
                   bp.woo_variation_id,
                   bp.version,
                   bp.shipping_cost_unit,
                   pp.markup_percent,
                   pp.fixed_cost,
                   pp.discount_percent,
                   pp.discount_fixed,
                   c.exchange_rate
            FROM bulk_packs bp
            INNER JOIN pricing_profiles pp ON bp.pricing_profile_id = pp.id
            INNER JOIN currencies c        ON bp.currency_code      = c.code
            WHERE bp.id = :id
              AND bp.deleted_at IS NULL
            LIMIT 1
        ");
        $stmt->execute([':id' => $packId]);
        $row = $stmt->fetch();

        if (!$row) {
            throw new \InvalidArgumentException("Pack #{$packId} not found or has no pricing profile.");
        }

        // 2. Calculate
        $newPrice = $this->calculatePrice($row);

        // 3. Persist (inside a transaction)
        $this->pdo->beginTransaction();
        try {
            $this->updatePackPrice($packId, $newPrice);
            $this->enqueueForWoo($row['woo_variation_id'], $newPrice);
            $this->pdo->commit();
        } catch (\Exception $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        return $newPrice;
    }

    // ──────────────────────────────────────────────
    //  PRIVATE HELPERS
    // ──────────────────────────────────────────────

    /**
     * Process one batch of packs for a given currency.
     */
    private function processBatch(string $currencyCode, float $rate, int $offset, bool $applyDownward = false): array
    {
        // Fetch a batch of packs with their pricing profile + pricing mode from parent product
        $stmt = $this->pdo->prepare("
            SELECT bp.id,
                   bp.foreign_base_price,
                   bp.woo_variation_id,
                   bp.version,
                   bp.shipping_cost_unit,
                   pp.markup_percent,
                   pp.fixed_cost,
                   pp.discount_percent,
                   pp.discount_fixed,
                   bp.calculated_toman_price AS old_price,
                   COALESCE(p.pricing_mode, bpr.pricing_mode, 'auto') AS pricing_mode
            FROM bulk_packs bp
            INNER JOIN pricing_profiles pp ON bp.pricing_profile_id = pp.id
            LEFT JOIN products p ON bp.product_id = p.id
            LEFT JOIN bulk_products bpr ON bp.bulk_product_id = bpr.id
            WHERE bp.currency_code = :cc
              AND bp.status = 'active'
              AND bp.deleted_at IS NULL
            ORDER BY bp.id ASC
            LIMIT :limit OFFSET :offset
        ");
        $stmt->bindValue(':cc',     $currencyCode, PDO::PARAM_STR);
        $stmt->bindValue(':limit',  $this->batchSize, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $packs = $stmt->fetchAll();

        if (empty($packs)) {
            return ['updated' => 0, 'queued' => 0];
        }

        // Wrap entire batch in a single transaction (fast on shared hosting)
        $this->pdo->beginTransaction();
        try {
            $updated = 0;
            $queued  = 0;

            foreach ($packs as $pack) {
                // Ignore manually priced products
                if ($pack['pricing_mode'] === 'manual') continue;

                // Inject the exchange rate into the row data for the formula
                $pack['exchange_rate'] = $rate;

                $newPrice = $this->calculatePrice($pack);
                
                // Downward stickiness: if the new price is lower and downward is disabled, skip it
                if (!$applyDownward && $newPrice < (float)$pack['old_price']) {
                    continue;
                }

                $this->updatePackPrice((int) $pack['id'], $newPrice);
                $updated++;

                // Only queue for Woo if the pack has a mapped variation
                if (!empty($pack['woo_variation_id'])) {
                    $this->enqueueForWoo($pack['woo_variation_id'], $newPrice);
                    $queued++;
                }
            }

            $this->pdo->commit();
            return ['updated' => $updated, 'queued' => $queued];

        } catch (\Exception $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * The core pricing formula.
     *
     * @param  array $row  Must contain: foreign_base_price, exchange_rate,
     *                     markup_percent, fixed_cost, discount_percent, discount_fixed
     * @return float  Rounded Toman price
     */
    private function calculatePrice(array $row): float
    {
        $baseToman = ((float) $row['foreign_base_price'] * (float) $row['exchange_rate']) + (float)($row['shipping_cost_unit'] ?? 0);
        $profit    = $baseToman * ((float) $row['markup_percent'] / 100);

        // Discount is ONLY applied to the Base + Profit (NOT fixed overhead)
        $discount  = ($baseToman + $profit) * ((float) $row['discount_percent'] / 100);

        // Fixed costs are added AFTER the discount
        $finalPrice = $baseToman + $profit + (float) $row['fixed_cost'] - $discount - (float) $row['discount_fixed'];

        // Iranian Market Rounding: nearest 1,000 Toman
        return round($finalPrice / 1000) * 1000;
    }

    /**
     * Persist the new cached price into bulk_packs.
     */
    private function updatePackPrice(int $packId, float $newPrice): void
    {
        $stmt = $this->pdo->prepare("
            UPDATE bulk_packs
            SET calculated_toman_price = :price,
                updated_at = NOW()
            WHERE id = :id
        ");
        $stmt->execute([
            ':price' => $newPrice,
            ':id'    => $packId,
        ]);
    }

    /**
     * Insert a sync job so the WooCommerce Cron picks it up.
     */
    private function enqueueForWoo(?int $wooVariationId, float $newPrice): void
    {
        if (empty($wooVariationId)) {
            return; // Pack not mapped to WooCommerce yet
        }

        $payload = json_encode([
            'variation_id' => $wooVariationId,
            'regular_price' => (string) $newPrice,
        ], JSON_UNESCAPED_UNICODE);

        $stmt = $this->pdo->prepare("
            INSERT INTO sync_queue
                (entity_type, entity_id, target_system, operation, payload, status, created_at)
            VALUES
                ('price', :eid, 'woocommerce', 'update', :payload, 'pending', NOW())
        ");
        $stmt->execute([
            ':eid'     => (string) $wooVariationId,
            ':payload' => $payload,
        ]);
    }

    /**
     * Look up the current exchange rate for a currency code.
     */
    private function getExchangeRate(string $code): float
    {
        $stmt = $this->pdo->prepare("SELECT exchange_rate FROM currencies WHERE code = :code LIMIT 1");
        $stmt->execute([':code' => $code]);
        $row = $stmt->fetch();
        return $row ? (float) $row['exchange_rate'] : 0.0;
    }
}
