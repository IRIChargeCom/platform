<?php
/**
 * Service C: UnitLifecycleService
 *
 * Strict state machine and unit-level operations for physical shoe pairs (oms_units).
 * Enforces:
 * - Explicit transition guard map
 * - Hard block on substitution in NORMAL SnappShop orders
 * - Pezhvak 14% buyout payable triggered ONLY on physical PICK from W2 (never on RESERVED)
 * - Post-pick cancellation always restocks into W1 while keeping W2 payable OPEN
 * - Urgent FBS recall alert on RETURN_CONFIRMED for substituted units
 * - Self-healing return reconciliation (POST_RETURN_FIXED) when unrecorded size mismatch returns
 * - FIFO AT_FBS deduction on item_origin = 'WAREHOUSE' (never touching W1/W3/W2)
 * - Label reprint voiding old active serial cleanly without unique key collision
 */

require_once __DIR__ . '/OmsDb.php';
require_once __DIR__ . '/OmsExceptions.php';
require_once __DIR__ . '/OmsLocationService.php';
require_once __DIR__ . '/LedgerService.php';
require_once __DIR__ . '/OutboxService.php';
require_once __DIR__ . '/PezhvakSettlementService.php';
require_once __DIR__ . '/../StagingWarehouseService.php';

class UnitLifecycleService
{
    public const SUBSTITUTION_ALLOWED_SHIPPING_TYPES = ['EXPRESS', 'FBM', 'SBS', 'HEAVY'];
    public const VALID_SHIPPING_TYPES = ['NORMAL', 'EXPRESS', 'FBM', 'SBS', 'HEAVY', 'NEXT_DAY'];
    public const DEFAULT_PEZH_FEE_RATE = 0.1400;

    public const ALLOWED_TRANSITIONS = [
        'RESERVED' => ['PICKED_AND_PACKED', 'CANCELLED_PRE_PICK'],
        'CANCELLED_PRE_PICK' => [],
        'PICKED_AND_PACKED' => [
            'CANCELLED_POST_PICK_RESTOCKED_W1',
            'HANDOVER_PENDING_VERIFICATION',
            'WITH_COURIER',
            'IN_TRANSIT_TO_SNAPP',
            'RETURN_IN_TRANSIT',
        ],
        'CANCELLED_POST_PICK_RESTOCKED_W1' => [],
        'HANDOVER_PENDING_VERIFICATION' => [
            'WITH_COURIER', 'CANCELLED_POST_PICK_RESTOCKED_W1', 'RETURN_REQUESTED', 'RETURN_IN_TRANSIT', 'RETURNED_TO_SNAPP', 'DELIVERED',
            'RECEIVED_OK_W1', 'RECEIVED_DAMAGED', 'RECEIVED_QC',
        ],
        'IN_TRANSIT_TO_SNAPP' => [
            'AT_FBS', 'DELIVERED', 'RETURN_REQUESTED', 'RETURN_IN_TRANSIT', 'RETURNED_TO_SNAPP',
            'LOST_SUSPECTED', 'SNAPP_UNEXPLAINED', 'RECEIVED_OK_W1', 'RECEIVED_DAMAGED', 'RECEIVED_QC',
        ],
        'WITH_COURIER' => [
            'DELIVERED', 'RETURN_REQUESTED', 'RETURN_IN_TRANSIT', 'RETURNED_TO_SNAPP',
            'LOST_SUSPECTED', 'RECEIVED_OK_W1', 'RECEIVED_DAMAGED', 'RECEIVED_QC',
        ],
        'AT_FBS' => [
            'FBS_SOLD',
            'RETURN_REQUESTED',
            'RETURN_IN_TRANSIT',
            'RETURNED_TO_SNAPP',
            'RECEIVED_OK_W1',
            'RECEIVED_DAMAGED',
            'RECEIVED_QC',
            'LOST_SUSPECTED',
            'SNAPP_UNEXPLAINED',
        ],
        'FBS_SOLD' => [
            'DELIVERED', 'RETURN_REQUESTED', 'RETURN_IN_TRANSIT', 'RETURNED_TO_SNAPP',
            'LOST_SUSPECTED', 'RECEIVED_OK_W1', 'RECEIVED_DAMAGED', 'RECEIVED_QC',
        ],
        'DELIVERED' => [
            'RETURN_REQUESTED', 'RETURN_IN_TRANSIT', 'RETURNED_TO_SNAPP',
            'RECEIVED_OK_W1', 'RECEIVED_DAMAGED', 'RECEIVED_QC',
        ],
        'RETURN_REQUESTED' => ['RETURN_IN_TRANSIT', 'RETURNED_TO_SNAPP', 'DELIVERED', 'RECEIVED_OK_W1', 'RECEIVED_DAMAGED', 'RECEIVED_QC', 'LOST_SUSPECTED'],
        'RETURN_IN_TRANSIT' => [
            'RECEIVED_OK_W1', 'RECEIVED_DAMAGED', 'RECEIVED_QC',
            'DELIVERED', 'WITH_COURIER', 'PICKED_AND_PACKED', 'HANDOVER_PENDING_VERIFICATION', 'IN_TRANSIT_TO_SNAPP', 'FBS_SOLD',
            'RETURNED_TO_SNAPP', 'LOST_SUSPECTED',
        ],
        'RETURNED_TO_SNAPP' => ['FBS_SOLD', 'AT_FBS', 'RECEIVED_OK_W1', 'RECEIVED_DAMAGED', 'RECEIVED_QC', 'LOST_SUSPECTED', 'SNAPP_UNEXPLAINED'],
        'SNAPP_UNEXPLAINED' => ['AT_FBS', 'RECEIVED_OK_W1', 'RECEIVED_DAMAGED', 'RECEIVED_QC', 'LOST_SUSPECTED'],
        'RECEIVED_OK_W1' => [],
        'RECEIVED_DAMAGED' => ['CLAIM_REQUESTED', 'RECEIVED_OK_W1', 'RECEIVED_QC'],
        'RECEIVED_QC' => ['RECEIVED_OK_W1', 'RECEIVED_DAMAGED', 'CLAIM_REQUESTED'],
        'LOST_SUSPECTED' => ['CLAIM_REQUESTED', 'FOUND_RETURNED_W1', 'AT_FBS'],
        'CLAIM_REQUESTED' => ['CLAIM_APPROVED', 'FOUND_RETURNED_W1'],
        'CLAIM_APPROVED' => ['CLAIM_PAID', 'FOUND_RETURNED_W1'],
        'CLAIM_PAID' => ['FOUND_RETURNED_W1'],
        'FOUND_RETURNED_W1' => [],
    ];

