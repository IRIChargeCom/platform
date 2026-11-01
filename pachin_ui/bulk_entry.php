<?php
$page_title = "ثبت ورودی گروهی (ماتریسی)";
require_once 'includes/header.php';
require_once 'api_client.php';

// Fetch initial data
$categories = [];
$warehouses = [];
try {
    $categories = api_get('/categories.php') ?? [];
    $warehouses = api_get('/warehouses.php') ?? [];
} catch (Exception $e) {
    $error_message = "خطا در دریافت اطلاعات اولیه: " . $e->getMessage();
}
?>

<style>
    .model-card { cursor: pointer; transition: all 0.2s; border: 2px solid transparent; }
    .model-card:hover { transform: translateY(-3px); box-shadow: 0 5px 15px rgba(0,0,0,0.1); }
    .model-card.selected { border-color: #667eea; background-color: #f8f9fa; }
    
    .variant-input { text-align: center; font-size: 1.1rem; font-weight: bold; min-width: 60px; }
    .color-group { background: #fff; border-radius: 10px; padding: 15px; margin-bottom: 15px; box-shadow: 0 2px 5px rgba(0,0,0,0.05); }
    .color-header { display: flex; align-items: center; margin-bottom: 10px; padding-bottom: 10px; border-bottom: 1px solid #eee; }
    .size-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(140px, 1fr)); gap: 15px; }
    .size-item { text-align: center; background: #fcfcfc; padding: 10px; border-radius: 8px; border: 1px solid #eee; }
    
    /* Floating Cart Button */
    .floating-cart-btn {
        position: fixed;
        bottom: 90px; /* Above mobile nav */
        left: 20px;
        width: 60px;
        height: 60px;
        background: linear-gradient(135deg, #11998e, #38ef7d);
        color: white;
        border-radius: 50%;
        box-shadow: 0 4px 15px rgba(0,0,0,0.3);
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.5rem;
        z-index: 1060;
        cursor: pointer;
        transition: transform 0.2s;
    }
    .floating-cart-btn:hover { transform: scale(1.1); color: white; }
    .cart-badge {
        position: absolute;
        top: -5px;
        right: -5px;
        background: #ff4757;
        color: white;
        font-size: 0.8rem;
        font-weight: bold;
        border-radius: 50%;
        width: 24px;
        height: 24px;
        display: flex;
        align-items: center;
        justify-content: center;
        border: 2px solid white;
    }
    
    @media (min-width: 992px) {
        .floating-cart-btn { bottom: 30px; left: 30px; }
    }
</style>

<div class="container-fluid pb-5 mb-5">
    <h1 class="mb-4 text-primary"><i class="bi bi-grid-3x3-gap me-2"></i><?php echo $page_title; ?></h1>

    <?php if (isset($error_message)): ?>
        <div class="alert alert-danger"><?php echo $error_message; ?></div>
    <?php endif; ?>

    <!-- Step 1: Select Model -->
    <div class="card mb-4">
        <div class="card-header bg-white fw-bold">۱. انتخاب مدل</div>
        <div class="card-body">
            <div class="row g-3">
                <div class="col-md-3">
                    <label class="form-label">دسته‌بندی</label>
                    <select id="filter_category" class="form-select">
                        <option value="">انتخاب کنید...</option>
                        <?php foreach ($categories as $cat): ?>
                            <option value="<?php echo $cat['id']; ?>"><?php echo htmlspecialchars($cat['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label">برند</label>
                    <select id="filter_brand" class="form-select" disabled>
                        <option value="">ابتدا دسته‌بندی را انتخاب کنید</option>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label">جستجوی مدل</label>
                    <input type="text" id="search_model" class="form-control" placeholder="نام مدل را بنویسید...">
                </div>
                <div class="col-md-2 d-flex align-items-end">
                    <button id="btn_search" class="btn btn-primary w-100"><i class="bi bi-search"></i> یافتن مدل</button>
                </div>
            </div>

            <!-- Models Result Grid -->
            <div id="models_grid" class="row g-3 mt-3"></div>
            <div id="models_loading" class="text-center py-4 d-none"><div class="spinner-border text-primary"></div></div>
        </div>
    </div>

    <!-- Step 2: Matrix Entry -->
    <div id="matrix_section" class="d-none animate__animated animate__fadeIn">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <button class="btn btn-outline-secondary" id="btn_change_model">
                <i class="bi bi-arrow-right me-1"></i> بازگشت به مرحله قبل
            </button>
        </div>

        <div class="card mb-4 border-primary">
            <div class="card-header bg-primary text-white d-flex justify-content-between align-items-center">
                <span>۲. ورود تعداد (ماتریسی) - <span id="selected_model_name" class="fw-bold text-warning"></span></span>
            </div>
            <div class="card-body bg-light">
                <div id="variants_matrix">
                    <!-- Variants will be injected here -->
                </div>
                <div id="matrix_loading" class="text-center py-5 d-none"><div class="spinner-border text-primary"></div><br>در حال بارگذاری تنوع‌ها...</div>
            </div>
        </div>
    </div>
</div>

<!-- Floating Cart Button -->
<div id="cart_fab" class="floating-cart-btn d-none" data-bs-toggle="modal" data-bs-target="#cartModal">
    <i class="bi bi-cart-check"></i>
    <span class="cart-badge" id="cart_badge_count">0</span>
</div>

<!-- Cart Modal -->
<div class="modal fade" id="cartModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header bg-light">
                <h5 class="modal-title"><i class="bi bi-cart3 me-2"></i>لیست اقلام ورودی (سبد خرید)</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                
                <div class="alert alert-info small">
                    <i class="bi bi-info-circle me-1"></i>
                    این اقلام هنوز ثبت نهایی نشده‌اند. پس از بررسی، دکمه ثبت نهایی را بزنید.
                </div>

                <!-- Cart Items Table -->
                <div class="table-responsive">
                    <table class="table table-striped table-hover align-middle">
                        <thead class="table-light">
                            <tr>
                                <th>نام کالا (مدل - رنگ - سایز)</th>
                                <th class="text-center" style="width: 100px;">تعداد</th>
                                <th class="text-center" style="width: 60px;">حذف</th>
                            </tr>
                        </thead>
                        <tbody id="cart_items_body">
                            <!-- JS will populate this -->
                        </tbody>
                        <tfoot class="table-group-divider">
                            <tr>
                                <td class="fw-bold text-end">مجموع کل:</td>
                                <td class="text-center fw-bold fs-5 text-primary" id="cart_total_qty">0</td>
                                <td></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>

                <!-- Warehouse Selection -->
                <div class="mt-4 p-3 bg-light border rounded">
                    <label class="form-label fw-bold mb-2">انبار مقصد (ورودی)</label>
                    <select id="target_warehouse" class="form-select form-select-lg border-success">
                        <option value="">-- انتخاب انبار --</option>
                        <?php foreach ($warehouses as $wh): ?>
                            <option value="<?php echo $wh['id']; ?>"><?php echo htmlspecialchars($wh['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">بستن</button>
                <button type="button" class="btn btn-success px-4" id="btn_final_submit">
                    <i class="bi bi-check-circle-fill me-2"></i>ثبت نهایی سفارش
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Toast -->
<div class="toast-container position-fixed bottom-0 end-0 p-3" style="z-index: 1100">
  <div id="liveToast" class="toast" role="alert" aria-live="assertive" aria-atomic="true">
    <div class="toast-header">
      <strong class="me-auto">پیغام سیستم</strong>
      <button type="button" class="btn-close" data-bs-dismiss="toast" aria-label="Close"></button>
    </div>
    <div class="toast-body"></div>
  </div>
</div>

<!-- Config for JS -->
<script>
    window.BulkEntryConfig = {
        apiBaseUrl: '<?php echo API_BASE_URL; ?>',
        apiKey: '<?php echo UI_API_KEY; ?>'
    };
</script>
<script src="js/bulk_entry.js?v=1.0.2"></script>

<?php require_once 'includes/footer.php'; ?>