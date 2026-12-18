<?php
/**
 * OrderPrintQueueRepository
 * 
 * مدیریت مخزن داده‌های صف چاپ فاکتورهای آماده‌سازی و تحویل (۵۷mm)
 * این کلاس وظیفه درج سفارشات در صف، واکشی کارهای در انتظار برای مامور محلی و ثبت فیدبک را بر عهده دارد.
 * 
 * تاریخ ایجاد: 1404/12/08
 */

require_once __DIR__ . '/PrintSettingsRepository.php';

class OrderPrintQueueRepository {
    private PDO $conn;
    private static bool $schemaChecked = false;
    private PrintSettingsRepository $settingsRepo;

    public function __construct(PDO $db) {
        $this->conn = $db;
        $this->settingsRepo = new PrintSettingsRepository($db);
        $this->ensureQueueSchema();
    }

    private function ensureQueueSchema(): void {
        if (self::$schemaChecked) {
            return;
        }
        self::$schemaChecked = true;
        try {
            $cols = $this->conn->query("SHOW COLUMNS FROM order_print_queue")->fetchAll(PDO::FETCH_ASSOC);
            $colMap = [];
            foreach ($cols as $c) {
                $colMap[$c['Field']] = $c;
            }
            if (!isset($colMap['is_manual'])) {
                $this->conn->exec("ALTER TABLE order_print_queue ADD COLUMN is_manual TINYINT(1) NOT NULL DEFAULT 0 AFTER is_express");
            }
            if (!isset($colMap['unit_barcodes_json'])) {
                $this->conn->exec("ALTER TABLE order_print_queue ADD COLUMN unit_barcodes_json LONGTEXT NULL AFTER items_json");
            }
            if (!isset($colMap['meta_json'])) {
                $this->conn->exec("ALTER TABLE order_print_queue ADD COLUMN meta_json LONGTEXT NULL AFTER unit_barcodes_json");
            }
            if (isset($colMap['status']) && stripos((string)$colMap['status']['Type'], 'SKIPPED') === false) {
                $this->conn->exec("ALTER TABLE order_print_queue MODIFY COLUMN status ENUM('PENDING','PRINTING','PRINTED','FAILED','SKIPPED') DEFAULT 'PENDING'");
            }
        } catch (Throwable $e) {
            error_log('OrderPrintQueueRepository ensureQueueSchema warning: ' . $e->getMessage());
        }
    }

