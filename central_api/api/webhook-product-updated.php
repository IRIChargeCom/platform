<?php
// central_api/api/webhook-product-updated.php

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once dirname(__DIR__) . '/repositories/ProductImageRepository.php';

// Helper function to log messages to a dedicated webhook log file.
function log_webhook_message($message) {
    $logDir = __DIR__ . '/../logs';
    if (!is_dir($logDir)) {
        mkdir($logDir, 0755, true);
    }
    $logFile = $logDir . '/woocommerce_webhook.log';
    error_log(date('[Y-m-d H:i:s] ') . $message . "\n", 3, $logFile);
}

log_webhook_message("--- Webhook received ---");
log_webhook_message("Headers received: " . json_encode(getallheaders()));

// --- Security Validation ---
$bypassSignature = false;
$pachinSecret = $_SERVER['HTTP_X_PACHIN_SECRET'] ?? '';

// Allow internal plugin to bypass signature if key matches WORDPRESS_PLUGIN_SECRET or UI_API_KEY
$isValidSecret = false;
if (!empty($pachinSecret)) {
    if (defined('WORDPRESS_PLUGIN_SECRET') && $pachinSecret === WORDPRESS_PLUGIN_SECRET) {
        $isValidSecret = true;
    } elseif (defined('UI_API_KEY') && $pachinSecret === UI_API_KEY) {
        $isValidSecret = true;
    }
}

if ($isValidSecret) {
    $bypassSignature = true;
    log_webhook_message("Authenticated via X-Pachin-Secret.");
}

if (!$bypassSignature) {
    if (!defined('WOOCOMMERCE_WEBHOOK_SECRET')) {
        http_response_code(500);
        log_webhook_message("Error: WOOCOMMERCE_WEBHOOK_SECRET is not defined in config.php.");
        echo 'Server configuration error.';
        exit();
    }

    $signature = $_SERVER['HTTP_X_WC_WEBHOOK_SIGNATURE'] ?? '';
    if (empty($signature)) {
        http_response_code(401);
        log_webhook_message("Error: Webhook signature is missing.");
        echo 'Webhook signature is missing.';
        exit();
    }

    $payload = file_get_contents('php://input');
    $expected_signature = base64_encode(hash_hmac('sha256', $payload, WOOCOMMERCE_WEBHOOK_SECRET, true));

    if (!hash_equals($expected_signature, $signature)) {
        http_response_code(401);
        log_webhook_message("Error: Invalid webhook signature.");
        echo 'Invalid webhook signature.';
        exit();
    }
    log_webhook_message("Signature validated successfully.");
} else {
    $payload = file_get_contents('php://input');
}

// --- Process Payload ---
$data = json_decode($payload, true);

if (json_last_error() !== JSON_ERROR_NONE || (!isset($data['id']) && empty($data['sku']))) {
    http_response_code(400);
    log_webhook_message("Error: Invalid JSON or missing both 'id' and 'sku' in payload. Payload: " . $payload);
    echo 'Invalid JSON or missing data.';
    exit();
}

$wooId = isset($data['id']) ? (int)$data['id'] : 0;
$sku = $data['sku'] ?? '';
$images = $data['images'] ?? [];
$parentId = isset($data['parent_id']) ? (int)$data['parent_id'] : 0;

log_webhook_message("Webhook received: Woo ID={$wooId}, SKU='{$sku}', Parent ID={$parentId}, Images count=" . count($images));

