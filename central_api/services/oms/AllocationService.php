<?php
/**
 * Service B: AllocationService
 *
 * Atomic cross-channel reservation with strict priority:
 *   W1 (Vianza/Panda) -> W3 (Vianza) -> W2 (Pezhvak consignment-in)
 * and reverse-priority cancellation release:
 *   W2 (Pezhvak) FIRST -> W3 -> W1.
 *
 * NEVER creates rows in oms_pezhvak_payables during RESERVED.
 */

require_once __DIR__ . '/../AtpCalculator.php';
require_once __DIR__ . '/OmsDb.php';
require_once __DIR__ . '/OmsExceptions.php';
require_once __DIR__ . '/OmsLocationService.php';
require_once __DIR__ . '/OutboxService.php';

class AllocationService
{
    public const VALID_CHANNELS = ['SNAPP', 'WOO', 'POS'];
    public const VALID_KINDS = ['TENTATIVE_PENDING_ORIGIN', 'CONFIRMED'];

    private PDO $db;
    private OmsLocationService $locationService;
    private OutboxService $outboxService;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->locationService = new OmsLocationService($db);
        $this->outboxService = new OutboxService($db);
    }

    /**
     * Atomically reserve $qty units of $sku following W1 -> W3 -> W2 allocation priority.
     */
    public function reserveForOrderItem(
        ?int $orderItemId,
        string $sku,
        int $qty,
        string $channel,
        ?int $vendorId,
        string $orderNumber,
        string $kind = 'CONFIRMED',
        string $idempotencyKey = '',
        bool $bypassSafetyBuffer = false,
        ?int $pezhvakSafetyBufferOverride = null
    ): array {
        $sku = trim($sku);
        $orderNumber = trim($orderNumber);
        $idempotencyKey = trim($idempotencyKey);

        if ($sku === '' || $orderNumber === '' || $idempotencyKey === '') {
            throw new OmsValidationException('sku, order_number, and idempotency_key are required.');
        }
        if ($qty <= 0) {
            throw new OmsValidationException('qty must be greater than 0.', ['qty' => $qty]);
        }
        if (!in_array($channel, self::VALID_CHANNELS, true)) {
            throw new OmsValidationException("Invalid reservation channel: {$channel}");
        }
        if (!in_array($kind, self::VALID_KINDS, true)) {
            throw new OmsValidationException("Invalid reservation_kind: {$kind}");
        }

        // Fast idempotency check
        $replay = $this->findByRequestKey($idempotencyKey, false);
        if ($replay !== null) {
            $replay['idempotent_replay'] = true;
            return $replay;
        }

        return OmsDb::transactional($this->db, function () use (
            $orderItemId,
            $sku,
            $qty,
            $channel,
            $vendorId,
            $orderNumber,
            $kind,
            $idempotencyKey,
            $bypassSafetyBuffer,
            $pezhvakSafetyBufferOverride
        ): array {
            $sellableLocs = $this->locationService->getSellableLocationsOrdered();
            if (empty($sellableLocs)) {
                throw new OmsDomainException('No sellable OMS locations configured.', 500, 'NO_SELLABLE_LOCATIONS');
            }
            $locIds = array_column($sellableLocs, 'id');

            // Lock product_variants(sku) and oms_stock_balances in ascending (sku, location_id) order.
            $lockedBalances = OmsDb::lockSkusAndBalances($this->db, [$sku], $locIds);

            // Current-read idempotency check after acquiring variant lock.
            $replay = $this->findByRequestKey($idempotencyKey, true);
            if ($replay !== null) {
                $replay['idempotent_replay'] = true;
                return $replay;
            }

            // Current-read active reservations per location for this SKU.
            $resStmt = $this->db->prepare(
                "SELECT location_id, COALESCE(SUM(qty), 0) AS reserved_qty
                 FROM oms_reservations
                 WHERE sku = :sku AND status = 'ACTIVE'
                 GROUP BY location_id
                 FOR UPDATE"
            );
            $resStmt->execute([':sku' => $sku]);
            $activeReserved = [];
            foreach ($resStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $activeReserved[(int) $row['location_id']] = (int) $row['reserved_qty'];
            }

            $safetyBuffer = $bypassSafetyBuffer
                ? 0
                : ($pezhvakSafetyBufferOverride !== null
                    ? max(0, $pezhvakSafetyBufferOverride)
                    : AtpCalculator::getConfiguredPezhvakSafetyBuffer());

            $remaining = $qty;
            $allocations = [];
            $availabilityBreakdown = [];

            foreach ($sellableLocs as $loc) {
                $locId = $loc['id'];
                $onHand = $lockedBalances[$sku][$locId]['on_hand'] ?? 0;
                $alreadyReserved = $activeReserved[$locId] ?? 0;
                $rawAvail = max(0, $onHand - $alreadyReserved);

                $isPezhvak = ($loc['location_type'] === 'PHYSICAL_CONSIGNMENT_IN' || $loc['code'] === OmsLocationService::CODE_W2);
                $free = $isPezhvak ? max(0, $rawAvail - $safetyBuffer) : $rawAvail;

                $availabilityBreakdown[$loc['code']] = [
                    'location_id' => $locId,
                    'on_hand' => $onHand,
                    'active_reserved' => $alreadyReserved,
                    'free' => $free,
                ];

                if ($remaining > 0 && $free > 0) {
                    $take = min($remaining, $free);
                    $allocations[] = [
                        'location' => $loc,
                        'qty' => $take,
                    ];
                    $remaining -= $take;
                }
            }

            if ($remaining > 0) {
                throw new InsufficientStockException(
                    "Insufficient sellable stock for SKU {$sku}: requested {$qty}, short by {$remaining}.",
                    [
                        'sku' => $sku,
                        'requested' => $qty,
                        'shortage' => $remaining,
                        'availability' => $availabilityBreakdown,
                    ]
                );
            }

            $resInsert = $this->db->prepare(
                "INSERT INTO oms_reservations
                    (channel, vendor_id, order_number, order_item_id, sku, location_id, qty, reservation_kind, status, request_key, idempotency_key)
                 VALUES
                    (:channel, :vendor_id, :order_number, :order_item_id, :sku, :location_id, :qty, :kind, 'ACTIVE', :request_key, :ikey)"
            );

            $unitInsert = $this->db->prepare(
                "INSERT INTO oms_units
                    (channel, vendor_id, order_number, order_item_id, reservation_id, ordered_sku, source_location_id, current_location_id, state, condition_status)
                 VALUES
                    (:channel, :vendor_id, :order_number, :order_item_id, :reservation_id, :sku, :source_loc_id, :current_loc_id, 'RESERVED', 'UNKNOWN')"
            );

            $logInsert = $this->db->prepare(
                "INSERT INTO oms_unit_state_logs
                    (unit_id, from_state, to_state, trigger_source, ref_id, actor_id, actor_source, note)
                 VALUES
                    (:unit_id, NULL, 'RESERVED', :trigger_source, :ref_id, NULL, 'SYSTEM', :note)"
            );

            $triggerSource = ($channel === 'SNAPP') ? 'SNAPP_EVENT' : 'SYSTEM';
            $createdReservations = [];
            $createdUnitIds = [];

            foreach ($allocations as $alloc) {
                $loc = $alloc['location'];
                $locId = $loc['id'];
                $locCode = $loc['code'];
                $takeQty = $alloc['qty'];

                $resInsert->execute([
                    ':channel' => $channel,
                    ':vendor_id' => $vendorId,
                    ':order_number' => $orderNumber,
                    ':order_item_id' => $orderItemId,
                    ':sku' => $sku,
                    ':location_id' => $locId,
                    ':qty' => $takeQty,
                    ':kind' => $kind,
                    ':request_key' => $idempotencyKey,
                    ':ikey' => "{$idempotencyKey}:loc:{$locCode}",
                ]);
                $resId = (int) $this->db->lastInsertId();

                $unitIdsForRes = [];
                for ($i = 0; $i < $takeQty; $i++) {
                    $unitInsert->execute([
                        ':channel' => $channel,
                        ':vendor_id' => $vendorId,
                        ':order_number' => $orderNumber,
                        ':order_item_id' => $orderItemId,
                        ':reservation_id' => $resId,
                        ':sku' => $sku,
                        ':source_loc_id' => $locId,
                        ':current_loc_id' => $locId,
                    ]);
                    $unitId = (int) $this->db->lastInsertId();
                    $unitIdsForRes[] = $unitId;
                    $createdUnitIds[] = $unitId;

                    $logInsert->execute([
                        ':unit_id' => $unitId,
                        ':trigger_source' => $triggerSource,
                        ':ref_id' => $orderNumber,
                        ':note' => "Reserved tentatively from {$locCode} ({$channel})",
                    ]);
                }

                $createdReservations[] = [
                    'id' => $resId,
                    'location_id' => $locId,
                    'location_code' => $locCode,
                    'qty' => $takeQty,
                    'unit_ids' => $unitIdsForRes,
                ];
            }

            // Recompute ATP and stage versioned HIGH-priority push in oms_channel_stock_push + oms_integration_outbox
            $pushSummary = $this->outboxService->syncSkuPushTargets($sku, true, OutboxService::PRIORITY_HIGH);

            return [
                'idempotent_replay' => false,
                'sku' => $sku,
                'order_number' => $orderNumber,
                'order_item_id' => $orderItemId,
                'qty' => $qty,
                'reservations' => $createdReservations,
                'unit_ids' => $createdUnitIds,
                'atp' => $pushSummary['atp'],
            ];
        });
    }

    /**
     * Reverse-priority partial/full pre-pick cancellation:
     * releases W2 (Pezhvak) FIRST -> W3 -> W1 so the shop preserves its own W1 stock and avoids 14% Pezhvak fee.
     */
    public function releasePartialReservation(
        int $orderItemId,
        int $cancelQty,
        string $idempotencyKey,
        ?string $channel = null,
        ?int $actorId = null,
        string $actorSource = 'PACHIN'
    ): array {
        $idempotencyKey = trim($idempotencyKey);
        if ($orderItemId <= 0 || $cancelQty <= 0 || $idempotencyKey === '') {
            throw new OmsValidationException('order_item_id, cancel_qty (> 0), and idempotency_key are required.');
        }

        $releaseRef = "RES_RELEASE:{$idempotencyKey}";

        return OmsDb::transactional($this->db, function () use (
            $orderItemId,
            $cancelQty,
            $idempotencyKey,
            $releaseRef,
            $channel,
            $actorId,
            $actorSource
        ): array {
            // Current-read idempotency check
            $existingLogs = $this->findReleaseLogs($releaseRef, true);
            if (!empty($existingLogs)) {
                return [
                    'idempotent_replay' => true,
                    'order_item_id' => $orderItemId,
                    'released_qty' => count($existingLogs),
                    'released_unit_ids' => array_map('intval', array_column($existingLogs, 'unit_id')),
                ];
            }

            $sql = "SELECT r.*, l.code AS location_code, l.allocation_priority
                    FROM oms_reservations r
                    INNER JOIN oms_locations l ON l.id = r.location_id
                    WHERE r.order_item_id = :oid
                      AND r.status = 'ACTIVE'";
            $params = [':oid' => $orderItemId];
            if ($channel !== null) {
                $sql .= " AND r.channel = :channel";
                $params[':channel'] = $channel;
            }
            $sql .= " ORDER BY l.allocation_priority DESC, r.id DESC FOR UPDATE";

            $stmt = $this->db->prepare($sql);
            $stmt->execute($params);
            $activeRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $totalActive = 0;
            foreach ($activeRows as $row) {
                $totalActive += (int) $row['qty'];
            }

            if ($totalActive < $cancelQty) {
                throw new InvalidReservationOperationException(
                    "Cannot release {$cancelQty} units for order_item_id={$orderItemId}: only {$totalActive} ACTIVE units remain.",
                    ['order_item_id' => $orderItemId, 'requested_cancel' => $cancelQty, 'active_qty' => $totalActive]
                );
            }

            $remaining = $cancelQty;
            $releasedBreakdown = [];
            $releasedUnitIds = [];
            $affectedSkus = [];

            $lockUnitsStmt = $this->db->prepare(
                "SELECT * FROM oms_units
                 WHERE reservation_id = :rid AND state = 'RESERVED'
                 ORDER BY id DESC
                 LIMIT :lim
                 FOR UPDATE"
            );
            $cancelUnitStmt = $this->db->prepare(
                "UPDATE oms_units
                 SET state = 'CANCELLED_PRE_PICK',
                     label_status = IF(label_status = 'ACTIVE', 'VOID', label_status),
                     active_label_serial = NULL,
                     reservation_id = :new_rid
                 WHERE id = :uid"
            );
            $logStmt = $this->db->prepare(
                "INSERT INTO oms_unit_state_logs
                    (unit_id, from_state, to_state, trigger_source, ref_id, actor_id, actor_source, note)
                 VALUES
                    (:uid, 'RESERVED', 'CANCELLED_PRE_PICK', 'SYSTEM', :ref_id, :actor_id, :actor_source, :note)"
            );

            foreach ($activeRows as $res) {
                if ($remaining <= 0) {
                    break;
                }
                $resId = (int) $res['id'];
                $resQty = (int) $res['qty'];
                $take = min($remaining, $resQty);
                $affectedSkus[$res['sku']] = true;

                // Lock matching RESERVED units first
                $lockUnitsStmt->bindValue(':rid', $resId, PDO::PARAM_INT);
                $lockUnitsStmt->bindValue(':lim', $take, PDO::PARAM_INT);
                $lockUnitsStmt->execute();
                $unitsToCancel = $lockUnitsStmt->fetchAll(PDO::FETCH_ASSOC);

                if (count($unitsToCancel) !== $take) {
                    throw new InvalidReservationOperationException(
                        "Reservation #{$resId} has only " . count($unitsToCancel) . " RESERVED units, expected {$take}."
                    );
                }

                $targetResIdForUnits = $resId;
                if ($take === $resQty) {
                    $upd = $this->db->prepare("UPDATE oms_reservations SET status = 'RELEASED' WHERE id = :id");
                    $upd->execute([':id' => $resId]);
                } else {
                    $upd = $this->db->prepare("UPDATE oms_reservations SET qty = qty - :take WHERE id = :id");
                    $upd->execute([':take' => $take, ':id' => $resId]);

                    $splitIns = $this->db->prepare(
                        "INSERT INTO oms_reservations
                            (channel, vendor_id, order_number, order_item_id, sku, location_id, qty, reservation_kind, status, request_key, idempotency_key)
                         VALUES
                            (:channel, :vendor_id, :order_number, :order_item_id, :sku, :location_id, :qty, :kind, 'RELEASED', :rkey, :ikey)"
                    );
                    $splitIns->execute([
                        ':channel' => $res['channel'],
                        ':vendor_id' => $res['vendor_id'],
                        ':order_number' => $res['order_number'],
                        ':order_item_id' => $res['order_item_id'],
                        ':sku' => $res['sku'],
                        ':location_id' => (int) $res['location_id'],
                        ':qty' => $take,
                        ':kind' => $res['reservation_kind'],
                        ':rkey' => $res['request_key'],
                        ':ikey' => "{$idempotencyKey}:rel:{$resId}",
                    ]);
                    $targetResIdForUnits = (int) $this->db->lastInsertId();
                }

                foreach ($unitsToCancel as $u) {
                    $uid = (int) $u['id'];
                    $cancelUnitStmt->execute([':new_rid' => $targetResIdForUnits, ':uid' => $uid]);
                    $logStmt->execute([
                        ':uid' => $uid,
                        ':ref_id' => $releaseRef,
                        ':actor_id' => $actorId,
                        ':actor_source' => $actorSource,
                        ':note' => "Pre-pick release from {$res['location_code']} (reverse priority W2->W3->W1)",
                    ]);
                    $releasedUnitIds[] = $uid;
                }

                $releasedBreakdown[] = [
                    'reservation_id' => $resId,
                    'location_id' => (int) $res['location_id'],
                    'location_code' => $res['location_code'],
                    'released_qty' => $take,
                ];
                $remaining -= $take;
            }

            $atpBySku = [];
            foreach (array_keys($affectedSkus) as $sku) {
                $push = $this->outboxService->syncSkuPushTargets($sku, true, OutboxService::PRIORITY_HIGH);
                $atpBySku[$sku] = $push['atp'];
            }

            return [
                'idempotent_replay' => false,
                'order_item_id' => $orderItemId,
                'released_qty' => $cancelQty,
                'released_breakdown' => $releasedBreakdown,
                'released_unit_ids' => $releasedUnitIds,
                'atp_by_sku' => $atpBySku,
            ];
        });
    }

    /**
     * Promote ACTIVE TENTATIVE_PENDING_ORIGIN reservations for an order item to CONFIRMED
     * once GET /orders/{order_number} confirms item_origin = 'VENDOR'.
     */
    public function confirmTentativeReservationsForOrderItem(int $orderItemId, string $idempotencyKey): array
    {
        if ($orderItemId <= 0 || trim($idempotencyKey) === '') {
            throw new OmsValidationException('order_item_id and idempotency_key are required.');
        }

        return OmsDb::transactional($this->db, function () use ($orderItemId, $idempotencyKey): array {
            $sel = $this->db->prepare(
                "SELECT id FROM oms_reservations
                 WHERE order_item_id = :oid
                   AND status = 'ACTIVE'
                   AND reservation_kind = 'TENTATIVE_PENDING_ORIGIN'
                 FOR UPDATE"
            );
            $sel->execute([':oid' => $orderItemId]);
            $ids = array_map('intval', $sel->fetchAll(PDO::FETCH_COLUMN));

            if (empty($ids)) {
                return [
                    'order_item_id' => $orderItemId,
                    'promoted_count' => 0,
                ];
            }

            $ph = implode(',', array_fill(0, count($ids), '?'));
            $upd = $this->db->prepare("UPDATE oms_reservations SET reservation_kind = 'CONFIRMED' WHERE id IN ({$ph})");
            $upd->execute($ids);

            return [
                'order_item_id' => $orderItemId,
                'promoted_count' => count($ids),
                'reservation_ids' => $ids,
                'idempotency_key' => $idempotencyKey,
            ];
        });
    }

    /**
     * Release all ACTIVE TENTATIVE_PENDING_ORIGIN reservations for an order item when
     * GET /orders/{order_number} resolves item_origin = 'WAREHOUSE' (FBS).
     */
    public function releaseTentativeReservationsForOrderItem(
        int $orderItemId,
        string $idempotencyKey,
        string $actorSource = 'SYSTEM'
    ): array {
        if ($orderItemId <= 0 || trim($idempotencyKey) === '') {
            throw new OmsValidationException('order_item_id and idempotency_key are required.');
        }

        return OmsDb::transactional($this->db, function () use ($orderItemId, $idempotencyKey, $actorSource): array {
            $stmt = $this->db->prepare(
                "SELECT COALESCE(SUM(qty), 0)
                 FROM oms_reservations
                 WHERE order_item_id = :oid
                   AND status = 'ACTIVE'
                   AND reservation_kind = 'TENTATIVE_PENDING_ORIGIN'
                 FOR UPDATE"
            );
            $stmt->execute([':oid' => $orderItemId]);
            $tentativeQty = (int) $stmt->fetchColumn();

            if ($tentativeQty <= 0) {
                return [
                    'idempotent_replay' => true,
                    'order_item_id' => $orderItemId,
                    'released_qty' => 0,
                    'released_unit_ids' => [],
                ];
            }

            return $this->releasePartialReservation($orderItemId, $tentativeQty, $idempotencyKey, 'SNAPP', null, $actorSource);
        });
    }

    /**
     * Release all ACTIVE reservations for a (channel, order_number) (e.g. WooCommerce storefront cancel).
     */
    public function releaseOrderReservationsByOrderNumber(
        string $channel,
        string $orderNumber,
        string $idempotencyKey,
        ?int $actorId = null,
        string $actorSource = 'WP'
    ): array {
        $channel = strtoupper(trim($channel));
        $orderNumber = trim($orderNumber);
        $idempotencyKey = trim($idempotencyKey);
        if (!in_array($channel, self::VALID_CHANNELS, true) || $orderNumber === '' || $idempotencyKey === '') {
            throw new OmsValidationException('Valid channel, order_number, and idempotency_key are required.');
        }

        $releaseRef = "ORD_RELEASE:{$idempotencyKey}";

        return OmsDb::transactional($this->db, function () use ($channel, $orderNumber, $releaseRef, $actorId, $actorSource): array {
            $existingLogs = $this->findReleaseLogs($releaseRef, true);
            if (!empty($existingLogs)) {
                return [
                    'idempotent_replay' => true,
                    'order_number' => $orderNumber,
                    'released_qty' => count($existingLogs),
                    'released_unit_ids' => array_map('intval', array_column($existingLogs, 'unit_id')),
                ];
            }

            $resStmt = $this->db->prepare(
                "SELECT r.*, l.code AS location_code
                 FROM oms_reservations r
                 INNER JOIN oms_locations l ON l.id = r.location_id
                 WHERE r.channel = :channel AND r.order_number = :onum AND r.status = 'ACTIVE'
                 ORDER BY l.allocation_priority DESC, r.id DESC
                 FOR UPDATE"
            );
            $resStmt->execute([':channel' => $channel, ':onum' => $orderNumber]);
            $rows = $resStmt->fetchAll(PDO::FETCH_ASSOC);

            if (empty($rows)) {
                return [
                    'idempotent_replay' => false,
                    'order_number' => $orderNumber,
                    'released_qty' => 0,
                    'released_unit_ids' => [],
                ];
            }

            $releasedUnitIds = [];
            $affectedSkus = [];
            $lockUnitsStmt = $this->db->prepare(
                "SELECT id FROM oms_units WHERE reservation_id = :rid AND state = 'RESERVED' FOR UPDATE"
            );
            $cancelUnitStmt = $this->db->prepare(
                "UPDATE oms_units
                 SET state = 'CANCELLED_PRE_PICK',
                     label_status = IF(label_status = 'ACTIVE', 'VOID', label_status),
                     active_label_serial = NULL
                 WHERE id = :uid"
            );
            $logStmt = $this->db->prepare(
                "INSERT INTO oms_unit_state_logs
                    (unit_id, from_state, to_state, trigger_source, ref_id, actor_id, actor_source, note)
                 VALUES
                    (:uid, 'RESERVED', 'CANCELLED_PRE_PICK', 'SYSTEM', :ref_id, :actor_id, :actor_source, :note)"
            );

            foreach ($rows as $res) {
                $resId = (int) $res['id'];
                $affectedSkus[$res['sku']] = true;
                $this->db->prepare("UPDATE oms_reservations SET status = 'RELEASED' WHERE id = :id")
                    ->execute([':id' => $resId]);

                $lockUnitsStmt->execute([':rid' => $resId]);
                foreach ($lockUnitsStmt->fetchAll(PDO::FETCH_COLUMN) as $uidRaw) {
                    $uid = (int) $uidRaw;
                    $cancelUnitStmt->execute([':uid' => $uid]);
                    $logStmt->execute([
                        ':uid' => $uid,
                        ':ref_id' => $releaseRef,
                        ':actor_id' => $actorId,
                        ':actor_source' => $actorSource,
                        ':note' => "Order {$orderNumber} ({$channel}) cancelled pre-pick; released from {$res['location_code']}",
                    ]);
                    $releasedUnitIds[] = $uid;
                }
            }

            $atpBySku = [];
            foreach (array_keys($affectedSkus) as $sku) {
                $push = $this->outboxService->syncSkuPushTargets($sku, true, OutboxService::PRIORITY_HIGH);
                $atpBySku[$sku] = $push['atp'];
            }

            return [
                'idempotent_replay' => false,
                'order_number' => $orderNumber,
                'released_qty' => count($releasedUnitIds),
                'released_unit_ids' => $releasedUnitIds,
                'atp_by_sku' => $atpBySku,
            ];
        });
    }

    private function findByRequestKey(string $requestKey, bool $forUpdate): ?array
    {
        $sql = "SELECT r.*, l.code AS location_code
                FROM oms_reservations r
                INNER JOIN oms_locations l ON l.id = r.location_id
                WHERE r.request_key = :rk
                ORDER BY r.id ASC";
        if ($forUpdate) {
            $sql .= " FOR UPDATE";
        }
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':rk' => $requestKey]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($rows)) {
            return null;
        }

        $resIds = array_map('intval', array_column($rows, 'id'));
        $ph = implode(',', array_fill(0, count($resIds), '?'));
        $uStmt = $this->db->prepare("SELECT id, reservation_id FROM oms_units WHERE reservation_id IN ({$ph}) ORDER BY id ASC");
        $uStmt->execute($resIds);
        $unitsByRes = [];
        $allUnitIds = [];
        foreach ($uStmt->fetchAll(PDO::FETCH_ASSOC) as $u) {
            $uid = (int) $u['id'];
            $rid = (int) $u['reservation_id'];
            $unitsByRes[$rid][] = $uid;
            $allUnitIds[] = $uid;
        }

        $reservations = [];
        $totalQty = 0;
        foreach ($rows as $row) {
            $rid = (int) $row['id'];
            $q = (int) $row['qty'];
            $totalQty += $q;
            $reservations[] = [
                'id' => $rid,
                'location_id' => (int) $row['location_id'],
                'location_code' => $row['location_code'],
                'qty' => $q,
                'status' => $row['status'],
                'unit_ids' => $unitsByRes[$rid] ?? [],
            ];
        }

        return [
            'sku' => $rows[0]['sku'],
            'order_number' => $rows[0]['order_number'],
            'order_item_id' => $rows[0]['order_item_id'] !== null ? (int) $rows[0]['order_item_id'] : null,
            'qty' => $totalQty,
            'reservations' => $reservations,
            'unit_ids' => $allUnitIds,
            'atp' => $this->outboxService->calculateSkuAtp($rows[0]['sku']),
        ];
    }

    private function findReleaseLogs(string $releaseRef, bool $forUpdate): array
    {
        $sql = "SELECT unit_id FROM oms_unit_state_logs WHERE ref_id = :ref_id ORDER BY id ASC";
        if ($forUpdate) {
            $sql .= " FOR UPDATE";
        }
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':ref_id' => $releaseRef]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
