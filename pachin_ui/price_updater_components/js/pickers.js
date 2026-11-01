/**
 * Smart Price Updater - Searchable Modals: Model Picker & Extracted Items Picker
 */

let modalModelPickerBs = null;
let modalExtractedPickerBs = null;
let currentModelPickerCallback = null;
let currentExtractedPickerCallback = null;

let currentlyEditingModelId = null;
let currentItemContext = null;
let currentPreviewData = null;
let selectedModelForPreview = null;

function showModelSearchStep() {
    const stepSearch = document.getElementById('modelPickerStepSearch');
    const stepPreview = document.getElementById('modelPickerStepPreview');
    const btnConfirm = document.getElementById('btnConfirmModelAndSizes');
    const countEl = document.getElementById('modelPickerResultsCount');

    if (stepSearch) stepSearch.classList.remove('d-none');
    if (stepPreview) stepPreview.classList.add('d-none');
    if (btnConfirm) btnConfirm.classList.add('d-none');
    if (countEl) countEl.classList.remove('d-none');
}

function loadAndShowModelPreview(model) {
    selectedModelForPreview = model;
    const stepSearch = document.getElementById('modelPickerStepSearch');
    const stepPreview = document.getElementById('modelPickerStepPreview');
    const loadingEl = document.getElementById('modelPreviewLoading');
    const contentEl = document.getElementById('modelPreviewContent');
    const btnConfirm = document.getElementById('btnConfirmModelAndSizes');
    const countEl = document.getElementById('modelPickerResultsCount');

    if (stepSearch) stepSearch.classList.add('d-none');
    if (stepPreview) stepPreview.classList.remove('d-none');
    if (loadingEl) loadingEl.classList.remove('d-none');
    if (contentEl) contentEl.classList.add('d-none');
    if (btnConfirm) btnConfirm.classList.add('d-none');
    if (countEl) countEl.classList.add('d-none');

    const badgeEl = document.getElementById('previewModelBadge');
    if (badgeEl) {
        badgeEl.textContent = model.name + (model.code ? ` (کد: ${model.code})` : '');
    }

    const rawPrice = currentItemContext ? currentItemContext.rawPrice : 0;
    const brandId = currentItemContext ? currentItemContext.brandId : (document.getElementById('selectBrand') ? document.getElementById('selectBrand').value : '');
    const categoryId = currentItemContext ? currentItemContext.categoryId : (document.getElementById('selectCategory') ? document.getElementById('selectCategory').value : '');
    const profitEl = document.getElementById('inputProfitMargin');
    const profitPercent = profitEl ? (parseFloat(profitEl.value) || 80) : 80;
    const unitRadio = document.querySelector('input[name="priceUnit"]:checked');
    const priceUnit = unitRadio ? unitRadio.value : 'rial';

    const url = `${getApiUrl()}?action=get_model_match_preview&model_id=${model.id}&raw_price=${rawPrice}&brand_id=${brandId}&category_id=${categoryId}&profit_percent=${profitPercent}&price_unit=${priceUnit}`;

    fetch(url, {
        headers: { 'X-API-KEY': getApiKey() }
    })
    .then(r => r.json())
    .then(res => {
        if (!res.success) {
            alert(res.error || 'خطا در دریافت مشخصات مدل');
            showModelSearchStep();
            return;
        }

        currentPreviewData = res;
        if (loadingEl) loadingEl.classList.add('d-none');
        if (contentEl) contentEl.classList.remove('d-none');
        if (btnConfirm) btnConfirm.classList.remove('d-none');

        // بروزرسانی کارت مقادیر قیمت
        const oldP = document.getElementById('previewOldPurchase');
        if (oldP) oldP.textContent = Math.round(res.current_purchase_price).toLocaleString() + ' تومان';

        const newP = document.getElementById('previewNewPurchase');
        if (newP) newP.textContent = Math.round(res.new_purchase_price).toLocaleString() + ' تومان';

        const inputPurchase = document.getElementById('previewInputPurchase');
        if (inputPurchase) inputPurchase.value = Math.round(res.new_purchase_price);

        const oldS = document.getElementById('previewOldSelling');
        if (oldS) oldS.textContent = Math.round(res.current_selling_price).toLocaleString() + ' تومان';

        const inputSelling = document.getElementById('previewInputSelling');
        if (inputSelling) inputSelling.value = Math.round(res.new_selling_price);

        const profitText = document.getElementById('previewProfitPercent');
        if (profitText) profitText.textContent = `سود: ${res.profit_percent}%`;

        const changeBadge = document.getElementById('previewChangeBadge');
        if (changeBadge) {
            if (res.change_percent > 0) {
                changeBadge.className = 'badge bg-danger mt-1';
                changeBadge.textContent = `+${res.change_percent}%`;
            } else if (res.change_percent < 0) {
                changeBadge.className = 'badge bg-success mt-1';
                changeBadge.textContent = `${res.change_percent}%`;
            } else {
                changeBadge.className = 'badge bg-secondary mt-1';
                changeBadge.textContent = `0%`;
            }
        }

        // رندر چک‌باکس‌های سایز
        const container = document.getElementById('previewSizesPillsContainer');
        if (container) {
            container.innerHTML = '';
            if (!res.all_model_sizes || res.all_model_sizes.length === 0) {
                container.innerHTML = '<span class="text-muted small">این مدل هیچ سایز یا تنوعی در جدول متغیرها ندارد.</span>';
            } else {
                res.all_model_sizes.forEach(sz => {
                    const label = document.createElement('label');
                    label.className = 'size-pill d-inline-flex align-items-center gap-2 border rounded user-select-none p-2 bg-white active shadow-sm';
                    label.style.cursor = 'pointer';
                    label.innerHTML = `
                        <input class="preview-size-check form-check-input mt-0" type="checkbox" value="${sz}" checked>
                        <span class="font-monospace fw-bold fs-6">${sz}</span>
                    `;
                    container.appendChild(label);
                });
            }
        }
    })
    .catch(err => {
        alert('خطا در برقراری ارتباط با سرور: ' + err.message);
        showModelSearchStep();
    });
}

