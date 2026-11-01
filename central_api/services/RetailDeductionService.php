<?php
/**
 * RetailDeductionService.php — Phase 3: FIFO Retail Inventory Deduction
 *
 * Safely deducts item(s) from a bulk pack when a retail sale occurs.
 * Uses FIFO (oldest pack first) and Optimistic Locking (version check)
 * to prevent race conditions on shared hosting without table-level locks.
 *
 * Flow:
 *   1. Find the oldest eligible pack (FIFO) that has the requested size/color
 *   2. BEGIN TRANSACTION
 *   3. UPDATE bulk_packs SET current_quantity - N, version + 1 WHERE version = old_version
 *   4. If rowCount() === 0 → ROLLBACK + throw ConcurrencyException
 *   5. UPDATE bulk_pack_items SET quantity - N
 *   6. INSERT into inventory_movements_log (Audit Trail)
 *   7. INSERT into sync_queue (notify WooCommerce)
 *   8. COMMIT
 */

/**
 * Thrown when another process modified the pack between our SELECT and UPDATE.
 * The caller should retry the operation.
 */
class ConcurrencyException extends \RuntimeException {}

class RetailDeductionService
{
    private PDO $pdo;

    /** Maximum retry attempts when encountering optimistic lock conflicts */
    private int $maxRetries = 3;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    // ──────────────────────────────────────────────
    //  PUBLIC API
    // ──────────────────────────────────────────────

    /**
     * Deduct retail item(s) from the oldest eligible bulk pack (FIFO).
     *
     * @param  int    $productId         The parent product ID
     * @param  string $size              Exact size to deduct (e.g. "40")
     * @param  string $color             Exact color to deduct (e.g. "Black")
     * @param  int    $quantityToDeduct  How many items to deduct (default: 1)
     * @param  string $sourceId          Order ID or reference for audit trail
     * @return array  Details of the deduction for logging/confirmation
     * @throws \InvalidArgumentException  If no eligible pack is found
     * @throws ConcurrencyException       If all retry attempts fail
     */
    public function deduct(
        int    $productId,
        string $size,
        string $color,
        int    $quantityToDeduct = 1,
        string $sourceId = ''
    ): array {
        // Validate input
        if ($quantityToDeduct < 1) {
            throw new \InvalidArgumentException("Quantity to deduct must be >= 1.");
        }

        // Retry loop for optimistic locking conflicts
        $lastException = null;
        for ($attempt = 1; $attempt <= $this->maxRetries; $attempt++) {
            try {
                return $this->attemptDeduction(
                    $productId, $size, $color, $quantityToDeduct, $sourceId
                );
            } catch (ConcurrencyException $e) {
                $lastException = $e;
                // Brief pause before retry (exponential: 50ms, 100ms, 200ms)
                usleep(50000 * $attempt);
            }
        }

        // All retries exhausted
        throw new ConcurrencyException(
            "Failed to deduct after {$this->maxRetries} attempts due to concurrent modifications. " .
            "Product: {$productId}, Size: {$size}, Color: {$color}. " .
            "Last error: " . $lastException->getMessage()
        );
    }

    // ──────────────────────────────────────────────
    //  PRIVATE: Core Deduction Logic
    // ──────────────────────────────────────────────

