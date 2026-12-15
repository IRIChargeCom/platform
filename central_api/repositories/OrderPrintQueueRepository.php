<?php
/**
 * OrderPrintQueueRepository
 * 
 * مدیریت مخزن داده‌های صف چاپ فاکتورهای آماده‌سازی و تحویل (۵۷mm)
 * این کلاس وظیفه درج سفارشات در صف، واکشی کارهای در انتظار برای مامور محلی و ثبت فیدبک را بر عهده دارد.
 * 
 * تاریخ ایجاد: 1404/12/08
 */

class OrderPrintQueueRepository {
    private PDO $conn;

    public function __construct(PDO $db) {
        $this->conn = $db;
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
            if ($order->channel_id == 2) {
                $channelName = 'باسلام';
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

            // ۵. بررسی وجود قبلی سفارش در صف چاپ (فقط برای فاکتور سفارش‌ها تا با لیبل انبار تداخل نکند)
            $checkStmt = $this->conn->prepare("SELECT id, status FROM order_print_queue WHERE order_id = :order_id AND print_type = 'ORDER_RECEIPT' LIMIT 1");
            $checkStmt->execute([':order_id' => (string)$order->id]);
            $existing = $checkStmt->fetch(PDO::FETCH_ASSOC);

            if ($existing) {
                // اگر سفارش قبلاً چاپ نشده یا در وضعیت خطا بود، آن را بروزرسانی کن
                if ($existing['status'] !== 'PRINTED') {
                    $upSql = "UPDATE order_print_queue SET 
                                channel_name = :channel_name,
                                snapp_order_number = :snapp_order_number,
                                buyer_name = :buyer_name,
                                delivery_type = :delivery_type,
                                is_express = :is_express,
                                order_date = :order_date,
                                items_json = :items_json,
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
                        ':id' => $existing['id']
                    ]);
                }
                return true; // اگر قبلاً پرینت شده بود، تغییری نمی‌دهیم مگر دستی بازنشانی شود
            }

            // ۶. درج رکورد جدید در صف
            $insSql = "INSERT INTO order_print_queue 
                        (print_type, order_id, channel_name, snapp_order_number, buyer_name, delivery_type, is_express, order_date, items_json, status) 
                       VALUES 
                        ('ORDER_RECEIPT', :order_id, :channel_name, :snapp_order_number, :buyer_name, :delivery_type, :is_express, :order_date, :items_json, 'PENDING')";
            $insStmt = $this->conn->prepare($insSql);
            return $insStmt->execute([
                ':order_id' => (string)$order->id,
                ':channel_name' => $channelName,
                ':snapp_order_number' => $order->snapp_order_number,
                ':buyer_name' => $buyerName,
                ':delivery_type' => $deliveryType,
                ':is_express' => $isExpress,
                ':order_date' => $order->order_date,
                ':items_json' => $itemsJson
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
        $orderDate    = trim((string)($data['order_date'] ?? ''));
        if ($orderDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}/', $orderDate)) {
            $orderDate = date('Y-m-d H:i:s');
        }
        $itemsJson = json_encode($itemsList, JSON_UNESCAPED_UNICODE);

        // اگر ردیف چاپ‌نشده قبلی برای همین سفارش وجود دارد، آن را بروزرسانی کن
        $chkStmt = $this->conn->prepare(
            "SELECT id, status FROM order_print_queue
             WHERE order_id = :order_id AND print_type = 'ORDER_RECEIPT'
             ORDER BY id DESC LIMIT 1"
        );
        $chkStmt->execute([':order_id' => $orderId]);
        $existing = $chkStmt->fetch(PDO::FETCH_ASSOC);

        if ($existing && $existing['status'] !== 'PRINTED') {
            $upStmt = $this->conn->prepare(
                "UPDATE order_print_queue SET
                    channel_name = :channel_name,
                    snapp_order_number = :snapp_order_number,
                    buyer_name = :buyer_name,
                    delivery_type = :delivery_type,
                    is_express = :is_express,
                    order_date = :order_date,
                    items_json = :items_json,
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
                ':order_date' => $orderDate,
                ':items_json' => $itemsJson,
                ':id' => (int)$existing['id'],
            ]);
            return $ok ? (int)$existing['id'] : 0;
        }

