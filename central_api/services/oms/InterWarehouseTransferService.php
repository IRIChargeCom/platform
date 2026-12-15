<?php
/**
 * Package 2: Inter-Warehouse Transfer Service («انتقال کالا بین انبارها»).
 *
 * Guarantees:
 * - Atomic single-transaction transfer (source verification, deduct source, credit destination)
 * - Records document in oms_warehouse_transfers + oms_warehouse_transfer_items + oms_stock_movements
 * - Creates ZERO sales, returns, Pezhvak consignment payables/ledger entries, or Berelian batches
 * - Queues HIGH-priority ATP Outbox sync for affected SKUs
 */

require_once __DIR__ . '/OmsDb.php';
require_once __DIR__ . '/OmsExceptions.php';
require_once __DIR__ . '/OmsLocationService.php';
require_once __DIR__ . '/LedgerService.php';
require_once __DIR__ . '/OutboxService.php';
require_once __DIR__ . '/../../repositories/ProductVariantRepository.php';

class InterWarehouseTransferService
{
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

    public function listTransferLocations(): array
    {
        $all = $this->locationService->getPhysicalWarehouses();
        return array_values(array_filter($all, static function (array $loc): bool {
            return in_array($loc['location_type'], ['PHYSICAL_OWN', 'PHYSICAL_CONSIGNMENT_IN'], true);
        }));
    }

