<?php
$page_title = "مدیریت انبارها، اولویت تخصیص و تنظیمات ایستگاه‌ها";
require_once 'includes/header.php';
require_once 'api_client.php';

$user_perms = $_SESSION['user_permissions'] ?? [];
$user_role_slug = $_SESSION['user_role'] ?? '';
if (!pachin_has_effective_permission('warehouse_management', ['warehouse_out_of_orbit', 'warehouse_manage', 'base_info_manage'], $user_perms, $user_role_slug)) {
    echo '<div class="alert alert-danger mt-3">دسترسی غیرمجاز. شما مجوز مدیریت انبارها را ندارید.</div>';
    require_once 'includes/footer.php';
    exit();
}

$current_user_id = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : 0;
$current_username = $_SESSION['username'] ?? '';
$is_sandbox_mode = !empty($_SESSION['oms_sandbox_mode']);

$legacyWarehouses = [];
$legacyError = null;
try {
    $legacyWarehouses = api_get('/warehouses.php');
} catch (Exception $e) {
    $legacyError = "خطا در دریافت لیست انبارهای پایه: " . $e->getMessage();
}
?>

<style>
    .oms-wh-header {
        background: linear-gradient(135deg, #0f172a 0%, #1e3a5f 100%);
        color: #f8fafc;
        border-radius: 16px;
        padding: 1.15rem 1.4rem;
        box-shadow: 0 10px 24px rgba(15, 23, 42, 0.16);
    }
    .oms-wh-row-out {
        background-color: #fff7ed !important;
    }
    body.dark .oms-wh-row-out {
        background-color: rgba(234, 88, 12, 0.14) !important;
    }
    .oms-priority-badge {
        min-width: 34px;
        display: inline-block;
        text-align: center;
    }
</style>

<div class="oms-wh-header mb-3">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
        <div>
            <h4 class="mb-1 fw-bold"><i class="bi bi-building-gear text-info"></i> مدیریت انبارهای فیزیکی، اولویت تخصیص و تنظیمات عملیات</h4>
            <div class="small text-white-50">تنظیم پویا اولویت کسر موجودی (تخصیص)، حالت «خارج از مدار» انبار، تعریف انبار جدید و قواعد فیلدهای اجباری ایستگاه‌ها</div>
        </div>
        <div class="d-flex gap-2 flex-wrap">
            <a href="online_ops_hub.php" class="btn btn-sm btn-outline-light fw-bold"><i class="bi bi-upc-scan"></i> بازگشت به هاب عملیات</a>
            <a href="warehouse_transfers.php" class="btn btn-sm btn-info fw-bold text-dark"><i class="bi bi-arrow-left-right"></i> انتقال بین انبارها</a>
        </div>
    </div>
</div>

<?php if ($is_sandbox_mode): ?>
<div class="alert border-2 border-warning shadow-sm mb-3 py-2 px-3 d-flex justify-content-between align-items-center flex-wrap gap-2" style="background:#fff7ed; color:#9a3412;">
    <div class="fw-bold small">
        <i class="bi bi-cone-striped text-warning fs-5 me-1"></i>
        حالت شبیهسازی فعال است (<code>dafeir_oms_sandbox</code>) — تغییرات اولویت و «خارج از مدار» روی محیط آزمایشی ذخیره می‌شود.
    </div>
    <form method="POST" action="sandbox_toggle.php" class="d-inline">
        <input type="hidden" name="enable" value="0">
        <input type="hidden" name="redirect" value="warehouses.php">
        <button type="submit" class="btn btn-sm btn-dark fw-bold">خروج به سیستم واقعی</button>
    </form>
</div>
<?php endif; ?>

<?php if (isset($_SESSION['message'])): ?>
    <div class="alert alert-<?= htmlspecialchars($_SESSION['message_type'] ?? 'info') ?>"><?= htmlspecialchars($_SESSION['message']) ?></div>
    <?php unset($_SESSION['message'], $_SESSION['message_type']); ?>
<?php endif; ?>

<!-- Toast Container -->
<div class="toast-container position-fixed bottom-0 start-0 p-3" style="z-index: 10900;" id="whToastContainer"></div>

<div class="row g-3 mb-4">
    <!-- OMS Dynamic Warehouses Card -->
    <div class="col-xl-8 col-lg-12">
        <div class="card shadow-sm h-100">
            <div class="card-header bg-dark text-white d-flex flex-wrap justify-content-between align-items-center gap-2">
                <span class="fw-bold" data-rbac-section="warehouse_priority_orbit"><i class="bi bi-diagram-3-fill text-warning"></i> مدیریت پویا انبارهای OMS و وضعیت مدار</span>
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-sm btn-success fw-bold" id="btnOpenNewOmsWhModal">
                        <i class="bi bi-plus-circle"></i> افزودن انبار OMS جدید
                    </button>
                    <button type="button" class="btn btn-sm btn-warning fw-bold text-dark" id="btnSavePriorities">
                        <i class="bi bi-check2-all"></i> ذخیره ترتیب اولویت‌ها
                    </button>
                </div>
            </div>
            <div class="card-body">
                <div class="alert alert-info small py-2 mb-3">
                    <i class="bi bi-info-circle-fill"></i>
                    ردیف ۱ بالاترین اولویت تخصیص و کسر موجودی است. با فعال کردن <strong>«خارج از مدار (موقتاً بسته)»</strong>، موجودی فیزیکی دست‌نخورده می‌ماند اما در محاسبه ATP سایت/اسنپ و تخصیص ایستگاه‌ها نادیده گرفته شده و صف همگام‌سازی فوراً ارسال می‌شود.
                </div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0" id="omsWarehousesTable">
                        <thead class="table-light">
                            <tr>
                                <th>اولویت</th>
                                <th>کد / نام انبار</th>
                                <th>نوع</th>
                                <th>جفت کل / SKU</th>
                                <th>وضعیت مدار</th>
                                <th>جابه‌جایی اولویت</th>
                            </tr>
                        </thead>
                        <tbody id="omsWarehousesBody">
                            <tr><td colspan="6" class="text-center text-muted py-4">در حال بارگذاری...</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- Required Fields & Station 2 Barcode Settings Card -->
    <div class="col-xl-4 col-lg-12">
        <div class="card shadow-sm h-100 border-primary">
            <div class="card-header bg-primary text-white fw-bold" data-rbac-section="warehouse_settings">
                <i class="bi bi-sliders2-vertical"></i> تنظیمات فیلدهای اجباری و چاپ برچسب
            </div>
            <div class="card-body">
                <form id="hubSettingsForm">
                    <div class="fw-bold small text-secondary mb-2">ثبت سفارش چندکاناله (تلفنی/اینستاگرام/باسلام):</div>
                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" id="cfgReqMobManual">
                        <label class="form-check-label small fw-bold" for="cfgReqMobManual">اجباری بودن موبایل در ثبت سفارش چندکاناله</label>
                    </div>
                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" id="cfgReqNbManual">
                        <label class="form-check-label small fw-bold" for="cfgReqNbManual">اجباری بودن منطقه/محله در ثبت سفارش چندکاناله</label>
                    </div>

                    <div class="fw-bold small text-secondary mb-2">تحویل اکسپرس به پیک (POP - ایستگاه ۲):</div>
                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" id="cfgReqMobPop">
                        <label class="form-check-label small fw-bold" for="cfgReqMobPop">اجباری بودن موبایل در تحویل اکسپرس (POP)</label>
                    </div>
                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" id="cfgReqNbPop">
                        <label class="form-check-label small fw-bold" for="cfgReqNbPop">اجباری بودن منطقه/محله در تحویل اکسپرس (POP)</label>
                    </div>
                    <div class="text-muted mb-3" style="font-size: 0.78rem;">
                        <i class="bi bi-shield-check text-success"></i> نکته: حتی در حالت اختیاری، در صورت وارد شدن شماره موبایل، صحت فرمت ۱۱ رقمی (<code>09xxxxxxxxx</code>) به‌صورت هوشمند کنترل می‌شود.
                    </div>

                    <hr class="my-2">
                    <div class="fw-bold small text-secondary mb-2">چاپ برچسب تکی سبد ایستگاه ۲:</div>
                    <select class="form-select form-select-sm mb-3" id="cfgUnitPrintMode">
                        <option value="BIXOLON">لیبل‌پرینتر BIXOLON (پیش‌فرض - برچسب تکی هر جفت)</option>
                        <option value="THERMAL_57_SLIP">فیش حرارتی ۵۷mm برش‌خورده (Tear-Off Slip)</option>
                    </select>

                    <button type="submit" class="btn btn-primary w-100 fw-bold" id="btnSaveHubSettings">
                        <i class="bi bi-save2"></i> ذخیره تنظیمات عملیات
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- Legacy Warehouses Table (preserved for Brilian accounting warehouse mapping) -->
<div class="card shadow-sm">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span class="fw-bold">لیست انبارهای پایه (اتصال حسابداری برلیان)</span>
        <a href="warehouse_form.php?action=create" class="btn btn-sm btn-outline-primary">افزودن انبار پایه</a>
    </div>
    <div class="card-body">
        <?php if ($legacyError): ?>
            <div class="alert alert-danger"><?= htmlspecialchars($legacyError) ?></div>
        <?php endif; ?>
        <div class="table-responsive">
            <table class="table table-striped table-hover align-middle mb-0">
                <thead><tr><th>شناسه</th><th>نام</th><th>متصل به حسابداری</th><th>عملیات</th></tr></thead>
                <tbody>
                    <?php if (!empty($legacyWarehouses)): ?>
                        <?php foreach ($legacyWarehouses as $warehouse): ?>
                            <tr>
                                <td><?= htmlspecialchars($warehouse['id']); ?></td>
                                <td><?= htmlspecialchars($warehouse['name']); ?></td>
                                <td><?= !empty($warehouse['is_linked_to_accounting']) ? 'بله' : 'خیر'; ?></td>
                                <td>
                                    <a href="warehouse_form.php?action=edit&id=<?= (int) $warehouse['id']; ?>" class="btn btn-sm btn-warning">ویرایش</a>
                                    <form action="warehouse_action.php" method="POST" class="d-inline legacy-delete-form">
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= (int) $warehouse['id']; ?>">
                                        <button type="button" class="btn btn-sm btn-danger btn-legacy-del" data-name="<?= htmlspecialchars($warehouse['name']); ?>">حذف</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr><td colspan="4" class="text-center text-muted">انباری یافت نشد.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Confirm Modal (Orbit / Legacy Delete) -->
<div class="modal fade" id="whConfirmModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-warning-subtle">
                <h5 class="modal-title fw-bold" id="whConfirmTitle">تایید عملیات</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="whConfirmBody"></div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
                <button type="button" class="btn btn-danger fw-bold" id="whConfirmSubmit">تایید و اجرا</button>
            </div>
        </div>
    </div>
</div>

<!-- New OMS Warehouse Modal -->
<div class="modal fade" id="newOmsWhModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-dark text-white">
                <h5 class="modal-title fw-bold"><i class="bi bi-plus-circle text-success"></i> تعریف انبار OMS جدید</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form id="newOmsWhForm">
                <div class="modal-body">
                    <div class="mb-2">
                        <label class="form-label small fw-bold">نام فارسی انبار *</label>
                        <input type="text" class="form-control" id="newWhName" required placeholder="مثلاً: انبار ۴ شعبه غرب">
                    </div>
                    <div class="row g-2 mb-2">
                        <div class="col-6">
                            <label class="form-label small fw-bold">کد سیستمی انبار *</label>
                            <input type="text" class="form-control text-uppercase" dir="ltr" id="newWhCode" required placeholder="W4">
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-bold">اولویت تخصیص</label>
                            <input type="number" class="form-control" id="newWhPriority" value="40" min="1">
                        </div>
                    </div>
                    <div class="row g-2 mb-2">
                        <div class="col-6">
                            <label class="form-label small fw-bold">نوع انبار</label>
                            <select class="form-select" id="newWhType">
                                <option value="PHYSICAL_OWNED">فیزیکی ملکی (OWNED)</option>
                                <option value="PHYSICAL_CONSIGNMENT_IN">امانی تامین‌کننده (CONSIGNMENT)</option>
                            </select>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-bold">شناسه انبار پایه (اختیاری)</label>
                            <select class="form-select" id="newWhLegacyId">
                                <option value="">— بدون اتصال —</option>
                                <?php foreach ($legacyWarehouses as $lw): ?>
                                    <option value="<?= (int) $lw['id'] ?>"><?= htmlspecialchars($lw['id'] . ' - ' . $lw['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
                    <button type="submit" class="btn btn-success fw-bold">ایجاد انبار جدید</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
(function () {
    const apiBase = <?php echo json_encode(API_BASE_URL); ?>;
    const apiKey = <?php echo json_encode(UI_API_KEY); ?>;
    const currentUserId = <?php echo $current_user_id > 0 ? $current_user_id : 'null'; ?>;
    const currentUsername = <?php echo json_encode($current_username); ?>;
    const sandboxMode = <?php echo $is_sandbox_mode ? 'true' : 'false'; ?>;

    let warehousesState = [];
    let pendingConfirmAction = null;

    function esc(v) {
        return String(v ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }
    function fmtNum(v) {
        return Number(v || 0).toLocaleString('fa-IR');
    }

    function showToast(msg, type = 'success') {
        const container = document.getElementById('whToastContainer');
        const bg = type === 'danger' ? 'text-bg-danger' : (type === 'warning' ? 'text-bg-warning' : 'text-bg-success');
        const el = document.createElement('div');
        el.className = `toast align-items-center ${bg} border-0`;
        el.setAttribute('role', 'alert');
        el.innerHTML = `<div class="d-flex"><div class="toast-body fw-bold">${esc(msg)}</div><button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button></div>`;
        container.appendChild(el);
        const t = new bootstrap.Toast(el, { delay: 4200 });
        t.show();
        el.addEventListener('hidden.bs.toast', () => el.remove());
    }

    function openConfirm(title, bodyHtml, btnText, onConfirm, btnClass = 'btn-danger') {
        document.getElementById('whConfirmTitle').textContent = title;
        document.getElementById('whConfirmBody').innerHTML = bodyHtml;
        const submitBtn = document.getElementById('whConfirmSubmit');
        submitBtn.textContent = btnText;
        submitBtn.className = `btn fw-bold ${btnClass}`;
        pendingConfirmAction = onConfirm;
        bootstrap.Modal.getOrCreateInstance(document.getElementById('whConfirmModal')).show();
    }

    document.getElementById('whConfirmSubmit').addEventListener('click', async () => {
        if (typeof pendingConfirmAction === 'function') {
            const fn = pendingConfirmAction;
            pendingConfirmAction = null;
            bootstrap.Modal.getOrCreateInstance(document.getElementById('whConfirmModal')).hide();
            await fn();
        }
    });

    async function apiCall(path, method = 'GET', body = null) {
        const headers = { 'X-API-KEY': apiKey };
        if (sandboxMode) headers['X-OMS-SANDBOX'] = '1';
        if (currentUserId) headers['X-USER-ID'] = String(currentUserId);
        if (currentUsername) headers['X-USERNAME'] = currentUsername;
        const opts = { method, headers };
        if (body !== null) {
            headers['Content-Type'] = 'application/json';
            opts.body = JSON.stringify(body);
        }
        const res = await fetch(`${apiBase}/oms/${path}`, opts);
        const data = await res.json();
        if (!res.ok || data.success === false) {
            throw new Error(data.message || `HTTP ${res.status}`);
        }
        return data;
    }

    function renderWarehousesTable() {
        const tbody = document.getElementById('omsWarehousesBody');
        if (!warehousesState.length) {
            tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-4">انباری یافت نشد.</td></tr>';
            return;
        }
        tbody.innerHTML = warehousesState.map((w, idx) => {
            const isOut = Number(w.is_out_of_orbit) === 1;
            const typeLabel = w.location_type === 'PHYSICAL_CONSIGNMENT_IN' ? '<span class="badge bg-info text-dark">امانی</span>' : '<span class="badge bg-secondary">ملکی</span>';
            return `
                <tr class="${isOut ? 'oms-wh-row-out' : ''}">
                    <td>
                        <span class="badge bg-dark oms-priority-badge">${fmtNum(idx + 1)}</span>
                        <div class="small text-muted mt-1">عدد: <code>${esc(w.allocation_priority)}</code></div>
                    </td>
                    <td>
                        <div class="fw-bold">${esc(w.name || w.code)}</div>
                        <div class="small text-muted"><code>${esc(w.code)}</code></div>
                    </td>
                    <td>${typeLabel}</td>
                    <td>
                        <strong>${fmtNum(w.total_on_hand || 0)}</strong> جفت
                        <div class="small text-muted">${fmtNum(w.sku_count || 0)} SKU</div>
                    </td>
                    <td>
                        <div class="form-check form-switch">
                            <input class="form-check-input toggle-orbit-chk" type="checkbox" id="orb_${w.id}" data-id="${w.id}" ${isOut ? '' : 'checked'}>
                            <label class="form-check-label small fw-bold ${isOut ? 'text-danger' : 'text-success'}" for="orb_${w.id}">
                                ${isOut ? 'خارج از مدار (موقتاً بسته)' : 'در مدار (فعال)'}
                            </label>
                        </div>
                    </td>
                    <td>
                        <div class="btn-group btn-group-sm">
                            <button type="button" class="btn btn-outline-secondary btn-move-up" data-idx="${idx}" ${idx === 0 ? 'disabled' : ''} title="افزایش اولویت"><i class="bi bi-arrow-up"></i></button>
                            <button type="button" class="btn btn-outline-secondary btn-move-down" data-idx="${idx}" ${idx === warehousesState.length - 1 ? 'disabled' : ''} title="کاهش اولویت"><i class="bi bi-arrow-down"></i></button>
                        </div>
                    </td>
                </tr>
            `;
        }).join('');
    }

    async function loadWarehouses() {
        const res = await apiCall('warehouses_ops.php?action=list');
        const rawList = res.data?.warehouses || res.warehouses || [];
        warehousesState = rawList.filter(w => ['PHYSICAL_OWN', 'PHYSICAL_CONSIGNMENT_IN'].includes(w.location_type) && Number(w.is_sellable_online) === 1);
        renderWarehousesTable();
    }

    async function loadHubSettings() {
        const res = await apiCall('warehouses_ops.php?action=settings');
        const s = res.data?.settings || res.settings || {};
        document.getElementById('cfgReqMobManual').checked = !!s.require_mobile_manual_order;
        document.getElementById('cfgReqNbManual').checked = !!s.require_neighborhood_manual_order;
        document.getElementById('cfgReqMobPop').checked = !!s.require_mobile_express_pop;
        document.getElementById('cfgReqNbPop').checked = !!s.require_neighborhood_express_pop;
        document.getElementById('cfgUnitPrintMode').value = s.unit_barcode_print_mode || 'BIXOLON';
    }

    document.getElementById('omsWarehousesBody').addEventListener('click', (e) => {
        const upBtn = e.target.closest('.btn-move-up');
        if (upBtn) {
            const idx = Number(upBtn.dataset.idx);
            if (idx > 0) {
                [warehousesState[idx - 1], warehousesState[idx]] = [warehousesState[idx], warehousesState[idx - 1]];
                warehousesState.forEach((w, i) => { w.allocation_priority = (i + 1) * 10; });
                renderWarehousesTable();
            }
            return;
        }
        const downBtn = e.target.closest('.btn-move-down');
        if (downBtn) {
            const idx = Number(downBtn.dataset.idx);
            if (idx < warehousesState.length - 1) {
                [warehousesState[idx + 1], warehousesState[idx]] = [warehousesState[idx], warehousesState[idx + 1]];
                warehousesState.forEach((w, i) => { w.allocation_priority = (i + 1) * 10; });
                renderWarehousesTable();
            }
        }
    });

    document.getElementById('omsWarehousesBody').addEventListener('change', (e) => {
        const chk = e.target.closest('.toggle-orbit-chk');
        if (!chk) return;
        const id = Number(chk.dataset.id);
        const wh = warehousesState.find(w => Number(w.id) === id);
        if (!wh) return;
        const nextInOrbit = chk.checked;
        // Revert checkbox until confirmed
        chk.checked = !nextInOrbit;
        const targetOut = nextInOrbit ? 0 : 1;

        const impactHtml = targetOut === 1
            ? `<p class="mb-2">آیا مطمئن هستید انبار <strong>«${esc(wh.name || wh.code)}»</strong> به حالت <span class="text-danger fw-bold">خارج از مدار (موقتاً بسته)</span> برود؟</p>
               <ul class="small text-muted mb-0">
                 <li>موجودی فیزیکی ثبت‌شده در دیتابیس (<strong>${fmtNum(wh.total_on_hand || 0)}</strong> جفت) کاملاً دست‌نخورده باقی می‌ماند.</li>
                 <li>موجودی قابل فروش سایت و اسنپ (ATP) برای کالاهای این انبار کاهش می‌یابد و صف همگام‌سازی فوری ارسال می‌شود.</li>
                 <li>این انبار در تخصیص خودکار و ایستگاه‌ها موقتاً نادیده گرفته می‌شود تا زمانی که دوباره در مدار قرار گیرد.</li>
               </ul>`
            : `<p class="mb-2">آیا انبار <strong>«${esc(wh.name || wh.code)}»</strong> دوباره <span class="text-success fw-bold">در مدار (فعال)</span> قرار گیرد؟</p>
               <p class="small text-muted mb-0">موجودی فیزیکی انبار مجدداً وارد چرخه ATP و اولویت تخصیص می‌شود و صف همگام‌سازی اسنپ و ووکامرس ثبت می‌گردد.</p>`;

        openConfirm(
            targetOut === 1 ? 'خارج کردن انبار از مدار' : 'بازگرداندن انبار به مدار',
            impactHtml,
            targetOut === 1 ? 'تایید و خارج کردن از مدار' : 'بازگشت به مدار',
            async () => {
                try {
                    const res = await apiCall('warehouses', 'POST', {
                        action: 'toggle_orbit',
                        location_id: id,
                        is_out_of_orbit: targetOut
                    });
                    const queued = res.data?.queued_sku_count ?? res.queued_sku_count ?? 0;
                    showToast(`وضعیت «${wh.name || wh.code}» تغییر یافت (${fmtNum(queued)} SKU در صف همگام‌سازی قرار گرفت).`);
                    await loadWarehouses();
                } catch (err) {
                    showToast(err.message, 'danger');
                }
            },
            targetOut === 1 ? 'btn-danger' : 'btn-success'
        );
    });

    document.getElementById('btnSavePriorities').addEventListener('click', async () => {
        try {
            const payload = warehousesState.map((w, idx) => ({
                id: Number(w.id),
                allocation_priority: (idx + 1) * 10
            }));
            await apiCall('warehouses', 'POST', {
                action: 'update_priorities',
                priorities: payload
            });
            showToast('ترتیب اولویت تخصیص انبارها با موفقیت ذخیره شد.');
            await loadWarehouses();
        } catch (err) {
            showToast(err.message, 'danger');
        }
    });

    document.getElementById('btnOpenNewOmsWhModal').addEventListener('click', () => {
        document.getElementById('newOmsWhForm').reset();
        document.getElementById('newWhPriority').value = (warehousesState.length + 1) * 10;
        bootstrap.Modal.getOrCreateInstance(document.getElementById('newOmsWhModal')).show();
    });

    document.getElementById('newOmsWhForm').addEventListener('submit', async (e) => {
        e.preventDefault();
        try {
            const legVal = document.getElementById('newWhLegacyId').value;
            await apiCall('warehouses', 'POST', {
                action: 'create',
                name: document.getElementById('newWhName').value.trim(),
                code: document.getElementById('newWhCode').value.trim().toUpperCase(),
                allocation_priority: Number(document.getElementById('newWhPriority').value || 50),
                location_type: document.getElementById('newWhType').value,
                legacy_warehouse_id: legVal ? Number(legVal) : null
            });
            bootstrap.Modal.getOrCreateInstance(document.getElementById('newOmsWhModal')).hide();
            showToast('انبار جدید با موفقیت ایجاد شد.');
            await loadWarehouses();
        } catch (err) {
            showToast(err.message, 'danger');
        }
    });

    document.getElementById('hubSettingsForm').addEventListener('submit', async (e) => {
        e.preventDefault();
        try {
            await apiCall('warehouses_ops.php?action=save_settings', 'POST', {
                action: 'save_settings',
                require_mobile_manual_order: document.getElementById('cfgReqMobManual').checked,
                require_neighborhood_manual_order: document.getElementById('cfgReqNbManual').checked,
                require_mobile_express_pop: document.getElementById('cfgReqMobPop').checked,
                require_neighborhood_express_pop: document.getElementById('cfgReqNbPop').checked,
                unit_barcode_print_mode: document.getElementById('cfgUnitPrintMode').value
            });
            showToast('تنظیمات فیلدهای اجباری و چاپ برچسب ذخیره شد.');
        } catch (err) {
            showToast(err.message, 'danger');
        }
    });

    document.querySelectorAll('.btn-legacy-del').forEach(btn => {
        btn.addEventListener('click', () => {
            const form = btn.closest('form');
            openConfirm(
                'حذف انبار پایه',
                `<p>آیا از حذف انبار پایه <strong>«${esc(btn.dataset.name)}»</strong> مطمئن هستید؟</p>`,
                'بله، حذف شود',
                async () => form.submit(),
                'btn-danger'
            );
        });
    });

    Promise.all([loadWarehouses(), loadHubSettings()]).catch(err => {
        showToast(err.message, 'danger');
    });
})();
</script>

<?php require_once 'includes/footer.php'; ?>
