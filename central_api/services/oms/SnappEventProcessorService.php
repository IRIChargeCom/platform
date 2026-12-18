<?php
/**
 * SnappEventProcessorService
 *
 * Orchestrates Phase 3 SnappShop -> central_api ingestion:
 * - Idempotent ingestion via SnappInboxService (UNIQUE(vendor_id, event_id))
 * - Strict VPI resolution via oms_snapp_vpi_map(vendor_id, vendor_product_info_id) (never trusts sku=null)
 * - Dead-letter quarantine & replay for unmapped VPIs
 * - Out-of-order CANCELLATION Tombstone guard (CANCELLED_PRE_PICK)
 * - item_origin safety: VENDOR (CONFIRMED), WAREHOUSE (FBS FIFO), UNKNOWN (TENTATIVE_PENDING_ORIGIN)
 * - order-details promotion (VENDOR -> CONFIRMED) or release + FBS FIFO (WAREHOUSE)
 * - CANCELLATION & RETURN_CONFIRMED lifecycle guards via UnitLifecycleService
 */

require_once __DIR__ . '/OmsDb.php';
require_once __DIR__ . '/OmsExceptions.php';
require_once __DIR__ . '/OmsLocationService.php';
require_once __DIR__ . '/SnappInboxService.php';
require_once __DIR__ . '/AllocationService.php';
require_once __DIR__ . '/UnitLifecycleService.php';
require_once __DIR__ . '/OutboxService.php';

