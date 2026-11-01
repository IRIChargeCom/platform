/**
 * Smart Price Updater - Price Analytics & Safety Guard (price_analytics.js)
 * ۱. سوئیچ امنیتی و بررسی کاهش غیرعادی قیمت‌ها (Safety Guard Modal)
 * ۲. مشاهده ۱۰ مدل برتر افزایش و کاهش قیمت (Top 10 Price Changes)
 * ۳. رسم نمودار تعاملی مسیر حرکتی و تاریخچه قیمت مدل در طول زمان با Chart.js
 */

// متغیر نگهداری شیء نمودار فعال
window.activePriceChart = null;
let pendingApplyCallback = null;

document.addEventListener('DOMContentLoaded', () => {
    initTopChangesCardEvents();
    initSafetyGuardCheckbox();
    initBrandRulesModal();
});

/**
 * ۱. مقداردهی رویداد کلیک روی کارت‌های بیشترین افزایش و بیشترین کاهش
 */
function initTopChangesCardEvents() {
    const cardIncrease = document.getElementById('cardMaxIncrease');
    if (cardIncrease) {
        cardIncrease.addEventListener('click', () => {
            showTopPriceChangesModal('increase');
        });
    }

    const cardDecrease = document.getElementById('cardMaxDecrease');
    if (cardDecrease) {
        cardDecrease.addEventListener('click', () => {
            showTopPriceChangesModal('decrease');
        });
    }
}

/**
 * ۲. نمایش مودال ۱۰ مدل برتر افزایش یا کاهش قیمت
 * @param {'increase' | 'decrease'} type 
 */
function showTopPriceChangesModal(type = 'increase') {
    const modalEl = document.getElementById('modalTopPriceChanges');
    if (!modalEl) return;

    const matched = (window.matchingResults && window.matchingResults.matched_items) 
        ? window.matchingResults.matched_items 
        : [];

    if (matched.length === 0) {
        alert('هنوز هیچ کالایی تطبیق داده نشده است.');
        return;
    }

    const titleEl = document.getElementById('modalTopPriceChangesLabel');
    const subTitleEl = document.getElementById('modalTopChangesSubTitle');
    const iconEl = document.getElementById('modalTopChangesIcon');
    const tbody = document.getElementById('tbodyTopChanges');
    if (!tbody) return;

    let filtered = [];
    if (type === 'increase') {
        if (titleEl) titleEl.textContent = '۱۰ مدل دارای بیشترین افزایش قیمت';
        if (subTitleEl) subTitleEl.textContent = 'مدل‌های دارای بالاترین درصد افزایش قیمت در این لیست';
        if (iconEl) iconEl.className = 'bi bi-arrow-up-circle-fill fs-3 text-danger';

        filtered = matched
            .filter(it => it.model_id && (parseFloat(it.change_percent) || 0) > 0)
            .sort((a, b) => (parseFloat(b.change_percent) || 0) - (parseFloat(a.change_percent) || 0))
            .slice(0, 10);
    } else {
        if (titleEl) titleEl.textContent = '۱۰ مدل دارای بیشترین کاهش قیمت';
        if (subTitleEl) subTitleEl.textContent = 'مدل‌های دارای بیشترین افت قیمت نسبت به قیمت‌های پیشین';
        if (iconEl) iconEl.className = 'bi bi-arrow-down-circle-fill fs-3 text-success';

        filtered = matched
            .filter(it => it.model_id && (parseFloat(it.change_percent) || 0) < 0)
            .sort((a, b) => (parseFloat(a.change_percent) || 0) - (parseFloat(b.change_percent) || 0))
            .slice(0, 10);
    }

    tbody.innerHTML = '';
    if (filtered.length === 0) {
        tbody.innerHTML = `
            <tr>
                <td colspan="8" class="text-muted py-4">
                    <i class="bi bi-inbox fs-4 d-block mb-1"></i>
                    هیچ مدلی با شرایط ${type === 'increase' ? 'افزایش' : 'کاهش'} قیمت در این لیست یافت نشد.
                </td>
            </tr>
        `;
    } else {
        filtered.forEach((it, idx) => {
            const tr = document.createElement('tr');
            const chg = parseFloat(it.change_percent) || 0;
            const badgeClass = chg > 0 ? 'bg-danger' : (chg < 0 ? 'bg-success' : 'bg-secondary');
            const sign = chg > 0 ? '+' : '';

            tr.innerHTML = `
                <td><span class="badge bg-light text-dark border font-monospace fs-6">${idx + 1}</span></td>
                <td class="text-start fw-bold">
                    <span class="text-primary">${escapeHtml(it.model_name || it.extracted_name)}</span>
                    ${it.model_code ? `<span class="badge bg-light text-muted border ms-1 font-monospace">کد: ${escapeHtml(it.model_code)}</span>` : ''}
                </td>
                <td class="font-monospace">${Math.round(it.current_purchase_price || 0).toLocaleString()} <span class="text-muted small">تومان</span></td>
                <td class="font-monospace fw-bold">${Math.round(it.new_purchase_price || 0).toLocaleString()} <span class="text-muted small">تومان</span></td>
                <td class="font-monospace">${Math.round(it.current_selling_price || 0).toLocaleString()} <span class="text-muted small">تومان</span></td>
                <td class="font-monospace fw-bold text-success">${Math.round(it.new_selling_price || 0).toLocaleString()} <span class="text-muted small">تومان</span></td>
                <td><span class="badge ${badgeClass} font-monospace">${sign}${chg}%</span></td>
                <td>
                    <button type="button" class="btn btn-sm btn-outline-primary py-0 px-2 btn-open-chart" 
                            data-model-id="${it.model_id}" 
                            data-model-name="${escapeHtml(it.model_name || it.extracted_name)}">
                        <i class="bi bi-graph-up me-1"></i>نمودار
                    </button>
                </td>
            `;
            tbody.appendChild(tr);
        });

        // افزودن رویداد دکمه‌های نمودار
        tbody.querySelectorAll('.btn-open-chart').forEach(btn => {
            btn.addEventListener('click', (e) => {
                e.stopPropagation();
                const mId = btn.getAttribute('data-model-id');
                const mName = btn.getAttribute('data-model-name');
                openModelPriceChart(mId, mName);
            });
        });
    }

    const bsModal = bootstrap.Modal.getOrCreateInstance(modalEl);
    bsModal.show();
}

