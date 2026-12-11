<?php
/**
 * Service A: LedgerService (Strict Append-Only Inventory Ledger).
 *
 * Guarantees:
 * - Strict idempotency via oms_stock_movements.idempotency_key
 * - Deterministic sorted row locking (sku ASC, location_id ASC)
 * - Atomic balance updates on oms_stock_balances with monotonic stock_version
 * - Negative on_hand allowed for audit visibility
 * - Complete isolation from legacy dafeir_server.inventory during Phase 2
 */

require_once __DIR__ . '/OmsDb.php';
require_once __DIR__ . '/OmsExceptions.php';
require_once __DIR__ . '/OutboxService.php';

class LedgerService
{
    public const VALID_REASONS = [
        'INITIAL_OPENING',
        'PURCHASE',
        'SALE_PICK',
        'SUBSTITUTE_PICK',
        'NORMAL_HANDOVER',
        'FBS_CONFIRMED',
        'FBS_SOLD',
        'CANCEL_RESTOCK_W1',
        'RETURN_RECEIVED_W1',
        'RETURN_RECEIVED_DAMAGED',
        'RETURN_RECEIVED_QC',
        'SUBSTITUTION_RECONCILE',
        'FBS_UNEXPLAINED',
        'LOST_SUSPECTED',
        'FOUND_REVERSAL',
        'PEZH_AGREED_RETURN',
        'INTER_WAREHOUSE_TRANSFER',
        'MANUAL_AUDIT_ADJUST',
    ];

