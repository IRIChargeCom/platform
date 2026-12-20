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
                    $mapRow = $this->autoResolveAndUpsertVpi($vendorId, $vpi, $item);
                }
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
            return $this->handleCancellation($vendorId, $eventId, $orderNumber, $resolvedItems, $payload);
        }
        if ($eventType === 'RETURN_REQUESTED') {
            return $this->handleReturnRequested($vendorId, $eventId, $orderNumber, $resolvedItems);
        }
        if ($eventType === 'RETURN_CONFIRMED') {
            return $this->handleReturnConfirmed($vendorId, $eventId, $orderNumber, $resolvedItems);
        }
        if ($eventType === 'CHANGE_STATUS') {
            $newStatus = strtoupper(trim((string) ($payload['new_status'] ?? $payload['status'] ?? $payload['order_status'] ?? '')));
            return $this->handleChangeStatus($vendorId, $eventId, $orderNumber, $newStatus, $resolvedItems, $payload);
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

    private function handleCancellation(int $vendorId, string $eventId, string $orderNumber, array $resolvedItems, array $payload = []): array
    {
        if ($orderNumber === '') {
            throw new OmsValidationException('order_number is required for CANCELLATION.');
        }

        if (empty($resolvedItems)) {
            return $this->cancelOrderUnitsByOrderNumber($vendorId, $eventId, $orderNumber, $payload);
        }

        require_once __DIR__ . '/CancellationTrackingService.php';
        $cancelTracker = new CancellationTrackingService($this->db, $this->lifecycle);
        $eventSource = strtoupper(trim((string) ($payload['event_source'] ?? 'EVENT_POLL')));
        if (!in_array($eventSource, ['EVENT_POLL', 'WEBHOOK', 'EXPRESS_SAFETY_NET', 'MANUAL_SYNC', 'SANDBOX'], true)) {
            $eventSource = 'EVENT_POLL';
        }
        $canceledAt = $payload['event_at'] ?? ($payload['occurred_at'] ?? date('Y-m-d H:i:s'));
        $alertsCreated = 0;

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
                $tAlert = $cancelTracker->recordAlert([
                    'vendor_id' => $vendorId,
                    'order_number' => $orderNumber,
                    'delivery_type' => strtoupper(trim((string) ($payload['delivery_type'] ?? $payload['order']['delivery_type'] ?? 'EXPRESS'))) === 'NORMAL' ? 'NORMAL' : 'EXPRESS',
                    'cancel_stage' => 'PRE_HANDOVER',
                    'snapp_event_uuid' => $eventId,
                    'dedup_item_key' => 'oi:' . $oiId,
                    'event_source' => $eventSource,
                    'sku' => $localSku,
                    'order_item_id' => $oiId,
                    'canceled_qty' => $cancelQty,
                    'unit_ids' => $tombstoneUnitIds,
                    'unit_state_at_cancel' => 'CANCELLED_PRE_PICK',
                    'canceled_at' => $canceledAt,
                ]);
                if (!empty($tAlert['inserted']) && empty($tAlert['is_backfill'])) {
                    $alertsCreated++;
                }
                continue;
            }

            $oiId = (int) $existingItem['id'];
            $deliveryType = strtoupper(trim((string) ($existingItem['shipping_type'] ?? ($payload['delivery_type'] ?? 'EXPRESS')))) === 'NORMAL' ? 'NORMAL' : 'EXPRESS';
            $alreadyCancelledStates = ['CANCELLED_PRE_PICK', 'CANCELLED_POST_PICK_RESTOCKED_W1', 'RETURNED_TO_SNAPP'];
            $reservedUnits = [];
            $preHandoverActiveUnits = [];
            $postHandoverActiveUnits = [];
            $alreadyCancelledCount = 0;

            foreach ($existingUnits as $u) {
                $uStage = CancellationTrackingService::classifyStage(
                    $deliveryType,
                    $u['state'],
                    $u['handed_over_at'] ?? null,
                    isset($u['staging_location_id']) ? (int) $u['staging_location_id'] : null
                );
                if (in_array($u['state'], $alreadyCancelledStates, true)) {
                    $alreadyCancelledCount++;
                } elseif ($u['state'] === 'RESERVED') {
                    $reservedUnits[] = $u;
                } elseif ($uStage === 'PRE_HANDOVER' && in_array($u['state'], ['PICKED_AND_PACKED', 'HANDOVER_PENDING_VERIFICATION'], true)) {
                    $preHandoverActiveUnits[] = $u;
                } elseif (in_array($u['state'], ['WITH_COURIER', 'IN_TRANSIT_TO_SNAPP', 'HANDOVER_PENDING_VERIFICATION', 'AT_FBS', 'FBS_SOLD', 'DELIVERED', 'RETURN_REQUESTED'], true)) {
                    $postHandoverActiveUnits[] = $u;
                }
            }

            $remainingToCancel = $cancelQty;
            $cancelledUnitIds = [];
            $preHandoverAlertIds = [];
            $postHandoverAlertIds = [];
            $postHandoverSample = null;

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
                $relIds = $relRes['released_unit_ids'] ?? [];
                $cancelledUnitIds = array_merge($cancelledUnitIds, $relIds);
                $preHandoverAlertIds = array_merge($preHandoverAlertIds, $relIds);
                $remainingToCancel -= $takeReserved;
            }

            foreach ($preHandoverActiveUnits as $u) {
                if ($remainingToCancel <= 0) {
                    break;
                }
                $uid = (int) $u['id'];
                $this->lifecycle->cancelUnit(
                    $uid,
                    "snapp_cancel:{$vendorId}:{$eventId}:{$uid}",
                    null,
                    'Snapp CANCELLATION event (pre-handover)',
                    'SYSTEM'
                );
                $cancelledUnitIds[] = $uid;
                $preHandoverAlertIds[] = $uid;
                $remainingToCancel--;
            }

            // Option (A): Hold post-handover units in their current state.
            // NEVER increment W1 and NEVER alter Berelian/Pezhvak accounting.
            // Safeguard (1a): Fire requires_urgent_fbs_recall immediately if substituted.
            foreach ($postHandoverActiveUnits as $u) {
                if ($remainingToCancel <= 0) {
                    break;
                }
                $uid = (int) $u['id'];
                $postHandoverAlertIds[] = $uid;
                $postHandoverSample = $u;
                if (($u['substitution_type'] ?? 'NONE') !== 'NONE' && (int) ($u['requires_urgent_fbs_recall'] ?? 0) === 0) {
                    $this->db->prepare("UPDATE oms_units SET requires_urgent_fbs_recall = 1 WHERE id = :id")->execute([':id' => $uid]);
                }
                $remainingToCancel--;
            }

            if (!empty($preHandoverAlertIds)) {
                $pa = $cancelTracker->recordAlert([
                    'vendor_id' => $vendorId,
                    'order_number' => $orderNumber,
                    'delivery_type' => $deliveryType,
                    'cancel_stage' => 'PRE_HANDOVER',
                    'snapp_event_uuid' => $eventId,
                    'dedup_item_key' => "oi:{$oiId}:pre",
                    'event_source' => $eventSource,
                    'sku' => $localSku,
                    'order_item_id' => $oiId,
                    'canceled_qty' => count($preHandoverAlertIds),
                    'unit_ids' => $preHandoverAlertIds,
                    'unit_state_at_cancel' => 'PICKED_OR_RESERVED',
                    'canceled_at' => $canceledAt,
                ]);
                if (!empty($pa['inserted']) && empty($pa['is_backfill'])) {
                    $alertsCreated++;
                }
            }

            if (!empty($postHandoverAlertIds) && $postHandoverSample) {
                $poStage = $deliveryType === 'NORMAL' ? 'NORMAL_POST_HANDOVER' : 'EXPRESS_POST_HANDOVER';
                $poa = $cancelTracker->recordAlert([
                    'vendor_id' => $vendorId,
                    'order_number' => $orderNumber,
                    'delivery_type' => $deliveryType,
                    'cancel_stage' => $poStage,
                    'snapp_event_uuid' => $eventId,
                    'dedup_item_key' => "oi:{$oiId}:post",
                    'event_source' => $eventSource,
                    'sku' => $postHandoverSample['shipped_sku'] ?: $localSku,
                    'order_item_id' => $oiId,
                    'canceled_qty' => count($postHandoverAlertIds),
                    'unit_ids' => $postHandoverAlertIds,
                    'label_serial' => $postHandoverSample['label_serial'] ?? null,
                    'unit_state_at_cancel' => $postHandoverSample['state'] ?? null,
                    'handed_over_at' => $postHandoverSample['handed_over_at'] ?? null,
                    'canceled_at' => $canceledAt,
                ]);
                if (!empty($poa['inserted']) && empty($poa['is_backfill'])) {
                    $alertsCreated++;
                }
            }

            $results[] = [
                'order_item_id' => $oiId,
                'ordered_sku' => $localSku,
                'tombstone_created' => false,
                'cancelled_unit_ids' => $cancelledUnitIds,
                'post_handover_alert_unit_ids' => $postHandoverAlertIds,
                'already_cancelled_count' => $alreadyCancelledCount,
            ];
        }

        return [
            'action' => 'CANCELLATION_PROCESSED',
            'cancellation_alerts_created' => $alertsCreated,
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
        array $resolvedItems,
        array $payload = []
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
            return $this->cancelOrderUnitsByOrderNumber($vendorId, $eventId, $orderNumber, $payload);
        }

        if ($newStatus === 'RETURN_REQUESTED') {
            return $this->handleReturnRequested($vendorId, $eventId, $orderNumber, $resolvedItems);
        }

        if (in_array($newStatus, ['RETURNED', 'RETURN_CONFIRMED'], true)) {
            return $this->handleReturnConfirmed($vendorId, $eventId, $orderNumber, $resolvedItems);
        }

        return ['action' => 'STATUS_RECORDED', 'new_status' => $newStatus];
    }

    private function cancelOrderUnitsByOrderNumber(int $vendorId, string $eventId, string $orderNumber, array $payload = []): array
    {
        require_once __DIR__ . '/CancellationTrackingService.php';
        $cancelTracker = new CancellationTrackingService($this->db, $this->lifecycle);
        $eventSource = strtoupper(trim((string) ($payload['event_source'] ?? 'EVENT_POLL')));
        if (!in_array($eventSource, ['EVENT_POLL', 'WEBHOOK', 'EXPRESS_SAFETY_NET', 'MANUAL_SYNC', 'SANDBOX'], true)) {
            $eventSource = 'EVENT_POLL';
        }
        $canceledAt = $payload['event_at'] ?? ($payload['occurred_at'] ?? date('Y-m-d H:i:s'));

        $units = $this->lockOrderUnits($vendorId, $orderNumber, []);
        $cancelled = [];
        $preUnits = [];
        $postNormalUnits = [];
        $postExpressUnits = [];
        $alertsCreated = 0;

        foreach ($units as $u) {
            $uid = (int) $u['id'];
            $dt = strtoupper(trim((string) ($u['shipping_type'] ?? ($payload['delivery_type'] ?? 'EXPRESS')))) === 'NORMAL' ? 'NORMAL' : 'EXPRESS';
            if (!empty($u['order_item_id'])) {
                $oiSt = $this->db->prepare("SELECT shipping_type FROM oms_snapp_order_items WHERE id = :id LIMIT 1");
                $oiSt->execute([':id' => (int) $u['order_item_id']]);
                $oiType = strtoupper(trim((string) ($oiSt->fetchColumn() ?: '')));
                if ($oiType !== '') {
                    $dt = ($oiType === 'NORMAL') ? 'NORMAL' : 'EXPRESS';
                }
            }
            $stage = CancellationTrackingService::classifyStage(
                $dt,
                $u['state'],
                $u['handed_over_at'] ?? null,
                isset($u['staging_location_id']) ? (int) $u['staging_location_id'] : null
            );

            if ($stage === 'PRE_HANDOVER' && in_array($u['state'], ['RESERVED', 'PICKED_AND_PACKED', 'HANDOVER_PENDING_VERIFICATION'], true)) {
                $this->lifecycle->cancelUnit($uid, "snapp_order_cancel:{$vendorId}:{$eventId}:{$uid}", null, 'Snapp order cancellation (pre-handover)', 'SYSTEM');
                $cancelled[] = $uid;
                $preUnits[] = $u;
            } elseif (in_array($u['state'], ['WITH_COURIER', 'IN_TRANSIT_TO_SNAPP', 'HANDOVER_PENDING_VERIFICATION', 'AT_FBS', 'FBS_SOLD', 'DELIVERED', 'RETURN_REQUESTED'], true)) {
                // Option (A): Hold unit in current state; never auto-increment W1 or touch Berelian/Pezhvak.
                // Safeguard (1a): Immediate urgent recall flag if substituted.
                if (($u['substitution_type'] ?? 'NONE') !== 'NONE' && (int) ($u['requires_urgent_fbs_recall'] ?? 0) === 0) {
                    $this->db->prepare("UPDATE oms_units SET requires_urgent_fbs_recall = 1 WHERE id = :id")->execute([':id' => $uid]);
                }
                if ($stage === 'NORMAL_POST_HANDOVER') {
                    $postNormalUnits[] = $u;
                } else {
                    $postExpressUnits[] = $u;
                }
            }
        }

        $recordGroup = function (array $grp, string $stage, string $dtype, string $keySuffix) use ($cancelTracker, $vendorId, $orderNumber, $eventId, $eventSource, $canceledAt, &$alertsCreated): void {
            if (empty($grp)) {
                return;
            }
            $first = $grp[0];
            $rec = $cancelTracker->recordAlert([
                'vendor_id' => $vendorId,
                'order_number' => $orderNumber,
                'delivery_type' => $dtype,
                'cancel_stage' => $stage,
                'snapp_event_uuid' => $eventId,
                'dedup_item_key' => $keySuffix,
                'event_source' => $eventSource,
                'sku' => $first['shipped_sku'] ?: ($first['ordered_sku'] ?? null),
                'canceled_qty' => count($grp),
                'unit_ids' => array_map(fn($x) => (int) $x['id'], $grp),
                'label_serial' => $first['label_serial'] ?? null,
                'unit_state_at_cancel' => $first['state'] ?? null,
                'handed_over_at' => $first['handed_over_at'] ?? null,
                'canceled_at' => $canceledAt,
            ]);
            if (!empty($rec['inserted']) && empty($rec['is_backfill'])) {
                $alertsCreated++;
            }
        };

        $recordGroup($preUnits, 'PRE_HANDOVER', 'EXPRESS', 'ORDER:pre');
        $recordGroup($postNormalUnits, 'NORMAL_POST_HANDOVER', 'NORMAL', 'ORDER:post_normal');
        $recordGroup($postExpressUnits, 'EXPRESS_POST_HANDOVER', 'EXPRESS', 'ORDER:post_express');

        if (empty($units)) {
            $dtFallback = $cancelTracker->fetchOrderDeliveryType($vendorId, $orderNumber) ?? 'EXPRESS';
            $recordGroup([['id' => 0, 'shipped_sku' => null, 'ordered_sku' => null, 'state' => 'TOMBSTONE', 'label_serial' => null, 'handed_over_at' => null]], 'PRE_HANDOVER', $dtFallback, 'ORDER:tombstone');
        }

        return [
            'action' => empty($units) ? 'ORDER_TOMBSTONE_RECORDED' : 'ORDER_UNITS_CANCELLED',
            'cancelled_unit_ids' => $cancelled,
            'cancellation_alerts_created' => $alertsCreated,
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

    /**
     * Automatic VPI self-healing resolution before sending an event to DLQ:
     * 1) Event payload item['sku'] matched against product_variants.sku
     * 2) Existing local mapping history (oms_snapp_order_items / wp_wsc_snappshop_mapping if present)
     * 3) SnappShop API fallback: GET /vendors/{vendor_code}/products/{vpi}/details (skipped in Sandbox)
     */
    private function autoResolveAndUpsertVpi(int $vendorId, string $vpi, array $item): ?array
    {
        $vpi = trim($vpi);
        if ($vendorId <= 0 || $vpi === '') {
            return null;
        }

        $verifyLocalSku = function (?string $sku): ?string {
            $s = trim((string) $sku);
            if ($s === '') {
                return null;
            }
            $st = $this->db->prepare("SELECT sku FROM product_variants WHERE sku = :sku LIMIT 1");
            $st->execute([':sku' => $s]);
            $found = $st->fetchColumn();
            return $found ? (string) $found : null;
        };

        $resolvedSku = null;
        $snappInvId = isset($item['inventory_product_id']) ? trim((string) $item['inventory_product_id']) : null;

        // 1. Payload SKU
        $resolvedSku = $verifyLocalSku($item['sku'] ?? null);

        // 2. Existing local tables (oms_snapp_order_items or wp_wsc_snappshop_mapping if in same DB)
        if ($resolvedSku === null) {
            $oiSt = $this->db->prepare(
                "SELECT ordered_sku FROM oms_snapp_order_items
                 WHERE vendor_id = :vid AND vendor_product_info_id = :vpi
                 ORDER BY id DESC LIMIT 1"
            );
            $oiSt->execute([':vid' => $vendorId, ':vpi' => $vpi]);
            $resolvedSku = $verifyLocalSku($oiSt->fetchColumn() ?: null);
        }

        if ($resolvedSku === null) {
            $tblChk = $this->db->prepare("SHOW TABLES LIKE 'wp_wsc_snappshop_mapping'");
            $tblChk->execute();
            if ($tblChk->fetchColumn()) {
                try {
                    $wmSt = $this->db->prepare(
                        "SELECT local_sku FROM wp_wsc_snappshop_mapping
                         WHERE vendor_product_info_id = :vpi OR snapp_product_number = :pnum
                         LIMIT 1"
                    );
                    $wmSt->execute([':vpi' => $vpi, ':pnum' => (string) ($item['product_number'] ?? '')]);
                    $resolvedSku = $verifyLocalSku($wmSt->fetchColumn() ?: null);
                } catch (Throwable $ignore) {
                }
            }
        }

        // 3. SnappShop API fallback (V2.5.0 Section 2-2-2): GET /vendors/{vendor_code}/products/{vpi}/details
        if ($resolvedSku === null && !OmsDb::isSandbox($this->db)) {
            $vSt = $this->db->prepare("SELECT vendor_code FROM oms_vendors WHERE id = :id LIMIT 1");
            $vSt->execute([':id' => $vendorId]);
            $sellerCode = trim((string) ($vSt->fetchColumn() ?: ''));
            $cfgFile = __DIR__ . '/../../../pachin_ui/snapp_config.json';
            if ($sellerCode !== '' && is_file($cfgFile)) {
                $cfg = json_decode((string) file_get_contents($cfgFile), true);
                $panel = null;
                foreach (($cfg['panels'] ?? []) as $p) {
                    if (is_array($p) && strcasecmp(trim((string) ($p['seller_code'] ?? '')), $sellerCode) === 0) {
                        $panel = $p;
                        break;
                    }
                }
                if ($panel && !empty($panel['token'])) {
                    $ua = (string) ($panel['api_user_agent'] ?: 'SnappShop-Automation/2.5');
                    $url = "https://apix.snappshop.ir/automation/v1/vendors/{$sellerCode}/products/" . urlencode($vpi) . '/details';
                    $ch = curl_init($url);
                    curl_setopt_array($ch, [
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_TIMEOUT => 10,
                        CURLOPT_CONNECTTIMEOUT => 5,
                        CURLOPT_HTTPHEADER => [
                            'Authorization: Bearer ' . $panel['token'],
                            'User-Agent: ' . $ua,
                            'Accept: application/json',
                        ],
                    ]);
                    $raw = curl_exec($ch);
                    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    curl_close($ch);
                    if ($code >= 200 && $code < 300 && is_string($raw)) {
                        $decoded = json_decode($raw, true);
                        $pData = $decoded['data']['product'] ?? $decoded['data'] ?? $decoded;
                        if (is_array($pData)) {
                            $resolvedSku = $verifyLocalSku($pData['sku'] ?? ($pData['seller_sku'] ?? null));
                            if ($resolvedSku === null) {
                                $resolvedSku = $verifyLocalSku($pData['product_number'] ?? null);
                            }
                            if (!$snappInvId && !empty($pData['inventory_product_id'])) {
                                $snappInvId = trim((string) $pData['inventory_product_id']);
                            }
                        }
                    }
                }
            }
        }

        if ($resolvedSku === null) {
            return null;
        }

        return $this->inbox->upsertVpiMapping(
            $vendorId,
            $vpi,
            $resolvedSku,
            ($snappInvId !== null && $snappInvId !== '') ? $snappInvId : null,
            true
        );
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