/**
 * ۳. باز کردن پنجره مودال نمودار روند قیمت و فراخوانی داده‌ها از دیتابیس
 * @param {number|string} modelId 
 * @param {string} modelName 
 */
function openModelPriceChart(modelId, modelName = '') {
    const modalEl = document.getElementById('modalPriceChart');
    if (!modalEl) return;

    const bsModal = bootstrap.Modal.getOrCreateInstance(modalEl);
    bsModal.show();

    const spinner = document.getElementById('chartLoadingSpinner');
    const container = document.getElementById('chartContainerArea');
    if (spinner) spinner.classList.remove('d-none');
    if (container) container.classList.add('d-none');

    const chartTitle = document.getElementById('modalPriceChartLabel');
    if (chartTitle) chartTitle.textContent = `نمودار روند قیمت مدل: ${modelName || modelId}`;

    const url = `${getApiUrl()}?action=get_model_price_history&model_id=${modelId}`;

    fetch(url, {
        headers: { 'X-API-KEY': getApiKey() }
    })
    .then(r => r.json())
    .then(res => {
        if (!res.success) {
            alert(res.error || 'خطا در بارگذاری تاریخچه قیمت مدل');
            bsModal.hide();
            return;
        }

        if (spinner) spinner.classList.add('d-none');
        if (container) container.classList.remove('d-none');

        renderPriceChart(res);
    })
    .catch(err => {
        alert('خطا در برقراری ارتباط با سرور: ' + err.message);
        if (spinner) spinner.classList.add('d-none');
    });
}

/**
 * ۴. رندر نمودار خطی Chart.js و جدول زمانی تاریخچه
 * @param {object} data 
 */