    /**
     * افزودن هوشمند سفارش دریافتی از وب‌هوک به صف چاپ فاکتور
     * 
     * @param Order $order مدل سفارش ذخیره‌شده
     * @param stdClass $data شیء خام داده‌های ورودی وب‌هوک ووکامرس/اسنپ
     * @return bool
     */
    public function enqueueFromWebhook(Order $order, stdClass $data): bool {
        try {
            // ۱. استخراج نام خریدار
            $buyerName = $order->snapp_buyer_name ?? '';
            $bObj = ($data && isset($data->billing)) ? (is_object($data->billing) ? (array)$data->billing : (array)$data->billing) : [];
            $sObj = ($data && isset($data->shipping)) ? (is_object($data->shipping) ? (array)$data->shipping : (array)$data->shipping) : [];
            
            if (empty($buyerName)) {
                if (!empty($bObj['first_name']) || !empty($bObj['last_name'])) {
                    $buyerName = trim(($bObj['first_name'] ?? '') . ' ' . ($bObj['last_name'] ?? ''));
                } elseif (!empty($sObj['first_name']) || !empty($sObj['last_name'])) {
                    $buyerName = trim(($sObj['first_name'] ?? '') . ' ' . ($sObj['last_name'] ?? ''));
                }
            }
            if (empty($buyerName) || $buyerName === "مشتری مهمان") {
                $buyerName = "مشتری سایت";
            }

            // ۲. تعیین نوع کانال
            $channelName = 'ووکامرس';
            if ((int)$order->channel_id === 2) {
                $channelName = 'باسلام';
            } elseif ((int)$order->channel_id === 3) {
                $channelName = 'پاساژ';
            } elseif (!empty($order->snapp_order_number)) {
                $channelName = 'اسنپ‌شاپ';
            }

            // ۳. تعیین اکسپرس / پیک یا ارسال به انبار
            $rawDeliveryType = strtoupper(trim($order->snapp_delivery_type ?? ''));
            $isExpress = 0;
            $deliveryType = 'REGULAR';

            if ($rawDeliveryType === 'EXPRESS') {
                $isExpress = 1;
                $deliveryType = 'EXPRESS';
            } elseif ($rawDeliveryType === 'NORMAL' || $rawDeliveryType === 'REGULAR' || $rawDeliveryType === 'WAREHOUSE') {
                $deliveryType = 'WAREHOUSE';
                $isExpress = 0;
            }

            // بررسی آیا ارسال از انبار است؟
            if (!empty($data->meta_data) && is_array($data->meta_data)) {
                foreach ($data->meta_data as $meta) {
                    $mKey = is_object($meta) ? ($meta->key ?? '') : ($meta['key'] ?? '');
                    $mVal = is_object($meta) ? ($meta->value ?? '') : ($meta['value'] ?? '');
                    if ($mKey === '_snapp_fulfilled_by_warehouse' && strtolower(trim((string)$mVal)) === 'yes') {
                        $deliveryType = 'WAREHOUSE';
                        $isExpress = 0;
                        break;
                    }
                }
            }

            // ۴. آماده‌سازی لیست اقلام سفارش به همراه نام کامل، رنگ و سایز
            $itemsList = [];
            if (!empty($data->line_items) && is_array($data->line_items)) {
                // دریافت اطلاعات تکمیلی واریانت‌ها برای خوانایی بهتر در چاپ
                $skuList = [];
                foreach ($data->line_items as $li) {
                    if (!empty($li->sku)) $skuList[] = $li->sku;
                }

                $variantMap = [];
                if (!empty($skuList)) {
                    $inClause = implode(',', array_fill(0, count($skuList), '?'));
                    $vStmt = $this->conn->prepare("SELECT pv.sku, pv.full_name, pv.size, c.name as color_name 
                                                   FROM product_variants pv 
                                                   LEFT JOIN colors c ON pv.color_id = c.id 
                                                   WHERE pv.sku IN ($inClause)");
                    $vStmt->execute($skuList);
                    while ($vRow = $vStmt->fetch(PDO::FETCH_ASSOC)) {
                        $variantMap[$vRow['sku']] = $vRow;
                    }
                }

                foreach ($data->line_items as $item) {
                    $sku = $item->sku ?? 'no-sku';
                    $qty = (int)($item->quantity ?? 1);
                    $rawName = $item->name ?? '';

                    $prodName = $rawName;
                    $colorName = '';
                    $size = '';

                    if (isset($variantMap[$sku])) {
                        $vData = $variantMap[$sku];
                        $prodName = !empty($vData['full_name']) ? $vData['full_name'] : $rawName;
                        $colorName = $vData['color_name'] ?? '';
                        $size = $vData['size'] ?? '';
                    }

                    $itemsList[] = [
                        'sku' => $sku,
                        'product_name' => $prodName,
                        'color_name' => $colorName,
                        'size' => $size,
                        'quantity' => $qty
                    ];
                }
            }

            $itemsJson = json_encode($itemsList, JSON_UNESCAPED_UNICODE);
            $unitBarcodes = $this->buildUnitBarcodesForOrder((string)$order->id, $itemsList, (string)$order->id, $buyerName);
            $unitBarcodesJson = json_encode($unitBarcodes, JSON_UNESCAPED_UNICODE);

            // ۵. بررسی وجود قبلی سفارش در صف چاپ (هم بر اساس order_id و هم شماره سفارش اسنپ در حالت SSOT)
            $cleanSnappNum = !empty($order->snapp_order_number)
                ? trim(str_replace(['اسنپ: ', 'اسنپ:', 'باسلام: ', 'باسلام:'], '', (string)$order->snapp_order_number))
                : '';
            if ($cleanSnappNum !== '') {
                $checkStmt = $this->conn->prepare(
                    "SELECT id, status, items_json, unit_barcodes_json
                     FROM order_print_queue
                     WHERE print_type = 'ORDER_RECEIPT'
                       AND (order_id = :order_id OR order_id = :clean_snapp OR snapp_order_number IN (:raw_snapp, :clean_snapp2))
                     LIMIT 1"
                );
                $checkStmt->execute([
                    ':order_id' => (string)$order->id,
                    ':clean_snapp' => $cleanSnappNum,
                    ':raw_snapp' => (string)$order->snapp_order_number,
                    ':clean_snapp2' => $cleanSnappNum,
                ]);
            } else {
                $checkStmt = $this->conn->prepare("SELECT id, status, items_json, unit_barcodes_json FROM order_print_queue WHERE order_id = :order_id AND print_type = 'ORDER_RECEIPT' LIMIT 1");
                $checkStmt->execute([':order_id' => (string)$order->id]);
            }
            $existing = $checkStmt->fetch(PDO::FETCH_ASSOC);

            if ($existing) {
                // اگر چاپ انجام شده، رد شده یا هم‌اکنون در حال چاپ است، دست نزن
                if (in_array($existing['status'], ['PRINTING', 'PRINTED', 'SKIPPED'], true)) {
                    return true;
                }
                // اگر در انتظار چاپ است و اقلام/بارکدها تغییری نکرده‌اند، idempotent باقی بماند
                if (
                    $existing['status'] === 'PENDING' &&
                    (string)($existing['items_json'] ?? '') === $itemsJson &&
                    (string)($existing['unit_barcodes_json'] ?? '') === $unitBarcodesJson
                ) {
                    return true;
                }
                // فقط اگر وضعیت FAILED بوده یا بارکدها/اقلام در حالت PENDING غنی‌تر شده‌اند بروزرسانی کن
                $upSql = "UPDATE order_print_queue SET 
                            channel_name = :channel_name,
                            snapp_order_number = :snapp_order_number,
                            buyer_name = :buyer_name,
                            delivery_type = :delivery_type,
                            is_express = :is_express,
                            is_manual = 0,
                            order_date = :order_date,
                            items_json = :items_json,
                            unit_barcodes_json = :unit_barcodes_json,
                            status = 'PENDING',
                            attempts = 0,
                            last_error = NULL
                          WHERE id = :id";
                $upStmt = $this->conn->prepare($upSql);
                return $upStmt->execute([
                    ':channel_name' => $channelName,
                    ':snapp_order_number' => $order->snapp_order_number,
                    ':buyer_name' => $buyerName,
                    ':delivery_type' => $deliveryType,
                    ':is_express' => $isExpress,
                    ':order_date' => $order->order_date,
                    ':items_json' => $itemsJson,
                    ':unit_barcodes_json' => $unitBarcodesJson,
                    ':id' => $existing['id']
                ]);
            }

            // ۶. درج رکورد جدید در صف
            $insSql = "INSERT INTO order_print_queue 
                        (print_type, order_id, channel_name, snapp_order_number, buyer_name, delivery_type, is_express, is_manual, order_date, items_json, unit_barcodes_json, status) 
                       VALUES 
                        ('ORDER_RECEIPT', :order_id, :channel_name, :snapp_order_number, :buyer_name, :delivery_type, :is_express, 0, :order_date, :items_json, :unit_barcodes_json, 'PENDING')";
            $insStmt = $this->conn->prepare($insSql);
            return $insStmt->execute([
                ':order_id' => (string)$order->id,
                ':channel_name' => $channelName,
                ':snapp_order_number' => $order->snapp_order_number,
                ':buyer_name' => $buyerName,
                ':delivery_type' => $deliveryType,
                ':is_express' => $isExpress,
                ':order_date' => $order->order_date,
                ':items_json' => $itemsJson,
                ':unit_barcodes_json' => $unitBarcodesJson
            ]);

        } catch (Exception $ex) {
            error_log("OrderPrintQueueRepository Exception: " . $ex->getMessage());
            return false;
        }
    }

    /**
     * افزودن تسک چاپ لیبل‌های انبار اسنپ (WAREHOUSE_LABEL) به صف چاپ
     *
     * @param array $data شامل labels (آرایه رشته یا آبجکت)، product_name، sku، inventory_product_id، panel_label، pickup_time
     * @return int شناسه رکورد ایجادشده یا 0 در صورت خطا
     */
    public function enqueueWarehouseLabels(array $data): int {
        $rawLabels = $data['labels'] ?? [];
        if (!is_array($rawLabels) || empty($rawLabels)) {
            return 0;
        }

        $defaultProductName = trim((string)($data['product_name'] ?? 'کالای انبار اسنپ'));
        $defaultSnappTitle  = trim((string)($data['snapp_title'] ?? ''));
        $defaultSku         = trim((string)($data['sku'] ?? ''));
        $panelLabel         = trim((string)($data['panel_label'] ?? 'اسنپ‌شاپ'));
        $pickupTime         = trim((string)($data['pickup_time'] ?? ''));
        $invProdId          = trim((string)($data['inventory_product_id'] ?? ''));

        $itemsList = [];
        foreach ($rawLabels as $lbl) {
            if (is_array($lbl)) {
                $barcode = trim((string)($lbl['barcode'] ?? $lbl['label'] ?? ''));
                if ($barcode === '') continue;
                $itemsList[] = [
                    'barcode'      => $barcode,
                    'product_name' => trim((string)($lbl['product_name'] ?? $defaultProductName)),
                    'snapp_title'  => trim((string)($lbl['snapp_title'] ?? $defaultSnappTitle)),
                    'sku'          => trim((string)($lbl['sku'] ?? $defaultSku)),
                    'panel_label'  => trim((string)($lbl['panel_label'] ?? $panelLabel)),
                    'pickup_time'  => trim((string)($lbl['pickup_time'] ?? $pickupTime)),
                    'quantity'     => 1,
                ];
            } else {
                $barcode = trim((string)$lbl);
                if ($barcode === '') continue;
                $itemsList[] = [
                    'barcode'      => $barcode,
                    'product_name' => $defaultProductName,
                    'snapp_title'  => $defaultSnappTitle,
                    'sku'          => $defaultSku,
                    'panel_label'  => $panelLabel,
                    'pickup_time'  => $pickupTime,
                    'quantity'     => 1,
                ];
            }
        }

        if (empty($itemsList)) {
            return 0;
        }

        $orderTag = trim((string)($data['order_id'] ?? ''));
        if ($orderTag === '') {
            $orderTag = 'SNAPP-LBL-' . date('His') . '-' . substr(md5(uniqid('', true)), 0, 4);
        }
        $orderTag = mb_substr($orderTag, 0, 50);

        $labelCount = count($itemsList);
        $summaryTitle = mb_substr($defaultProductName, 0, 145);
        $snappRef = mb_substr(($invProdId !== '' ? "{$invProdId} ({$labelCount} لیبل)" : "{$labelCount} لیبل انبار"), 0, 100);

        $insSql = "INSERT INTO order_print_queue 
                    (print_type, order_id, channel_name, snapp_order_number, buyer_name, delivery_type, is_express, order_date, items_json, status) 
                   VALUES 
                    ('WAREHOUSE_LABEL', :order_id, :channel_name, :snapp_order_number, :buyer_name, 'WAREHOUSE', 0, NOW(), :items_json, 'PENDING')";
        $insStmt = $this->conn->prepare($insSql);
        $ok = $insStmt->execute([
            ':order_id'           => $orderTag,
            ':channel_name'       => mb_substr($panelLabel !== '' ? "انبار اسنپ - {$panelLabel}" : 'انبار اسنپ', 0, 50),
            ':snapp_order_number' => $snappRef,
            ':buyer_name'         => $summaryTitle,
            ':items_json'         => json_encode($itemsList, JSON_UNESCAPED_UNICODE),
        ]);

        return $ok ? (int)$this->conn->lastInsertId() : 0;
    }

    /**
     * افزودن تسک چاپ فیش ۵۷ میلی‌متری سفارش (ORDER_RECEIPT) به صف چاپ
     * قابل استفاده برای سفارش‌های ایستگاه ۲ (اسنپ اکسپرس / FBM / SBS) و سفارش‌های چندکاناله
     */
    public function enqueueOrderReceipt(array $data): int {
        $orderId = trim((string)($data['order_id'] ?? $data['order_number'] ?? ''));
        if ($orderId === '') {
            return 0;
        }
        $orderId = mb_substr($orderId, 0, 50);

        $rawItems = $data['items'] ?? [];
        if (is_string($rawItems)) {
            $decoded = json_decode($rawItems, true);
            $rawItems = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($rawItems) || empty($rawItems)) {
            return 0;
        }

        // تکمیل اطلاعات رنگ/سایز/نام محصول از product_variants در صورت نیاز
        $skus = [];
        foreach ($rawItems as $it) {
            if (is_array($it) && !empty($it['sku'])) {
                $skus[] = trim((string)$it['sku']);
            }
        }
        $variantMap = [];
        if (!empty($skus)) {
            $skus = array_values(array_unique($skus));
            $ph = implode(',', array_fill(0, count($skus), '?'));
            $vStmt = $this->conn->prepare(
                "SELECT pv.sku, pv.full_name, pv.size, c.name AS color_name
                 FROM product_variants pv
                 LEFT JOIN colors c ON pv.color_id = c.id
                 WHERE pv.sku IN ($ph)"
            );
            $vStmt->execute($skus);
            foreach ($vStmt->fetchAll(PDO::FETCH_ASSOC) as $vr) {
                $variantMap[$vr['sku']] = $vr;
            }
        }

        $itemsList = [];
        foreach ($rawItems as $it) {
            if (!is_array($it)) continue;
            $sku = trim((string)($it['sku'] ?? 'no-sku'));
            $qty = max(1, (int)($it['quantity'] ?? $it['qty'] ?? 1));
            $v = $variantMap[$sku] ?? null;
            $prodName = trim((string)($it['product_name'] ?? $it['name'] ?? ($v['full_name'] ?? $sku)));
            $colorName = trim((string)($it['color_name'] ?? ($v['color_name'] ?? '')));
            $size = trim((string)($it['size'] ?? ($v['size'] ?? '')));

            $itemsList[] = [
                'sku' => $sku,
                'product_name' => $prodName,
                'color_name' => $colorName,
                'size' => $size,
                'quantity' => $qty,
            ];
        }

        if (empty($itemsList)) {
            return 0;
        }

        $channelName  = mb_substr(trim((string)($data['channel_name'] ?? 'اسنپ‌شاپ')), 0, 50);
        $snappOrdNum  = mb_substr(trim((string)($data['snapp_order_number'] ?? $orderId)), 0, 100);
        $buyerName    = mb_substr(trim((string)($data['buyer_name'] ?? 'مشتری')), 0, 150);
        $deliveryType = mb_substr(strtoupper(trim((string)($data['delivery_type'] ?? 'REGULAR'))), 0, 50);
        $isExpress    = !empty($data['is_express']) || $deliveryType === 'EXPRESS' ? 1 : 0;
        $isManual     = !empty($data['is_manual']) ? 1 : 0;
        $orderDate    = trim((string)($data['order_date'] ?? ''));
        if ($orderDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}/', $orderDate)) {
            $orderDate = date('Y-m-d H:i:s');
        }
        $itemsJson = json_encode($itemsList, JSON_UNESCAPED_UNICODE);

        $unitBarcodes = (isset($data['unit_barcodes']) && is_array($data['unit_barcodes']) && !empty($data['unit_barcodes']))
            ? $this->normalizeUnitBarcodes($data['unit_barcodes'], $snappOrdNum ?: $orderId, $buyerName)
            : $this->buildUnitBarcodesForOrder($orderId, $itemsList, $snappOrdNum ?: $orderId, $buyerName);
        $unitBarcodesJson = json_encode($unitBarcodes, JSON_UNESCAPED_UNICODE);

        $meta = array_filter([
            'buyer_phone' => trim((string)($data['buyer_phone'] ?? '')),
            'buyer_neighborhood' => trim((string)($data['buyer_neighborhood'] ?? '')),
            'biker_name' => trim((string)($data['biker_name'] ?? '')),
        ], static fn($v) => $v !== '');
        $metaJson = !empty($meta) ? json_encode($meta, JSON_UNESCAPED_UNICODE) : null;

        // اگر ردیف چاپ‌نشده قبلی برای همین سفارش وجود دارد، آن را بروزرسانی کن
        $chkStmt = $this->conn->prepare(
            "SELECT id, status FROM order_print_queue
             WHERE order_id = :order_id AND print_type = 'ORDER_RECEIPT'
             ORDER BY id DESC LIMIT 1"
        );
        $chkStmt->execute([':order_id' => $orderId]);
        $existing = $chkStmt->fetch(PDO::FETCH_ASSOC);

        if ($existing && $existing['status'] !== 'PRINTED' && ($isManual === 1 || $existing['status'] !== 'SKIPPED')) {
            $upStmt = $this->conn->prepare(
                "UPDATE order_print_queue SET
                    channel_name = :channel_name,
                    snapp_order_number = :snapp_order_number,
                    buyer_name = :buyer_name,
                    delivery_type = :delivery_type,
                    is_express = :is_express,
                    is_manual = :is_manual,
                    order_date = :order_date,
                    items_json = :items_json,
                    unit_barcodes_json = :unit_barcodes_json,
                    meta_json = :meta_json,
                    status = 'PENDING',
                    attempts = 0,
                    last_error = NULL
                 WHERE id = :id"
            );
            $ok = $upStmt->execute([
                ':channel_name' => $channelName,
                ':snapp_order_number' => $snappOrdNum,
                ':buyer_name' => $buyerName,
                ':delivery_type' => $deliveryType,
                ':is_express' => $isExpress,
                ':is_manual' => $isManual,
                ':order_date' => $orderDate,
                ':items_json' => $itemsJson,
                ':unit_barcodes_json' => $unitBarcodesJson,
                ':meta_json' => $metaJson,
                ':id' => (int)$existing['id'],
            ]);
            return $ok ? (int)$existing['id'] : 0;
        }

        $insStmt = $this->conn->prepare(
            "INSERT INTO order_print_queue
                (print_type, order_id, channel_name, snapp_order_number, buyer_name, delivery_type, is_express, is_manual, order_date, items_json, unit_barcodes_json, meta_json, status)
             VALUES
                ('ORDER_RECEIPT', :order_id, :channel_name, :snapp_order_number, :buyer_name, :delivery_type, :is_express, :is_manual, :order_date, :items_json, :unit_barcodes_json, :meta_json, 'PENDING')"
        );
        $ok = $insStmt->execute([
            ':order_id' => $orderId,
            ':channel_name' => $channelName,
            ':snapp_order_number' => $snappOrdNum,
            ':buyer_name' => $buyerName,
            ':delivery_type' => $deliveryType,
            ':is_express' => $isExpress,
            ':is_manual' => $isManual,
            ':order_date' => $orderDate,
            ':items_json' => $itemsJson,
            ':unit_barcodes_json' => $unitBarcodesJson,
            ':meta_json' => $metaJson,
        ]);

        return $ok ? (int)$this->conn->lastInsertId() : 0;
    }