// باز کردن پنجره مودال جستجوی مدل در پاچین
function openModelPicker(onSelect, currentSelectedId = null, title = '', contextText = '', itemContext = null) {
    currentModelPickerCallback = onSelect;
    currentlyEditingModelId = currentSelectedId;
    currentItemContext = itemContext;
    currentPreviewData = null;
    selectedModelForPreview = null;

    showModelSearchStep();

    const titleEl = document.getElementById('modalModelPickerTitle');
    if (title && titleEl) {
        titleEl.innerHTML = `<i class="bi bi-search me-2"></i>${escapeHtml(title)}`;
    }
    const ctx = document.getElementById('modelPickerContextInfo');
    if (ctx) {
        if (contextText) {
            ctx.textContent = contextText;
            ctx.classList.remove('d-none');
        } else {
            ctx.classList.add('d-none');
        }
    }

    const searchInput = document.getElementById('searchModelPickerInput');
    if (searchInput) {
        searchInput.value = '';
        renderModelPickerList('');
    }

    if (!modalModelPickerBs) {
        const el = document.getElementById('modalModelPicker');
        if (el) modalModelPickerBs = new bootstrap.Modal(el);
    }
    if (modalModelPickerBs) {
        modalModelPickerBs.show();
        setTimeout(() => {
            if (searchInput) searchInput.focus();
        }, 350);
    }
}