function renderPriceChart(data) {
    const model = data.model || {};
    const current = data.current || {};
    const history = data.history || [];

    // پر کردن کارت‌های خلاصه
    const elName = document.getElementById('chartModelName');
    const elBrand = document.getElementById('chartBrandName');
    const elCurrPurchase = document.getElementById('chartCurrentPurchase');
    const elCurrSelling = document.getElementById('chartCurrentSelling');

    if (elName) elName.textContent = model.name + (model.code ? ` (${model.code})` : '');
    if (elBrand) elBrand.textContent = model.brand_name || 'نامشخص';
    if (elCurrPurchase) elCurrPurchase.textContent = Math.round(current.current_purchase || 0).toLocaleString() + ' تومان';
    if (elCurrSelling) elCurrSelling.textContent = Math.round(current.current_selling || 0).toLocaleString() + ' تومان';

    // جدول لاگ‌های زمانی
    const tbody = document.getElementById('tbodyPriceHistoryLog');
    if (tbody) {
        tbody.innerHTML = '';
        if (history.length === 0) {
            tbody.innerHTML = `<tr><td colspan="9" class="text-muted py-3">تاکنون تاریخچه‌ای برای این مدل در جدول لاگ‌ها ثبت نشده است.</td></tr>`;
        } else {
            history.forEach((h, idx) => {
                const tr = document.createElement('tr');
                const chg = parseFloat(h.change_percent) || 0;
                const badgeClass = chg > 0 ? 'bg-danger' : (chg < 0 ? 'bg-success' : 'bg-secondary');
                const sign = chg > 0 ? '+' : '';

                tr.innerHTML = `
                    <td>${idx + 1}</td>
                    <td class="font-monospace">${escapeHtml(h.applied_at || '-')}</td>
                    <td><span class="badge bg-light text-dark border text-truncate" style="max-width: 140px;">${escapeHtml(h.source_file || 'ورودی دستی')}</span></td>
                    <td class="font-monospace">${Math.round(h.old_purchase_price || 0).toLocaleString()}</td>
                    <td class="font-monospace fw-bold">${Math.round(h.new_purchase_price || 0).toLocaleString()}</td>
                    <td class="font-monospace">${Math.round(h.old_selling_price || 0).toLocaleString()}</td>
                    <td class="font-monospace fw-bold text-success">${Math.round(h.new_selling_price || 0).toLocaleString()}</td>
                    <td><span class="badge ${badgeClass} font-monospace">${sign}${chg}%</span></td>
                    <td class="text-muted small">${escapeHtml(h.applied_by || '-')}</td>
                `;
                tbody.appendChild(tr);
            });
        }
    }

    // آماده‌سازی نقاط روی نمودار
    const labels = [];
    const purchaseData = [];
    const sellingData = [];

    // اگر سابقه قبلی وجود داشت
    if (history.length > 0) {
        // نقطه اولیه شروع (قیمت قبل از اولین آپدیت)
        const first = history[0];
        if (parseFloat(first.old_purchase_price) > 0) {
            labels.push('قیمت پایه');
            purchaseData.push(parseFloat(first.old_purchase_price));
            sellingData.push(parseFloat(first.old_selling_price));
        }

        history.forEach((h, i) => {
            const dateStr = h.applied_at ? h.applied_at.substring(0, 16) : `تغییر ${i + 1}`;
            labels.push(dateStr);
            purchaseData.push(parseFloat(h.new_purchase_price));
            sellingData.push(parseFloat(h.new_selling_price));
        });
    } else {
        // فقط مقدار فعلی
        labels.push('قیمت فعلی');
        purchaseData.push(parseFloat(current.current_purchase || 0));
        sellingData.push(parseFloat(current.current_selling || 0));
    }

    // رسم یا نوسازی نمودار
    const canvas = document.getElementById('priceHistoryCanvas');
    if (!canvas) return;

    if (window.activePriceChart) {
        window.activePriceChart.destroy();
    }

    const ctx = canvas.getContext('2d');
    window.activePriceChart = new Chart(ctx, {
        type: 'line',
        data: {
            labels: labels,
            datasets: [
                {
                    label: 'قیمت فروش (تومان)',
                    data: sellingData,
                    borderColor: '#198754',
                    backgroundColor: 'rgba(25, 135, 84, 0.1)',
                    borderWidth: 3,
                    pointBackgroundColor: '#198754',
                    pointBorderColor: '#fff',
                    pointBorderWidth: 2,
                    pointRadius: 6,
                    pointHoverRadius: 8,
                    tension: 0.25,
                    fill: true
                },
                {
                    label: 'قیمت خرید (تومان)',
                    data: purchaseData,
                    borderColor: '#0d6efd',
                    backgroundColor: 'rgba(13, 110, 253, 0.08)',
                    borderWidth: 2.5,
                    pointBackgroundColor: '#0d6efd',
                    pointBorderColor: '#fff',
                    pointBorderWidth: 2,
                    pointRadius: 5,
                    pointHoverRadius: 7,
                    tension: 0.25,
                    fill: true
                }
            ]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            interaction: {
                intersect: false,
                mode: 'index',
            },
            plugins: {
                legend: {
                    position: 'top',
                    labels: {
                        font: { family: 'Vazirmatn FD, Tahoma', size: 12 },
                        padding: 15,
                        usePointStyle: true
                    }
                },
                tooltip: {
                    rtl: true,
                    titleFont: { family: 'Vazirmatn FD, Tahoma', size: 13 },
                    bodyFont: { family: 'Vazirmatn FD, Tahoma', size: 12 },
                    callbacks: {
                        label: function(context) {
                            let label = context.dataset.label || '';
                            if (label) label += ': ';
                            if (context.parsed.y !== null) {
                                label += Math.round(context.parsed.y).toLocaleString() + ' تومان';
                            }
                            return label;
                        }
                    }
                }
            },
            scales: {
                y: {
                    beginAtZero: false,
                    grid: { color: 'rgba(0,0,0,0.05)' },
                    ticks: {
                        font: { family: 'Vazirmatn FD, Tahoma', size: 11 },
                        callback: function(value) {
                            return Math.round(value).toLocaleString() + ' ت';
                        }
                    }
                },
                x: {
                    grid: { display: false },
                    ticks: {
                        font: { family: 'Vazirmatn FD, Tahoma', size: 11 }
                    }
                }
            }
        }
    });
}

