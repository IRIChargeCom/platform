<?php
/**
 * Service E: FbsReconciliationService
 *
 * Appends external SnappShop FBS observations (oms_fbs_snapshots),
 * compares observed warehouse_stock against expected AT_FBS/RETURNED_TO_SNAPP unit counts,
 * tracks stabilized discrepancies (oms_fbs_discrepancies), and manages claims (oms_claims).
 */

require_once __DIR__ . '/OmsDb.php';
require_once __DIR__ . '/OmsExceptions.php';
require_once __DIR__ . '/OutboxService.php';

class FbsReconciliationService
{
    private PDO $db;
    private OutboxService $outboxService;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->outboxService = new OutboxService($db);
    }

    public function recordSnapshot(
        int $vendorId,
        string $vendorProductInfoId,
        string $localSku,
        int $warehouseStock,
        int $remoteStock,
        bool $isActive = true
    ): array {
        $vendorProductInfoId = trim($vendorProductInfoId);
        $localSku = trim($localSku);
        if ($vendorId <= 0 || $vendorProductInfoId === '' || $localSku === '') {
            throw new OmsValidationException('vendor_id, vendor_product_info_id, and local_sku are required.');
        }

        return OmsDb::transactional($this->db, function () use (
            $vendorId,
            $vendorProductInfoId,
            $localSku,
            $warehouseStock,
            $remoteStock,
            $isActive
        ): array {
            $ins = $this->db->prepare(
                "INSERT INTO oms_fbs_snapshots
                    (vendor_id, vendor_product_info_id, local_sku, warehouse_stock, remote_stock, is_active)
                 VALUES
                    (:vid, :vpi, :sku, :wh_stock, :rem_stock, :active)"
            );
            $ins->execute([
                ':vid' => $vendorId,
                ':vpi' => $vendorProductInfoId,
                ':sku' => $localSku,
                ':wh_stock' => $warehouseStock,
                ':rem_stock' => $remoteStock,
                ':active' => $isActive ? 1 : 0,
            ]);
            $snapshotId = (int) $this->db->lastInsertId();

            $updMap = $this->db->prepare(
                "UPDATE oms_snapp_vpi_map
                 SET last_api_stock = :rem_stock,
                     last_api_warehouse_stock = :wh_stock,
                     is_active = :active,
                     last_synced_at = NOW()
                 WHERE vendor_id = :vid AND vendor_product_info_id = :vpi"
            );
            $updMap->execute([
                ':rem_stock' => $remoteStock,
                ':wh_stock' => $warehouseStock,
                ':active' => $isActive ? 1 : 0,
                ':vid' => $vendorId,
                ':vpi' => $vendorProductInfoId,
            ]);

            $this->outboxService->syncSkuPushTargets($localSku, false, OutboxService::PRIORITY_NORMAL);

            return [
                'snapshot_id' => $snapshotId,
                'discrepancy' => $this->reconcileDiscrepancy($vendorId, $vendorProductInfoId, $localSku, $warehouseStock),
            ];
        });
    }

    public function reconcileDiscrepancy(
        int $vendorId,
        string $vendorProductInfoId,
        string $localSku,
        int $observedWarehouseStock,
        int $stabilizationThreshold = 2
    ): ?array {
        $expStmt = $this->db->prepare(
            "SELECT COUNT(*) FROM oms_units
             WHERE vendor_id = :vid
               AND ordered_sku = :sku
               AND state IN ('AT_FBS', 'RETURNED_TO_SNAPP')"
        );
        $expStmt->execute([':vid' => $vendorId, ':sku' => $localSku]);
        $expectedFbsCount = (int) $expStmt->fetchColumn();
        $delta = $observedWarehouseStock - $expectedFbsCount;

        $openStmt = $this->db->prepare(
            "SELECT * FROM oms_fbs_discrepancies
             WHERE vendor_id = :vid
               AND vendor_product_info_id = :vpi
               AND status IN ('PENDING_STABILIZATION', 'OPEN', 'LOST_SUSPECTED')
             ORDER BY id DESC
             LIMIT 1
             FOR UPDATE"
        );
        $openStmt->execute([':vid' => $vendorId, ':vpi' => $vendorProductInfoId]);
        $existing = $openStmt->fetch(PDO::FETCH_ASSOC);

        if ($delta === 0) {
            if ($existing) {
                $this->db->prepare("UPDATE oms_fbs_discrepancies SET status = 'RESOLVED', delta = 0 WHERE id = :id")
                    ->execute([':id' => (int) $existing['id']]);
            }
            return null;
        }

        if ($existing && (int) $existing['delta'] === $delta) {
            $hits = ((int) $existing['consecutive_hits']) + 1;
            $newStatus = ($existing['status'] === 'PENDING_STABILIZATION' && $hits >= $stabilizationThreshold)
                ? 'OPEN'
                : $existing['status'];
            $this->db->prepare(
                "UPDATE oms_fbs_discrepancies SET consecutive_hits = :hits, status = :st WHERE id = :id"
            )->execute([
                ':hits' => $hits,
                ':st' => $newStatus,
                ':id' => (int) $existing['id'],
            ]);
            $openStmt->execute([':vid' => $vendorId, ':vpi' => $vendorProductInfoId]);
            return $openStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }

        $ins = $this->db->prepare(
            "INSERT INTO oms_fbs_discrepancies
                (vendor_id, vendor_product_info_id, local_sku, delta, consecutive_hits, status)
             VALUES
                (:vid, :vpi, :sku, :delta, 1, 'PENDING_STABILIZATION')"
        );
        $ins->execute([
            ':vid' => $vendorId,
            ':vpi' => $vendorProductInfoId,
            ':sku' => $localSku,
            ':delta' => $delta,
        ]);
        $id = (int) $this->db->lastInsertId();
        $sel = $this->db->prepare("SELECT * FROM oms_fbs_discrepancies WHERE id = :id");
        $sel->execute([':id' => $id]);
        return $sel->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function createClaim(
        int $vendorId,
        string $claimReason,
        float $amountClaimed,
        ?int $unitId = null,
        ?int $discrepancyId = null,
        array $evidence = []
    ): array {
        $allowedReasons = ['LOST_IN_FBS', 'DAMAGED_RETURN', 'WRONG_ITEM_RETURNED', 'LOST_IN_TRANSIT'];
        if (!in_array($claimReason, $allowedReasons, true)) {
            throw new OmsValidationException("Invalid claim_reason: {$claimReason}");
        }

        return OmsDb::transactional($this->db, function () use (
            $vendorId,
            $claimReason,
            $amountClaimed,
            $unitId,
            $discrepancyId,
            $evidence
        ): array {
            $ins = $this->db->prepare(
                "INSERT INTO oms_claims
                    (vendor_id, unit_id, discrepancy_id, claim_reason, amount_claimed, status, evidence_json)
                 VALUES
                    (:vid, :uid, :did, :reason, :amt, 'REQUESTED', :ev)"
            );
            $ins->execute([
                ':vid' => $vendorId,
                ':uid' => $unitId,
                ':did' => $discrepancyId,
                ':reason' => $claimReason,
                ':amt' => (string) round($amountClaimed, 0),
                ':ev' => !empty($evidence) ? json_encode($evidence, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            ]);
            $claimId = (int) $this->db->lastInsertId();

            if ($discrepancyId !== null) {
                $this->db->prepare("UPDATE oms_fbs_discrepancies SET status = 'CLAIMED' WHERE id = :id")
                    ->execute([':id' => $discrepancyId]);
            }

            $sel = $this->db->prepare("SELECT * FROM oms_claims WHERE id = :id");
            $sel->execute([':id' => $claimId]);
            return $sel->fetch(PDO::FETCH_ASSOC);
        });
    }
}
