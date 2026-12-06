// File: assets/js/wsc-order-operations.js
jQuery(function($) {
    if (typeof wsc_order_op_ajax === 'undefined') {
        return;
    }

    const ajaxUrl = wsc_order_op_ajax.ajax_url;
    const nonce   = wsc_order_op_ajax.nonce;
    let currentTab = 'express';
    const loadedTabs = {};

    function esc(s) {
        return String(s === null || s === undefined ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function fmtPrice(val) {
        const n = parseInt(val || 0, 10);
        return isNaN(n) ? '0' : n.toLocaleString('fa-IR') + ' تومان';
    }

    function getVendorId() {
        return parseInt($('#wsc-op-vendor').val(), 10) || 1;
    }

    function setGlobalStatus(msg, isError) {
        $('#wsc-op-global-status').css('color', isError ? '#b91c1c' : '#15803d').text(msg || '');
    }

    function openModal(title, html) {
        $('#wsc-op-modal-title').html(title);
        $('#wsc-op-modal-body').html(html);
        $('#wsc-op-modal').show();
    }

    function closeModal() {
        $('#wsc-op-modal').hide();
    }

    $('#wsc-op-modal-close').on('click', closeModal);
    $(window).on('click', function(e) {
        if ($(e.target).is('#wsc-op-modal')) {
            closeModal();
        }
    });

    // تغییر تب
    $('#wsc-op-tabs .nav-tab').on('click', function(e) {
        e.preventDefault();
        const tab = $(this).data('tab');
        $('#wsc-op-tabs .nav-tab').removeClass('nav-tab-active');
        $(this).addClass('nav-tab-active');
        $('.wsc-op-panel').hide();
        $('#wsc-panel-' + tab).show();
        currentTab = tab;
        if (!loadedTabs[tab]) {
            loadTab(tab, 1, '');
        }
    });

    $('#wsc-sbs-delivery-date').on('change', function() {
        $('#wsc-sbs-custom-date').toggle($(this).val() === 'custom');
    });

    $('#wsc-op-vendor').on('change', function() {
        Object.keys(loadedTabs).forEach(function(k) { delete loadedTabs[k]; });
        loadTab(currentTab, 1, '');
    });

    $('.wsc-op-load-btn').on('click', function() {
        loadTab($(this).data('tab'), 1, '');
    });

    function buildParams(tab, page, cursor) {
        const params = {
            action: 'wsc_order_op_list',
            nonce: nonce,
            vendor_account_id: getVendorId(),
            tab: tab,
            page: page || 1,
            per_page: 20
        };
        if (cursor) {
            params.cursor = cursor;
        }
        if (tab === 'express') {
            params.status = $('#wsc-exp-status').val();
            params.pickup_time = $('#wsc-exp-pickup').val();
        } else if (tab === 'fbm') {
            params.status = $('#wsc-fbm-status').val();
            params.pickup_time = $('#wsc-fbm-pickup').val();
        } else if (tab === 'normal') {
            params.pickup_time = $('#wsc-norm-pickup').val();
            params.query = $('#wsc-norm-query').val();
        } else if (tab === 'ship_by_seller') {
            params.status = $('#wsc-sbs-status').val();
            const dMode = $('#wsc-sbs-delivery-date').val();
            params.delivery_date = (dMode === 'custom') ? $('#wsc-sbs-custom-date').val() : dMode;
            params.query = $('#wsc-sbs-query').val();
        } else if (tab === 'ship_by_seller_heavy') {
            params.status = $('#wsc-sbsh-status').val();
            params.time_slot_start = $('#wsc-sbsh-start').val();
            params.time_slot_end = $('#wsc-sbsh-end').val();
            params.query = $('#wsc-sbsh-query').val();
        }
        return params;
    }

    function loadTab(tab, page, cursor) {
        const $target = $('#wsc-op-content-' + tab);
        $target.html('<p><span class="spinner is-active" style="float:none;"></span> در حال دریافت اطلاعات از اسنپ‌شاپ...</p>');
        setGlobalStatus('', false);

        $.post(ajaxUrl, buildParams(tab, page, cursor), function(r) {
            if (!r || !r.success) {
                const msg = (r && r.data && r.data.message) ? r.data.message : 'خطا در دریافت لیست';
                $target.html('<div class="notice notice-error"><p>' + esc(msg) + '</p></div>');
                return;
            }
            loadedTabs[tab] = true;
            renderTabTable(tab, r.data || {});
        }).fail(function() {
            $target.html('<div class="notice notice-error"><p>خطا در ارتباط با سرور.</p></div>');
        });
    }

    function renderItemsSummary(items) {
        if (!Array.isArray(items) || !items.length) return '—';
        return items.map(function(it) {
            const vi = it.vendor_inventory || {};
            const title = vi.title || ('آیتم #' + (it.id || ''));
            const sku = vi.sku ? (' <code>' + esc(vi.sku) + '</code>') : '';
            const qty = it.quantity || 1;
            return '<div>' + esc(title) + sku + ' × <strong>' + qty + '</strong></div>';
        }).join('');
    }

    function serializeOrderItems(items) {
        if (!Array.isArray(items)) return [];
        return items.map(function(it) {
            const vi = it.vendor_inventory || {};
            return {
                vi_id: vi.id || '',
                sku: vi.sku || '',
                title: vi.title || ('محصول #' + (vi.id || it.id || ''))
            };
        }).filter(function(x) { return !!x.vi_id; });
    }

    function renderTabTable(tab, payload) {
        const rows = Array.isArray(payload.data) ? payload.data : [];
        const meta = (payload.meta && payload.meta.pagination) ? payload.meta.pagination : {};
        const $target = $('#wsc-op-content-' + tab);

        if (!rows.length) {
            $target.html('<div class="notice notice-info"><p>موردی با فیلترهای انتخاب‌شده یافت نشد.</p></div>');
            return;
        }

        let html = '<table class="wp-list-table widefat fixed striped">';
        if (tab === 'normal') {
            html += '<thead><tr>' +
                '<th style="width:120px;">شناسه موجودی</th>' +
                '<th>محصول / SKU</th>' +
                '<th style="width:90px;">تعداد تعهد</th>' +
                '<th style="width:90px;">امانی</th>' +
                '<th style="width:130px;">جمع مبلغ</th>' +
                '<th style="width:110px;">منقضی‌شده</th>' +
                '<th style="width:190px;">عملیات</th>' +
            '</tr></thead><tbody>';
            rows.forEach(function(row) {
                const vi = row.vendor_inventory || {};
                const invId = row.inventory_product_id || vi.id || '';
                html += '<tr>' +
                    '<td><code>' + esc(invId) + '</code></td>' +
                    '<td><strong>' + esc(vi.title || '—') + '</strong><br><code>' + esc(vi.sku || '—') + '</code></td>' +
                    '<td><strong>' + esc(row.commitment_quantity || 0) + '</strong> / ' + esc(row.total_quantity || 0) + '</td>' +
                    '<td>' + esc(row.consignment_quantity || 0) + '</td>' +
                    '<td>' + fmtPrice(row.sum_total_price || 0) + '</td>' +
                    '<td>' + (row.has_expired_order ? '<span style="color:#b91c1c;font-weight:bold;">بله (' + esc(row.number_of_expired_orders || 0) + ')</span>' : 'خیر') + '</td>' +
                    '<td><button type="button" class="button button-small wsc-op-norm-details" data-inv-id="' + esc(invId) + '" data-title="' + esc(vi.title || invId) + '">📋 سفارش‌ها و لیبل‌ها</button></td>' +
                '</tr>';
            });
            html += '</tbody></table>';
        } else {
            html += '<thead><tr>' +
                '<th style="width:115px;">شماره سفارش</th>' +
                '<th style="width:140px;">خریدار</th>' +
                '<th>آیتم‌ها</th>' +
                '<th style="width:120px;">مبلغ کل</th>' +
                '<th style="width:110px;">وضعیت</th>' +
                '<th style="width:155px;">زمان / جزئیات</th>' +
                '<th style="width:260px;">عملیات</th>' +
            '</tr></thead><tbody>';

            rows.forEach(function(ord) {
                const ordNum = ord.order_number;
                const buyer = ((ord.first_name || '') + ' ' + (ord.last_name || '')).trim() || '—';
                const itemsAttr = esc(JSON.stringify(serializeOrderItems(ord.items || [])));
                let timeInfo = esc(ord.created_at || '');
                if (tab === 'express' && ord.delivery_start_time) {
                    timeInfo += '<br><small>تحویل: ' + esc(ord.delivery_start_time) + '</small>';
                    if (ord.tracking_id) timeInfo += '<br><small>کد رهگیری: <code>' + esc(ord.tracking_id) + '</code></small>';
                } else if (tab === 'fbm') {
                    timeInfo += '<br><small>لیبل: ' + esc(ord.label_quantity || 0) + '</small>';
                } else if (tab === 'ship_by_seller' || tab === 'ship_by_seller_heavy') {
                    if (ord.delivery_time) timeInfo += '<br><small>زمان ارسال: ' + esc(ord.delivery_time) + '</small>';
                    if (ord.arrived_to_be_shipped_time && ord.user_address && ord.user_address.address) {
                        timeInfo += '<br><small style="color:#0369a1;">آدرس: ' + esc((ord.user_address.city || '') + ' - ' + ord.user_address.address) + '</small>';
                    }
                }

                let actions = '';
                if (tab === 'express') {
                    actions += '<button type="button" class="button button-small wsc-op-exp-details" data-order="' + esc(ordNum) + '">🕒 جزئیات / زمان پیک</button> ';
                    if (ord.status === 'pending') {
                        actions += '<button type="button" class="button button-primary button-small wsc-op-simple-action" data-op="express_approve" data-order="' + esc(ordNum) + '">✅ تأیید</button> ';
                    }
                    if (ord.can_nfc) {
                        actions += '<button type="button" class="button button-small wsc-op-reason-btn" data-op="express_nfc" data-dtype="express" data-action="nfc" data-order="' + esc(ordNum) + '" data-items="' + itemsAttr + '">⚠️ عدم تأمین (NFC)</button> ';
                    }
                    if (ord.pop_enabled) {
                        actions += '<button type="button" class="button button-small wsc-op-pop-btn" data-order="' + esc(ordNum) + '" style="background:#fef3c7;border-color:#f59e0b;">🔑 تأیید کد POP</button> ';
                    }
                    if (ord.status !== 'canceled' && ord.status !== 'delivered') {
                        actions += '<button type="button" class="button button-small wsc-op-reason-btn" data-op="express_cancel" data-dtype="express" data-action="cancel" data-order="' + esc(ordNum) + '" data-items="' + itemsAttr + '" style="color:#b91c1c;">❌ لغو</button>';
                    }
                } else if (tab === 'fbm') {
                    if (ord.status === 'pending') {
                        actions += '<button type="button" class="button button-primary button-small wsc-op-simple-action" data-op="fbm_approve" data-order="' + esc(ordNum) + '">✅ تأیید و صدور لیبل</button> ';
                    }
                    actions += '<button type="button" class="button button-small wsc-op-fbm-labels" data-order="' + esc(ordNum) + '">🏷️ لیبل‌ها</button> ';
                    if (ord.status !== 'canceled' && ord.status !== 'delivered') {
                        actions += '<button type="button" class="button button-small wsc-op-reason-btn" data-op="fbm_cancel" data-dtype="fbm" data-action="cancel" data-order="' + esc(ordNum) + '" data-items="' + itemsAttr + '" style="color:#b91c1c;">❌ لغو</button>';
                    }
                } else if (tab === 'ship_by_seller') {
                    if (ord.can_approve || ord.status === 'pending') {
                        actions += '<button type="button" class="button button-primary button-small wsc-op-simple-action" data-op="sbs_approve" data-order="' + esc(ordNum) + '">✅ تأیید</button> ';
                    }
                    if (ord.cancelable) {
                        actions += '<button type="button" class="button button-small wsc-op-reason-btn" data-op="sbs_cancel" data-dtype="ship_by_seller" data-action="cancel" data-order="' + esc(ordNum) + '" data-items="' + itemsAttr + '" style="color:#b91c1c;">❌ لغو</button>';
                    }
                } else if (tab === 'ship_by_seller_heavy') {
                    if (ord.can_approve || ord.status === 'pending') {
                        actions += '<button type="button" class="button button-primary button-small wsc-op-simple-action" data-op="sbs_heavy_approve" data-order="' + esc(ordNum) + '">✅ تأیید</button> ';
                    }
                    if (ord.cancelable) {
                        actions += '<button type="button" class="button button-small wsc-op-reason-btn" data-op="sbs_heavy_cancel" data-dtype="ship_by_seller_heavy" data-action="cancel" data-order="' + esc(ordNum) + '" data-items="' + itemsAttr + '" style="color:#b91c1c;">⚠️ عدم تأمین / لغو</button>';
                    }
                }

                html += '<tr>' +
                    '<td><strong>#' + esc(ordNum) + '</strong></td>' +
                    '<td>' + esc(buyer) + (ord.customer_mobile ? '<br><small class="ltr">' + esc(ord.customer_mobile) + '</small>' : '') + '</td>' +
                    '<td>' + renderItemsSummary(ord.items || []) + '</td>' +
                    '<td>' + fmtPrice(ord.total_price || 0) + '</td>' +
                    '<td><code>' + esc(ord.status || '') + '</code></td>' +
                    '<td>' + timeInfo + '</td>' +
                    '<td style="display:flex;gap:4px;flex-wrap:wrap;">' + (actions || '—') + '</td>' +
                '</tr>';
            });
            html += '</tbody></table>';
        }

        // صفحه‌بندی (Page-based یا Cursor-based)
        html += '<div style="margin-top:10px; display:flex; gap:8px; align-items:center;">';
        if (meta.current_page && meta.total_pages) {
            if (meta.current_page > 1) {
                html += '<button type="button" class="button wsc-op-page-btn" data-tab="' + esc(tab) + '" data-page="' + (meta.current_page - 1) + '">« صفحه قبل</button>';
            }
            html += '<span>صفحه ' + meta.current_page + ' از ' + meta.total_pages + ' (کل: ' + (meta.total || rows.length) + ')</span>';
            if (meta.current_page < meta.total_pages) {
                html += '<button type="button" class="button wsc-op-page-btn" data-tab="' + esc(tab) + '" data-page="' + (meta.current_page + 1) + '">صفحه بعد »</button>';
            }
        } else if (meta.has_more && meta.next_cursor) {
            html += '<button type="button" class="button wsc-op-cursor-btn" data-tab="' + esc(tab) + '" data-cursor="' + esc(meta.next_cursor) + '">صفحه بعد (Cursor) »</button>';
        }
        html += '</div>';

        $target.html(html);
    }

    $(document).on('click', '.wsc-op-page-btn', function() {
        loadTab($(this).data('tab'), parseInt($(this).data('page'), 10) || 1, '');
    });
    $(document).on('click', '.wsc-op-cursor-btn', function() {
        loadTab($(this).data('tab'), 1, $(this).data('cursor'));
    });

    function runOpAction(postData, onSuccess) {
        postData.action = 'wsc_order_op_action';
        postData.nonce = nonce;
        postData.vendor_account_id = getVendorId();
        setGlobalStatus('در حال ارسال درخواست...', false);

        $.post(ajaxUrl, postData, function(r) {
            if (r && r.success) {
                setGlobalStatus(r.data && r.data.message ? r.data.message : 'عملیات با موفقیت انجام شد.', false);
                if (typeof onSuccess === 'function') {
                    onSuccess(r.data || {});
                } else {
                    loadTab(currentTab, 1, '');
                }
            } else {
                const msg = (r && r.data && r.data.message) ? r.data.message : 'خطا در انجام عملیات';
                setGlobalStatus(msg, true);
                alert('خطا: ' + msg);
            }
        }).fail(function() {
            setGlobalStatus('خطا در ارتباط با سرور', true);
            alert('خطا در ارتباط با سرور');
        });
    }

    // اقدامات ساده بدون مودال (تأیید سریع)
    $(document).on('click', '.wsc-op-simple-action', function() {
        const op = $(this).data('op');
        const orderNumber = $(this).data('order');
        if (!confirm('آیا از انجام این عملیات روی سفارش #' + orderNumber + ' اطمینان دارید؟')) return;

        runOpAction({ op: op, order_number: orderNumber }, function(data) {
            if (op === 'fbm_approve' && data.result && data.result.new_parcels) {
                const labels = data.result.new_parcels.map(function(p) {
                    return '<li><code>' + esc(p.label_id) + '</code> — ' + esc(p.customer_name || '') + '</li>';
                }).join('');
                openModal('لیبل‌های صادرشده برای سفارش #' + esc(orderNumber), '<ul>' + labels + '</ul>');
            }
            loadTab(currentTab, 1, '');
        });
    });

    // جزئیات Express + انتخاب pickup_times
    $(document).on('click', '.wsc-op-exp-details', function() {
        const orderNumber = $(this).data('order');
        openModal('جزئیات سفارش اکسپرس #' + esc(orderNumber), '<p>در حال دریافت...</p>');
        $.post(ajaxUrl, {
            action: 'wsc_order_op_details',
            nonce: nonce,
            vendor_account_id: getVendorId(),
            type: 'express',
            order_number: orderNumber
        }, function(r) {
            if (!r || !r.success) {
                $('#wsc-op-modal-body').html('<p style="color:#b91c1c;">' + esc(r && r.data ? r.data.message : 'خطا') + '</p>');
                return;
            }
            const d = r.data.data || {};
            const times = Array.isArray(d.pickup_times) ? d.pickup_times : [];
            let html = '<p><strong>وضعیت:</strong> <code>' + esc(d.status) + '</code> | <strong>کد رهگیری:</strong> <code>' + esc(d.tracking_id || '—') + '</code></p>';
            html += renderItemsSummary(d.items || []);
            if (d.status === 'pending') {
                html += '<div style="margin-top:14px; padding:12px; background:#f8fafc; border:1px solid #cbd5e1; border-radius:6px;">';
                html += '<label style="font-weight:700;display:block;margin-bottom:6px;">انتخاب زمان تحویل به پیک (pickup_time):</label>';
                html += '<select id="wsc-exp-modal-pickup" style="min-width:220px;"><option value="">خودکار توسط اسنپ</option>';
                times.forEach(function(t) {
                    html += '<option value="' + esc(t) + '">' + esc(t) + '</option>';
                });
                html += '</select> ';
                html += '<button type="button" id="wsc-exp-modal-approve-btn" class="button button-primary" data-order="' + esc(orderNumber) + '">✅ تأیید سفارش با این زمان</button>';
                html += '</div>';
            }
            $('#wsc-op-modal-body').html(html);
        });
    });

    $(document).on('click', '#wsc-exp-modal-approve-btn', function() {
        const orderNumber = $(this).data('order');
        const pickupTime = $('#wsc-exp-modal-pickup').val();
        runOpAction({ op: 'express_approve', order_number: orderNumber, pickup_time: pickupTime }, function() {
            closeModal();
            loadTab('express', 1, '');
        });
    });

    // تأیید کد تحویل POP
    $(document).on('click', '.wsc-op-pop-btn', function() {
        const orderNumber = $(this).data('order');
        const html = '<p>کد تحویل ۶ تا ۱۰ رقمی دریافت‌شده از پیک را وارد کنید:</p>' +
            '<input type="text" id="wsc-pop-code-input" class="ltr" maxlength="10" placeholder="مثلاً 123456" style="width:200px;" /> ' +
            '<button type="button" id="wsc-pop-submit-btn" class="button button-primary" data-order="' + esc(orderNumber) + '">تأیید کد تحویل</button>';
        openModal('تأیید کد تحویل (POP) سفارش #' + esc(orderNumber), html);
    });

    $(document).on('click', '#wsc-pop-submit-btn', function() {
        const orderNumber = $(this).data('order');
        const code = ($('#wsc-pop-code-input').val() || '').trim();
        if (!/^\d{6,10}$/.test(code)) {
            alert('کد تحویل باید عددی و بین ۶ تا ۱۰ رقم باشد.');
            return;
        }
        runOpAction({ op: 'express_verify_pop', order_number: orderNumber, code: code }, function() {
            closeModal();
            loadTab('express', 1, '');
        });
    });

    // مودال لیبل‌های FBM
    $(document).on('click', '.wsc-op-fbm-labels', function() {
        const orderNumber = $(this).data('order');
        openModal('لیبل‌های سفارش FBM #' + esc(orderNumber), '<p>در حال دریافت لیبل‌ها...</p>');
        $.post(ajaxUrl, {
            action: 'wsc_order_op_details',
            nonce: nonce,
            vendor_account_id: getVendorId(),
            type: 'fbm_labels',
            order_number: orderNumber
        }, function(r) {
            if (!r || !r.success) {
                $('#wsc-op-modal-body').html('<p style="color:#b91c1c;">' + esc(r && r.data ? r.data.message : 'خطا') + '</p>');
                return;
            }
            const list = Array.isArray(r.data.data) ? r.data.data : [];
            let html = '<p><strong>لیبل‌های فعلی (' + list.length + '):</strong></p>';
            if (list.length) {
                html += '<ul>' + list.map(function(l) {
                    return '<li><code>' + esc(l.label_id) + '</code> — ' + esc(l.customer_name || '') + '</li>';
                }).join('') + '</ul>';
            } else {
                html += '<p>هنوز لیبلی ثبت نشده است.</p>';
            }
            html += '<hr><div style="display:flex;gap:8px;align-items:center;">' +
                '<label>صدور لیبل جدید (تعداد): <input type="number" id="wsc-fbm-label-qty" value="1" min="1" max="50" style="width:70px;" /></label>' +
                '<button type="button" id="wsc-fbm-create-label-btn" class="button button-primary" data-order="' + esc(orderNumber) + '">➕ صدور لیبل جدید</button>' +
                '</div>';
            $('#wsc-op-modal-body').html(html);
        });
    });

    $(document).on('click', '#wsc-fbm-create-label-btn', function() {
        const orderNumber = $(this).data('order');
        const qty = parseInt($('#wsc-fbm-label-qty').val(), 10) || 1;
        runOpAction({ op: 'fbm_create_labels', order_number: orderNumber, quantity: qty }, function() {
            $('.wsc-op-fbm-labels[data-order="' + orderNumber + '"]').trigger('click');
            loadTab('fbm', 1, '');
        });
    });

    // Normal: بررسی وضعیت RTS و ارسال درخواست Ready-to-Ship
    $('#wsc-norm-check-rts-btn').on('click', function() {
        const pickup = $('#wsc-norm-pickup').val();
        $('#wsc-norm-rts-status').css('color', '#334155').text('در حال بررسی...');
        $.post(ajaxUrl, {
            action: 'wsc_order_op_details',
            nonce: nonce,
            vendor_account_id: getVendorId(),
            type: 'normal_rts_status',
            pickup_time: pickup
        }, function(r) {
            if (!r || !r.success) {
                $('#wsc-norm-rts-status').css('color', '#b91c1c').text(r && r.data ? r.data.message : 'خطا');
                return;
            }
            const pending = !!(r.data.data && r.data.data.exists_pending_inbound_shipment);
            $('#wsc-norm-rts-status')
                .css('color', pending ? '#d97706' : '#15803d')
                .text(pending ? '⏳ درخواست آماده ارسال در حال انتظار وجود دارد.' : '✅ درخواست در حال انتظاری نیست؛ آماده ثبت محموله.');
        });
    });

    $('#wsc-norm-rts-submit-btn').on('click', function() {
        const pickup = $('#wsc-norm-pickup').val();
        const vehicle = $('#wsc-norm-vehicle').val();
        if (!confirm('درخواست آماده ارسال (Ready to Ship) برای تاریخ ' + (pickup || 'امروز') + ' ثبت شود؟')) return;
        runOpAction({
            op: 'normal_ready_to_ship',
            pickup_time: pickup,
            vehicle_type: vehicle
        }, function() {
            $('#wsc-norm-check-rts-btn').trigger('click');
        });
    });

    // Normal: جزئیات سفارش‌ها و لیبل‌های یک محصول تعهدی
    $(document).on('click', '.wsc-op-norm-details', function() {
        const invId = $(this).data('inv-id');
        const title = $(this).data('title');
        openModal('سفارش‌ها و لیبل‌های محصول: ' + esc(title), '<p>در حال دریافت...</p>');
        $.post(ajaxUrl, {
            action: 'wsc_order_op_details',
            nonce: nonce,
            vendor_account_id: getVendorId(),
            type: 'normal_product',
            inventory_product_id: invId,
            pickup_time: $('#wsc-norm-pickup').val()
        }, function(r) {
            if (!r || !r.success) {
                $('#wsc-op-modal-body').html('<p style="color:#b91c1c;">' + esc(r && r.data ? r.data.message : 'خطا') + '</p>');
                return;
            }
            const d = r.data.data || {};
            const labels = Array.isArray(d.labels) ? d.labels : [];
            const orders = Array.isArray(d.orders) ? d.orders : [];
            let html = '<p><strong>لیبل‌ها (سریال الصاق روی کالا):</strong> ' +
                (labels.length ? labels.map(function(l) { return '<code>' + esc(l) + '</code>'; }).join(' ، ') : '<i>هنوز لیبلی ایجاد نشده</i>') + '</p>';
            html += '<table class="wp-list-table widefat fixed striped"><thead><tr>' +
                '<th>شماره سفارش</th><th>تعداد</th><th>مبلغ</th><th>وضعیت</th><th>عملیات</th>' +
            '</tr></thead><tbody>';
            orders.forEach(function(o) {
                html += '<tr>' +
                    '<td>#' + esc(o.order_number) + '</td>' +
                    '<td>' + esc(o.quantity || 1) + '</td>' +
                    '<td>' + fmtPrice(o.total_price || 0) + '</td>' +
                    '<td><code>' + esc(o.status) + '</code></td>' +
                    '<td>' + (o.cancelable
                        ? '<button type="button" class="button button-small wsc-op-reason-btn" data-op="normal_cancel_item" data-dtype="normal" data-action="cancel" data-order="' + esc(o.id) + '" data-items="[]" style="color:#b91c1c;">❌ لغو آیتم</button>'
                        : '—') + '</td>' +
                '</tr>';
            });
            html += '</tbody></table>';
            $('#wsc-op-modal-body').html(html);
        });
    });

    // مودال مشترک لغو و عدم تأمین (واکشی Reasons از API)
    $(document).on('click', '.wsc-op-reason-btn', function() {
        const $btn = $(this);
        const op = $btn.data('op');
        const dtype = $btn.data('dtype');
        const actionType = $btn.data('action');
        const targetId = $btn.data('order');
        let items = [];
        try {
            const raw = $btn.attr('data-items');
            items = raw ? JSON.parse(raw) : [];
        } catch (e) { items = []; }

        const title = (actionType === 'nfc' ? 'ثبت عدم تأمین (NFC)' : 'لغو سفارش / آیتم') + ' #' + esc(targetId);
        openModal(title, '<p>در حال دریافت لیست دلایل مجاز از اسنپ‌شاپ...</p>');

        $.post(ajaxUrl, {
            action: 'wsc_order_op_reasons',
            nonce: nonce,
            vendor_account_id: getVendorId(),
            delivery_type: dtype,
            reason_action: actionType
        }, function(r) {
            if (!r || !r.success || !r.data || !Array.isArray(r.data.reasons)) {
                $('#wsc-op-modal-body').html('<p style="color:#b91c1c;">' + esc(r && r.data ? r.data.message : 'خطا در دریافت دلایل') + '</p>');
                return;
            }
            const reasons = r.data.reasons;
            if (!reasons.length) {
                $('#wsc-op-modal-body').html('<p>هیچ دلیلی برای این عملیات در اسنپ‌شاپ تعریف نشده است.</p>');
                return;
            }
            let html = '<div style="margin-bottom:12px;">' +
                '<label style="font-weight:700;display:block;margin-bottom:6px;">انتخاب دلیل (الزامی):</label>' +
                '<select id="wsc-op-reason-select" style="width:100%;max-width:420px;">';
            reasons.forEach(function(rs) {
                html += '<option value="' + esc(rs.id) + '">' + esc(rs.title) + ' (' + esc(rs.code || rs.id) + ')</option>';
            });
            html += '</select></div>';

            if (items.length && op !== 'normal_cancel_item') {
                html += '<div style="margin-bottom:12px;">' +
                    '<label style="font-weight:700;display:block;margin-bottom:6px;">کالاهای فاقد موجودی (اختیاری - unavailable_inventory_products):</label>';
                items.forEach(function(it) {
                    html += '<label style="display:block;margin-bottom:4px;"><input type="checkbox" class="wsc-op-unavail-chk" value="' + esc(it.vi_id) + '" /> ' +
                        esc(it.title) + (it.sku ? ' <code>' + esc(it.sku) + '</code>' : '') + ' (<code>' + esc(it.vi_id) + '</code>)</label>';
                });
                html += '</div>';
            }

            html += '<button type="button" id="wsc-op-reason-confirm-btn" class="button button-primary" data-op="' + esc(op) + '" data-target="' + esc(targetId) + '">تأیید و ثبت در اسنپ‌شاپ</button>';
            $('#wsc-op-modal-body').html(html);
        });
    });

    $(document).on('click', '#wsc-op-reason-confirm-btn', function() {
        const op = $(this).data('op');
        const targetId = $(this).data('target');
        const reasonId = $('#wsc-op-reason-select').val();
        const unavail = [];
        $('.wsc-op-unavail-chk:checked').each(function() {
            unavail.push($(this).val());
        });

        runOpAction({
            op: op,
            order_number: targetId,
            package_item_id: targetId,
            reason_id: reasonId,
            unavailable_inventory_products: unavail
        }, function() {
            closeModal();
            loadTab(currentTab, 1, '');
        });
    });

    // بارگذاری اولیه تب اول
    loadTab('express', 1, '');
});