function renderModelPickerList(filter = '') {
    const listEl = document.getElementById('modelPickerList');
    if (!listEl) return;
    listEl.innerHTML = '';

    const models = window.currentBrandModels || [];
    const q = filter.trim().toLowerCase();
    const filtered = models.filter(m => {
        if (!q) return true;
        const name = String(m.name || '').toLowerCase();
        const code = String(m.code || '').toLowerCase();
        return name.includes(q) || code.includes(q);
    });

    const countEl = document.getElementById('modelPickerResultsCount');
    if (countEl) {
        countEl.textContent = `${filtered.length} مدل از ${models.length} مدل`;
    }

    if (filtered.length === 0) {
        listEl.innerHTML = '<div class="p-3 text-center text-muted"><i class="bi bi-search me-1"></i>هیچ مدلی با این نام یا کد یافت نشد.</div>';
        return;
    }

    filtered.forEach(m => {
        const div = document.createElement('div');

        // بررسی اینکه آیا این مدل قبلاً با قلمی از لیست کارخانه مچ شده است؟
        const matchedExisting = (window.matchingResults && window.matchingResults.matched_items)
            ? window.matchingResults.matched_items.find(it => it.model_id == m.id)
            : null;

        const isCurrentSame = (currentlyEditingModelId && currentlyEditingModelId == m.id);

        if (isCurrentSame) {
            // مدل فعلی همین قلم در حال ویرایش
            div.className = 'list-group-item d-flex justify-content-between align-items-center py-2 bg-primary-subtle border-primary-subtle';
            div.innerHTML = `
                <div>
                    <span class="fw-bold text-primary">${escapeHtml(m.name)}</span>
                    ${m.code ? `<span class="badge bg-light text-dark border ms-2">کد: ${escapeHtml(m.code)}</span>` : ''}
                    <span class="badge bg-primary ms-2 small"><i class="bi bi-pin-angle me-1"></i>مدل فعلی همین ردیف</span>
                </div>
                <button type="button" class="btn btn-sm btn-outline-primary py-1 px-3" disabled>
                    همین مدل متصل است
                </button>
            `;
        } else if (matchedExisting) {
            // مدل قبلاً با قلم دیگری مچ شده (وضعیت قرمز / قفل شده)
            div.className = 'list-group-item d-flex justify-content-between align-items-center py-2 bg-danger-subtle border-danger-subtle';
            div.innerHTML = `
                <div>
                    <div class="d-flex align-items-center gap-2">
                        <span class="fw-bold text-danger">${escapeHtml(m.name)}</span>
                        ${m.code ? `<span class="badge bg-light text-dark border">کد: ${escapeHtml(m.code)}</span>` : ''}
                        <span class="badge bg-danger"><i class="bi bi-lock-fill me-1"></i>قفل‌شده</span>
                    </div>
                    <div class="small mt-1 text-danger">
                        قبلاً با قلم <b>«${escapeHtml(matchedExisting.extracted_name)}»</b> تطبیق داده شده
                        ${matchedExisting.supplier_code ? `<span class="badge bg-danger ms-1">کد کارخانه: ${escapeHtml(matchedExisting.supplier_code)}</span>` : ''}
                    </div>
                </div>
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-sm btn-outline-danger py-1 px-3 btn-unlock-model" data-model-id="${m.id}" title="لغو تطبیق قبلی و آزادسازی این مدل">
                        <i class="bi bi-unlock-fill me-1"></i>عدم تطبیق و آزادسازی
                    </button>
                </div>
            `;

            // رویداد کلیک دکمه «عدم تطبیق و آزادسازی» از داخل مودال
            const btnUnlock = div.querySelector('.btn-unlock-model');
            if (btnUnlock) {
                btnUnlock.addEventListener('click', (e) => {
                    e.stopPropagation();
                    if (!confirm(`آیا می‌خواهید مدل «${m.name}» را از قلم «${matchedExisting.extracted_name}» جدا و آزاد کنید؟\nقلم کارخانه به تب ۳ منتقل شده و این مدل سبز و آزاد می‌شود.`)) {
                        return;
                    }

                    const exIdx = window.matchingResults.matched_items.findIndex(it => it.model_id == m.id);
                    if (exIdx !== -1) {
                        const unlinkedItem = window.matchingResults.matched_items.splice(exIdx, 1)[0];
                        if (!window.matchingResults.unmatched_items) window.matchingResults.unmatched_items = [];
                        window.matchingResults.unmatched_items.unshift({
                            index: unlinkedItem.index || 0,
                            extracted_name: unlinkedItem.extracted_name,
                            supplier_code: unlinkedItem.supplier_code || '',
                            has_unbound_code: !!unlinkedItem.supplier_code,
                            raw_price: unlinkedItem.raw_price || (unlinkedItem.new_purchase_price * 10),
                            suggested_base_name: unlinkedItem.detected_term || '',
                            detected_term: unlinkedItem.detected_term || '',
                            page: unlinkedItem.page || 1,
                            status: 'detached',
                            is_new_model: false,
                            similarity_score: 0,
                            candidate_model: null
                        });

                        if (!window.matchingResults.removed_models) window.matchingResults.removed_models = [];
                        if (!window.matchingResults.removed_models.some(r => r.model_id == m.id)) {
                            window.matchingResults.removed_models.unshift({
                                model_id: m.id,
                                name: m.name,
                                code: m.code || '',
                                current_purchase_price: unlinkedItem.current_purchase_price || 0,
                                current_selling_price: unlinkedItem.current_selling_price || 0,
                                variants_count: (unlinkedItem.variants ? unlinkedItem.variants.length : 0)
                            });
                        }

                        if (typeof renderStage3Table === 'function') {
                            renderStage3Table(window.matchingResults);
                        }

                        // رندر مجدد زنده لیست مودال تا بلافاصله این سطر سبز و آماده انتخاب شود
                        const curQuery = document.getElementById('searchModelPickerInput') ? document.getElementById('searchModelPickerInput').value : '';
                        renderModelPickerList(curQuery);
                    }
                });
            }

        } else {
            // مدل آزاد و آماده تطبیق (وضعیت سبز)
            div.className = 'list-group-item list-group-item-action d-flex justify-content-between align-items-center model-picker-item py-2';
            div.innerHTML = `
                <div>
                    <span class="fw-bold text-dark">${escapeHtml(m.name)}</span>
                    ${m.code ? `<span class="badge bg-light text-dark border ms-2">کد: ${escapeHtml(m.code)}</span>` : ''}
                    <span class="badge bg-success-subtle text-success border border-success-subtle ms-2 small">
                        <i class="bi bi-check-circle me-1"></i>آزاد / آماده تطبیق
                    </span>
                </div>
                <button type="button" class="btn btn-sm btn-success py-1 px-3 btn-select-model">
                    <i class="bi bi-check2 me-1"></i>انتخاب این مدل
                </button>
            `;

            div.addEventListener('click', () => {
                // همیشه به مرحله پیش‌نمایش قیمت‌ها و انتخاب سایزها هدایت شود
                loadAndShowModelPreview(m);
            });
        }

        listEl.appendChild(div);
    });
}