    /**
     * A single deduction attempt (may throw ConcurrencyException).
     */
    private function attemptDeduction(
        int    $productId,
        string $size,
        string $color,
        int    $quantityToDeduct,
        string $sourceId
    ): array {

        // ── Step 1: Find the oldest eligible pack (FIFO) ──
        $pack = $this->findEligiblePack($productId, $size, $color, $quantityToDeduct);

        if (!$pack) {
            throw new \InvalidArgumentException(
                "No eligible pack found for product #{$productId}, size '{$size}', color '{$color}' " .
                "with at least {$quantityToDeduct} available."
            );
        }

        $packId       = (int) $pack['pack_id'];
        $oldVersion   = (int) $pack['version'];
        $oldPackQty   = (int) $pack['current_quantity'];
        $oldItemQty   = (int) $pack['item_quantity'];
        $wooVarId     = $pack['woo_variation_id'];
        $packUid      = $pack['pack_uid'];
        $itemId       = (int) $pack['item_id'];

        $newPackQty = $oldPackQty - $quantityToDeduct;
        $newItemQty = $oldItemQty - $quantityToDeduct;

        // ── Step 2: BEGIN TRANSACTION ──
        $this->pdo->beginTransaction();

        try {
            // ── Step 3: Optimistic Lock on bulk_packs ──
            $stmt = $this->pdo->prepare("
                UPDATE bulk_packs
                SET current_quantity = :newQty,
                    status           = IF(:newQtyCheck = 0, 'sold', status),
                    version          = version + 1,
                    updated_at       = NOW()
                WHERE id      = :id
                  AND version = :oldVersion
            ");
            $stmt->execute([
                ':newQty'      => $newPackQty,
                ':newQtyCheck' => $newPackQty,
                ':id'          => $packId,
                ':oldVersion'  => $oldVersion,
            ]);

            // ── Step 4: Check optimistic lock ──
            if ($stmt->rowCount() === 0) {
                $this->pdo->rollBack();
                throw new ConcurrencyException(
                    "Optimistic lock failed on pack #{$packId} (version {$oldVersion}). " .
                    "Another process modified it first."
                );
            }

            // ── Step 5: Update the specific item row ──
            $stmt = $this->pdo->prepare("
                UPDATE bulk_pack_items
                SET quantity = :newItemQty
                WHERE id = :itemId
            ");
            $stmt->execute([
                ':newItemQty' => $newItemQty,
                ':itemId'     => $itemId,
            ]);

            // ── Step 6: Audit Trail ──
            $sku = $pack['item_sku'];
            $warehouseId = (int) $pack['warehouse_id'];

            $stmt = $this->pdo->prepare("
                INSERT INTO inventory_movements_log
                    (pack_id, sku, warehouse_id, quantity_change,
                     source_type, source_id, previous_qty, new_qty, created_at)
                VALUES
                    (:packId, :sku, :whId, :change,
                     'woocommerce_retail_order', :sourceId, :prevQty, :newQty, NOW())
            ");
            $stmt->execute([
                ':packId'   => $packId,
                ':sku'      => $sku,
                ':whId'     => $warehouseId,
                ':change'   => -$quantityToDeduct,
                ':sourceId' => $sourceId,
                ':prevQty'  => $oldPackQty,
                ':newQty'   => $newPackQty,
            ]);

            // ── Step 7: Sync Queue for WooCommerce ──
            if (!empty($wooVarId)) {
                $this->enqueueInventorySync($wooVarId, $packId);
            }

            // ── Step 8: COMMIT ──
            $this->pdo->commit();

            return [
                'success'      => true,
                'pack_id'      => $packId,
                'pack_uid'     => $packUid,
                'sku'          => $sku,
                'size'         => $size,
                'color'        => $color,
                'deducted'     => $quantityToDeduct,
                'pack_qty_before' => $oldPackQty,
                'pack_qty_after'  => $newPackQty,
                'item_qty_before' => $oldItemQty,
                'item_qty_after'  => $newItemQty,
                'source_id'    => $sourceId,
            ];

        } catch (ConcurrencyException $e) {
            // Already rolled back above, just re-throw
            throw $e;
        } catch (\Exception $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    // ──────────────────────────────────────────────
    //  PRIVATE HELPERS
    // ──────────────────────────────────────────────

    /**
     * Find the oldest active pack (FIFO) that:
     *   - matches the product_id
     *   - has is_retail_allowed = 1
     *   - has a bulk_pack_items row matching the requested size & color
     *   - has enough quantity in both the pack and the item row
     *
     * @return array|null  Pack + item data, or null if nothing found
     */
    private function findEligiblePack(
        int    $productId,
        string $size,
        string $color,
        int    $minQty
    ): ?array {
        $stmt = $this->pdo->prepare("
            SELECT bp.id             AS pack_id,
                   bp.pack_uid,
                   bp.warehouse_id,
                   bp.current_quantity,
                   bp.version,
                   bp.woo_variation_id,
                   bpi.id            AS item_id,
                   bpi.sku           AS item_sku,
                   bpi.quantity       AS item_quantity
            FROM bulk_packs bp
            INNER JOIN bulk_pack_items bpi ON bpi.pack_id = bp.id
            WHERE bp.product_id       = :pid
              AND bp.status           = 'active'
              AND bp.is_retail_allowed = 1
              AND bp.deleted_at       IS NULL
              AND bp.current_quantity >= :minQty
              AND bpi.size            = :size
              AND bpi.color           = :color
              AND bpi.quantity        >= :minQtyItem
            ORDER BY bp.created_at ASC
            LIMIT 1
        ");
        $stmt->execute([
            ':pid'        => $productId,
            ':minQty'     => $minQty,
            ':size'       => $size,
            ':color'      => $color,
            ':minQtyItem' => $minQty,
        ]);

        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * Queue an inventory update for WooCommerce.
     * The WooCommerce inventory for a variation = COUNT of active packs
     * sharing the same woo_variation_id. We send the new count.
     */
    private function enqueueInventorySync(?int $wooVariationId, int $packId): void
    {
        if (empty($wooVariationId)) {
            return;
        }

        // Calculate new WooCommerce stock = COUNT of active packs for this variation
        $stmt = $this->pdo->prepare("
            SELECT COUNT(*) 
            FROM bulk_packs 
            WHERE woo_variation_id = :vid 
              AND status = 'active' 
              AND deleted_at IS NULL
        ");
        $stmt->execute([':vid' => $wooVariationId]);
        $newStock = (int) $stmt->fetchColumn();

        $payload = json_encode([
            'variation_id'  => $wooVariationId,
            'stock_quantity' => $newStock,
            'trigger_pack'  => $packId,
        ], JSON_UNESCAPED_UNICODE);

        $stmt = $this->pdo->prepare("
            INSERT INTO sync_queue
                (entity_type, entity_id, target_system, operation, payload, status, created_at)
            VALUES
                ('inventory', :eid, 'woocommerce', 'update', :payload, 'pending', NOW())
        ");
        $stmt->execute([
            ':eid'     => (string) $wooVariationId,
            ':payload' => $payload,
        ]);
    }
}