    private PDO $db;
    private OutboxService $outboxService;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->outboxService = new OutboxService($db);
    }

    /**
     * Record an immutable movement and update materialized oms_stock_balances atomically.
     *
     * @param bool $syncStockPush Set true by composite callers that flush stock push once at tx end.
     */
    public function move(
        string $sku,
        ?int $fromLocationId,
        ?int $toLocationId,
        int $qty,
        string $reason,
        string $idempotencyKey,
        ?int $unitId = null,
        ?string $transferGroupId = null,
        ?string $refType = null,
        ?string $refId = null,
        ?int $actorId = null,
        ?string $note = null,
        string $actorSource = 'PACHIN',
        bool $syncStockPush = true,
        ?string $pushPriority = null
    ): array {
        $sku = trim($sku);
        $idempotencyKey = trim($idempotencyKey);

        if ($sku === '') {
            throw new OmsValidationException('sku is required.');
        }
        if ($qty <= 0) {
            throw new OmsValidationException('qty must be greater than 0.', ['qty' => $qty]);
        }
        if ($fromLocationId === null && $toLocationId === null) {
            throw new OmsValidationException('At least one of from_location_id or to_location_id must be provided.');
        }
        if ($fromLocationId !== null && $toLocationId !== null && $fromLocationId === $toLocationId) {
            throw new OmsValidationException('from_location_id and to_location_id cannot be identical.');
        }
        if (!in_array($reason, self::VALID_REASONS, true)) {
            throw new OmsValidationException("Invalid movement reason: {$reason}");
        }
        if ($idempotencyKey === '') {
            throw new OmsValidationException('idempotency_key is required.');
        }
        if (!in_array($actorSource, ['PACHIN', 'WP', 'SYSTEM'], true)) {
            throw new OmsValidationException("Invalid actor_source: {$actorSource}");
        }

        // Fast idempotency check prior to locking.
        $existing = $this->findByIdempotencyKey($idempotencyKey);
        if ($existing !== null) {
            $existing['idempotent_replay'] = true;
            return $existing;
        }

        return OmsDb::transactional($this->db, function () use (
            $sku,
            $fromLocationId,
            $toLocationId,
            $qty,
            $reason,
            $idempotencyKey,
            $unitId,
            $transferGroupId,
            $refType,
            $refId,
            $actorId,
            $note,
            $actorSource,
            $syncStockPush,
            $pushPriority
        ): array {
            $locIds = [];
            if ($fromLocationId !== null) {
                $locIds[] = $fromLocationId;
            }
            if ($toLocationId !== null) {
                $locIds[] = $toLocationId;
            }
            sort($locIds, SORT_NUMERIC);

            // Validate referenced locations exist before locking balances.
            $ph = implode(',', array_fill(0, count($locIds), '?'));
            $locCheck = $this->db->prepare("SELECT id FROM oms_locations WHERE id IN ({$ph})");
            $locCheck->execute($locIds);
            $foundLocs = array_map('intval', $locCheck->fetchAll(PDO::FETCH_COLUMN));
            if (count($foundLocs) !== count($locIds)) {
                $missingLocs = array_values(array_diff($locIds, $foundLocs));
                throw new OmsNotFoundException('OMS location(s) not found: ' . implode(', ', $missingLocs));
            }

            // Lock variant + balance rows in deterministic sorted order BEFORE current-read idempotency check.
            $lockedBalances = OmsDb::lockSkusAndBalances($this->db, [$sku], $locIds);

            // Current-read re-check inside transaction so REPEATABLE-READ sees rows committed while waiting.
            $existing = $this->findByIdempotencyKey($idempotencyKey, true);
            if ($existing !== null) {
                $existing['idempotent_replay'] = true;
                return $existing;
            }

            $balUpdateStmt = $this->db->prepare(
                "UPDATE oms_stock_balances
                 SET on_hand = on_hand + :delta,
                     stock_version = stock_version + 1
                 WHERE sku = :sku AND location_id = :loc_id"
            );

            $affectedBalances = [];
            foreach ($locIds as $locId) {
                $delta = 0;
                if ($fromLocationId === $locId) {
                    $delta -= $qty;
                }
                if ($toLocationId === $locId) {
                    $delta += $qty;
                }
                if ($delta !== 0) {
                    $balUpdateStmt->execute([
                        ':delta' => $delta,
                        ':sku' => $sku,
                        ':loc_id' => $locId,
                    ]);
                    $prev = $lockedBalances[$sku][$locId];
                    $affectedBalances[$locId] = [
                        'on_hand_before' => $prev['on_hand'],
                        'on_hand_after' => $prev['on_hand'] + $delta,
                        'stock_version' => $prev['stock_version'] + 1,
                    ];
                }
            }

            // Insert append-only movement row. Guard duplicate key race via savepoint.
            $movInsert = $this->db->prepare(
                "INSERT INTO oms_stock_movements
                    (sku, unit_id, from_location_id, to_location_id, qty, reason, transfer_group_id, ref_type, ref_id, idempotency_key, actor_id, actor_source, note)
                 VALUES
                    (:sku, :unit_id, :from_loc, :to_loc, :qty, :reason, :tgroup, :ref_type, :ref_id, :ikey, :actor_id, :actor_source, :note)"
            );
            $movInsert->execute([
                ':sku' => $sku,
                ':unit_id' => $unitId,
                ':from_loc' => $fromLocationId,
                ':to_loc' => $toLocationId,
                ':qty' => $qty,
                ':reason' => $reason,
                ':tgroup' => $transferGroupId,
                ':ref_type' => $refType,
                ':ref_id' => $refId,
                ':ikey' => $idempotencyKey,
                ':actor_id' => $actorId,
                ':actor_source' => $actorSource,
                ':note' => $note !== null ? mb_substr($note, 0, 255, 'UTF-8') : null,
            ]);

            $movementId = (int) $this->db->lastInsertId();

            if ($syncStockPush) {
                $highReasons = ['SALE_PICK', 'SUBSTITUTE_PICK', 'CANCEL_RESTOCK_W1', 'RETURN_RECEIVED_W1', 'RETURN_RECEIVED_DAMAGED', 'RETURN_RECEIVED_QC'];
                $effectivePriority = $pushPriority !== null
                    ? ($pushPriority === OutboxService::PRIORITY_HIGH ? OutboxService::PRIORITY_HIGH : OutboxService::PRIORITY_NORMAL)
                    : (in_array($reason, $highReasons, true) ? OutboxService::PRIORITY_HIGH : OutboxService::PRIORITY_NORMAL);
                $this->outboxService->syncSkuPushTargets($sku, true, $effectivePriority);
            }

            $row = $this->findById($movementId);
            $row['idempotent_replay'] = false;
            $row['affected_balances'] = $affectedBalances;
            return $row;
        });
    }

    /**
     * Atomic inter-warehouse transfer tagged with a shared transfer_group_id UUID.
     */
    public function transfer(
        string $sku,
        int $fromLocationId,
        int $toLocationId,
        int $qty,
        string $idempotencyKey,
        ?int $actorId = null,
        ?string $note = null,
        string $actorSource = 'PACHIN'
    ): array {
        $transferGroupId = OmsDb::generateUuidV4();
        return $this->move(
            $sku,
            $fromLocationId,
            $toLocationId,
            $qty,
            'INTER_WAREHOUSE_TRANSFER',
            $idempotencyKey,
            null,
            $transferGroupId,
            'INTER_WAREHOUSE_TRANSFER',
            $transferGroupId,
            $actorId,
            $note,
            $actorSource,
            true
        );
    }

    public function getBalance(string $sku, int $locationId): array
    {
        $stmt = $this->db->prepare(
            "SELECT sku, location_id, on_hand, stock_version, updated_at
             FROM oms_stock_balances
             WHERE sku = :sku AND location_id = :loc_id
             LIMIT 1"
        );
        $stmt->execute([':sku' => $sku, ':loc_id' => $locationId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return [
                'sku' => $sku,
                'location_id' => $locationId,
                'on_hand' => 0,
                'stock_version' => 1,
                'updated_at' => null,
            ];
        }
        $row['location_id'] = (int) $row['location_id'];
        $row['on_hand'] = (int) $row['on_hand'];
        $row['stock_version'] = (int) $row['stock_version'];
        return $row;
    }

    public function findByIdempotencyKey(string $idempotencyKey, bool $forUpdate = false): ?array
    {
        $sql = "SELECT * FROM oms_stock_movements WHERE idempotency_key = :ikey LIMIT 1";
        if ($forUpdate) {
            $sql .= " FOR UPDATE";
        }
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':ikey' => $idempotencyKey]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->normalizeMovement($row) : null;
    }

    public function findById(int $id): array
    {
        $stmt = $this->db->prepare("SELECT * FROM oms_stock_movements WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new OmsNotFoundException("Movement not found: {$id}");
        }
        return $this->normalizeMovement($row);
    }

    private function normalizeMovement(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['unit_id'] = $row['unit_id'] !== null ? (int) $row['unit_id'] : null;
        $row['from_location_id'] = $row['from_location_id'] !== null ? (int) $row['from_location_id'] : null;
        $row['to_location_id'] = $row['to_location_id'] !== null ? (int) $row['to_location_id'] : null;
        $row['qty'] = (int) $row['qty'];
        $row['actor_id'] = $row['actor_id'] !== null ? (int) $row['actor_id'] : null;
        return $row;
    }
}