/**
 * ۵. سیستم بازدارنده و ایمنی (Safety Guard):
 * بررسی دقیق اقلام انتخابی پیش از ثبت قطعی در دیتابیس
 * - اگر قیمت خرید جدید کمتر از قیمت خرید قبلی باشد (حتی ۱ درصد)
 * - یا اگر قیمت فروش جدید بیش از ۲۰ درصد افت داشته باشد
 * 
 * @param {Array} itemsToCheck 
 * @param {Function} onProceedCallback 
 * @returns {boolean} آیا مجاز به اعمال مستقیم است یا هشدار فعال شد؟
 */
function validateAbnormalPriceDrops(itemsToCheck, onProceedCallback) {
    const abnormalItems = [];

    itemsToCheck.forEach(item => {
        const oldPurchase = parseFloat(item.current_purchase_price || item.old_purchase_price || 0);
        const newPurchase = parseFloat(item.new_purchase_price || 0);
        const oldSelling = parseFloat(item.current_selling_price || item.old_selling_price || 0);
        const newSelling = parseFloat(item.new_selling_price || item.finalSelling || 0);

        let reasons = [];

        // شرط ۱: کاهش قیمت خرید (حتی ۱ ریال/تومان زیر قیمت خرید قبلی)
        if (oldPurchase > 0 && newPurchase < oldPurchase) {
            const dropAmount = oldPurchase - newPurchase;
            const dropPct = Math.round((dropAmount / oldPurchase) * 100);
            reasons.push(`<span class="text-danger fw-bold"><i class="bi bi-arrow-down me-1"></i>کاهش خرید (${dropPct}٪ کسر شده)</span>`);
        }

        // شرط ۲: افت قیمت فروش بیش از ۲۰ درصد
        if (oldSelling > 0 && newSelling < oldSelling) {
            const dropSellingPct = ((newSelling - oldSelling) / oldSelling) * 100;
            if (dropSellingPct <= -20) {
                reasons.push(`<span class="text-danger fw-bold"><i class="bi bi-percent me-1"></i>افت فروش (${Math.round(Math.abs(dropSellingPct))}٪ افت)</span>`);
            }
        }

        if (reasons.length > 0) {
            abnormalItems.push({
                item: item,
                reasons: reasons,
                oldPurchase: oldPurchase,
                newPurchase: newPurchase,
                oldSelling: oldSelling,
                newSelling: newSelling,
                changePercent: (oldSelling > 0) ? Math.round(((newSelling - oldSelling) / oldSelling) * 100) : 0
            });
        }
    });

    // اگر هیچ کاهش مشکوکی نبود، مستقیماً تایید داده و اعمال شود
    if (abnormalItems.length === 0) {
        return true;
    }

    // اگر حداقل یک قلم مشکوک وجود داشت، اجرای مستقیم متوقف و مودال اخطار باز می‌شود
    pendingApplyCallback = onProceedCallback;
    showPriceDropWarningModal(abnormalItems);
    return false;
}