try {
    $database = new Database();
    $db = $database->getConnection();

    $productImageRepository = new ProductImageRepository($db);
    $success = true;
    $triggerSku = '';

    // ۱. اگر این درخواست مربوط به محصول اصلی (Variable Product) باشد یا فقط SKU بدون ID ارسال شده باشد:
    if ($parentId === 0) {
        $ourProductId = null;
        if ($wooId > 0) {
            // پیدا کردن شناسه محصول در دیتابیس خودمان از روی شناسه ووکامرس
            $stmtParent = $db->prepare("SELECT id FROM products WHERE woocommerce_product_id = :woo_id LIMIT 1");
            $stmtParent->execute(['woo_id' => $wooId]);
            $ourProductId = $stmtParent->fetchColumn();
        } elseif (!empty($sku)) {
            // پیدا کردن شناسه محصول والد از روی SKU واریانت در جدول product_variants
            $stmtParent = $db->prepare("SELECT product_id FROM product_variants WHERE sku = :sku LIMIT 1");
            $stmtParent->execute(['sku' => $sku]);
            $ourProductId = $stmtParent->fetchColumn();
        }
        
        if ($ourProductId) {
            // پیدا کردن تمام SKUهای واریانت‌های این محصول پدر
            $stmtVars = $db->prepare("SELECT sku FROM product_variants WHERE product_id = :pid");
            $stmtVars->execute(['pid' => $ourProductId]);
            $variantSkus = $stmtVars->fetchAll(PDO::FETCH_COLUMN);
            
            if (!empty($variantSkus)) {
                log_webhook_message("Syncing parent gallery (" . count($images) . " images) to " . count($variantSkus) . " variant SKUs.");
                foreach ($variantSkus as $varSku) {
                    $productImageRepository->syncImages($varSku, $images);
                }
                // انتخاب اولین واریانت برای به کار انداختن فرآیند بروزرسانی تلگرام/پیام‌رسان‌ها
                $triggerSku = $variantSkus[0];
            }
        }
        
        // همچنین سینک روی SKU خود پدر یا اگر واریانت پیدا نشد روی خود SKU
        if (!empty($sku)) {
            $productImageRepository->syncImages($sku, $images);
            if (empty($triggerSku)) {
                $triggerSku = $sku;
            }
        }
    } else {
        // ۲. اگر درخواست مربوط به یک واریانت تکی باشد (مثلاً بروزرسانی موجودی یا قیمت):
        if (!empty($sku)) {
            // برای جلوگیری از خراب شدن آلبوم تصویر اصلی، فقط در صورتی کل تصاویر را بازنویسی می‌کنیم
            // که تعداد تصاویر جدید بیشتر از ۱ باشد یا هیچ تصویری از قبل برای این SKU ثبت نشده باشد.
            $existingImages = $productImageRepository->getImages($sku, 1);
            if (count($images) <= 1 && !empty($existingImages)) {
                log_webhook_message("Skipping image sync for variation SKU '{$sku}' to preserve parent gallery.");
            } else {
                $success = $productImageRepository->syncImages($sku, $images);
            }
            $triggerSku = $sku;
        }
    }

    if ($success) {
        if (!empty($triggerSku)) {
            // --- Trigger Telegram Update ---
            try {
                require_once dirname(__DIR__) . '/services/TelegramProductService.php';
                require_once dirname(__DIR__) . '/repositories/ProductVariantRepository.php';

                $telegramService = new TelegramProductService($db);
                $productVariantRepository = new ProductVariantRepository($db);
                
                $productData = $productVariantRepository->findBySku($triggerSku);
                
                if ($productData) {
                    // متد updateProductMessage به صورت هوشمند تصاویر و اطلاعات جدید را از دیتابیس می‌خواند
                    $telegramService->updateProductMessage($triggerSku, $productData);
                    log_webhook_message("Triggered Telegram update for SKU: {$triggerSku}");
                } else {
                    log_webhook_message("Warning: Product data not found for SKU: {$triggerSku}, skipping Telegram update.");
                }
            } catch (Exception $tgEx) {
                log_webhook_message("Error updating Telegram for SKU {$triggerSku}: " . $tgEx->getMessage());
            }
            // -------------------------------
        }

        http_response_code(200);
        log_webhook_message("Successfully processed image sync for Woo ID: {$wooId}");
        echo 'Webhook processed successfully.';
    } else {
        throw new Exception("syncImages method returned false.");
    }

} catch (Exception $e) {
    http_response_code(500);
    log_webhook_message("Error: Exception during database operation for Woo ID: {$wooId}. Message: " . $e->getMessage());
    echo 'An internal server error occurred.';
}

?>