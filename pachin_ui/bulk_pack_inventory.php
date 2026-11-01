<?php
/**
 * ===================================================================
 * ⚠️ DEPRECATED: This page is replaced by the new Warehouse Panel (LPN)
 * ===================================================================
 * 
 * The old bulk_pack_inventory system (using `bulk_pack_inventory` table)
 * has been superseded by the new architecture:
 *   - Table: `bulk_packs` + `bulk_pack_items`
 *   - Service: BulkPackService (with LPN, FIFO, Pricing Engine)
 *   - UI: warehouse_panel.php
 * 
 * This file now redirects to the new Warehouse Panel.
 * If you need the old inventory page temporarily, access: bulk_pack_inventory_legacy.php
 */

$page_title = "موجودی بسته‌های محصول عمده";
require_once 'includes/header.php';

$bulk_product_id = isset($_GET['bulk_product_id']) ? (int)$_GET['bulk_product_id'] : 0;
?>

<div class="container py-5">
    <div class="card border-warning">
        <div class="card-header bg-warning text-dark">
            <h5 class="mb-0"><i class="bi bi-exclamation-triangle me-2"></i>این صفحه منسوخ شده است</h5>
        </div>
        <div class="card-body text-center py-5">
            <div class="mb-4">
                <i class="bi bi-arrow-right-circle" style="font-size: 4rem; color: var(--bs-warning);"></i>
            </div>
            <h4 class="mb-3">سیستم مدیریت بسته‌ها ارتقا یافته است</h4>
            <p class="text-muted mb-4">
                مدیریت بسته‌ها اکنون از طریق <strong>پنل انبار (LPN)</strong> انجام می‌شود.<br>
                قابلیت‌های جدید: بارکد/LPN، قیمت‌گذاری خودکار، کسر FIFO، همگام‌سازی با ووکامرس
            </p>
            <div class="d-flex justify-content-center gap-3">
                <a href="warehouse_panel.php" class="btn btn-primary btn-lg">
                    <i class="bi bi-qr-code-scan me-2"></i>رفتن به پنل انبار جدید
                </a>
                <a href="bulk_products.php" class="btn btn-outline-secondary btn-lg">
                    <i class="bi bi-box-seam me-2"></i>محصولات عمده
                </a>
            </div>

            <?php if ($bulk_product_id > 0): ?>
                <div class="alert alert-info mt-4 d-inline-block">
                    <small>
                        <i class="bi bi-info-circle me-1"></i>
                        شما از صفحه محصول عمده #<?= $bulk_product_id ?> هدایت شدید.
                        در پنل انبار جدید می‌توانید بسته‌های این محصول را مدیریت کنید.
                    </small>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php require_once 'includes/footer.php'; ?>