        $insStmt = $this->conn->prepare(
            "INSERT INTO order_print_queue
                (print_type, order_id, channel_name, snapp_order_number, buyer_name, delivery_type, is_express, order_date, items_json, status)
             VALUES
                ('ORDER_RECEIPT', :order_id, :channel_name, :snapp_order_number, :buyer_name, :delivery_type, :is_express, :order_date, :items_json, 'PENDING')"
        );
        $ok = $insStmt->execute([
            ':order_id' => $orderId,
            ':channel_name' => $channelName,
            ':snapp_order_number' => $snappOrdNum,
            ':buyer_name' => $buyerName,
            ':delivery_type' => $deliveryType,
            ':is_express' => $isExpress,
            ':order_date' => $orderDate,
            ':items_json' => $itemsJson,
        ]);

        return $ok ? (int)$this->conn->lastInsertId() : 0;
    }

    /**
     * دریافت لیست کارهای در انتظار چاپ برای مامور محلی
     * تسک‌های PRINTING که بیش از ۵ دقیقه قفل مانده‌اند (احتمال کرش مامور) بازیابی می‌شوند.
     * 
     * @param int $limit تعداد مجاز
     * @return array
     */
    public function getPendingJobs(int $limit = 10): array {
        $sql = "SELECT id, print_type, order_id, channel_name, snapp_order_number, buyer_name, delivery_type, is_express, order_date, items_json, status, attempts 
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
            $row['items'] = json_decode($row['items_json'] ?? '[]', true);
            unset($row['items_json']);
        }
        return $rows;
    }

    /**
     * مقادیر پیش‌فرض تنظیمات چاپ لیبل انبار اسنپ
     */
    public function getDefaultLabelPrintSettings(): array {
        return [
            'roll_mode'                  => 'CONTINUOUS_ROLL', // CONTINUOUS_ROLL | DIE_CUT_LABEL
            'paper_width_mm'             => 55.0,
            'label_width_mm'             => 50.0,
            'label_height_mm'            => 30.0,
            'continuous_label_height_mm' => 30.0,
            'columns'                    => 1,
            'gap_x_mm'                   => 2.0,
            'gap_y_mm'                   => 2.0,
            'margin_top_mm'              => 1.0,
            'margin_left_mm'             => 1.0,
            'show_product_name'          => true,
            'show_sku'                   => true,
            'show_panel_label'           => true,
            'panel_position'             => 'top',       // top | bottom
            'panel_style'                => 'pill-dark', // pill-dark | pill-outline | bold-plain
            'panel_font_size_pt'         => 8.5,
            'panel_height_px'            => 28,
            'font_size_pt'               => 7.5,
            'title_height_px'            => 38,
            'barcode_height_px'          => 54,
            'barcode_module_px'          => 0,           // 0 = auto-fit, 1..3 = fixed px
            'meta_height_px'             => 22,
            'section_gap_px'             => 4,
        ];
    }

    /**
     * خواندن تنظیمات فعلی چاپ لیبل از system_settings
     */
    public function getLabelPrintSettings(): array {
        $defaults = $this->getDefaultLabelPrintSettings();
        try {
            $stmt = $this->conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'snapp_warehouse_label_settings' LIMIT 1");
            $stmt->execute();
            $val = $stmt->fetchColumn();
            if ($val) {
                $decoded = json_decode($val, true);
                if (is_array($decoded)) {
                    return array_merge($defaults, $decoded);
                }
            }
        } catch (Exception $e) {
            // در صورت نبود جدول یا رکورد، مقادیر پیش‌فرض برمی‌گردد
        }
        return $defaults;
    }

    /**
     * اعتبارسنجی و ذخیره تنظیمات چاپ لیبل در system_settings
     */
    public function saveLabelPrintSettings(array $input): array {
        $defaults = $this->getDefaultLabelPrintSettings();
        $rollMode = strtoupper(trim((string)($input['roll_mode'] ?? $defaults['roll_mode'])));
        if (!in_array($rollMode, ['CONTINUOUS_ROLL', 'DIE_CUT_LABEL'], true)) {
            $rollMode = 'CONTINUOUS_ROLL';
        }

        $panelPosition = strtolower(trim((string)($input['panel_position'] ?? $defaults['panel_position'])));
        if (!in_array($panelPosition, ['top', 'bottom'], true)) {
            $panelPosition = 'top';
        }

        $panelStyle = strtolower(trim((string)($input['panel_style'] ?? $defaults['panel_style'])));
        if (!in_array($panelStyle, ['pill-dark', 'pill-outline', 'bold-plain'], true)) {
            $panelStyle = 'pill-dark';
        }

        $columns = max(1, min(3, (int)($input['columns'] ?? $defaults['columns'])));
        $labelW  = max(20.0, min(110.0, (float)($input['label_width_mm'] ?? $defaults['label_width_mm'])));
        $labelH  = max(15.0, min(120.0, (float)($input['label_height_mm'] ?? $defaults['label_height_mm'])));
        $contH   = max(15.0, min(150.0, (float)($input['continuous_label_height_mm'] ?? $labelH)));
        $gapX    = max(0.0, min(15.0, (float)($input['gap_x_mm'] ?? $defaults['gap_x_mm'])));
        $gapY    = max(0.0, min(20.0, (float)($input['gap_y_mm'] ?? $defaults['gap_y_mm'])));
        $marginT = max(0.0, min(15.0, (float)($input['margin_top_mm'] ?? $defaults['margin_top_mm'])));
        $marginL = max(0.0, min(15.0, (float)($input['margin_left_mm'] ?? $defaults['margin_left_mm'])));
        $paperW  = (float)($input['paper_width_mm'] ?? 0);
        if ($paperW < 30.0 || $paperW > 120.0) {
            $paperW = ($rollMode === 'CONTINUOUS_ROLL')
                ? 55.0
                : (($columns * $labelW) + (($columns - 1) * $gapX) + (2 * $marginL));
        }

        $clean = [
            'roll_mode'                  => $rollMode,
            'paper_width_mm'             => round($paperW, 1),
            'label_width_mm'             => round($labelW, 1),
            'label_height_mm'            => round($labelH, 1),
            'continuous_label_height_mm' => round($contH, 1),
            'columns'                    => $columns,
            'gap_x_mm'                   => round($gapX, 1),
            'gap_y_mm'                   => round($gapY, 1),
            'margin_top_mm'              => round($marginT, 1),
            'margin_left_mm'             => round($marginL, 1),
            'show_product_name'          => !empty($input['show_product_name']),
            'show_sku'                   => !empty($input['show_sku']),
            'show_panel_label'           => !empty($input['show_panel_label']),
            'panel_position'             => $panelPosition,
            'panel_style'                => $panelStyle,
            'panel_font_size_pt'         => max(5.5, min(16.0, round((float)($input['panel_font_size_pt'] ?? $defaults['panel_font_size_pt']), 1))),
            'panel_height_px'            => max(16, min(120, (int)($input['panel_height_px'] ?? $defaults['panel_height_px']))),
            'font_size_pt'               => max(5.5, min(12.0, round((float)($input['font_size_pt'] ?? $defaults['font_size_pt']), 1))),
            'title_height_px'            => max(18, min(160, (int)($input['title_height_px'] ?? $defaults['title_height_px']))),
            'barcode_height_px'          => max(24, min(200, (int)($input['barcode_height_px'] ?? $defaults['barcode_height_px']))),
            'barcode_module_px'          => max(0, min(3, (int)($input['barcode_module_px'] ?? $defaults['barcode_module_px']))),
            'meta_height_px'             => max(14, min(100, (int)($input['meta_height_px'] ?? $defaults['meta_height_px']))),
            'section_gap_px'             => max(0, min(24, (int)($input['section_gap_px'] ?? $defaults['section_gap_px']))),
        ];

        $sql = "INSERT INTO system_settings (setting_key, setting_value, description)
                VALUES ('snapp_warehouse_label_settings', :v, 'تنظیمات چاپ لیبل انبار اسنپ روی پرینتر حرارتی')
                ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)";
        $stmt = $this->conn->prepare($sql);
        $stmt->execute([':v' => json_encode($clean, JSON_UNESCAPED_UNICODE)]);

        return $clean;
    }

    /**
     * بروزرسانی وضعیت چاپ توسط مامور محلی
     * 
     * @param int $id شناسه رکورد در جدول صف چاپ
     * @param string $status وضعیت جدید (PRINTED, FAILED, PRINTING)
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
        $sql = "UPDATE order_print_queue SET status = 'PENDING', attempts = 0, last_error = NULL WHERE order_id = :order_id OR id = :id";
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