// باز کردن پنجره مودال اتصال معکوس به اقلام استخراج شده کارخانه
function openExtractedPicker(onSelect, title = '', contextText = '') {
    currentExtractedPickerCallback = onSelect;
    const titleEl = document.getElementById('modalExtractedPickerTitle');
    if (title && titleEl) {
        titleEl.innerHTML = `<i class="bi bi-link-45deg me-2"></i>${escapeHtml(title)}`;
    }
    const ctx = document.getElementById('extractedPickerContextInfo');
    if (ctx) {
        if (contextText) {
            ctx.textContent = contextText;
            ctx.classList.remove('d-none');
        } else {
            ctx.classList.add('d-none');
        }
    }

    const searchInput = document.getElementById('searchExtractedPickerInput');
    if (searchInput) {
        searchInput.value = '';
        renderExtractedPickerList('');
    }

    if (!modalExtractedPickerBs) {
        const el = document.getElementById('modalExtractedPicker');
        if (el) modalExtractedPickerBs = new bootstrap.Modal(el);
    }
    if (modalExtractedPickerBs) {
        modalExtractedPickerBs.show();
        setTimeout(() => {
            if (searchInput) searchInput.focus();
        }, 350);
    }
}

function renderExtractedPickerList(filter = '') {
    const listEl = document.getElementById('extractedPickerList');
    if (!listEl) return;
    listEl.innerHTML = '';

    const items = window.extractedItems || [];
    const q = filter.trim().toLowerCase();
    const filtered = items.filter(item => {
        if (!q) return true;
        const name = String(item.name || item.raw_name || '').toLowerCase();
        const code = String(item.code || '').toLowerCase();
        return name.includes(q) || code.includes(q);
    });

    const countEl = document.getElementById('extractedPickerResultsCount');
    if (countEl) {
        countEl.textContent = `${filtered.length} قلم از ${items.length} قلم`;
    }

    if (filtered.length === 0) {
        listEl.innerHTML = '<div class="p-3 text-center text-muted"><i class="bi bi-search me-1"></i>هیچ قلمی با این مشخصات در فایل یافت نشد.</div>';
        return;
    }

    filtered.forEach(item => {
        const a = document.createElement('a');
        a.href = 'javascript:void(0)';
        a.className = 'list-group-item list-group-item-action d-flex justify-content-between align-items-center extracted-picker-item py-2';
        const priceNum = Math.round(item.raw_price || item.price || 0);
        a.innerHTML = `
            <div>
                <span class="fw-bold text-dark">${escapeHtml(item.name || item.raw_name)}</span>
                ${item.code ? `<span class="badge bg-danger ms-2"><i class="bi bi-tag-fill me-1"></i>کد کارخانه: ${escapeHtml(item.code)}</span>` : ''}
                ${item.size_range || item.pack_info ? `<span class="badge bg-light text-secondary border ms-1">${escapeHtml(item.size_range || item.pack_info)}</span>` : ''}
            </div>
            <div class="d-flex align-items-center gap-2">
                <span class="fw-bold text-primary">${priceNum.toLocaleString()} ریال</span>
                <button type="button" class="btn btn-sm btn-dark py-1 px-3">
                    <i class="bi bi-link-45deg me-1"></i>اتصال به این قلم
                </button>
            </div>
        `;
        a.addEventListener('click', () => {
            if (modalExtractedPickerBs) modalExtractedPickerBs.hide();
            if (currentExtractedPickerCallback) currentExtractedPickerCallback(item);
        });
        listEl.appendChild(a);
    });
}

