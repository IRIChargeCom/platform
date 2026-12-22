/**
 * ===================================================================
 *  quick_add_color.js - منطق فرانت‌اند افزودن سریع رنگ به محصول
 * ===================================================================
 */

(function() {
    'use strict';

    document.addEventListener('DOMContentLoaded', () => {
        const config = window.QUICK_COLOR_CONFIG || {};
        const apiBase = (config.apiBaseUrl || '').replace(/\/+$/, '');
        const apiKey = config.apiKey || '';

        // --- STATE ---
        const state = {
            currentStep: 1,
            categoryId: null,
            categoryName: '',
            brandId: null,
            brandName: '',
            modelId: null,
            modelName: '',
            parentData: null,
            selectedColors: new Map(), // id -> { id, name, hex }
            usedColorIds: new Set(),
            sizes: []
        };

        // --- DOM REFERENCES ---
        const progressBar = document.getElementById('stepperProgressBar');
        const stepNav1 = document.getElementById('step-nav-1');
        const stepNav2 = document.getElementById('step-nav-2');
        const stepCounterBadge = document.getElementById('stepCounterBadge');
        const stepHintText = document.getElementById('stepHintText');

        const stage1 = document.getElementById('stage-1');
        const stage2 = document.getElementById('stage-2');

        const brandSection = document.getElementById('brandSection');
        const brandLoading = document.getElementById('brandLoading');
        const brandContainer = document.getElementById('brandContainer');

        const modelSection = document.getElementById('modelSection');
        const modelLoading = document.getElementById('modelLoading');
        const modelContainer = document.getElementById('modelContainer');
        const modelSearchInput = document.getElementById('modelSearchInput');

        const summaryModelName = document.getElementById('summaryModelName');
        const summaryDetailsText = document.getElementById('summaryDetailsText');
        const btnBackToStage1 = document.getElementById('btnBackToStage1');

        const colorSearchInput = document.getElementById('colorSearchInput');
        const colorPaletteContainer = document.getElementById('colorPaletteContainer');
        const inputCustomSizes = document.getElementById('inputCustomSizes');

        const previewPurchasePrice = document.getElementById('previewPurchasePrice');
        const previewSellingPrice = document.getElementById('previewSellingPrice');
        const previewWarehouseName = document.getElementById('previewWarehouseName');
        const previewTagsCount = document.getElementById('previewTagsCount');
        const previewTableBody = document.getElementById('previewTableBody');
        const badgePreviewCount = document.getElementById('badgePreviewCount');
        const btnSubmitNewColors = document.getElementById('btnSubmitNewColors');

        // --- STEPPER TRANSITIONS ---
        function setStep(step) {
            state.currentStep = step;
            if (step === 1) {
                progressBar.style.width = '0%';
                stepNav1.className = 'stepper-step active';
                stepNav2.className = 'stepper-step pending';
                stepCounterBadge.innerHTML = '<i class="bi bi-layers-half me-1 text-primary"></i>مرحله ۱ از ۲: انتخاب محصول والد';
                stepHintText.textContent = 'ابتدا دسته‌بندی و سپس برند و مدل مورد نظر را انتخاب فرمایید.';
                stage1.style.display = 'block';
                stage2.style.display = 'none';
            } else if (step === 2) {
                progressBar.style.width = '100%';
                stepNav1.className = 'stepper-step completed';
                stepNav2.className = 'stepper-step active';
                stepCounterBadge.innerHTML = '<i class="bi bi-palette-fill me-1 text-success"></i>مرحله ۲ از ۲: انتخاب رنگ‌ها و تایید';
                stepHintText.textContent = 'رنگ‌های جدید مورد نظر را انتخاب و دکمه تایید نهایی را کلیک کنید.';
                stage1.style.display = 'none';
                stage2.style.display = 'block';
                window.scrollTo({ top: 0, behavior: 'smooth' });
            }
        }

        // Stepper Navigation click
        if (stepNav1) {
            stepNav1.addEventListener('click', () => setStep(1));
        }

        if (btnBackToStage1) {
            btnBackToStage1.addEventListener('click', () => setStep(1));
        }

        // --- STEP 1: LAZY SELECTION (Category -> Brand -> Model) ---

        // 1. Category Selection (2-step: Root -> optional Subcategory)
        const subcategorySection = document.getElementById('subcategorySection');
        const subcategoryContainer = document.getElementById('subcategoryContainer');
        let selectedRootCategoryId = null;
        let selectedCategoryChainIds = new Set();

        function flattenQuickChildren(children, depth = 0) {
            let out = [];
            if (!Array.isArray(children)) return out;
            children.forEach(ch => {
                const prefix = depth > 0 ? '↳ '.repeat(depth) : '';
                out.push({ id: String(ch.id), name: ch.name, label: prefix + ch.name });
                if (Array.isArray(ch.children) && ch.children.length > 0) {
                    out = out.concat(flattenQuickChildren(ch.children, depth + 1));
                }
            });
            return out;
        }

        function resetSubordinateSelections() {
            state.brandId = null;
            state.brandName = '';
            state.modelId = null;
            state.modelName = '';
            modelSection.style.display = 'none';
            modelContainer.innerHTML = '';
        }

        document.querySelectorAll('.category-pill').forEach(pill => {
            pill.addEventListener('click', () => {
                document.querySelectorAll('.category-pill').forEach(p => p.classList.remove('active'));
                pill.classList.add('active');

                const rootId = String(pill.dataset.id);
                const rootName = pill.querySelector('span').textContent.trim();
                selectedRootCategoryId = rootId;
                state.categoryId = rootId;
                state.categoryName = rootName;
                selectedCategoryChainIds = new Set([rootId]);

                resetSubordinateSelections();

                const tree = Array.isArray(window._quickCategoriesTree) ? window._quickCategoriesTree : [];
                const rootNode = tree.find(c => String(c.id) === rootId);
                const flatChildren = rootNode && Array.isArray(rootNode.children) ? flattenQuickChildren(rootNode.children) : [];

                if (subcategorySection && subcategoryContainer) {
                    subcategoryContainer.innerHTML = '';
                    if (flatChildren.length > 0) {
                        const allPill = document.createElement('div');
                        allPill.className = 'selection-pill subcat-pill active';
                        allPill.dataset.id = '';
                        allPill.innerHTML = '<span>همه زیردسته‌ها</span>';
                        allPill.onclick = () => {
                            subcategoryContainer.querySelectorAll('.subcat-pill').forEach(sp => sp.classList.remove('active'));
                            allPill.classList.add('active');
                            state.categoryId = rootId;
                            state.categoryName = rootName;
                            selectedCategoryChainIds = new Set([rootId]);
                            resetSubordinateSelections();
                            fetchBrandsForCategory(rootId);
                        };
                        subcategoryContainer.appendChild(allPill);

                        flatChildren.forEach(ch => {
                            const sp = document.createElement('div');
                            sp.className = 'selection-pill subcat-pill';
                            sp.dataset.id = ch.id;
                            sp.innerHTML = `<span>${ch.label}</span>`;
                            sp.onclick = () => {
                                subcategoryContainer.querySelectorAll('.subcat-pill').forEach(el => el.classList.remove('active'));
                                sp.classList.add('active');
                                state.categoryId = ch.id;
                                state.categoryName = `${rootName} / ${ch.name}`;
                                selectedCategoryChainIds = new Set([rootId, ch.id]);
                                resetSubordinateSelections();
                                fetchBrandsForCategory(ch.id);
                            };
                            subcategoryContainer.appendChild(sp);
                        });
                        subcategorySection.style.display = 'block';
                    } else {
                        subcategorySection.style.display = 'none';
                    }
                }

                // Fetch brands for root category
                fetchBrandsForCategory(rootId);
            });
        });

        // 2. Fetch Brands (Lazy)
        async function fetchBrandsForCategory(catId) {
            brandSection.style.display = 'block';
            brandContainer.innerHTML = '';
            brandLoading.classList.remove('d-none');

            try {
                const res = await fetch(`${apiBase}/brands.php?category_id=${catId}`, {
                    headers: { 'X-Api-Key': apiKey }
                });
                const brands = await res.json();
                brandLoading.classList.add('d-none');

                if (Array.isArray(brands) && brands.length > 0) {
                    brands.forEach(b => {
                        const pill = document.createElement('div');
                        pill.className = 'selection-pill brand-pill';
                        pill.dataset.id = b.id;
                        pill.innerHTML = `<i class="bi bi-tag text-primary"></i><span>${escapeHtml(b.name)}</span>`;
                        pill.onclick = () => {
                            document.querySelectorAll('.brand-pill').forEach(bp => bp.classList.remove('active'));
                            pill.classList.add('active');
                            state.brandId = b.id;
                            state.brandName = b.name;

                            // Reset models
                            state.modelId = null;
                            state.modelName = '';

                            // Fetch models
                            fetchModelsForBrand(b.id);
                        };
                        brandContainer.appendChild(pill);
                    });
                } else {
                    brandContainer.innerHTML = '<div class="text-muted small">برندی برای این دسته‌بندی یافت نشد.</div>';
                }
            } catch (err) {
                brandLoading.classList.add('d-none');
                brandContainer.innerHTML = '<div class="text-danger small">خطا در دریافت لیست برندها</div>';
            }
        }

        // 3. Fetch Models (Lazy + Search)
        let loadedModels = [];
        async function fetchModelsForBrand(brandId) {
            modelSection.style.display = 'block';
            modelContainer.innerHTML = '';
            modelLoading.classList.remove('d-none');

            try {
                const res = await fetch(`${apiBase}/models.php?brand_id=${brandId}`, {
                    headers: { 'X-Api-Key': apiKey }
                });
                const models = await res.json();
                modelLoading.classList.add('d-none');

                if (Array.isArray(models) && models.length > 0) {
                    loadedModels = models;
                    renderModelPills(models);
                } else {
                    loadedModels = [];
                    modelContainer.innerHTML = '<div class="text-muted small">مدلی برای این برند ثبت نشده است.</div>';
                }
            } catch (err) {
                modelLoading.classList.add('d-none');
                modelContainer.innerHTML = '<div class="text-danger small">خطا در دریافت مدل‌ها</div>';
            }
        }

        function renderModelPills(models) {
            modelContainer.innerHTML = '';
            if (models.length === 0) {
                modelContainer.innerHTML = '<div class="text-muted small">موردی با این نام یافت نشد.</div>';
                return;
            }

            models.forEach(m => {
                const pill = document.createElement('div');
                pill.className = 'selection-pill model-pill';
                pill.dataset.id = m.id;
                pill.innerHTML = `<i class="bi bi-box-seam text-primary"></i><span>${escapeHtml(m.name)}</span>`;
                pill.onclick = () => {
                    document.querySelectorAll('.model-pill').forEach(mp => mp.classList.remove('active'));
                    pill.classList.add('active');
                    state.modelId = m.id;
                    state.modelName = m.name;

                    // Load parent info and move to Stage 2
                    loadParentInfoAndProceed(m.id);
                };
                modelContainer.appendChild(pill);
            });
        }

        // Live Model Search Filter
        if (modelSearchInput) {
            modelSearchInput.addEventListener('input', (e) => {
                const query = e.target.value.trim().toLowerCase();
                const filtered = loadedModels.filter(m => (m.name || '').toLowerCase().includes(query));
                renderModelPills(filtered);
            });
        }

        // --- STEP 2: LOAD PARENT INFO & SETUP PALETTE ---
        async function loadParentInfoAndProceed(modelId) {
            showToast('در حال واکشی اطلاعات والد (قیمت، سایزها، تگ‌ها)...', 'info');

            try {
                const res = await fetch(`api_variant_parent_info.php?model_id=${encodeURIComponent(modelId)}`);
                const data = await res.json();

                if (!data.success) {
                    throw new Error(data.error || 'خطا در واکشی داده‌های والد');
                }

                state.parentData = data;
                state.usedColorIds = new Set(data.used_color_ids || []);

                // Populate Summary Banner in Stage 2
                summaryModelName.textContent = `${state.brandName} ${state.modelName}`;
                const infoItems = [];
                if (state.categoryName) infoItems.push(`دسته: ${state.categoryName}`);
                if (data.purchase_price > 0) infoItems.push(`قیمت خرید: ${formatNumber(data.purchase_price)} تومان`);
                if (data.sizes_string) infoItems.push(`سایزهای والد: ${data.sizes_string}`);
                summaryDetailsText.textContent = infoItems.join(' | ');

                // Populate Custom Sizes input
                if (inputCustomSizes) {
                    inputCustomSizes.value = data.sizes_string || (data.latest_size || '');
                }

                // Update preview side
                previewPurchasePrice.textContent = `${formatNumber(data.purchase_price || 0)} تومان`;
                previewSellingPrice.textContent = `${formatNumber(data.base_selling_price || 0)} تومان`;
                previewWarehouseName.textContent = data.default_accounting_warehouse_id ? `انبار #${data.default_accounting_warehouse_id}` : 'پیش‌فرض سیستم';
                previewTagsCount.textContent = `${(data.tag_ids || []).length} تگ متصل`;

                // Highlight used colors in color palette
                setupColorPalette();

                // Clear selection and preview
                state.selectedColors.clear();
                updateLivePreview();

                // Advance to Stage 2
                setStep(2);

            } catch (err) {
                console.error(err);
                showToast(err.message || 'خطا در ارتباط با سرور', 'danger');
            }
        }

        function setupColorPalette() {
            document.querySelectorAll('.color-card-pick').forEach(card => {
                const id = card.dataset.id;
                const statusSlot = card.querySelector('.color-status-slot');
                card.classList.remove('selected');

                if (state.usedColorIds.has(String(id))) {
                    statusSlot.innerHTML = '<span class="color-used-tag">★ قبلی</span>';
                } else {
                    statusSlot.innerHTML = '';
                }

                // Attach click listener
                card.onclick = () => {
                    const colName = card.dataset.name;
                    const colHex = card.dataset.hex;

                    if (state.selectedColors.has(id)) {
                        state.selectedColors.delete(id);
                        card.classList.remove('selected');
                    } else {
                        state.selectedColors.set(id, { id, name: colName, hex: colHex });
                        card.classList.add('selected');
                    }
                    updateLivePreview();
                };
            });

            filterQuickColorsByCategory();
        }

        function filterQuickColorsByCategory() {
            const q = colorSearchInput ? colorSearchInput.value.trim().toLowerCase() : '';
            document.querySelectorAll('.color-card-pick').forEach(card => {
                const id = String(card.dataset.id);
                const isUsed = state.usedColorIds.has(id);
                let allowedIds = [];
                try {
                    const raw = card.getAttribute('data-category-ids');
                    const parsed = raw ? JSON.parse(raw) : [];
                    if (Array.isArray(parsed)) allowedIds = parsed.map(String);
                } catch (e) {
                    allowedIds = [];
                }
                const isGlobal = allowedIds.length === 0;
                const matchesCat = selectedCategoryChainIds.size === 0 || isGlobal || isUsed || allowedIds.some(cid => selectedCategoryChainIds.has(cid));
                card.dataset.hiddenByCategory = matchesCat ? '0' : '1';
                card.classList.toggle('d-none', !matchesCat);
                const name = (card.dataset.name || '').toLowerCase();
                card.style.display = (matchesCat && name.includes(q)) ? 'flex' : 'none';
            });
        }

        // Live Color Palette Filter
        if (colorSearchInput) {
            colorSearchInput.addEventListener('input', (e) => {
                const q = e.target.value.trim().toLowerCase();
                document.querySelectorAll('.color-card-pick').forEach(c => {
                    const hiddenByCat = c.dataset.hiddenByCategory === '1';
                    const name = (c.dataset.name || '').toLowerCase();
                    c.style.display = (!hiddenByCat && name.includes(q)) ? 'flex' : 'none';
                });
            });
        }

        // Sizes input listener
        if (inputCustomSizes) {
            inputCustomSizes.addEventListener('input', () => {
                updateLivePreview();
            });
        }

        // --- LIVE PREVIEW TABLE & DUPLICATE CHECKS ---
        function updateLivePreview() {
            const rawSizes = inputCustomSizes ? inputCustomSizes.value.trim() : '';
            const sizesArr = rawSizes ? rawSizes.split(',').map(s => s.trim()).filter(Boolean) : [];
            const selectedColorsList = Array.from(state.selectedColors.values());

            previewTableBody.innerHTML = '';

            if (selectedColorsList.length === 0 || sizesArr.length === 0) {
                badgePreviewCount.textContent = '0 تنوع';
                btnSubmitNewColors.disabled = true;
                const msg = selectedColorsList.length === 0 ? 'هنوز هیچ رنگی انتخاب نشده است.' : 'لطفاً حداقل یک سایز وارد کنید.';
                previewTableBody.innerHTML = `<tr><td colspan="3" class="text-center text-muted py-4">${msg}</td></tr>`;
                return;
            }

            let totalCount = 0;
            const existingMap = (state.parentData && state.parentData.existing_combinations) || {};

            selectedColorsList.forEach(color => {
                sizesArr.forEach(size => {
                    totalCount++;
                    const fullName = `${state.brandName} ${state.modelName} ${color.name} ${size}`.trim();
                    const checkKey = `${color.id}_${size.toLowerCase()}`;
                    const isAlreadyExist = Boolean(existingMap[checkKey]);

                    const row = document.createElement('tr');
                    row.innerHTML = `
                        <td>
                            <div class="d-flex align-items-center gap-1">
                                <span class="color-swatch-box" style="width: 14px; height: 14px; background-color: ${color.hex};"></span>
                                <span>${escapeHtml(color.name)}</span>
                            </div>
                        </td>
                        <td><span class="badge bg-secondary">${escapeHtml(size)}</span></td>
                        <td>
                            <span class="fw-bold">${escapeHtml(fullName)}</span>
                            ${isAlreadyExist ? '<span class="badge bg-warning text-dark ms-1" style="font-size:0.65rem;">از قبل موجود بود</span>' : ''}
                        </td>
                    `;
                    previewTableBody.appendChild(row);
                });
            });

            badgePreviewCount.textContent = `${totalCount} تنوع جدید`;
            btnSubmitNewColors.disabled = false;
        }

        // --- SUBMISSION LOGIC ---
        if (btnSubmitNewColors) {
            btnSubmitNewColors.addEventListener('click', async () => {
                const selectedColorIds = Array.from(state.selectedColors.keys());
                const rawSizes = inputCustomSizes ? inputCustomSizes.value.trim() : '';
                const sizesArr = rawSizes ? rawSizes.split(',').map(s => s.trim()).filter(Boolean) : [];

                if (selectedColorIds.length === 0) {
                    showToast('لطفاً حداقل یک رنگ انتخاب کنید.', 'warning');
                    return;
                }
                if (sizesArr.length === 0) {
                    showToast('لطفاً حداقل یک سایز مشخص کنید.', 'warning');
                    return;
                }

                const pData = state.parentData || {};
                const originalText = btnSubmitNewColors.innerHTML;
                btnSubmitNewColors.disabled = true;
                btnSubmitNewColors.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>در حال ثبت محصولات...';

                const payload = {
                    action: 'create',
                    product_mode: 'variable',
                    is_truly_variable: 1,
                    brand_id: state.brandId,
                    model_id: state.modelId,
                    category_id: state.categoryId || pData.category_id || '',
                    color_ids: selectedColorIds,
                    sizes: sizesArr.join(','),
                    purchase_price: pData.purchase_price || 0,
                    base_selling_price: pData.base_selling_price || 0,
                    sales_type: pData.sales_type || 'RETAIL',
                    pack_size: pData.pack_size || 1,
                    gender: pData.gender || '',
                    age_group: pData.age_group || '',
                    default_accounting_warehouse_id: pData.default_accounting_warehouse_id || '',
                    secondary_accounting_warehouse_id: pData.secondary_accounting_warehouse_id || '',
                    tag_ids: pData.tag_ids || []
                };

                try {
                    const response = await fetch('variant_action_legacy.php', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-Api-Key': apiKey
                        },
                        body: JSON.stringify(payload)
                    });

                    const result = await response.json();

                    if (response.ok && result.success) {
                        showToast(result.message || 'رنگ‌های جدید با موفقیت اضافه شدند!', 'success');
                        setTimeout(() => {
                            if (result.redirect_url) {
                                window.location.href = result.redirect_url;
                            } else {
                                window.location.href = 'products.php';
                            }
                        }, 1000);
                    } else {
                        throw new Error(result.error || 'خطا در ثبت محصولات');
                    }
                } catch (err) {
                    console.error(err);
                    showToast('خطا: ' + err.message, 'danger');
                    btnSubmitNewColors.disabled = false;
                    btnSubmitNewColors.innerHTML = originalText;
                }
            });
        }

        // --- UTILS ---
        function formatNumber(num) {
            if (!num || isNaN(num)) return '0';
            return Math.round(num).toString().replace(/\B(?=(\d{3})+(?!\d))/g, "٬");
        }

        function escapeHtml(text) {
            if (!text) return '';
            return String(text)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;');
        }

        function showToast(msg, type = 'info') {
            const container = document.getElementById('toastContainer');
            if (!container) return;
            const toastId = 'toast-' + Date.now();
            const html = `
                <div id="${toastId}" class="toast align-items-center text-white bg-${type} border-0" role="alert" aria-live="assertive" aria-atomic="true">
                    <div class="d-flex">
                        <div class="toast-body">${msg}</div>
                        <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button>
                    </div>
                </div>`;
            container.insertAdjacentHTML('beforeend', html);
            const el = document.getElementById(toastId);
            if (typeof bootstrap !== 'undefined') {
                const toast = new bootstrap.Toast(el);
                toast.show();
                el.addEventListener('hidden.bs.toast', () => el.remove());
            } else {
                el.classList.add('show');
                setTimeout(() => el.remove(), 3500);
            }
        }
    });
})();
