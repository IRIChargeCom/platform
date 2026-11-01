<?php
/**
 * SyncQueueWorker.php — Phase 4: WooCommerce Sync Queue Consumer
 *
 * Processes pending items in the `sync_queue` table and sends them
 * to WooCommerce via REST API.
 *
 * Handles two entity_types:
 *   - 'price'     → Updates variation regular_price
 *   - 'inventory' → Updates variation stock_quantity
 *
 * Resolves WooCommerce parent_product_id via:
 *   bulk_packs.product_id → products.woocommerce_product_id
 *
 * Dependencies:
 *   - SyncQueueRepository (data access)
 *   - WooCommerceService  (API calls)
 */
class SyncQueueWorker
{
    private PDO $pdo;
    private SyncQueueRepository $repo;
    private WooCommerceService $wooService;

    /** Max items per processing cycle */
    private int $batchSize;

    /** Max failures before an item is abandoned */
    private const MAX_ATTEMPTS = 5;

    public function __construct(
        PDO $pdo,
        SyncQueueRepository $repo,
        WooCommerceService $wooService,
        int $batchSize = 10
    ) {
        $this->pdo        = $pdo;
        $this->repo       = $repo;
        $this->wooService = $wooService;
        $this->batchSize  = $batchSize;
    }

    // ──────────────────────────────────────────────
    //  PUBLIC API
    // ──────────────────────────────────────────────

    /**
     * Process a batch of pending sync_queue items for WooCommerce.
     *
     * @return array Summary: ['processed', 'succeeded', 'failed', 'skipped', 'details']
     */
    public function processBatch(): array
    {
        $items = $this->repo->getPendingItems('woocommerce', $this->batchSize);

        $result = [
            'processed' => 0,
            'succeeded' => 0,
            'failed'    => 0,
            'skipped'   => 0,
            'details'   => [],
        ];

        if (empty($items)) {
            return $result;
        }

        foreach ($items as $item) {
            $id = (int) $item['id'];

            // Skip items that have exceeded max attempts
            if ((int) $item['attempts'] >= self::MAX_ATTEMPTS) {
                $result['skipped']++;
                $result['details'][] = [
                    'id'     => $id,
                    'status' => 'skipped',
                    'reason' => "Exceeded max attempts (" . self::MAX_ATTEMPTS . ")",
                ];
                continue;
            }

            // Lock this item
            if (!$this->repo->markProcessing($id)) {
                $result['skipped']++;
                $result['details'][] = [
                    'id'     => $id,
                    'status' => 'skipped',
                    'reason' => 'Already picked up by another process',
                ];
                continue;
            }

            $result['processed']++;

            try {
                $this->processItem($item);
                $this->repo->markCompleted($id);
                $result['succeeded']++;
                $result['details'][] = [
                    'id'          => $id,
                    'entity_type' => $item['entity_type'],
                    'entity_id'   => $item['entity_id'],
                    'status'      => 'completed',
                ];
            } catch (WooCommerceNotFoundException $e) {
                // Permanent failure — do NOT retry (product deleted from Woo)
                $this->repo->markFailed($id, 'PERMANENT: ' . $e->getMessage());
                // Set attempts to max to prevent further retries
                $this->markPermanentlyFailed($id);
                $result['failed']++;
                $result['details'][] = [
                    'id'          => $id,
                    'entity_type' => $item['entity_type'],
                    'entity_id'   => $item['entity_id'],
                    'status'      => 'permanent_failure',
                    'error'       => $e->getMessage(),
                ];
            } catch (\Exception $e) {
                $this->repo->markFailed($id, $e->getMessage());
                $result['failed']++;
                $result['details'][] = [
                    'id'          => $id,
                    'entity_type' => $item['entity_type'],
                    'entity_id'   => $item['entity_id'],
                    'status'      => 'failed',
                    'error'       => $e->getMessage(),
                ];
            }
        }

        return $result;
    }

    /**
     * Get queue status summary for monitoring/dashboard.
     */
    public function getStatus(): array
    {
        return $this->repo->countByStatus('woocommerce');
    }

    // ──────────────────────────────────────────────
    //  PRIVATE: Item Processing
    // ──────────────────────────────────────────────

