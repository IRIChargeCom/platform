/**
 * Smart Price Updater - Core Engine & Stage 1, 2, 4 Coordinator
 */

// Shared State (Global on window)
window.currentStage = 1;
window.extractedItems = [];
window.matchingResults = null;
window.activeFilter = 'all';
window.currentBrandModels = [];

function getApiUrl() {
    return (window.SMART_PRICE_CONFIG && window.SMART_PRICE_CONFIG.API_URL) ? window.SMART_PRICE_CONFIG.API_URL : '../central_api/api/smart_price_updater.php';
}

function getApiKey() {
    return (window.SMART_PRICE_CONFIG && window.SMART_PRICE_CONFIG.API_KEY) ? window.SMART_PRICE_CONFIG.API_KEY : '';
}

function escapeHtml(text) {
    return String(text || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

function showAlert(msg, type = 'danger', scrollToTop = false) {
    const alertBox = document.getElementById('wizardAlert');
    if (!alertBox) return;
    alertBox.innerHTML = `
        <div class="alert alert-${type} alert-dismissible fade show shadow-sm" role="alert">
            ${msg}
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    `;

    // نمایش اعلان شناور (toast) که بدون اسکرول قابل مشاهده باشد
    let toastContainer = document.getElementById('floatingToastContainer');
    if (!toastContainer) {
        toastContainer = document.createElement('div');
        toastContainer.id = 'floatingToastContainer';
        toastContainer.style.cssText = 'position:fixed;top:20px;left:50%;transform:translateX(-50%);z-index:9999;max-width:600px;width:90%;pointer-events:none;';
        document.body.appendChild(toastContainer);
    }
    const toast = document.createElement('div');
    toast.className = `alert alert-${type} alert-dismissible fade show shadow-lg border-0`;
    toast.style.cssText = 'pointer-events:auto;animation:slideDown .3s ease;margin-bottom:8px;';
    toast.innerHTML = `${msg}<button type="button" class="btn-close" data-bs-dismiss="alert"></button>`;
    toastContainer.appendChild(toast);
    setTimeout(() => { toast.classList.remove('show'); setTimeout(() => toast.remove(), 300); }, 4000);

    if (scrollToTop) {
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }
}

function clearAlert() {
    const alertBox = document.getElementById('wizardAlert');
    if (alertBox) alertBox.innerHTML = '';
}

// واکشی لیست مدل‌های برند انتخابی از API جهت پر کردن دراپ‌داون‌های اتصال کد
function loadBrandModels(brandId) {
    if (!brandId) {
        window.currentBrandModels = [];
        return Promise.resolve([]);
    }
    return fetch(`${getApiUrl()}?action=get_brand_models&brand_id=${brandId}`, {
        headers: { 'X-API-KEY': getApiKey() }
    })
    .then(r => r.json())
    .then(res => {
        if (res.success) {
            window.currentBrandModels = res.models || [];
            return window.currentBrandModels;
        }
        return [];
    })
    .catch(err => {
        console.error('Error fetching brand models:', err);
        return [];
    });
}

function goToStage(stageNum) {
    window.currentStage = stageNum;
    document.querySelectorAll('.wizard-stage').forEach(el => el.classList.add('d-none'));
    const targetStage = document.getElementById(`stage-${stageNum}`);
    if (targetStage) targetStage.classList.remove('d-none');

    // ۱. به‌روزرسانی خط پیشرفت پیوسته (Horizontal Stepper Track)
    const progressBar = document.getElementById('stepperProgressBar');
    if (progressBar) {
        const percentages = { 1: 0, 2: 33.33, 3: 66.66, 4: 100 };
        progressBar.style.width = `${percentages[stageNum] || 0}%`;
    }

    // ۲. به‌روزرسانی وضعیت هر کدام از نودهای ۴ گانه استپر
    for (let i = 1; i <= 4; i++) {
        const stepNode = document.getElementById(`step-nav-${i}`);
        if (!stepNode) continue;

        stepNode.classList.remove('active', 'completed', 'pending');

        if (i === stageNum) {
            stepNode.classList.add('active');
        } else if (i < stageNum) {
            stepNode.classList.add('completed');
        } else {
            stepNode.classList.add('pending');
        }
    }

    // ۳. به‌روزرسانی نشانگر و متن راهنمای لحظه‌ای گام (مانند اسنپ‌شاپ)
    const counterBadge = document.getElementById('stepCounterBadge');
    const hintText = document.getElementById('stepHintText');

    const stageMeta = {
        1: {
            badge: '<i class="bi bi-diagram-3 me-1 text-primary"></i>مرحله ۱ از ۴: آپلود و تنظیمات اولیه قیمت',
            hint: '<i class="bi bi-info-circle me-1 text-secondary"></i>فایل PDF لیست قیمت را انتخاب نموده یا متن آن را در تب ورود دستی درج کنید.'
        },
        2: {
            badge: '<i class="bi bi-table me-1 text-primary"></i>مرحله ۲ از ۴: بررسی داده‌های استخراج‌شده',
            hint: '<i class="bi bi-info-circle me-1 text-secondary"></i>ردیف‌های استخراج‌شده از جدول کارخانه را بررسی و در صورت نیاز نام یا قیمت را اصلاح نمایید.'
        },
        3: {
            badge: '<i class="bi bi-layers-half me-1 text-primary"></i>مرحله ۳ از ۴: تطبیق هوشمند و تفکیک سایز',
            hint: '<i class="bi bi-info-circle me-1 text-secondary"></i>تطبیق اقلام با مدل‌های پاچین را بازبینی کرده و با دکمه تایید نهایی قیمت‌ها را ذخیره کنید.'
        },
        4: {
            badge: '<i class="bi bi-check2-all me-1 text-success"></i>مرحله ۴ از ۴: اعمال قیمت‌ها و گزارش نهایی',
            hint: '<i class="bi bi-info-circle me-1 text-secondary"></i>قیمت‌های جدید در سیستم ثبت شده و اقلام تغییریافته به صف ووکامرس ارسال گردیدند.'
        }
    };

    if (counterBadge && stageMeta[stageNum]) {
        counterBadge.innerHTML = stageMeta[stageNum].badge;
    }
    if (hintText && stageMeta[stageNum]) {
        hintText.innerHTML = stageMeta[stageNum].hint;
    }

    window.scrollTo({ top: 0, behavior: 'smooth' });
}

// Stage 2: Render Extracted Table
function renderStage2Table(items) {
    const tbodyExtracted = document.getElementById('tbodyExtracted');
    const badge = document.getElementById('extractedCountBadge');
    if (badge) badge.textContent = `${items.length} قلم استخراج شد`;
    if (!tbodyExtracted) return;
    tbodyExtracted.innerHTML = '';

    const unitRadio = document.querySelector('input[name="priceUnit"]:checked');
    const unitLabel = (unitRadio && unitRadio.value === 'toman') ? 'تومان' : 'ریال';

    items.forEach((item, idx) => {
        const tr = document.createElement('tr');
        const codeBadge = (item.code || item.supplier_code) 
            ? `<span class="badge bg-secondary font-monospace me-1" title="کد تأمین‌کننده">${escapeHtml(item.code || item.supplier_code)}</span>` 
            : '';
        const pageLabel = (item.page === 'ورودی متنی دستی' || item.page === 'دستی' || !item.page) ? 'دستی' : item.page;

        tr.innerHTML = `
            <td>${idx + 1}</td>
            <td>
                <div class="d-flex align-items-center">
                    ${codeBadge}
                    <input type="text" class="form-control form-control-sm item-name-input flex-grow-1" data-idx="${idx}" value="${escapeHtml(item.name || '')}">
                </div>
            </td>
            <td>
                <input type="text" class="form-control form-control-sm item-size-input" data-idx="${idx}" value="${escapeHtml(item.size_range || item.pack_info || '')}" placeholder="سایز...">
            </td>
            <td>
                <div class="input-group input-group-sm">
                    <input type="number" class="form-control form-control-sm item-price-input" data-idx="${idx}" value="${item.raw_price || 0}">
                    <span class="input-group-text small">${unitLabel}</span>
                </div>
            </td>
            <td class="text-center text-muted small">${pageLabel}</td>
            <td class="text-center">
                <button type="button" class="btn btn-sm btn-outline-danger btn-delete-row" data-idx="${idx}">
                    <i class="bi bi-trash"></i>
                </button>
            </td>
        `;
        tbodyExtracted.appendChild(tr);
    });

    // Event listeners for inline edits
    tbodyExtracted.querySelectorAll('.item-name-input').forEach(input => {
        input.addEventListener('change', e => {
            const idx = e.target.dataset.idx;
            window.extractedItems[idx].name = e.target.value.trim();
        });
    });
    tbodyExtracted.querySelectorAll('.item-price-input').forEach(input => {
        input.addEventListener('change', e => {
            const idx = e.target.dataset.idx;
            window.extractedItems[idx].raw_price = parseFloat(e.target.value) || 0;
        });
    });
    tbodyExtracted.querySelectorAll('.item-size-input').forEach(input => {
        input.addEventListener('change', e => {
            const idx = e.target.dataset.idx;
            window.extractedItems[idx].size_range = e.target.value.trim();
        });
    });
    tbodyExtracted.querySelectorAll('.btn-delete-row').forEach(btn => {
        btn.addEventListener('click', e => {
            const idx = btn.dataset.idx;
            window.extractedItems.splice(idx, 1);
            renderStage2Table(window.extractedItems);
        });
    });
}

// Initialization of Core Services
document.addEventListener('DOMContentLoaded', function() {
    const selectCategory = document.getElementById('selectCategory');
    const selectBrand = document.getElementById('selectBrand');
    const inputProfit = document.getElementById('inputProfitMargin');
    const priceFileInput = document.getElementById('priceFile');
    const selectedFileName = document.getElementById('selectedFileName');
    const rawTextInput = document.getElementById('rawTextInput');
    const dropZone = document.getElementById('dropZone');

    // 1. Load Categories and Brands
    fetch(`${getApiUrl()}?action=get_categories_and_brands`, {
        headers: { 'X-API-KEY': getApiKey() }
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            if (selectCategory) {
                selectCategory.innerHTML = '<option value="">-- همه دسته‌بندی‌ها --</option>';
                data.categories.forEach(c => {
                    selectCategory.innerHTML += `<option value="${c.id}">${escapeHtml(c.name)}</option>`;
                });
                if (data.categories.some(c => c.id == 1)) {
                    selectCategory.value = '1';
                }
            }

            if (selectBrand) {
                selectBrand.innerHTML = '<option value="">-- انتخاب برند --</option>';
                data.brands.forEach(b => {
                    selectBrand.innerHTML += `<option value="${b.id}">${escapeHtml(b.name)} ${b.code ? '(' + b.code + ')' : ''}</option>`;
                });
            }

            // ذخیره لیست کامل برندها جهت استفاده در مودال واژه‌نامه
            window.allBrandsList = data.brands || [];
            if (typeof populateWordCorrectionBrands === 'function') {
                populateWordCorrectionBrands(window.allBrandsList);
            }
        }
    })
    .catch(err => showAlert('خطا در بارگذاری لیست برندها و دسته‌بندی‌ها: ' + err.message));

    // رویداد تغییر برند: بارگذاری خودکار مدل‌های متناظر آن برند و قانون پیش‌فرض واحد قیمت و سود
    if (selectBrand) {
        selectBrand.addEventListener('change', function() {
            loadBrandModels(this.value);
            if (typeof loadBrandPricingRule === 'function') {
                const selectCat = document.getElementById('selectCategory');
                loadBrandPricingRule(this.value, selectCat ? selectCat.value : '');
            }
        });
    }

    // امکان کلیک مستقیم روی نودهای استپر برای بازگشت سریع به مراحل تکمیل‌شده قبلی
    document.querySelectorAll('.snapp-stepper .stepper-step').forEach(node => {
        node.addEventListener('click', function() {
            const stepNum = parseInt(this.dataset.step || '1');
            if (stepNum < (window.currentStage || 1)) {
                goToStage(stepNum);
            }
        });
    });

    // Drag & Drop
    if (dropZone) {
        ['dragenter', 'dragover'].forEach(evt => {
            dropZone.addEventListener(evt, e => { e.preventDefault(); dropZone.classList.add('border-primary', 'bg-white'); });
        });
        ['dragleave', 'drop'].forEach(evt => {
            dropZone.addEventListener(evt, e => { e.preventDefault(); dropZone.classList.remove('border-primary', 'bg-white'); });
        });
        dropZone.addEventListener('drop', e => {
            if (e.dataTransfer.files.length && priceFileInput) {
                priceFileInput.files = e.dataTransfer.files;
                handleFileSelect(priceFileInput.files[0]);
            }
        });
    }

    if (priceFileInput) {
        priceFileInput.addEventListener('change', e => {
            if (e.target.files.length) handleFileSelect(e.target.files[0]);
        });
    }

    function handleFileSelect(file) {
        if (selectedFileName) {
            selectedFileName.textContent = `فایل انتخاب‌شده: ${file.name} (${(file.size / 1024).toFixed(1)} KB)`;
            selectedFileName.classList.remove('d-none');
        }
    }

    // Submit Stage 1
    const uploadForm = document.getElementById('uploadForm');
    if (uploadForm) {
        uploadForm.addEventListener('submit', function(e) {
            e.preventDefault();
            clearAlert();

            const brandId = selectBrand ? selectBrand.value : '';
            if (!brandId) {
                showAlert('لطفاً برند مورد نظر را انتخاب کنید.', 'warning');
                return;
            }

            const btn = document.getElementById('btnStartParsing');
            if (btn) {
                btn.disabled = true;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>در حال استخراج اقلام از فایل...';
            }

            const formData = new FormData();
            formData.append('action', 'parse_file');
            formData.append('brand_id', brandId);
            formData.append('category_id', selectCategory ? selectCategory.value : '');

            const isTextTab = document.getElementById('tab-text-btn')?.classList.contains('active');
            const priceUnit = document.querySelector('input[name="priceUnit"]:checked')?.value || 'rial';
            formData.append('price_unit', priceUnit);

            if (isTextTab) {
                if (rawTextInput && rawTextInput.value.trim().length > 0) {
                    formData.append('raw_text', rawTextInput.value.trim());
                } else {
                    showAlert('لطفاً متن لیست قیمت را در کادر وارد نمایید.', 'warning');
                    if (btn) {
                        btn.disabled = false;
                        btn.innerHTML = '<span>تایید و مرحله بعد (استخراج جدول کالاها)</span><i class="bi bi-arrow-left ms-2"></i>';
                    }
                    return;
                }
            } else {
                if (priceFileInput && priceFileInput.files.length > 0) {
                    formData.append('file', priceFileInput.files[0]);
                } else {
                    showAlert('لطفاً فایل لیست قیمت (PDF یا CSV) را انتخاب کنید.', 'warning');
                    if (btn) {
                        btn.disabled = false;
                        btn.innerHTML = '<span>تایید و مرحله بعد (استخراج جدول کالاها)</span><i class="bi bi-arrow-left ms-2"></i>';
                    }
                    return;
                }
            }

            fetch(getApiUrl(), {
                method: 'POST',
                headers: { 'X-API-KEY': getApiKey() },
                body: formData
            })
            .then(r => r.json())
            .then(data => {
                if (data.success && data.items && data.items.length > 0) {
                    if (typeof persistBrandPricingRuleIfRequested === 'function') {
                        persistBrandPricingRuleIfRequested();
                    }
                    window.extractedItems = data.items;
                    renderStage2Table(window.extractedItems);
                    goToStage(2);
                } else {
                    showAlert(data.error || 'هیچ قلم کالایی در این فایل شناسایی نشد.', 'warning');
                }
            })
            .catch(err => showAlert('خطا در ارتباط با سرور یا پردازش فایل: ' + err.message))
            .finally(() => {
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = '<span>تایید و مرحله بعد (استخراج جدول کالاها)</span><i class="bi bi-arrow-left ms-2"></i>';
                }
            });
        });
    }

    // Add Custom Row in Stage 2
    const btnAddCustomRow = document.getElementById('btnAddCustomRow');
    if (btnAddCustomRow) {
        btnAddCustomRow.addEventListener('click', () => {
            window.extractedItems.unshift({
                name: 'مدل جدید',
                raw_price: 1000000,
                size_range: '',
                page: 1
            });
            renderStage2Table(window.extractedItems);
        });
    }

    // Search Extracted in Stage 2
    const searchExtracted = document.getElementById('searchExtracted');
    if (searchExtracted) {
        searchExtracted.addEventListener('input', function() {
            const query = this.value.toLowerCase().trim();
            const tbodyExtracted = document.getElementById('tbodyExtracted');
            if (tbodyExtracted) {
                tbodyExtracted.querySelectorAll('tr').forEach(tr => {
                    const inputEl = tr.querySelector('.item-name-input');
                    const name = inputEl ? inputEl.value.toLowerCase() : '';
                    tr.classList.toggle('d-none', !name.includes(query));
                });
            }
        });
    }

    // Back to 1
    const btnBackTo1 = document.getElementById('btnBackTo1');
    if (btnBackTo1) btnBackTo1.addEventListener('click', () => goToStage(1));

    // Go to Stage 3 (Run Matching Engine)
    const btnGoTo3 = document.getElementById('btnGoTo3');
    if (btnGoTo3) {
        btnGoTo3.addEventListener('click', function() {
            if (window.extractedItems.length === 0) {
                showAlert('هیچ ردیفی در جدول وجود ندارد.', 'warning');
                return;
            }

            const btn = this;
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>در حال تطبیق با سیستم پاچین...';

            const brandId = selectBrand ? selectBrand.value : '';
            const loadModelsPromise = (window.currentBrandModels.length === 0 && brandId)
                ? loadBrandModels(brandId)
                : Promise.resolve(window.currentBrandModels);

            const priceUnit = document.querySelector('input[name="priceUnit"]:checked')?.value || 'rial';
            loadModelsPromise.then(() => {
                return fetch(getApiUrl(), {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-API-KEY': getApiKey() },
                    body: JSON.stringify({
                        action: 'preview_matching',
                        brand_id: brandId,
                        category_id: selectCategory ? selectCategory.value : '',
                        profit_percent: inputProfit ? inputProfit.value : 80,
                        price_unit: priceUnit,
                        items: window.extractedItems
                    })
                });
            })
            .then(r => r.json())
            .then(data => {
                if (data.success) {
                    window.matchingResults = data;
                    if (typeof renderStage3Table === 'function') {
                        renderStage3Table(data);
                    }
                    goToStage(3);
                } else {
                    showAlert(data.error || 'خطا در تطبیق مدل‌ها.', 'danger');
                }
            })
            .catch(err => showAlert('خطای ارتباط با سرور: ' + err.message))
            .finally(() => {
                btn.disabled = false;
                btn.innerHTML = '<i class="bi bi-arrow-left me-1"></i>تأیید اقلام و شروع تطبیق با پاچین (گام ۳)';
            });
        });
    }

    // Final Apply (Stage 3 -> 4)
    const btnApplyAll = document.getElementById('btnApplyAll');
    if (btnApplyAll) {
        btnApplyAll.addEventListener('click', function() {
            const tbodyMatching = document.getElementById('tbodyMatching');
            if (!tbodyMatching || !window.matchingResults) return;

            const approvedItems = (window.matchingResults.matched_items || []).filter(i => !!i.is_approved);
            let itemsToProcess = [];

            if (window.activeFilter === 'approved') {
                const checkedBoxes = Array.from(tbodyMatching.querySelectorAll('.match-check-box:checked'));
                if (checkedBoxes.length === 0) {
                    showAlert('لطفاً حداقل یک مدل تأییدشده را برای اعمال قیمت انتخاب کنید.', 'warning');
                    return;
                }
                if (!confirm(`آیا از اعمال قطعی قیمت‌های جدید برای ${checkedBoxes.length} مدل تأیید نهایی شده اطمینان دارید؟`)) {
                    return;
                }
                itemsToProcess = checkedBoxes.map(cb => parseInt(cb.dataset.midx));
            } else if (approvedItems.length > 0) {
                const choice = confirm(`تعداد ${approvedItems.length} مدل توسط شما «تأیید نهایی» شده است.\n\nجهت اعمال قطعی این ${approvedItems.length} مدل تأییدشده دکمه OK را بزنید.\n(برای اعمال تمام موارد تیک‌خورده جدول جاری بدون توجه به تأییدیه، Cancel را بزنید).`);
                if (choice) {
                    itemsToProcess = window.matchingResults.matched_items
                        .map((item, idx) => ({ item, idx }))
                        .filter(entry => !!entry.item.is_approved)
                        .map(entry => entry.idx);
                } else {
                    const checkedBoxes = Array.from(tbodyMatching.querySelectorAll('.match-check-box:checked'));
                    if (checkedBoxes.length === 0) {
                        showAlert('هیچ مدلی انتخاب نشده است.', 'warning');
                        return;
                    }
                    if (!confirm(`آیا از اعمال کلی تمام ${checkedBoxes.length} مدل انتخاب‌شده جدول اطمینان دارید؟`)) {
                        return;
                    }
                    itemsToProcess = checkedBoxes.map(cb => parseInt(cb.dataset.midx));
                }
            } else {
                const checkedBoxes = Array.from(tbodyMatching.querySelectorAll('.match-check-box:checked'));
                if (checkedBoxes.length === 0) {
                    showAlert('لطفاً حداقل یک مدل را برای اعمال قیمت انتخاب کنید.', 'warning');
                    return;
                }
                if (!confirm(`هیچ مدلی را در تب تأیید نهایی نکرده‌اید. آیا از اعمال تمام ${checkedBoxes.length} مدل انتخاب‌شده اطمینان دارید؟`)) {
                    return;
                }
                itemsToProcess = checkedBoxes.map(cb => parseInt(cb.dataset.midx));
            }

            const btn = this;

            const itemsToApply = [];
            itemsToProcess.forEach(mIdx => {
                const item = window.matchingResults.matched_items[mIdx];
                if (!item) return;

                const targetSizes = new Set((item.selected_sizes || []).map(s => String(s)));
                const chosenSkus = (item.variants || [])
                    .filter(v => targetSizes.size === 0 || targetSizes.has(String(v.size)))
                    .map(v => v.sku);

                const sellInput = tbodyMatching.querySelector(`.item-selling-input[data-midx="${mIdx}"]`);
                const finalSelling = sellInput ? parseFloat(sellInput.value) : item.new_selling_price;

                itemsToApply.push({
                    model_id: item.model_id,
                    model_name: item.model_name,
                    current_purchase_price: item.current_purchase_price,
                    current_selling_price: item.current_selling_price,
                    new_purchase_price: item.new_purchase_price,
                    new_selling_price: finalSelling,
                    change_percent: item.change_percent,
                    selected_skus: chosenSkus,
                    supplier_term: item.detected_term,
                    selected_sizes: item.selected_sizes,
                    pack_qty: item.pack_qty || null,
                    pack_info: item.pack_info || null,
                    save_override: false
                });
            });

            // تابع اجرایی اعمال قیمت‌ها پس از احراز ایمنی
            const executeApply = () => {
                btn.disabled = true;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>در حال ثبت تراکنشی در پایگاه داده...';

                if (typeof persistBrandPricingRuleIfRequested === 'function') {
                    persistBrandPricingRuleIfRequested();
                }

                fetch(getApiUrl(), {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-API-KEY': getApiKey() },
                    body: JSON.stringify({
                        action: 'apply_updates',
                        items_to_apply: itemsToApply,
                        metadata: {
                            brand_id: selectBrand ? selectBrand.value : '',
                            category_id: selectCategory ? selectCategory.value : '',
                            source_file: (priceFileInput && priceFileInput.files.length) ? priceFileInput.files[0].name : 'ورودی دستی',
                            applied_by: window.SMART_PRICE_CONFIG ? window.SMART_PRICE_CONFIG.USERNAME : 'مدیر',
                            profit_percent_used: inputProfit ? inputProfit.value : 80
                        }
                    })
                })
                .then(r => r.json())
                .then(res => {
                    if (res.success) {
                        const repBatch = document.getElementById('reportBatchId');
                        const repVariants = document.getElementById('reportUpdatedVariants');
                        const repModels = document.getElementById('reportUpdatedModels');
                        const repWoo = document.getElementById('reportWooEnqueuedParents');
                        const repMsg = document.getElementById('successSummaryMessage');

                        if (repBatch) repBatch.textContent = res.batch_id || '-';
                        if (repVariants) repVariants.textContent = res.affected_products || 0;
                        if (repModels) repModels.textContent = res.affected_models || 0;
                        if (repWoo) repWoo.textContent = (res.woo_enqueued_parents !== undefined ? res.woo_enqueued_parents : res.affected_models || 0) + ' مدل والد';
                        if (repMsg) repMsg.textContent = res.message || 'عملیات با موفقیت انجام شد.';
                        goToStage(4);
                    } else {
                        showAlert(res.error || 'خطا در اعمال تغییرات.', 'danger');
                    }
                })
                .catch(err => showAlert('خطا در ثبت نهایی: ' + err.message))
                .finally(() => {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-check2-all me-1"></i>تأیید نهایی و اعمال قیمت‌ها در سیستم';
                });
            };

            // بررسی سوئیچ ایمنی (Safety Guard): اخطار در صورت کاهش خرید یا افت شدید فروش
            if (typeof validateAbnormalPriceDrops === 'function') {
                const canProceed = validateAbnormalPriceDrops(itemsToApply, executeApply);
                if (!canProceed) {
                    // فرآیند متوقف شد و پنجره مودال هشدار باز شد
                    return;
                }
            }

            executeApply();
        });
    }

    // راه‌اندازی دستیار پرامپت هوش مصنوعی
    setupAiPromptHandlers();
});

