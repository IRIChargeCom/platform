/**
 * Contextual Gear-Icon (⚙️) RBAC Component (Visible ONLY to Super Admin `admin`).
 *
 * Scans [data-rbac-section] elements, injects subtle ⚙️ buttons, and opens a
 * compact Persian modal scoped ONLY to that section's permissions, field masks,
 * and warehouse scope across all non-admin roles.
 */
(function () {
    const authCtx = window.PACHIN_AUTH_CONTEXT || {};
    if (!authCtx.isTrueSuperAdmin) {
        return;
    }

    const SECTION_DEFS = {
        oms_hub_header: {
            title: 'تنظیمات دسترسی مرکز عملیات آنلاین (Hub)',
            permissions: [
                { key: 'oms_hub', label: 'دسترسی به مرکز عملیات (Hub)' },
            ],
            fields: [
                { key: 'show_prices', label: 'نمایش قیمت‌ها و مبالغ مالی' },
                { key: 'show_sales_source', label: 'نمایش کانال و منبع فروش (اسنپ/سایت/باسلام)' },
                { key: 'show_customer_phone', label: 'نمایش شماره موبایل مشتری' },
            ],
            showWarehouseScope: true,
        },
        oms_station_1: {
            title: 'ایستگاه ۱: تحویل Normal + چاپ BIXOLON',
            permissions: [
                { key: 'oms_station_1', label: 'مشاهده و عملیات ایستگاه ۱ (Normal)' },
            ],
            fields: [
                { key: 'show_sales_source', label: 'نمایش کانال و پنل فروشنده' },
                { key: 'allow_manual_warehouse_override', label: 'اجازه تغییر دستی انبار' },
            ],
            showWarehouseScope: true,
        },
        oms_station_2: {
            title: 'ایستگاه ۲: صف بسته‌بندی Express / FBM / SBS',
            permissions: [
                { key: 'oms_station_2', label: 'مشاهده تب ایستگاه ۲' },
                { key: 'oms_station_2_express_pop', label: 'اسکن بسته‌بندی و تحویل پیک (POP)' },
                { key: 'oms_station_2_manual_order', label: 'ثبت سفارش دستی / حضوری / چندکاناله' },
                { key: 'oms_station_2_print', label: 'چاپ برچسب و فیش سبد' },
            ],
            fields: [
                { key: 'show_prices', label: 'نمایش قیمت‌ها و مبالغ مالی' },
                { key: 'show_sales_source', label: 'نمایش کانال و منبع فروش (اسنپ/سایت/باسلام)' },
                { key: 'show_customer_phone', label: 'نمایش شماره موبایل مشتری' },
                { key: 'allow_manual_warehouse_override', label: 'اجازه تغییر دستی انبار' },
                { key: 'allow_free_substitution', label: 'اجازه جایگزینی آزاد کالا' },
                { key: 'allow_without_barcode', label: 'اجازه ثبت بدون بارکد' },
            ],
            showWarehouseScope: true,
        },
        oms_station_2_express_pop: {
            title: 'ایستگاه ۲: اسکن بسته‌بندی و تحویل پیک (POP)',
            permissions: [
                { key: 'oms_station_2_express_pop', label: 'اسکن و تایید تحویل پیک (POP)' },
                { key: 'oms_station_2_print', label: 'چاپ برچسب تکی و فیش سبد' },
            ],
            fields: [
                { key: 'show_sales_source', label: 'نمایش کانال و منبع فروش (اسنپ/سایت/باسلام)' },
                { key: 'show_customer_phone', label: 'نمایش شماره موبایل مشتری' },
                { key: 'allow_manual_warehouse_override', label: 'اجازه تغییر دستی انبار' },
                { key: 'allow_free_substitution', label: 'اجازه جایگزینی آزاد کالا' },
                { key: 'allow_without_barcode', label: 'اجازه ثبت بدون بارکد' },
            ],
            showWarehouseScope: true,
        },
        oms_station_2_manual_order: {
            title: 'ایستگاه ۲: ثبت سفارش دستی / حضوری / چندکاناله',
            permissions: [
                { key: 'oms_station_2_manual_order', label: 'ثبت سفارش دستی / حضوری پاچین' },
            ],
            fields: [
                { key: 'show_prices', label: 'نمایش و ویرایش قیمت در سفارش دستی' },
                { key: 'show_sales_source', label: 'نمایش لیست کانال‌های فروش (اسنپ/سایت/باسلام)' },
                { key: 'show_customer_phone', label: 'نمایش شماره موبایل مشتری' },
                { key: 'allow_manual_warehouse_override', label: 'اجازه تغییر دستی انبار مبدا' },
            ],
            showWarehouseScope: true,
        },
        oms_station_2_print: {
            title: 'تنظیمات چاپ برچسب و فیلدهای ایستگاه‌ها',
            permissions: [
                { key: 'oms_station_2_print', label: 'چاپ برچسب تکی سبد و فیش ۵۷mm' },
                { key: 'warehouse_management', label: 'تغییر تنظیمات سراسری چاپ و فیلدهای اجباری' },
            ],
            fields: [],
            showWarehouseScope: false,
        },
        oms_station_3: {
            title: 'ایستگاه ۳: دریافت مرجوعی فیزیکی',
            permissions: [
                { key: 'oms_station_3', label: 'مشاهده و عملیات ایستگاه ۳ (مرجوعی)' },
            ],
            fields: [
                { key: 'show_prices', label: 'نمایش مبالغ مالی در مرجوعی' },
                { key: 'show_sales_source', label: 'نمایش کانال و منبع فروش' },
                { key: 'show_customer_phone', label: 'نمایش شماره موبایل مشتری' },
            ],
            showWarehouseScope: true,
        },
        oms_station_4: {
            title: 'ایستگاه ۴: تطبیق FBS و پرونده‌های خسارت',
            permissions: [
                { key: 'oms_station_4', label: 'دسترسی به ایستگاه ۴ (FBS و خسارت)' },
            ],
            fields: [
                { key: 'show_prices', label: 'نمایش مبالغ خسارت' },
            ],
            showWarehouseScope: false,
        },
        warehouse_priority_orbit: {
            title: 'انبارها: اولویت تخصیص و وضعیت «خارج از مدار»',
            permissions: [
                { key: 'warehouse_management', label: 'مدیریت انبارها و اولویت تخصیص' },
                { key: 'warehouse_out_of_orbit', label: 'تغییر وضعیت «خارج از مدار» انبارها' },
            ],
            fields: [],
            showWarehouseScope: true,
        },
        warehouse_settings: {
            title: 'انبارها: تنظیمات فیلدهای اجباری و چاپ برچسب',
            permissions: [
                { key: 'warehouse_management', label: 'ذخیره تنظیمات فیلدهای اجباری و چاپ' },
            ],
            fields: [],
            showWarehouseScope: false,
        },
        warehouse_transfers: {
            title: 'انتقال فیزیکی کالا بین انبارها',
            permissions: [
                { key: 'warehouse_transfers', label: 'دسترسی به ثبت و تاریخچه انتقال بین انبارها' },
            ],
            fields: [],
            showWarehouseScope: true,
        },
        berelian_daily_sync: {
            title: 'برلیان: ارسال تجمیعی روزانه',
            permissions: [
                { key: 'berelian_settlement', label: 'دسترسی به پل حسابداری و ارسال تجمیعی برلیان' },
            ],
            fields: [
                { key: 'show_prices', label: 'نمایش قیمت‌های خرید و جمع سند' },
            ],
            showWarehouseScope: false,
        },
        berelian_edit_alerts: {
            title: 'برلیان: هشدارهای ویرایش و Echo Guard',
            permissions: [
                { key: 'berelian_settlement', label: 'مشاهده و تعیین تکلیف هشدارهای ویرایش برلیان' },
            ],
            fields: [],
            showWarehouseScope: false,
        },
        pezhvak_ledger: {
            title: 'دفتر معین امانی پژواک و تسویه حساب',
            permissions: [
                { key: 'pezhvak_ledger', label: 'دسترسی به دفتر معین پژواک و ثبت پرداخت/تسویه' },
            ],
            fields: [
                { key: 'show_prices', label: 'نمایش مبالغ بدهکار/بستانکار و کارمزد' },
            ],
            showWarehouseScope: true,
        },
        berelian_channels: {
            title: 'برلیان: مدیریت کانال‌های فروش پویا',
            permissions: [
                { key: 'berelian_settlement', label: 'تعریف و ویرایش کانال‌های فروش' },
            ],
            fields: [],
            showWarehouseScope: false,
        },
        berelian_settings: {
            title: 'برلیان: تنظیمات کد حسابداری و مالیات',
            permissions: [
                { key: 'berelian_settlement', label: 'تغییر تنظیمات برلیان (Tcode و مالیات)' },
            ],
            fields: [],
            showWarehouseScope: false,
        },
        module_crm: {
            title: 'ماژول باشگاه مشتریان (CRM)',
            permissions: [
                { key: 'crm', label: 'دسترسی به باشگاه مشتریان (crm.php)' },
            ],
            fields: [
                { key: 'show_customer_phone', label: 'نمایش شماره موبایل مشتریان' },
                { key: 'show_sales_source', label: 'نمایش منبع سفارش مشتریان' },
            ],
            showWarehouseScope: false,
        },
        module_orders: {
            title: 'ماژول مدیریت سفارشات',
            permissions: [
                { key: 'orders_manage', label: 'دسترسی به صفحه سفارشات (orders.php)' },
            ],
            fields: [
                { key: 'show_prices', label: 'نمایش قیمت و جمع سفارشات' },
                { key: 'show_sales_source', label: 'نمایش منبع فروش' },
            ],
            showWarehouseScope: false,
        },
        module_products: {
            title: 'ماژول جستجو و مدیریت محصولات',
            permissions: [
                { key: 'product_search', label: 'جستجوی محصولات (products.php)' },
                { key: 'product_create', label: 'ایجاد محصول جدید' },
                { key: 'product_edit', label: 'ویرایش مشخصات محصول' },
                { key: 'stock_adjust', label: 'کارتابل موجودی منفی و اصلاح موجودی' },
            ],
            fields: [
                { key: 'show_prices', label: 'نمایش قیمت‌های خرید و فروش' },
            ],
            showWarehouseScope: true,
        },
        module_users_roles: {
            title: 'ماژول مدیریت کاربران و نقش‌ها',
            permissions: [
                { key: 'users_roles', label: 'مدیریت کاربران و گروه‌های کاربری' },
            ],
            fields: [],
            showWarehouseScope: false,
        },
    };

    function esc(v) {
        return String(v ?? '').replace(/[&<>"']/g, (ch) => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;',
        }[ch]));
    }

    function showGearToast(msg, type = 'success') {
        if (typeof window.showToast === 'function') {
            window.showToast(msg, type === 'danger' ? 'error' : 'success');
            return;
        }
        let wrap = document.getElementById('rbacGearToastWrap');
        if (!wrap) {
            wrap = document.createElement('div');
            wrap.id = 'rbacGearToastWrap';
            wrap.className = 'toast-container position-fixed bottom-0 start-0 p-3';
            wrap.style.zIndex = '11050';
            document.body.appendChild(wrap);
        }
        const el = document.createElement('div');
        el.className = `toast align-items-center ${type === 'danger' ? 'text-bg-danger' : 'text-bg-success'} border-0`;
        el.innerHTML = `<div class="d-flex"><div class="toast-body fw-bold">${esc(msg)}</div><button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button></div>`;
        wrap.appendChild(el);
        const t = new bootstrap.Toast(el, { delay: 4000 });
        t.show();
        el.addEventListener('hidden.bs.toast', () => el.remove());
    }

    function getApiHeaders() {
        const headers = { 'Content-Type': 'application/json' };
        const key = (window.OPS_HUB_CONFIG && window.OPS_HUB_CONFIG.apiKey)
            || (typeof API_KEY !== 'undefined' ? API_KEY : '')
            || authCtx.apiKey
            || '';
        if (key) headers['X-Api-Key'] = key;
        if (authCtx.sessionToken) headers['X-User-Session-Token'] = authCtx.sessionToken;
        return headers;
    }

    function ensureModalDom() {
        let modalEl = document.getElementById('rbacGearModal');
        if (modalEl) return modalEl;

        modalEl = document.createElement('div');
        modalEl.className = 'modal fade';
        modalEl.id = 'rbacGearModal';
        modalEl.tabIndex = -1;
        modalEl.innerHTML = `
            <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
                <div class="modal-content" dir="rtl">
                    <div class="modal-header bg-dark text-white">
                        <h5 class="modal-title fw-bold d-flex align-items-center gap-2" id="rbacGearModalTitle">
                            <i class="bi bi-gear-fill text-warning"></i>
                            <span>تنظیم دسترسی گروهی</span>
                        </h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body" id="rbacGearModalBody">
                        <div class="text-center py-4 text-muted">در حال بارگذاری...</div>
                    </div>
                    <div class="modal-footer justify-content-between">
                        <a href="roles.php" class="btn btn-sm btn-outline-secondary">مدیریت کامل نقش‌ها و سیاست شبکه</a>
                        <div class="d-flex gap-2">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">بستن</button>
                            <button type="button" class="btn btn-primary fw-bold" id="rbacGearSaveBtn">
                                <i class="bi bi-check2-circle me-1"></i> ذخیره و اعمال فوری
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        `;
        document.body.appendChild(modalEl);
        return modalEl;
    }

    let activeSectionKey = null;
    let cachedRoles = [];
    let cachedWarehouses = [];

    async function openGearModal(sectionKey) {
        const def = SECTION_DEFS[sectionKey];
        if (!def) return;
        activeSectionKey = sectionKey;

        const modalEl = ensureModalDom();
        document.getElementById('rbacGearModalTitle').innerHTML =
            `<i class="bi bi-gear-fill text-warning"></i><span>${esc(def.title)}</span>`;
        const bodyEl = document.getElementById('rbacGearModalBody');
        bodyEl.innerHTML = '<div class="text-center py-4 text-muted"><span class="spinner-border spinner-border-sm me-2"></span>در حال دریافت دسترسی‌های گروه‌های کاربری...</div>';

        const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
        modal.show();

        try {
            const res = await fetch(`${authCtx.apiBaseUrl}/rbac_policies.php?action=list&section=${encodeURIComponent(sectionKey)}`, {
                headers: getApiHeaders(),
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                throw new Error(data.message || 'خطا در دریافت تنظیمات دسترسی');
            }
            cachedRoles = (data.roles || []).filter((r) => r.slug !== 'admin');
            cachedWarehouses = data.warehouses || [];
            renderModalContent(def, bodyEl);
        } catch (err) {
            bodyEl.innerHTML = `<div class="alert alert-danger">${esc(err.message || 'خطای ارتباط با سرور')}</div>`;
        }
    }

    function renderModalContent(def, bodyEl) {
        if (cachedRoles.length === 0) {
            bodyEl.innerHTML = '<div class="alert alert-warning">هیچ گروه کاربری غیر از مدیر کل تعریف نشده است.</div>';
            return;
        }

        const html = cachedRoles.map((role) => {
            const permsArr = Array.isArray(role.permissions) ? role.permissions : [];
            const fieldPerms = role.field_permissions || {};
            const allowedLocs = Array.isArray(role.allowed_location_codes) ? role.allowed_location_codes : null;

            const permSwitches = (def.permissions || []).map((p) => {
                const checked = permsArr.includes(p.key) ? 'checked' : '';
                const cid = `rg_p_${role.id}_${p.key}`;
                return `
                    <div class="form-check form-switch mb-1">
                        <input class="form-check-input rg-perm-chk" type="checkbox" id="${cid}" data-role-id="${role.id}" data-perm-key="${esc(p.key)}" ${checked}>
                        <label class="form-check-label small fw-bold" for="${cid}">${esc(p.label)}</label>
                    </div>
                `;
            }).join('');

            const fieldSwitches = (def.fields || []).map((f) => {
                const checked = fieldPerms[f.key] !== false ? 'checked' : '';
                const cid = `rg_f_${role.id}_${f.key}`;
                return `
                    <div class="form-check form-switch mb-1">
                        <input class="form-check-input rg-field-chk" type="checkbox" id="${cid}" data-role-id="${role.id}" data-field-key="${esc(f.key)}" ${checked}>
                        <label class="form-check-label small" for="${cid}">${esc(f.label)}</label>
                    </div>
                `;
            }).join('');

            let whHtml = '';
            if (def.showWarehouseScope && cachedWarehouses.length > 0) {
                const allChecked = (allowedLocs === null);
                const whBoxes = cachedWarehouses.map((w) => {
                    const isChk = allChecked || (Array.isArray(allowedLocs) && allowedLocs.includes(String(w.code).toUpperCase()));
                    const wid = `rg_w_${role.id}_${w.code}`;
                    return `
                        <div class="form-check form-check-inline">
                            <input class="form-check-input rg-wh-chk" type="checkbox" id="${wid}" data-role-id="${role.id}" value="${esc(w.code)}" ${isChk ? 'checked' : ''} ${allChecked ? 'disabled' : ''}>
                            <label class="form-check-label small" for="${wid}">${esc(w.name || w.code)} (${esc(w.code)})</label>
                        </div>
                    `;
                }).join('');

                whHtml = `
                    <div class="border-top pt-2 mt-2">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <span class="small fw-bold text-secondary">محدوده انبار مجاز:</span>
                            <div class="form-check form-switch mb-0">
                                <input class="form-check-input rg-wh-all" type="checkbox" id="rg_wh_all_${role.id}" data-role-id="${role.id}" ${allChecked ? 'checked' : ''}>
                                <label class="form-check-label small" for="rg_wh_all_${role.id}">همه انبارها</label>
                            </div>
                        </div>
                        <div class="rg-wh-list" data-role-id="${role.id}">${whBoxes}</div>
                    </div>
                `;
            }

            return `
                <div class="card border mb-3 shadow-sm">
                    <div class="card-header bg-light py-2 d-flex justify-content-between align-items-center">
                        <div>
                            <span class="fw-bold text-dark">${esc(role.name)}</span>
                            <code class="small text-muted ms-2">${esc(role.slug)}</code>
                        </div>
                        <span class="badge ${role.access_policy === 'SHOP_NETWORK_ONLY' ? 'bg-warning text-dark' : 'bg-info-subtle text-dark'} small">
                            ${role.access_policy === 'SHOP_NETWORK_ONLY' ? 'فقط شبکه فروشگاه' : (role.access_policy === 'TRUSTED_DEVICE' ? 'دستگاه تاییدشده' : 'آنلاین')}
                        </span>
                    </div>
                    <div class="card-body py-2">
                        ${permSwitches ? `<div class="mb-2">${permSwitches}</div>` : ''}
                        ${fieldSwitches ? `<div class="border-top pt-2">${fieldSwitches}</div>` : ''}
                        ${whHtml}
                    </div>
                </div>
            `;
        }).join('');

        bodyEl.innerHTML = html;

        bodyEl.querySelectorAll('.rg-wh-all').forEach((chk) => {
            chk.addEventListener('change', () => {
                const rid = chk.dataset.roleId;
                const box = bodyEl.querySelector(`.rg-wh-list[data-role-id="${rid}"]`);
                if (!box) return;
                box.querySelectorAll('.rg-wh-chk').forEach((wc) => {
                    wc.disabled = chk.checked;
                    if (chk.checked) wc.checked = true;
                });
            });
        });

        const saveBtn = document.getElementById('rbacGearSaveBtn');
        saveBtn.onclick = saveModalChanges;
    }

    async function saveModalChanges() {
        const def = SECTION_DEFS[activeSectionKey];
        if (!def) return;
        const bodyEl = document.getElementById('rbacGearModalBody');
        const saveBtn = document.getElementById('rbacGearSaveBtn');
        saveBtn.disabled = true;

        try {
            const updates = cachedRoles.map((role) => {
                const permPatch = {};
                bodyEl.querySelectorAll(`.rg-perm-chk[data-role-id="${role.id}"]`).forEach((el) => {
                    permPatch[el.dataset.permKey] = el.checked;
                });
                const fieldPatch = {};
                bodyEl.querySelectorAll(`.rg-field-chk[data-role-id="${role.id}"]`).forEach((el) => {
                    fieldPatch[el.dataset.fieldKey] = el.checked;
                });
                const item = {
                    role_id: role.id,
                    permissions_patch: permPatch,
                    field_permissions_patch: fieldPatch,
                };
                if (def.showWarehouseScope) {
                    const allChk = bodyEl.querySelector(`.rg-wh-all[data-role-id="${role.id}"]`);
                    if (allChk && allChk.checked) {
                        item.allowed_location_codes = null;
                    } else {
                        const sel = [];
                        bodyEl.querySelectorAll(`.rg-wh-chk[data-role-id="${role.id}"]:checked`).forEach((wc) => {
                            sel.push(wc.value);
                        });
                        item.allowed_location_codes = sel;
                    }
                }
                return item;
            });

            const res = await fetch(`${authCtx.apiBaseUrl}/rbac_policies.php?action=save_section_policies`, {
                method: 'POST',
                headers: getApiHeaders(),
                body: JSON.stringify({ section: activeSectionKey, updates }),
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                throw new Error(data.message || 'خطا در ذخیره تنظیمات');
            }

            bootstrap.Modal.getInstance(document.getElementById('rbacGearModal'))?.hide();
            showGearToast(data.message || 'تنظیمات با موفقیت ذخیره شد.');
            if (authCtx.isPreviewMode) {
                setTimeout(() => window.location.reload(), 650);
            }
        } catch (err) {
            showGearToast(err.message || 'خطا در ذخیره تنظیمات', 'danger');
        } finally {
            saveBtn.disabled = false;
        }
    }

    function attachGearButtons(root = document) {
        root.querySelectorAll('[data-rbac-section]').forEach((el) => {
            if (el.dataset.rbacGearBound === '1') return;
            const sec = el.dataset.rbacSection;
            if (!SECTION_DEFS[sec]) return;
            el.dataset.rbacGearBound = '1';

            const btn = document.createElement('span');
            btn.role = 'button';
            btn.tabIndex = 0;
            btn.className = 'rbac-gear-trigger badge bg-warning text-dark border border-dark-subtle ms-2 px-2 py-1';
            btn.style.cursor = 'pointer';
            btn.style.fontSize = '0.78rem';
            btn.title = 'تنظیم سریع دسترسی گروه‌های کاربری به این بخش (⚙️)';
            btn.innerHTML = '⚙️';
            btn.addEventListener('click', (e) => {
                e.preventDefault();
                e.stopPropagation();
                openGearModal(sec);
            });
            btn.addEventListener('keydown', (e) => {
                if (e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    e.stopPropagation();
                    openGearModal(sec);
                }
            });

            el.appendChild(btn);
        });
    }

    window.RbacGear = {
        open: openGearModal,
        attach: attachGearButtons,
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => attachGearButtons());
    } else {
        attachGearButtons();
    }
})();