/**
 * ۶. نمایش مودال هشدار امنیتی و لیست اقلام دارای افت قیمت
 * @param {Array} abnormalItems 
 */
function showPriceDropWarningModal(abnormalItems) {
    const modalEl = document.getElementById('modalPriceDropAlert');
    if (!modalEl) {
        // Fallback اگر مودال لود نشده بود
        const conf = confirm(`هشدار: تعداد ${abnormalItems.length} مدل دارای کاهش قیمت خرید یا افت شدید قیمت فروش هستند!\nآیا تایید می‌کنید؟`);
        if (conf && pendingApplyCallback) pendingApplyCallback();
        return;
    }

    const tbody = document.getElementById('tbodyPriceDropWarning');
    const chk = document.getElementById('chkConfirmSpecialPrice');
    const btnConfirm = document.getElementById('btnConfirmProceedWithPriceDrop');

    if (chk) chk.checked = false;
    if (btnConfirm) btnConfirm.disabled = true;

    if (tbody) {
        tbody.innerHTML = '';
        abnormalItems.forEach((ab, idx) => {
            const tr = document.createElement('tr');
            const chg = ab.changePercent;
            const badgeClass = chg > 0 ? 'bg-danger' : (chg < 0 ? 'bg-success' : 'bg-secondary');
            const sign = chg > 0 ? '+' : '';

            tr.innerHTML = `
                <td>${idx + 1}</td>
                <td class="text-start fw-bold text-dark">${escapeHtml(ab.item.model_name || ab.item.extracted_name)}</td>
                <td class="font-monospace text-muted">${Math.round(ab.oldPurchase).toLocaleString()}</td>
                <td class="font-monospace fw-bold text-danger bg-danger-subtle">${Math.round(ab.newPurchase).toLocaleString()}</td>
                <td class="font-monospace text-muted">${Math.round(ab.oldSelling).toLocaleString()}</td>
                <td class="font-monospace fw-bold text-danger">${Math.round(ab.newSelling).toLocaleString()}</td>
                <td><span class="badge ${badgeClass} font-monospace">${sign}${chg}%</span></td>
                <td>${ab.reasons.join(' | ')}</td>
            `;
            tbody.appendChild(tr);
        });
    }

    const bsModal = bootstrap.Modal.getOrCreateInstance(modalEl);
    bsModal.show();
}

/**
 * ۷. مدیریت رویداد چک‌باکس تاییدیه ویژه و دکمه اعمال در مودال هشدار
 */
function initSafetyGuardCheckbox() {
    const chk = document.getElementById('chkConfirmSpecialPrice');
    const btnConfirm = document.getElementById('btnConfirmProceedWithPriceDrop');

    if (chk && btnConfirm) {
        chk.addEventListener('change', function() {
            btnConfirm.disabled = !this.checked;
        });

        btnConfirm.addEventListener('click', function() {
            if (!chk.checked) return;

            const modalEl = document.getElementById('modalPriceDropAlert');
            if (modalEl) {
                const bsModal = bootstrap.Modal.getInstance(modalEl);
                if (bsModal) bsModal.hide();
            }

            // فراخوانی تابع ذخیره‌سازی نهایی
            if (typeof pendingApplyCallback === 'function') {
                pendingApplyCallback();
                pendingApplyCallback = null;
            }
        });
    }
}