    /**
     * ثبت خودکار سفارش جدید OMS (اسنپ‌شاپ / اکسپرس) در صف چاپ فاکتور بدون نیاز به باز بودن مرورگر.
     * در صورت وجود قبلی فاکتور در صف، عملیات تکراری انجام نمی‌شود (Idempotent).
     */
    public function enqueueFromOmsOrder(string $orderNumber): int {
        $orderNumber = trim($orderNumber);
        if ($orderNumber === '') {
            return 0;
        }

        // اگر قبلاً برای این سفارش فیش ثبت شده باشد، مجدداً درج نکن
        $chk = $this->conn->prepare(
            "SELECT id FROM order_print_queue WHERE order_id = :oid AND print_type = 'ORDER_RECEIPT' LIMIT 1"
        );
        $chk->execute([':oid' => mb_substr($orderNumber, 0, 50)]);
        if ($chk->fetchColumn()) {
            return 0;
        }

        $sql = "SELECT u.*, pv.full_name, pv.size, c.name AS color_name, m.name AS model_name,
                       COALESCE(ch.name, v.label, u.channel_code, u.channel, 'اسنپ‌شاپ') AS channel_label,
                       COALESCE(oi.shipping_type, u.channel_code, u.channel, 'EXPRESS') AS shipping_type
                FROM oms_units u
                LEFT JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
                LEFT JOIN oms_vendors v ON v.id = u.vendor_id
                LEFT JOIN oms_sales_channels ch ON ch.code = COALESCE(u.channel_code, u.channel)
                LEFT JOIN product_variants pv ON pv.sku = u.ordered_sku
                LEFT JOIN products p ON p.id = pv.product_id
                LEFT JOIN models m ON m.id = p.model_id
                LEFT JOIN colors c ON c.id = pv.color_id
                WHERE u.order_number = :onum
                  AND u.state NOT IN ('CANCELLED_PRE_PICK','CANCELLED_POST_PICK_RESTOCKED_W1')
                ORDER BY u.id ASC";
        $stmt = $this->conn->prepare($sql);
        $stmt->execute([':onum' => $orderNumber]);
        $units = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($units)) {
            return 0;
        }