// مدیریت دستیار پرامپت هوش مصنوعی (AI Prompt Generator)
function setupAiPromptHandlers() {
    const btnOpen1 = document.getElementById('btnOpenAiPromptModal');
    const btnOpen2 = document.getElementById('btnOpenAiPromptModal2');
    const btnCopy = document.getElementById('btnCopyAiPrompt');
    const btnCopyGo = document.getElementById('btnCopyAndGoToManual');
    const modalEl = document.getElementById('modalAiPrompt');
    const selectBrand = document.getElementById('selectBrand');
    const textarea = document.getElementById('aiPromptTextarea');
    const brandNameEl = document.getElementById('aiPromptBrandName');
    const countEl = document.getElementById('aiPromptModelsCount');
    const optFilterExisting = document.getElementById('aiPromptOptFilterExisting');
    const optFixSpacing = document.getElementById('aiPromptOptFixSpacing');
    const optExtractPack = document.getElementById('aiPromptOptExtractPack');

    if (!modalEl) return;
    const bsModal = new bootstrap.Modal(modalEl);

    function loadPrompt() {
        const brandId = selectBrand ? selectBrand.value : '';
        if (!brandId) return;

        const brandText = selectBrand.options[selectBrand.selectedIndex]?.text || '';
        if (brandNameEl) brandNameEl.textContent = brandText;
        if (textarea) textarea.value = 'در حال ارتباط با سرور و آماده‌سازی پرامپت مهندسی‌شده...';

        const filterExisting = optFilterExisting ? (optFilterExisting.checked ? 1 : 0) : 1;
        const fixSpacing = optFixSpacing ? (optFixSpacing.checked ? 1 : 0) : 1;
        const extractPack = optExtractPack ? (optExtractPack.checked ? 1 : 0) : 1;

        const url = `${getApiUrl()}?action=get_ai_prompt&brand_id=${brandId}&filter_existing=${filterExisting}&fix_spacing=${fixSpacing}&extract_pack=${extractPack}`;

        fetch(url, {
            headers: { 'X-API-KEY': getApiKey() }
        })
        .then(r => r.json())
        .then(res => {
            if (res.success) {
                if (brandNameEl) brandNameEl.textContent = res.brand_name || brandText;
                if (countEl) countEl.textContent = res.models_count || 0;
                if (textarea) textarea.value = res.prompt || '';
            } else {
                if (textarea) textarea.value = 'خطا در دریافت اطلاعات: ' + (res.error || 'ناشناخته');
            }
        })
        .catch(err => {
            if (textarea) textarea.value = 'خطای شبکه در دریافت پرامپت: ' + err.message;
        });
    }

    function openModal() {
        const brandId = selectBrand ? selectBrand.value : '';
        if (!brandId) {
            showAlert('لطفاً ابتدا برند تأمین‌کننده را از بخش تنظیمات انتخاب نمایید.', 'warning');
            return;
        }

        bsModal.show();
        loadPrompt();
    }

    if (optFilterExisting) optFilterExisting.addEventListener('change', loadPrompt);
    if (optFixSpacing) optFixSpacing.addEventListener('change', loadPrompt);
    if (optExtractPack) optExtractPack.addEventListener('change', loadPrompt);

    if (btnOpen1) btnOpen1.addEventListener('click', openModal);
    if (btnOpen2) btnOpen2.addEventListener('click', openModal);

    function copyPrompt() {
        if (!textarea || !textarea.value) return;
        navigator.clipboard.writeText(textarea.value).then(() => {
            const originalText = btnCopy ? btnCopy.innerHTML : '';
            if (btnCopy) {
                btnCopy.innerHTML = '<i class="bi bi-check-lg me-1 text-success"></i>کپی شد!';
                setTimeout(() => { btnCopy.innerHTML = originalText; }, 2500);
            }
        });
    }

    if (btnCopy) btnCopy.addEventListener('click', copyPrompt);

    if (btnCopyGo) {
        btnCopyGo.addEventListener('click', function() {
            copyPrompt();
            bsModal.hide();
            // تغییر تب به ورود دستی متن
            const textTabBtn = document.getElementById('tab-text-btn');
            if (textTabBtn) {
                const tab = new bootstrap.Tab(textTabBtn);
                tab.show();
            }
            const rawTextInput = document.getElementById('rawTextInput');
            if (rawTextInput) {
                rawTextInput.focus();
            }
            showAlert('پرامپت در حافظه کپی شد. پس از دریافت پاسخ از هوش مصنوعی، متن را در کادر زیر پیست نمایید.', 'success');
        });
    }
}