    private PDO $db;
    private OmsLocationService $locationService;
    private LedgerService $ledgerService;
    private OutboxService $outboxService;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->locationService = new OmsLocationService($db);
        $this->ledgerService = new LedgerService($db);
        $this->outboxService = new OutboxService($db);
    }

    /**
     * Pick & pack a physical shoe pair via barcode scan.
     */
    public function scanPickUnit(array $params): array
    {
        $unitId = (int) ($params['unit_id'] ?? 0);
        $scannedSku = trim((string) ($params['scanned_sku'] ?? ''));
        $sourceLocationId = isset($params['source_location_id']) ? (int) $params['source_location_id'] : 0;
        $sourceLocationCode = isset($params['source_location_code']) ? trim((string) $params['source_location_code']) : '';
        $substitutionType = strtoupper(trim((string) ($params['substitution_type'] ?? 'NONE')));
        $substitutionNote = isset($params['substitution_note']) ? trim((string) $params['substitution_note']) : null;
        $labelSerial = isset($params['label_serial']) ? trim((string) $params['label_serial']) : null;
        $actorId = isset($params['actor_id']) ? (int) $params['actor_id'] : null;
        $actorSource = strtoupper(trim((string) ($params['actor_source'] ?? 'PACHIN')));
        $idempotencyKey = trim((string) ($params['idempotency_key'] ?? ''));
        $pricingBasis = strtoupper(trim((string) ($params['pricing_basis'] ?? 'CONTRACT_BASE')));
        $unitCostOverride = isset($params['unit_cost']) ? (float) $params['unit_cost'] : null;

        if ($unitId <= 0 || $scannedSku === '' || $idempotencyKey === '') {
            throw new OmsValidationException('unit_id, scanned_sku, and idempotency_key are required.');
        }

        if ($sourceLocationId <= 0) {
            if ($sourceLocationCode === '') {
                throw new OmsValidationException('source_location_id or source_location_code is required.');
            }
            $sourceLoc = $this->locationService->getByCode($sourceLocationCode);
            $sourceLocationId = $sourceLoc['id'];
        } else {
            $sourceLoc = $this->locationService->getById($sourceLocationId);
        }

        if ((int) $sourceLoc['is_sellable_online'] !== 1 || !empty($sourceLoc['is_staging']) || (isset($sourceLoc['is_sellable']) && (int) $sourceLoc['is_sellable'] !== 1)) {
            throw new OmsValidationException("Source location {$sourceLoc['code']} is not a sellable physical warehouse.");
        }
        if (!empty($sourceLoc['is_out_of_orbit'])) {
            throw new OmsValidationException("انبار «{$sourceLoc['name']}» موقتاً خارج از مدار است و مجاز به برداشت نیست.");
        }

        $pickMoveKey = "pick:{$idempotencyKey}";

        return OmsDb::transactional($this->db, function () use (
            $unitId,
            $scannedSku,
            $sourceLocationId,
            $sourceLoc,
            $substitutionType,
            $substitutionNote,
            $labelSerial,
            $actorId,
            $actorSource,
            $idempotencyKey,
            $pickMoveKey,
            $pricingBasis,
            $unitCostOverride
        ): array {
            $unit = $this->lockUnit($unitId);

            // Idempotent replay check inside locked transaction (current read)
            $existingMov = $this->ledgerService->findByIdempotencyKey($pickMoveKey, true);
            if ($existingMov !== null) {
                $payable = $this->findPayableByUnitId($unitId);
                return [
                    'idempotent_replay' => true,
                    'unit' => $unit,
                    'movement' => $existingMov,
                    'payable' => $payable,
                ];
            }

            $this->assertTransition($unit['state'], 'PICKED_AND_PACKED');

            $orderItem = null;
            $shippingType = !empty($unit['shipping_type']) ? strtoupper(trim((string) $unit['shipping_type'])) : 'EXPRESS';
            if ($unit['channel'] === 'SNAPP' && $unit['order_item_id'] !== null) {
                $oiStmt = $this->db->prepare("SELECT * FROM oms_snapp_order_items WHERE id = :id FOR UPDATE");
                $oiStmt->execute([':id' => (int) $unit['order_item_id']]);
                $orderItem = $oiStmt->fetch(PDO::FETCH_ASSOC) ?: null;
                if ($orderItem && !empty($orderItem['shipping_type'])) {
                    $shippingType = strtoupper(trim((string) $orderItem['shipping_type']));
                }
            }

            $orderedSku = (string) $unit['ordered_sku'];
            $isSubstitution = ($scannedSku !== $orderedSku);

            if ($isSubstitution) {
                // HARD CODE-LEVEL GUARD: Never allow substituting sizes in NORMAL!
                if ($shippingType === 'NORMAL') {
                    throw new SubstitutionForbiddenInNormalException(
                        "Substitution forbidden for NORMAL order: ordered {$orderedSku}, scanned {$scannedSku}.",
                        ['unit_id' => $unitId, 'ordered_sku' => $orderedSku, 'scanned_sku' => $scannedSku]
                    );
                }
                if (!in_array($shippingType, self::SUBSTITUTION_ALLOWED_SHIPPING_TYPES, true)) {
                    throw new SubstitutionNotAllowedException(
                        "Substitution is not allowed for shipping_type={$shippingType}.",
                        ['unit_id' => $unitId, 'shipping_type' => $shippingType]
                    );
                }
                if (!in_array($substitutionType, ['AGREED', 'STOCKOUT'], true)) {
                    throw new OmsValidationException(
                        'substitution_type must be AGREED or STOCKOUT when scanned_sku differs from ordered_sku.'
                    );
                }
            } else {
                $substitutionType = 'NONE';
            }

            // Lock all involved SKUs and physical locations in sorted order
            $skusToLock = array_values(array_unique([$orderedSku, $scannedSku]));
            $locsToLock = [$sourceLocationId];
            if ($unit['source_location_id'] !== null) {
                $locsToLock[] = (int) $unit['source_location_id'];
            }
            OmsDb::lockSkusAndBalances($this->db, $skusToLock, $locsToLock);

            // Handle reservation (consume on exact pick, release on substitution)
            $resIdToAttach = $unit['reservation_id'] !== null ? (int) $unit['reservation_id'] : null;
            if ($resIdToAttach !== null) {
                $resStmt = $this->db->prepare("SELECT * FROM oms_reservations WHERE id = :id FOR UPDATE");
                $resStmt->execute([':id' => $resIdToAttach]);
                $res = $resStmt->fetch(PDO::FETCH_ASSOC);

                if ($res && $res['status'] === 'ACTIVE') {
                    $targetResStatus = $isSubstitution ? 'RELEASED' : 'CONSUMED';
                    $resQty = (int) $res['qty'];
                    if ($resQty === 1) {
                        $updRes = $this->db->prepare("UPDATE oms_reservations SET status = :st WHERE id = :id");
                        $updRes->execute([':st' => $targetResStatus, ':id' => $resIdToAttach]);
                    } else {
                        $decRes = $this->db->prepare("UPDATE oms_reservations SET qty = qty - 1 WHERE id = :id");
                        $decRes->execute([':id' => $resIdToAttach]);

                        $insSplit = $this->db->prepare(
                            "INSERT INTO oms_reservations
                                (channel, vendor_id, order_number, order_item_id, sku, location_id, qty, reservation_kind, status, request_key, idempotency_key)
                             VALUES
                                (:channel, :vendor_id, :order_number, :order_item_id, :sku, :location_id, 1, :kind, :st, :rkey, :ikey)"
                        );
                        $insSplit->execute([
                            ':channel' => $res['channel'],
                            ':vendor_id' => $res['vendor_id'],
                            ':order_number' => $res['order_number'],
                            ':order_item_id' => $res['order_item_id'],
                            ':sku' => $res['sku'],
                            ':location_id' => (int) $res['location_id'],
                            ':kind' => $res['reservation_kind'],
                            ':st' => $targetResStatus,
                            ':rkey' => $res['request_key'],
                            ':ikey' => "{$idempotencyKey}:res:{$targetResStatus}:u{$unitId}",
                        ]);
                        $resIdToAttach = (int) $this->db->lastInsertId();
                    }
                }
            }

            // Physical stock deduction from $sourceLocationId
            $moveReason = $isSubstitution ? 'SUBSTITUTE_PICK' : 'SALE_PICK';
            $movement = $this->ledgerService->move(
                $scannedSku,
                $sourceLocationId,
                null,
                1,
                $moveReason,
                $pickMoveKey,
                $unitId,
                null,
                'UNIT_PICK',
                $unit['order_number'] ?? (string) $unitId,
                $actorId,
                $isSubstitution ? "Substituted {$orderedSku} -> {$scannedSku} ({$substitutionType})" : "Picked {$scannedSku} from {$sourceLoc['code']}",
                $actorSource,
                false // Flush outbox once below for all affected SKUs
            );

            // Resolve purchase price snapshot
            $pvStmt = $this->db->prepare("SELECT purchase_price FROM product_variants WHERE sku = :sku LIMIT 1");
            $pvStmt->execute([':sku' => $scannedSku]);
            $variantCost = (float) ($pvStmt->fetchColumn() ?: 0);
            $unitCost = (string) round($unitCostOverride !== null ? $unitCostOverride : $variantCost, 0);

            // PEZHVAQ BUYOUT TRIGGER: IF AND ONLY IF physically picked from W2
            $payable = null;
            if ($sourceLoc['location_type'] === 'PHYSICAL_CONSIGNMENT_IN' || $sourceLoc['code'] === OmsLocationService::CODE_W2) {
                $payable = $this->createPezhvakPayable(
                    $unit['vendor_id'] !== null ? (int) $unit['vendor_id'] : null,
                    $unitId,
                    $scannedSku,
                    (float) $unitCost,
                    $pricingBasis
                );
            }

            // Update oms_units fields
            $updUnit = $this->db->prepare(
                "UPDATE oms_units
                 SET reservation_id = :res_id,
                     shipped_sku = :shipped_sku,
                     substitution_type = :sub_type,
                     substitution_note = :sub_note,
                     source_location_id = :source_loc_id,
                     current_location_id = :current_loc_id,
                     state = 'PICKED_AND_PACKED',
                     condition_status = 'SALABLE',
                     unit_cost = :unit_cost
                 WHERE id = :uid"
            );
            $updUnit->execute([
                ':res_id' => $resIdToAttach,
                ':shipped_sku' => $scannedSku,
                ':sub_type' => $substitutionType,
                ':sub_note' => $substitutionNote,
                ':source_loc_id' => $sourceLocationId,
                ':current_loc_id' => $sourceLocationId,
                ':unit_cost' => $unitCost,
                ':uid' => $unitId,
            ]);

            $this->logStateTransition(
                $unitId,
                $unit['state'],
                'PICKED_AND_PACKED',
                'BARCODE_SCAN',
                $pickMoveKey,
                $actorId,
                $actorSource,
                $isSubstitution ? "Picked {$scannedSku} instead of {$orderedSku} ({$substitutionType}) at {$sourceLoc['code']}" : "Picked {$scannedSku} at {$sourceLoc['code']}"
            );

            // Label assignment (voids previous active label if reprinting)
            if ($labelSerial !== null && $labelSerial !== '') {
                $this->applyLabelInternal($unitId, $labelSerial, $actorId, $actorSource, "pick_lbl:{$idempotencyKey}");
            }

            foreach ($skusToLock as $s) {
                $this->outboxService->syncSkuPushTargets($s, true, OutboxService::PRIORITY_HIGH);
            }

            return [
                'idempotent_replay' => false,
                'unit' => $this->getUnit($unitId),
                'movement' => $movement,
                'payable' => $payable,
            ];
        });
    }

    /**
     * Assign or reprint a Normal/FBM label serial on a unit.
     * Voids any prior active label without causing unique-key collisions.
     */
    public function assignOrReprintLabel(
        int $unitId,
        string $newLabelSerial,
        ?int $actorId = null,
        ?string $idempotencyKey = null,
        string $actorSource = 'PACHIN'
    ): array {
        $newLabelSerial = trim($newLabelSerial);
        if ($unitId <= 0 || $newLabelSerial === '') {
            throw new OmsValidationException('unit_id and label_serial are required.');
        }

        $refKey = $idempotencyKey !== null && trim($idempotencyKey) !== ''
            ? 'LABEL:' . trim($idempotencyKey)
            : null;

        return OmsDb::transactional($this->db, function () use (
            $unitId,
            $newLabelSerial,
            $actorId,
            $actorSource,
            $refKey
        ): array {
            $unit = $this->lockUnit($unitId);

            if ($refKey !== null && $this->hasStateLogRef($unitId, $refKey)) {
                return [
                    'idempotent_replay' => true,
                    'unit' => $unit,
                    'voided_label' => null,
                ];
            }

            if (!in_array($unit['state'], ['RESERVED', 'PICKED_AND_PACKED', 'HANDOVER_PENDING_VERIFICATION'], true)) {
                throw new InvalidStateTransitionException(
                    "Cannot assign/reprint label in state {$unit['state']}.",
                    ['unit_id' => $unitId, 'state' => $unit['state']]
                );
            }

            $voidedLabel = $this->applyLabelInternal($unitId, $newLabelSerial, $actorId, $actorSource, $refKey);

            return [
                'idempotent_replay' => false,
                'unit' => $this->getUnit($unitId),
                'voided_label' => $voidedLabel,
            ];
        });
    }

    /**
     * Explicitly mark a unit's current active label as VOID.
     */
    public function voidLabel(int $unitId, ?int $actorId = null, string $actorSource = 'PACHIN', ?string $reason = null): array
    {
        return OmsDb::transactional($this->db, function () use ($unitId, $actorId, $actorSource, $reason): array {
            $unit = $this->lockUnit($unitId);
            if ($unit['label_status'] !== 'ACTIVE') {
                return ['unit' => $unit, 'voided_label' => null];
            }
            $oldLabel = $unit['label_serial'];
            $stmt = $this->db->prepare(
                "UPDATE oms_units SET label_status = 'VOID', active_label_serial = NULL WHERE id = :uid"
            );
            $stmt->execute([':uid' => $unitId]);

            $this->logStateTransition(
                $unitId,
                $unit['state'],
                $unit['state'],
                'MANAGER_ACTION',
                null,
                $actorId,
                $actorSource,
                'LABEL_VOID:' . $oldLabel . ($reason ? " ({$reason})" : '')
            );

            return ['unit' => $this->getUnit($unitId), 'voided_label' => $oldLabel];
        });
    }

    /**
     * Cancel a unit according to its current stage:
     * - RESERVED -> CANCELLED_PRE_PICK (zero movement, zero payable)
     * - PICKED_AND_PACKED -> CANCELLED_POST_PICK_RESTOCKED_W1 (ALWAYS restocks into W1; keeps W2 payable OPEN!)
     * - WITH_COURIER / IN_TRANSIT_TO_SNAPP -> RETURNED_TO_SNAPP (NEVER restocks W1 until physical scan!)
     */
    public function cancelUnit(
        int $unitId,
        string $idempotencyKey,
        ?int $actorId = null,
        ?string $note = null,
        string $actorSource = 'PACHIN'
    ): array {
        $idempotencyKey = trim($idempotencyKey);
        if ($unitId <= 0 || $idempotencyKey === '') {
            throw new OmsValidationException('unit_id and idempotency_key are required.');
        }

        return OmsDb::transactional($this->db, function () use (
            $unitId,
            $idempotencyKey,
            $actorId,
            $note,
            $actorSource
        ): array {
            $unit = $this->lockUnit($unitId);
            $cancelRef = "CANCEL_UNIT:{$idempotencyKey}";

            if ($this->hasStateLogRef($unitId, $cancelRef)) {
                return [
                    'idempotent_replay' => true,
                    'unit' => $unit,
                    'payable' => $this->findPayableByUnitId($unitId),
                ];
            }

            $fromState = $unit['state'];

            if ($fromState === 'RESERVED') {
                $this->assertTransition($fromState, 'CANCELLED_PRE_PICK');
                OmsDb::lockSkusAndBalances($this->db, [$unit['ordered_sku']], []);

                if ($unit['reservation_id'] !== null) {
                    $resId = (int) $unit['reservation_id'];
                    $rStmt = $this->db->prepare("SELECT * FROM oms_reservations WHERE id = :id FOR UPDATE");
                    $rStmt->execute([':id' => $resId]);
                    $res = $rStmt->fetch(PDO::FETCH_ASSOC);
                    if ($res && $res['status'] === 'ACTIVE') {
                        if ((int) $res['qty'] === 1) {
                            $this->db->prepare("UPDATE oms_reservations SET status = 'RELEASED' WHERE id = :id")->execute([':id' => $resId]);
                        } else {
                            $this->db->prepare("UPDATE oms_reservations SET qty = qty - 1 WHERE id = :id")->execute([':id' => $resId]);
                            $insSplit = $this->db->prepare(
                                "INSERT INTO oms_reservations
                                    (channel, vendor_id, order_number, order_item_id, sku, location_id, qty, reservation_kind, status, request_key, idempotency_key)
                                 VALUES
                                    (:channel, :vendor_id, :order_number, :order_item_id, :sku, :location_id, 1, :kind, 'RELEASED', :rkey, :ikey)"
                            );
                            $insSplit->execute([
                                ':channel' => $res['channel'],
                                ':vendor_id' => $res['vendor_id'],
                                ':order_number' => $res['order_number'],
                                ':order_item_id' => $res['order_item_id'],
                                ':sku' => $res['sku'],
                                ':location_id' => (int) $res['location_id'],
                                ':kind' => $res['reservation_kind'],
                                ':rkey' => $res['request_key'],
                                ':ikey' => "{$idempotencyKey}:cancel_res:u{$unitId}",
                            ]);
                            $resId = (int) $this->db->lastInsertId();
                        }
                        $this->db->prepare("UPDATE oms_units SET reservation_id = :rid WHERE id = :uid")->execute([':rid' => $resId, ':uid' => $unitId]);
                    }
                }

                $this->db->prepare(
                    "UPDATE oms_units
                     SET state = 'CANCELLED_PRE_PICK',
                         label_status = IF(label_status = 'ACTIVE', 'VOID', label_status),
                         active_label_serial = NULL
                     WHERE id = :uid"
                )->execute([':uid' => $unitId]);

                $this->logStateTransition($unitId, $fromState, 'CANCELLED_PRE_PICK', 'SNAPP_EVENT', $cancelRef, $actorId, $actorSource, $note ?? 'Cancelled pre-pick');
                $this->outboxService->syncSkuPushTargets($unit['ordered_sku'], true, OutboxService::PRIORITY_HIGH);

                return [
                    'idempotent_replay' => false,
                    'unit' => $this->getUnit($unitId),
                    'movement' => null,
                    'payable' => null,
                ];
            }

            if ($fromState === 'PICKED_AND_PACKED' || ($fromState === 'HANDOVER_PENDING_VERIFICATION' && !empty($unit['staging_location_id']) && empty($unit['handed_over_at']))) {
                $this->assertTransition($fromState, 'CANCELLED_POST_PICK_RESTOCKED_W1');
                $wasInStaging = !empty($unit['staging_location_id']) && empty($unit['handed_over_at']);
                $restockLoc = $this->locationService->getTopPrioritySellableLocation();
                if ($wasInStaging && !empty($unit['source_location_id'])) {
                    try {
                        $origLoc = $this->locationService->getById((int) $unit['source_location_id']);
                        if (
                            (int) ($origLoc['is_sellable_online'] ?? 0) === 1
                            && empty($origLoc['is_staging'])
                            && (int) ($origLoc['is_sellable'] ?? 1) === 1
                        ) {
                            $restockLoc = $origLoc;
                        }
                    } catch (Throwable $ignore) {
                    }
                }
                $restockSku = $unit['shipped_sku'] ?: $unit['ordered_sku'];

                // Restock into original source shelf when cancelled inside STG-1 pre-handover; legacy direct post-pick restocks into W1.
                $movement = $this->ledgerService->move(
                    $restockSku,
                    null,
                    $restockLoc['id'],
                    1,
                    'CANCEL_RESTOCK_W1',
                    "cancel_post_pick:{$idempotencyKey}",
                    $unitId,
                    null,
                    'CANCEL_POST_PICK',
                    $unit['order_number'] ?? (string) $unitId,
                    $actorId,
                    $note ?? ($wasInStaging ? "Pre-handover staging cancellation restocked to {$restockLoc['code']}" : 'Post-pick pre-handover cancellation restocked to W1'),
                    $actorSource,
                    true
                );

                if (!empty($unit['staging_location_id'])) {
                    $cancelFlow = !empty($unit['manual_order_id']) ? 'MANUAL' : 'EXPRESS';
                    $stType = strtoupper(trim((string) ($unit['shipping_type'] ?? '')));
                    if (!empty($unit['order_item_id'])) {
                        $oiSt = $this->db->prepare("SELECT shipping_type FROM oms_snapp_order_items WHERE id = :id LIMIT 1");
                        $oiSt->execute([':id' => (int) $unit['order_item_id']]);
                        $oiType = strtoupper(trim((string) ($oiSt->fetchColumn() ?: '')));
                        if ($oiType !== '') $stType = $oiType;
                    }
                    if (in_array($stType, ['NORMAL', 'FBM', 'EXPRESS'], true)) {
                        $cancelFlow = $stType;
                    }
                    $stgSvc = new StagingWarehouseService($this->db);
                    $stgSvc->recordStagingOut([
                        'unit_id'            => $unitId,
                        'movement_type'      => StagingWarehouseService::MOVEMENT_RETURN_CANCEL,
                        'flow_type'          => $cancelFlow,
                        'sku'                => $restockSku,
                        'source_location_id' => $restockLoc['id'],
                        'order_number'       => $unit['order_number'] ?? null,
                        'actor_id'           => $actorId,
                        'note'               => $note ?? 'لغو سفارش پیش از تحویل و بازگشت از انبار کنارگذاری به مبدا',
                        'idempotency_key'    => "stg_cancel:{$idempotencyKey}",
                    ]);
                }

                if ($wasInStaging) {
                    $this->db->prepare(
                        "UPDATE oms_pezhvak_payables
                         SET status = 'REVERSED_BY_AGREEMENT',
                             return_fee_refunded = 1,
                             settled_at = NOW(),
                             settled_by_user_id = :aid,
                             settlement_note = 'لغو سفارش پیش از تحویل (برگشت از انبار کنارگذاری)'
                         WHERE unit_id = :uid AND status = 'OPEN'"
                    )->execute([':aid' => $actorId, ':uid' => $unitId]);
                    $revPStmt = $this->db->prepare("SELECT id FROM oms_pezhvak_payables WHERE unit_id = :uid AND status = 'REVERSED_BY_AGREEMENT'");
                    $revPStmt->execute([':uid' => $unitId]);
                    while ($revPid = $revPStmt->fetchColumn()) {
                        PezhvakSettlementService::syncPayableRowToLedger($this->db, (int) $revPid);
                    }
                }

                $this->db->prepare(
                    "UPDATE oms_units
                     SET state = 'CANCELLED_POST_PICK_RESTOCKED_W1',
                         current_location_id = :w1,
                         condition_status = 'SALABLE',
                         label_status = IF(label_status = 'ACTIVE', 'VOID', label_status),
                         active_label_serial = NULL
                     WHERE id = :uid"
                )->execute([':w1' => $restockLoc['id'], ':uid' => $unitId]);

                $this->logStateTransition($unitId, $fromState, 'CANCELLED_POST_PICK_RESTOCKED_W1', 'SNAPP_EVENT', $cancelRef, $actorId, $actorSource, $note ?? "Cancelled post-pick; restocked {$restockLoc['code']}");

                return [
                    'idempotent_replay' => false,
                    'unit' => $this->getUnit($unitId),
                    'movement' => $movement,
                    'payable' => $this->findPayableByUnitId($unitId),
                ];
            }

            if (in_array($fromState, ['WITH_COURIER', 'IN_TRANSIT_TO_SNAPP', 'HANDOVER_PENDING_VERIFICATION'], true)) {
                return $this->markReturnConfirmed($unitId, $idempotencyKey, $actorId, $note ?? 'Cancelled post-handover; routed to Snapp FBS', $actorSource);
            }

            throw new InvalidStateTransitionException(
                "Unit #{$unitId} cannot be cancelled from state {$fromState}.",
                ['unit_id' => $unitId, 'from_state' => $fromState]
            );
        });
    }

    /**
     * Transactional Undo for a mistakenly picked & staged unit (PICKED_AND_PACKED -> RESERVED).
     * Strictly refused if handed over, attached to an RTS shipment, canceled/finalized, or payable already settled.
     */
    public function undoPickAndStage(
        int $unitId,
        ?int $actorId = null,
        ?string $actorUsername = null,
        string $reason = 'لغو کنارگذاری اشتباهی توسط اپراتور',
        string $actorSource = 'PACHIN'
    ): array {
        if ($unitId <= 0) {
            throw new OmsValidationException('شناسه واحد (unit_id) الزامی است.');
        }
        $cleanReason = trim($reason) !== '' ? trim($reason) : 'لغو کنارگذاری اشتباهی توسط اپراتور';

        return OmsDb::transactional($this->db, function () use ($unitId, $actorId, $actorUsername, $cleanReason, $actorSource): array {
            $unit = $this->lockUnit($unitId);

            if ($unit['state'] !== 'PICKED_AND_PACKED') {
                throw new InvalidStateTransitionException(
                    "بازگشت مرحله فقط برای کالای کنارگذاشته‌شده (PICKED_AND_PACKED) مجاز است (وضعیت فعلی: {$unit['state']}).",
                    ['unit_id' => $unitId, 'state' => $unit['state']]
                );
            }
            if (!empty($unit['handed_over_at'])) {
                throw new OmsDomainException('این کالا قبلاً تحویل پیک/راننده شده و قابل بازگشت نیست.', 409, 'UNDO_BLOCKED_HANDED_OVER');
            }
            if (!empty($unit['rts_shipment_id'])) {
                throw new OmsDomainException('این کالا داخل یک محموله RTS ثبت شده است؛ ابتدا آن را از محموله خارج کنید.', 409, 'UNDO_BLOCKED_IN_RTS');
            }

            // Reject if a linked Pezhvak payable is already settled/batched in Berelian
            $pStmt = $this->db->prepare("SELECT * FROM oms_pezhvak_payables WHERE unit_id = :uid FOR UPDATE");
            $pStmt->execute([':uid' => $unitId]);
            $payables = $pStmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($payables as $pRow) {
                if (!empty($pRow['berelian_batch_id']) || $pRow['status'] === 'SETTLED') {
                    throw new OmsDomainException('بدهی پژواک این واحد قبلاً تسویه یا وارد دسته برلیان شده و قابل بازگشت نیست.', 409, 'UNDO_BLOCKED_PAYABLE_SETTLED');
                }
            }

            $orderedSku = (string) $unit['ordered_sku'];
            $shippedSku = (string) ($unit['shipped_sku'] ?: $orderedSku);
            $sourceLocId = !empty($unit['source_location_id']) ? (int) $unit['source_location_id'] : 0;
            if ($sourceLocId <= 0) {
                throw new OmsDomainException('انبار مبدا این واحد مشخص نیست؛ بازگشت موجودی ممکن نشد.', 409, 'UNDO_MISSING_SOURCE_LOC');
            }

            $skusToLock = array_values(array_unique([$orderedSku, $shippedSku]));
            OmsDb::lockSkusAndBalances($this->db, $skusToLock, [$sourceLocId]);

            $undoToken = 'undo_pick:u' . $unitId . ':' . date('YmdHis') . ':' . substr(bin2hex(random_bytes(3)), 0, 6);

            // 1. Reverse physical stock deduction via append-only LedgerService (+1 back to source_location_id)
            $movement = $this->ledgerService->move(
                $shippedSku,
                null,
                $sourceLocId,
                1,
                'MANUAL_AUDIT_ADJUST',
                $undoToken,
                $unitId,
                null,
                'PICK_UNDO',
                $unit['order_number'] ?? (string) $unitId,
                $actorId,
                "برگشت کنارگذاری اشتباهی (Undo): {$cleanReason}",
                $actorSource,
                false
            );

            // 2. Record staging reversal movement & clear staging columns
            if (!empty($unit['staging_location_id'])) {
                $stType = strtoupper(trim((string) ($unit['shipping_type'] ?? '')));
                $flowType = ($stType === 'NORMAL') ? 'NORMAL' : (($stType === 'FBM') ? 'FBM' : (!empty($unit['manual_order_id']) ? 'MANUAL' : 'EXPRESS'));
                $stgSvc = new StagingWarehouseService($this->db);
                $stgSvc->recordStagingOut([
                    'unit_id'            => $unitId,
                    'movement_type'      => StagingWarehouseService::MOVEMENT_MANUAL_OUT,
                    'flow_type'          => $flowType,
                    'sku'                => $shippedSku,
                    'source_location_id' => $sourceLocId,
                    'order_number'       => $unit['order_number'] ?? null,
                    'actor_id'           => $actorId,
                    'actor_username'     => $actorUsername,
                    'note'               => "بازگشت از کنارگذاری به نیازمند جمع‌آوری (Undo): {$cleanReason}",
                    'idempotency_key'    => "stg_undo:{$undoToken}",
                ]);
            }

            // 3. Restore oms_reservations to ACTIVE (or reactivate for ordered_sku)
            $resId = !empty($unit['reservation_id']) ? (int) $unit['reservation_id'] : 0;
            if ($resId > 0) {
                $rStmt = $this->db->prepare("SELECT * FROM oms_reservations WHERE id = :id FOR UPDATE");
                $rStmt->execute([':id' => $resId]);
                $resRow = $rStmt->fetch(PDO::FETCH_ASSOC);
                if ($resRow && in_array($resRow['status'], ['CONSUMED', 'RELEASED'], true)) {
                    $this->db->prepare("UPDATE oms_reservations SET status = 'ACTIVE' WHERE id = :id")
                        ->execute([':id' => $resId]);
                }
            }

            // 4. Reverse any open/unsettled Pezhvak payable row
            foreach ($payables as $pRow) {
                if ($pRow['status'] === 'OPEN' && empty($pRow['berelian_batch_id'])) {
                    $this->db->prepare(
                        "UPDATE oms_pezhvak_payables
                         SET status = 'REVERSED_BY_AGREEMENT',
                             return_fee_refunded = 1,
                             settled_at = NOW(),
                             settled_by_user_id = :aid,
                             settlement_note = :note
                         WHERE id = :id AND status = 'OPEN'"
                    )->execute([
                        ':aid'  => $actorId,
                        ':note' => "ابطال خودکار بابت بازگشت کنارگذاری (Undo): {$cleanReason}",
                        ':id'   => (int) $pRow['id'],
                    ]);
                    if (class_exists('PezhvakSettlementService')) {
                        PezhvakSettlementService::syncPayableRowToLedger($this->db, (int) $pRow['id']);
                    }
                }
            }

            // 5. Void any active label on this unit
            $voidedLabel = null;
            if (($unit['label_status'] ?? 'NONE') === 'ACTIVE') {
                $voidedLabel = $unit['label_serial'];
            }

            // 6. Reset oms_units back to RESERVED
            $resetSets = [
                "state = 'RESERVED'",
                "shipped_sku = NULL",
                "substitution_type = 'NONE'",
                "substitution_note = NULL",
                "current_location_id = :src_loc",
                "staging_location_id = NULL",
                "staged_at = NULL",
                "label_status = IF(label_status = 'ACTIVE', 'VOID', label_status)",
                "active_label_serial = NULL",
            ];
            if ($this->hasColumn('oms_units', 'normal_staged_at')) {
                $resetSets[] = "normal_staged_at = NULL";
            }
            if ($this->hasColumn('oms_units', 'normal_staged_by')) {
                $resetSets[] = "normal_staged_by = NULL";
            }
            if ($this->hasColumn('oms_units', 'basket_checked_at')) {
                $resetSets[] = "basket_checked_at = NULL";
            }
            if ($this->hasColumn('oms_units', 'basket_checked_by')) {
                $resetSets[] = "basket_checked_by = NULL";
            }
            $this->db->prepare("UPDATE oms_units SET " . implode(', ', $resetSets) . " WHERE id = :uid")
                ->execute([':src_loc' => $sourceLocId, ':uid' => $unitId]);

            if (!empty($unit['manual_order_id'])) {
                $this->db->prepare("UPDATE oms_manual_order_items SET shipped_sku = NULL WHERE unit_id = :uid")
                    ->execute([':uid' => $unitId]);
            }

            // 7. Log transition in oms_unit_state_logs
            $logNote = "بازگشت یک مرحله به عقب (Undo) — دلیل: {$cleanReason}" . ($actorUsername ? " | کاربر: {$actorUsername}" : '') . ($voidedLabel ? " | لیبل ابطال‌شده: {$voidedLabel}" : '');
            $this->logStateTransition($unitId, 'PICKED_AND_PACKED', 'RESERVED', 'MANAGER_ACTION', $undoToken, $actorId, $actorSource, $logNote);

            // 8. Push updated stock via outbox
            foreach ($skusToLock as $s) {
                $this->outboxService->syncSkuPushTargets($s, true, OutboxService::PRIORITY_HIGH);
            }

            return [
                'unit' => $this->getUnit($unitId),
                'movement' => $movement,
                'voided_label' => $voidedLabel,
                'undo_ref' => $undoToken,
            ];
        });
    }

    /**
     * Hand over unit to courier (Express/FBM/SBS/HEAVY/NEXT_DAY) or Normal hub batch (IN_TRANSIT_TO_SNAPP).
     */
    public function handoverUnit(array $params): array
    {
        $unitId = (int) ($params['unit_id'] ?? 0);
        $idempotencyKey = trim((string) ($params['idempotency_key'] ?? ''));
        $popVerified = !empty($params['pop_verified']);
        $popTimeout = !empty($params['pop_timeout']);
        $batchConfirmed = !empty($params['batch_handover_confirmed']);
        $actorId = isset($params['actor_id']) ? (int) $params['actor_id'] : null;
        $actorSource = strtoupper(trim((string) ($params['actor_source'] ?? 'PACHIN')));
        $note = isset($params['note']) ? trim((string) $params['note']) : null;

        if ($unitId <= 0 || $idempotencyKey === '') {
            throw new OmsValidationException('unit_id and idempotency_key are required.');
        }

        return OmsDb::transactional($this->db, function () use (
            $unitId,
            $idempotencyKey,
            $popVerified,
            $popTimeout,
            $batchConfirmed,
            $actorId,
            $actorSource,
            $note
        ): array {
            $unit = $this->lockUnit($unitId);
            $handoverRef = "HANDOVER:{$idempotencyKey}";

            if ($this->hasStateLogRef($unitId, $handoverRef)) {
                return ['idempotent_replay' => true, 'unit' => $unit];
            }

            $vendorId = (int) ($unit['vendor_id'] ?? 1);
            $vendorLocs = $this->locationService->ensureVendorLocations($vendorId);

            $shippingType = !empty($unit['shipping_type']) ? strtoupper(trim((string) $unit['shipping_type'])) : 'EXPRESS';
            $popEnabled = isset($unit['pop_enabled']) ? (int) $unit['pop_enabled'] : 0;
            if ($unit['channel'] === 'SNAPP' && $unit['order_item_id'] !== null) {
                $oiStmt = $this->db->prepare("SELECT shipping_type, pop_enabled FROM oms_snapp_order_items WHERE id = :id");
                $oiStmt->execute([':id' => (int) $unit['order_item_id']]);
                $oi = $oiStmt->fetch(PDO::FETCH_ASSOC);
                if ($oi) {
                    if (!empty($oi['shipping_type'])) $shippingType = strtoupper(trim((string) $oi['shipping_type']));
                    $popEnabled = (int) $oi['pop_enabled'];
                }
            }

            $fromState = $unit['state'];
            $movement = null;

            if ($shippingType === 'NORMAL') {
                if (!$batchConfirmed) {
                    throw new OmsValidationException('NORMAL orders transition to IN_TRANSIT_TO_SNAPP ONLY on explicit batch handover confirmation.');
                }
                $this->assertTransition($fromState, 'IN_TRANSIT_TO_SNAPP');
                $transitLoc = $vendorLocs['TRANSIT_TO_SNAPP'];
                $sku = $unit['shipped_sku'] ?: $unit['ordered_sku'];

                $movement = $this->ledgerService->move(
                    $sku,
                    null,
                    $transitLoc['id'],
                    1,
                    'NORMAL_HANDOVER',
                    "handover:{$idempotencyKey}",
                    $unitId,
                    null,
                    'NORMAL_HANDOVER',
                    $unit['order_number'] ?? (string) $unitId,
                    $actorId,
                    $note ?? 'Normal batch handover confirmed',
                    $actorSource,
                    false
                );

                $this->db->prepare(
                    "UPDATE oms_units
                     SET state = 'IN_TRANSIT_TO_SNAPP',
                         current_location_id = :loc,
                         handed_over_at = NOW()" . ($this->hasColumn('oms_units', 'dispatched_at') ? ", dispatched_at = COALESCE(dispatched_at, NOW())" : "") . "
                     WHERE id = :uid"
                )->execute([':loc' => $transitLoc['id'], ':uid' => $unitId]);

                $this->logStateTransition($unitId, $fromState, 'IN_TRANSIT_TO_SNAPP', 'BARCODE_SCAN', $handoverRef, $actorId, $actorSource, $note ?? 'Normal batch handover');
            } else {
                if ($shippingType === 'EXPRESS' && $popEnabled === 1) {
                    if ($popTimeout && !$popVerified) {
                        $this->assertTransition($fromState, 'HANDOVER_PENDING_VERIFICATION');
                        $this->db->prepare(
                            "UPDATE oms_units SET state = 'HANDOVER_PENDING_VERIFICATION' WHERE id = :uid"
                        )->execute([':uid' => $unitId]);
                        $this->logStateTransition($unitId, $fromState, 'HANDOVER_PENDING_VERIFICATION', 'BARCODE_SCAN', $handoverRef, $actorId, $actorSource, $note ?? 'verify-pop timed out');

                        return [
                            'idempotent_replay' => false,
                            'unit' => $this->getUnit($unitId),
                            'movement' => null,
                        ];
                    }
                    if (!$popVerified) {
                        throw new OmsValidationException('EXPRESS handover with pop_enabled=1 requires pop_verified=true (or pop_timeout=true).');
                    }
                }

                $this->assertTransition($fromState, 'WITH_COURIER');
                $returnTransitLoc = $vendorLocs['RETURN_TRANSIT'];

                $this->db->prepare(
                    "UPDATE oms_units
                     SET state = 'WITH_COURIER',
                         current_location_id = :loc,
                         handed_over_at = NOW()
                     WHERE id = :uid"
                )->execute([':loc' => $returnTransitLoc['id'], ':uid' => $unitId]);

                $this->logStateTransition($unitId, $fromState, 'WITH_COURIER', 'BARCODE_SCAN', $handoverRef, $actorId, $actorSource, $note ?? "Handed over to courier ({$shippingType})");
            }

            return [
                'idempotent_replay' => false,
                'unit' => $this->getUnit($unitId),
                'movement' => $movement,
            ];
        });
    }

    /**
     * Confirm Normal Consignment unit arrival at Snapp FBS warehouse (IN_TRANSIT_TO_SNAPP -> AT_FBS).
     */
    public function confirmFbsArrival(
        int $unitId,
        string $idempotencyKey,
        ?int $actorId = null,
        string $actorSource = 'SYSTEM',
        ?string $note = null
    ): array {
        $idempotencyKey = trim($idempotencyKey);
        if ($unitId <= 0 || $idempotencyKey === '') {
            throw new OmsValidationException('unit_id and idempotency_key are required.');
        }

        return OmsDb::transactional($this->db, function () use ($unitId, $idempotencyKey, $actorId, $actorSource, $note): array {
            $unit = $this->lockUnit($unitId);
            $ref = "FBS_ARRIVAL:{$idempotencyKey}";
            if ($this->hasStateLogRef($unitId, $ref)) {
                return ['idempotent_replay' => true, 'unit' => $unit];
            }

            $this->assertTransition($unit['state'], 'AT_FBS');

            $vendorId = (int) ($unit['vendor_id'] ?? 1);
            $vendorLocs = $this->locationService->ensureVendorLocations($vendorId);
            $transitLoc = $vendorLocs['TRANSIT_TO_SNAPP'];
            $fbsLoc = $vendorLocs['SNAPP_FBS'];
            $fromLocId = ((int) $unit['current_location_id'] === $transitLoc['id']) ? $transitLoc['id'] : null;

            $effectiveNote = $note !== null && trim($note) !== '' ? trim($note) : 'Unit confirmed AT_FBS';

            $movement = $this->ledgerService->move(
                $unit['ordered_sku'],
                $fromLocId,
                $fbsLoc['id'],
                1,
                'FBS_CONFIRMED',
                "fbs_arrival:{$idempotencyKey}",
                $unitId,
                null,
                'FBS_ARRIVAL',
                $unit['order_number'] ?? (string) $unitId,
                $actorId,
                $effectiveNote,
                $actorSource,
                false
            );

            $this->db->prepare(
                "UPDATE oms_units
                 SET state = 'AT_FBS',
                     current_location_id = :fbs,
                     fbs_entered_at = COALESCE(fbs_entered_at, NOW())
                 WHERE id = :uid"
            )->execute([':fbs' => $fbsLoc['id'], ':uid' => $unitId]);

            $this->logStateTransition($unitId, $unit['state'], 'AT_FBS', 'SNAPSHOT_RECON', $ref, $actorId, $actorSource, $effectiveNote);

            return ['idempotent_replay' => false, 'unit' => $this->getUnit($unitId), 'movement' => $movement];
        });
    }

    /**
     * Mark unit as DELIVERED.
     */
    public function markDelivered(int $unitId, string $idempotencyKey, ?int $actorId = null, string $actorSource = 'SNAPP_EVENT'): array
    {
        return OmsDb::transactional($this->db, function () use ($unitId, $idempotencyKey, $actorId, $actorSource): array {
            $unit = $this->lockUnit($unitId);
            $ref = "DELIVERED:{$idempotencyKey}";
            if ($this->hasStateLogRef($unitId, $ref)) {
                return ['idempotent_replay' => true, 'unit' => $unit];
            }
            $this->assertTransition($unit['state'], 'DELIVERED');

            $this->db->prepare("UPDATE oms_units SET state = 'DELIVERED' WHERE id = :uid")->execute([':uid' => $unitId]);
            $this->logStateTransition($unitId, $unit['state'], 'DELIVERED', 'SNAPP_EVENT', $ref, $actorId, $actorSource === 'SNAPP_EVENT' ? 'SYSTEM' : $actorSource, 'Order delivered');
            return ['idempotent_replay' => false, 'unit' => $this->getUnit($unitId)];
        });
    }

    /**
     * Mark unit as RETURN_REQUESTED.
     */
    public function markReturnRequested(int $unitId, string $idempotencyKey, ?int $actorId = null, ?string $note = null, string $actorSource = 'SYSTEM'): array
    {
        $idempotencyKey = trim($idempotencyKey);
        if ($unitId <= 0 || $idempotencyKey === '') {
            throw new OmsValidationException('unit_id and idempotency_key are required.');
        }

        return OmsDb::transactional($this->db, function () use ($unitId, $idempotencyKey, $actorId, $note, $actorSource): array {
            $unit = $this->lockUnit($unitId);
            $ref = "RET_REQ:{$idempotencyKey}";
            if ($this->hasStateLogRef($unitId, $ref)) {
                return ['idempotent_replay' => true, 'unit' => $unit];
            }
            $this->assertTransition($unit['state'], 'RETURN_REQUESTED');

            $this->db->prepare("UPDATE oms_units SET state = 'RETURN_REQUESTED' WHERE id = :uid")->execute([':uid' => $unitId]);
            $this->logStateTransition($unitId, $unit['state'], 'RETURN_REQUESTED', 'SNAPP_EVENT', $ref, $actorId, $actorSource, $note ?? 'Return requested');
            return ['idempotent_replay' => false, 'unit' => $this->getUnit($unitId)];
        });
    }

    /**
     * Handle Snapp RETURN_CONFIRMED event:
     * - Transitions unit to RETURNED_TO_SNAPP (NEVER adds to W1!)
     * - Sets requires_urgent_fbs_recall = 1 + enqueues alert if substitution_type !== 'NONE'
     */
    public function markReturnConfirmed(
        int $unitId,
        string $idempotencyKey,
        ?int $actorId = null,
        ?string $note = null,
        string $actorSource = 'SYSTEM'
    ): array {
        $idempotencyKey = trim($idempotencyKey);
        if ($unitId <= 0 || $idempotencyKey === '') {
            throw new OmsValidationException('unit_id and idempotency_key are required.');
        }

        return OmsDb::transactional($this->db, function () use (
            $unitId,
            $idempotencyKey,
            $actorId,
            $note,
            $actorSource
        ): array {
            $unit = $this->lockUnit($unitId);
            $ref = "RET_CONF:{$idempotencyKey}";
            if ($this->hasStateLogRef($unitId, $ref)) {
                return [
                    'idempotent_replay' => true,
                    'unit' => $unit,
                    'urgent_fbs_recall_alert' => ((int) $unit['requires_urgent_fbs_recall']) === 1,
                ];
            }

            $fromState = $unit['state'];
            $this->assertTransition($fromState, 'RETURNED_TO_SNAPP');

            $vendorId = (int) ($unit['vendor_id'] ?? 1);
            $vendorLocs = $this->locationService->ensureVendorLocations($vendorId);
            $transitLoc = $vendorLocs['TRANSIT_TO_SNAPP'];
            $fbsLoc = $vendorLocs['SNAPP_FBS'];

            // Move unit into SNAPP_FBS (on ordered_sku, since Snapp indexes FBS under ordered VPI/SKU).
            $fromLocId = ((int) $unit['current_location_id'] === $transitLoc['id']) ? $transitLoc['id'] : null;
            $movement = null;
            if ((int) $unit['current_location_id'] !== $fbsLoc['id']) {
                $movement = $this->ledgerService->move(
                    $unit['ordered_sku'],
                    $fromLocId,
                    $fbsLoc['id'],
                    1,
                    'FBS_CONFIRMED',
                    "ret_conf:{$idempotencyKey}",
                    $unitId,
                    null,
                    'RETURN_CONFIRMED',
                    $unit['order_number'] ?? (string) $unitId,
                    $actorId,
                    $note ?? 'Return confirmed by Snapp; held in SNAPP_FBS (never restocked to W1 before physical scan)',
                    $actorSource,
                    false
                );
            }

            $isSubstituted = ($unit['substitution_type'] !== 'NONE');
            $urgentRecall = $isSubstituted ? 1 : (int) $unit['requires_urgent_fbs_recall'];

            $this->db->prepare(
                "UPDATE oms_units
                 SET state = 'RETURNED_TO_SNAPP',
                     current_location_id = :fbs,
                     fbs_entered_at = COALESCE(fbs_entered_at, NOW()),
                     requires_urgent_fbs_recall = :urgent
                 WHERE id = :uid"
            )->execute([
                ':fbs' => $fbsLoc['id'],
                ':urgent' => $urgentRecall,
                ':uid' => $unitId,
            ]);

            $this->logStateTransition(
                $unitId,
                $fromState,
                'RETURNED_TO_SNAPP',
                'SNAPP_EVENT',
                $ref,
                $actorId,
                $actorSource,
                $isSubstituted
                    ? "URGENT_FBS_RECALL: substituted unit ({$unit['ordered_sku']} -> {$unit['shipped_sku']}) returned to Snapp"
                    : ($note ?? 'Return confirmed by Snapp')
            );

            if ($isSubstituted) {
                $this->outboxService->enqueue(
                    'SNAPP',
                    'URGENT_FBS_RECALL_ALERT',
                    "unit:{$unitId}",
                    [
                        'unit_id' => $unitId,
                        'vendor_id' => $vendorId,
                        'order_number' => $unit['order_number'],
                        'ordered_sku' => $unit['ordered_sku'],
                        'shipped_sku' => $unit['shipped_sku'],
                        'substitution_type' => $unit['substitution_type'],
                        'message' => 'CRITICAL: Substituted unit confirmed returned to Snapp FBS. Trigger immediate recall to prevent wrong-size resale!',
                    ],
                    "urgent_recall:{$unitId}:{$idempotencyKey}"
                );
            }

            return [
                'idempotent_replay' => false,
                'unit' => $this->getUnit($unitId),
                'movement' => $movement,
                'urgent_fbs_recall_alert' => $isSubstituted,
            ];
        });
    }

    /**
     * Physical shop return scan with condition routing, self-healing unrecorded substitution reconciliation,
     * and manager-gated agreed Pezhvak return reversal.
     */
    public function receivePhysicalReturn(array $params): array
    {
        $unitId = (int) ($params['unit_id'] ?? 0);
        $actualScannedSku = trim((string) ($params['actual_scanned_sku'] ?? ''));
        $condition = strtoupper(trim((string) ($params['condition'] ?? 'SALABLE')));
        $agreedPezhvakReturn = !empty($params['agreed_pezhvak_return']);
        $refundPezhvakFee = !empty($params['refund_pezhvak_fee']);
        $isManager = !empty($params['is_manager']);
        $actorId = isset($params['actor_id']) ? (int) $params['actor_id'] : null;
        $actorSource = strtoupper(trim((string) ($params['actor_source'] ?? 'PACHIN')));
        $idempotencyKey = trim((string) ($params['idempotency_key'] ?? ''));
        $note = isset($params['note']) ? trim((string) $params['note']) : null;
        $destLocationId = isset($params['destination_location_id']) && $params['destination_location_id'] !== '' ? (int) $params['destination_location_id'] : null;
        $destLocationCode = isset($params['destination_location_code']) ? trim((string) $params['destination_location_code']) : '';

        if ($unitId <= 0 || $actualScannedSku === '' || $idempotencyKey === '') {
            throw new OmsValidationException('شناسه واحد، بارکد اسکن‌شده و کلید یکتایی الزامی است.');
        }
        if (!in_array($condition, ['SALABLE', 'DAMAGED', 'QUARANTINE'], true)) {
            throw new OmsValidationException("وضعیت سلامت مرجوعی نامعتبر است: {$condition}");
        }
        if ($agreedPezhvakReturn && !$isManager) {
            throw new UnauthorizedManagerActionException('عودت توافقی به پژواک نیازمند تایید مدیر است.');
        }
        if ($agreedPezhvakReturn && $condition !== 'SALABLE') {
            throw new OmsValidationException('عودت توافقی به پژواک فقط برای مرجوعی سالم مجاز است.');
        }

        return OmsDb::transactional($this->db, function () use (
            $unitId,
            $actualScannedSku,
            $condition,
            $agreedPezhvakReturn,
            $refundPezhvakFee,
            $actorId,
            $actorSource,
            $idempotencyKey,
            $note,
            $destLocationId,
            $destLocationCode
        ): array {
            $unit = $this->lockUnit($unitId);
            $ref = "PHYS_RET:{$idempotencyKey}";

            if ($this->hasStateLogRef($unitId, $ref)) {
                return [
                    'idempotent_replay' => true,
                    'unit' => $unit,
                    'payable' => $this->findPayableByUnitId($unitId),
                ];
            }

            $fromState = $unit['state'];
            $isFoundLostUnit = in_array($fromState, ['LOST_SUSPECTED', 'CLAIM_REQUESTED', 'CLAIM_APPROVED', 'CLAIM_PAID'], true);

            if ($condition === 'DAMAGED') {
                $destLoc = $this->locationService->getByCode(OmsLocationService::CODE_W1_DAMAGED);
                $targetState = $isFoundLostUnit ? 'FOUND_RETURNED_W1' : 'RECEIVED_DAMAGED';
                $restockReason = $isFoundLostUnit ? 'FOUND_REVERSAL' : 'RETURN_RECEIVED_DAMAGED';
            } elseif ($condition === 'QUARANTINE') {
                $destLoc = $this->locationService->getByCode(OmsLocationService::CODE_W1_QC);
                $targetState = $isFoundLostUnit ? 'FOUND_RETURNED_W1' : 'RECEIVED_QC';
                $restockReason = $isFoundLostUnit ? 'FOUND_REVERSAL' : 'RETURN_RECEIVED_QC';
            } else {
                if ($agreedPezhvakReturn) {
                    $destLoc = $this->locationService->getByCode(OmsLocationService::CODE_W2);
                    $restockReason = $isFoundLostUnit ? 'FOUND_REVERSAL' : 'PEZH_AGREED_RETURN';
                } else {
                    if ($destLocationId !== null && $destLocationId > 0) {
                        $destLoc = $this->locationService->getById($destLocationId);
                    } elseif ($destLocationCode !== '') {
                        $destLoc = $this->locationService->getByCode($destLocationCode);
                    } else {
                        $destLoc = $this->locationService->getTopPrioritySellableLocation();
                    }
                    if ((int) $destLoc['is_sellable_online'] !== 1 || !empty($destLoc['is_out_of_orbit']) || !empty($destLoc['is_staging']) || (isset($destLoc['is_sellable']) && (int) $destLoc['is_sellable'] !== 1)) {
                        throw new OmsValidationException("انبار مقصد «{$destLoc['name']}» فعال/در مدار نیست.");
                    }
                    $restockReason = $isFoundLostUnit ? 'FOUND_REVERSAL' : 'RETURN_RECEIVED_W1';
                }
                $targetState = $isFoundLostUnit ? 'FOUND_RETURNED_W1' : 'RECEIVED_OK_W1';
            }

            $this->assertTransition($fromState, $targetState);

            $orderedSku = (string) $unit['ordered_sku'];
            $skusToLock = array_values(array_unique([$orderedSku, $actualScannedSku]));
            $locsToLock = [$destLoc['id'], (int) $unit['current_location_id']];
            OmsDb::lockSkusAndBalances($this->db, $skusToLock, $locsToLock);

            // Check whether current_location_id is a balance-tracked FBS/transit/unexplained/claim virtual pool
            $currLoc = $this->locationService->getById((int) $unit['current_location_id']);
            $hasVirtualPoolBalance = in_array($currLoc['location_type'], ['SNAPP_FBS', 'TRANSIT_OUT', 'UNEXPLAINED', 'CLAIM'], true);
            $virtualFromLocId = $hasVirtualPoolBalance ? $currLoc['id'] : null;

            $isSelfHealing = ($unit['substitution_type'] === 'NONE' && $actualScannedSku !== $orderedSku);
            $isKnownSubstituted = ($unit['substitution_type'] !== 'NONE' && $actualScannedSku === $unit['shipped_sku'] && $actualScannedSku !== $orderedSku);

            if ($unit['substitution_type'] !== 'NONE' && $actualScannedSku !== ($unit['shipped_sku'] ?: $orderedSku)) {
                throw new ReturnSkuMismatchException(
                    "کالای اسکن‌شده ({$actualScannedSku}) با کالای ارسالی ثبت‌شده (" . ($unit['shipped_sku'] ?: $orderedSku) . ") مطابقت ندارد.",
                    ['unit_id' => $unitId, 'expected' => $unit['shipped_sku'] ?: $orderedSku, 'scanned' => $actualScannedSku]
                );
            }

            $reconcileMovement = null;
            if ($isSelfHealing || $isKnownSubstituted) {
                // Close virtual FBS/return liability on ordered_sku and restock actualScannedSku into destination.
                if ($virtualFromLocId !== null) {
                    $reconcileMovement = $this->ledgerService->move(
                        $orderedSku,
                        $virtualFromLocId,
                        null,
                        1,
                        'SUBSTITUTION_RECONCILE',
                        "ret_reconcile:{$idempotencyKey}",
                        $unitId,
                        null,
                        'RETURN_RECONCILE',
                        $unit['order_number'] ?? (string) $unitId,
                        $actorId,
                        "Closed return/FBS liability on ordered SKU {$orderedSku}; physically scanned {$actualScannedSku}",
                        $actorSource,
                        false
                    );
                } else {
                    $reconcileMovement = $this->ledgerService->move(
                        $orderedSku,
                        null,
                        $currLoc['id'],
                        1,
                        'SUBSTITUTION_RECONCILE',
                        "ret_reconcile_audit:{$idempotencyKey}",
                        $unitId,
                        null,
                        'RETURN_RECONCILE',
                        $unit['order_number'] ?? (string) $unitId,
                        $actorId,
                        "Recorded unrecorded substitution audit ({$orderedSku} -> {$actualScannedSku})",
                        $actorSource,
                        false
                    );
                }

                $restockMovement = $this->ledgerService->move(
                    $actualScannedSku,
                    null,
                    $destLoc['id'],
                    1,
                    $restockReason,
                    "ret_restock:{$idempotencyKey}",
                    $unitId,
                    null,
                    'PHYSICAL_RETURN',
                    $unit['order_number'] ?? (string) $unitId,
                    $actorId,
                    $note ?? "Physical return restock of {$actualScannedSku} to {$destLoc['code']}",
                    $actorSource,
                    false
                );
            } else {
                $restockMovement = $this->ledgerService->move(
                    $actualScannedSku,
                    $virtualFromLocId,
                    $destLoc['id'],
                    1,
                    $restockReason,
                    "ret_restock:{$idempotencyKey}",
                    $unitId,
                    null,
                    'PHYSICAL_RETURN',
                    $unit['order_number'] ?? (string) $unitId,
                    $actorId,
                    $note ?? "Physical return restock of {$actualScannedSku} to {$destLoc['code']}",
                    $actorSource,
                    false
                );
            }

            $newSubType = $isSelfHealing ? 'POST_RETURN_FIXED' : $unit['substitution_type'];
            $newShippedSku = $isSelfHealing ? $actualScannedSku : ($unit['shipped_sku'] ?: $actualScannedSku);

            $this->db->prepare(
                "UPDATE oms_units
                 SET state = :state,
                     current_location_id = :dest_loc,
                     condition_status = :cond,
                     substitution_type = :sub_type,
                     shipped_sku = :shipped_sku,
                     requires_urgent_fbs_recall = 0
                 WHERE id = :uid"
            )->execute([
                ':state' => $targetState,
                ':dest_loc' => $destLoc['id'],
                ':cond' => $condition,
                ':sub_type' => $newSubType,
                ':shipped_sku' => $newShippedSku,
                ':uid' => $unitId,
            ]);

            if ($agreedPezhvakReturn) {
                $this->db->prepare(
                    "UPDATE oms_pezhvak_payables
                     SET status = 'REVERSED_BY_AGREEMENT',
                         return_fee_refunded = :fee_refunded,
                         settled_at = COALESCE(settled_at, NOW())
                     WHERE unit_id = :uid AND status = 'OPEN'"
                )->execute([
                    ':fee_refunded' => $refundPezhvakFee ? 1 : 0,
                    ':uid' => $unitId,
                ]);
                $revPayStmt = $this->db->prepare("SELECT id FROM oms_pezhvak_payables WHERE unit_id = :uid AND status = 'REVERSED_BY_AGREEMENT'");
                $revPayStmt->execute([':uid' => $unitId]);
                while ($revPid = $revPayStmt->fetchColumn()) {
                    PezhvakSettlementService::syncPayableRowToLedger($this->db, (int) $revPid);
                }
            }

            $this->logStateTransition(
                $unitId,
                $fromState,
                $targetState,
                'BARCODE_SCAN',
                $ref,
                $actorId,
                $actorSource,
                $isSelfHealing
                    ? "Self-healed unrecorded substitution: ordered {$orderedSku}, scanned {$actualScannedSku} -> {$destLoc['code']} (POST_RETURN_FIXED)"
                    : ($note ?? ($isFoundLostUnit
                        ? "Late physical return found & reversed from {$fromState} into {$destLoc['code']} ({$condition})"
                        : "Physical return received into {$destLoc['code']} ({$condition})"))
            );

            $reversedClaims = [];
            if ($isFoundLostUnit) {
                $reversedClaims = $this->reverseClaimsOnLatePhysicalReturn($unit, $actualScannedSku, $condition, $actorId, $note);
            }

            $matchedDiscrepancy = $this->autoMatchFbsDiscrepancyOnReturn($unit, $reversedClaims);

            foreach ($skusToLock as $s) {
                $this->outboxService->syncSkuPushTargets($s, true, OutboxService::PRIORITY_HIGH);
            }

            return [
                'idempotent_replay' => false,
                'self_healed' => $isSelfHealing,
                'found_reversed' => $isFoundLostUnit,
                'claim_reversed' => $reversedClaims,
                'matched_discrepancy' => $matchedDiscrepancy,
                'unit' => $this->getUnit($unitId),
                'restock_movement' => $restockMovement,
                'reconcile_movement' => $reconcileMovement,
                'payable' => $this->findPayableByUnitId($unitId),
            ];
        });
    }

    /**
     * Handle SnappShop order with item_origin = 'WAREHOUSE' (FBS Sale):
     * - NEVER deducts from W1, W3, or W2!
     * - Matches oldest AT_FBS (or RETURNED_TO_SNAPP fallback) unit via FIFO and transitions FBS_SOLD -> DELIVERED.
     */
    public function processFbsWarehouseSale(
        int $vendorId,
        string $orderedSku,
        string $orderNumber,
        string $idempotencyKey,
        bool $autoDeliver = true,
        ?int $actorId = null,
        string $actorSource = 'SYSTEM'
    ): array {
        $orderedSku = trim($orderedSku);
        $orderNumber = trim($orderNumber);
        $idempotencyKey = trim($idempotencyKey);

        if ($vendorId <= 0 || $orderedSku === '' || $orderNumber === '' || $idempotencyKey === '') {
            throw new OmsValidationException('vendor_id, ordered_sku, order_number, and idempotency_key are required.');
        }

        $fbsMoveKey = "fbs_sale:{$idempotencyKey}";

        return OmsDb::transactional($this->db, function () use (
            $vendorId,
            $orderedSku,
            $orderNumber,
            $idempotencyKey,
            $fbsMoveKey,
            $autoDeliver,
            $actorId,
            $actorSource
        ): array {
            $existingMov = $this->ledgerService->findByIdempotencyKey($fbsMoveKey, true);
            if ($existingMov !== null) {
                return [
                    'idempotent_replay' => true,
                    'unit' => $existingMov['unit_id'] ? $this->getUnit($existingMov['unit_id']) : null,
                    'movement' => $existingMov,
                ];
            }

            $vendorLocs = $this->locationService->ensureVendorLocations($vendorId);
            $fbsLoc = $vendorLocs['SNAPP_FBS'];

            // FIFO lock of oldest AT_FBS unit (falling back to RETURNED_TO_SNAPP)
            $uStmt = $this->db->prepare(
                "SELECT * FROM oms_units
                 WHERE vendor_id = :vid
                   AND ordered_sku = :sku
                   AND state IN ('AT_FBS', 'RETURNED_TO_SNAPP')
                 ORDER BY FIELD(state, 'AT_FBS', 'RETURNED_TO_SNAPP') ASC,
                          COALESCE(fbs_entered_at, created_at) ASC,
                          id ASC
                 LIMIT 1
                 FOR UPDATE"
            );
            $uStmt->execute([':vid' => $vendorId, ':sku' => $orderedSku]);
            $unit = $uStmt->fetch(PDO::FETCH_ASSOC);

            if (!$unit) {
                // Self-heal delayed WAREHOUSE sale webhooks when ACTIVE mode moved the unit into SNAPP_UNEXPLAINED
                $unexpStmt = $this->db->prepare(
                    "SELECT * FROM oms_units
                     WHERE vendor_id = :vid
                       AND ordered_sku = :sku
                       AND state = 'SNAPP_UNEXPLAINED'
                     ORDER BY COALESCE(fbs_entered_at, created_at) ASC, id ASC
                     LIMIT 1
                     FOR UPDATE"
                );
                $unexpStmt->execute([':vid' => $vendorId, ':sku' => $orderedSku]);
                $unexpUnit = $unexpStmt->fetch(PDO::FETCH_ASSOC);

                if ($unexpUnit) {
                    $unexpUid = (int) $unexpUnit['id'];
                    $unexpLoc = $vendorLocs['SNAPP_UNEXPLAINED'];
                    $fromUnexpLocId = ((int) $unexpUnit['current_location_id'] === $unexpLoc['id']) ? $unexpLoc['id'] : null;
                    $this->assertTransition('SNAPP_UNEXPLAINED', 'AT_FBS');

                    $this->ledgerService->move(
                        $orderedSku,
                        $fromUnexpLocId,
                        $fbsLoc['id'],
                        1,
                        'FBS_CONFIRMED',
                        "fbs_recover_unexp:{$idempotencyKey}",
                        $unexpUid,
                        null,
                        'FBS_SALE_RECOVERY',
                        $orderNumber,
                        $actorId,
                        "Recovered SNAPP_UNEXPLAINED unit #{$unexpUid} on delayed WAREHOUSE sale {$orderNumber}",
                        $actorSource,
                        false
                    );

                    $this->db->prepare(
                        "UPDATE oms_units SET state = 'AT_FBS', current_location_id = :fbs WHERE id = :uid"
                    )->execute([':fbs' => $fbsLoc['id'], ':uid' => $unexpUid]);

                    $this->logStateTransition(
                        $unexpUid,
                        'SNAPP_UNEXPLAINED',
                        'AT_FBS',
                        'SNAPP_EVENT',
                        "FBS_RECOVER:{$idempotencyKey}",
                        $actorId,
                        $actorSource,
                        "Recovered on delayed WAREHOUSE sale {$orderNumber}"
                    );

                    // Quietly close/decrement matching open negative discrepancy
                    $this->resolveOrDecrementDiscrepancy($vendorId, $orderedSku, $unexpUid, 'RESOLVED', "Auto-resolved by delayed WAREHOUSE sale {$orderNumber}");
                    $unit = $this->lockUnit($unexpUid);
                }
            }

            if (!$unit) {
                throw new OmsNotFoundException(
                    "No AT_FBS or RETURNED_TO_SNAPP unit available for FIFO FBS sale (vendor={$vendorId}, sku={$orderedSku}).",
                    ['vendor_id' => $vendorId, 'ordered_sku' => $orderedSku]
                );
            }

            $unitId = (int) $unit['id'];
            $fromState = (string) $unit['state'];
            $this->assertTransition($fromState, 'FBS_SOLD');

            $movement = $this->ledgerService->move(
                $orderedSku,
                $fbsLoc['id'],
                null,
                1,
                'FBS_SOLD',
                $fbsMoveKey,
                $unitId,
                null,
                'FBS_SALE',
                $orderNumber,
                $actorId,
                "FBS warehouse sale for order {$orderNumber} (never deducts W1/W3/W2)",
                $actorSource,
                false
            );

            $finalState = $autoDeliver ? 'DELIVERED' : 'FBS_SOLD';
            $this->db->prepare("UPDATE oms_units SET state = 'FBS_SOLD' WHERE id = :uid")->execute([':uid' => $unitId]);
            $this->logStateTransition($unitId, $fromState, 'FBS_SOLD', 'SNAPP_EVENT', "FBS_SOLD:{$idempotencyKey}", $actorId, $actorSource, "Matched FIFO for FBS order {$orderNumber}");

            if ($autoDeliver) {
                $this->assertTransition('FBS_SOLD', 'DELIVERED');
                $this->db->prepare("UPDATE oms_units SET state = 'DELIVERED' WHERE id = :uid")->execute([':uid' => $unitId]);
                $this->logStateTransition($unitId, 'FBS_SOLD', 'DELIVERED', 'SNAPP_EVENT', "FBS_DELIV:{$idempotencyKey}", $actorId, $actorSource, "FBS order {$orderNumber} delivered");
            }

            return [
                'idempotent_replay' => false,
                'unit' => $this->getUnit($unitId),
                'movement' => $movement,
            ];
        });
    }

    /**
     * Consume $qty units from Snapp FBS via FIFO (AT_FBS -> RETURNED_TO_SNAPP) for
     * item_origin = 'WAREHOUSE' orders. Never touches W1, W3, or W2.
     */
    public function consumeFbsOrderFifo(
        int $vendorId,
        string $orderedSku,
        string $orderNumber,
        int $qty,
        string $idempotencyKey,
        bool $autoDeliver = true,
        ?int $actorId = null,
        string $actorSource = 'SYSTEM'
    ): array {
        if ($qty <= 0) {
            throw new OmsValidationException('qty must be greater than 0 for FBS FIFO consumption.');
        }

        return OmsDb::transactional($this->db, function () use (
            $vendorId,
            $orderedSku,
            $orderNumber,
            $qty,
            $idempotencyKey,
            $autoDeliver,
            $actorId,
            $actorSource
        ): array {
            $units = [];
            $movements = [];
            $allReplays = true;

            for ($i = 0; $i < $qty; $i++) {
                $res = $this->processFbsWarehouseSale(
                    $vendorId,
                    $orderedSku,
                    $orderNumber,
                    "{$idempotencyKey}:u{$i}",
                    $autoDeliver,
                    $actorId,
                    $actorSource
                );
                if (empty($res['idempotent_replay'])) {
                    $allReplays = false;
                }
                if (!empty($res['unit'])) {
                    $units[] = $res['unit'];
                }
                if (!empty($res['movement'])) {
                    $movements[] = $res['movement'];
                }
            }

            return [
                'idempotent_replay' => $allReplays,
                'qty' => $qty,
                'units' => $units,
                'movements' => $movements,
            ];
        });
    }

    public function getUnit(int $unitId): array
    {
        $stmt = $this->db->prepare("SELECT * FROM oms_units WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $unitId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new OmsNotFoundException("OMS unit not found: {$unitId}");
        }
        $row['id'] = (int) $row['id'];
        $row['vendor_id'] = $row['vendor_id'] !== null ? (int) $row['vendor_id'] : null;
        $row['order_item_id'] = $row['order_item_id'] !== null ? (int) $row['order_item_id'] : null;
        $row['reservation_id'] = $row['reservation_id'] !== null ? (int) $row['reservation_id'] : null;
        $row['source_location_id'] = $row['source_location_id'] !== null ? (int) $row['source_location_id'] : null;
        $row['current_location_id'] = (int) $row['current_location_id'];
        $row['requires_urgent_fbs_recall'] = (int) $row['requires_urgent_fbs_recall'];
        return $row;
    }

    public function findPayableByUnitId(int $unitId): ?array
    {
        $stmt = $this->db->prepare("SELECT * FROM oms_pezhvak_payables WHERE unit_id = :uid LIMIT 1");
        $stmt->execute([':uid' => $unitId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private function lockUnit(int $unitId): array
    {
        $stmt = $this->db->prepare("SELECT * FROM oms_units WHERE id = :id FOR UPDATE");
        $stmt->execute([':id' => $unitId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new OmsNotFoundException("OMS unit not found: {$unitId}");
        }
        return $row;
    }

    private function assertTransition(string $fromState, string $toState): void
    {
        $allowed = self::ALLOWED_TRANSITIONS[$fromState] ?? [];
        if (!in_array($toState, $allowed, true)) {
            throw new InvalidStateTransitionException(
                "تغییر وضعیت از «{$fromState}» به «{$toState}» مجاز نیست.",
                ['from_state' => $fromState, 'to_state' => $toState, 'allowed' => $allowed]
            );
        }
    }

    private function createPezhvakPayable(
        ?int $vendorId,
        int $unitId,
        string $sku,
        float $baseCost,
        string $pricingBasis
    ): array {
        if (!in_array($pricingBasis, ['CONTRACT_BASE', 'EXIT_PRICE_PRE_DISCOUNT', 'EXIT_PRICE_POST_DISCOUNT'], true)) {
            $pricingBasis = 'CONTRACT_BASE';
        }

        $feeRate = self::DEFAULT_PEZH_FEE_RATE;
        if ($vendorId !== null) {
            $vStmt = $this->db->prepare("SELECT store_commission_percent FROM oms_vendors WHERE id = :vid LIMIT 1");
            $vStmt->execute([':vid' => $vendorId]);
            $pct = $vStmt->fetchColumn();
            if ($pct !== false && (float) $pct >= 0) {
                $feeRate = round(((float) $pct) / 100, 4);
            }
        }

        $baseRounded = round($baseCost, 0);
        $feeAmount = round($baseRounded * $feeRate, 0);
        $totalPayable = $baseRounded + $feeAmount;

        $stmt = $this->db->prepare(
            "INSERT INTO oms_pezhvak_payables
                (vendor_id, unit_id, sku, base_cost, fee_rate, fee_amount, total_payable, pricing_basis, status)
             VALUES
                (:vendor_id, :unit_id, :sku, :base_cost, :fee_rate, :fee_amount, :total_payable, :pricing_basis, 'OPEN')"
        );
        $stmt->execute([
            ':vendor_id' => $vendorId,
            ':unit_id' => $unitId,
            ':sku' => $sku,
            ':base_cost' => (string) $baseRounded,
            ':fee_rate' => number_format($feeRate, 4, '.', ''),
            ':fee_amount' => (string) $feeAmount,
            ':total_payable' => (string) $totalPayable,
            ':pricing_basis' => $pricingBasis,
        ]);

        $payableId = (int) $this->db->lastInsertId();
        if ($payableId > 0) {
            PezhvakSettlementService::syncPayableRowToLedger($this->db, $payableId);
        }

        return $this->findPayableByUnitId($unitId);
    }

    private function applyLabelInternal(
        int $unitId,
        string $newLabelSerial,
        ?int $actorId,
        string $actorSource,
        ?string $refKey
    ): ?string {
        $unit = $this->lockUnit($unitId);
        $voidedLabel = null;

        if ($unit['label_status'] === 'ACTIVE' && $unit['label_serial'] === $newLabelSerial) {
            return null;
        }

        if ($unit['label_status'] === 'ACTIVE' && $unit['label_serial'] !== null) {
            $voidedLabel = (string) $unit['label_serial'];
            $this->db->prepare(
                "UPDATE oms_units SET label_status = 'VOID', active_label_serial = NULL WHERE id = :uid"
            )->execute([':uid' => $unitId]);

            $this->logStateTransition(
                $unitId,
                $unit['state'],
                $unit['state'],
                'BARCODE_SCAN',
                $refKey,
                $actorId,
                $actorSource,
                "LABEL_VOID:{$voidedLabel}"
            );
        }

        try {
            $this->db->prepare(
                "UPDATE oms_units
                 SET label_serial = :lbl,
                     label_status = 'ACTIVE',
                     active_label_serial = :active_lbl
                 WHERE id = :uid"
            )->execute([
                ':lbl' => $newLabelSerial,
                ':active_lbl' => $newLabelSerial,
                ':uid' => $unitId,
            ]);
        } catch (PDOException $e) {
            if (OmsDb::isDuplicateKeyException($e)) {
                throw new DuplicateLabelException(
                    "Active label serial '{$newLabelSerial}' is already assigned to another unit.",
                    ['label_serial' => $newLabelSerial]
                );
            }
            throw $e;
        }

        $this->logStateTransition(
            $unitId,
            $unit['state'],
            $unit['state'],
            'BARCODE_SCAN',
            $refKey,
            $actorId,
            $actorSource,
            "LABEL_ACTIVE:{$newLabelSerial}"
        );

        return $voidedLabel;
    }

    private function logStateTransition(
        int $unitId,
        ?string $fromState,
        string $toState,
        string $triggerSource,
        ?string $refId,
        ?int $actorId,
        string $actorSource,
        ?string $note
    ): void {
        $stmt = $this->db->prepare(
            "INSERT INTO oms_unit_state_logs
                (unit_id, from_state, to_state, trigger_source, ref_id, actor_id, actor_source, note)
             VALUES
                (:uid, :from_st, :to_st, :trig, :ref, :actor, :asrc, :note)"
        );
        $stmt->execute([
            ':uid' => $unitId,
            ':from_st' => $fromState,
            ':to_st' => $toState,
            ':trig' => $triggerSource,
            ':ref' => $refId,
            ':actor' => $actorId,
            ':asrc' => in_array($actorSource, ['PACHIN', 'WP', 'SYSTEM'], true) ? $actorSource : 'PACHIN',
            ':note' => $note !== null ? mb_substr($note, 0, 255, 'UTF-8') : null,
        ]);
    }

    private function hasStateLogRef(int $unitId, string $refId): bool
    {
        $stmt = $this->db->prepare(
            "SELECT 1 FROM oms_unit_state_logs WHERE unit_id = :uid AND ref_id = :ref LIMIT 1 FOR UPDATE"
        );
        $stmt->execute([':uid' => $unitId, ':ref' => $refId]);
        return (bool) $stmt->fetchColumn();
    }

    private function hasColumn(string $table, string $column): bool
    {
        static $cache = [];
        $key = $table . '.' . $column;
        if (isset($cache[$key])) {
            return $cache[$key];
        }
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tbl AND COLUMN_NAME = :col"
        );
        $stmt->execute([':tbl' => $table, ':col' => $column]);
        return $cache[$key] = ((int) $stmt->fetchColumn()) > 0;
    }

    private function reverseClaimsOnLatePhysicalReturn(
        array $unit,
        string $actualScannedSku,
        string $condition,
        ?int $actorId,
        ?string $note
    ): array {
        $unitId = (int) $unit['id'];
        $stmt = $this->db->prepare(
            "SELECT * FROM oms_claims
             WHERE unit_id = :uid AND status IN ('REQUESTED', 'APPROVED', 'PAID')
             ORDER BY id ASC
             FOR UPDATE"
        );
        $stmt->execute([':uid' => $unitId]);
        $claims = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($claims)) {
            return [];
        }

        $hasRevCols = $this->hasColumn('oms_claims', 'reversed_at');
        $hasResCols = $this->hasColumn('oms_fbs_discrepancies', 'resolved_at');
        $reversed = [];

        foreach ($claims as $claim) {
            $claimId = (int) $claim['id'];
            $prevStatus = (string) $claim['status'];
            $reasonNote = $note ?: "Physical unit #{$unitId} arrived and scanned at Station 3; claim reversed from {$prevStatus}";

            if ($hasRevCols) {
                $this->db->prepare(
                    "UPDATE oms_claims
                     SET status = 'REVERSED_FOUND',
                         reversed_by = :aid,
                         reversed_at = NOW(),
                         decision_note = :dnote
                     WHERE id = :cid"
                )->execute([':aid' => $actorId, ':dnote' => mb_substr($reasonNote, 0, 255, 'UTF-8'), ':cid' => $claimId]);
            } else {
                $this->db->prepare("UPDATE oms_claims SET status = 'REVERSED_FOUND' WHERE id = :cid")
                    ->execute([':cid' => $claimId]);
            }

            if (!empty($claim['discrepancy_id'])) {
                $did = (int) $claim['discrepancy_id'];
                if ($hasResCols) {
                    $this->db->prepare(
                        "UPDATE oms_fbs_discrepancies
                         SET status = 'MATCHED_RETURN',
                             delta = 0,
                             matched_unit_id = :uid,
                             resolved_at = NOW(),
                             resolution_note = :rnote
                         WHERE id = :did"
                    )->execute([':uid' => $unitId, ':rnote' => "Closed via late physical return of unit #{$unitId}", ':did' => $did]);
                } else {
                    $this->db->prepare(
                        "UPDATE oms_fbs_discrepancies SET status = 'MATCHED_RETURN', delta = 0, matched_unit_id = :uid WHERE id = :did"
                    )->execute([':uid' => $unitId, ':did' => $did]);
                }
            }

            // ONLY emit a Berelian reversal accounting event if the claim had already been APPROVED or PAID
            $needsBerelianReversal = in_array($prevStatus, ['APPROVED', 'PAID'], true);
            if ($needsBerelianReversal) {
                $this->outboxService->enqueue(
                    'BERELIAN',
                    'CLAIM_REVERSAL',
                    "claim:{$claimId}",
                    [
                        'claim_id' => $claimId,
                        'vendor_id' => (int) $claim['vendor_id'],
                        'unit_id' => $unitId,
                        'previous_claim_status' => $prevStatus,
                        'amount_claimed' => $claim['amount_claimed'],
                        'amount_approved' => $claim['amount_approved'],
                        'amount_paid' => $claim['amount_paid'],
                        'actual_scanned_sku' => $actualScannedSku,
                        'condition' => $condition,
                        'reversed_at' => date('Y-m-d H:i:s'),
                    ],
                    "berelian_claim_reversal:{$claimId}",
                    null,
                    OutboxService::PRIORITY_HIGH
                );
            }

            $reversed[] = [
                'claim_id' => $claimId,
                'previous_status' => $prevStatus,
                'new_status' => 'REVERSED_FOUND',
                'berelian_reversal_queued' => $needsBerelianReversal,
            ];
        }

        return $reversed;
    }

    private function autoMatchFbsDiscrepancyOnReturn(array $unit, array $reversedClaims): ?array
    {
        if (empty($unit['vendor_id'])) {
            return null;
        }
        $vendorId = (int) $unit['vendor_id'];
        $unitId = (int) $unit['id'];
        $sku = (string) $unit['ordered_sku'];

        // Try direct unit match first, then vendor+vpi/sku match on negative open/lost discrepancies
        $disc = null;
        $byUnit = $this->db->prepare(
            "SELECT * FROM oms_fbs_discrepancies
             WHERE vendor_id = :vid
               AND matched_unit_id = :uid
               AND status IN ('PENDING_STABILIZATION', 'OPEN', 'LOST_SUSPECTED')
             ORDER BY id ASC
             LIMIT 1
             FOR UPDATE"
        );
        $byUnit->execute([':vid' => $vendorId, ':uid' => $unitId]);
        $disc = $byUnit->fetch(PDO::FETCH_ASSOC);

        if (!$disc) {
            $vpi = null;
            if (!empty($unit['order_item_id'])) {
                $oiStmt = $this->db->prepare("SELECT vendor_product_info_id FROM oms_snapp_order_items WHERE id = :id LIMIT 1");
                $oiStmt->execute([':id' => (int) $unit['order_item_id']]);
                $vpi = $oiStmt->fetchColumn() ?: null;
            }
            if ($vpi !== null && strpos((string) $vpi, 'ADHOC:') !== 0) {
                $byVpi = $this->db->prepare(
                    "SELECT * FROM oms_fbs_discrepancies
                     WHERE vendor_id = :vid
                       AND vendor_product_info_id = :vpi
                       AND delta < 0
                       AND status IN ('PENDING_STABILIZATION', 'OPEN', 'LOST_SUSPECTED')
                     ORDER BY FIELD(status, 'LOST_SUSPECTED', 'OPEN', 'PENDING_STABILIZATION'), id ASC
                     LIMIT 1
                     FOR UPDATE"
                );
                $byVpi->execute([':vid' => $vendorId, ':vpi' => (string) $vpi]);
                $disc = $byVpi->fetch(PDO::FETCH_ASSOC);
            }
        }

        if (!$disc) {
            $bySku = $this->db->prepare(
                "SELECT * FROM oms_fbs_discrepancies
                 WHERE vendor_id = :vid
                   AND local_sku = :sku
                   AND delta < 0
                   AND status IN ('PENDING_STABILIZATION', 'OPEN', 'LOST_SUSPECTED')
                 ORDER BY FIELD(status, 'LOST_SUSPECTED', 'OPEN', 'PENDING_STABILIZATION'), id ASC
                 LIMIT 1
                 FOR UPDATE"
            );
            $bySku->execute([':vid' => $vendorId, ':sku' => $sku]);
            $disc = $bySku->fetch(PDO::FETCH_ASSOC);
        }

        if (!$disc) {
            return null;
        }

        return $this->applyDiscrepancyReturnClose(
            $disc,
            $unitId,
            'MATCHED_RETURN',
            "Matched by physical return scan of unit #{$unitId}"
        );
    }

    private function resolveOrDecrementDiscrepancy(
        int $vendorId,
        string $sku,
        int $unitId,
        string $targetClosedStatus,
        string $note
    ): ?array {
        $stmt = $this->db->prepare(
            "SELECT * FROM oms_fbs_discrepancies
             WHERE vendor_id = :vid
               AND local_sku = :sku
               AND delta < 0
               AND status IN ('PENDING_STABILIZATION', 'OPEN')
             ORDER BY (matched_unit_id = :uid) DESC, id ASC
             LIMIT 1
             FOR UPDATE"
        );
        $stmt->execute([':vid' => $vendorId, ':sku' => $sku, ':uid' => $unitId]);
        $disc = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$disc) {
            return null;
        }

        return $this->applyDiscrepancyReturnClose($disc, $unitId, $targetClosedStatus, $note);
    }

    private function applyDiscrepancyReturnClose(
        array $disc,
        int $unitId,
        string $closedStatus,
        string $note
    ): array {
        $discId = (int) $disc['id'];
        $delta = (int) $disc['delta'];
        $hasResCols = $this->hasColumn('oms_fbs_discrepancies', 'resolved_at');

        if ($delta >= -1) {
            if ($hasResCols) {
                $this->db->prepare(
                    "UPDATE oms_fbs_discrepancies
                     SET status = :st,
                         delta = 0,
                         matched_unit_id = COALESCE(matched_unit_id, :uid),
                         resolved_at = NOW(),
                         resolution_note = :rnote
                     WHERE id = :id"
                )->execute([
                    ':st' => $closedStatus,
                    ':uid' => $unitId,
                    ':rnote' => mb_substr($note, 0, 255, 'UTF-8'),
                    ':id' => $discId,
                ]);
            } else {
                $this->db->prepare(
                    "UPDATE oms_fbs_discrepancies
                     SET status = :st, delta = 0, matched_unit_id = COALESCE(matched_unit_id, :uid)
                     WHERE id = :id"
                )->execute([':st' => $closedStatus, ':uid' => $unitId, ':id' => $discId]);
            }
        } else {
            $newDelta = $delta + 1;
            if ($hasResCols) {
                $this->db->prepare(
                    "UPDATE oms_fbs_discrepancies
                     SET delta = :d,
                         matched_unit_id = COALESCE(matched_unit_id, :uid),
                         resolution_note = :rnote
                     WHERE id = :id"
                )->execute([
                    ':d' => $newDelta,
                    ':uid' => $unitId,
                    ':rnote' => mb_substr($note . " (remaining delta {$newDelta})", 0, 255, 'UTF-8'),
                    ':id' => $discId,
                ]);
            } else {
                $this->db->prepare(
                    "UPDATE oms_fbs_discrepancies
                     SET delta = :d, matched_unit_id = COALESCE(matched_unit_id, :uid)
                     WHERE id = :id"
                )->execute([':d' => $newDelta, ':uid' => $unitId, ':id' => $discId]);
            }
        }

        $sel = $this->db->prepare("SELECT * FROM oms_fbs_discrepancies WHERE id = :id");
        $sel->execute([':id' => $discId]);
        return $sel->fetch(PDO::FETCH_ASSOC) ?: $disc;
    }
}
