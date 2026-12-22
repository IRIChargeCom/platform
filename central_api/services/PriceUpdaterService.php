<?php
/**
 * PriceUpdaterService
 *
 * سرویس آپدیت قیمت - نسخه نهایی با فیلتر دقیق بر اساس SKU
 */

require_once __DIR__ . '/../repositories/ProductSyncQueueRepository.php';
require_once __DIR__ . '/../repositories/WooCommerceSyncQueueRepository.php';

class PriceUpdaterService {
    private PDO $db;
    private ProductSyncQueueRepository $localQueue;
    private WooCommerceSyncQueueRepository $wooQueue;

    public function __construct($db) {
        $this->db = $db;
        $this->localQueue = new ProductSyncQueueRepository($db);
        $this->wooQueue = new WooCommerceSyncQueueRepository($db);
    }

    public function executePriceUpdate(stdClass $command): array {
        // --- 1. Validation ---
        if (!isset($command->filters) || !is_object($command->filters)) {
            throw new InvalidArgumentException("ساختار دستور نامعتبر است. آبجکت filters الزامی است.");
        }

        $isDryRun = isset($command->dry_run) && $command->dry_run === true;

        if (!$isDryRun) {
            if (!isset($command->action) && !isset($command->updates)) {
                 throw new InvalidArgumentException("برای اعمال تغییرات، باید action یا updates ارسال شود.");
            }
        }

        // --- 2. Build Precise Query based on SKU Structure ---
        $params = [];
        $whereClauses = [];
        
        // Fetch Brand and Model Codes for precise SKU filtering
        $brandCode = null;
        $modelCode = null;

        if (!empty($command->filters->brand_id)) {
            $stmt = $this->db->prepare("SELECT code FROM brands WHERE id = ?");
            $stmt->execute([$command->filters->brand_id]);
            $brandCode = $stmt->fetchColumn();
        }

        if (!empty($command->filters->model_id)) {
            $stmt = $this->db->prepare("SELECT code FROM models WHERE id = ?");
            $stmt->execute([$command->filters->model_id]);
            $modelCode = $stmt->fetchColumn();
        }

        // Apply SKU-based filtering (Solves ID/Code collision)
        if ($brandCode && $modelCode) {
            // Match exact Brand and Model in SKU
            // Models and brands are usually zero padded if they are numbers or short strings, but let's rely on exact dash surroundings.
            $whereClauses[] = "(pv.sku LIKE :sku_pattern_exact OR pv.sku LIKE :sku_pattern_start)";
            $params[':sku_pattern_exact'] = '%-' . $brandCode . '-' . $modelCode . '-%';
            $params[':sku_pattern_start'] = $brandCode . '-' . $modelCode . '-%';
        } elseif ($brandCode) {
            // Match Brand only
            $whereClauses[] = "(pv.sku LIKE :sku_pattern_exact OR pv.sku LIKE :sku_pattern_start)";
            $params[':sku_pattern_exact'] = '%-' . $brandCode . '-%';
            $params[':sku_pattern_start'] = $brandCode . '-%';
        } elseif ($modelCode) {
            // Match Model only (any brand) - STRICT MATCHING WITH DASHES
            $whereClauses[] = "(pv.sku LIKE :sku_pattern_exact";
            // By wrapping with dashes, %-10-% will explicitly match `-10-` and NOT `-100-` or `-101-`
            // But what if the model is the very first part? Rare, but handled:
            $params[':sku_pattern_exact'] = '%-' . $modelCode . '-%';
            
            // To ensure we don't miss SKUs where model is the first part (e.g. 10-RED)
            $whereClauses[count($whereClauses)-1] .= " OR pv.sku LIKE :sku_pattern_start)";
            $params[':sku_pattern_start'] = $modelCode . '-%';
        }

        // Other direct filters
        if (!empty($command->filters->age_group)) {
            $whereClauses[] = "pv.age_group = :age_group";
            $params[':age_group'] = $command->filters->age_group;
        }
        if (!empty($command->filters->size)) {
            $whereClauses[] = "pv.size = :size";
            $params[':size'] = $command->filters->size;
        }
        if (!empty($command->filters->sizes) && is_array($command->filters->sizes)) {
            $sizePlaceholders = [];
            foreach (array_values($command->filters->sizes) as $index => $size) {
                $ph = ":size_" . $index;
                $sizePlaceholders[] = $ph;
                $params[$ph] = $size;
            }

            if (!empty($sizePlaceholders)) {
                $whereClauses[] = "pv.size IN (" . implode(", ", $sizePlaceholders) . ")";
            }
        }

        // Special case: manual selection overrides filters
        if (isset($command->include_skus) && is_array($command->include_skus) && !empty($command->include_skus)) {
            $whereClauses = []; // Reset filters
            $params = [];
            $skuPlaceholders = [];
            foreach ($command->include_skus as $index => $sku) {
                $ph = ":sku_" . $index;
                $skuPlaceholders[] = $ph;
                $params[$ph] = $sku;
            }
            $whereClauses[] = "pv.sku IN (" . implode(", ", $skuPlaceholders) . ")";
        }

        if (empty($whereClauses)) {
             if ($isDryRun) {
                $selectSql = "SELECT pv.sku, pv.product_id, pv.full_name, pv.purchase_price, pv.base_selling_price, pv.size, pv.color_id, c.code AS color_code, c.name AS color_name, c.hex_code AS color_hex FROM product_variants pv LEFT JOIN colors c ON pv.color_id = c.id ORDER BY pv.sku DESC LIMIT 50";
                $stmt = $this->db->query($selectSql);
                $res = $stmt->fetchAll(PDO::FETCH_ASSOC);
                return ["success" => true, "mode" => "preview", "count" => count($res), "products" => $res];
            } else {
                throw new InvalidArgumentException("برای آپدیت، حداقل یک فیلتر الزامی است.");
            }
        }

        // --- 3. Execute ---
        if (!$isDryRun) $this->db->beginTransaction();
        try {
            $selectSql = "SELECT pv.sku, pv.product_id, pv.full_name, pv.purchase_price, pv.base_selling_price, pv.wholesale_selling_price, pv.size, pv.age_group, pv.sales_type, pv.color_id, c.code AS color_code, c.name AS color_name, c.hex_code AS color_hex, pv.gender, pv.pack_size, pv.ItemCode, pv.sync_status 
                          FROM product_variants pv 
                          LEFT JOIN colors c ON pv.color_id = c.id
                          WHERE " . implode(" AND ", $whereClauses);

            // LOGGING
            $logMsg = "Precise SKU Query: $selectSql\nParams: " . print_r($params, true) . "\n";
            file_put_contents(__DIR__ . '/../debug_price.log', $logMsg, FILE_APPEND);

            $stmtSelect = $this->db->prepare($selectSql);
            $stmtSelect->execute($params);
            $productsToUpdate = $stmtSelect->fetchAll(PDO::FETCH_ASSOC);

            if (empty($productsToUpdate)) {
                if (!$isDryRun) $this->db->commit();
                return ["success" => true, "affected_rows" => 0, "message" => "هیچ محصولی با این مشخصات یافت نشد."];
            }

            if ($isDryRun) {
                return [ "success" => true, "mode" => "preview", "count" => count($productsToUpdate), "products" => $productsToUpdate ];
            }

            // --- Update Logic (Apply) ---
            if (!isset($command->updates) || !is_array($command->updates)) {
                 if (isset($command->action)) { $command->updates = [$command->action->field => $command->action->value]; }
            }

            $setClauses = [];
            $updateParams = $params;
            foreach ($command->updates as $field => $value) {
                if ($field === 'base_selling_price_percent_add') {
                    $paramName = ":upd_{$field}";
                    $setClauses[] = "base_selling_price = CEIL((base_selling_price * (1 + ({$paramName} / 100))) / 1000) * 1000";
                    $updateParams[$paramName] = $value;
                    continue;
                }

                if (!in_array($field, ['purchase_price', 'base_selling_price', 'wholesale_selling_price'])) continue;
                $paramName = ":upd_{$field}";
                $setClauses[] = "{$field} = {$paramName}";
                $updateParams[$paramName] = $value;
            }

            if (empty($setClauses)) {
                throw new InvalidArgumentException("هیچ فیلد قیمت معتبری برای آپدیت ارسال نشده است.");
            }

            $updateSql = "UPDATE product_variants pv SET " . implode(", ", $setClauses) . " WHERE " . implode(" AND ", $whereClauses);
            $stmtUpdate = $this->db->prepare($updateSql);
            $stmtUpdate->execute($updateParams);
            $affectedRows = $stmtUpdate->rowCount();

            // Enqueue Tasks for each updated SKU
            foreach ($productsToUpdate as $product) {
                foreach ($command->updates as $field => $value) {
                    if ($field === 'base_selling_price_percent_add') {
                        $product['base_selling_price'] = ceil(((float)$product['base_selling_price'] * (1 + ((float)$value / 100))) / 1000) * 1000;
                        continue;
                    }

                    $product[$field] = $value;
                }
                unset($product['initial_stock']); 
                unset($product['pack_size']); 
                
                $this->localQueue->enqueueOrUpdateProduct($product['sku'], $product, 'PENDING_UPDATE');
                $this->wooQueue->enqueueProduct($product['sku'], ['action' => 'UPDATE', 'sku' => $product['sku']]);
            }

            $this->db->commit();
            return ["success" => true, "affected_rows" => $affectedRows];

        } catch (Exception $e) {
            if (!$isDryRun) $this->db->rollBack();
            throw $e;
        }
    }
}
?>
