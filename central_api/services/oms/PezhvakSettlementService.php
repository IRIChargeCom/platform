<?php
/**
 * Phase 6 + Package 2 Pezhvak Consignment Current Account Ledger & Settlement Service (Hesabix-Ready).
 */

require_once __DIR__ . '/OmsDb.php';
require_once __DIR__ . '/OmsExceptions.php';

class PezhvakSettlementService
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function getCommissionPercent(): float
    {
        $pct = (float) ($this->db->query(
            "SELECT setting_value FROM system_settings WHERE setting_key = 'berelian_pezhvak_commission_percent' LIMIT 1"
        )->fetchColumn() ?: 14);
        return $pct >= 0 ? $pct : 14.0;
    }

    public static function hasLedgerTable(PDO $db): bool
    {
        $st = $db->prepare(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'oms_partner_ledger_entries'"
        );
        $st->execute();
        return ((int) $st->fetchColumn()) > 0;
    }

    /**
     * Idempotently projects a single oms_pezhvak_payables row into oms_partner_ledger_entries
     * (`CONSIGNMENT_SALE`, `COMMISSION`, and if applicable `CONSIGNMENT_RETURN` / legacy `PAYMENT`).
     */
    public static function syncPayableRowToLedger(PDO $db, int $payableId): void
    {
        if ($payableId <= 0 || !self::hasLedgerTable($db)) {
            return;
        }
        $stmt = $db->prepare(
            "SELECT p.*, u.order_number
             FROM oms_pezhvak_payables p
             LEFT JOIN oms_units u ON u.id = p.unit_id
             WHERE p.id = :id LIMIT 1"
        );
        $stmt->execute([':id' => $payableId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return;
        }
        self::insertEntriesForPayableRow($db, $row);
    }

    /**
     * Ensures all historical oms_pezhvak_payables rows are reflected in oms_partner_ledger_entries.
     */
    public function syncPayablesToLedger(): void
    {
        if (!self::hasLedgerTable($this->db)) {
            return;
        }
        $rows = $this->db->query(
            "SELECT p.*, u.order_number
             FROM oms_pezhvak_payables p
             LEFT JOIN oms_units u ON u.id = p.unit_id
             ORDER BY p.id ASC"
        )->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as $row) {
            self::insertEntriesForPayableRow($this->db, $row);
        }
    }

    private static function insertEntriesForPayableRow(PDO $db, array $row): void
    {
        $pid = (int) $row['id'];
        $vendorId = !empty($row['vendor_id']) ? (int) $row['vendor_id'] : null;
        $unitId = !empty($row['unit_id']) ? (int) $row['unit_id'] : null;
        $orderNumber = !empty($row['order_number']) ? (string) $row['order_number'] : null;
        $sku = (string) ($row['sku'] ?? '');
        $createdDate = !empty($row['created_at']) ? substr((string) $row['created_at'], 0, 10) : date('Y-m-d');
        $settledDate = !empty($row['settled_at']) ? substr((string) $row['settled_at'], 0, 10) : $createdDate;
        $baseCost = round((float) ($row['base_cost'] ?? 0), 0);
        $feeRate = round((float) ($row['fee_rate'] ?? 0), 4);
        $feeAmount = round((float) ($row['fee_amount'] ?? 0), 0);
        $totalPayable = round((float) ($row['total_payable'] ?? ($baseCost + $feeAmount)), 0);

        $ins = $db->prepare(
            "INSERT IGNORE INTO oms_partner_ledger_entries
                (partner_code, vendor_id, entry_type, direction, amount, signed_amount, entry_date,
                 payable_id, unit_id, order_number, sku, commission_rate, reference_no, description, idempotency_key)
             VALUES
                ('PEZHVAK', :vid, :etype, :dir, :amt, :samt, :edate,
                 :pid, :uid, :onum, :sku, :crate, :ref, :descr, :ikey)"
        );

        if ($baseCost > 0) {
            $ins->execute([
                ':vid' => $vendorId,
                ':etype' => 'CONSIGNMENT_SALE',
                ':dir' => 'CREDIT',
                ':amt' => $baseCost,
                ':samt' => $baseCost,
                ':edate' => $createdDate,
                ':pid' => $pid,
                ':uid' => $unitId,
                ':onum' => $orderNumber,
                ':sku' => $sku,
                ':crate' => $feeRate,
                ':ref' => $orderNumber ?: ("U-{$unitId}"),
                ':descr' => "فروش کالای امانی ({$sku})" . ($orderNumber ? " - سفارش {$orderNumber}" : ''),
                ':ikey' => "sale:{$pid}",
            ]);
        }

        if ($feeAmount > 0) {
            $pctLabel = rtrim(rtrim(number_format($feeRate * 100, 2, '.', ''), '0'), '.');
            $ins->execute([
                ':vid' => $vendorId,
                ':etype' => 'COMMISSION',
                ':dir' => 'CREDIT',
                ':amt' => $feeAmount,
                ':samt' => $feeAmount,
                ':edate' => $createdDate,
                ':pid' => $pid,
                ':uid' => $unitId,
                ':onum' => $orderNumber,
                ':sku' => $sku,
                ':crate' => $feeRate,
                ':ref' => $orderNumber ?: ("U-{$unitId}"),
                ':descr' => "کارمزد امانی ({$pctLabel}٪) - {$sku}" . ($orderNumber ? " - سفارش {$orderNumber}" : ''),
                ':ikey' => "comm:{$pid}",
            ]);
        }

        if (($row['status'] ?? '') === 'REVERSED_BY_AGREEMENT') {
            $revAmt = $baseCost + (!empty($row['return_fee_refunded']) ? $feeAmount : 0);
            if ($revAmt > 0) {
                $ins->execute([
                    ':vid' => $vendorId,
                    ':etype' => 'CONSIGNMENT_RETURN',
                    ':dir' => 'DEBIT',
                    ':amt' => $revAmt,
                    ':samt' => -$revAmt,
                    ':edate' => $settledDate,
                    ':pid' => $pid,
                    ':uid' => $unitId,
                    ':onum' => $orderNumber,
                    ':sku' => $sku,
                    ':crate' => $feeRate,
                    ':ref' => "PEZH_REV:{$pid}",
                    ':descr' => trim((string) ($row['settlement_note'] ?: "عودت توافقی کالای امانی ({$sku})")),
                    ':ikey' => "rev:{$pid}",
                ]);
            }
        } elseif (($row['status'] ?? '') === 'SETTLED') {
            if ($totalPayable > 0) {
                $ins->execute([
                    ':vid' => $vendorId,
                    ':etype' => 'PAYMENT',
                    ':dir' => 'DEBIT',
                    ':amt' => $totalPayable,
                    ':samt' => -$totalPayable,
                    ':edate' => $settledDate,
                    ':pid' => $pid,
                    ':uid' => $unitId,
                    ':onum' => $orderNumber,
                    ':sku' => $sku,
                    ':crate' => null,
                    ':ref' => $row['settlement_ref'] ?: ("PEZH-SET-{$pid}"),
                    ':descr' => trim((string) ($row['settlement_note'] ?: "تسویه بدهی امانی ({$sku})")),
                    ':ikey' => "settle:{$pid}",
                ]);
            }
        }
    }

    public function getDashboard(array $filters = []): array
    {
        $this->syncPayablesToLedger();

        $status = strtoupper(trim((string) ($filters['status'] ?? 'ALL')));
        $dateFrom = trim((string) ($filters['date_from'] ?? ''));
        $dateTo = trim((string) ($filters['date_to'] ?? ''));
        $vendorId = isset($filters['vendor_id']) && $filters['vendor_id'] !== '' ? (int) $filters['vendor_id'] : null;

        $where = ["1=1"];
        $params = [];
        if (in_array($status, ['OPEN', 'SETTLED', 'REVERSED_BY_AGREEMENT'], true)) {
            $where[] = "p.status = :st";
            $params[':st'] = $status;
        }
        if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $where[] = "DATE(p.created_at) >= :df";
            $params[':df'] = $dateFrom;
        }
        if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $where[] = "DATE(p.created_at) <= :dt";
            $params[':dt'] = $dateTo;
        }
        if ($vendorId !== null && $vendorId > 0) {
            $where[] = "p.vendor_id = :vid";
            $params[':vid'] = $vendorId;
        }

        $whereSql = implode(' AND ', $where);
        $sql = "
            SELECT p.*,
                   u.order_number, u.channel, u.channel_code, u.customer_name, u.state AS unit_state,
                   u.ordered_sku, u.shipped_sku, u.berelian_batch_id AS unit_berelian_batch_id,
                   pv.full_name, pv.size,
                   v.label AS vendor_label,
                   usr.username AS settled_by_username
            FROM oms_pezhvak_payables p
            LEFT JOIN oms_units u ON u.id = p.unit_id
            LEFT JOIN product_variants pv ON pv.sku = p.sku
            LEFT JOIN oms_vendors v ON v.id = p.vendor_id
            LEFT JOIN users usr ON usr.id = p.settled_by_user_id
            WHERE {$whereSql}
            ORDER BY FIELD(p.status, 'OPEN', 'SETTLED', 'REVERSED_BY_AGREEMENT'), p.id DESC
            LIMIT 300
        ";
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $sumStmt = $this->db->prepare(
            "SELECT
                SUM(CASE WHEN p.status = 'OPEN' THEN 1 ELSE 0 END) AS open_count,
                COALESCE(SUM(CASE WHEN p.status = 'OPEN' THEN p.base_cost ELSE 0 END), 0) AS open_base_cost,
                COALESCE(SUM(CASE WHEN p.status = 'OPEN' THEN p.fee_amount ELSE 0 END), 0) AS open_fee_amount,
                COALESCE(SUM(CASE WHEN p.status = 'OPEN' THEN p.total_payable ELSE 0 END), 0) AS open_total_payable,
                SUM(CASE WHEN p.status = 'SETTLED' THEN 1 ELSE 0 END) AS settled_count,
                COALESCE(SUM(CASE WHEN p.status = 'SETTLED' THEN p.total_payable ELSE 0 END), 0) AS settled_total_payable,
                SUM(CASE WHEN p.status = 'REVERSED_BY_AGREEMENT' THEN 1 ELSE 0 END) AS reversed_count
             FROM oms_pezhvak_payables p
             WHERE {$whereSql}"
        );
        $sumStmt->execute($params);
        $summary = $sumStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $commPct = $this->getCommissionPercent();
        $ledger = $this->getLedgerStatement([
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'vendor_id' => $vendorId,
            'entry_type' => $filters['entry_type'] ?? 'ALL',
        ]);

        return [
            'commission_percent' => $commPct,
            'summary' => [
                'open_count' => (int) ($summary['open_count'] ?? 0),
                'open_base_cost' => (float) ($summary['open_base_cost'] ?? 0),
                'open_fee_amount' => (float) ($summary['open_fee_amount'] ?? 0),
                'open_total_payable' => (float) ($summary['open_total_payable'] ?? 0),
                'settled_count' => (int) ($summary['settled_count'] ?? 0),
                'settled_total_payable' => (float) ($summary['settled_total_payable'] ?? 0),
                'reversed_count' => (int) ($summary['reversed_count'] ?? 0),
            ],
            'items' => $items,
            'ledger' => $ledger,
        ];
    }

    public function getLedgerStatement(array $filters = []): array
    {
        $this->syncPayablesToLedger();
        $commPct = $this->getCommissionPercent();

        if (!self::hasLedgerTable($this->db)) {
            return [
                'commission_percent' => $commPct,
                'opening_balance' => 0.0,
                'closing_balance' => 0.0,
                'period_summary' => [
                    'consignment_sales' => 0.0,
                    'commissions' => 0.0,
                    'consignment_returns' => 0.0,
                    'manual_credits' => 0.0,
                    'manual_debits' => 0.0,
                    'payments' => 0.0,
                    'net_change' => 0.0,
                ],
                'entries' => [],
            ];
        }

        $dateFrom = trim((string) ($filters['date_from'] ?? ''));
        $dateTo = trim((string) ($filters['date_to'] ?? ''));
        $entryType = strtoupper(trim((string) ($filters['entry_type'] ?? 'ALL')));
        $vendorId = isset($filters['vendor_id']) && $filters['vendor_id'] !== '' ? (int) $filters['vendor_id'] : null;

        $baseWhere = ["l.partner_code = 'PEZHVAK'"];
        $baseParams = [];
        if ($vendorId !== null && $vendorId > 0) {
            $baseWhere[] = "l.vendor_id = :vid";
            $baseParams[':vid'] = $vendorId;
        }

        $openingBalance = 0.0;
        if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $opWhere = array_merge($baseWhere, ["l.entry_date < :df_open"]);
            $opParams = $baseParams + [':df_open' => $dateFrom];
            $opSql = "SELECT COALESCE(SUM(l.signed_amount), 0) FROM oms_partner_ledger_entries l WHERE " . implode(' AND ', $opWhere);
            $opStmt = $this->db->prepare($opSql);
            $opStmt->execute($opParams);
            $openingBalance = (float) $opStmt->fetchColumn();
        }

        $periodWhere = $baseWhere;
        $periodParams = $baseParams;
        if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $periodWhere[] = "l.entry_date >= :df";
            $periodParams[':df'] = $dateFrom;
        }
        if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $periodWhere[] = "l.entry_date <= :dt";
            $periodParams[':dt'] = $dateTo;
        }
        $periodWhereSql = implode(' AND ', $periodWhere);

        $sumSql = "
            SELECT
                COALESCE(SUM(CASE WHEN l.entry_type = 'CONSIGNMENT_SALE' THEN l.amount ELSE 0 END), 0) AS consignment_sales,
                COALESCE(SUM(CASE WHEN l.entry_type = 'COMMISSION' THEN l.amount ELSE 0 END), 0) AS commissions,
                COALESCE(SUM(CASE WHEN l.entry_type = 'CONSIGNMENT_RETURN' THEN l.amount ELSE 0 END), 0) AS consignment_returns,
                COALESCE(SUM(CASE WHEN l.entry_type = 'MANUAL_CREDIT' THEN l.amount ELSE 0 END), 0) AS manual_credits,
                COALESCE(SUM(CASE WHEN l.entry_type = 'MANUAL_DEBIT' THEN l.amount ELSE 0 END), 0) AS manual_debits,
                COALESCE(SUM(CASE WHEN l.entry_type = 'PAYMENT' THEN l.amount ELSE 0 END), 0) AS payments,
                COALESCE(SUM(l.signed_amount), 0) AS net_change
            FROM oms_partner_ledger_entries l
            WHERE {$periodWhereSql}
        ";
        $sumStmt = $this->db->prepare($sumSql);
        $sumStmt->execute($periodParams);
        $ps = $sumStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $listSql = "
            SELECT l.*,
                   u.customer_name, u.channel_code, u.channel,
                   pv.full_name AS product_name, pv.size,
                   v.label AS vendor_label
            FROM oms_partner_ledger_entries l
            LEFT JOIN oms_units u ON u.id = l.unit_id
            LEFT JOIN product_variants pv ON pv.sku = l.sku
            LEFT JOIN oms_vendors v ON v.id = l.vendor_id
            WHERE {$periodWhereSql}
            ORDER BY l.entry_date ASC, l.id ASC
            LIMIT 1500
        ";
        $listStmt = $this->db->prepare($listSql);
        $listStmt->execute($periodParams);
        $rawEntries = $listStmt->fetchAll(PDO::FETCH_ASSOC);

        $running = $openingBalance;
        $entries = [];
        $validTypes = ['CONSIGNMENT_SALE', 'CONSIGNMENT_RETURN', 'COMMISSION', 'PAYMENT', 'MANUAL_CREDIT', 'MANUAL_DEBIT'];
        foreach ($rawEntries as $row) {
            $running += (float) $row['signed_amount'];
            $row['running_balance'] = $running;
            $row['credit_amount'] = ($row['direction'] === 'CREDIT') ? (float) $row['amount'] : 0.0;
            $row['debit_amount'] = ($row['direction'] === 'DEBIT') ? (float) $row['amount'] : 0.0;
            if ($entryType === 'ALL' || !in_array($entryType, $validTypes, true) || $row['entry_type'] === $entryType) {
                $entries[] = $row;
            }
        }

        $closingBalance = $openingBalance + (float) ($ps['net_change'] ?? 0);

        return [
            'commission_percent' => $commPct,
            'opening_balance' => round($openingBalance, 0),
            'closing_balance' => round($closingBalance, 0),
            'period_summary' => [
                'consignment_sales' => round((float) ($ps['consignment_sales'] ?? 0), 0),
                'commissions' => round((float) ($ps['commissions'] ?? 0), 0),
                'consignment_returns' => round((float) ($ps['consignment_returns'] ?? 0), 0),
                'manual_credits' => round((float) ($ps['manual_credits'] ?? 0), 0),
                'manual_debits' => round((float) ($ps['manual_debits'] ?? 0), 0),
                'payments' => round((float) ($ps['payments'] ?? 0), 0),
                'net_change' => round((float) ($ps['net_change'] ?? 0), 0),
            ],
            'entries' => array_reverse($entries),
        ];
    }

    public function recordPayment(array $params, array $actor = []): array
    {
        $amount = round((float) ($params['amount'] ?? 0), 0);
        if ($amount <= 0) {
            throw new OmsValidationException('مبلغ پرداخت باید بزرگ‌تر از صفر باشد.');
        }
        $entryDate = $this->normalizeEntryDate($params['entry_date'] ?? null);
        $refNo = mb_substr(trim((string) ($params['reference_no'] ?? '')), 0, 100, 'UTF-8');
        $description = mb_substr(trim((string) ($params['description'] ?? 'پرداخت مرحله‌ای / علی‌الحساب به پژواک')), 0, 480, 'UTF-8');
        if ($description === '') {
            $description = 'پرداخت مرحله‌ای / علی‌الحساب به پژواک';
        }
        $vendorId = isset($params['vendor_id']) && (int) $params['vendor_id'] > 0 ? (int) $params['vendor_id'] : null;
        $ikey = trim((string) ($params['idempotency_key'] ?? ('pay_' . bin2hex(random_bytes(8)))));
        $actorInfo = $this->resolveActor($actor['actor_id'] ?? ($actor['id'] ?? null), $actor['actor_username'] ?? ($actor['username'] ?? null));

        return $this->insertManualLedgerRow([
            'vendor_id' => $vendorId,
            'entry_type' => 'PAYMENT',
            'direction' => 'DEBIT',
            'amount' => $amount,
            'signed_amount' => -$amount,
            'entry_date' => $entryDate,
            'reference_no' => $refNo !== '' ? $refNo : ('PEZH-PAY-' . date('ymdHis')),
            'description' => $description,
            'actor_user_id' => $actorInfo['id'],
            'actor_username' => $actorInfo['username'],
            'idempotency_key' => $ikey,
            'external_accounting_provider' => !empty($params['external_accounting_provider']) ? trim((string) $params['external_accounting_provider']) : null,
            'external_accounting_id' => !empty($params['external_accounting_id']) ? trim((string) $params['external_accounting_id']) : null,
        ]);
    }

    public function recordManualVoucher(array $params, array $actor = []): array
    {
        $rawType = strtoupper(trim((string) ($params['voucher_type'] ?? ($params['entry_type'] ?? ''))));
        if ($rawType === 'CREDIT') {
            $rawType = 'MANUAL_CREDIT';
        } elseif ($rawType === 'DEBIT') {
            $rawType = 'MANUAL_DEBIT';
        }
        if (!in_array($rawType, ['MANUAL_CREDIT', 'MANUAL_DEBIT'], true)) {
            throw new OmsValidationException('نوع حواله دستی نامعتبر است (MANUAL_CREDIT یا MANUAL_DEBIT).');
        }

        $amount = round((float) ($params['amount'] ?? 0), 0);
        if ($amount <= 0) {
            throw new OmsValidationException('مبلغ حواله دستی باید بزرگ‌تر از صفر باشد.');
        }

        $description = mb_substr(trim((string) ($params['description'] ?? '')), 0, 480, 'UTF-8');
        if ($description === '') {
            throw new OmsValidationException('ثبت شرح / توضیحات برای حواله دستی الزامی است.');
        }

        $entryDate = $this->normalizeEntryDate($params['entry_date'] ?? null);
        $refNo = mb_substr(trim((string) ($params['reference_no'] ?? '')), 0, 100, 'UTF-8');
        $vendorId = isset($params['vendor_id']) && (int) $params['vendor_id'] > 0 ? (int) $params['vendor_id'] : null;
        $ikey = trim((string) ($params['idempotency_key'] ?? ('vch_' . bin2hex(random_bytes(8)))));
        $actorInfo = $this->resolveActor($actor['actor_id'] ?? ($actor['id'] ?? null), $actor['actor_username'] ?? ($actor['username'] ?? null));

        $direction = ($rawType === 'MANUAL_CREDIT') ? 'CREDIT' : 'DEBIT';
        $signedAmount = ($direction === 'CREDIT') ? $amount : -$amount;

        return $this->insertManualLedgerRow([
            'vendor_id' => $vendorId,
            'entry_type' => $rawType,
            'direction' => $direction,
            'amount' => $amount,
            'signed_amount' => $signedAmount,
            'entry_date' => $entryDate,
            'reference_no' => $refNo !== '' ? $refNo : ('PEZH-VCH-' . date('ymdHis')),
            'description' => $description,
            'actor_user_id' => $actorInfo['id'],
            'actor_username' => $actorInfo['username'],
            'idempotency_key' => $ikey,
            'external_accounting_provider' => !empty($params['external_accounting_provider']) ? trim((string) $params['external_accounting_provider']) : null,
            'external_accounting_id' => !empty($params['external_accounting_id']) ? trim((string) $params['external_accounting_id']) : null,
        ]);
    }

    private function insertManualLedgerRow(array $data): array
    {
        $this->syncPayablesToLedger();
        $ikey = (string) $data['idempotency_key'];

        return OmsDb::transactional($this->db, function () use ($data, $ikey): array {
            $exStmt = $this->db->prepare("SELECT * FROM oms_partner_ledger_entries WHERE idempotency_key = :ik LIMIT 1");
            $exStmt->execute([':ik' => $ikey]);
            $existing = $exStmt->fetch(PDO::FETCH_ASSOC);
            if ($existing) {
                return ['idempotent_replay' => true, 'entry' => $existing];
            }

            $ins = $this->db->prepare(
                "INSERT INTO oms_partner_ledger_entries
                    (partner_code, vendor_id, entry_type, direction, amount, signed_amount, entry_date,
                     reference_no, description, actor_user_id, actor_username, idempotency_key,
                     external_accounting_provider, external_accounting_id)
                 VALUES
                    ('PEZHVAK', :vid, :etype, :dir, :amt, :samt, :edate,
                     :ref, :descr, :auid, :auname, :ikey, :extp, :extid)"
            );
            $ins->execute([
                ':vid' => $data['vendor_id'],
                ':etype' => $data['entry_type'],
                ':dir' => $data['direction'],
                ':amt' => $data['amount'],
                ':samt' => $data['signed_amount'],
                ':edate' => $data['entry_date'],
                ':ref' => $data['reference_no'],
                ':descr' => $data['description'],
                ':auid' => $data['actor_user_id'],
                ':auname' => $data['actor_username'],
                ':ikey' => $ikey,
                ':extp' => $data['external_accounting_provider'],
                ':extid' => $data['external_accounting_id'],
            ]);
            $id = (int) $this->db->lastInsertId();

            $rowStmt = $this->db->prepare("SELECT * FROM oms_partner_ledger_entries WHERE id = :id LIMIT 1");
            $rowStmt->execute([':id' => $id]);

            $balStmt = $this->db->query("SELECT COALESCE(SUM(signed_amount), 0) FROM oms_partner_ledger_entries WHERE partner_code = 'PEZHVAK'");
            $currentBalance = (float) $balStmt->fetchColumn();

            return [
                'idempotent_replay' => false,
                'entry' => $rowStmt->fetch(PDO::FETCH_ASSOC),
                'current_balance' => round($currentBalance, 0),
            ];
        });
    }

    public function settlePayables(array $payableIds, array $actor = [], array $options = []): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $payableIds), static fn(int $id): bool => $id > 0)));
        if (empty($ids)) {
            throw new OmsValidationException('حداقل یک ردیف بدهی باز برای تسویه انتخاب کنید.');
        }

        $actorInfo = $this->resolveActor($actor['actor_id'] ?? ($actor['id'] ?? null), $actor['actor_username'] ?? ($actor['username'] ?? null));
        $ref = mb_substr(trim((string) ($options['settlement_ref'] ?? ('PEZH-SET-' . date('Ymd-His')))), 0, 100, 'UTF-8');
        $note = mb_substr(trim((string) ($options['settlement_note'] ?? 'تسویه حساب دوره‌ای امانی پژواک')), 0, 250, 'UTF-8');
        $berelianBatchId = !empty($options['berelian_batch_id']) ? (int) $options['berelian_batch_id'] : null;

        return OmsDb::transactional($this->db, function () use ($ids, $actorInfo, $ref, $note, $berelianBatchId): array {
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $this->db->prepare("SELECT * FROM oms_pezhvak_payables WHERE id IN ({$ph}) FOR UPDATE");
            $stmt->execute($ids);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $settledIds = [];
            $totalAmount = 0.0;
            foreach ($rows as $row) {
                if ($row['status'] !== 'OPEN') {
                    continue;
                }
                $settledIds[] = (int) $row['id'];
                $totalAmount += (float) $row['total_payable'];
            }

            if (empty($settledIds)) {
                throw new OmsDomainException('هیچ ردیف بازی (OPEN) در اقلام انتخاب‌شده یافت نشد.', 409, 'NO_OPEN_PAYABLES');
            }

            $ph2 = implode(',', array_fill(0, count($settledIds), '?'));
            $upd = $this->db->prepare(
                "UPDATE oms_pezhvak_payables
                 SET status = 'SETTLED',
                     settled_at = NOW(),
                     settled_by_user_id = ?,
                     settlement_ref = ?,
                     settlement_note = ?,
                     berelian_batch_id = COALESCE(?, berelian_batch_id)
                 WHERE id IN ({$ph2})"
            );
            $upd->execute(array_merge([$actorInfo['id'], $ref, $note, $berelianBatchId], $settledIds));

            foreach ($settledIds as $pid) {
                self::syncPayableRowToLedger($this->db, $pid);
            }

            return [
                'settled_count' => count($settledIds),
                'settled_ids' => $settledIds,
                'total_settled_payable' => round($totalAmount, 0),
                'settlement_ref' => $ref,
                'settled_by' => $actorInfo,
            ];
        });
    }

    public function reversePayableByAgreement(int $payableId, array $actor = [], array $options = []): array
    {
        if (empty($options['is_manager'])) {
            throw new UnauthorizedManagerActionException('برگشت توافقی حساب امانی پژواک نیازمند تایید مدیر است.');
        }
        if ($payableId <= 0) {
            throw new OmsValidationException('payable_id is required.');
        }

        $actorInfo = $this->resolveActor($actor['actor_id'] ?? ($actor['id'] ?? null), $actor['actor_username'] ?? ($actor['username'] ?? null));
        $refundFee = !empty($options['refund_fee']);
        $note = mb_substr(trim((string) ($options['note'] ?? 'عودت توافقی امانی پژواک')), 0, 250, 'UTF-8');

        return OmsDb::transactional($this->db, function () use ($payableId, $actorInfo, $refundFee, $note): array {
            $stmt = $this->db->prepare("SELECT * FROM oms_pezhvak_payables WHERE id = :id FOR UPDATE");
            $stmt->execute([':id' => $payableId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                throw new OmsNotFoundException("ردیف بدهی پژواک #{$payableId} یافت نشد.");
            }
            if ($row['status'] === 'REVERSED_BY_AGREEMENT') {
                self::syncPayableRowToLedger($this->db, $payableId);
                return ['idempotent_replay' => true, 'payable' => $row];
            }
            if ($row['status'] === 'SETTLED') {
                throw new InvalidStateTransitionException("ردیف #{$payableId} قبلاً تسویه شده و امکان عودت مستقیم ندارد.");
            }

            $this->db->prepare(
                "UPDATE oms_pezhvak_payables
                 SET status = 'REVERSED_BY_AGREEMENT',
                     return_fee_refunded = :rff,
                     settled_at = NOW(),
                     settled_by_user_id = :uid,
                     settlement_note = :note
                 WHERE id = :id"
            )->execute([
                ':rff' => $refundFee ? 1 : 0,
                ':uid' => $actorInfo['id'],
                ':note' => $note,
                ':id' => $payableId,
            ]);

            self::syncPayableRowToLedger($this->db, $payableId);

            if (!empty($row['unit_id'])) {
                $uStmt = $this->db->prepare("SELECT state FROM oms_units WHERE id = :uid LIMIT 1");
                $uStmt->execute([':uid' => (int) $row['unit_id']]);
                $unitState = $uStmt->fetchColumn() ?: 'RETURN_REQUESTED';

                $this->db->prepare(
                    "INSERT INTO oms_unit_state_logs
                        (unit_id, from_state, to_state, trigger_source, ref_id, actor_id, actor_user_id, actor_username, actor_source, note)
                     VALUES (:uid, :st, :st, 'MANAGER_ACTION', :ref, :aid, :auid, :auname, 'PACHIN', :note)"
                )->execute([
                    ':uid' => (int) $row['unit_id'],
                    ':st' => $unitState,
                    ':ref' => "PEZH_REV:{$payableId}",
                    ':aid' => $actorInfo['id'],
                    ':auid' => $actorInfo['id'],
                    ':auname' => $actorInfo['username'],
                    ':note' => $note,
                ]);
            }

            $stmt->execute([':id' => $payableId]);
            return [
                'idempotent_replay' => false,
                'payable' => $stmt->fetch(PDO::FETCH_ASSOC),
            ];
        });
    }

    private function normalizeEntryDate(?string $raw): string
    {
        $val = trim((string) $raw);
        if ($val !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $val)) {
            return $val;
        }
        return date('Y-m-d');
    }

    private function resolveActor($actorId, $actorUsername = null): array
    {
        $id = ($actorId !== null && (int) $actorId > 0) ? (int) $actorId : null;
        $uname = $actorUsername !== null ? trim((string) $actorUsername) : null;
        if ($id !== null && ($uname === null || $uname === '')) {
            $st = $this->db->prepare("SELECT username FROM users WHERE id = :id LIMIT 1");
            $st->execute([':id' => $id]);
            $uname = $st->fetchColumn() ?: null;
        }
        return ['id' => $id, 'username' => $uname ?: null];
    }
}
