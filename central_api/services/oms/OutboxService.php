<?php
/**
 * Transactional Outbox & Versioned Last-Write-Wins Channel Stock Push Service.
 *
 * Computes authoritative ATP across OMS locations (W1, W3, W2) minus active reservations,
 * applies per-vendor SnappShop policy (AtpCalculator::computeSnappDesiredStock / WSC_Stock_Policy),
 * updates oms_channel_stock_push with monotonic desired_version, and stages oms_integration_outbox
 * entries while suppressing stale pending pushes.
 */

require_once __DIR__ . '/../AtpCalculator.php';
require_once __DIR__ . '/OmsDb.php';
require_once __DIR__ . '/OmsLocationService.php';
require_once __DIR__ . '/OmsExceptions.php';

class OutboxService
{
    public const PRIORITY_HIGH = 'HIGH';
    public const PRIORITY_NORMAL = 'NORMAL';

    private PDO $db;
    private OmsLocationService $locationService;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->locationService = new OmsLocationService($db);
    }

    /**
     * Compute authoritative OMS ATP breakdown for $sku across sellable locations (W1, W3, W2).
     */
    public function calculateSkuAtp(string $sku, ?int $pezhvakSafetyBuffer = null): array
    {
        $sellable = $this->locationService->getSellableLocationsOrdered();
        $locIds = array_column($sellable, 'id');

        $balances = [];
        $maxBalanceVersion = 1;
        if (!empty($locIds)) {
            $ph = implode(',', array_fill(0, count($locIds), '?'));
            $bStmt = $this->db->prepare(
                "SELECT location_id, on_hand, stock_version
                 FROM oms_stock_balances
                 WHERE sku = ? AND location_id IN ({$ph})"
            );
            $bStmt->execute(array_merge([$sku], $locIds));
            foreach ($bStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $locId = (int) $row['location_id'];
                $balances[$locId] = (int) $row['on_hand'];
                $ver = (int) $row['stock_version'];
                if ($ver > $maxBalanceVersion) {
                    $maxBalanceVersion = $ver;
                }
            }
        }

        $reserved = [];
        $rStmt = $this->db->prepare(
            "SELECT location_id, COALESCE(SUM(qty), 0) AS reserved_qty
             FROM oms_reservations
             WHERE sku = :sku AND status = 'ACTIVE'
             GROUP BY location_id"
        );
        $rStmt->execute([':sku' => $sku]);
        foreach ($rStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $reserved[(int) $row['location_id']] = (int) $row['reserved_qty'];
        }

        $ownLocations = [];
        $w2OnHand = 0;
        $w2Reserved = 0;

        foreach ($sellable as $loc) {
            if (!empty($loc['is_staging']) || (isset($loc['is_sellable']) && (int) $loc['is_sellable'] !== 1)) {
                continue;
            }
            $locId = $loc['id'];
            $onHand = $balances[$locId] ?? 0;
            $resQty = $reserved[$locId] ?? 0;

            if ($loc['location_type'] === 'PHYSICAL_CONSIGNMENT_IN' || $loc['code'] === OmsLocationService::CODE_W2) {
                $w2OnHand += $onHand;
                $w2Reserved += $resQty;
            } else {
                $ownLocations[] = [
                    'code' => $loc['code'],
                    'on_hand' => $onHand,
                    'reserved' => $resQty,
                    'is_out_of_orbit' => $loc['is_out_of_orbit'] ?? 0,
                ];
            }
        }

        $atp = AtpCalculator::calculateForOmsLocations($ownLocations, $w2OnHand, $w2Reserved, $pezhvakSafetyBuffer);
        $atp['max_balance_version'] = $maxBalanceVersion;
        $atp['sku'] = $sku;

        return $atp;
    }

    /**
     * Recompute ATP and stage versioned stock push rows in oms_channel_stock_push and
     * oms_integration_outbox for every active SnappShop mapping (+ WooCommerce target).
     *
     * Should be called inside the mutating DB transaction.
     */
    public function syncSkuPushTargets(string $sku, bool $enqueueWoo = true, string $priority = self::PRIORITY_HIGH): array
    {
        $normalizedPriority = ($priority === self::PRIORITY_HIGH) ? self::PRIORITY_HIGH : self::PRIORITY_NORMAL;

        return OmsDb::transactional($this->db, function () use ($sku, $enqueueWoo, $normalizedPriority): array {
            $atp = $this->calculateSkuAtp($sku);
            $onlineAtp = (int) $atp['online_atp'];
            $maxBalanceVersion = (int) $atp['max_balance_version'];

            $mapStmt = $this->db->prepare(
                "SELECT m.vendor_id, m.vendor_product_info_id, m.snapp_inventory_product_id,
                        m.local_sku, m.last_api_warehouse_stock,
                        v.vendor_code, v.is_primary, v.prefer_fbs_drain, v.last_unit_guard_enabled, v.last_unit_threshold, v.is_active AS vendor_active
                 FROM oms_snapp_vpi_map m
                 INNER JOIN oms_vendors v ON v.id = m.vendor_id
                 WHERE m.local_sku = :sku
                   AND m.is_active = 1
                   AND v.is_active = 1
                 ORDER BY m.vendor_id ASC, m.vendor_product_info_id ASC"
            );
            $mapStmt->execute([':sku' => $sku]);
            $mappings = $mapStmt->fetchAll(PDO::FETCH_ASSOC);

            $stagedSnapp = [];
            $upsertPush = $this->db->prepare(
                "INSERT INTO oms_channel_stock_push
                    (vendor_id, vendor_product_info_id, local_sku, desired_stock, desired_version)
                 VALUES
                    (:vendor_id, :vpi, :sku, :desired_stock, :desired_version)
                 ON DUPLICATE KEY UPDATE
                    local_sku = VALUES(local_sku),
                    desired_stock = VALUES(desired_stock),
                    desired_version = VALUES(desired_version)"
            );

            $selectPush = $this->db->prepare(
                "SELECT desired_stock, desired_version
                 FROM oms_channel_stock_push
                 WHERE vendor_id = :vendor_id AND vendor_product_info_id = :vpi
                 FOR UPDATE"
            );

            foreach ($mappings as $m) {
                $vendorId = (int) $m['vendor_id'];
                $vpi = (string) $m['vendor_product_info_id'];
                $desiredStock = AtpCalculator::computeSnappDesiredStock(
                    $onlineAtp,
                    (int) $m['last_api_warehouse_stock'],
                    $m
                );

                $selectPush->execute([':vendor_id' => $vendorId, ':vpi' => $vpi]);
                $existingPush = $selectPush->fetch(PDO::FETCH_ASSOC);
                $prevVersion = $existingPush ? (int) $existingPush['desired_version'] : 0;
                $nextVersion = max($prevVersion + 1, $maxBalanceVersion);

                $upsertPush->execute([
                    ':vendor_id' => $vendorId,
                    ':vpi' => $vpi,
                    ':sku' => $sku,
                    ':desired_stock' => $desiredStock,
                    ':desired_version' => $nextVersion,
                ]);

                $aggregateKey = "v{$vendorId}:{$vpi}";
                $payload = [
                    'vendor_id' => $vendorId,
                    'vendor_code' => $m['vendor_code'],
                    'vendor_product_info_id' => $vpi,
                    'snapp_inventory_product_id' => $m['snapp_inventory_product_id'] !== null ? (string) $m['snapp_inventory_product_id'] : null,
                    'local_sku' => $sku,
                    'desired_stock' => $desiredStock,
                    'online_atp' => $onlineAtp,
                    'stock_version' => $nextVersion,
                    'priority' => $normalizedPriority,
                ];

                $this->enqueueOutboxVersioned(
                    'SNAPP',
                    'STOCK_SYNC',
                    $aggregateKey,
                    $nextVersion,
                    $payload,
                    "snapp_stock:{$vendorId}:{$vpi}:v{$nextVersion}",
                    $normalizedPriority
                );

                $stagedSnapp[] = $payload;
            }

            $wooVersion = null;
            if ($enqueueWoo) {
                $wooAggregateKey = "woo:{$sku}";
                $maxOutboxVerStmt = $this->db->prepare(
                    "SELECT COALESCE(MAX(stock_version), 0)
                     FROM oms_integration_outbox
                     WHERE target = 'WOO' AND aggregate_key = :agg"
                );
                $maxOutboxVerStmt->execute([':agg' => $wooAggregateKey]);
                $prevWooVer = (int) $maxOutboxVerStmt->fetchColumn();
                $wooVersion = max($prevWooVer + 1, $maxBalanceVersion);

                $this->enqueueOutboxVersioned(
                    'WOO',
                    'STOCK_SYNC',
                    $wooAggregateKey,
                    $wooVersion,
                    [
                        'local_sku' => $sku,
                        'online_atp' => $onlineAtp,
                        'wh1_avail' => $atp['wh1_avail'],
                        'wh3_avail' => $atp['wh3_avail'],
                        'wh2_safe' => $atp['wh2_safe'],
                        'stock_version' => $wooVersion,
                        'priority' => $normalizedPriority,
                    ],
                    "woo_stock:{$sku}:v{$wooVersion}",
                    $normalizedPriority
                );
            }

            return [
                'atp' => $atp,
                'snapp_pushes' => $stagedSnapp,
                'woo_version' => $wooVersion,
            ];
        });
    }

    /**
     * Enqueue a generic outbox event (e.g. urgent FBS recall alert, Berelian batch, or stock sync).
     */
    public function enqueue(
        string $target,
        string $eventType,
        string $aggregateKey,
        array $payload,
        string $idempotencyKey,
        ?int $stockVersion = null,
        string $priority = self::PRIORITY_NORMAL
    ): int {
        $normalizedPriority = ($priority === self::PRIORITY_HIGH) ? self::PRIORITY_HIGH : self::PRIORITY_NORMAL;
        $stmt = $this->db->prepare(
            "INSERT IGNORE INTO oms_integration_outbox
                (target, event_type, aggregate_key, stock_version, priority, payload, idempotency_key, status)
             VALUES
                (:target, :event_type, :aggregate_key, :stock_version, :priority, :payload, :ikey, 'PENDING')"
        );
        $stmt->execute([
            ':target' => $target,
            ':event_type' => $eventType,
            ':aggregate_key' => $aggregateKey,
            ':stock_version' => $stockVersion,
            ':priority' => $normalizedPriority,
            ':payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':ikey' => $idempotencyKey,
        ]);

        $id = (int) $this->db->lastInsertId();
        if ($id > 0) {
            return $id;
        }

        $lookup = $this->db->prepare("SELECT id FROM oms_integration_outbox WHERE idempotency_key = :ikey LIMIT 1");
        $lookup->execute([':ikey' => $idempotencyKey]);
        return (int) $lookup->fetchColumn();
    }

    public function getPending(string $target, int $limit = 50, ?int $vendorId = null): array
    {
        $safeLimit = max(1, min(500, $limit));
        $fetchLimit = ($vendorId !== null) ? min(500, $safeLimit * 4) : $safeLimit;
        $stmt = $this->db->prepare(
            "SELECT * FROM oms_integration_outbox
             WHERE target = :target
               AND status IN ('PENDING', 'FAILED')
               AND next_retry_at <= NOW()
             ORDER BY priority ASC, id ASC
             LIMIT :limit"
        );
        $stmt->bindValue(':target', $target);
        $stmt->bindValue(':limit', $fetchLimit, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if ($vendorId === null) {
            return $rows;
        }

        $filtered = [];
        foreach ($rows as $row) {
            $payload = json_decode((string) $row['payload'], true);
            if (is_array($payload) && isset($payload['vendor_id']) && (int) $payload['vendor_id'] === $vendorId) {
                $filtered[] = $row;
                if (count($filtered) >= $safeLimit) {
                    break;
                }
            }
        }
        return $filtered;
    }

    /**
     * Return dispatchable push queue items ordered HIGH first, automatically marking any
     * superseded items (stock_version < desired_version) as SKIPPED_STALE before returning.
     */
    public function getDispatchablePushQueue(string $target = 'SNAPP', int $limit = 50, ?int $vendorId = null): array
    {
        $candidates = $this->getPending($target, $limit, $vendorId);
        $dispatchable = [];

        foreach ($candidates as $row) {
            if ($row['event_type'] === 'STOCK_SYNC' && $row['stock_version'] !== null) {
                $check = $this->validateOrSkipStale((int) $row['id']);
                if (empty($check['dispatchable'])) {
                    continue;
                }
                $row = $check['item'];
            }
            $row['decoded_payload'] = json_decode((string) $row['payload'], true) ?: [];
            $dispatchable[] = $row;
        }

        return $dispatchable;
    }

    /**
     * Pre-dispatch Last-Write-Wins staleness guard.
     * If msg.stock_version < desired_version, immediately marks the outbox row SKIPPED_STALE.
     */
    public function validateOrSkipStale(int $outboxId): array
    {
        return OmsDb::transactional($this->db, function () use ($outboxId): array {
            $stmt = $this->db->prepare("SELECT * FROM oms_integration_outbox WHERE id = :id FOR UPDATE");
            $stmt->execute([':id' => $outboxId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                throw new OmsNotFoundException("Outbox item not found: {$outboxId}");
            }

            if (in_array($row['status'], ['SENT', 'SKIPPED_STALE'], true)) {
                return [
                    'dispatchable' => false,
                    'status' => $row['status'],
                    'item' => $row,
                ];
            }

            if ($row['event_type'] === 'STOCK_SYNC' && $row['stock_version'] !== null) {
                $msgVersion = (int) $row['stock_version'];

                if ($row['target'] === 'SNAPP') {
                    $payload = json_decode((string) $row['payload'], true);
                    if (is_array($payload) && isset($payload['vendor_id'], $payload['vendor_product_info_id'])) {
                        $pStmt = $this->db->prepare(
                            "SELECT desired_version, desired_stock
                             FROM oms_channel_stock_push
                             WHERE vendor_id = :vid AND vendor_product_info_id = :vpi
                             LIMIT 1
                             FOR UPDATE"
                        );
                        $pStmt->execute([
                            ':vid' => (int) $payload['vendor_id'],
                            ':vpi' => (string) $payload['vendor_product_info_id'],
                        ]);
                        $pushRow = $pStmt->fetch(PDO::FETCH_ASSOC);
                        if ($pushRow && $msgVersion < (int) $pushRow['desired_version']) {
                            $err = "Skipped stale outbox stock_version={$msgVersion} < desired_version={$pushRow['desired_version']}";
                            $this->db->prepare(
                                "UPDATE oms_integration_outbox SET status = 'SKIPPED_STALE', last_error = :err WHERE id = :id"
                            )->execute([':err' => $err, ':id' => $outboxId]);
                            $stmt->execute([':id' => $outboxId]);
                            return [
                                'dispatchable' => false,
                                'status' => 'SKIPPED_STALE',
                                'desired_version' => (int) $pushRow['desired_version'],
                                'item' => $stmt->fetch(PDO::FETCH_ASSOC),
                            ];
                        }
                    }
                } elseif ($row['target'] === 'WOO') {
                    $mStmt = $this->db->prepare(
                        "SELECT COALESCE(MAX(stock_version), 0)
                         FROM oms_integration_outbox
                         WHERE target = 'WOO' AND event_type = 'STOCK_SYNC' AND aggregate_key = :agg"
                    );
                    $mStmt->execute([':agg' => $row['aggregate_key']]);
                    $maxVer = (int) $mStmt->fetchColumn();
                    if ($msgVersion < $maxVer) {
                        $err = "Skipped stale WOO outbox stock_version={$msgVersion} < latest={$maxVer}";
                        $this->db->prepare(
                            "UPDATE oms_integration_outbox SET status = 'SKIPPED_STALE', last_error = :err WHERE id = :id"
                        )->execute([':err' => $err, ':id' => $outboxId]);
                        $stmt->execute([':id' => $outboxId]);
                        return [
                            'dispatchable' => false,
                            'status' => 'SKIPPED_STALE',
                            'desired_version' => $maxVer,
                            'item' => $stmt->fetch(PDO::FETCH_ASSOC),
                        ];
                    }
                }
            }

            return [
                'dispatchable' => true,
                'status' => $row['status'],
                'item' => $row,
            ];
        });
    }

    /**
     * Acquire MySQL advisory lock GET_LOCK(CONCAT('sync:', vendor_id, ':', vpi), timeout)
     * around the PATCH + ACK update cycle.
     */
    public function acquireChannelLock(int $vendorId, string $vpi, int $timeoutSeconds = 3): bool
    {
        $stmt = $this->db->prepare("SELECT GET_LOCK(CONCAT('sync:', :vid, ':', :vpi), :timeout)");
        $stmt->bindValue(':vid', $vendorId, PDO::PARAM_INT);
        $stmt->bindValue(':vpi', $vpi, PDO::PARAM_STR);
        $stmt->bindValue(':timeout', max(0, $timeoutSeconds), PDO::PARAM_INT);
        $stmt->execute();
        $res = ((int) $stmt->fetchColumn()) === 1;
        $stmt->closeCursor();
        return $res;
    }

    public function releaseChannelLock(int $vendorId, string $vpi): void
    {
        $stmt = $this->db->prepare("SELECT RELEASE_LOCK(CONCAT('sync:', :vid, ':', :vpi))");
        $stmt->bindValue(':vid', $vendorId, PDO::PARAM_INT);
        $stmt->bindValue(':vpi', $vpi, PDO::PARAM_STR);
        $stmt->execute();
        $stmt->fetchColumn();
        $stmt->closeCursor();
    }

    public function withChannelLock(int $vendorId, string $vpi, callable $fn, int $timeoutSeconds = 3)
    {
        if (!$this->acquireChannelLock($vendorId, $vpi, $timeoutSeconds)) {
            throw new OmsDomainException(
                "Could not acquire channel sync lock sync:{$vendorId}:{$vpi} within {$timeoutSeconds}s.",
                409,
                'CHANNEL_LOCK_TIMEOUT'
            );
        }
        try {
            return $fn();
        } finally {
            $this->releaseChannelLock($vendorId, $vpi);
        }
    }

    /**
     * Dispatch a single SNAPP outbox item safely under GET_LOCK('sync:{vendor_id}:{vpi}', 3),
     * checking LWW staleness BEFORE calling $sender($item) so stale stock is NEVER sent.
     *
     * @param callable $sender Receives $item row and returns int accepted_stock (or array ['accepted_stock'=>int]).
     */
    public function dispatchSingleItemWithLock(int $outboxId, callable $sender, int $lockTimeoutSeconds = 3): array
    {
        $preStmt = $this->db->prepare("SELECT * FROM oms_integration_outbox WHERE id = :id LIMIT 1");
        $preStmt->execute([':id' => $outboxId]);
        $preRow = $preStmt->fetch(PDO::FETCH_ASSOC);
        if (!$preRow) {
            throw new OmsNotFoundException("Outbox item not found: {$outboxId}");
        }

        $payload = json_decode((string) $preRow['payload'], true) ?: [];
        $vendorId = isset($payload['vendor_id']) ? (int) $payload['vendor_id'] : 0;
        $vpi = isset($payload['vendor_product_info_id']) ? (string) $payload['vendor_product_info_id'] : '';

        $executeDispatch = function () use ($outboxId, $sender): array {
            $check = $this->validateOrSkipStale($outboxId);
            if (empty($check['dispatchable'])) {
                return [
                    'dispatched' => false,
                    'status' => $check['status'],
                    'item' => $check['item'],
                ];
            }

            $item = $check['item'];
            $item['decoded_payload'] = json_decode((string) $item['payload'], true) ?: [];

            try {
                $sendRes = $sender($item);
                $accepted = is_array($sendRes)
                    ? (isset($sendRes['accepted_stock']) ? (int) $sendRes['accepted_stock'] : null)
                    : (is_numeric($sendRes) ? (int) $sendRes : null);
                $updated = $this->markResult($outboxId, 'SENT', null, $accepted);
                return [
                    'dispatched' => true,
                    'status' => $updated['status'],
                    'accepted_stock' => $accepted,
                    'item' => $updated,
                ];
            } catch (Throwable $e) {
                $updated = $this->markResult($outboxId, 'FAILED', $e->getMessage());
                return [
                    'dispatched' => false,
                    'status' => $updated['status'],
                    'error' => $e->getMessage(),
                    'item' => $updated,
                ];
            }
        };

        if ($preRow['target'] === 'SNAPP' && $vendorId > 0 && $vpi !== '') {
            return $this->withChannelLock($vendorId, $vpi, $executeDispatch, $lockTimeoutSeconds);
        }

        return $executeDispatch();
    }

    public function markResult(int $outboxId, string $status, ?string $error = null, ?int $acceptedStock = null): array
    {
        $allowed = ['PROCESSING', 'SENT', 'FAILED', 'SKIPPED_STALE'];
        if (!in_array($status, $allowed, true)) {
            throw new OmsValidationException("Invalid outbox status: {$status}");
        }

        return OmsDb::transactional($this->db, function () use ($outboxId, $status, $error, $acceptedStock): array {
            $stmt = $this->db->prepare("SELECT * FROM oms_integration_outbox WHERE id = :id FOR UPDATE");
            $stmt->execute([':id' => $outboxId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                throw new OmsNotFoundException("Outbox item not found: {$outboxId}");
            }
            if ($row['status'] === 'SKIPPED_STALE') {
                return $row;
            }

            $effectiveStatus = $status;
            $effectiveError = $error;

            // Check LWW staleness on SNAPP STOCK_SYNC before recording FAILED or updating watermark
            $payload = json_decode((string) $row['payload'], true);
            $isSnappStock = ($row['target'] === 'SNAPP' && $row['event_type'] === 'STOCK_SYNC'
                && is_array($payload) && isset($payload['vendor_id'], $payload['vendor_product_info_id']));

            if ($isSnappStock && $row['stock_version'] !== null) {
                $msgVer = (int) $row['stock_version'];
                $pSel = $this->db->prepare(
                    "SELECT desired_version, last_pushed_version
                     FROM oms_channel_stock_push
                     WHERE vendor_id = :vid AND vendor_product_info_id = :vpi
                     LIMIT 1
                     FOR UPDATE"
                );
                $pSel->execute([
                    ':vid' => (int) $payload['vendor_id'],
                    ':vpi' => (string) $payload['vendor_product_info_id'],
                ]);
                $pushRow = $pSel->fetch(PDO::FETCH_ASSOC);

                if ($pushRow && $msgVer < (int) $pushRow['desired_version'] && in_array($status, ['PROCESSING', 'FAILED'], true)) {
                    $effectiveStatus = 'SKIPPED_STALE';
                    $effectiveError = "Superseded by desired_version={$pushRow['desired_version']}";
                } elseif ($pushRow && $status === 'SENT' && $msgVer < (int) $pushRow['last_pushed_version']) {
                    // Never allow an older version to regress last_remote_accepted_stock
                    $effectiveStatus = 'SKIPPED_STALE';
                    $effectiveError = "Stale ack stock_version={$msgVer} < last_pushed_version={$pushRow['last_pushed_version']}";
                }
            }

            if ($effectiveStatus === 'FAILED') {
                $attempts = ((int) $row['attempts']) + 1;
                $backoffSeconds = min(3600, (int) (30 * (2 ** min(7, $attempts - 1))));
                $upd = $this->db->prepare(
                    "UPDATE oms_integration_outbox
                     SET status = 'FAILED',
                         attempts = :attempts,
                         next_retry_at = DATE_ADD(NOW(), INTERVAL :backoff SECOND),
                         last_error = :err
                     WHERE id = :id"
                );
                $upd->execute([
                    ':attempts' => $attempts,
                    ':backoff' => $backoffSeconds,
                    ':err' => $effectiveError,
                    ':id' => $outboxId,
                ]);
            } else {
                $upd = $this->db->prepare(
                    "UPDATE oms_integration_outbox
                     SET status = :status,
                         last_error = :err
                     WHERE id = :id"
                );
                $upd->execute([
                    ':status' => $effectiveStatus,
                    ':err' => $effectiveError,
                    ':id' => $outboxId,
                ]);
            }

            // Last-Write-Wins watermark update for Snapp stock pushes
            if ($effectiveStatus === 'SENT' && $isSnappStock) {
                $pushedVer = (int) ($row['stock_version'] ?? 0);
                $desired = (int) ($payload['desired_stock'] ?? 0);
                $accepted = $acceptedStock !== null ? max(0, $acceptedStock) : $desired;

                $pUpd = $this->db->prepare(
                    "UPDATE oms_channel_stock_push
                     SET last_pushed_stock = :pushed_stock,
                         last_pushed_version = GREATEST(last_pushed_version, :pushed_ver),
                         last_remote_accepted_stock = :accepted,
                         last_pushed_at = NOW(),
                         last_error = NULL
                     WHERE vendor_id = :vendor_id
                       AND vendor_product_info_id = :vpi
                       AND last_pushed_version <= :pushed_ver_check"
                );
                $pUpd->execute([
                    ':pushed_stock' => $desired,
                    ':pushed_ver' => $pushedVer,
                    ':accepted' => $accepted,
                    ':vendor_id' => (int) $payload['vendor_id'],
                    ':vpi' => (string) $payload['vendor_product_info_id'],
                    ':pushed_ver_check' => $pushedVer,
                ]);
            }

            $stmt->execute([':id' => $outboxId]);
            return $stmt->fetch(PDO::FETCH_ASSOC);
        });
    }

    private function enqueueOutboxVersioned(
        string $target,
        string $eventType,
        string $aggregateKey,
        int $stockVersion,
        array $payload,
        string $idempotencyKey,
        string $priority = self::PRIORITY_NORMAL
    ): void {
        $effectivePriority = ($priority === self::PRIORITY_HIGH) ? self::PRIORITY_HIGH : self::PRIORITY_NORMAL;

        if ($effectivePriority !== self::PRIORITY_HIGH) {
            $highStmt = $this->db->prepare(
                "SELECT 1 FROM oms_integration_outbox
                 WHERE target = :target
                   AND event_type = :event_type
                   AND aggregate_key = :aggregate_key
                   AND status IN ('PENDING', 'FAILED')
                   AND priority = 'HIGH'
                   AND stock_version IS NOT NULL
                   AND stock_version < :stock_version
                 LIMIT 1"
            );
            $highStmt->execute([
                ':target' => $target,
                ':event_type' => $eventType,
                ':aggregate_key' => $aggregateKey,
                ':stock_version' => $stockVersion,
            ]);
            if ($highStmt->fetchColumn()) {
                $effectivePriority = self::PRIORITY_HIGH;
                $payload['priority'] = self::PRIORITY_HIGH;
            }
        }

        $staleStmt = $this->db->prepare(
            "UPDATE oms_integration_outbox
             SET status = 'SKIPPED_STALE'
             WHERE target = :target
               AND event_type = :event_type
               AND aggregate_key = :aggregate_key
               AND status IN ('PENDING', 'FAILED')
               AND stock_version IS NOT NULL
               AND stock_version < :stock_version"
        );
        $staleStmt->execute([
            ':target' => $target,
            ':event_type' => $eventType,
            ':aggregate_key' => $aggregateKey,
            ':stock_version' => $stockVersion,
        ]);

        $this->enqueue($target, $eventType, $aggregateKey, $payload, $idempotencyKey, $stockVersion, $effectivePriority);
    }
}