    /**
     * Route a single queue item to the correct handler.
     */
    private function processItem(array $item): void
    {
        $payload = json_decode($item['payload'], true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \RuntimeException(
                "Invalid JSON payload: " . json_last_error_msg()
            );
        }

        switch ($item['entity_type']) {
            case 'price':
                $this->processPriceUpdate($payload);
                break;

            case 'inventory':
                $this->processInventoryUpdate($payload);
                break;

            default:
                throw new \RuntimeException(
                    "Unknown entity_type: '{$item['entity_type']}'"
                );
        }
    }

    /**
     * Update variation price in WooCommerce.
     * 
     * Payload format (from PackPricingService):
     *   { "variation_id": 5001, "regular_price": "590000" }
     */
    private function processPriceUpdate(array $payload): void
    {
        $variationId = (int) ($payload['variation_id'] ?? 0);
        $price       = (string) ($payload['regular_price'] ?? '');

        if ($variationId <= 0 || $price === '') {
            throw new \InvalidArgumentException(
                "Price payload missing variation_id or regular_price"
            );
        }

        // Resolve the WooCommerce parent product ID
        $parentId = $this->resolveWooParentId($variationId);

        // updateVariation throws WooCommerceNotFoundException on 404
        // and RuntimeException on other failures
        $this->wooService->updateVariation($parentId, $variationId, [
            'regular_price' => $price,
        ]);
    }

    /**
     * Update variation stock in WooCommerce.
     * 
     * Payload format (from RetailDeductionService):
     *   { "variation_id": 5001, "stock_quantity": 3, "trigger_pack": 42 }
     */
    private function processInventoryUpdate(array $payload): void
    {
        $variationId = (int) ($payload['variation_id'] ?? 0);
        $stockQty    = (int) ($payload['stock_quantity'] ?? 0);

        if ($variationId <= 0) {
            throw new \InvalidArgumentException(
                "Inventory payload missing variation_id"
            );
        }

        // Resolve the WooCommerce parent product ID
        $parentId = $this->resolveWooParentId($variationId);

        // updateVariation throws WooCommerceNotFoundException on 404
        // and RuntimeException on other failures
        $this->wooService->updateVariation($parentId, $variationId, [
            'manage_stock'   => true,
            'stock_quantity' => $stockQty,
        ]);
    }

    /**
     * Resolve WooCommerce parent product ID from a variation ID.
     *
     * Lookup chain:
     *   bulk_packs.woo_variation_id → bulk_packs.product_id → products.woocommerce_product_id
     *
     * Falls back to product_variants for retail variations:
     *   product_variants.woocommerce_product_id → products.woocommerce_product_id
     *
     * @param  int $wooVariationId  The WooCommerce variation ID
     * @return int                  The WooCommerce parent product ID
     * @throws \RuntimeException    If parent cannot be resolved
     */
    private function resolveWooParentId(int $wooVariationId): int
    {
        // Strategy 1: Look in bulk_packs (wholesale path)
        $stmt = $this->pdo->prepare("
            SELECT p.woocommerce_product_id
            FROM bulk_packs bp
            INNER JOIN products p ON bp.product_id = p.id
            WHERE bp.woo_variation_id = :vid
              AND p.woocommerce_product_id IS NOT NULL
            LIMIT 1
        ");
        $stmt->execute([':vid' => $wooVariationId]);
        $parentId = $stmt->fetchColumn();

        if ($parentId) {
            return (int) $parentId;
        }

        // Strategy 2: Look in product_variants (retail path)
        $stmt = $this->pdo->prepare("
            SELECT p.woocommerce_product_id
            FROM product_variants pv
            INNER JOIN products p ON pv.product_id = p.id
            WHERE pv.woocommerce_product_id = :vid
              AND p.woocommerce_product_id IS NOT NULL
            LIMIT 1
        ");
        $stmt->execute([':vid' => $wooVariationId]);
        $parentId = $stmt->fetchColumn();

        if ($parentId) {
            return (int) $parentId;
        }

        throw new \RuntimeException(
            "Cannot resolve WooCommerce parent product ID for variation #{$wooVariationId}. " .
            "Ensure the product is linked in either bulk_packs or product_variants."
        );
    }

    /**
     * Set attempts to MAX so the item is never retried.
     * Used for permanent failures like 404 (product deleted from Woo).
     */
    private function markPermanentlyFailed(int $id): void
    {
        $stmt = $this->pdo->prepare("
            UPDATE sync_queue
            SET attempts = :max
            WHERE id = :id
        ");
        $stmt->execute([
            ':max' => self::MAX_ATTEMPTS,
            ':id'  => $id,
        ]);
    }
}