/**
 * ۸. بارگذاری قانون پیش‌فرض و واحد پولی برند انتخاب‌شده در مرحله ۱
 */
function loadBrandPricingRule(brandId, categoryId = '') {
    if (!brandId) return;

    const badge = document.getElementById('brandUnitSourceBadge');
    if (badge) {
        badge.className = 'badge bg-light text-muted border font-monospace small';
        badge.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>در حال بررسی...';
    }

    const url = `${getApiUrl()}?action=get_brand_rule&brand_id=${brandId}&category_id=${categoryId}`;

    fetch(url, { headers: { 'X-API-KEY': getApiKey() } })
    .then(r => r.json())
    .then(res => {
        if (res.success && res.rule) {
            const rule = res.rule;
            const unit = rule.price_unit || 'rial';
            const rRial = document.getElementById('unitRial');
            const rToman = document.getElementById('unitToman');

            if (unit === 'toman') {
                if (rToman) rToman.checked = true;
            } else {
                if (rRial) rRial.checked = true;
            }

            const profitInput = document.getElementById('inputProfitMargin');
            if (profitInput && rule.default_profit_percent) {
                profitInput.value = parseFloat(rule.default_profit_percent);
            }

            if (badge) {
                if (rule.source_level === 'brand_default' || rule.source_level === 'category_brand') {
                    badge.className = 'badge bg-success-subtle text-success border border-success-subtle font-monospace small';
                    badge.innerHTML = `<i class="bi bi-bookmark-check-fill me-1"></i>تنظیم ذخیره‌شده برند: ${unit === 'toman' ? 'تومان' : 'ریال'}`;
                } else {
                    badge.className = 'badge bg-light text-muted border font-monospace small';
                    badge.innerHTML = `پیش‌فرض دسته‌بندی: ${unit === 'toman' ? 'تومان' : 'ریال'}`;
                }
            }

            const profitBadge = document.getElementById('profitRuleBadge');
            if (profitBadge && rule.default_profit_percent) {
                profitBadge.textContent = `${rule.default_profit_percent}٪`;
            }
        }
    })
    .catch(err => {
        console.warn('Could not load brand rule:', err);
        if (badge) {
            badge.className = 'badge bg-light text-muted border font-monospace small';
            badge.textContent = 'ریال';
        }
    });
}

/**
 * ۹. ذخیره خودکار تنظیمات برند (واحد پول و درصد سود) در صورت فعال بودن تیک
 */
function persistBrandPricingRuleIfRequested() {
    const chk = document.getElementById('chkSaveBrandDefaultRule');
    if (!chk || !chk.checked) return;

    const selectBrand = document.getElementById('selectBrand');
    const brandId = selectBrand ? parseInt(selectBrand.value) : 0;
    if (!brandId) return;

    const selectCat = document.getElementById('selectCategory');
    const categoryId = selectCat && selectCat.value ? parseInt(selectCat.value) : 1;
    const profitInput = document.getElementById('inputProfitMargin');
    const profitPercent = profitInput ? parseFloat(profitInput.value) : 80;
    const unitRadio = document.querySelector('input[name="priceUnit"]:checked');
    const priceUnit = unitRadio ? unitRadio.value : 'rial';

    fetch(getApiUrl(), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-API-KEY': getApiKey() },
        body: JSON.stringify({
            action: 'save_rule',
            rule: {
                category_id: categoryId,
                brand_id: brandId,
                price_unit: priceUnit,
                default_profit_percent: profitPercent,
                pricing_model: 'percentage_markup',
                notes: `تنظیم پیش‌فرض ذخیره‌شده برند (${priceUnit === 'toman' ? 'تومان' : 'ریال'})`
            }
        })
    })
    .then(r => r.json())
    .then(res => {
        if (res.success) {
            const badge = document.getElementById('brandUnitSourceBadge');
            if (badge) {
                badge.className = 'badge bg-success-subtle text-success border border-success-subtle font-monospace small';
                badge.innerHTML = `<i class="bi bi-bookmark-check-fill me-1"></i>تنظیم ذخیره‌شده برند: ${priceUnit === 'toman' ? 'تومان' : 'ریال'}`;
            }
        }
    })
    .catch(e => console.warn('Failed to persist brand rule:', e));
}

