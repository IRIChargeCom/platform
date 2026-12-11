// File: assets/js/wsc-discounts.js
jQuery(document).ready(function ($) {
    const ajaxUrl = wsc_discounts_vars.ajax_url;
    const nonce = wsc_discounts_vars.nonce;
    const today = wsc_discounts_vars.today;
    const defaultDays = parseInt(wsc_discounts_vars.default_days, 10) || 7;

    let currentItemsBySnappId = {};
    let lastSearchMode = 'sku'; // 'sku' | 'active'
    let currentVendorId = parseInt($('#wsc-active-vendor-select').val() || wsc_discounts_vars.initial_vendor_id || 1, 10) || 1;

    // ======================== توابع کمکی تاریخ و فرمت ========================

    function parseYmd(ymd) {
        if (!ymd || !/^\d{4}-\d{2}-\d{2}$/.test(ymd)) return null;
        const parts = ymd.split('-').map(Number);
        return Date.UTC(parts[0], parts[1] - 1, parts[2]);
    }

    function formatUtcYmd(ms) {
        const d = new Date(ms);
        const y = d.getUTCFullYear();
        const m = String(d.getUTCMonth() + 1).padStart(2, '0');
        const day = String(d.getUTCDate()).padStart(2, '0');
        return `${y}-${m}-${day}`;
    }

    function addDaysYmd(ymd, days) {
        const ms = parseYmd(ymd);
        if (ms === null) return '';
        const n = parseInt(days, 10);
        if (isNaN(n)) return ymd;
        return formatUtcYmd(ms + n * 86400000);
    }

    function diffDaysYmd(startYmd, endYmd) {
        const s = parseYmd(startYmd);
        const e = parseYmd(endYmd);
        if (s === null || e === null) return 0;
        return Math.round((e - s) / 86400000);
    }

    function toJalaliText(ymd) {
        const ms = parseYmd(ymd);
        if (ms === null) return '';
        try {
            return new Intl.DateTimeFormat('fa-IR-u-ca-persian', {
                year: 'numeric',
                month: 'long',
                day: 'numeric',
                timeZone: 'UTC'
            }).format(new Date(ms));
        } catch (err) {
            return ymd;
        }
    }

    function formatNumber(num) {
        const n = parseInt(num, 10) || 0;
        return n.toLocaleString('en-US');
    }

    function escapeHtml(str) {
        return String(str || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function syncCounters(data) {
        if (!data) return;
        if (typeof data.active_count !== 'undefined') {
            $('#wsc-active-discounts-count').text(formatNumber(data.active_count));
        }
        if (typeof data.expired_count !== 'undefined') {
            $('#wsc-expired-discount-count').text(formatNumber(data.expired_count));
        }
        if (typeof data.pending_count !== 'undefined') {
            const p = parseInt(data.pending_count, 10) || 0;
            $('#wsc-pending-alert-count').text(formatNumber(p));
            $('#wsc-tab-pending-count').text(formatNumber(p));
            $('#wsc-review-pending-count').text(formatNumber(p));
            $('.wsc-pending-sync-num').text(formatNumber(p));
            if (p > 0) {
                $('#wsc-pending-alert-badge, #wsc-tab-pending-count, .wsc-review-callout').show();
            } else {
                $('#wsc-pending-alert-badge, #wsc-tab-pending-count, .wsc-review-callout').hide();
            }
        }
        if (typeof data.approved_count !== 'undefined') {
            $('#wsc-review-approved-count').text(formatNumber(data.approved_count));
        }
        if (typeof data.pending_oos_count !== 'undefined') {
            $('#wsc-review-oos-count').text(formatNumber(data.pending_oos_count));
        }
    }

    function showNotice(message, type) {
        const $notice = $('#wsc-discount-notice');
        const cls = type === 'error' ? 'notice notice-error' : (type === 'warning' ? 'notice notice-warning' : 'notice notice-success');
        $notice
            .attr('class', cls)
            .html('<p>' + escapeHtml(message).replace(/\n/g, '<br>') + '</p>')
            .show();
    }

    function hideNotice() {
        $('#wsc-discount-notice').hide().empty();
    }

    function showPayloadDebug(payloadObj) {
        if (!payloadObj) return;
        $('#wsc-payload-debug-json').text(JSON.stringify(payloadObj, null, 2));
        $('#wsc-payload-debug-box').show();
    }

    // ======================== همگام‌سازی تاریخ‌های باکس گروهی ========================

    function refreshBulkJalaliHints() {
        $('#wsc-bulk-start-jalali').text(toJalaliText($('#wsc-bulk-start-at').val()));
        $('#wsc-bulk-end-jalali').text(toJalaliText($('#wsc-bulk-end-at').val()));
    }

    refreshBulkJalaliHints();

    $('#wsc-bulk-start-at, #wsc-bulk-days').on('input change', function () {
        const start = $('#wsc-bulk-start-at').val() || today;
        let days = parseInt($('#wsc-bulk-days').val(), 10);
        if (isNaN(days) || days < 0) days = 0;
        const end = addDaysYmd(start, days);
        if (end) {
            $('#wsc-bulk-end-at').val(end);
        }
        refreshBulkJalaliHints();
        syncBulkValuesToCheckedRows();
    });

    $('#wsc-bulk-end-at').on('input change', function () {
        const start = $('#wsc-bulk-start-at').val() || today;
        const end = $(this).val();
        if (end) {
            const diff = Math.max(0, diffDaysYmd(start, end));
            $('#wsc-bulk-days').val(diff);
        }
        refreshBulkJalaliHints();
        syncBulkValuesToCheckedRows();
    });

    $('#wsc-bulk-price-mode').on('change', function () {
        if ($(this).val() === 'percent') {
            $('#wsc-bulk-fixed-price-wrap').hide();
            $('#wsc-bulk-percent-wrap').show();
        } else {
            $('#wsc-bulk-percent-wrap').hide();
            $('#wsc-bulk-fixed-price-wrap').show();
        }
        syncBulkValuesToCheckedRows();
    });

    $('#wsc-bulk-stock-mode').on('change', function () {
        if ($(this).val() === 'custom') {
            $('#wsc-bulk-special-stock').show();
        } else {
            $('#wsc-bulk-special-stock').hide();
        }
        syncBulkValuesToCheckedRows();
    });

    $('#wsc-bulk-markup-percent, #wsc-bulk-special-price, #wsc-bulk-discount-percent, #wsc-bulk-special-stock').on('input change', function () {
        syncBulkValuesToCheckedRows();
    });

    function calcEffectiveBasePrice(basePrice, markupPercent) {
        const bp = parseInt(basePrice, 10) || 0;
        const mp = Math.max(0, parseFloat(markupPercent) || 0);
        if (bp <= 0 || mp <= 0) return bp;
        return Math.round(bp * (1 + mp / 100));
    }

    function getRowEffectiveBasePrice($row) {
        const basePrice = parseInt($row.data('base-price'), 10) || 0;
        const markupPercent = parseFloat($row.find('.wsc-row-markup-percent').val()) || 0;
        return calcEffectiveBasePrice(basePrice, markupPercent);
    }

    // ======================== رندر جدول نتایج ========================

    function getStatusBadgeHtml(status) {
        switch (status) {
            case 'active':
                return '<span class="wsc-status-badge wsc-status-active">تخفیف فعال</span>';
            case 'scheduled':
                return '<span class="wsc-status-badge wsc-status-scheduled">زمان‌بندی شده</span>';
            case 'expired':
                return '<span class="wsc-status-badge wsc-status-expired">منقضی شده</span>';
            default:
                return '<span class="wsc-status-badge wsc-status-none">بدون تخفیف</span>';
        }
    }

    function updateRowEffectivePrice($row) {
        const effPrice = getRowEffectiveBasePrice($row);
        $row.find('.wsc-row-effective-price-val').text(formatNumber(effPrice));
        updateRowPercentBadge($row);
    }

    function updateRowPercentBadge($row) {
        const effectiveBasePrice = getRowEffectiveBasePrice($row);
        const sp = parseInt($row.find('.wsc-row-special-price').val(), 10) || 0;
        const $badge = $row.find('.wsc-percent-badge');

        if (sp <= 0 || effectiveBasePrice <= 0) {
            $badge.hide().text('');
            return;
        }
        if (sp >= effectiveBasePrice) {
            $badge
                .css({ background: '#fee2e2', color: '#991b1b' })
                .text('باید کمتر از قیمت پایه در تخفیف باشد!')
                .show();
            return;
        }
        const pct = (((effectiveBasePrice - sp) / effectiveBasePrice) * 100).toFixed(1).replace(/\.0$/, '');
        $badge
            .css({ background: '#fef3c7', color: '#92400e' })
            .text(`${pct}٪ تخفیف`)
            .show();
    }

    function updateRowJalaliHints($row) {
        const s = $row.find('.wsc-row-start-at').val();
        const e = $row.find('.wsc-row-end-at').val();
        $row.find('.wsc-row-start-jalali').text(toJalaliText(s));
        $row.find('.wsc-row-end-jalali').text(toJalaliText(e));
    }

    function buildRowHtml(item) {
        const hasCurrentDiscount = (item.discount_status === 'active' || item.discount_status === 'scheduled') && item.special_price > 0;
        const rowMarkup = hasCurrentDiscount && parseFloat(item.markup_percent) > 0 ? parseFloat(item.markup_percent) : 0;
        const rowEffectiveBase = calcEffectiveBasePrice(item.base_price, rowMarkup);
        const rowSpecialPrice = hasCurrentDiscount ? item.special_price : '';
        const rowSpecialStock = (hasCurrentDiscount && item.special_price_stock > 0)
            ? item.special_price_stock
            : item.total_stock;

        const rowStart = (hasCurrentDiscount && item.special_price_start_at) ? item.special_price_start_at : today;
        const rowEnd = (hasCurrentDiscount && item.special_price_end_at)
            ? item.special_price_end_at
            : addDaysYmd(rowStart, defaultDays);
        const rowDays = Math.max(0, diffDaysYmd(rowStart, rowEnd));

        const titleHtml = item.wc_title
            ? (item.edit_url
                ? `<a href="${escapeHtml(item.edit_url)}" target="_blank" style="font-weight:600;">${escapeHtml(item.wc_title)}</a>`
                : `<strong>${escapeHtml(item.wc_title)}</strong>`)
            : `<span style="color:#64748b;">${escapeHtml(item.snapp_name || 'محصول اسنپ')}</span>`;

        const snappNameSub = (item.snapp_name && item.wc_title && item.snapp_name !== item.wc_title)
            ? `<div style="font-size:11px; color:#64748b; margin-top:3px;">اسنپ: ${escapeHtml(item.snapp_name)}</div>`
            : '';

        const fbsTag = item.is_fbs ? ' <span class="wsc-fbs-tag">امانی FBS</span>' : '';
        const orphanTag = item.wc_product_id <= 0 ? ' <span class="wsc-fbs-tag" style="background:#f1f5f9;color:#475569;border-color:#cbd5e1;">فقط در اسنپ</span>' : '';

        return `
            <tr data-snapp-id="${escapeHtml(item.snapp_id)}"
                data-sku="${escapeHtml(item.sku)}"
                data-base-price="${item.base_price}"
                data-total-stock="${item.total_stock}">
                <th scope="row" class="check-column" style="text-align:center;">
                    <input type="checkbox" class="wsc-row-checkbox" value="${escapeHtml(item.snapp_id)}" />
                </th>
                <td>
                    <div>
                        <span class="wsc-sku-code">${escapeHtml(item.sku)}</span>
                        ${fbsTag}${orphanTag}
                    </div>
                    <div style="margin-top:5px;">${titleHtml}</div>
                    ${snappNameSub}
                    <div style="margin-top:4px;">
                        <span class="wsc-snapp-id-code">Snapp ID: <code>${escapeHtml(item.snapp_id)}</code></span>
                    </div>
                </td>
                <td>
                    <div><strong>قیمت پایه اولیه:</strong> ${formatNumber(item.base_price)} <small>تومان</small></div>
                    <div class="wsc-markup-box">
                        <label>افزایش قیمت پایه (٪):</label>
                        <input type="number"
                               class="wsc-row-markup-percent ltr"
                               min="0"
                               max="500"
                               step="0.5"
                               value="${rowMarkup}" />
                        <div class="wsc-effective-price-line">
                            قیمت پایه در تخفیف: <span class="wsc-row-effective-price-val">${formatNumber(rowEffectiveBase)}</span> تومان
                        </div>
                    </div>
                    <div style="margin-top:5px;"><strong>موجودی کل:</strong> <span class="wsc-total-stock-val">${item.total_stock}</span></div>
                    <div style="margin-top:3px; font-size:11px; color:#64748b;">
                        اسنپ فعلی: ${formatNumber(item.snapp_price)} تومان | موجودی: ${item.snapp_stock}
                    </div>
                </td>
                <td>
                    <input type="number"
                           class="wsc-row-special-price ltr"
                           min="1"
                           step="1"
                           value="${escapeHtml(rowSpecialPrice)}"
                           placeholder="قیمت تخفیف (تومان)" />
                    <span class="wsc-percent-badge" style="display:none;"></span>
                </td>
                <td>
                    <input type="number"
                           class="wsc-row-special-stock ltr"
                           min="0"
                           max="${Math.max(0, item.total_stock)}"
                           step="1"
                           value="${escapeHtml(rowSpecialStock)}" />
                    <div style="font-size:11px; color:#64748b; margin-top:4px;">
                        پیش‌فرض کل موجودی: ${item.total_stock}
                    </div>
                </td>
                <td>
                    <div class="wsc-row-dates-grid">
                        <div>
                            <label>تاریخ شروع:</label>
                            <input type="date" class="wsc-row-start-at ltr" value="${escapeHtml(rowStart)}" />
                            <span class="wsc-jalali-hint wsc-row-start-jalali"></span>
                        </div>
                        <div>
                            <label>تعداد روز:</label>
                            <input type="number" class="wsc-row-days ltr" min="0" step="1" value="${rowDays}" />
                        </div>
                        <div class="wsc-date-pair">
                            <label>تاریخ پایان:</label>
                            <input type="date" class="wsc-row-end-at ltr" value="${escapeHtml(rowEnd)}" />
                            <span class="wsc-jalali-hint wsc-row-end-jalali"></span>
                        </div>
                    </div>
                </td>
                <td>
                    <div class="wsc-row-status-wrap">${getStatusBadgeHtml(item.discount_status)}</div>
                    <div class="wsc-row-actions">
                        <button type="button" class="button button-primary button-small wsc-row-apply-btn">
                            اعمال تخفیف
                        </button>
                        <button type="button" class="button button-small wsc-btn-danger wsc-row-remove-btn" ${hasCurrentDiscount ? '' : 'style="display:none;"'}>
                            حذف تخفیف
                        </button>
                    </div>
                    <div class="wsc-row-feedback"></div>
                </td>
            </tr>
        `;
    }

    function renderItems(items) {
        currentItemsBySnappId = {};
        const $tbody = $('#wsc-discount-tbody');
        $tbody.empty();

        $('#wsc-select-all-top, #wsc-select-all-bottom').prop('checked', false);

        if (!items || items.length === 0) {
            $('#wsc-discount-results-card').hide();
            $('#wsc-discount-bulk-card').hide();
            $('#wsc-discount-live-refresh-btn').hide();
            $('#wsc-discount-empty-state')
                .html('<p style="font-size:15px; margin:0; color:#b45309;">هیچ متغیری با این مشخصات در لیست اسنپ شاپ یافت نشد.</p>')
                .show();
            updateSelectedCounter();
            return;
        }

        $('#wsc-discount-empty-state').hide();
        $('#wsc-discount-bulk-card').show();
        $('#wsc-discount-results-card').show();
        $('#wsc-discount-live-refresh-btn').show();

        items.forEach(function (item) {
            currentItemsBySnappId[item.snapp_id] = item;
            $tbody.append(buildRowHtml(item));
        });

        $tbody.find('tr').each(function () {
            const $row = $(this);
            updateRowEffectivePrice($row);
            updateRowJalaliHints($row);
        });

        updateSelectedCounter();
    }

    // ======================== انتخاب و همگام‌سازی گروهی ========================

    function updateSelectedCounter() {
        const total = $('#wsc-discount-tbody .wsc-row-checkbox').length;
        const checked = $('#wsc-discount-tbody .wsc-row-checkbox:checked').length;
        $('#wsc-selected-counter').text(`${checked} از ${total} مورد انتخاب شده`);
        const allChecked = total > 0 && checked === total;
        $('#wsc-select-all-top, #wsc-select-all-bottom').prop('checked', allChecked);
    }

    function applyBulkToRow($row) {
        const basePrice = parseInt($row.data('base-price'), 10) || 0;
        const totalStock = parseInt($row.data('total-stock'), 10) || 0;

        const bulkMarkupRaw = $('#wsc-bulk-markup-percent').val();
        const bulkMarkup = bulkMarkupRaw === '' ? 0 : Math.max(0, parseFloat(bulkMarkupRaw) || 0);
        $row.find('.wsc-row-markup-percent').val(bulkMarkup);

        const effectiveBasePrice = calcEffectiveBasePrice(basePrice, bulkMarkup);
        $row.find('.wsc-row-effective-price-val').text(formatNumber(effectiveBasePrice));

        const priceMode = $('#wsc-bulk-price-mode').val();
        if (priceMode === 'fixed') {
            const bulkPrice = parseInt($('#wsc-bulk-special-price').val(), 10);
            if (!isNaN(bulkPrice) && bulkPrice > 0) {
                $row.find('.wsc-row-special-price').val(bulkPrice);
            }
        } else {
            const pct = parseFloat($('#wsc-bulk-discount-percent').val());
            if (!isNaN(pct) && pct > 0 && pct < 100 && effectiveBasePrice > 0) {
                const computed = Math.round(effectiveBasePrice * (1 - pct / 100));
                $row.find('.wsc-row-special-price').val(computed);
            }
        }

        const stockMode = $('#wsc-bulk-stock-mode').val();
        if (stockMode === 'custom') {
            const customStock = parseInt($('#wsc-bulk-special-stock').val(), 10);
            if (!isNaN(customStock) && customStock >= 0) {
                $row.find('.wsc-row-special-stock').val(customStock);
            }
        } else {
            $row.find('.wsc-row-special-stock').val(totalStock);
        }

        const bulkStart = $('#wsc-bulk-start-at').val();
        const bulkEnd = $('#wsc-bulk-end-at').val();
        const bulkDays = $('#wsc-bulk-days').val();

        if (bulkStart) $row.find('.wsc-row-start-at').val(bulkStart);
        if (bulkDays !== '') $row.find('.wsc-row-days').val(bulkDays);
        if (bulkEnd) $row.find('.wsc-row-end-at').val(bulkEnd);

        updateRowEffectivePrice($row);
        updateRowJalaliHints($row);
    }

    function syncBulkValuesToCheckedRows() {
        $('#wsc-discount-tbody .wsc-row-checkbox:checked').each(function () {
            applyBulkToRow($(this).closest('tr'));
        });
    }

    $('#wsc-select-all-top, #wsc-select-all-bottom').on('change', function () {
        const isChecked = $(this).is(':checked');
        $('#wsc-discount-tbody .wsc-row-checkbox').prop('checked', isChecked);
        if (isChecked) {
            syncBulkValuesToCheckedRows();
        }
        updateSelectedCounter();
    });

    $(document).on('change', '.wsc-row-checkbox', function () {
        if ($(this).is(':checked')) {
            const $row = $(this).closest('tr');
            const bulkPrice = parseInt($('#wsc-bulk-special-price').val(), 10);
            const bulkPct = parseFloat($('#wsc-bulk-discount-percent').val());
            const bulkMarkup = parseFloat($('#wsc-bulk-markup-percent').val()) || 0;
            const hasBulkPrice = ($('#wsc-bulk-price-mode').val() === 'fixed' && bulkPrice > 0) ||
                ($('#wsc-bulk-price-mode').val() === 'percent' && bulkPct > 0);
            if ((hasBulkPrice || bulkMarkup > 0) && !$row.find('.wsc-row-special-price').val()) {
                applyBulkToRow($row);
            }
        }
        updateSelectedCounter();
    });

    $('#wsc-bulk-fill-btn').on('click', function () {
        const $checked = $('#wsc-discount-tbody .wsc-row-checkbox:checked');
        if ($checked.length === 0) {
            alert('لطفاً ابتدا حداقل یک متغیر را انتخاب کنید یا گزینه «انتخاب همه» را بزنید.');
            return;
        }
        syncBulkValuesToCheckedRows();
    });

    // ======================== رویدادهای ویرایش درون‌ردیفی ========================

    $(document).on('input change', '.wsc-row-markup-percent', function () {
        updateRowEffectivePrice($(this).closest('tr'));
    });

    $(document).on('input change', '.wsc-row-special-price', function () {
        updateRowPercentBadge($(this).closest('tr'));
    });

    $(document).on('input change', '.wsc-row-start-at, .wsc-row-days', function () {
        const $row = $(this).closest('tr');
        const start = $row.find('.wsc-row-start-at').val() || today;
        let days = parseInt($row.find('.wsc-row-days').val(), 10);
        if (isNaN(days) || days < 0) days = 0;
        const end = addDaysYmd(start, days);
        if (end) {
            $row.find('.wsc-row-end-at').val(end);
        }
        updateRowJalaliHints($row);
    });

    $(document).on('input change', '.wsc-row-end-at', function () {
        const $row = $(this).closest('tr');
        const start = $row.find('.wsc-row-start-at').val() || today;
        const end = $(this).val();
        if (end) {
            const diff = Math.max(0, diffDaysYmd(start, end));
            $row.find('.wsc-row-days').val(diff);
        }
        updateRowJalaliHints($row);
    });

    // ======================== جستجو ========================

    function runSearch(modeArg) {
        hideNotice();
        const mode = modeArg === true ? 'active' : (modeArg === false || !modeArg ? 'all' : String(modeArg));
        const sku = $.trim($('#wsc-discount-sku-input').val());
        if (mode === 'all' && sku === '') {
            alert('لطفاً یک کد SKU نمونه (مثلاً ARF-25-11) وارد کنید.');
            $('#wsc-discount-sku-input').focus();
            return;
        }

        lastSearchMode = mode;
        const $spinner = $('#wsc-discount-search-spinner');
        $spinner.addClass('is-active');
        $('#wsc-discount-search-btn, #wsc-discount-show-active-btn, #wsc-discount-show-expired-btn').prop('disabled', true);

        $.post(ajaxUrl, {
            action: 'wsc_discount_search_sku',
            nonce: nonce,
            vendor_account_id: currentVendorId,
            sku: sku,
            filter_mode: mode
        }, function (response) {
            if (response && response.success && response.data) {
                syncCounters(response.data);
                renderItems(response.data.items || []);
            } else {
                showNotice(response?.data?.message || 'خطا در جستجوی محصولات.', 'error');
            }
        }).fail(function () {
            showNotice('خطا در ارتباط با سرور هنگام جستجو.', 'error');
        }).always(function () {
            $spinner.removeClass('is-active');
            $('#wsc-discount-search-btn, #wsc-discount-show-active-btn, #wsc-discount-show-expired-btn').prop('disabled', false);
        });
    }

    $('#wsc-discount-search-form').on('submit', function (e) {
        e.preventDefault();
        runSearch('all');
    });

    $('#wsc-discount-show-active-btn').on('click', function () {
        runSearch('active');
    });

    $('#wsc-discount-show-expired-btn').on('click', function () {
        runSearch('expired');
    });

    // ======================== استعلام لایو از اسنپ ========================

    $('#wsc-discount-live-refresh-btn').on('click', function () {
        const snappIds = Object.keys(currentItemsBySnappId);
        if (snappIds.length === 0) return;

        const $btn = $(this);
        const origText = $btn.text();
        $btn.prop('disabled', true).text('در حال استعلام از اسنپ...');

        $.post(ajaxUrl, {
            action: 'wsc_discount_live_refresh',
            nonce: nonce,
            snapp_ids: snappIds.slice(0, 50)
        }, function (response) {
            if (response && response.success && response.data) {
                showNotice(response.data.message, 'success');
                syncCounters(response.data);
                if (response.data.items) {
                    renderItems(response.data.items);
                }
            } else {
                showNotice(response?.data?.message || 'خطا در استعلام لایو از اسنپ شاپ.', 'error');
            }
        }).fail(function () {
            showNotice('خطا در ارتباط با سرور هنگام استعلام لایو.', 'error');
        }).always(function () {
            $btn.prop('disabled', false).text(origText);
        });
    });

    // ======================== اعمال تخفیف (تکی و گروهی) ========================

    function collectRowPayload($row) {
        const snappId = String($row.data('snapp-id'));
        const sku = String($row.data('sku'));
        const basePrice = parseInt($row.data('base-price'), 10) || 0;
        const markupPercent = Math.max(0, parseFloat($row.find('.wsc-row-markup-percent').val()) || 0);
        const effectiveBasePrice = calcEffectiveBasePrice(basePrice, markupPercent);
        const totalStock = parseInt($row.data('total-stock'), 10) || 0;
        const specialPrice = parseInt($row.find('.wsc-row-special-price').val(), 10) || 0;
        const stockRaw = $row.find('.wsc-row-special-stock').val();
        const specialStock = stockRaw === '' ? totalStock : parseInt(stockRaw, 10);
        const startAt = $row.find('.wsc-row-start-at').val();
        const endAt = $row.find('.wsc-row-end-at').val();

        return {
            snapp_id: snappId,
            sku: sku,
            base_price: basePrice,
            markup_percent: markupPercent,
            effective_base_price: effectiveBasePrice,
            total_stock: totalStock,
            special_price: specialPrice,
            special_price_stock: isNaN(specialStock) ? 0 : specialStock,
            special_price_start_at: startAt,
            special_price_end_at: endAt
        };
    }

    function validateRowPayload(item) {
        if (item.effective_base_price <= 0) {
            return 'قیمت پایه نامعتبر (صفر) است.';
        }
        if (item.special_price <= 0) {
            return 'قیمت تخفیف باید بزرگتر از صفر باشد.';
        }
        if (item.special_price >= item.effective_base_price) {
            return 'قیمت تخفیف باید کمتر از قیمت پایه در تخفیف باشد.';
        }
        if (item.total_stock <= 0) {
            return 'موجودی کل محصول صفر است.';
        }
        if (item.special_price_stock <= 0 || item.special_price_stock > item.total_stock) {
            return `موجودی در تخفیف باید بین ۱ تا ${item.total_stock} باشد.`;
        }
        if (!item.special_price_start_at || !item.special_price_end_at) {
            return 'تاریخ شروع و پایان الزامی است.';
        }
        if (item.special_price_end_at < item.special_price_start_at) {
            return 'تاریخ پایان نباید قبل از تاریخ شروع باشد.';
        }
        return '';
    }

    function applyDiscountsRequest(itemsToApply, $triggerBtn) {
        hideNotice();
        const validationErrors = [];

        itemsToApply.forEach(function (item) {
            const $row = $(`#wsc-discount-tbody tr[data-snapp-id="${item.snapp_id}"]`);
            const $fb = $row.find('.wsc-row-feedback');
            const err = validateRowPayload(item);
            if (err) {
                $fb.removeClass('is-ok').addClass('is-err').text(err);
                validationErrors.push(`${item.sku}: ${err}`);
            } else {
                $fb.removeClass('is-ok is-err').text('در حال ارسال...');
            }
        });

        if (validationErrors.length > 0) {
            showNotice('برخی فیلدها نیاز به اصلاح دارند:\n' + validationErrors.slice(0, 5).join('\n'), 'error');
            return;
        }

        const origText = $triggerBtn.text();
        $triggerBtn.prop('disabled', true).text('در حال ارسال به اسنپ...');
        $('#wsc-bulk-action-spinner').addClass('is-active');

        const apiItems = itemsToApply.map(function (it) {
            return {
                snapp_id: it.snapp_id,
                markup_percent: it.markup_percent,
                special_price: it.special_price,
                special_price_stock: it.special_price_stock,
                special_price_start_at: it.special_price_start_at,
                special_price_end_at: it.special_price_end_at
            };
        });

        $.post(ajaxUrl, {
            action: 'wsc_discount_apply',
            nonce: nonce,
            items: JSON.stringify(apiItems)
        }, function (response) {
            const data = response && response.data ? response.data : {};
            syncCounters(data);
            if (data.payload_sent) {
                showPayloadDebug(data.payload_sent);
            }

            if (Array.isArray(data.results)) {
                data.results.forEach(function (res) {
                    const $row = $(`#wsc-discount-tbody tr[data-snapp-id="${res.snapp_id}"]`);
                    const $fb = $row.find('.wsc-row-feedback');
                    if (res.status === 'success') {
                        $fb.removeClass('is-err').addClass('is-ok').text('✓ ' + res.message);
                        const newStatus = (res.special_price_start_at && res.special_price_start_at > today) ? 'scheduled' : 'active';
                        $row.find('.wsc-row-status-wrap').html(getStatusBadgeHtml(newStatus));
                        $row.find('.wsc-row-remove-btn').show();
                    } else {
                        $fb.removeClass('is-ok').addClass('is-err').text('✗ ' + res.message);
                    }
                });
            }

            showNotice(data.message || (response.success ? 'عملیات انجام شد.' : 'خطا در اعمال تخفیف.'), response && response.success ? 'success' : 'error');
        }).fail(function () {
            showNotice('خطا در ارتباط با سرور هنگام اعمال تخفیف.', 'error');
        }).always(function () {
            $triggerBtn.prop('disabled', false).text(origText);
            $('#wsc-bulk-action-spinner').removeClass('is-active');
        });
    }

    $(document).on('click', '.wsc-row-apply-btn', function () {
        const $btn = $(this);
        const $row = $btn.closest('tr');
        const payload = collectRowPayload($row);
        applyDiscountsRequest([payload], $btn);
    });

    $('#wsc-bulk-apply-btn').on('click', function () {
        const $checked = $('#wsc-discount-tbody .wsc-row-checkbox:checked');
        if ($checked.length === 0) {
            alert('لطفاً حداقل یک متغیر را انتخاب کنید یا گزینه «انتخاب همه» را بزنید.');
            return;
        }

        // اگر کاربر فیلد گروهی را پر کرده ولی ردیف‌ها هنوز قیمت خالی دارند، خودکار پر کن
        $checked.each(function () {
            const $row = $(this).closest('tr');
            if (!$row.find('.wsc-row-special-price').val()) {
                applyBulkToRow($row);
            }
        });

        const items = [];
        $checked.each(function () {
            items.push(collectRowPayload($(this).closest('tr')));
        });

        if (!confirm(`آیا از اعمال تخفیف روی ${items.length} متغیر انتخاب‌شده در اسنپ شاپ اطمینان دارید؟`)) {
            return;
        }

        applyDiscountsRequest(items, $(this));
    });

    // ======================== حذف تخفیف (تکی و گروهی) ========================

    function removeDiscountsRequest(snappIds, $triggerBtn) {
        hideNotice();
        const origText = $triggerBtn.text();
        $triggerBtn.prop('disabled', true).text('در حال حذف...');
        $('#wsc-bulk-action-spinner').addClass('is-active');

        $.post(ajaxUrl, {
            action: 'wsc_discount_remove',
            nonce: nonce,
            snapp_ids: snappIds
        }, function (response) {
            const data = response && response.data ? response.data : {};
            syncCounters(data);
            if (data.payload_sent) {
                showPayloadDebug(data.payload_sent);
            }

            if (Array.isArray(data.results)) {
                data.results.forEach(function (res) {
                    const $row = $(`#wsc-discount-tbody tr[data-snapp-id="${res.snapp_id}"]`);
                    const $fb = $row.find('.wsc-row-feedback');
                    if (res.status === 'success') {
                        const totalStock = parseInt($row.data('total-stock'), 10) || 0;
                        $row.find('.wsc-row-markup-percent').val(0);
                        $row.find('.wsc-row-special-price').val('');
                        $row.find('.wsc-row-special-stock').val(totalStock);
                        $row.find('.wsc-row-start-at').val(today);
                        $row.find('.wsc-row-days').val(defaultDays);
                        $row.find('.wsc-row-end-at').val(addDaysYmd(today, defaultDays));
                        updateRowEffectivePrice($row);
                        updateRowJalaliHints($row);
                        $row.find('.wsc-row-status-wrap').html(getStatusBadgeHtml('none'));
                        $row.find('.wsc-row-remove-btn').hide();
                        $fb.removeClass('is-err').addClass('is-ok').text('✓ ' + res.message);
                    } else {
                        $fb.removeClass('is-ok').addClass('is-err').text('✗ ' + res.message);
                    }
                });
            }

            showNotice(data.message || (response.success ? 'تخفیف حذف شد.' : 'خطا در حذف تخفیف.'), response && response.success ? 'success' : 'error');
        }).fail(function () {
            showNotice('خطا در ارتباط با سرور هنگام حذف تخفیف.', 'error');
        }).always(function () {
            $triggerBtn.prop('disabled', false).text(origText);
            $('#wsc-bulk-action-spinner').removeClass('is-active');
        });
    }

    $(document).on('click', '.wsc-row-remove-btn', function () {
        const $btn = $(this);
        const $row = $btn.closest('tr');
        const snappId = String($row.data('snapp-id'));
        const sku = String($row.data('sku'));
        if (!confirm(`آیا از حذف تخفیف محصول ${sku} از اسنپ شاپ اطمینان دارید؟`)) {
            return;
        }
        removeDiscountsRequest([snappId], $btn);
    });

    $('#wsc-bulk-remove-btn').on('click', function () {
        const snappIds = [];
        $('#wsc-discount-tbody .wsc-row-checkbox:checked').each(function () {
            snappIds.push(String($(this).val()));
        });
        if (snappIds.length === 0) {
            alert('لطفاً حداقل یک مورد را انتخاب کنید.');
            return;
        }
        if (!confirm(`آیا از حذف تخفیف ${snappIds.length} مورد انتخاب‌شده اطمینان دارید؟`)) {
            return;
        }
        removeDiscountsRequest(snappIds, $(this));
    });

    // اجرای جستجوی خودکار در صورت وجود پارامتر sku در URL
    if ($.trim($('#wsc-discount-sku-input').val()) !== '') {
        runSearch(false);
    }

    // ======================== تب دوم: بررسی تخفیف‌ها و قیمت‌های بیش از حد مجاز ========================

    let currentReviewStatus = 'pending';
    let reviewLoadedOnce = false;

    function switchTab(tabName) {
        hideNotice();
        $('.wsc-discounts-tabs .nav-tab').removeClass('nav-tab-active');
        $(`.wsc-discounts-tabs .nav-tab[data-tab="${tabName}"]`).addClass('nav-tab-active');
        $('.wsc-tab-panel').hide();
        $(`#wsc-tab-${tabName}`).show();

        if (window.history && window.history.replaceState) {
            try {
                const url = new URL(window.location.href);
                url.searchParams.set('tab', tabName);
                window.history.replaceState({}, '', url.toString());
            } catch (err) {
                // ignore URL update failures
            }
        }

        if (tabName === 'review' && !reviewLoadedOnce) {
            loadExcessiveList();
        }
        if (tabName === 'buybox' && !buyboxLoadedOnce) {
            loadBuyBoxMonitor();
        }
    }

    $('.wsc-discounts-tabs .nav-tab').on('click', function (e) {
        e.preventDefault();
        switchTab($(this).data('tab'));
    });

    $(document).on('click', '.wsc-goto-review-btn', function () {
        switchTab('review');
    });

    function updateReviewSelectedCounter() {
        const total = $('#wsc-review-tbody .wsc-review-checkbox').length;
        const checked = $('#wsc-review-tbody .wsc-review-checkbox:checked').length;
        $('#wsc-review-selected-counter').text(`${checked} از ${total} مورد انتخاب شده`);
        $('#wsc-review-select-all-top').prop('checked', total > 0 && checked === total);
    }

    function getAlertReasonBadge(item) {
        if (item.alert_reason === 'wc_price_changed') {
            return '<span class="wsc-status-badge wsc-status-expired">تغییر قیمت پایه در ووکامرس (نیاز به تایید مجدد)</span>';
        }
        if (item.alert_reason === 'underpriced_base') {
            return '<span class="wsc-status-badge wsc-status-expired">خطای قیمت پایه اسنپ (زیر قیمت پایه)</span>';
        }
        if (item.alert_reason === 'both_underpriced_and_discount') {
            return '<span class="wsc-status-badge wsc-status-expired">قیمت پایه پایین + تخفیف فعال</span>';
        }
        return '<span class="wsc-status-badge" style="background:#fef3c7;color:#92400e;border:1px solid #fde68a;">تخفیف بیش از حد مجاز</span>';
    }

    function buildReviewRowHtml(item) {
        const titleHtml = item.wc_title
            ? (item.edit_url
                ? `<a href="${escapeHtml(item.edit_url)}" target="_blank" style="font-weight:600;">${escapeHtml(item.wc_title)}</a>`
                : `<strong>${escapeHtml(item.wc_title)}</strong>`)
            : `<span style="color:#64748b;">${escapeHtml(item.snapp_name || 'محصول')}</span>`;

        const snappNameSub = (item.snapp_name && item.wc_title && item.snapp_name !== item.wc_title)
            ? `<div style="font-size:11px; color:#64748b; margin-top:3px;">اسنپ: ${escapeHtml(item.snapp_name)}</div>`
            : '';

        const priceSourceNote = item.wc_manual_price > 0
            ? `<span style="font-size:11px; color:#0369a1;">قیمت دستی اسنپ: ${formatNumber(item.wc_manual_price)} تومان</span>`
            : `<span style="font-size:11px; color:#64748b;">فروش ووکامرس: ${formatNumber(item.wc_raw_price)} تومان</span>`;

        const snappBaseWarning = (item.snapp_price > 0 && item.snapp_price < item.expected_base_price)
            ? `<span style="color:#b91c1c; font-weight:700;">${formatNumber(item.snapp_price)} تومان</span>`
            : `<span>${formatNumber(item.snapp_price)} تومان</span>`;

        const discountDetails = item.has_active_discount && item.special_price > 0
            ? `<div style="margin-top:4px; color:#b91c1c;">
                   <strong>قیمت تخفیف اسنپ:</strong> ${formatNumber(item.special_price)} تومان
                   <div style="font-size:11px; color:#64748b;">
                       موجودی تخفیف: ${item.special_price_stock} | از ${escapeHtml(item.special_price_start_at || '-')} تا ${escapeHtml(item.special_price_end_at || '-')}
                   </div>
               </div>`
            : `<div style="margin-top:4px; font-size:11px; color:#64748b;">بدون کمپین تخفیف (قیمت پایه پایین است)</div>`;

        const diffAmount = Math.max(0, item.expected_base_price - item.effective_snapp_price);
        const pctStr = Number(item.drop_percent || 0).toFixed(1).replace(/\.0$/, '');

        const actionButtons = currentReviewStatus === 'approved'
            ? `<button type="button" class="button button-small wsc-btn-danger wsc-review-fix-btn">
                   🔧 اصلاح (بازگشت به قیمت اصلی)
               </button>
               <button type="button" class="button button-small wsc-review-revoke-btn">
                   ↩️ لغو تایید استثنا
               </button>`
            : `<button type="button" class="button button-small wsc-btn-danger wsc-review-fix-btn">
                   🔧 اصلاح (بازگشت به قیمت اصلی)
               </button>
               <button type="button" class="button button-primary button-small wsc-review-approve-btn">
                   ✅ تایید (استثنا)
               </button>`;

        return `
            <tr data-snapp-id="${escapeHtml(item.snapp_id)}" data-sku="${escapeHtml(item.sku)}">
                <th scope="row" class="check-column" style="text-align:center;">
                    <input type="checkbox" class="wsc-review-checkbox" value="${escapeHtml(item.snapp_id)}" />
                </th>
                <td>
                    <div><span class="wsc-sku-code">${escapeHtml(item.sku)}</span></div>
                    <div style="margin-top:5px;">${titleHtml}</div>
                    ${snappNameSub}
                    <div style="margin-top:4px;">
                        <span class="wsc-snapp-id-code">Snapp ID: <code>${escapeHtml(item.snapp_id)}</code></span>
                    </div>
                </td>
                <td>
                    <div>${priceSourceNote}</div>
                    <div style="margin-top:6px; font-size:13px;">
                        <strong>قیمت پایه اسنپ مورد انتظار:</strong><br>
                        <span style="color:#065f46; font-weight:700;">${formatNumber(item.expected_base_price)} تومان</span>
                    </div>
                </td>
                <td>
                    <div>${getAlertReasonBadge(item)}</div>
                    <div><strong>قیمت پایه فعلی اسنپ:</strong> ${snappBaseWarning}</div>
                    ${discountDetails}
                    <div style="font-size:11px; color:#64748b; margin-top:3px;">موجودی اسنپ: <strong>${item.snapp_stock}</strong> | موجودی ووکامرس: <strong>${typeof item.wc_stock !== 'undefined' ? item.wc_stock : 0}</strong></div>
                </td>
                <td>
                    <span class="wsc-drop-badge">${pctStr}٪ زیر قیمت پایه</span>
                    <div style="font-size:11px; color:#991b1b; margin-top:6px;">
                        قیمت مؤثر فعلی: <strong>${formatNumber(item.effective_snapp_price)}</strong> تومان<br>
                        اختلاف: ${formatNumber(diffAmount)} تومان
                    </div>
                </td>
                <td>
                    <div class="wsc-row-actions">
                        ${actionButtons}
                    </div>
                    <div class="wsc-row-feedback"></div>
                </td>
            </tr>
        `;
    }

    function renderExcessiveList(items, thresholdPercent) {
        const $tbody = $('#wsc-review-tbody');
        $tbody.empty();
        $('#wsc-review-select-all-top').prop('checked', false);

        if (currentReviewStatus === 'approved') {
            $('#wsc-review-bulk-approve-btn').hide();
            $('#wsc-review-bulk-revoke-btn').show();
        } else {
            $('#wsc-review-bulk-revoke-btn').hide();
            $('#wsc-review-bulk-approve-btn').show();
        }

        if (!items || items.length === 0) {
            $('#wsc-review-results-card').hide();
            $('#wsc-review-bulk-bar').hide();
            const emptyMsg = currentReviewStatus === 'approved'
                ? 'هیچ مورد تاییدشده‌ای (استثنا) وجود ندارد.'
                : `همه محصولات سالم هستند! هیچ محصولی با بیش از ${thresholdPercent}٪ افت قیمت یا تخفیف نسبت به قیمت پایه یافت نشد.`;
            $('#wsc-review-empty-state p').text(emptyMsg);
            $('#wsc-review-empty-state').show();
            updateReviewSelectedCounter();
            return;
        }

        $('#wsc-review-empty-state').hide();
        $('#wsc-review-bulk-bar').show();
        $('#wsc-review-results-card').show();

        items.forEach(function (item) {
            $tbody.append(buildReviewRowHtml(item));
        });

        updateReviewSelectedCounter();
    }

    function loadExcessiveList() {
        reviewLoadedOnce = true;
        const search = $.trim($('#wsc-review-search-input').val());
        const includeOos = $('#wsc-review-include-oos').is(':checked') ? 1 : 0;
        $('#wsc-review-spinner').addClass('is-active');
        $('#wsc-review-refresh-btn').prop('disabled', true);

        $.post(ajaxUrl, {
            action: 'wsc_discount_get_excessive',
            nonce: nonce,
            vendor_account_id: currentVendorId,
            status: currentReviewStatus,
            search: search,
            include_out_of_stock: includeOos
        }, function (response) {
            if (response && response.success && response.data) {
                syncCounters(response.data);
                renderExcessiveList(response.data.items || [], response.data.threshold_percent || 10);
            } else {
                showNotice(response?.data?.message || 'خطا در دریافت لیست بررسی تخفیف‌ها.', 'error');
            }
        }).fail(function () {
            showNotice('خطا در ارتباط با سرور هنگام دریافت لیست بررسی.', 'error');
        }).always(function () {
            $('#wsc-review-spinner').removeClass('is-active');
            $('#wsc-review-refresh-btn').prop('disabled', false);
        });
    }

    $('.wsc-review-filter-btn').on('click', function () {
        currentReviewStatus = $(this).data('status');
        $('.wsc-review-filter-btn').removeClass('button-primary');
        $(this).addClass('button-primary');
        loadExcessiveList();
    });

    $('#wsc-review-refresh-btn, #wsc-review-include-oos').on('click change', function (e) {
        if (this.id === 'wsc-review-include-oos' && e.type === 'click') {
            return;
        }
        loadExcessiveList();
    });

    $('#wsc-review-search-input').on('keypress', function (e) {
        if (e.which === 13) {
            e.preventDefault();
            loadExcessiveList();
        }
    });

    $('#wsc-review-select-all-top').on('change', function () {
        $('#wsc-review-tbody .wsc-review-checkbox').prop('checked', $(this).is(':checked'));
        updateReviewSelectedCounter();
    });

    $(document).on('change', '.wsc-review-checkbox', function () {
        updateReviewSelectedCounter();
    });

    function fixExcessiveItems(snappIds, $triggerBtn) {
        hideNotice();
        const origText = $triggerBtn.text();
        $triggerBtn.prop('disabled', true).text('در حال اصلاح...');
        $('#wsc-review-spinner').addClass('is-active');

        $.post(ajaxUrl, {
            action: 'wsc_discount_remove',
            nonce: nonce,
            snapp_ids: snappIds
        }, function (response) {
            const data = response && response.data ? response.data : {};
            syncCounters(data);
            if (data.payload_sent) {
                showPayloadDebug(data.payload_sent);
            }

            if (Array.isArray(data.results)) {
                data.results.forEach(function (res) {
                    const $row = $(`#wsc-review-tbody tr[data-snapp-id="${res.snapp_id}"]`);
                    if (res.status === 'success') {
                        $row.fadeOut(250, function () {
                            $(this).remove();
                            updateReviewSelectedCounter();
                            if ($('#wsc-review-tbody tr').length === 0) {
                                loadExcessiveList();
                            }
                        });
                    } else {
                        $row.find('.wsc-row-feedback').removeClass('is-ok').addClass('is-err').text('✗ ' + res.message);
                    }
                });
            }

            showNotice(
                data.message || (response && response.success ? 'قیمت اصلی ووکامرس در اسنپ بازگردانده شد.' : 'خطا در اصلاح محصول.'),
                response && response.success ? 'success' : 'error'
            );
        }).fail(function () {
            showNotice('خطا در ارتباط با سرور هنگام اصلاح قیمت.', 'error');
        }).always(function () {
            $triggerBtn.prop('disabled', false).text(origText);
            $('#wsc-review-spinner').removeClass('is-active');
        });
    }

    function setExceptionApproval(snappIds, approve, $triggerBtn) {
        hideNotice();
        const origText = $triggerBtn.text();
        $triggerBtn.prop('disabled', true).text('در حال ثبت...');
        $('#wsc-review-spinner').addClass('is-active');

        $.post(ajaxUrl, {
            action: 'wsc_discount_approve_exception',
            nonce: nonce,
            snapp_ids: snappIds,
            approve: approve ? 1 : 0
        }, function (response) {
            const data = response && response.data ? response.data : {};
            syncCounters(data);

            if (response && response.success) {
                snappIds.forEach(function (sid) {
                    $(`#wsc-review-tbody tr[data-snapp-id="${sid}"]`).fadeOut(220, function () {
                        $(this).remove();
                        updateReviewSelectedCounter();
                        if ($('#wsc-review-tbody tr').length === 0) {
                            loadExcessiveList();
                        }
                    });
                });
                showNotice(data.message || 'وضعیت استثنا ثبت شد.', 'success');
            } else {
                showNotice(data.message || 'خطا در ثبت استثنا.', 'error');
            }
        }).fail(function () {
            showNotice('خطا در ارتباط با سرور.', 'error');
        }).always(function () {
            $triggerBtn.prop('disabled', false).text(origText);
            $('#wsc-review-spinner').removeClass('is-active');
        });
    }

    $(document).on('click', '.wsc-review-fix-btn', function () {
        const $btn = $(this);
        const $row = $btn.closest('tr');
        const sid = String($row.data('snapp-id'));
        const sku = String($row.data('sku'));
        if (!confirm(`آیا از اصلاح محصول ${sku} اطمینان دارید؟ تخفیف فعلی از اسنپ حذف شده و قیمت پایه اصلی ووکامرس جایگزین می‌شود.`)) {
            return;
        }
        fixExcessiveItems([sid], $btn);
    });

    $(document).on('click', '.wsc-review-approve-btn', function () {
        const $btn = $(this);
        const $row = $btn.closest('tr');
        const sid = String($row.data('snapp-id'));
        setExceptionApproval([sid], true, $btn);
    });

    $(document).on('click', '.wsc-review-revoke-btn', function () {
        const $btn = $(this);
        const $row = $btn.closest('tr');
        const sid = String($row.data('snapp-id'));
        setExceptionApproval([sid], false, $btn);
    });

    $('#wsc-review-bulk-fix-btn').on('click', function () {
        const snappIds = [];
        $('#wsc-review-tbody .wsc-review-checkbox:checked').each(function () {
            snappIds.push(String($(this).val()));
        });
        if (snappIds.length === 0) {
            alert('لطفاً حداقل یک مورد را انتخاب کنید.');
            return;
        }
        if (!confirm(`آیا از اصلاح ${snappIds.length} مورد انتخاب‌شده و بازگردانی آن‌ها به قیمت پایه اصلی اطمینان دارید؟`)) {
            return;
        }
        fixExcessiveItems(snappIds, $(this));
    });

    $('#wsc-review-bulk-approve-btn').on('click', function () {
        const snappIds = [];
        $('#wsc-review-tbody .wsc-review-checkbox:checked').each(function () {
            snappIds.push(String($(this).val()));
        });
        if (snappIds.length === 0) {
            alert('لطفاً حداقل یک مورد را انتخاب کنید.');
            return;
        }
        setExceptionApproval(snappIds, true, $(this));
    });

    $('#wsc-review-bulk-revoke-btn').on('click', function () {
        const snappIds = [];
        $('#wsc-review-tbody .wsc-review-checkbox:checked').each(function () {
            snappIds.push(String($(this).val()));
        });
        if (snappIds.length === 0) {
            alert('لطفاً حداقل یک مورد را انتخاب کنید.');
            return;
        }
        setExceptionApproval(snappIds, false, $(this));
    });

    // ======================== تب سوم: رصد بای باکس رقبا و کف سود ========================

    let buyboxLoadedOnce = false;
    let buyboxScanning = false;
    let buyboxStopRequested = false;

    function getBuyBoxStatusBadge(item) {
        let html = '';
        if (item.bb_status === 'winner') {
            const sibNote = (!item.is_buy_box && item.parent_has_winner)
                ? '<div style="font-size:10px; color:#15803d;">(برنده از طریق سایز هم‌گروه)</div>'
                : '';
            html += '<span class="wsc-status-badge wsc-status-active">✅ برنده بای باکس</span>' + sibNote;
        } else if (item.bb_status === 'self_panel_won') {
            html += '<span class="wsc-status-badge wsc-status-active">🏪 برنده در پنل دیگر شما (بدون رقابت)</span>';
        } else if (item.bb_status === 'tied_losing') {
            html += '<span class="wsc-status-badge wsc-status-scheduled">🤝 هم‌قیمت با رقیب</span>';
        } else if (item.bb_status === 'losing_clear' && item.can_compete) {
            html += '<span class="wsc-status-badge" style="background:#dbeafe;color:#1e40af;border:1px solid #93c5fd;">⚡ بازنده (قابل رقابت)</span>';
        } else if (item.bb_status === 'losing_clear') {
            html += '<span class="wsc-status-badge wsc-status-expired">🛑 بازنده (زیر کف سود)</span>';
        } else {
            html += '<span class="wsc-status-badge wsc-status-none">بدون بای باکس</span>';
        }

        if (item.is_blacklist) {
            html += '<div style="margin-top:4px;"><span class="wsc-status-badge wsc-status-expired">⛔ بلک‌لیست سقف قیمت</span></div>';
        }
        return html;
    }

    function updateBuyBoxStats(stats) {
        if (!stats) return;
        $('#wsc-bb-stat-scanned').text(formatNumber(stats.scanned_total || 0));
        $('#wsc-bb-stat-winners').text(formatNumber(stats.winners || 0));
        $('#wsc-bb-stat-self-won').text(formatNumber(stats.self_panel_won || 0));
        $('#wsc-bb-stat-losing-prof').text(formatNumber(stats.losing_profitable || 0));
        $('#wsc-bb-stat-losing-unprof').text(formatNumber(stats.losing_unprofitable || 0));
        $('#wsc-bb-stat-tied').text(formatNumber(stats.tied || 0));
        $('#wsc-bb-stat-blacklist').text(formatNumber(stats.blacklisted || 0));
        if (stats.last_scan_at) {
            $('#wsc-bb-last-scan').text('آخرین اسکن: ' + stats.last_scan_at);
        }
    }

    function formatProfitHtml(profitVal) {
        if (profitVal === null || typeof profitVal === 'undefined') {
            return '<span style="color:#94a3b8;">نامشخص (بدون قیمت خرید)</span>';
        }
        const n = parseInt(profitVal, 10) || 0;
        const color = n >= 0 ? '#15803d' : '#b91c1c';
        const sign = n > 0 ? '+' : '';
        return `<strong class="ltr" style="color:${color};">${sign}${formatNumber(n)} ت</strong>`;
    }

    function buildBuyBoxRowHtml(item) {
        const titleHtml = item.wc_title
            ? (item.edit_url
                ? `<a href="${escapeHtml(item.edit_url)}" target="_blank" style="font-weight:600;">${escapeHtml(item.wc_title)}</a>`
                : `<strong>${escapeHtml(item.wc_title)}</strong>`)
            : `<span style="color:#64748b;">${escapeHtml(item.snapp_name || 'محصول')}</span>`;

        const diffText = item.buy_box_price > 0 && item.diff_to_buybox !== 0
            ? (item.diff_to_buybox > 0
                ? `<div style="font-size:11px; color:#b91c1c; margin-top:3px;">+${formatNumber(item.diff_to_buybox)} ت گران‌تر از رقیب</div>`
                : `<div style="font-size:11px; color:#15803d; margin-top:3px;">${formatNumber(Math.abs(item.diff_to_buybox))} ت ارزان‌تر</div>`)
            : '';

        const refHtml = item.reference_price > 0
            ? `<div style="font-size:11px; color:#475569; margin-top:3px;">سقف مرجع اسنپ: <strong class="ltr">${formatNumber(item.reference_price)}</strong> ت</div>`
            : '';

        const discLine = item.has_active_discount
            ? `<div style="font-size:11px; color:#15803d; margin-top:2px;">تخفیف فعال روی پایه <span class="ltr">${formatNumber(item.snapp_price)}</span> ت</div>`
            : `<div style="font-size:11px; color:#64748b; margin-top:2px;">پایه مورد انتظار WC: <span class="ltr">${formatNumber(item.expected_base_price)}</span> ت</div>`;

        const costLine = item.purchase_price > 0
            ? `<div>خرید: <strong class="ltr">${formatNumber(item.purchase_price)}</strong> ت ${item.is_pezhvak ? '<span class="wsc-fbs-tag">پژواک</span>' : ''}</div>
               <div style="font-size:11px; color:#475569; margin-top:2px;">بهای موثر: <span class="ltr">${formatNumber(item.effective_cost)}</span> ت</div>
               <div style="font-size:12px; color:#1d4ed8; margin-top:3px;">کف ایمن: <strong class="ltr">${formatNumber(item.min_safe_price)}</strong> ت</div>
               <div style="font-size:11px; margin-top:2px;">سود خالص فعلی: ${formatProfitHtml(item.profit_at_current)}</div>`
            : '<div style="color:#b45309; font-size:12px;">قیمت خرید در دافیر ثبت نشده</div>';

        const isLocked = !!item.auto_reprice_locked;
        const lockBtnHtml = `<button type="button" class="button button-small wsc-bb-toggle-lock-btn" data-snapp-id="${escapeHtml(item.snapp_id)}" data-locked="${isLocked ? 1 : 0}" style="${isLocked ? 'background:#fee2e2;color:#991b1b;border-color:#fca5a5;' : ''}">${isLocked ? '🔒 قفل‌شده (رفع قفل)' : '🔓 معاف از رپرایس خودکار'}</button>`;
        const lastRepriceHtml = item.last_reprice_note
            ? `<div style="font-size:10px; color:#475569; margin-top:4px;">آخرین پله خودکار: ${escapeHtml(item.last_reprice_note)}</div>`
            : '';

        let suggestionHtml = '';
        if (item.can_compete && item.suggested_price > 0) {
            const canQuickDiscount = item.expected_base_price > 0 && item.suggested_price < item.expected_base_price;
            suggestionHtml = `
                <div style="background:#f0fdf4; border:1px solid #bbf7d0; border-radius:6px; padding:7px; margin-bottom:6px;">
                    <div style="font-size:12px; color:#166534; font-weight:600;">پیشنهاد: <span class="ltr">${formatNumber(item.suggested_price)}</span> ت</div>
                    <div style="font-size:11px; color:#334155; margin-top:2px;">سود خالص پس از رقابت: ${formatProfitHtml(item.profit_at_suggested)}</div>
                </div>
                <div class="wsc-row-actions">
                    ${canQuickDiscount ? `<button type="button" class="button button-primary button-small wsc-bb-apply-suggested-btn" data-snapp-id="${escapeHtml(item.snapp_id)}" data-sku="${escapeHtml(item.sku)}" data-suggested="${item.suggested_price}" data-stock="${item.wc_stock > 0 ? item.wc_stock : item.snapp_stock}">⚡ اعمال تخفیف ۷روزه (${formatNumber(item.suggested_price)})</button>` : ''}
                    <button type="button" class="button button-small wsc-bb-goto-apply-btn" data-sku="${escapeHtml(item.sku)}" data-suggested="${item.suggested_price}">🔍 تنظیم در تب تخفیف</button>
                    ${lockBtnHtml}
                </div>
                ${lastRepriceHtml}
            `;
        } else if (item.bb_status === 'losing_clear' && !item.can_compete) {
            suggestionHtml = `
                <div style="background:#fef2f2; border:1px solid #fecaca; border-radius:6px; padding:7px; margin-bottom:6px;">
                    <div style="font-size:12px; color:#991b1b; font-weight:600;">🛑 توقف رقابت (زیر کف سود)</div>
                    <div style="font-size:11px; color:#7f1d1d; margin-top:2px;">سود در قیمت پیشنهادی: ${formatProfitHtml(item.profit_at_suggested)}</div>
                </div>
                <div class="wsc-row-actions">
                    <button type="button" class="button button-small wsc-bb-goto-apply-btn" data-sku="${escapeHtml(item.sku)}">🔍 مشاهده در تب تخفیف</button>
                    ${lockBtnHtml}
                </div>
                ${lastRepriceHtml}
            `;
        } else {
            suggestionHtml = `
                <div class="wsc-row-actions">
                    <button type="button" class="button button-small wsc-bb-goto-apply-btn" data-sku="${escapeHtml(item.sku)}">🔍 مدیریت تخفیف SKU</button>
                    ${lockBtnHtml}
                </div>
                ${lastRepriceHtml}
            `;
        }

        return `
            <tr data-snapp-id="${escapeHtml(item.snapp_id)}">
                <td>
                    ${titleHtml}
                    <div class="wsc-sku-code ltr" style="margin-top:3px;">${escapeHtml(item.sku || '-')}</div>
                    <div style="font-size:11px; color:#64748b; margin-top:2px;">
                        Snapp: <span class="ltr">${escapeHtml(item.snapp_id)}</span>
                        ${item.parent_product_number ? ' | مدل: <span class="ltr">' + escapeHtml(item.parent_product_number) + '</span>' : ''}
                    </div>
                    <div style="font-size:11px; color:#475569; margin-top:2px;">موجودی WC: <strong>${item.wc_stock}</strong> | اسنپ: <strong>${item.snapp_stock}</strong></div>
                </td>
                <td>
                    <div>موثر فعلی: <strong class="ltr" style="font-size:14px;">${formatNumber(item.effective_snapp_price)}</strong> ت</div>
                    ${discLine}
                </td>
                <td>
                    <div>بای باکس: <strong class="ltr" style="font-size:14px; color:#0f172a;">${item.buy_box_price > 0 ? formatNumber(item.buy_box_price) + ' ت' : '—'}</strong></div>
                    ${diffText}
                    <div style="margin-top:5px;">${getBuyBoxStatusBadge(item)}</div>
                    ${refHtml}
                </td>
                <td>${costLine}</td>
                <td>
                    ${suggestionHtml}
                    <div class="wsc-row-feedback"></div>
                </td>
            </tr>
        `;
    }

    function loadBuyBoxMonitor() {
        buyboxLoadedOnce = true;
        const filter = $('#wsc-bb-filter').val() || 'losing_profitable';
        const search = $.trim($('#wsc-bb-search-input').val());
        const onlyInStock = $('#wsc-bb-only-instock').is(':checked') ? 1 : 0;

        $('#wsc-bb-spinner').addClass('is-active');
        $('#wsc-bb-refresh-btn').prop('disabled', true);

        $.post(ajaxUrl, {
            action: 'wsc_buybox_get_monitor',
            nonce: nonce,
            vendor_account_id: currentVendorId,
            filter: filter,
            search: search,
            only_in_stock: onlyInStock,
            limit: 200
        }, function (response) {
            if (!response || !response.success || !response.data) {
                showNotice(response?.data?.message || 'خطا در دریافت اطلاعات رصد بای باکس.', 'error');
                return;
            }
            const data = response.data;
            syncCounters(data);
            updateBuyBoxStats(data.stats);
            if (typeof data.min_net_profit_percent !== 'undefined' && typeof data.undercut_step !== 'undefined') {
                $('#wsc-bb-settings-pill-link').text(`⚙️ حداقل سود: ${data.min_net_profit_percent}٪ | پله کاهش: ${formatNumber(data.undercut_step)} تومان`);
            }
            renderProfitLadder(data.profit_ladder || []);
            if (data.policy) {
                syncAutoRepriceUi(data.policy, data.next_cron_at);
            }
            if (data.last_reprice_report) {
                renderRepriceReport(data.last_reprice_report);
            }

            const items = data.items || [];
            const $tbody = $('#wsc-bb-tbody');
            $tbody.empty();

            if (items.length === 0) {
                $('#wsc-bb-results-card').hide();
                const emptyMsg = (data.stats && data.stats.scanned_total === 0)
                    ? 'هنوز هیچ داده‌ای از بای باکس ذخیره نشده است. برای شروع روی «رصد زنده بای باکس کل محصولات» کلیک کنید.'
                    : 'هیچ محصولی در این فیلتر یافت نشد.';
                $('#wsc-bb-empty-state p').text(emptyMsg);
                $('#wsc-bb-empty-state').show();
            } else {
                $('#wsc-bb-empty-state').hide();
                $('#wsc-bb-results-card').show();
                items.forEach(function (item) {
                    $tbody.append(buildBuyBoxRowHtml(item));
                });
            }
        }).fail(function () {
            showNotice('خطا در ارتباط با سرور هنگام بارگذاری مانیتور بای باکس.', 'error');
        }).always(function () {
            $('#wsc-bb-spinner').removeClass('is-active');
            $('#wsc-bb-refresh-btn').prop('disabled', false);
        });
    }

    function runBuyBoxScanPage(page, accumulatedCount, accumulatedBb) {
        if (buyboxStopRequested) {
            buyboxScanning = false;
            $('#wsc-bb-scan-btn').prop('disabled', false);
            $('#wsc-bb-stop-btn').hide();
            $('#wsc-bb-scan-status').text(`رصد توسط کاربر متوقف شد (${accumulatedCount} محصول بررسی شد).`);
            loadBuyBoxMonitor();
            return;
        }

        $.post(ajaxUrl, {
            action: 'wsc_buybox_scan_page',
            nonce: nonce,
            vendor_account_id: currentVendorId,
            page: page
        }, function (response) {
            if (!response || !response.success || !response.data) {
                buyboxScanning = false;
                $('#wsc-bb-scan-btn').prop('disabled', false);
                $('#wsc-bb-stop-btn').hide();
                showNotice(response?.data?.message || `خطا در اسکن صفحه ${page} از API اسنپ.`, 'error');
                loadBuyBoxMonitor();
                return;
            }

            const d = response.data;
            const totalPages = Math.max(1, parseInt(d.total_pages, 10) || 1);
            const curPage = parseInt(d.current_page, 10) || page;
            const totalItems = parseInt(d.total_items, 10) || 0;
            const newAcc = accumulatedCount + (parseInt(d.page_count, 10) || 0);
            const newBb = accumulatedBb + (parseInt(d.buybox_count, 10) || 0);
            const pct = Math.min(100, Math.round((curPage / totalPages) * 100));

            $('#wsc-bb-scan-bar').css('width', pct + '%');
            $('#wsc-bb-scan-status').text(`صفحه ${curPage} از ${totalPages} (${pct}٪) — ${newAcc} از ${totalItems} محصول بررسی شد (${newBb} مورد دارای بای باکس)`);

            if (curPage < totalPages) {
                runBuyBoxScanPage(curPage + 1, newAcc, newBb);
            } else {
                buyboxScanning = false;
                $('#wsc-bb-scan-btn').prop('disabled', false);
                $('#wsc-bb-stop-btn').hide();
                showNotice(`رصد کامل با موفقیت انجام شد: ${newAcc} محصول بروزرسانی و ${newBb} مورد دارای بای باکس ثبت شد.`, 'success');
                loadBuyBoxMonitor();
            }
        }).fail(function () {
            buyboxScanning = false;
            $('#wsc-bb-scan-btn').prop('disabled', false);
            $('#wsc-bb-stop-btn').hide();
            showNotice(`خطا در ارتباط با سرور در صفحه ${page}.`, 'error');
            loadBuyBoxMonitor();
        });
    }

    $('#wsc-bb-scan-btn').on('click', function () {
        if (buyboxScanning) return;
        hideNotice();
        buyboxScanning = true;
        buyboxStopRequested = false;
        $('#wsc-bb-scan-btn').prop('disabled', true);
        $('#wsc-bb-stop-btn').prop('disabled', false).text('⏹ توقف رصد').show();
        $('#wsc-bb-scan-progress-wrap').show();
        $('#wsc-bb-scan-bar').css('width', '2%');
        $('#wsc-bb-scan-status').text('در حال دریافت صفحه ۱ از API اسنپ شاپ (۵۰تایی)...');
        runBuyBoxScanPage(1, 0, 0);
    });

    $('#wsc-bb-stop-btn').on('click', function () {
        buyboxStopRequested = true;
        $(this).prop('disabled', true).text('در حال توقف...');
    });

    $('#wsc-bb-filter, #wsc-bb-only-instock').on('change', function () {
        loadBuyBoxMonitor();
    });

    $('#wsc-bb-refresh-btn').on('click', function () {
        loadBuyBoxMonitor();
    });

    $('#wsc-bb-search-input').on('keydown', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            loadBuyBoxMonitor();
        }
    });

    $(document).on('click', '.wsc-bb-goto-apply-btn', function () {
        const sku = String($(this).data('sku') || '');
        if (!sku) return;
        $('#wsc-discount-sku-input').val(sku);
        switchTab('apply');
        runSearch('all');
    });

    $(document).on('click', '.wsc-bb-apply-suggested-btn', function () {
        const $btn = $(this);
        const $row = $btn.closest('tr');
        const snappId = String($btn.data('snapp-id'));
        const sku = String($btn.data('sku'));
        const suggested = parseInt($btn.data('suggested'), 10) || 0;
        const stock = Math.max(1, parseInt($btn.data('stock'), 10) || 1);
        const endAt = addDaysYmd(today, defaultDays);

        if (!snappId || suggested <= 0) return;
        if (!confirm(`تخفیف ۷روزه روی ${sku} با قیمت پیشنهادی ${formatNumber(suggested)} تومان در اسنپ اعمال شود؟`)) {
            return;
        }

        const origText = $btn.text();
        $btn.prop('disabled', true).text('در حال ارسال...');

        $.post(ajaxUrl, {
            action: 'wsc_discount_apply',
            nonce: nonce,
            items: JSON.stringify([{
                snapp_id: snappId,
                markup_percent: 0,
                special_price: suggested,
                special_price_stock: stock,
                special_price_start_at: today,
                special_price_end_at: endAt
            }])
        }, function (response) {
            const data = response && response.data ? response.data : {};
            syncCounters(data);
            if (data.payload_sent) {
                showPayloadDebug(data.payload_sent);
            }
            const $fb = $row.find('.wsc-row-feedback');
            if (response && response.success) {
                $fb.removeClass('is-err').addClass('is-ok').text('✓ تخفیف پیشنهادی ثبت شد.');
                showNotice(data.message || 'تخفیف پیشنهادی با موفقیت ارسال شد.', 'success');
            } else {
                const msg = (Array.isArray(data.results) && data.results[0] && data.results[0].message) ? data.results[0].message : (data.message || 'خطا در ارسال تخفیف.');
                $fb.removeClass('is-ok').addClass('is-err').text('✗ ' + msg);
                showNotice(msg, 'error');
            }
        }).fail(function () {
            showNotice('خطا در ارتباط با سرور هنگام ارسال تخفیف پیشنهادی.', 'error');
        }).always(function () {
            $btn.prop('disabled', false).text(origText);
        });
    });

    function syncAutoRepriceUi(policy, nextCronAt) {
        if (!policy) return;
        const enabled = !!policy.enabled;
        const mode = policy.mode === 'live' ? 'live' : 'dry_run';
        $('#wsc-bb-auto-enabled').prop('checked', enabled);
        $('#wsc-bb-auto-mode').val(mode);

        const $badge = $('#wsc-bb-auto-status-badge');
        const $card = $('#wsc-bb-auto-card');
        $badge.removeClass('wsc-status-active wsc-status-scheduled wsc-status-expired');
        if (!enabled) {
            $badge.addClass('wsc-status-expired').text('🔴 غیرفعال (حالت امن)');
            $card.css('border-right-color', '#dc2626');
        } else if (mode === 'live') {
            $badge.addClass('wsc-status-active').text('🟢 فعال — حالت زنده (Live)');
            $card.css('border-right-color', '#16a34a');
        } else {
            $badge.addClass('wsc-status-scheduled').text('🟡 فعال — فقط شبیه‌سازی (Dry Run)');
            $card.css('border-right-color', '#d97706');
        }

        $('#wsc-bb-live-run-btn').prop('disabled', !(enabled && mode === 'live'));
        $('#wsc-bb-next-cron').text(nextCronAt ? ('اجرای بعدی کرون: ' + nextCronAt) : (enabled ? 'زمان‌بندی در حال تنظیم' : 'کرون متوقف است'));
    }

    function renderRepriceReport(report) {
        if (!report || !report.ran_at) {
            $('#wsc-bb-reprice-report-box').hide();
            return;
        }
        const modeLabel = report.mode === 'live' ? '🟢 زنده (Live)' : '🟡 شبیه‌سازی (Dry Run)';
        $('#wsc-bb-reprice-report-summary').text(
            `گزارش ${modeLabel} در ${report.ran_at} — بررسی: ${report.evaluated || 0} | آماده پله: ${report.planned || 0} | اعمال‌شده: ${report.applied || 0} | ناموفق: ${report.failed || 0} | ردشده: ${report.skipped || 0}`
        );

        const $tbody = $('#wsc-bb-reprice-report-tbody');
        $tbody.empty();
        const items = report.items || [];
        if (items.length === 0) {
            $tbody.append('<tr><td colspan="7" style="text-align:center; color:#64748b;">هیچ موردی واجد شرایط کاهش پله‌ای نبود.</td></tr>');
        } else {
            items.forEach(function (it) {
                $tbody.append(`
                    <tr>
                        <td class="ltr">${escapeHtml(it.sku || it.snapp_id)}</td>
                        <td class="ltr">${formatNumber(it.current_price)}</td>
                        <td class="ltr">${formatNumber(it.buy_box_price)}</td>
                        <td class="ltr">${formatNumber(it.hard_floor || it.min_safe_price)}</td>
                        <td class="ltr"><strong>${formatNumber(it.stepped_price)}</strong></td>
                        <td>${formatProfitHtml(it.profit_after)}</td>
                        <td>${escapeHtml(it.reason_label || '')} (${escapeHtml(it.exec_message || it.exec_status || '')})</td>
                    </tr>
                `);
            });
        }
        $('#wsc-bb-reprice-report-box').show();
    }

    $('#wsc-bb-save-auto-btn').on('click', function () {
        const enabled = $('#wsc-bb-auto-enabled').is(':checked') ? 1 : 0;
        const mode = $('#wsc-bb-auto-mode').val() || 'dry_run';
        if (enabled && mode === 'live') {
            if (!confirm('⚠️ آیا مطمئن هستید که کاهش قیمت خودکار در حالت زنده (Live) فعال شود؟ قیمت‌های دارای حاشیه سود به‌صورت دوره‌ای در اسنپ‌شاپ تغییر خواهند کرد.')) {
                return;
            }
        }
        const $btn = $(this);
        $btn.prop('disabled', true);
        $('#wsc-bb-auto-spinner').addClass('is-active');

        $.post(ajaxUrl, {
            action: 'wsc_buybox_toggle_auto_reprice',
            nonce: nonce,
            vendor_account_id: currentVendorId,
            enabled: enabled,
            mode: mode
        }, function (response) {
            if (response && response.success && response.data) {
                syncAutoRepriceUi(response.data.policy, response.data.next_cron_at);
                showNotice(response.data.message, 'success');
            } else {
                showNotice(response?.data?.message || 'خطا در ذخیره وضعیت خودکار.', 'error');
            }
        }).fail(function () {
            showNotice('خطا در ارتباط با سرور هنگام ذخیره وضعیت خودکار.', 'error');
        }).always(function () {
            $btn.prop('disabled', false);
            $('#wsc-bb-auto-spinner').removeClass('is-active');
        });
    });

    function runManualRepriceCycle(dryRun) {
        if (!dryRun && !confirm('⚠️ یک نوبت کامل کاهش قیمت پله‌ای روی اسنپ‌شاپ زنده اجرا شود؟')) {
            return;
        }
        hideNotice();
        $('#wsc-bb-dry-run-btn, #wsc-bb-live-run-btn').prop('disabled', true);
        $('#wsc-bb-auto-spinner').addClass('is-active');

        $.post(ajaxUrl, {
            action: 'wsc_buybox_run_reprice',
            nonce: nonce,
            vendor_account_id: currentVendorId,
            dry_run: dryRun ? 1 : 0
        }, function (response) {
            if (response && response.success && response.data) {
                if (response.data.policy) {
                    syncAutoRepriceUi(response.data.policy, '');
                }
                if (response.data.report) {
                    renderRepriceReport(response.data.report);
                }
                if (response.data.payload_sent) {
                    showPayloadDebug(response.data.payload_sent);
                }
                showNotice(response.data.message, 'success');
                if (!dryRun) {
                    loadBuyBoxMonitor();
                }
            } else {
                showNotice(response?.data?.message || 'خطا در اجرای رپرایس خودکار.', 'error');
            }
        }).fail(function () {
            showNotice('خطا در ارتباط با سرور هنگام اجرای رپرایس.', 'error');
        }).always(function () {
            $('#wsc-bb-dry-run-btn').prop('disabled', false);
            const liveAllowed = $('#wsc-bb-auto-enabled').is(':checked') && $('#wsc-bb-auto-mode').val() === 'live';
            $('#wsc-bb-live-run-btn').prop('disabled', !liveAllowed);
            $('#wsc-bb-auto-spinner').removeClass('is-active');
        });
    }

    $('#wsc-bb-dry-run-btn').on('click', function () {
        runManualRepriceCycle(true);
    });

    $('#wsc-bb-live-run-btn').on('click', function () {
        runManualRepriceCycle(false);
    });

    $(document).on('click', '.wsc-bb-toggle-lock-btn', function () {
        const $btn = $(this);
        const sid = String($btn.data('snapp-id') || '');
        const currentlyLocked = parseInt($btn.data('locked'), 10) === 1;
        const newLocked = currentlyLocked ? 0 : 1;
        if (!sid) return;

        $btn.prop('disabled', true);
        $.post(ajaxUrl, {
            action: 'wsc_buybox_toggle_lock',
            nonce: nonce,
            snapp_id: sid,
            locked: newLocked
        }, function (response) {
            if (response && response.success) {
                $btn.data('locked', newLocked).attr('data-locked', newLocked);
                if (newLocked) {
                    $btn.text('🔒 قفل‌شده (رفع قفل)').css({ background: '#fee2e2', color: '#991b1b', borderColor: '#fca5a5' });
                } else {
                    $btn.text('🔓 معاف از رپرایس خودکار').css({ background: '', color: '', borderColor: '' });
                }
                showNotice(response.data.message, 'success');
            } else {
                showNotice(response?.data?.message || 'خطا در تغییر قفل محصول.', 'error');
            }
        }).fail(function () {
            showNotice('خطا در ارتباط با سرور.', 'error');
        }).always(function () {
            $btn.prop('disabled', false);
        });
    });

    function renderProfitLadder(ladder) {
        const $card = $('#wsc-bb-profit-ladder-card');
        const $tbody = $('#wsc-bb-ladder-tbody');
        $tbody.empty();

        if (!Array.isArray(ladder) || ladder.length === 0) {
            $card.hide();
            return;
        }

        ladder.forEach(function (row) {
            const pct = row.profit_percent;
            let badges = '';
            if (row.is_current) {
                badges += ' <span class="wsc-status-badge wsc-status-active" style="margin-bottom:0;">فعلی</span>';
            }
            if (row.is_smart_step) {
                badges += ' <span class="wsc-status-badge wsc-status-scheduled" style="margin-bottom:0;">⚡ پله هوشمند</span>';
            }
            if (row.is_breakeven) {
                badges += ' <span class="wsc-status-badge wsc-status-none" style="margin-bottom:0;">سربه‌سر</span>';
            }

            let deltaHtml = '<span style="color:#64748b;">— (مبنا)</span>';
            if (!row.is_current) {
                const d = parseInt(row.delta_current, 10) || 0;
                const stepJump = parseInt(row.delta_prev, 10) || 0;
                const jumpNote = stepJump > 0 ? ` <span style="color:#0369a1; font-size:11px;">(پرش +${formatNumber(stepJump)} نسبت به پله بالا)</span>` : '';
                if (d > 0) {
                    deltaHtml = `<strong style="color:#15803d;">+${formatNumber(d)} کالا بیشتر</strong>${jumpNote}`;
                } else if (d < 0) {
                    deltaHtml = `<span style="color:#b91c1c;">${formatNumber(d)} کالا کمتر</span>`;
                } else {
                    deltaHtml = `<span style="color:#64748b;">بدون تغییر</span>`;
                }
            }

            const actionHtml = row.is_current
                ? '<span style="color:#15803d; font-weight:600;">✓ فعال کنونی</span>'
                : `<button type="button" class="button button-small wsc-bb-apply-profit-pct-btn" data-pct="${pct}">✅ اعمال ${pct}٪</button>`;

            const rowStyle = row.is_current ? 'background:#f0fdf4; font-weight:600;' : (row.is_smart_step ? 'background:#eff6ff;' : '');
            $tbody.append(`
                <tr style="${rowStyle}">
                    <td><strong class="ltr">${pct}٪</strong>${badges}</td>
                    <td><strong>${formatNumber(row.competable_count)}</strong> کالا</td>
                    <td>${deltaHtml}</td>
                    <td>${actionHtml}</td>
                </tr>
            `);
        });

        $card.show();
    }

    $(document).on('click', '.wsc-bb-apply-profit-pct-btn', function () {
        const $btn = $(this);
        const pct = parseFloat($btn.data('pct'));
        if (isNaN(pct) || pct < 0) return;

        if (!confirm(`حداقل حاشیه سود خالص به ${pct}٪ تغییر پیدا کند و لیست محصولات قابل رقابت بروزرسانی شود؟`)) {
            return;
        }

        const orig = $btn.text();
        $btn.prop('disabled', true).text('در حال ذخیره...');
        $.post(ajaxUrl, {
            action: 'wsc_buybox_set_min_profit',
            nonce: nonce,
            vendor_account_id: currentVendorId,
            profit_percent: pct
        }, function (response) {
            if (response && response.success && response.data) {
                showNotice(response.data.message, 'success');
                loadBuyBoxMonitor();
            } else {
                showNotice(response?.data?.message || 'خطا در ذخیره حداقل سود.', 'error');
            }
        }).fail(function () {
            showNotice('خطا در ارتباط با سرور هنگام ذخیره حداقل سود.', 'error');
        }).always(function () {
            $btn.prop('disabled', false).text(orig);
        });
    });

    $('#wsc-active-vendor-select').on('change', function () {
        currentVendorId = parseInt($(this).val(), 10) || 1;
        reviewLoadedOnce = false;
        buyboxLoadedOnce = false;
        if (window.history && window.history.replaceState) {
            try {
                const url = new URL(window.location.href);
                url.searchParams.set('vendor_id', currentVendorId);
                window.history.replaceState({}, '', url.toString());
            } catch (err) {
                // ignore
            }
        }
        const activeTab = $('.wsc-discounts-tabs .nav-tab-active').data('tab') || 'apply';
        if (activeTab === 'review') {
            loadExcessiveList();
        } else if (activeTab === 'buybox') {
            loadBuyBoxMonitor();
        } else if (lastSearchMode === 'active' || lastSearchMode === 'expired' || $.trim($('#wsc-discount-sku-input').val()) !== '') {
            runSearch(lastSearchMode === 'sku' ? 'all' : lastSearchMode);
        } else {
            $('#wsc-discount-results-card, #wsc-discount-bulk-card').hide();
        }
    });

    if (wsc_discounts_vars.initial_tab === 'review') {
        loadExcessiveList();
    } else if (wsc_discounts_vars.initial_tab === 'buybox') {
        loadBuyBoxMonitor();
    }
});
