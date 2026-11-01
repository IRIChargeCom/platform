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

            // ۵. بررسی وجود قبلی سفارش در صف چاپ
            $checkStmt = $this->conn->prepare("SELECT id, status FROM order_print_queue WHERE order_id = :order_id LIMIT 1");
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
                        (order_id, channel_name, snapp_order_number, buyer_name, delivery_type, is_express, order_date, items_json, status) 
                       VALUES 
                        (:order_id, :channel_name, :snapp_order_number, :buyer_name, :delivery_type, :is_express, :order_date, :items_json, 'PENDING')";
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
     * دریافت لیست کارهای در انتظار چاپ برای مامور محلی
     * 
     * @param int $limit تعداد مجاز
     * @return array
     */
    public function getPendingJobs(int $limit = 10): array {
        $sql = "SELECT id, order_id, channel_name, snapp_order_number, buyer_name, delivery_type, is_express, order_date, items_json, status, attempts 
                FROM order_print_queue 
                WHERE status IN ('PENDING', 'FAILED') AND attempts < 5 
                ORDER BY id ASC 
                LIMIT :limit";
        $stmt = $this->conn->prepare($sql);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // دیکود کردن اقلام به آرایه آبجکت برای ارسال تمیز به Agent
        foreach ($rows as &$row) {
            $row['items'] = json_decode($row['items_json'] ?? '[]', true);
            unset($row['items_json']);
        }
        return $rows;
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
