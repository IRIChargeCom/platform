<?php
/**
 * PriceUpdaterService
 *
 * سرویس آپدیت قیمت - نسخه اصلاح شده برای عیب‌یابی دقیق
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

        // --- 2. Build Query ---
        $params = [];
        $joins = [];
        $whereClauses = [];

        // Special case: include_skus overrides filters
        if (isset($command->include_skus) && is_array($command->include_skus) && !empty($command->include_skus)) {
            $skuPlaceholders = [];
            foreach ($command->include_skus as $index => $sku) {
                $ph = ":sku_" . $index;
                $skuPlaceholders[] = $ph;
                $params[$ph] = $sku;
            }
            $whereClauses[] = "pv.sku IN (" . implode(", ", $skuPlaceholders) . ")";
        } else {
            // Standard filters
            foreach ($command->filters as $key => $value) {
                if ($value === null || $value === '') continue; // Skip empty filters

                switch ($key) {
                    case 'brand_id':
                        $joins['products'] = " JOIN products p ON pv.product_id = p.id";
                        $stmt = $this->db->prepare("SELECT id, code FROM brands WHERE id = ?");
                        $stmt->execute([$value]);
                        $info = $stmt->fetch(PDO::FETCH_ASSOC);
                        if ($info && !empty($info['code'])) {
                            $whereClauses[] = "(p.brand_id = :b_id OR p.brand_id = :b_code)";
                            $params[':b_id'] = $info['id'];
                            $params[':b_code'] = $info['code'];
                        } else {
                            $whereClauses[] = "p.brand_id = :brand_id";
                            $params[':brand_id'] = $value;
                        }
                        break;

                    case 'model_id':
                        $joins['products'] = " JOIN products p ON pv.product_id = p.id";
                        $stmt = $this->db->prepare("SELECT id, code FROM models WHERE id = ?");
                        $stmt->execute([$value]);
                        $info = $stmt->fetch(PDO::FETCH_ASSOC);
                        if ($info && !empty($info['code'])) {
                            $whereClauses[] = "(p.model_id = :m_id OR p.model_id = :m_code)";
                            $params[':m_id'] = $info['id'];
                            $params[':m_code'] = $info['code'];
                        } else {
                            $whereClauses[] = "p.model_id = :model_id";
                            $params[':model_id'] = $value;
                        }
                        break;

                    case 'age_group':
                        $whereClauses[] = "pv.age_group = :age_group";
                        $params[':age_group'] = $value;
                        break;

                    case 'size':
                        $whereClauses[] = "pv.size = :size";
                        $params[':size'] = $value;
                        break;
                }
            }
        }

        if (empty($whereClauses)) {
             if ($isDryRun) {
                $selectSql = "SELECT pv.sku, pv.product_id, pv.full_name, pv.purchase_price, pv.base_selling_price, pv.size FROM product_variants pv LIMIT 50";
                $stmt = $this->db->prepare($selectSql);
                $stmt->execute();
                $res = $stmt->fetchAll(PDO::FETCH_ASSOC);
                return ["success" => true, "mode" => "preview", "count" => count($res), "products" => $res];
            } else {
                throw new InvalidArgumentException("برای آپدیت، حداقل یک فیلتر الزامی است.");
            }
        }

        // --- 3. Execute ---
        if (!$isDryRun) $this->db->beginTransaction();
        try {
            // Select Columns
            $selectSql = "SELECT pv.sku, pv.product_id, pv.full_name, pv.purchase_price, pv.base_selling_price, pv.wholesale_selling_price, pv.size, pv.age_group, pv.sales_type, pv.color_id, pv.gender, pv.pack_size, pv.ItemCode, pv.sync_status 
                          FROM product_variants pv"
                       . implode("", $joins)
                       . " WHERE " . implode(" AND ", $whereClauses);

            // LOGGING
            $logMsg = "Query: $selectSql\nParams: " . print_r($params, true) . "\n";
            file_put_contents(__DIR__ . '/../debug_price.log', $logMsg, FILE_APPEND);

            $stmtSelect = $this->db->prepare($selectSql);
            foreach ($params as $key => $val) {
                $stmtSelect->bindValue($key, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
            }
            $stmtSelect->execute();
            $productsToUpdate = $stmtSelect->fetchAll(PDO::FETCH_ASSOC);

            // LOGGING RESULT
            file_put_contents(__DIR__ . '/../debug_price.log', "Result Count: " . count($productsToUpdate) . "\n-----------------\\n", FILE_APPEND);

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
                if (!in_array($field, ['purchase_price', 'base_selling_price', 'wholesale_selling_price'])) continue;
                $paramName = ":update_{$field}";
                $setClauses[] = "pv.{$field} = {$paramName}";
                $updateParams[$paramName] = $value;
            }

            $updateSql = "UPDATE product_variants pv" . implode("", $joins) . " SET " . implode(", ", $setClauses) . " WHERE " . implode(" AND ", $whereClauses);
            $stmtUpdate = $this->db->prepare($updateSql);
            foreach ($updateParams as $key => $val) {
                $stmtUpdate->bindValue($key, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
            }
            $stmtUpdate->execute();
            $affectedRows = $stmtUpdate->rowCount();

            // Enqueue Tasks
            foreach ($productsToUpdate as $product) {
                foreach ($command->updates as $field => $value) { $product[$field] = $value; }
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