/**
 * ۱۰. مدیریت پنجره مودال قوانین برندها
 */
function initBrandRulesModal() {
    const btnOpen = document.getElementById('btnOpenBrandRulesModal');
    const modalEl = document.getElementById('modalBrandPricingRules');
    const formSave = document.getElementById('formSaveBrandRule');
    const selectBrandInModal = document.getElementById('ruleModalSelectBrand');

    if (btnOpen && modalEl) {
        btnOpen.addEventListener('click', () => {
            // پر کردن لیست برندها در سلکت مودال
            if (selectBrandInModal && window.allBrandsList) {
                selectBrandInModal.innerHTML = '<option value="">-- انتخاب برند --</option>';
                window.allBrandsList.forEach(b => {
                    selectBrandInModal.innerHTML += `<option value="${b.id}">${escapeHtml(b.name)}</option>`;
                });
                // اگر برند در فرم مرحله ۱ انتخاب بود، همان را انتخاب پیش‌فرض بگذار
                const currBrand = document.getElementById('selectBrand')?.value;
                if (currBrand) selectBrandInModal.value = currBrand;
            }

            loadBrandPricingRulesTable();
            const bsModal = bootstrap.Modal.getOrCreateInstance(modalEl);
            bsModal.show();
        });
    }

    if (formSave) {
        formSave.addEventListener('submit', (e) => {
            e.preventDefault();
            const bId = selectBrandInModal ? selectBrandInModal.value : '';
            const unit = document.getElementById('ruleModalSelectUnit')?.value || 'rial';
            const profit = document.getElementById('ruleModalInputProfit')?.value || '80';
            const rounding = document.getElementById('ruleModalSelectRounding')?.value || 'ceil_1000';
            const catId = document.getElementById('selectCategory')?.value || 1;

            if (!bId) {
                alert('لطفاً برند مورد نظر را انتخاب نمایید.');
                return;
            }

            fetch(getApiUrl(), {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-API-KEY': getApiKey() },
                body: JSON.stringify({
                    action: 'save_rule',
                    rule: {
                        category_id: catId,
                        brand_id: bId,
                        price_unit: unit,
                        default_profit_percent: parseFloat(profit),
                        rounding_rule: rounding,
                        pricing_model: 'percentage_markup',
                        notes: `قانون دستی ثبت‌شده در مودال تنظیمات برندها`
                    }
                })
            })
            .then(r => r.json())
            .then(res => {
                if (res.success) {
                    alert('قانون قیمت‌گذاری برند با موفقیت ذخیره شد.');
                    loadBrandPricingRulesTable();

                    // اگر برند جاری همین بود، فرم مرحله ۱ را هم نوسازی کن
                    const currentSelectedBrand = document.getElementById('selectBrand')?.value;
                    if (currentSelectedBrand == bId) {
                        loadBrandPricingRule(bId, catId);
                    }
                } else {
                    alert(res.error || 'خطا در ذخیره قانون');
                }
            })
            .catch(err => alert('خطای ارتباط با سرور: ' + err.message));
        });
    }
}

/**
 * ۱۱. بارگذاری و نمایش جدول قوانین برندها در مودال
 */