        $rep = $units[0];
        $customerName = trim((string)($rep['customer_name'] ?? '')) ?: 'مشتری';
        $channelName = (string)($rep['channel_label'] ?? 'اسنپ‌شاپ');
        $deliveryType = strtoupper((string)($rep['shipping_type'] ?? 'EXPRESS'));

        $groupedItems = [];
        $unitBarcodes = [];
        $totalUnits = count($units);

        foreach ($units as $idx => $u) {
            $sku = trim((string)($u['shipped_sku'] ?: $u['ordered_sku']));
            $prodName = trim((string)($u['full_name'] ?: $sku));
            $modelName = trim((string)($u['model_name'] ?: $prodName));
            $colorName = trim((string)($u['color_name'] ?: ''));
            $size = trim((string)($u['size'] ?: '-'));

            if (!isset($groupedItems[$sku])) {
                $groupedItems[$sku] = [
                    'sku' => $sku,
                    'product_name' => $prodName,
                    'color_name' => $colorName,
                    'size' => $size,
                    'quantity' => 0,
                ];
            }
            $groupedItems[$sku]['quantity']++;

            $shortTitle = trim($modelName . ($colorName !== '' ? " | {$colorName}" : ''));
            $unitBarcodes[] = [
                'unit_id'       => (int)$u['id'],
                'barcode'       => 'U-' . $u['id'],
                'sku'           => $sku,
                'product_name'  => $shortTitle !== '' ? $shortTitle : $prodName,
                'size'          => $size,
                'counter_label' => ($idx + 1) . '/' . $totalUnits,
                'order_number'  => $orderNumber,
                'customer_name' => $customerName,
            ];
        }

