<?php
/**
 * Isolated OMS Training & Simulation Sandbox Service (dafeir_oms_sandbox).
 *
 * Strictly isolated from live dafeir_server, dafeir_siteasli, live Snapp/Woo APIs,
 * and live accounting PC pachin_agent.
 */

require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/Database.php';
require_once __DIR__ . '/OmsDb.php';
require_once __DIR__ . '/OmsExceptions.php';
require_once __DIR__ . '/OmsLocationService.php';
require_once __DIR__ . '/AllocationService.php';
require_once __DIR__ . '/SnappInboxService.php';

class OmsSandboxService
{
    public const SANDBOX_DB = OmsDb::SANDBOX_DB_NAME;

    /**
     * Create or reset dafeir_oms_sandbox from live dafeir_server (read-only clone).
     */
    public function initOrReset(): array
    {
        $srcDb = (new Database())->getConnection();
        $srcDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $srcName = DB_NAME;
        $sbName = self::SANDBOX_DB;

        $srcDb->exec("DROP DATABASE IF EXISTS `{$sbName}`");
        $srcDb->exec("CREATE DATABASE `{$sbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");

        $tables = $srcDb->query("SHOW FULL TABLES FROM `{$srcName}` WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN, 0);
        $clonedCount = 0;
        foreach ($tables as $tbl) {
            $srcDb->exec("CREATE TABLE `{$sbName}`.`{$tbl}` LIKE `{$srcName}`.`{$tbl}`");
            $clonedCount++;
        }

        // Copy read-only catalog & reference tables
        $refTables = [
            'brands', 'models', 'categories', 'colors', 'products', 'product_variants',
            'product_images', 'warehouses', 'users', 'roles',
            'oms_locations', 'oms_vendors', 'oms_sales_channels', 'system_settings',
            'inventory', 'snapp_panels', 'store_network_heartbeats', 'trusted_devices',
        ];
        foreach ($refTables as $tbl) {
            if (in_array($tbl, $tables, true)) {
                $srcDb->exec("INSERT INTO `{$sbName}`.`{$tbl}` SELECT * FROM `{$srcName}`.`{$tbl}`");
            }
        }

        $sbDb = (new Database($sbName))->getConnection();
        $sbDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        // Enable simulated Brilian daily sync ONLY inside sandbox so user can test Dry-Run & simulated dispatch
        $sbDb->prepare(
            "INSERT INTO system_settings (setting_key, setting_value, description)
             VALUES ('berelian_sync_enabled', '1', 'Sandbox enabled')
             ON DUPLICATE KEY UPDATE setting_value = '1'"
        )->execute();

        // Seed oms_stock_balances from cloned sandbox inventory (W1, W2, W3)
        $locMap = [];
        foreach ($sbDb->query("SELECT id, code, legacy_warehouse_id FROM oms_locations WHERE legacy_warehouse_id IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $loc) {
            $locMap[(int) $loc['legacy_warehouse_id']] = [
                'id' => (int) $loc['id'],
                'code' => (string) $loc['code'],
            ];
        }

        $invRows = $sbDb->query("SELECT sku, warehouse_id, quantity FROM inventory WHERE quantity <> 0")->fetchAll(PDO::FETCH_ASSOC);
        $balStmt = $sbDb->prepare(
            "INSERT INTO oms_stock_balances (sku, location_id, on_hand, stock_version)
             VALUES (:sku, :lid, :qty, 1)
             ON DUPLICATE KEY UPDATE on_hand = VALUES(on_hand)"
        );
        $movStmt = $sbDb->prepare(
            "INSERT IGNORE INTO oms_stock_movements
                (idempotency_key, sku, from_location_id, to_location_id, qty, reason, ref_type, ref_id, actor_source, note)
             VALUES (:ikey, :sku, :floc, :tloc, :qty, 'INITIAL_OPENING', 'SANDBOX_SEED', 'INIT', 'SYSTEM', 'Sandbox opening balance')"
        );

        $seededBalances = 0;
        foreach ($invRows as $ir) {
            $whId = (int) $ir['warehouse_id'];
            if (!isset($locMap[$whId])) {
                continue;
            }
            $locId = $locMap[$whId]['id'];
            $qty = (int) $ir['quantity'];
            $balStmt->execute([':sku' => $ir['sku'], ':lid' => $locId, ':qty' => $qty]);
            $movStmt->execute([
                ':ikey' => "sb_init:{$ir['sku']}:w{$whId}",
                ':sku' => $ir['sku'],
                ':floc' => $qty < 0 ? $locId : null,
                ':tloc' => $qty > 0 ? $locId : null,
                ':qty' => abs($qty),
            ]);
            $seededBalances++;
        }

        // Seed sample VPI mappings for real in-stock SKUs
        $inStockSkus = $sbDb->query(
            "SELECT DISTINCT b.sku
             FROM oms_stock_balances b
             INNER JOIN product_variants pv ON pv.sku = b.sku
             WHERE b.on_hand > 0 AND b.location_id IN (1, 3)
             ORDER BY b.on_hand DESC, b.sku ASC
             LIMIT 30"
        )->fetchAll(PDO::FETCH_COLUMN);

        $vpiStmt = $sbDb->prepare(
            "INSERT IGNORE INTO oms_snapp_vpi_map
                (vendor_id, vendor_product_info_id, snapp_inventory_product_id, local_sku, is_active)
             VALUES (:vid, :vpi, :inv, :sku, 1)"
        );
        $seededVpi = 0;
        foreach ($inStockSkus as $idx => $sku) {
            foreach ([1, 2] as $vid) {
                $code = sprintf('SIMV%d%02d', $vid, $idx + 1);
                $vpiStmt->execute([
                    ':vid' => $vid,
                    ':vpi' => $code,
                    ':inv' => 'INV' . $code,
                    ':sku' => $sku,
                ]);
                $seededVpi++;
            }
        }

        return [
            'sandbox_db' => $sbName,
            'cloned_tables' => $clonedCount,
            'seeded_balances' => $seededBalances,
            'seeded_vpi_map' => $seededVpi,
            'message' => 'محیط آموزش با موفقیت از دیتابیس واقعی کپی و آماده شد.',
        ];
    }

    /**
     * Populate realistic multi-station training orders using real in-stock SKUs from dafeir_oms_sandbox.
     */
    public function seedScenarios(PDO $sbDb): array
    {
        $this->assertSandboxDb($sbDb);

        $skus = $this->pickInStockSkus($sbDb, 10);
        if (count($skus) < 4) {
            throw new OmsDomainException('حداقل ۴ کالای دارای موجودی در محیط آموزش یافت نشد.', 409, 'NO_SANDBOX_STOCK');
        }

        $created = [];
        $pickingSlips = [];

        // Station 1: 2 Normal (>24h early staging) + 2 Normal (ready for BIXOLON) across vendors 1 & 2
        $todayDate = date('Y-m-d');
        $tomorrowDate = date('Y-m-d', strtotime('+1 day'));
        $s1Specs = [
            ['vendor_id' => 1, 'sku' => $skus[0], 'tag' => 'EARLY24H', 'pickup_date' => $tomorrowDate, 'label' => 'Normal فردا (کنارگذاری ۲۴ ساعته)'],
            ['vendor_id' => 2, 'sku' => $skus[1 % count($skus)], 'tag' => 'EARLY24H', 'pickup_date' => $tomorrowDate, 'label' => 'Normal فردا (کنارگذاری ۲۴ ساعته)'],
            ['vendor_id' => 1, 'sku' => $skus[2 % count($skus)], 'tag' => 'READY', 'pickup_date' => $todayDate, 'label' => 'Normal امروز (آماده چاپ BIXOLON)'],
            ['vendor_id' => 2, 'sku' => $skus[3 % count($skus)], 'tag' => 'READY', 'pickup_date' => $todayDate, 'label' => 'Normal امروز (آماده چاپ BIXOLON)'],
        ];
        foreach ($s1Specs as $spec) {
            $res = $this->createSimulatedOrder($sbDb, [
                'channel_code' => 'SNAPP',
                'vendor_id' => $spec['vendor_id'],
                'shipping_type' => 'NORMAL',
                'normal_kind' => 'COMMITMENT',
                'pop_enabled' => 0,
                'pickup_date' => $spec['pickup_date'],
                'sku' => $spec['sku'],
                'customer_name' => $spec['label'],
            ]);
            $created[] = $res['summary'];
            $pickingSlips[] = $res['picking_slip'];
        }

        // Station 2: 1 Snapp Express (mock POP 123456) + 1 Multi-Item Express (2 pairs) + 1 WooCommerce order
        $exp = $this->createSimulatedOrder($sbDb, [
            'channel_code' => 'SNAPP',
            'vendor_id' => 1,
            'shipping_type' => 'EXPRESS',
            'normal_kind' => 'NONE',
            'pop_enabled' => 1,
            'sku' => $skus[4 % count($skus)],
            'customer_name' => 'مشتری آزمایشی اکسپرس (POP: 123456)',
        ]);
        $created[] = $exp['summary'];
        $pickingSlips[] = $exp['picking_slip'];

        $expMulti = $this->createSimulatedOrder($sbDb, [
            'channel_code' => 'SNAPP',
            'vendor_id' => 1,
            'shipping_type' => 'EXPRESS',
            'normal_kind' => 'NONE',
            'pop_enabled' => 1,
            'sku' => $skus[2 % count($skus)],
            'extra_skus' => [$skus[3 % count($skus)]],
            'customer_name' => 'مشتری تست چندقلمی (۲ جفت - POP: 123456)',
        ]);
        $created[] = $expMulti['summary'];
        $pickingSlips[] = $expMulti['picking_slip'];

        $woo = $this->createSimulatedOrder($sbDb, [
            'channel_code' => 'WOO',
            'vendor_id' => null,
            'shipping_type' => 'WOO',
            'normal_kind' => 'NONE',
            'pop_enabled' => 0,
            'sku' => $skus[5 % count($skus)],
            'customer_name' => 'سفارش آزمایشی سایت (جایگزینی آزاد)',
        ]);
        $created[] = $woo['summary'];
        $pickingSlips[] = $woo['picking_slip'];

        // Station 3: 1 RETURNED_TO_SNAPP + 1 RETURN_IN_TRANSIT (for FIFO & Close Batch) + 1 DELIVERED (for manual return declaration)
        $ret = $this->createSimulatedOrder($sbDb, [
            'channel_code' => 'SNAPP',
            'vendor_id' => 1,
            'shipping_type' => 'EXPRESS',
            'normal_kind' => 'NONE',
            'pop_enabled' => 1,
            'sku' => $skus[6 % count($skus)],
            'customer_name' => 'سفارش مرجوعی تایید اسنپ (آماده دریافت)',
            'initial_state' => 'RETURNED_TO_SNAPP',
        ]);
        $created[] = $ret['summary'];

        $retInTransit = $this->createSimulatedOrder($sbDb, [
            'channel_code' => 'BASALAM',
            'vendor_id' => null,
            'shipping_type' => 'BASALAM',
            'normal_kind' => 'NONE',
            'pop_enabled' => 0,
            'sku' => $skus[7 % count($skus)],
            'customer_name' => 'مشتری باسلام (در مسیر برگشت - تست FIFO)',
            'initial_state' => 'RETURN_IN_TRANSIT',
        ]);
        $created[] = $retInTransit['summary'];

        $deliv = $this->createSimulatedOrder($sbDb, [
            'channel_code' => 'WOO',
            'vendor_id' => null,
            'shipping_type' => 'WOO',
            'normal_kind' => 'NONE',
            'pop_enabled' => 0,
            'sku' => $skus[8 % count($skus)],
            'customer_name' => 'سفارش تحویل‌شده سایت (تست اعلام مرجوعی)',
            'initial_state' => 'DELIVERED',
        ]);
        $created[] = $deliv['summary'];

        // Station 4: 2 simulated AT_FBS units + snapshot
        $locSvc = new OmsLocationService($sbDb);
        $vLocs = $locSvc->ensureVendorLocations(1);
        $fbsLocId = (int) $vLocs['SNAPP_FBS']['id'];
        foreach ([$skus[7 % count($skus)], $skus[8 % count($skus)]] as $i => $fbsSku) {
            $fbsNum = 'SIM-FBS-' . date('His') . '-' . ($i + 1);
            $vpi = $this->ensureVpiForSku($sbDb, 1, $fbsSku);
            $sbDb->prepare(
                "INSERT INTO oms_units
                    (channel, channel_code, vendor_id, order_number, ordered_sku, shipped_sku, current_location_id, state, condition_status, unit_cost, fbs_entered_at)
                 VALUES ('SNAPP', 'SNAPP', 1, :onum, :sku, :sku2, :loc, 'AT_FBS', 'SALABLE', :cost, NOW())"
            )->execute([
                ':onum' => $fbsNum,
                ':sku' => $fbsSku['sku'],
                ':sku2' => $fbsSku['sku'],
                ':loc' => $fbsLocId,
                ':cost' => (int) round((float) $fbsSku['purchase_price']),
            ]);
            $sbDb->prepare(
                "INSERT INTO oms_fbs_snapshots (vendor_id, vendor_product_info_id, local_sku, warehouse_stock, remote_stock, is_active, fetched_at)
                 VALUES (1, :vpi, :sku, 1, 1, 1, NOW())"
            )->execute([':vpi' => $vpi, ':sku' => $fbsSku['sku']]);
            $created[] = ['station' => 4, 'order_number' => $fbsNum, 'sku' => $fbsSku['sku'], 'state' => 'AT_FBS'];
        }

        return [
            'created_count' => count($created),
            'orders' => $created,
            'picking_slips' => $pickingSlips,
        ];
    }

    public function spawnOrder(PDO $sbDb, string $type = 'express'): array
    {
        $this->assertSandboxDb($sbDb);
        $skus = $this->pickInStockSkus($sbDb, 5);
        if (empty($skus)) {
            throw new OmsDomainException('هیچ کالای دارای موجودی در محیط آموزش یافت نشد.', 409, 'NO_SANDBOX_STOCK');
        }
        $sku = $skus[array_rand($skus)];

        $spec = match (strtolower(trim($type))) {
            'normal_early' => [
                'channel_code' => 'SNAPP',
                'vendor_id' => 1,
                'shipping_type' => 'NORMAL',
                'normal_kind' => 'COMMITMENT',
                'pop_enabled' => 0,
                'customer_name' => 'سفارش جدید Normal (پیش از صدور بارکد)',
            ],
            'normal_ready' => [
                'channel_code' => 'SNAPP',
                'vendor_id' => 1,
                'shipping_type' => 'NORMAL',
                'normal_kind' => 'COMMITMENT',
                'pop_enabled' => 0,
                'customer_name' => 'سفارش جدید Normal (آماده چاپ)',
            ],
            'woo' => [
                'channel_code' => 'WOO',
                'vendor_id' => null,
                'shipping_type' => 'WOO',
                'normal_kind' => 'NONE',
                'pop_enabled' => 0,
                'customer_name' => 'مشتری جدید ووکامرس',
            ],
            default => [
                'channel_code' => 'SNAPP',
                'vendor_id' => 1,
                'shipping_type' => 'EXPRESS',
                'normal_kind' => 'NONE',
                'pop_enabled' => 1,
                'customer_name' => 'مشتری جدید اکسپرس (POP: 123456)',
            ],
        };
        $spec['sku'] = $sku;

        return $this->createSimulatedOrder($sbDb, $spec);
    }

    public function unlockStagedBarcodes(PDO $sbDb): array
    {
        $this->assertSandboxDb($sbDb);

        $rows = $sbDb->query(
            "SELECT u.id AS unit_id, u.order_number, u.ordered_sku, u.vendor_id, u.normal_staged_at
             FROM oms_units u
             INNER JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
             WHERE u.state = 'PICKED_AND_PACKED'
               AND u.normal_staged_at IS NOT NULL
               AND u.label_status = 'NONE'
               AND oi.shipping_type = 'NORMAL'
             ORDER BY u.id ASC"
        )->fetchAll(PDO::FETCH_ASSOC);

        $logStmt = $sbDb->prepare(
            "INSERT INTO oms_unit_state_logs
                (unit_id, from_state, to_state, trigger_source, ref_id, actor_source, note)
             VALUES (:uid, 'PICKED_AND_PACKED', 'PICKED_AND_PACKED', 'SYSTEM', :ref, 'SYSTEM', 'بارکد اسنپ صادر شد (شبیه‌سازی ۲۴ ساعته)')"
        );
        foreach ($rows as $r) {
            $logStmt->execute([
                ':uid' => (int) $r['unit_id'],
                ':ref' => 'SIM_UNLOCK_' . $r['unit_id'],
            ]);
        }

        return [
            'unlocked_count' => count($rows),
            'units' => $rows,
            'message' => count($rows) > 0
                ? count($rows) . ' قلم کنارگذاشته‌شده اکنون آماده چاپ لیبل BIXOLON است.'
                : 'هیچ کالای کنارگذاشته‌شده بدون لیبلی یافت نشد.',
        ];
    }

    private function createSimulatedOrder(PDO $sbDb, array $spec): array
    {
        $channelCode = (string) ($spec['channel_code'] ?? 'SNAPP');
        $vendorId = $spec['vendor_id'] ?? null;
        $shippingType = (string) ($spec['shipping_type'] ?? 'EXPRESS');
        $normalKind = (string) ($spec['normal_kind'] ?? 'NONE');
        $popEnabled = (int) ($spec['pop_enabled'] ?? 0);
        $skuInfo = $spec['sku'];
        $sku = (string) $skuInfo['sku'];
        $customerName = (string) ($spec['customer_name'] ?? 'مشتری آزمایشی');
        $initialState = (string) ($spec['initial_state'] ?? 'RESERVED');

        $orderNum = 'SIM-' . substr($channelCode, 0, 3) . '-' . random_int(10000, 99999);
        $allocSvc = new AllocationService($sbDb);

        if ($channelCode === 'SNAPP') {
            $inbox = new SnappInboxService($sbDb);
            $vpi = $this->ensureVpiForSku($sbDb, (int) $vendorId, $skuInfo);
            $oi = $inbox->upsertOrderItem([
                'vendor_id' => (int) $vendorId,
                'order_number' => $orderNum,
                'external_item_id' => $orderNum . '-1',
                'vendor_product_info_id' => $vpi,
                'ordered_sku' => $sku,
                'item_origin' => 'WAREHOUSE',
                'shipping_type' => $shippingType,
                'normal_kind' => $normalKind,
                'pop_enabled' => $popEnabled,
                'qty' => 1,
                'unit_price' => (float) ($skuInfo['base_selling_price'] ?: 950000),
                'discount_amount' => 0,
            ]);
            $oiId = (int) $oi['id'];
            if (!empty($spec['pickup_date'])) {
                try {
                    $sbDb->prepare("UPDATE oms_snapp_order_items SET pickup_date = :pd WHERE id = :id")
                        ->execute([':pd' => $spec['pickup_date'], ':id' => $oiId]);
                } catch (Throwable $ignore) {
                }
            }

            if ($initialState === 'RETURNED_TO_SNAPP') {
                $sbDb->prepare(
                    "INSERT INTO oms_units
                        (channel, channel_code, vendor_id, order_number, customer_name, order_item_id, ordered_sku, shipped_sku, source_location_id, current_location_id, state, label_serial, label_status, unit_cost)
                     VALUES
                        ('SNAPP', 'SNAPP', :vid, :onum, :cname, :oiid, :sku, :sku2, :loc, :loc2, 'RETURNED_TO_SNAPP', :lbl, 'ACTIVE', :cost)"
                )->execute([
                    ':vid' => (int) $vendorId,
                    ':onum' => $orderNum,
                    ':cname' => $customerName,
                    ':oiid' => $oiId,
                    ':sku' => $sku,
                    ':sku2' => $sku,
                    ':loc' => (int) $skuInfo['location_id'],
                    ':loc2' => (int) $skuInfo['location_id'],
                    ':lbl' => 'SIM-RET-' . random_int(1000, 9999),
                    ':cost' => (int) round((float) $skuInfo['purchase_price']),
                ]);
                $unitId = (int) $sbDb->lastInsertId();
            } else {
                $alloc = $allocSvc->reserveForOrderItem(
                    $oiId,
                    $sku,
                    1,
                    'SNAPP',
                    (int) $vendorId,
                    $orderNum,
                    'CONFIRMED',
                    "sim_res:{$orderNum}"
                );
                $unitId = (int) $alloc['unit_ids'][0];
                $sbDb->prepare("UPDATE oms_units SET customer_name = :cn WHERE id = :id")
                    ->execute([':cn' => $customerName, ':id' => $unitId]);

                foreach (($spec['extra_skus'] ?? []) as $exIdx => $exSkuInfo) {
                    $exSku = (string) $exSkuInfo['sku'];
                    $exVpi = $this->ensureVpiForSku($sbDb, (int) $vendorId, $exSkuInfo);
                    $exOi = $inbox->upsertOrderItem([
                        'vendor_id' => (int) $vendorId,
                        'order_number' => $orderNum,
                        'external_item_id' => $orderNum . '-' . ($exIdx + 2),
                        'vendor_product_info_id' => $exVpi,
                        'ordered_sku' => $exSku,
                        'item_origin' => 'WAREHOUSE',
                        'shipping_type' => $shippingType,
                        'normal_kind' => $normalKind,
                        'pop_enabled' => $popEnabled,
                        'qty' => 1,
                        'unit_price' => (float) ($exSkuInfo['base_selling_price'] ?: 950000),
                        'discount_amount' => 0,
                    ]);
                    $exAlloc = $allocSvc->reserveForOrderItem(
                        (int) $exOi['id'],
                        $exSku,
                        1,
                        'SNAPP',
                        (int) $vendorId,
                        $orderNum,
                        'CONFIRMED',
                        "sim_res:{$orderNum}_" . ($exIdx + 2)
                    );
                    $exUnitId = (int) $exAlloc['unit_ids'][0];
                    $sbDb->prepare("UPDATE oms_units SET customer_name = :cn WHERE id = :id")
                        ->execute([':cn' => $customerName, ':id' => $exUnitId]);
                }
            }
        } else {
            // WooCommerce / Basalam / Manual channel order in RESERVED, DELIVERED or RETURN_IN_TRANSIT state
            $moStatus = in_array($initialState, ['DELIVERED', 'RETURN_IN_TRANSIT'], true) ? 'COMPLETED' : 'ACTIVE';
            $sbDb->prepare(
                "INSERT INTO oms_manual_orders
                    (order_number, channel_code, external_order_number, customer_name, customer_mobile, purchase_method, status, actor_username)
                 VALUES (:onum, :cc, :ext, :cname, '09123456789', 'ONLINE', :st, 'sandbox')"
            )->execute([
                ':onum' => $orderNum,
                ':cc' => $channelCode,
                ':ext' => $orderNum,
                ':cname' => $customerName,
                ':st' => $moStatus,
            ]);
            $moId = (int) $sbDb->lastInsertId();
            $alloc = $allocSvc->reserveForOrderItem(
                null,
                $sku,
                1,
                $channelCode === 'WOO' ? 'WOO' : 'POS',
                null,
                $orderNum,
                'CONFIRMED',
                "sim_res:{$orderNum}"
            );
            $unitId = (int) $alloc['unit_ids'][0];
            $sbDb->prepare(
                "UPDATE oms_units SET channel_code = :cc, manual_order_id = :moid, customer_name = :cname, purchase_method = 'ONLINE' WHERE id = :id"
            )->execute([':cc' => $channelCode, ':moid' => $moId, ':cname' => $customerName, ':id' => $unitId]);
            if ($initialState === 'RETURN_IN_TRANSIT') {
                $sbDb->prepare(
                    "UPDATE oms_units
                     SET state = 'RETURN_IN_TRANSIT',
                         shipped_sku = ordered_sku,
                         return_previous_state = 'DELIVERED',
                         return_shipping_method = 'پست',
                         return_notes_json = :njson
                     WHERE id = :id"
                )->execute([
                    ':njson' => json_encode([[
                        'note' => 'مرجوعی آزمایشی در مسیر برگشت',
                        'username' => 'sandbox',
                        'user_id' => null,
                        'created_at' => date('Y-m-d H:i:s'),
                    ]], JSON_UNESCAPED_UNICODE),
                    ':id' => $unitId,
                ]);
            } elseif ($initialState === 'DELIVERED') {
                $sbDb->prepare(
                    "UPDATE oms_units SET state = 'DELIVERED', shipped_sku = ordered_sku, delivered_at = NOW(), handed_over_at = NOW() WHERE id = :id"
                )->execute([':id' => $unitId]);
            }
            $sbDb->prepare(
                "INSERT INTO oms_manual_order_items (manual_order_id, unit_id, line_index, ordered_sku, shipped_sku, qty, unit_price, purchase_price, status)
                 VALUES (:moid, :uid, 1, :sku, :ssku, 1, :up, :pp, 'ACTIVE')"
            )->execute([
                ':moid' => $moId,
                ':uid' => $unitId,
                ':sku' => $sku,
                ':ssku' => in_array($initialState, ['DELIVERED', 'RETURN_IN_TRANSIT'], true) ? $sku : null,
                ':up' => (float) ($skuInfo['base_selling_price'] ?: 950000),
                ':pp' => (float) ($skuInfo['purchase_price'] ?: 500000),
            ]);
        }

        return [
            'summary' => [
                'unit_id' => $unitId,
                'order_number' => $orderNum,
                'channel' => $channelCode,
                'shipping_type' => $shippingType,
                'sku' => $sku,
                'product_name' => $skuInfo['full_name'],
                'size' => $skuInfo['size'],
                'location_code' => $skuInfo['location_code'],
                'state' => $initialState,
            ],
            'picking_slip' => [
                'order_id' => $orderNum,
                'channel_name' => $channelCode === 'WOO' ? 'سایت ووکامرس' : 'اسنپ‌شاپ',
                'buyer_name' => $customerName,
                'delivery_type' => $shippingType,
                'order_date' => date('Y-m-d H:i'),
                'items' => [[
                    'sku' => $sku,
                    'product_name' => $skuInfo['full_name'],
                    'color_name' => $skuInfo['color_name'] ?? '',
                    'size' => $skuInfo['size'] ?? '',
                    'quantity' => 1,
                    'location_code' => $skuInfo['location_code'],
                    'image_url' => $skuInfo['image_url'] ?? null,
                ]],
            ],
        ];
    }

    private function pickInStockSkus(PDO $sbDb, int $limit = 10): array
    {
        $stmt = $sbDb->prepare(
            "SELECT b.sku, b.location_id, l.code AS location_code, b.on_hand,
                    pv.full_name, pv.size, pv.purchase_price, pv.base_selling_price,
                    c.name AS color_name,
                    (SELECT pi.image_url FROM product_images pi WHERE pi.sku = pv.sku ORDER BY pi.sort_order ASC, pi.id ASC LIMIT 1) AS image_url
             FROM oms_stock_balances b
             INNER JOIN oms_locations l ON l.id = b.location_id AND l.is_sellable_online = 1 AND l.is_out_of_orbit = 0
             INNER JOIN product_variants pv ON pv.sku = b.sku
             LEFT JOIN colors c ON c.id = pv.color_id
             WHERE (b.on_hand - COALESCE((SELECT SUM(r.qty) FROM oms_reservations r WHERE r.sku = b.sku AND r.location_id = b.location_id AND r.status = 'ACTIVE'), 0)) >= 2
             ORDER BY (b.on_hand - COALESCE((SELECT SUM(r.qty) FROM oms_reservations r WHERE r.sku = b.sku AND r.location_id = b.location_id AND r.status = 'ACTIVE'), 0)) DESC, l.allocation_priority ASC
             LIMIT :lim"
        );
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($rows)) {
            $stmt2 = $sbDb->prepare(
                "SELECT b.sku, b.location_id, l.code AS location_code, b.on_hand,
                        pv.full_name, pv.size, pv.purchase_price, pv.base_selling_price,
                        c.name AS color_name,
                        (SELECT pi.image_url FROM product_images pi WHERE pi.sku = pv.sku ORDER BY pi.sort_order ASC, pi.id ASC LIMIT 1) AS image_url
                 FROM oms_stock_balances b
                 INNER JOIN oms_locations l ON l.id = b.location_id AND l.is_sellable_online = 1
                 INNER JOIN product_variants pv ON pv.sku = b.sku
                 LEFT JOIN colors c ON c.id = pv.color_id
                 WHERE b.on_hand >= 1
                 ORDER BY l.allocation_priority ASC, b.on_hand DESC
                 LIMIT :lim"
            );
            $stmt2->bindValue(':lim', $limit, PDO::PARAM_INT);
            $stmt2->execute();
            $rows = $stmt2->fetchAll(PDO::FETCH_ASSOC);
        }
        return $rows;
    }

    private function ensureVpiForSku(PDO $sbDb, int $vendorId, array $skuInfo): string
    {
        $st = $sbDb->prepare("SELECT vendor_product_info_id FROM oms_snapp_vpi_map WHERE vendor_id = :vid AND local_sku = :sku LIMIT 1");
        $st->execute([':vid' => $vendorId, ':sku' => $skuInfo['sku']]);
        $existing = $st->fetchColumn();
        if ($existing) {
            return (string) $existing;
        }
        $vpi = 'SIMV' . $vendorId . strtoupper(bin2hex(random_bytes(2)));
        $sbDb->prepare(
            "INSERT INTO oms_snapp_vpi_map (vendor_id, vendor_product_info_id, snapp_inventory_product_id, local_sku, is_active)
             VALUES (:vid, :vpi, :inv, :sku, 1)"
        )->execute([':vid' => $vendorId, ':vpi' => $vpi, ':inv' => 'INV' . $vpi, ':sku' => $skuInfo['sku']]);
        return $vpi;
    }

    /**
     * Simulate a post-handover SnappShop cancellation strictly inside dafeir_oms_sandbox.
     * Creates a unit (WITH_COURIER for EXPRESS or IN_TRANSIT_TO_SNAPP for NORMAL),
     * mock CRM customer/courier rows for EXPRESS, and an open oms_cancellation_alerts row.
     * NEVER touches live DB, W1 stock, or Berelian/Pezhvak accounting.
     */
    public function simulatePostHandoverCancel(PDO $sbDb, string $deliveryType = 'EXPRESS'): array
    {
        $this->assertSandboxDb($sbDb);
        require_once __DIR__ . '/CancellationTrackingService.php';

        $dt = strtoupper(trim($deliveryType)) === 'NORMAL' ? 'NORMAL' : 'EXPRESS';
        $skus = $this->pickInStockSkus($sbDb, 3);
        if (empty($skus)) {
            throw new OmsValidationException('هیچ کالای دارای موجودی در محیط آموزش یافت نشد.');
        }
        $pick = $skus[array_rand($skus)];
        $sku = (string) $pick['sku'];
        $locId = (int) $pick['location_id'];

        $vendorRow = $sbDb->query("SELECT id, vendor_code FROM oms_vendors WHERE is_active = 1 ORDER BY is_primary DESC, id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $vendorId = (int) ($vendorRow['id'] ?? 1);
        $sellerCode = (string) ($vendorRow['vendor_code'] ?? 'SIM');

        $suffix = strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));
        $orderNumber = ($dt === 'NORMAL' ? 'SIM-CN-' : 'SIM-CE-') . $suffix;
        $labelSerial = ($dt === 'NORMAL') ? ('SN-LBL-' . $suffix) : null;
        $unitState = ($dt === 'NORMAL') ? 'IN_TRANSIT_TO_SNAPP' : 'WITH_COURIER';
        $stage = ($dt === 'NORMAL') ? 'NORMAL_POST_HANDOVER' : 'EXPRESS_POST_HANDOVER';
        $handedOverAt = date('Y-m-d H:i:s', time() - ($dt === 'NORMAL' ? 3 * 86400 : 2 * 3600));
        $canceledAt = date('Y-m-d H:i:s');

        $vpi = $this->ensureVpiForSku($sbDb, $vendorId, $pick);
        $sbDb->prepare(
            "INSERT INTO oms_snapp_order_items
                (vendor_id, order_number, external_item_id, vendor_product_info_id, ordered_sku, item_origin, shipping_type, pop_enabled, qty, unit_price)
             VALUES
                (:vid, :onum, :eid, :vpi, :sku, 'VENDOR', :st, :pop, 1, :price)"
        )->execute([
            ':vid' => $vendorId,
            ':onum' => $orderNumber,
            ':eid' => 'ITEM-' . $suffix,
            ':vpi' => $vpi,
            ':sku' => $sku,
            ':st' => $dt,
            ':pop' => $dt === 'EXPRESS' ? 1 : 0,
            ':price' => (int) ($pick['base_selling_price'] ?? 1500000),
        ]);
        $oiId = (int) $sbDb->lastInsertId();

        $sampleNames = ['آقای تست حسنی', 'خانم تست جوادی', 'آقای تست سعیدی', 'خانم تست جوهری'];
        $mockName = $sampleNames[array_rand($sampleNames)];
        $mockCustomerName = ($dt === 'EXPRESS') ? $mockName : $mockName . ' (عادی)';

        $sbDb->prepare(
            "INSERT INTO oms_units
                (channel, vendor_id, order_number, customer_name, order_item_id, ordered_sku, shipped_sku, source_location_id, current_location_id,
                 label_serial, label_status, active_label_serial, state, condition_status, unit_cost, handed_over_at)
             VALUES
                ('SNAPP', :vid, :onum, :cname, :oiid, :sku, :sku2, :loc, :loc2,
                 :lbl, :lst, :albl, :ust, 'UNKNOWN', :cost, :hdt)"
        )->execute([
            ':vid' => $vendorId,
            ':onum' => $orderNumber,
            ':cname' => $mockCustomerName,
            ':oiid' => $oiId,
            ':sku' => $sku,
            ':sku2' => $sku,
            ':loc' => $locId,
            ':loc2' => $locId,
            ':lbl' => $labelSerial,
            ':lst' => $labelSerial ? 'ACTIVE' : 'NONE',
            ':albl' => $labelSerial,
            ':ust' => $unitState,
            ':cost' => (int) ($pick['purchase_price'] ?? 800000),
            ':hdt' => $handedOverAt,
        ]);
        $unitId = (int) $sbDb->lastInsertId();

        // Mock CRM data ONLY inside sandbox DB for Express cancellation follow-up testing
        if ($dt === 'EXPRESS') {
            $mockPhone = '0912' . str_pad((string) random_int(1000000, 9999999), 7, '0', STR_PAD_LEFT);
            $mockArea = 'سعادت‌آباد، میدان کاج';
            $mockBiker = 'رضا احمدی (پیک تستی)';
            $mockBikerPhone = '09351112233';

            $sbDb->prepare(
                "INSERT INTO snapp_customers (order_number, tracking_id, customer_name, customer_phone, address_area, biker_name, biker_phone, notes)
                 VALUES (:onum, :tr, :cname, :cph, :area, :bname, :bph, 'رکورد آزمایشی محیط آموزش')"
            )->execute([
                ':onum' => $orderNumber,
                ':tr' => 'TR-' . $suffix,
                ':cname' => $mockName,
                ':cph' => $mockPhone,
                ':area' => $mockArea,
                ':bname' => $mockBiker,
                ':bph' => $mockBikerPhone,
            ]);

            $sbDb->prepare(
                "INSERT INTO crm_customers (phone, full_name, city, province, address_area, channels_used, created_at, updated_at)
                 VALUES (:ph, :fn, 'تهران', 'تهران', :area, 'snapp_shop', NOW(), NOW())
                 ON DUPLICATE KEY UPDATE full_name = VALUES(full_name)"
            )->execute([':ph' => $mockPhone, ':fn' => $mockName, ':area' => $mockArea]);
            $custId = (int) $sbDb->query("SELECT id FROM crm_customers WHERE phone = " . $sbDb->quote($mockPhone) . " LIMIT 1")->fetchColumn();

            $meta = json_encode([
                'seller_code' => $sellerCode,
                'biker_name' => $mockBiker,
                'biker_phone' => $mockBikerPhone,
                'delivered_at' => $handedOverAt,
                'cancel_stage' => $stage,
                'canceled_at' => $canceledAt,
            ], JSON_UNESCAPED_UNICODE);

            $sbDb->prepare(
                "INSERT INTO crm_orders (customer_id, channel, order_number, tracking_code, total_price, items_summary, destination_address, status, meta_data, created_at)
                 VALUES (:cid, 'snapp_shop', :onum, :tr, :price, :sum, :area, 'canceled', :meta, NOW())"
            )->execute([
                ':cid' => $custId,
                ':onum' => $orderNumber,
                ':tr' => 'TR-' . $suffix,
                ':price' => (int) ($pick['base_selling_price'] ?? 1500000),
                ':sum' => $pick['full_name'] ?? $sku,
                ':area' => $mockArea,
                ':meta' => $meta,
            ]);
        }

        $tracker = new CancellationTrackingService($sbDb);
        $alertRes = $tracker->recordAlert([
            'vendor_id' => $vendorId,
            'seller_code' => $sellerCode,
            'order_number' => $orderNumber,
            'delivery_type' => $dt,
            'cancel_stage' => $stage,
            'snapp_event_uuid' => 'sandbox:' . $stage . ':' . $orderNumber . ':' . bin2hex(random_bytes(3)),
            'dedup_item_key' => 'oi:' . $oiId,
            'event_source' => 'SANDBOX',
            'sku' => $sku,
            'order_item_id' => $oiId,
            'canceled_qty' => 1,
            'unit_ids' => [$unitId],
            'label_serial' => $labelSerial,
            'unit_state_at_cancel' => $unitState,
            'handed_over_at' => $handedOverAt,
            'canceled_at' => $canceledAt,
            'followup_status' => 'NEW',
        ]);

        return [
            'success' => true,
            'order_number' => $orderNumber,
            'unit_id' => $unitId,
            'alert_id' => $alertRes['id'],
            'cancel_stage' => $stage,
            'sku' => $sku,
            'message' => $dt === 'EXPRESS'
                ? "کنسلی اکسپرس پس از تحویل ({$orderNumber}) با اطلاعات تماس و پیک تستی شبیه‌سازی شد."
                : "کنسلی عادی پس از تحویل ({$orderNumber}) با لیبل {$labelSerial} شبیه‌سازی شد.",
        ];
    }

    private function assertSandboxDb(PDO $db): void
    {
        if (!OmsDb::isSandbox($db)) {
            throw new OmsDomainException('عملیات محیط آموزش فقط روی دیتابیس آزمایشی مجاز است.', 403, 'SANDBOX_ONLY');
        }
    }
}