    public function executeTransfer(array $params): array
    {
        $fromLocId = (int) ($params['from_location_id'] ?? 0);
        $toLocId = (int) ($params['to_location_id'] ?? 0);
        $rawItems = isset($params['items']) && is_array($params['items']) ? $params['items'] : [];
        $note = trim((string) ($params['note'] ?? ''));
        $actor = $this->resolveActor(
            isset($params['actor_id']) ? (int) $params['actor_id'] : null,
            $params['actor_username'] ?? null
        );
        $idempotencyKey = trim((string) ($params['idempotency_key'] ?? ''));

        if ($fromLocId <= 0 || $toLocId <= 0) {
            throw new OmsValidationException('انبار مبدا و انبار مقصد الزامی هستند.');
        }
        if ($fromLocId === $toLocId) {
            throw new OmsValidationException('انبار مبدا و انبار مقصد نمی‌توانند یکسان باشند.');
        }
        if (empty($rawItems)) {
            throw new OmsValidationException('حداقل یک کالا برای انتقال بین انبارها اضافه کنید.');
        }

        $fromLoc = $this->locationService->getById($fromLocId);
        $toLoc = $this->locationService->getById($toLocId);

        if (!in_array($fromLoc['location_type'], ['PHYSICAL_OWN', 'PHYSICAL_CONSIGNMENT_IN'], true)
            || !in_array($toLoc['location_type'], ['PHYSICAL_OWN', 'PHYSICAL_CONSIGNMENT_IN'], true)) {
            throw new OmsValidationException('انتقال بین انبارها فقط بین انبارهای فیزیکی مجاز است.');
        }

        // Resolve & aggregate duplicate SKUs cleanly
        $aggregated = [];
        foreach ($rawItems as $raw) {
            $code = trim((string) ($raw['sku'] ?? ($raw['barcode'] ?? '')));
            $qty = (int) ($raw['qty'] ?? ($raw['quantity'] ?? 0));
            $itemNote = isset($raw['note']) ? mb_substr(trim((string) $raw['note']), 0, 250, 'UTF-8') : null;
            if ($code === '' || $qty <= 0) {
                throw new OmsValidationException('کد کالا و تعداد معتبر (بزرگتر از صفر) برای تمام ردیف‌ها الزامی است.');
            }
            $variant = $this->resolveVariant($code);
            $sku = (string) $variant['sku'];
            if (!isset($aggregated[$sku])) {
                $aggregated[$sku] = [
                    'sku' => $sku,
                    'variant' => $variant,
                    'qty' => 0,
                    'note' => $itemNote,
                ];
            }
            $aggregated[$sku]['qty'] += $qty;
            if ($itemNote) {
                $aggregated[$sku]['note'] = $itemNote;
            }
        }

        $skus = array_keys($aggregated);
        sort($skus, SORT_STRING);

        return OmsDb::transactional($this->db, function () use (
            $fromLocId,
            $toLocId,
            $fromLoc,
            $toLoc,
            $aggregated,
            $skus,
            $note,
            $actor,
            $idempotencyKey
        ): array {
            if ($idempotencyKey !== '') {
                $chk = $this->db->prepare("SELECT * FROM oms_warehouse_transfers WHERE transfer_number = :tn LIMIT 1 FOR UPDATE");
                $chk->execute([':tn' => $idempotencyKey]);
                $existing = $chk->fetch(PDO::FETCH_ASSOC);
                if ($existing) {
                    return [
                        'idempotent_replay' => true,
                        'transfer' => $this->hydrateTransfer($existing),
                    ];
                }
            }

            $transferNumber = $idempotencyKey !== ''
                ? mb_substr($idempotencyKey, 0, 64, 'UTF-8')
                : ('TRF-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3))));
            $transferGroupId = OmsDb::generateUuidV4();

            // Deterministic sorted lock on SKUs and both locations
            OmsDb::lockSkusAndBalances($this->db, $skus, [$fromLocId, $toLocId]);

            // Seed from legacy inventory if OMS balance is unseeded
            foreach ($skus as $sku) {
                if ($fromLoc['legacy_warehouse_id'] !== null) {
                    $this->bootstrapBalanceFromLegacyIfUnseeded($sku, $fromLocId, (int) $fromLoc['legacy_warehouse_id'], $actor['id']);
                }
                if ($toLoc['legacy_warehouse_id'] !== null) {
                    $this->bootstrapBalanceFromLegacyIfUnseeded($sku, $toLocId, (int) $toLoc['legacy_warehouse_id'], $actor['id']);
                }
            }

            // Re-read current balances after bootstrap & verify source stock for ALL items
            $balStmt = $this->db->prepare(
                "SELECT sku, location_id, on_hand
                 FROM oms_stock_balances
                 WHERE sku = :sku AND location_id IN (:fl, :tl)
                 FOR UPDATE"
            );
            $currentBalances = [];
            foreach ($skus as $sku) {
                $balStmt->execute([':sku' => $sku, ':fl' => $fromLocId, ':tl' => $toLocId]);
                $fromOnHand = 0;
                $toOnHand = 0;
                foreach ($balStmt->fetchAll(PDO::FETCH_ASSOC) as $br) {
                    if ((int) $br['location_id'] === $fromLocId) {
                        $fromOnHand = (int) $br['on_hand'];
                    } elseif ((int) $br['location_id'] === $toLocId) {
                        $toOnHand = (int) $br['on_hand'];
                    }
                }
                $reqQty = $aggregated[$sku]['qty'];
                if ($fromOnHand < $reqQty) {
                    $vName = $aggregated[$sku]['variant']['full_name'] ?: $sku;
                    throw new InsufficientStockException(
                        "موجودی «{$vName}» ({$sku}) در {$fromLoc['name']} کافی نیست! (موجودی فعلی: {$fromOnHand} | درخواستی: {$reqQty})",
                        [
                            'sku' => $sku,
                            'from_location_id' => $fromLocId,
                            'available' => $fromOnHand,
                            'requested' => $reqQty,
                        ]
                    );
                }
                $currentBalances[$sku] = ['from' => $fromOnHand, 'to' => $toOnHand];
            }

            $totalQty = array_sum(array_column($aggregated, 'qty'));
            $insHeader = $this->db->prepare(
                "INSERT INTO oms_warehouse_transfers
                    (transfer_number, transfer_group_id, from_location_id, to_location_id, total_items, total_qty, note, actor_user_id, actor_username)
                 VALUES
                    (:tnum, :tgid, :floc, :tloc, :titems, :tqty, :note, :auid, :auname)"
            );
            $insHeader->execute([
                ':tnum' => $transferNumber,
                ':tgid' => $transferGroupId,
                ':floc' => $fromLocId,
                ':tloc' => $toLocId,
                ':titems' => count($skus),
                ':tqty' => $totalQty,
                ':note' => $note !== '' ? mb_substr($note, 0, 500, 'UTF-8') : null,
                ':auid' => $actor['id'],
                ':auname' => $actor['username'],
            ]);
            $transferId = (int) $this->db->lastInsertId();

            $insItem = $this->db->prepare(
                "INSERT INTO oms_warehouse_transfer_items
                    (transfer_id, sku, qty, from_on_hand_before, from_on_hand_after, to_on_hand_before, to_on_hand_after, movement_id, item_note)
                 VALUES
                    (:tid, :sku, :qty, :fb, :fa, :tb, :ta, :mid, :note)"
            );
            $stampMov = $this->db->prepare(
                "UPDATE oms_stock_movements SET actor_user_id = :auid, actor_username = :auname WHERE id = :mid"
            );

            foreach ($skus as $sku) {
                $item = $aggregated[$sku];
                $qty = $item['qty'];
                $itemNote = $item['note'] ?: $note;
                $movNote = "انتقال از {$fromLoc['name']} به {$toLoc['name']}" . ($itemNote ? " — {$itemNote}" : '');

                $mov = $this->ledgerService->move(
                    $sku,
                    $fromLocId,
                    $toLocId,
                    $qty,
                    'INTER_WAREHOUSE_TRANSFER',
                    "trf:{$transferNumber}:{$sku}",
                    null,
                    $transferGroupId,
                    'INTER_WAREHOUSE_TRANSFER',
                    $transferNumber,
                    $actor['id'],
                    $movNote,
                    'PACHIN',
                    false
                );
                $stampMov->execute([
                    ':auid' => $actor['id'],
                    ':auname' => $actor['username'],
                    ':mid' => (int) $mov['id'],
                ]);

                // Sync legacy inventory balances without creating sales or accounting docs
                if ($fromLoc['legacy_warehouse_id'] !== null) {
                    $this->applyLegacyInventoryDelta($sku, (int) $fromLoc['legacy_warehouse_id'], -$qty, $transferNumber, $movNote);
                }
                if ($toLoc['legacy_warehouse_id'] !== null) {
                    $this->applyLegacyInventoryDelta($sku, (int) $toLoc['legacy_warehouse_id'], +$qty, $transferNumber, $movNote);
                }

                $fb = $currentBalances[$sku]['from'];
                $tb = $currentBalances[$sku]['to'];
                $insItem->execute([
                    ':tid' => $transferId,
                    ':sku' => $sku,
                    ':qty' => $qty,
                    ':fb' => $fb,
                    ':fa' => $fb - $qty,
                    ':tb' => $tb,
                    ':ta' => $tb + $qty,
                    ':mid' => (int) $mov['id'],
                    ':note' => $item['note'],
                ]);

                // Queue HIGH priority ATP recalculation for affected SKU
                $this->outboxService->syncSkuPushTargets($sku, true, OutboxService::PRIORITY_HIGH);
            }

            $tStmt = $this->db->prepare("SELECT * FROM oms_warehouse_transfers WHERE id = :id LIMIT 1");
            $tStmt->execute([':id' => $transferId]);
            return [
                'idempotent_replay' => false,
                'transfer' => $this->hydrateTransfer($tStmt->fetch(PDO::FETCH_ASSOC)),
            ];
        });
    }

    public function listTransfers(array $filters = []): array
    {
        $fromLocId = !empty($filters['from_location_id']) ? (int) $filters['from_location_id'] : 0;
        $toLocId = !empty($filters['to_location_id']) ? (int) $filters['to_location_id'] : 0;
        $dateFrom = trim((string) ($filters['date_from'] ?? ''));
        $dateTo = trim((string) ($filters['date_to'] ?? ''));
        $q = ProductVariantRepository::normalizeDigits(trim((string) ($filters['q'] ?? '')));
        $limit = max(1, min(200, (int) ($filters['limit'] ?? 60)));

        $where = ['1=1'];
        $params = [];
        if ($fromLocId > 0) {
            $where[] = 't.from_location_id = :floc';
            $params[':floc'] = $fromLocId;
        }
        if ($toLocId > 0) {
            $where[] = 't.to_location_id = :tloc';
            $params[':tloc'] = $toLocId;
        }
        if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $where[] = 'DATE(t.created_at) >= :df';
            $params[':df'] = $dateFrom;
        }
        if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $where[] = 'DATE(t.created_at) <= :dt';
            $params[':dt'] = $dateTo;
        }
        if ($q !== '') {
            $where[] = "(t.transfer_number LIKE :q1 OR t.note LIKE :q2 OR t.actor_username LIKE :q3 OR EXISTS (
                SELECT 1 FROM oms_warehouse_transfer_items ti
                LEFT JOIN product_variants pv ON pv.sku = ti.sku
                WHERE ti.transfer_id = t.id AND (ti.sku LIKE :q4 OR pv.full_name LIKE :q5)
            ))";
            $like = '%' . $q . '%';
            $params[':q1'] = $like;
            $params[':q2'] = $like;
            $params[':q3'] = $like;
            $params[':q4'] = $like;
            $params[':q5'] = $like;
        }

        $whereSql = implode(' AND ', $where);
        $sql = "
            SELECT t.*,
                   lf.code AS from_code, lf.name AS from_name,
                   lt.code AS to_code, lt.name AS to_name
            FROM oms_warehouse_transfers t
            LEFT JOIN oms_locations lf ON lf.id = t.from_location_id
            LEFT JOIN oms_locations lt ON lt.id = t.to_location_id
            WHERE {$whereSql}
            ORDER BY t.id DESC
            LIMIT {$limit}
        ";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $transfers = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($transfers)) {
            return ['transfers' => []];
        }

        $ids = array_map(static fn($r) => (int) $r['id'], $transfers);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $iStmt = $this->db->prepare(
            "SELECT ti.*, pv.full_name, pv.size, c.name AS color_name
             FROM oms_warehouse_transfer_items ti
             LEFT JOIN product_variants pv ON pv.sku = ti.sku
             LEFT JOIN colors c ON c.id = pv.color_id
             WHERE ti.transfer_id IN ({$ph})
             ORDER BY ti.id ASC"
        );
        $iStmt->execute($ids);
        $itemsByTransfer = [];
        foreach ($iStmt->fetchAll(PDO::FETCH_ASSOC) as $it) {
            $itemsByTransfer[(int) $it['transfer_id']][] = $it;
        }

        foreach ($transfers as &$t) {
            $tid = (int) $t['id'];
            $t['id'] = $tid;
            $t['from_label'] = !empty($t['from_name']) ? $t['from_name'] : OmsLocationService::defaultLabelForCode((string) ($t['from_code'] ?? ''));
            $t['to_label'] = !empty($t['to_name']) ? $t['to_name'] : OmsLocationService::defaultLabelForCode((string) ($t['to_code'] ?? ''));
            $t['items'] = $itemsByTransfer[$tid] ?? [];
        }

        return ['transfers' => $transfers];
    }

    private function hydrateTransfer(array $row): array
    {
        $tid = (int) $row['id'];
        $fromLoc = $this->locationService->getById((int) $row['from_location_id']);
        $toLoc = $this->locationService->getById((int) $row['to_location_id']);
        $iStmt = $this->db->prepare(
            "SELECT ti.*, pv.full_name, pv.size, c.name AS color_name
             FROM oms_warehouse_transfer_items ti
             LEFT JOIN product_variants pv ON pv.sku = ti.sku
             LEFT JOIN colors c ON c.id = pv.color_id
             WHERE ti.transfer_id = :tid
             ORDER BY ti.id ASC"
        );
        $iStmt->execute([':tid' => $tid]);
        $row['id'] = $tid;
        $row['from_code'] = $fromLoc['code'];
        $row['from_label'] = $fromLoc['name'];
        $row['to_code'] = $toLoc['code'];
        $row['to_label'] = $toLoc['name'];
        $row['items'] = $iStmt->fetchAll(PDO::FETCH_ASSOC);
        return $row;
    }

    private function resolveVariant(string $barcode): array
    {
        $code = ProductVariantRepository::normalizeDigits(trim($barcode));
        $isNumeric = ctype_digit($code) && (int) $code > 0;
        $stmt = $this->db->prepare(
            "SELECT pv.sku, pv.ItemCode, pv.full_name, pv.size, c.name AS color_name
             FROM product_variants pv
             LEFT JOIN colors c ON c.id = pv.color_id
             WHERE pv.sku = :sku " . ($isNumeric ? " OR pv.ItemCode = :ic" : "") . "
             LIMIT 1"
        );
        $params = [':sku' => $code];
        if ($isNumeric) {
            $params[':ic'] = (int) $code;
        }
        $stmt->execute($params);
        $v = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$v) {
            throw new OmsNotFoundException("کالا یا بارکد «{$code}» یافت نشد.");
        }
        return $v;
    }

    private function bootstrapBalanceFromLegacyIfUnseeded(string $sku, int $locId, int $legacyWhId, ?int $actorId): void
    {
        $chk = $this->db->prepare("SELECT COUNT(*) FROM oms_stock_balances WHERE sku = :sku AND location_id = :lid");
        $chk->execute([':sku' => $sku, ':lid' => $locId]);
        if ((int) $chk->fetchColumn() > 0) {
            return;
        }
        $invStmt = $this->db->prepare("SELECT quantity FROM inventory WHERE warehouse_id = :wid AND sku = :sku LIMIT 1");
        $invStmt->execute([':wid' => $legacyWhId, ':sku' => $sku]);
        $legacyQty = $invStmt->fetchColumn();
        if ($legacyQty === false || (int) $legacyQty === 0) {
            return;
        }
        $qty = (int) $legacyQty;
        $this->db->prepare(
            "INSERT INTO oms_stock_balances (sku, location_id, on_hand, stock_version)
             VALUES (:sku, :lid, :qty, 1)
             ON DUPLICATE KEY UPDATE on_hand = on_hand"
        )->execute([':sku' => $sku, ':lid' => $locId, ':qty' => $qty]);

        $this->db->prepare(
            "INSERT IGNORE INTO oms_stock_movements
                (idempotency_key, sku, from_location_id, to_location_id, qty, reason, ref_type, ref_id, actor_id, actor_source, note)
             VALUES (:ikey, :sku, :floc, :tloc, :qty, 'INITIAL_OPENING', 'AUTO_BOOTSTRAP', :ref, :aid, 'SYSTEM', 'Auto-seeded from legacy inventory on transfer')"
        )->execute([
            ':ikey' => "auto_boot:{$sku}:l{$locId}",
            ':sku' => $sku,
            ':floc' => $qty < 0 ? $locId : null,
            ':tloc' => $qty > 0 ? $locId : null,
            ':qty' => abs($qty),
            ':ref' => "wh:{$legacyWhId}",
            ':aid' => $actorId,
        ]);
    }

    private function applyLegacyInventoryDelta(string $sku, int $warehouseId, int $delta, string $refId, string $reason): void
    {
        $sel = $this->db->prepare("SELECT quantity FROM inventory WHERE warehouse_id = :wid AND sku = :sku FOR UPDATE");
        $sel->execute([':wid' => $warehouseId, ':sku' => $sku]);
        $curr = $sel->fetchColumn();
        $newQty = ($curr !== false ? (int) $curr : 0) + $delta;

        $this->db->prepare(
            "INSERT INTO inventory (warehouse_id, sku, quantity) VALUES (:wid, :sku, :qty)
             ON DUPLICATE KEY UPDATE quantity = :qty2"
        )->execute([':wid' => $warehouseId, ':sku' => $sku, ':qty' => $newQty, ':qty2' => $newQty]);

        $this->db->prepare(
            "INSERT INTO inventory_movements (sku, warehouse_id, quantity_change, quantity_after_change, event_type, reference_id, reason)
             VALUES (:sku, :wid, :chg, :after, 'INTER_WAREHOUSE_TRANSFER', :ref, :reason)"
        )->execute([
            ':sku' => $sku,
            ':wid' => $warehouseId,
            ':chg' => $delta,
            ':after' => $newQty,
            ':ref' => $refId,
            ':reason' => mb_substr($reason, 0, 250, 'UTF-8'),
        ]);
    }

    private function resolveActor(?int $actorId, ?string $actorUsername): array
    {
        $id = ($actorId !== null && $actorId > 0) ? $actorId : null;
        $uname = $actorUsername !== null ? trim($actorUsername) : null;
        if ($id !== null && ($uname === null || $uname === '')) {
            $st = $this->db->prepare("SELECT username FROM users WHERE id = :id LIMIT 1");
            $st->execute([':id' => $id]);
            $uname = $st->fetchColumn() ?: null;
        }
        return ['id' => $id, 'username' => $uname ?: null];
    }
}