        return $this->enqueueOrderReceipt([
            'order_id'           => $orderNumber,
            'snapp_order_number' => $orderNumber,
            'channel_name'       => $channelName,
            'delivery_type'      => $deliveryType,
            'is_express'         => ($deliveryType === 'EXPRESS') ? 1 : 0,
            'is_manual'          => 0,
            'buyer_name'         => $customerName,
            'buyer_phone'        => (string)($rep['customer_mobile'] ?? ''),
            'buyer_neighborhood' => (string)($rep['customer_neighborhood'] ?? ''),
            'biker_name'         => (string)($rep['biker_name'] ?? ''),
            'order_date'         => (string)($rep['created_at'] ?? date('Y-m-d H:i:s')),
            'items'              => array_values($groupedItems),
            'unit_barcodes'      => $unitBarcodes,
        ]);
    }

    private function buildUnitBarcodesForOrder(string $orderId, array $itemsList, string $orderNumber, string $customerName): array {
        // ۱. اگر واحدهای OMS برای این سفارش موجود هستند، مستقیماً از روی آن‌ها بساز
        try {
            $uStmt = $this->conn->prepare(
                "SELECT u.id, COALESCE(NULLIF(u.shipped_sku,''), u.ordered_sku) AS sku,
                        pv.full_name, pv.size, c.name AS color_name, m.name AS model_name
                 FROM oms_units u
                 LEFT JOIN product_variants pv ON pv.sku = COALESCE(NULLIF(u.shipped_sku,''), u.ordered_sku)
                 LEFT JOIN products p ON p.id = pv.product_id
                 LEFT JOIN models m ON m.id = p.model_id
                 LEFT JOIN colors c ON c.id = pv.color_id
                 WHERE u.order_number = :onum
                   AND u.state NOT IN ('CANCELLED_PRE_PICK','CANCELLED_POST_PICK_RESTOCKED_W1')
                 ORDER BY u.id ASC"
            );
            $uStmt->execute([':onum' => $orderNumber]);
            $omsUnits = $uStmt->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($omsUnits)) {
                $total = count($omsUnits);
                $out = [];
                foreach ($omsUnits as $i => $u) {
                    $sku = trim((string)($u['sku'] ?? ''));
                    $model = trim((string)($u['model_name'] ?: $u['full_name'] ?: $sku));
                    $color = trim((string)($u['color_name'] ?? ''));
                    $title = trim($model . ($color !== '' ? " | {$color}" : ''));
                    $out[] = [
                        'unit_id'       => (int)$u['id'],
                        'barcode'       => 'U-' . $u['id'],
                        'sku'           => $sku,
                        'product_name'  => $title !== '' ? $title : $sku,
                        'size'          => trim((string)($u['size'] ?? '')),
                        'counter_label' => ($i + 1) . '/' . $total,
                        'order_number'  => $orderNumber,
                        'customer_name' => $customerName,
                    ];
                }
                return $out;
            }
        } catch (Throwable $e) {
            // fallback to itemsList below
        }

        // ۲. در غیر این صورت برای هر عدد از اقلام فاکتور، ۱ بارکد اختصاصی تولید کن
        $totalUnits = 0;
        foreach ($itemsList as $it) {
            $totalUnits += max(1, (int)($it['quantity'] ?? 1));
        }
        $out = [];
        $counter = 0;
        foreach ($itemsList as $it) {
            $qty = max(1, (int)($it['quantity'] ?? 1));
            $sku = trim((string)($it['sku'] ?? ''));
            $prodName = trim((string)($it['product_name'] ?? $sku));
            $size = trim((string)($it['size'] ?? ''));
            for ($q = 0; $q < $qty; $q++) {
                $counter++;
                $barcode = ($sku !== '' && $sku !== 'no-sku') ? $sku : ($orderNumber . '-' . $counter);
                $out[] = [
                    'unit_id'       => 0,
                    'barcode'       => $barcode,
                    'sku'           => $sku,
                    'product_name'  => $prodName,
                    'size'          => $size,
                    'counter_label' => "{$counter}/{$totalUnits}",
                    'order_number'  => $orderNumber,
                    'customer_name' => $customerName,
                ];
            }
        }
        return $out;
    }

    private function normalizeUnitBarcodes(array $rawList, string $orderNumber, string $customerName): array {
        $total = count($rawList);
        $out = [];
        foreach (array_values($rawList) as $idx => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $uid = (int)($entry['unit_id'] ?? 0);
            $sku = trim((string)($entry['sku'] ?? ''));
            $barcode = trim((string)($entry['barcode'] ?? ''));
            // همیشه در صورت وجود شناسه واحد OMS، بارکد کوتاه U-{unit_id} را ارجح بدان
            if ($uid > 0) {
                $barcode = "U-{$uid}";
            } elseif ($barcode === '') {
                $barcode = $sku !== '' ? $sku : "{$orderNumber}-" . ($idx + 1);
            }
            $out[] = [
                'unit_id'       => $uid,
                'barcode'       => $barcode,
                'sku'           => $sku,
                'product_name'  => trim((string)($entry['model_color_size'] ?? $entry['product_name'] ?? $sku)),
                'size'          => trim((string)($entry['size'] ?? '')),
                'counter_label' => trim((string)($entry['counter_label'] ?? (($idx + 1) . '/' . $total))),
                'order_number'  => trim((string)($entry['order_number'] ?? $orderNumber)),
                'customer_name' => trim((string)($entry['customer_name'] ?? $customerName)),
            ];
        }
        return $out;
    }

    /**
     * دریافت لیست کارهای در انتظار چاپ برای مامور محلی
     * تسک‌های PRINTING که بیش از ۵ دقیقه قفل مانده‌اند (احتمال کرش مامور) بازیابی می‌شوند.
     * 
     * @param int $limit تعداد مجاز
     * @return array
     */
    public function getPendingJobs(int $limit = 10): array {
        $sql = "SELECT id, print_type, order_id, channel_name, snapp_order_number, buyer_name, delivery_type, is_express, is_manual, order_date, items_json, unit_barcodes_json, meta_json, status, attempts 
                FROM order_print_queue 
                WHERE (status IN ('PENDING', 'FAILED') OR (status = 'PRINTING' AND updated_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE))) 
                  AND attempts < 5 
                ORDER BY id ASC 
                LIMIT :limit";
        $stmt = $this->conn->prepare($sql);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // دیکود کردن اقلام به آرایه آبجکت برای ارسال تمیز به Agent
        foreach ($rows as &$row) {
            $row['print_type'] = $row['print_type'] ?: 'ORDER_RECEIPT';
            $row['is_manual'] = !empty($row['is_manual']);
            $items = json_decode($row['items_json'] ?? '[]', true);
            $row['items'] = is_array($items) ? $items : [];

            $meta = json_decode($row['meta_json'] ?? '{}', true);
            if (is_array($meta)) {
                if (!empty($meta['buyer_phone'])) $row['buyer_phone'] = $meta['buyer_phone'];
                if (!empty($meta['buyer_neighborhood'])) $row['buyer_neighborhood'] = $meta['buyer_neighborhood'];
                if (!empty($meta['biker_name'])) $row['biker_name'] = $meta['biker_name'];
            }

            if ($row['print_type'] === 'ORDER_RECEIPT') {
                $ordRef = (string)($row['snapp_order_number'] ?: $row['order_id']);
                $barcodes = json_decode($row['unit_barcodes_json'] ?? '[]', true);
                if (!is_array($barcodes) || empty($barcodes)) {
                    $barcodes = $this->buildUnitBarcodesForOrder((string)$row['order_id'], $row['items'], $ordRef, (string)$row['buyer_name']);
                } else {
                    // اگر ردیف‌های قبلی قبل از ساخت واحدهای OMS ثبت شده بودند، مجدداً با U-{unit_id} همگام‌سازی کن
                    $hasRealUnitBarcode = false;
                    foreach ($barcodes as $bc) {
                        if (!empty($bc['unit_id']) || (isset($bc['barcode']) && preg_match('/^U-\d+$/i', (string)$bc['barcode']))) {
                            $hasRealUnitBarcode = true;
                            break;
                        }
                    }
                    if (!$hasRealUnitBarcode) {
                        $resolved = $this->buildUnitBarcodesForOrder((string)$row['order_id'], $row['items'], $ordRef, (string)$row['buyer_name']);
                        if (!empty($resolved) && !empty($resolved[0]['unit_id'])) {
                            $barcodes = $resolved;
                        }
                    }
                }
                $row['unit_barcodes'] = $this->normalizeUnitBarcodes($barcodes, $ordRef, (string)$row['buyer_name']);
            } else {
                $row['unit_barcodes'] = [];
            }

            unset($row['items_json'], $row['unit_barcodes_json'], $row['meta_json']);
        }
        return $rows;
    }

    /**
     * مقادیر پیش‌فرض تنظیمات چاپ لیبل انبار اسنپ
     */
    public function getDefaultLabelPrintSettings(): array {
        return $this->settingsRepo->getDefaultLabelPrintSettings();
    }

    /**
     * خواندن تنظیمات فعلی چاپ لیبل از system_settings
     */
    public function getLabelPrintSettings(): array {
        return $this->settingsRepo->getLabelPrintSettings();
    }

    /**
     * اعتبارسنجی و ذخیره تنظیمات چاپ لیبل در system_settings
     */
    public function saveLabelPrintSettings(array $input): array {
        return $this->settingsRepo->saveLabelPrintSettings($input);
    }

    /**
     * بروزرسانی وضعیت چاپ توسط مامور محلی
     * 
     * @param int $id شناسه رکورد در جدول صف چاپ
     * @param string $status وضعیت جدید (PRINTED, FAILED, PRINTING, SKIPPED)
     * @param string|null $error پیام خطا در صورت وجود
     * @return bool
     */
    public function updateStatus(int $id, string $status, ?string $error = null): bool {
        if ($status === 'PRINTED') {
            $sql = "UPDATE order_print_queue SET status = 'PRINTED', printed_at = NOW(), last_error = NULL WHERE id = :id";
            $stmt = $this->conn->prepare($sql);
            return $stmt->execute([':id' => $id]);
        } elseif ($status === 'FAILED') {
            $sql = "UPDATE order_print_queue SET status = 'FAILED', attempts = attempts + 1, last_error = :error WHERE id = :id";
            $stmt = $this->conn->prepare($sql);
            return $stmt->execute([':id' => $id, ':error' => $error]);
        } elseif ($status === 'SKIPPED') {
            $sql = "UPDATE order_print_queue SET status = 'SKIPPED', last_error = :error WHERE id = :id";
            $stmt = $this->conn->prepare($sql);
            return $stmt->execute([':id' => $id, ':error' => $error]);
        } else {
            $sql = "UPDATE order_print_queue SET status = :status WHERE id = :id";
            $stmt = $this->conn->prepare($sql);
            return $stmt->execute([':id' => $id, ':status' => $status]);
        }
    }

    /**
     * بازنشانی وضعیت یک سفارش به حالت PENDING برای چاپ مجدد یا ارسال فوری
     * 
     * @param string|int $orderId شماره سفارش
     * @return bool
     */
    public function reprintOrder($orderId): bool {
        $sql = "UPDATE order_print_queue SET status = 'PENDING', is_manual = 1, attempts = 0, last_error = NULL WHERE order_id = :order_id OR id = :id";
        $stmt = $this->conn->prepare($sql);
        return $stmt->execute([':order_id' => (string)$orderId, ':id' => is_numeric($orderId) ? (int)$orderId : 0]);
    }

    /**
     * دریافت لیست کامل صف چاپ برای پنل مدیریت با صفحه‌بندی
     */
    public function getAllJobs(int $limit = 20, int $offset = 0, ?string $statusFilter = null): array {
        $where = "";
        if (!empty($statusFilter) && $statusFilter !== 'all') {
            $where = "WHERE status = :status";
        }
        $sql = "SELECT * FROM order_print_queue $where ORDER BY id DESC LIMIT :limit OFFSET :offset";
        $stmt = $this->conn->prepare($sql);
        if (!empty($where)) {
            $stmt->bindValue(':status', $statusFilter, PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * شمارش تعداد کل سفارشات بر اساس وضعیت
     */
    public function countAllJobs(?string $statusFilter = null): int {
        $where = "";
        if (!empty($statusFilter) && $statusFilter !== 'all') {
            $where = "WHERE status = :status";
        }
        $sql = "SELECT COUNT(*) FROM order_print_queue $where";
        $stmt = $this->conn->prepare($sql);
        if (!empty($where)) {
            $stmt->bindValue(':status', $statusFilter, PDO::PARAM_STR);
        }
        $stmt->execute();
        return (int)$stmt->fetchColumn();
    }
}
?>