class SnappEventProcessorService
{
    private PDO $db;
    private SnappInboxService $inbox;
    private AllocationService $alloc;
    private UnitLifecycleService $lifecycle;
    private OmsLocationService $locations;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->inbox = new SnappInboxService($db);
        $this->alloc = new AllocationService($db);
        $this->lifecycle = new UnitLifecycleService($db);
        $this->locations = new OmsLocationService($db);
    }

    public function ingestAndProcessBatch(array $events): array
    {
        $results = [];
        $counts = [
            'total' => 0,
            'processed' => 0,
            'ignored_duplicate' => 0,
            'dead_letter' => 0,
        ];

        foreach ($events as $ev) {
            if (!is_array($ev)) {
                continue;
            }
            $counts['total']++;
            $res = $this->ingestAndProcessEvent($ev);
            $results[] = $res;

            $st = $res['status'] ?? '';
            if ($st === 'PROCESSED') {
                $counts['processed']++;
            } elseif ($st === 'IGNORED_DUPLICATE') {
                $counts['ignored_duplicate']++;
            } elseif ($st === 'DEAD_LETTER') {
                $counts['dead_letter']++;
            }
        }

        return [
            'counts' => $counts,
            'results' => $results,
        ];
    }

    public function ingestAndProcessEvent(array $rawEvent): array
    {
        $vendorId = $this->inbox->resolveVendorId($rawEvent['vendor_id'] ?? ($rawEvent['vendor_code'] ?? 0));
        $eventId = trim((string) ($rawEvent['event_id'] ?? $rawEvent['uuid'] ?? $rawEvent['id'] ?? ''));
        $eventType = strtoupper(trim((string) ($rawEvent['event_type'] ?? $rawEvent['type'] ?? '')));

        $payload = is_array($rawEvent['payload'] ?? null) ? $rawEvent['payload'] : $rawEvent;
        if ($eventType === '' && !empty($payload['event_type'])) {
            $eventType = strtoupper(trim((string) $payload['event_type']));
        }
        if ($eventId === '' && !empty($payload['uuid'])) {
            $eventId = trim((string) $payload['uuid']);
        }

        $orderNumRaw = $rawEvent['order_number'] ?? ($payload['order_number'] ?? ($payload['order']['order_number'] ?? null));
        $orderNumber = ($orderNumRaw !== null && trim((string) $orderNumRaw) !== '') ? trim((string) $orderNumRaw) : null;
        $occurredAt = $rawEvent['occurred_at'] ?? ($rawEvent['event_at'] ?? ($payload['event_at'] ?? null));

        $ingest = $this->inbox->ingestRawEvent($vendorId, $eventId, $eventType, $orderNumber, $payload, $occurredAt);
        if (!empty($ingest['duplicate'])) {
            return [
                'status' => 'IGNORED_DUPLICATE',
                'duplicate' => true,
                'raw_event_id' => (int) $ingest['id'],
                'vendor_id' => $vendorId,
                'event_id' => (string) $ingest['event_id'],
                'event_type' => $eventType,
                'order_number' => $orderNumber,
            ];
        }

        return $this->processRawEventById((int) $ingest['id']);
    }

    public function replayDeadLetter(int $rawEventId): array
    {
        if ($rawEventId <= 0) {
            throw new OmsValidationException('Valid dead-letter event id is required.');
        }

        $row = $this->inbox->getRawEventById($rawEventId);
        if (!$row) {
            throw new OmsNotFoundException("Snapp raw event not found: {$rawEventId}");
        }

        if ($row['status'] === 'PROCESSED') {
            return [
                'idempotent_replay' => true,
                'status' => 'PROCESSED',
                'raw_event_id' => $rawEventId,
                'vendor_id' => (int) $row['vendor_id'],
                'event_id' => $row['event_id'],
                'order_number' => $row['order_number'],
            ];
        }

        if (!in_array($row['status'], ['DEAD_LETTER', 'PENDING'], true)) {
            throw new InvalidStateTransitionException(
                "Event #{$rawEventId} in status {$row['status']} cannot be replayed.",
                ['raw_event_id' => $rawEventId, 'status' => $row['status']]
            );
        }

        $this->inbox->markEventStatus($rawEventId, 'PENDING', null);
        return $this->processRawEventById($rawEventId);
    }

    /**
     * Enrich/resolve item_origin and shipping_type when GET /vendors/{vendor_id}/orders/{order_number}
     * arrives: promotes TENTATIVE_PENDING_ORIGIN -> CONFIRMED (VENDOR) or releases & runs FBS FIFO (WAREHOUSE).
     */
    public function processOrderDetails(array $details): array
    {
        $vendorId = $this->inbox->resolveVendorId($details['vendor_id'] ?? ($details['vendor_code'] ?? 0));
        $orderNumber = trim((string) ($details['order_number'] ?? ''));
        if ($orderNumber === '') {
            throw new OmsValidationException('order_number is required for order-details processing.');
        }

        $orderOrigin = self::normalizeItemOrigin($details['item_origin'] ?? 'UNKNOWN');
        $orderShipType = isset($details['delivery_type']) || isset($details['shipping_type'])
            ? self::normalizeShippingType($details['shipping_type'] ?? $details['delivery_type'])
            : null;
        $detailItems = is_array($details['items'] ?? null) ? $details['items'] : [];

            $txOut = OmsDb::transactional($this->db, function () use (
                $vendorId,
                $orderNumber,
                $orderOrigin,
                $orderShipType,
                $detailItems
            ): array {
            $stmt = $this->db->prepare(
                "SELECT * FROM oms_snapp_order_items
                 WHERE vendor_id = :vid AND order_number = :onum
                 ORDER BY id ASC
                 FOR UPDATE"
            );
            $stmt->execute([':vid' => $vendorId, ':onum' => $orderNumber]);
            $orderItems = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if (empty($orderItems)) {
                return [
                    'status' => 'NO_ORDER_ITEMS',
                    'vendor_id' => $vendorId,
                    'order_number' => $orderNumber,
                    'item_origin' => $orderOrigin,
                    'processed_items' => [],
                ];
            }

            $detailByKey = [];
            foreach ($detailItems as $di) {
                if (!is_array($di)) {
                    continue;
                }
                $kExt = trim((string) ($di['external_item_id'] ?? $di['item_id'] ?? $di['id'] ?? ''));
                $kVpi = trim((string) ($di['vendor_product_info_id'] ?? ''));
                if ($kExt !== '') {
                    $detailByKey['ext:' . $kExt] = $di;
                }
                if ($kVpi !== '') {
                    $detailByKey['vpi:' . $kVpi] = $di;
                }
            }

            $updStmt = $this->db->prepare(
                "UPDATE oms_snapp_order_items
                 SET item_origin = IF(:origin <> 'UNKNOWN', :origin_set, item_origin),
                     shipping_type = COALESCE(:ship_type, shipping_type)
                 WHERE id = :id"
            );

            $processedItems = [];
            foreach ($orderItems as $oi) {
                $oiId = (int) $oi['id'];
                $extId = (string) $oi['external_item_id'];
                $vpi = (string) $oi['vendor_product_info_id'];
                $matchedDetail = $detailByKey['ext:' . $extId] ?? ($detailByKey['vpi:' . $vpi] ?? null);

                $effectiveOrigin = $matchedDetail && isset($matchedDetail['item_origin'])
                    ? self::normalizeItemOrigin($matchedDetail['item_origin'])
                    : $orderOrigin;
                $effectiveShipType = $matchedDetail && (isset($matchedDetail['shipping_type']) || isset($matchedDetail['delivery_type']))
                    ? self::normalizeShippingType($matchedDetail['shipping_type'] ?? $matchedDetail['delivery_type'])
                    : $orderShipType;

                $updStmt->execute([
                    ':origin' => $effectiveOrigin,
                    ':origin_set' => $effectiveOrigin,
                    ':ship_type' => $effectiveShipType,
                    ':id' => $oiId,
                ]);

                $detDeliveryTime = self::extractDeliveryTime($details);
                if ($detDeliveryTime !== '' && $this->omsUnitsHasColumn('delivery_time')) {
                    $this->db->prepare("UPDATE oms_snapp_order_items SET delivery_time = :dt WHERE id = :id")
                        ->execute([':dt' => $detDeliveryTime, ':id' => $oiId]);
                    $this->db->prepare(
                        "UPDATE oms_units SET delivery_time = :dt, shipping_type = COALESCE(:st, shipping_type) WHERE order_item_id = :oid"
                    )->execute([':dt' => $detDeliveryTime, ':st' => $effectiveShipType, ':oid' => $oiId]);
                }

                $itemOutcome = [
                    'order_item_id' => $oiId,
                    'external_item_id' => $extId,
                    'ordered_sku' => $oi['ordered_sku'],
                    'item_origin' => $effectiveOrigin,
                ];

                if ($effectiveOrigin === 'VENDOR') {
                    $promo = $this->alloc->confirmTentativeReservationsForOrderItem(
                        $oiId,
                        "order_details_confirm:{$vendorId}:{$orderNumber}:{$oiId}"
                    );
                    $itemOutcome['action'] = 'CONFIRMED_VENDOR';
                    $itemOutcome['promoted_reservations'] = $promo['promoted_count'];
                } elseif ($effectiveOrigin === 'WAREHOUSE') {
                    $releaseRes = $this->alloc->releaseTentativeReservationsForOrderItem(
                        $oiId,
                        "order_details_wh_rel:{$vendorId}:{$orderNumber}:{$oiId}",
                        'SYSTEM'
                    );
                    $itemOutcome['released_tentative_qty'] = (int) ($releaseRes['released_qty'] ?? 0);

                    // Skip FBS FIFO consumption only if a real pre-pick cancellation tombstone blocked the item.
                    $hasCancelTombstone = $this->hasCancellationTombstone($oiId);
                    if (!$hasCancelTombstone) {
                        $fbsRes = $this->lifecycle->consumeFbsOrderFifo(
                            $vendorId,
                            (string) $oi['ordered_sku'],
                            $orderNumber,
                            (int) $oi['qty'],
                            "fbs_item:{$vendorId}:{$orderNumber}:{$extId}",
                            true,
                            null,
                            'SYSTEM'
                        );
                        $itemOutcome['action'] = 'CONSUMED_FBS_FIFO';
                        $itemOutcome['fbs_units'] = array_column($fbsRes['units'], 'id');
                        $itemOutcome['fbs_idempotent_replay'] = $fbsRes['idempotent_replay'];
                    } else {
                        $itemOutcome['action'] = 'SKIPPED_CANCELLED_TOMBSTONE';
                    }
                } else {
                    $itemOutcome['action'] = 'STILL_UNKNOWN';
                }

                $processedItems[] = $itemOutcome;
            }

            return [
                'status' => 'PROCESSED',
                'vendor_id' => $vendorId,
                'order_number' => $orderNumber,
                'item_origin' => $orderOrigin,
                'processed_items' => $processedItems,
            ];
        });

        if (($txOut['status'] ?? '') === 'PROCESSED' && !OmsDb::isSandbox($this->db)) {
            try {
                require_once __DIR__ . '/../../repositories/OrderPrintQueueRepository.php';
                (new OrderPrintQueueRepository($this->db))->enqueueFromOmsOrder($orderNumber);
            } catch (Throwable $ignorePrintEx) {
                error_log('Auto-print enqueue warning (order-details): ' . $ignorePrintEx->getMessage());
            }
        }

        return $txOut;
    }

    private function processRawEventById(int $rawEventId): array
    {
        $rawRow = $this->inbox->getRawEventById($rawEventId);
        if (!$rawRow) {
            throw new OmsNotFoundException("Snapp raw event not found: {$rawEventId}");
        }

        try {
            $result = OmsDb::transactional($this->db, function () use ($rawEventId): array {
                $lockedRow = $this->inbox->getRawEventById($rawEventId, true);
                if (!$lockedRow) {
                    throw new OmsNotFoundException("Snapp raw event not found: {$rawEventId}");
                }
                if ($lockedRow['status'] === 'PROCESSED') {
                    return [
                        'status' => 'PROCESSED',
                        'idempotent_replay' => true,
                        'raw_event_id' => $rawEventId,
                        'vendor_id' => (int) $lockedRow['vendor_id'],
                        'event_id' => $lockedRow['event_id'],
                        'event_type' => $lockedRow['event_type'],
                        'order_number' => $lockedRow['order_number'],
                    ];
                }

                $outcome = $this->processRawEventInternal($lockedRow);
                $this->inbox->markEventStatus($rawEventId, 'PROCESSED', null);

                return array_merge([
                    'status' => 'PROCESSED',
                    'duplicate' => false,
                    'raw_event_id' => $rawEventId,
                    'vendor_id' => (int) $lockedRow['vendor_id'],
                    'event_id' => $lockedRow['event_id'],
                    'event_type' => $lockedRow['event_type'],
                    'order_number' => $lockedRow['order_number'],
                ], $outcome);
            });

            if (($result['action'] ?? '') === 'NEW_ORDER_PROCESSED' && !empty($result['order_number']) && !OmsDb::isSandbox($this->db)) {
                try {
                    require_once __DIR__ . '/../../repositories/OrderPrintQueueRepository.php';
                    (new OrderPrintQueueRepository($this->db))->enqueueFromOmsOrder((string) $result['order_number']);
                } catch (Throwable $ignorePrintEx) {
                    error_log('Auto-print enqueue warning (new-order): ' . $ignorePrintEx->getMessage());
                }
            }

            return $result;
        } catch (Throwable $e) {
            $this->inbox->markEventStatus($rawEventId, 'DEAD_LETTER', $e->getMessage());
            return [
                'status' => 'DEAD_LETTER',
                'duplicate' => false,
                'raw_event_id' => $rawEventId,
                'vendor_id' => (int) $rawRow['vendor_id'],
                'event_id' => $rawRow['event_id'],
                'event_type' => $rawRow['event_type'],
                'order_number' => $rawRow['order_number'],
                'error_code' => ($e instanceof OmsDomainException) ? $e->getErrorCode() : 'PROCESSING_ERROR',
                'error_message' => $e->getMessage(),
            ];
        }
    }

    private function processRawEventInternal(array $rawEvent): array
    {
        $vendorId = (int) $rawEvent['vendor_id'];
        $eventId = (string) $rawEvent['event_id'];
        $eventType = strtoupper(trim((string) $rawEvent['event_type']));
        $orderNumber = $rawEvent['order_number'] !== null ? trim((string) $rawEvent['order_number']) : '';
        $payload = json_decode((string) $rawEvent['payload'], true);
        if (!is_array($payload)) {
            $payload = [];
        }

        if ($eventType === 'PING') {
            return ['action' => 'PING_ACK'];
        }

        if ($orderNumber === '' && !empty($payload['order_number'])) {
            $orderNumber = trim((string) $payload['order_number']);
        }
        if ($orderNumber === '' && !empty($payload['order']['order_number'])) {
            $orderNumber = trim((string) $payload['order']['order_number']);
        }

        $items = [];
        if (!empty($payload['items']) && is_array($payload['items'])) {
            $items = $payload['items'];
        } elseif (!empty($payload['order']['items']) && is_array($payload['order']['items'])) {
            $items = $payload['order']['items'];
        }

        // Strict VPI resolution via oms_snapp_vpi_map(vendor_id, vendor_product_info_id) BEFORE any mutation.
        // Never trust item.sku alone because Snapp routinely sends sku=null.
        $resolvedItems = [];
        if (!empty($items)) {
            foreach ($items as $idx => $item) {
                if (!is_array($item)) {
                    continue;
                }
                $vpi = trim((string) ($item['vendor_product_info_id'] ?? ''));
                if ($vpi === '') {
                    throw new OmsNotFoundException(
                        "Item #{$idx} in {$eventType} order '{$orderNumber}' is missing vendor_product_info_id; cannot resolve local_sku safely.",
                        ['vendor_id' => $vendorId, 'order_number' => $orderNumber, 'item_index' => $idx]
                    );
                }
                $mapRow = $this->inbox->resolveVpiMapping($vendorId, $vpi);
                if (!$mapRow) {
                    throw new OmsNotFoundException(
                        "Unmapped vendor_product_info_id '{$vpi}' for vendor_id={$vendorId} in order '{$orderNumber}'. Map VPI in oms_snapp_vpi_map and replay.",
                        ['vendor_id' => $vendorId, 'vendor_product_info_id' => $vpi, 'order_number' => $orderNumber]
                    );
                }
                $extId = trim((string) ($item['external_item_id'] ?? $item['item_id'] ?? $item['id'] ?? $vpi));
                $resolvedItems[] = [
                    'raw' => $item,
                    'vpi' => $vpi,
                    'local_sku' => (string) $mapRow['local_sku'],
                    'external_item_id' => $extId,
                ];
            }
        }

        if ($eventType === 'NEW_ORDER') {
            return $this->handleNewOrder($vendorId, $eventId, $orderNumber, $payload, $resolvedItems);
        }
        if ($eventType === 'CANCELLATION') {
            return $this->handleCancellation($vendorId, $eventId, $orderNumber, $resolvedItems);
        }
        if ($eventType === 'RETURN_REQUESTED') {
            return $this->handleReturnRequested($vendorId, $eventId, $orderNumber, $resolvedItems);
        }
        if ($eventType === 'RETURN_CONFIRMED') {
            return $this->handleReturnConfirmed($vendorId, $eventId, $orderNumber, $resolvedItems);
        }
        if ($eventType === 'CHANGE_STATUS') {
            $newStatus = strtoupper(trim((string) ($payload['new_status'] ?? $payload['status'] ?? $payload['order_status'] ?? '')));
            return $this->handleChangeStatus($vendorId, $eventId, $orderNumber, $newStatus, $resolvedItems);
        }

        return ['action' => 'IGNORED_EVENT_TYPE', 'event_type' => $eventType];
    }

    private function handleNewOrder(
        int $vendorId,
        string $eventId,
        string $orderNumber,
        array $payload,
        array $resolvedItems
    ): array {
        if ($orderNumber === '') {
            throw new OmsValidationException('order_number is required for NEW_ORDER.');
        }

        $orderLevelOrigin = self::normalizeItemOrigin(
            $payload['item_origin'] ?? ($payload['order']['item_origin'] ?? 'UNKNOWN')
        );
        $orderLevelShipType = self::normalizeShippingType(
            $payload['shipping_type'] ?? ($payload['delivery_type'] ?? ($payload['order']['delivery_type'] ?? 'NORMAL'))
        );
        $deliveryTime = self::extractDeliveryTime($payload);
        $orderCancelledTombstone = $this->hasOrderLevelCancellationEvent($vendorId, $orderNumber);

        $itemResults = [];
        foreach ($resolvedItems as $entry) {
            $raw = $entry['raw'];
            $vpi = $entry['vpi'];
            $localSku = $entry['local_sku'];
            $extId = $entry['external_item_id'];

            $existingItem = $this->findOrderItemForUpdate($vendorId, $orderNumber, $extId, $vpi);
            if ($existingItem) {
                // Keep external_item_id consistent with an already persisted Tombstone row
                $extId = (string) $existingItem['external_item_id'];
            }

            $qty = (int) ($raw['qty'] ?? $raw['deliverable_quantity'] ?? $raw['quantity'] ?? 1);
            if ($qty <= 0) {
                $qty = max(1, (int) ($raw['quantity'] ?? 1));
            }
            $itemOrigin = isset($raw['item_origin']) ? self::normalizeItemOrigin($raw['item_origin']) : $orderLevelOrigin;
            $shipType = isset($raw['shipping_type']) || isset($raw['delivery_type'])
                ? self::normalizeShippingType($raw['shipping_type'] ?? $raw['delivery_type'])
                : $orderLevelShipType;
            $normalKind = strtoupper(trim((string) ($raw['normal_kind'] ?? $payload['normal_kind'] ?? 'NONE')));
            if (!in_array($normalKind, ['NONE', 'COMMITMENT', 'CONSIGNMENT'], true)) {
                $normalKind = 'NONE';
            }
            $popEnabled = isset($raw['pop_enabled']) ? !empty($raw['pop_enabled']) : ($shipType === 'EXPRESS');

            $orderItem = $this->inbox->upsertOrderItem([
                'vendor_id' => $vendorId,
                'order_number' => $orderNumber,
                'external_item_id' => $extId,
                'vendor_product_info_id' => $vpi,
                'ordered_sku' => $localSku,
                'item_origin' => $itemOrigin,
                'shipping_type' => $shipType,
                'normal_kind' => $normalKind,
                'pop_enabled' => $popEnabled ? 1 : 0,
                'qty' => $qty,
                'unit_price' => $raw['unit_price'] ?? ($raw['final_price'] ?? 0),
                'discount_amount' => $raw['discount_amount'] ?? 0,
            ]);

            $oiId = (int) $orderItem['id'];
            if ($deliveryTime !== '' && $this->omsUnitsHasColumn('delivery_time')) {
                $this->db->prepare("UPDATE oms_snapp_order_items SET delivery_time = :dt WHERE id = :id")
                    ->execute([':dt' => $deliveryTime, ':id' => $oiId]);
            }
            $uStmt = $this->db->prepare("SELECT id, state FROM oms_units WHERE order_item_id = :oid FOR UPDATE");
            $uStmt->execute([':oid' => $oiId]);
            $existingUnits = $uStmt->fetchAll(PDO::FETCH_ASSOC);

            $alreadyAccounted = count($existingUnits);
            $remainingQty = $orderCancelledTombstone ? 0 : max(0, $qty - $alreadyAccounted);

            if ($remainingQty === 0) {
                $itemResults[] = [
                    'order_item_id' => $oiId,
                    'ordered_sku' => $localSku,
                    'tombstone_blocked' => true,
                    'reserved_qty' => 0,
                    'existing_unit_states' => array_column($existingUnits, 'state'),
                ];
                continue;
            }

            if ($itemOrigin === 'WAREHOUSE') {
                $fbsRes = $this->lifecycle->consumeFbsOrderFifo(
                    $vendorId,
                    $localSku,
                    $orderNumber,
                    $remainingQty,
                    "fbs_item:{$vendorId}:{$orderNumber}:{$extId}",
                    true,
                    null,
                    'SYSTEM'
                );
                $itemResults[] = [
                    'order_item_id' => $oiId,
                    'ordered_sku' => $localSku,
                    'item_origin' => 'WAREHOUSE',
                    'fbs_units' => array_column($fbsRes['units'], 'id'),
                ];
            } else {
                $resKind = ($itemOrigin === 'UNKNOWN') ? 'TENTATIVE_PENDING_ORIGIN' : 'CONFIRMED';
                $res = $this->alloc->reserveForOrderItem(
                    $oiId,
                    $localSku,
                    $remainingQty,
                    'SNAPP',
                    $vendorId,
                    $orderNumber,
                    $resKind,
                    "snapp_evt:{$vendorId}:{$eventId}:{$extId}"
                );
                if (!empty($res['unit_ids']) && $this->omsUnitsHasColumn('shipping_type')) {
                    $phU = implode(',', array_fill(0, count($res['unit_ids']), '?'));
                    $this->db->prepare(
                        "UPDATE oms_units
                         SET channel_code = 'SNAPP', snapp_order_number = ?, shipping_type = ?, delivery_time = ?, pop_enabled = ?
                         WHERE id IN ({$phU})"
                    )->execute(array_merge([
                        $orderNumber,
                        $shipType,
                        $deliveryTime !== '' ? $deliveryTime : null,
                        $popEnabled ? 1 : 0,
                    ], array_map('intval', $res['unit_ids'])));
                }
                $itemResults[] = [
                    'order_item_id' => $oiId,
                    'ordered_sku' => $localSku,
                    'item_origin' => $itemOrigin,
                    'reservation_kind' => $resKind,
                    'reserved_qty' => $remainingQty,
                    'unit_ids' => $res['unit_ids'],
                ];
            }
        }

        return [
            'action' => 'NEW_ORDER_PROCESSED',
            'item_origin' => $orderLevelOrigin,
            'items' => $itemResults,
        ];
    }

    private function handleCancellation(int $vendorId, string $eventId, string $orderNumber, array $resolvedItems): array
    {
        if ($orderNumber === '') {
            throw new OmsValidationException('order_number is required for CANCELLATION.');
        }

        if (empty($resolvedItems)) {
            return $this->cancelOrderUnitsByOrderNumber($vendorId, $eventId, $orderNumber);
        }

        $results = [];
        $vendorLocs = $this->locations->ensureVendorLocations($vendorId);
        $returnTransitLocId = $vendorLocs['RETURN_TRANSIT']['id'];

        $unitInsert = $this->db->prepare(
            "INSERT INTO oms_units
                (channel, vendor_id, order_number, order_item_id, reservation_id, ordered_sku, source_location_id, current_location_id, state, condition_status)
             VALUES
                ('SNAPP', :vid, :onum, :oi_id, NULL, :sku, NULL, :cur_loc, 'CANCELLED_PRE_PICK', 'UNKNOWN')"
        );
        $logInsert = $this->db->prepare(
            "INSERT INTO oms_unit_state_logs
                (unit_id, from_state, to_state, trigger_source, ref_id, actor_id, actor_source, note)
             VALUES
                (:uid, NULL, 'CANCELLED_PRE_PICK', 'SNAPP_EVENT', :ref_id, NULL, 'SYSTEM', :note)"
        );

        foreach ($resolvedItems as $entry) {
            $raw = $entry['raw'];
            $vpi = $entry['vpi'];
            $localSku = $entry['local_sku'];
            $extId = $entry['external_item_id'];

            $cancelQty = (int) ($raw['canceled_quantity'] ?? $raw['qty'] ?? $raw['quantity'] ?? 1);
            if ($cancelQty <= 0) {
                $cancelQty = max(1, (int) ($raw['total_canceled_quantity'] ?? 1));
            }

            $existingItem = $this->findOrderItemForUpdate($vendorId, $orderNumber, $extId, $vpi);
            $existingUnits = [];
            if ($existingItem) {
                $uStmt = $this->db->prepare(
                    "SELECT * FROM oms_units
                     WHERE order_item_id = :oid
                     ORDER BY FIELD(state, 'RESERVED', 'PICKED_AND_PACKED', 'HANDOVER_PENDING_VERIFICATION', 'WITH_COURIER', 'IN_TRANSIT_TO_SNAPP') ASC, id DESC
                     FOR UPDATE"
                );
                $uStmt->execute([':oid' => (int) $existingItem['id']]);
                $existingUnits = $uStmt->fetchAll(PDO::FETCH_ASSOC);
            }

            if (!$existingItem || empty($existingUnits)) {
                // Out-of-order CANCELLATION arrived BEFORE NEW_ORDER -> persist Tombstone in CANCELLED_PRE_PICK
                $orderItem = $this->inbox->upsertOrderItem([
                    'vendor_id' => $vendorId,
                    'order_number' => $orderNumber,
                    'external_item_id' => $existingItem ? $existingItem['external_item_id'] : $extId,
                    'vendor_product_info_id' => $vpi,
                    'ordered_sku' => $localSku,
                    'item_origin' => 'UNKNOWN',
                    'shipping_type' => 'NORMAL',
                    'qty' => $cancelQty,
                ]);
                $oiId = (int) $orderItem['id'];
                $tombstoneUnitIds = [];
                for ($i = 0; $i < $cancelQty; $i++) {
                    $unitInsert->execute([
                        ':vid' => $vendorId,
                        ':onum' => $orderNumber,
                        ':oi_id' => $oiId,
                        ':sku' => $localSku,
                        ':cur_loc' => $returnTransitLocId,
                    ]);
                    $uid = (int) $this->db->lastInsertId();
                    $logInsert->execute([
                        ':uid' => $uid,
                        ':ref_id' => "TOMBSTONE:{$vendorId}:{$eventId}:{$extId}:{$i}",
                        ':note' => "Out-of-order CANCELLATION tombstone created before NEW_ORDER (order={$orderNumber})",
                    ]);
                    $tombstoneUnitIds[] = $uid;
                }
                $results[] = [
                    'order_item_id' => $oiId,
                    'ordered_sku' => $localSku,
                    'tombstone_created' => true,
                    'tombstone_qty' => $cancelQty,
                    'unit_ids' => $tombstoneUnitIds,
                ];
                continue;
            }

            $oiId = (int) $existingItem['id'];
            $alreadyCancelledStates = ['CANCELLED_PRE_PICK', 'CANCELLED_POST_PICK_RESTOCKED_W1', 'RETURNED_TO_SNAPP'];
            $reservedUnits = [];
            $otherActiveUnits = [];
            $alreadyCancelledCount = 0;

            foreach ($existingUnits as $u) {
                if (in_array($u['state'], $alreadyCancelledStates, true)) {
                    $alreadyCancelledCount++;
                } elseif ($u['state'] === 'RESERVED') {
                    $reservedUnits[] = $u;
                } elseif (in_array($u['state'], ['PICKED_AND_PACKED', 'WITH_COURIER', 'IN_TRANSIT_TO_SNAPP', 'HANDOVER_PENDING_VERIFICATION'], true)) {
                    $otherActiveUnits[] = $u;
                }
            }

            $remainingToCancel = $cancelQty;
            $cancelledUnitIds = [];

            if ($remainingToCancel > 0 && !empty($reservedUnits)) {
                $takeReserved = min($remainingToCancel, count($reservedUnits));
                $relRes = $this->alloc->releasePartialReservation(
                    $oiId,
                    $takeReserved,
                    "snapp_cancel:{$vendorId}:{$eventId}:{$oiId}",
                    'SNAPP',
                    null,
                    'SYSTEM'
                );
                $cancelledUnitIds = array_merge($cancelledUnitIds, $relRes['released_unit_ids'] ?? []);
                $remainingToCancel -= $takeReserved;
            }

            foreach ($otherActiveUnits as $u) {
                if ($remainingToCancel <= 0) {
                    break;
                }
                $uid = (int) $u['id'];
                $this->lifecycle->cancelUnit(
                    $uid,
                    "snapp_cancel:{$vendorId}:{$eventId}:{$uid}",
                    null,
                    'Snapp CANCELLATION event',
                    'SYSTEM'
                );
                $cancelledUnitIds[] = $uid;
                $remainingToCancel--;
            }

            $results[] = [
                'order_item_id' => $oiId,
                'ordered_sku' => $localSku,
                'tombstone_created' => false,
                'cancelled_unit_ids' => $cancelledUnitIds,
                'already_cancelled_count' => $alreadyCancelledCount,
            ];
        }

        return [
            'action' => 'CANCELLATION_PROCESSED',
            'items' => $results,
        ];
    }

    private function handleReturnRequested(int $vendorId, string $eventId, string $orderNumber, array $resolvedItems): array
    {
        $units = $this->lockOrderUnits($vendorId, $orderNumber, $resolvedItems);
        $eligible = ['HANDOVER_PENDING_VERIFICATION', 'WITH_COURIER', 'AT_FBS', 'FBS_SOLD', 'DELIVERED'];
        $updatedIds = [];

        foreach ($units as $u) {
            if (!in_array($u['state'], $eligible, true)) {
                continue;
            }
            $uid = (int) $u['id'];
            $this->lifecycle->markReturnRequested(
                $uid,
                "snapp_retreq:{$vendorId}:{$eventId}:{$uid}",
                null,
                'Snapp RETURN_REQUESTED event',
                'SYSTEM'
            );
            $updatedIds[] = $uid;
        }

        return [
            'action' => 'RETURN_REQUESTED_PROCESSED',
            'unit_ids' => $updatedIds,
        ];
    }

    private function handleReturnConfirmed(int $vendorId, string $eventId, string $orderNumber, array $resolvedItems): array
    {
        $units = $this->lockOrderUnits($vendorId, $orderNumber, $resolvedItems);
        $eligible = ['HANDOVER_PENDING_VERIFICATION', 'IN_TRANSIT_TO_SNAPP', 'WITH_COURIER', 'AT_FBS', 'FBS_SOLD', 'DELIVERED', 'RETURN_REQUESTED'];
        $returnedUnits = [];
        $urgentRecallAlerts = 0;

        foreach ($units as $u) {
            $uid = (int) $u['id'];
            if ($u['state'] === 'RETURNED_TO_SNAPP') {
                $returnedUnits[] = $this->lifecycle->getUnit($uid);
                continue;
            }
            if (!in_array($u['state'], $eligible, true)) {
                continue;
            }
            $res = $this->lifecycle->markReturnConfirmed(
                $uid,
                "snapp_retconf:{$vendorId}:{$eventId}:{$uid}",
                null,
                'Snapp RETURN_CONFIRMED event',
                'SYSTEM'
            );
            $returnedUnits[] = $res['unit'];
            if (!empty($res['urgent_fbs_recall_alert'])) {
                $urgentRecallAlerts++;
            }
        }

        return [
            'action' => 'RETURN_CONFIRMED_PROCESSED',
            'returned_unit_ids' => array_column($returnedUnits, 'id'),
            'urgent_fbs_recall_alerts' => $urgentRecallAlerts,
        ];
    }

    private function handleChangeStatus(
        int $vendorId,
        string $eventId,
        string $orderNumber,
        string $newStatus,
        array $resolvedItems
    ): array {
        if ($newStatus === 'DELIVERED') {
            $units = $this->lockOrderUnits($vendorId, $orderNumber, $resolvedItems);
            $eligible = ['HANDOVER_PENDING_VERIFICATION', 'IN_TRANSIT_TO_SNAPP', 'WITH_COURIER', 'FBS_SOLD', 'RETURN_REQUESTED'];
            $deliveredIds = [];
            foreach ($units as $u) {
                if (in_array($u['state'], $eligible, true)) {
                    $uid = (int) $u['id'];
                    $this->lifecycle->markDelivered($uid, "snapp_deliv:{$vendorId}:{$eventId}:{$uid}", null, 'SYSTEM');
                    $deliveredIds[] = $uid;
                }
            }
            return ['action' => 'DELIVERED_PROCESSED', 'unit_ids' => $deliveredIds];
        }

        if (in_array($newStatus, ['CANCELED', 'CANCELLED'], true)) {
            return $this->cancelOrderUnitsByOrderNumber($vendorId, $eventId, $orderNumber);
        }

        if ($newStatus === 'RETURN_REQUESTED') {
            return $this->handleReturnRequested($vendorId, $eventId, $orderNumber, $resolvedItems);
        }

        if (in_array($newStatus, ['RETURNED', 'RETURN_CONFIRMED'], true)) {
            return $this->handleReturnConfirmed($vendorId, $eventId, $orderNumber, $resolvedItems);
        }

        return ['action' => 'STATUS_RECORDED', 'new_status' => $newStatus];
    }

    private function cancelOrderUnitsByOrderNumber(int $vendorId, string $eventId, string $orderNumber): array
    {
        $units = $this->lockOrderUnits($vendorId, $orderNumber, []);
        $cancelled = [];
        foreach ($units as $u) {
            if (in_array($u['state'], ['RESERVED', 'PICKED_AND_PACKED', 'WITH_COURIER', 'IN_TRANSIT_TO_SNAPP', 'HANDOVER_PENDING_VERIFICATION'], true)) {
                $uid = (int) $u['id'];
                $this->lifecycle->cancelUnit($uid, "snapp_order_cancel:{$vendorId}:{$eventId}:{$uid}", null, 'Snapp order cancellation', 'SYSTEM');
                $cancelled[] = $uid;
            }
        }
        return [
            'action' => empty($units) ? 'ORDER_TOMBSTONE_RECORDED' : 'ORDER_UNITS_CANCELLED',
            'cancelled_unit_ids' => $cancelled,
        ];
    }

    private function lockOrderUnits(int $vendorId, string $orderNumber, array $resolvedItems): array
    {
        if ($orderNumber === '') {
            return [];
        }

        if (!empty($resolvedItems)) {
            $oiIds = [];
            foreach ($resolvedItems as $entry) {
                $oi = $this->findOrderItemForUpdate($vendorId, $orderNumber, $entry['external_item_id'], $entry['vpi']);
                if ($oi) {
                    $oiIds[] = (int) $oi['id'];
                }
            }
            if (!empty($oiIds)) {
                $ph = implode(',', array_fill(0, count($oiIds), '?'));
                $stmt = $this->db->prepare("SELECT * FROM oms_units WHERE order_item_id IN ({$ph}) ORDER BY id ASC FOR UPDATE");
                $stmt->execute($oiIds);
                return $stmt->fetchAll(PDO::FETCH_ASSOC);
            }
        }

        $stmt = $this->db->prepare(
            "SELECT * FROM oms_units
             WHERE vendor_id = :vid AND order_number = :onum
             ORDER BY id ASC
             FOR UPDATE"
        );
        $stmt->execute([':vid' => $vendorId, ':onum' => $orderNumber]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function findOrderItemForUpdate(int $vendorId, string $orderNumber, string $externalItemId, string $vpi): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT * FROM oms_snapp_order_items
             WHERE vendor_id = :vid AND order_number = :onum AND external_item_id = :ext_id
             LIMIT 1
             FOR UPDATE"
        );
        $stmt->execute([':vid' => $vendorId, ':onum' => $orderNumber, ':ext_id' => $externalItemId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            return $row;
        }

        if ($vpi !== '' && $vpi !== $externalItemId) {
            $fallback = $this->db->prepare(
                "SELECT * FROM oms_snapp_order_items
                 WHERE vendor_id = :vid AND order_number = :onum AND vendor_product_info_id = :vpi
                 ORDER BY id ASC
                 LIMIT 1
                 FOR UPDATE"
            );
            $fallback->execute([':vid' => $vendorId, ':onum' => $orderNumber, ':vpi' => $vpi]);
            $row = $fallback->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                return $row;
            }
        }

        return null;
    }

    private function hasOrderLevelCancellationEvent(int $vendorId, string $orderNumber): bool
    {
        $stmt = $this->db->prepare(
            "SELECT payload FROM oms_snapp_events_raw
             WHERE vendor_id = :vid
               AND order_number = :onum
               AND status = 'PROCESSED'
               AND event_type = 'CHANGE_STATUS'"
        );
        $stmt->execute([':vid' => $vendorId, ':onum' => $orderNumber]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $rawPayload) {
            $p = json_decode((string) $rawPayload, true);
            $ns = strtoupper(trim((string) ($p['new_status'] ?? $p['status'] ?? '')));
            if (in_array($ns, ['CANCELED', 'CANCELLED'], true)) {
                return true;
            }
        }
        return false;
    }

    private function hasCancellationTombstone(int $orderItemId): bool
    {
        $stmt = $this->db->prepare(
            "SELECT 1
             FROM oms_units u
             INNER JOIN oms_unit_state_logs l ON l.unit_id = u.id
             WHERE u.order_item_id = :oid
               AND u.state = 'CANCELLED_PRE_PICK'
               AND l.ref_id LIKE 'TOMBSTONE:%'
             LIMIT 1"
        );
        $stmt->execute([':oid' => $orderItemId]);
        return (bool) $stmt->fetchColumn();
    }

    public static function normalizeItemOrigin(?string $origin): string
    {
        $o = strtoupper(trim((string) $origin));
        if (in_array($o, ['WAREHOUSE', 'SNAPP_WAREHOUSE', 'FBS'], true)) {
            return 'WAREHOUSE';
        }
        if ($o === 'VENDOR') {
            return 'VENDOR';
        }
        return 'UNKNOWN';
    }

    public static function normalizeShippingType(?string $type): string
    {
        $t = strtoupper(trim((string) $type));
        return match ($t) {
            'EXPRESS' => 'EXPRESS',
            'FBM' => 'FBM',
            'SBS', 'SHIP_BY_SELLER' => 'SBS',
            'HEAVY', 'SHIP_BY_SELLER_HEAVY' => 'HEAVY',
            'NEXT_DAY' => 'NEXT_DAY',
            default => 'NORMAL',
        };
    }

    public static function extractDeliveryTime(array $payload): string
    {
        $orderObj = is_array($payload['order'] ?? null) ? $payload['order'] : [];
        foreach ([$payload, $orderObj] as $src) {
            if (!is_array($src)) {
                continue;
            }
            if (!empty($src['pickup_time'])) {
                $pt = $src['pickup_time'];
                if (is_array($pt)) {
                    $s = trim((string) ($pt['start'] ?? ''));
                    $e = trim((string) ($pt['end'] ?? ''));
                    if ($s !== '' && $e !== '') {
                        return mb_substr("{$s} تا {$e}", 0, 115, 'UTF-8');
                    }
                    $single = $s !== '' ? $s : $e;
                    if ($single !== '') {
                        return mb_substr($single, 0, 115, 'UTF-8');
                    }
                } elseif (is_string($pt) && trim($pt) !== '') {
                    return mb_substr(trim($pt), 0, 115, 'UTF-8');
                }
            }
            foreach (['delivery_time', 'delivery_start_time'] as $k) {
                if (!empty($src[$k]) && is_scalar($src[$k])) {
                    $val = trim((string) $src[$k]);
                    if ($val !== '') {
                        return mb_substr($val, 0, 115, 'UTF-8');
                    }
                }
            }
        }
        return '';
    }

    private function omsUnitsHasColumn(string $col): bool
    {
        static $cache = [];
        if (array_key_exists($col, $cache)) {
            return $cache[$col];
        }
        $st = $this->db->prepare(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'oms_units' AND COLUMN_NAME = :c"
        );
        $st->execute([':c' => $col]);
        $cache[$col] = ((int) $st->fetchColumn() > 0);
        return $cache[$col];
    }
}