// Event Listeners for Pickers
document.addEventListener('DOMContentLoaded', function() {
    const modalModelPickerEl = document.getElementById('modalModelPicker');
    if (modalModelPickerEl) {
        modalModelPickerBs = new bootstrap.Modal(modalModelPickerEl);
    }
    const modalExtractedPickerEl = document.getElementById('modalExtractedPicker');
    if (modalExtractedPickerEl) {
        modalExtractedPickerBs = new bootstrap.Modal(modalExtractedPickerEl);
    }

    const searchModel = document.getElementById('searchModelPickerInput');
    if (searchModel) {
        searchModel.addEventListener('input', function() {
            renderModelPickerList(this.value);
        });
    }
    const btnClearSearchModel = document.getElementById('btnClearSearchModel');
    if (btnClearSearchModel) {
        btnClearSearchModel.addEventListener('click', function() {
            if (searchModel) {
                searchModel.value = '';
                renderModelPickerList('');
                searchModel.focus();
            }
        });
    }

    const searchExtracted = document.getElementById('searchExtractedPickerInput');
    if (searchExtracted) {
        searchExtracted.addEventListener('input', function() {
            renderExtractedPickerList(this.value);
        });
    }
    const btnClearSearchExtracted = document.getElementById('btnClearSearchExtracted');
    if (btnClearSearchExtracted) {
        btnClearSearchExtracted.addEventListener('click', function() {
            if (searchExtracted) {
                searchExtracted.value = '';
                renderExtractedPickerList('');
                searchExtracted.focus();
            }
        });
    }

    // کنترل‌های مرحله پیش‌نمایش و انتخاب سایزها
    const btnBackSearch = document.getElementById('btnBackToModelSearch');
    if (btnBackSearch) {
        btnBackSearch.addEventListener('click', function() {
            showModelSearchStep();
        });
    }

    const btnSelectAll = document.getElementById('btnPreviewSelectAllSizes');
    if (btnSelectAll) {
        btnSelectAll.addEventListener('click', function() {
            document.querySelectorAll('.preview-size-check').forEach(cb => {
                cb.checked = true;
                cb.closest('.size-pill')?.classList.add('active');
            });
        });
    }

    const btnDeselectAll = document.getElementById('btnPreviewDeselectAllSizes');
    if (btnDeselectAll) {
        btnDeselectAll.addEventListener('click', function() {
            document.querySelectorAll('.preview-size-check').forEach(cb => {
                cb.checked = false;
                cb.closest('.size-pill')?.classList.remove('active');
            });
        });
    }

    // تغییر استایل پیل هنگام کلیک چک‌باکس
    document.addEventListener('change', function(e) {
        if (e.target && e.target.classList.contains('preview-size-check')) {
            const pill = e.target.closest('.size-pill');
            if (pill) {
                if (e.target.checked) pill.classList.add('active');
                else pill.classList.remove('active');
            }
        }
    });

    // واکنش زنده به تغییر دستی قیمت خرید در پیش‌نمایش
    const inputPurchase = document.getElementById('previewInputPurchase');
    if (inputPurchase) {
        inputPurchase.addEventListener('input', function() {
            const pVal = parseFloat(this.value) || 0;
            const profitEl = document.getElementById('inputProfitMargin');
            const profit = (currentPreviewData && currentPreviewData.profit_percent !== undefined) 
                ? currentPreviewData.profit_percent 
                : (profitEl ? parseFloat(profitEl.value) || 80 : 80);
            
            const newSell = Math.round(pVal * (1 + profit / 100));
            const inputSelling = document.getElementById('previewInputSelling');
            if (inputSelling) inputSelling.value = newSell;

            const oldP = currentPreviewData ? currentPreviewData.current_purchase_price : 0;
            const changeBadge = document.getElementById('previewChangeBadge');
            if (changeBadge && oldP > 0) {
                const chg = Math.round(((pVal - oldP) / oldP) * 1000) / 10;
                if (chg > 0) {
                    changeBadge.className = 'badge bg-danger mt-1';
                    changeBadge.textContent = `+${chg}%`;
                } else if (chg < 0) {
                    changeBadge.className = 'badge bg-success mt-1';
                    changeBadge.textContent = `${chg}%`;
                } else {
                    changeBadge.className = 'badge bg-secondary mt-1';
                    changeBadge.textContent = `0%`;
                }
            }
        });
    }

    // دکمه تایید نهایی مدل و سایزهای انتخابی
    const btnConfirm = document.getElementById('btnConfirmModelAndSizes');
    if (btnConfirm) {
        btnConfirm.addEventListener('click', function() {
            if (!currentPreviewData || !selectedModelForPreview) return;

            const checks = document.querySelectorAll('.preview-size-check:checked');
            const selectedSizes = Array.from(checks).map(cb => String(cb.value));

            if (currentPreviewData.all_model_sizes && currentPreviewData.all_model_sizes.length > 0 && selectedSizes.length === 0) {
                if (!confirm('هیچ سایزی برای این مدل انتخاب نشده است! آیا مطمئن هستید؟')) {
                    return;
                }
            }

            const inPurchase = document.getElementById('previewInputPurchase');
            const finalPurchase = inPurchase ? (parseFloat(inPurchase.value) || (currentPreviewData.new_purchase_price || 0)) : (currentPreviewData.new_purchase_price || 0);

            const inSelling = document.getElementById('previewInputSelling');
            const finalSelling = inSelling ? (parseFloat(inSelling.value) || (currentPreviewData.new_selling_price || 0)) : (currentPreviewData.new_selling_price || 0);

            const oldP = currentPreviewData ? (parseFloat(currentPreviewData.current_purchase_price) || 0) : 0;
            const finalChangePercent = (oldP > 0) 
                ? Math.round(((finalPurchase - oldP) / oldP) * 1000) / 10 
                : (currentPreviewData?.change_percent || 0);

            const chosenVariants = (currentPreviewData.variants || []).filter(v => 
                selectedSizes.length === 0 || selectedSizes.includes(String(v.size))
            );

            if (modalModelPickerBs) modalModelPickerBs.hide();

            if (currentModelPickerCallback) {
                currentModelPickerCallback(selectedModelForPreview, {
                    previewData: currentPreviewData,
                    selectedSizes: selectedSizes,
                    chosenVariants: chosenVariants,
                    finalPurchase: finalPurchase,
                    finalSelling: finalSelling,
                    finalChangePercent: finalChangePercent
                });
            }
        });
    }
});