function loadBrandPricingRulesTable() {
    const tbody = document.getElementById('tbodyBrandPricingRules');
    if (!tbody) return;

    tbody.innerHTML = '<tr><td colspan="9" class="text-muted py-3"><span class="spinner-border spinner-border-sm me-2"></span>در حال بارگذاری قوانین...</td></tr>';

    fetch(`${getApiUrl()}?action=get_rules`, {
        headers: { 'X-API-KEY': getApiKey() }
    })
    .then(r => r.json())
    .then(res => {
        if (!res.success || !res.rules) {
            tbody.innerHTML = '<tr><td colspan="9" class="text-danger py-3">خطا در دریافت قوانین</td></tr>';
            return;
        }

        tbody.innerHTML = '';
        if (res.rules.length === 0) {
            tbody.innerHTML = '<tr><td colspan="9" class="text-muted py-3">هیچ قانونی ثبت نشده است.</td></tr>';
            return;
        }

        res.rules.forEach((r, idx) => {
            const tr = document.createElement('tr');
            const isToman = (r.price_unit === 'toman');
            const unitBadge = isToman 
                ? '<span class="badge bg-success-subtle text-success border border-success fw-bold">تومان (مستقیم)</span>'
                : '<span class="badge bg-primary-subtle text-primary border border-primary fw-bold">ریال (÷ ۱۰)</span>';

            const roundingNames = {
                'ceil_1000': 'گرد به بالای ۱,۰۰۰ ت',
                'ceil_5000': 'گرد به بالای ۵,۰۰۰ ت',
                'ceil_10000': 'گرد به بالای ۱۰,۰۰۰ ت',
                'none': 'بدون رندسازی'
            };

            let levelLabel = 'پیش‌فرض سراسری';
            if (r.model_id) levelLabel = `استثنای مدل: ${escapeHtml(r.model_name || r.model_id)}`;
            else if (r.brand_id) levelLabel = `<span class="fw-bold text-dark">${escapeHtml(r.brand_name || 'برند ' + r.brand_id)}</span>`;
            else if (r.category_id) levelLabel = `پیش‌فرض دسته‌بندی: ${escapeHtml(r.category_name || r.category_id)}`;

            tr.innerHTML = `
                <td>${idx + 1}</td>
                <td class="text-start">${levelLabel}</td>
                <td>${escapeHtml(r.category_name || 'همه دسته‌ها')}</td>
                <td>${unitBadge}</td>
                <td class="font-monospace fw-bold">${r.default_profit_percent}٪</td>
                <td><span class="badge bg-light text-dark border">درصدی</span></td>
                <td class="small text-muted">${roundingNames[r.rounding_rule] || r.rounding_rule}</td>
                <td class="small text-muted text-truncate" style="max-width: 180px;">${escapeHtml(r.notes || '-')}</td>
                <td>
                    ${r.brand_id ? `
                        <button type="button" class="btn btn-xs btn-outline-primary py-0 px-2 btn-quick-switch-unit" 
                                data-rule-id="${r.id}" 
                                data-brand-id="${r.brand_id}" 
                                data-current-unit="${r.price_unit || 'rial'}" 
                                data-profit="${r.default_profit_percent || 80}"
                                data-cat-id="${r.category_id || 1}"
                                title="تغییر سریع واحد بین ریال و تومان">
                            <i class="bi bi-arrow-repeat me-1"></i>تغییر واحد
                        </button>
                    ` : '<span class="text-muted small">-</span>'}
                </td>
            `;
            tbody.appendChild(tr);
        });

        // افزودن رویداد دکمه تغییر سریع واحد
        tbody.querySelectorAll('.btn-quick-switch-unit').forEach(btn => {
            btn.addEventListener('click', () => {
                const rId = btn.getAttribute('data-rule-id');
                const bId = btn.getAttribute('data-brand-id');
                const catId = btn.getAttribute('data-cat-id');
                const currUnit = btn.getAttribute('data-current-unit');
                const profit = btn.getAttribute('data-profit');
                const nextUnit = (currUnit === 'toman') ? 'rial' : 'toman';

                fetch(getApiUrl(), {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-API-KEY': getApiKey() },
                    body: JSON.stringify({
                        action: 'save_rule',
                        rule: {
                            id: rId,
                            category_id: catId,
                            brand_id: bId,
                            price_unit: nextUnit,
                            default_profit_percent: parseFloat(profit),
                            pricing_model: 'percentage_markup',
                            notes: `تغییر سریع واحد به ${nextUnit === 'toman' ? 'تومان' : 'ریال'}`
                        }
                    })
                })
                .then(r => r.json())
                .then(res => {
                    if (res.success) {
                        loadBrandPricingRulesTable();
                        const currentSelectedBrand = document.getElementById('selectBrand')?.value;
                        if (currentSelectedBrand == bId) {
                            loadBrandPricingRule(bId, catId);
                        }
                    }
                });
            });
        });
    })
    .catch(err => {
        tbody.innerHTML = `<tr><td colspan="9" class="text-danger py-3">خطا در ارتباط با سرور: ${err.message}</td></tr>`;
    });
}
