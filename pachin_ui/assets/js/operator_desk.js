(function () {
    'use strict';

    const cfg = window.OPERATOR_DESK_CONFIG || {};
    const apiBase = (cfg.apiBaseUrl || '').replace(/\/+$/, '');
    const apiKey = cfg.apiKey || '';
    const isSandboxMode = Boolean(cfg.sandboxMode);
    const currentUserId = cfg.currentUserId || null;
    const currentUsername = cfg.currentUsername || '';
    const rbac = cfg.rbac || {};

    const state = {
        mainTab: 'pick',       // 'pick' | 'ready'
        pickScope: 'all',      // 'all' | 'express' | 'normal'
        vendors: [],
        warehouses: [],
        hubSettings: {},
        printSettings: {},
        summaryCounts: {},
        expressQueue: { pending: [], awaiting_handover: [], history: [] },
        normalQueuesByVendor: {},
        pickItems: [],         // unified list of items to set aside
        readyOrders: [],       // unified list of orders ready for handover
        knownOrderKeys: new Set(),
        firstLoadDone: false,
        autoPrintEnabled: false,
        pollTimer: null,

        // Active Pick Verify Modal state
        pickModalItem: null,
        pickModalOpenedAt: 0,

        // Active Handover Modal state
        handoverOrder: null,
        handoverStep: 1,
        handoverPendingUnitId: null,
        handoverPendingOpenedAt: 0,
        handoverSubTargetUnitId: null,
        handoverVerifiedLocal: new Set(),
        handoverCanceledLocal: new Set(),

        // Camera state
        cameraStream: null,
        cameraTarget: 'main', // 'main' | 'pick' | 'handover'
        cameraLoopId: null,
        cameraDetectTimer: null,
        cameraHtml5Qr: null,
        cameraHandlingHit: false,
        cameraTorchOn: false,

        // Print preview cache
        lastPrintPayload: null,
    };

    // -------------------------------------------------------------------------
    // Helpers: Audio, Escaping, Digits, Toasts, API
    // -------------------------------------------------------------------------
    function esc(v) {
        return String(v ?? '').replace(/[&<>"']/g, (m) => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
        }[m]));
    }

    function normalizeDigits(str) {
        const fa = '۰۱۲۳۴۵۶۷۸۹';
        const ar = '٠١٢٣٤٥٦٧٨٩';
        return String(str ?? '')
            .replace(/[۰-۹]/g, (d) => String(fa.indexOf(d)))
            .replace(/[٠-٩]/g, (d) => String(ar.indexOf(d)));
    }

    const FA_TO_QWERTY_MAP = {
        'ض': 'Q', 'ً': 'Q', 'ْ': 'Q',
        'ص': 'W', 'ٌ': 'W',
        'ث': 'E', 'ٍ': 'E',
        'ق': 'R',
        'ف': 'T',
        'غ': 'Y', '؛': 'Y',
        'ع': 'U', '،': 'U', ',': 'U', 'َ': 'U',
        'ه': 'I',
        'خ': 'O',
        'ح': 'P',
        'ش': 'A', 'ؤ': 'A',
        'س': 'S', 'ُ': 'S',
        'ی': 'D', 'ي': 'D', 'ِ': 'D',
        'ب': 'F', 'ّ': 'F', 'إ': 'F',
        'ل': 'G', 'ۀ': 'G', 'أ': 'G',
        'ا': 'H', 'آ': 'H',
        'ت': 'J', 'ة': 'J',
        'ن': 'K', '«': 'K',
        'م': 'L', '»': 'L',
        'پ': 'M', 'ئ': 'M', 'ء': 'M',
        'د': 'N', 'ٔ': 'N',
        'ر': 'V', 'ٰ': 'V',
        'ذ': 'B',
        'ز': 'C', 'ژ': 'C',
        'ط': 'X',
        'ظ': 'Z', 'ك': 'Z',
        'ـ': '-',
        '؟': '?', '÷': '/', '×': '*',
    };

    function normalizeScannedBarcode(raw) {
        const digitsNormalized = normalizeDigits(raw)
            .replace(/[\u200C\u200F\u200E]/g, '')
            .replace(/ريال/g, 'R')
            .trim();
        let out = '';
        for (const ch of digitsNormalized) {
            out += (FA_TO_QWERTY_MAP[ch] !== undefined) ? FA_TO_QWERTY_MAP[ch] : ch;
        }
        return out.replace(/\s+/g, '').toUpperCase();
    }

    function toFa(v) {
        if (window.OmsJalali && typeof OmsJalali.toFaDigits === 'function') {
            return OmsJalali.toFaDigits(String(v));
        }
        return String(v);
    }

    function fmtShamsi(val) {
        if (!val) return '-';
        if (window.OmsJalali && typeof OmsJalali.formatShamsiDateTime === 'function') {
            return OmsJalali.formatShamsiDateTime(val);
        }
        return String(val).slice(0, 16);
    }

    function playTone(freq, durationSec, type = 'sine', vol = 0.14) {
        try {
            const Ctx = window.AudioContext || window.webkitAudioContext;
            if (!Ctx) return;
            const ctx = new Ctx();
            const osc = ctx.createOscillator();
            const gain = ctx.createGain();
            osc.type = type;
            osc.frequency.setValueAtTime(freq, ctx.currentTime);
            gain.gain.setValueAtTime(vol, ctx.currentTime);
            gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + durationSec);
            osc.connect(gain);
            gain.connect(ctx.destination);
            osc.start();
            osc.stop(ctx.currentTime + durationSec);
        } catch (e) {}
    }

    function playDing() {
        playTone(880, 0.12, 'sine', 0.14);
        setTimeout(() => playTone(1174, 0.16, 'sine', 0.12), 95);
    }

    function playBuzzer() {
        playTone(210, 0.24, 'sawtooth', 0.16);
        setTimeout(() => playTone(165, 0.28, 'sawtooth', 0.16), 210);
    }

    function playNewOrderChime() {
        playTone(660, 0.11, 'triangle', 0.14);
        setTimeout(() => playTone(880, 0.12, 'triangle', 0.14), 110);
        setTimeout(() => playTone(1046, 0.18, 'triangle', 0.14), 220);
    }

    function showToast(msg, type = 'success') {
        const container = document.getElementById('odToastContainer');
        if (!container) return;
        const clsMap = {
            success: 'bg-success text-white',
            danger: 'bg-danger text-white',
            warning: 'bg-warning text-dark',
            info: 'bg-primary text-white',
        };
        const el = document.createElement('div');
        el.className = `px-3 py-2 rounded-3 shadow fw-bold small ${clsMap[type] || clsMap.info}`;
        el.innerHTML = esc(msg);
        container.appendChild(el);
        setTimeout(() => {
            el.style.opacity = '0';
            el.style.transition = 'opacity 0.25s ease';
            setTimeout(() => el.remove(), 260);
        }, 3200);
    }

    function thumbHtml(url, size = 44) {
        if (url) {
            return `<img src="${esc(url)}" alt="" class="rounded-3 border bg-white flex-shrink-0" style="width:${size}px;height:${size}px;object-fit:contain;" loading="lazy">`;
        }
        return `<div class="rounded-3 border d-flex align-items-center justify-content-center flex-shrink-0" style="width:${size}px;height:${size}px;background:var(--oms-surface-soft);color:var(--oms-muted);"><i class="bi bi-image"></i></div>`;
    }

    function validateIranianMobile(raw, allowEmpty = true) {
        const clean = normalizeDigits(raw).replace(/[\s\-ـ]+/g, '').trim();
        if (clean === '') {
            return allowEmpty
                ? { valid: true, normalized: '', message: '' }
                : { valid: false, normalized: '', message: 'شماره موبایل مشتری الزامی است.' };
        }
        if (!/^09\d{9}$/.test(clean)) {
            return { valid: false, normalized: clean, message: 'شماره موبایل نامعتبر است (باید ۱۱ رقم با شروع ۰۹ باشد).' };
        }
        return { valid: true, normalized: clean, message: '' };
    }

    function buildAuthHeaders(extra = {}, includeSandbox = true) {
        const headers = { 'X-Api-Key': apiKey, ...extra };
        if (includeSandbox && isSandboxMode) headers['X-OMS-SANDBOX'] = '1';
        if (currentUserId) headers['X-User-Id'] = String(currentUserId);
        if (currentUsername) headers['X-Username'] = currentUsername;
        if (window.PACHIN_AUTH_CONTEXT) {
            if (window.PACHIN_AUTH_CONTEXT.sessionToken) {
                headers['X-User-Session-Token'] = window.PACHIN_AUTH_CONTEXT.sessionToken;
            }
            if (window.PACHIN_AUTH_CONTEXT.isTrueSuperAdmin && window.PACHIN_AUTH_CONTEXT.previewRoleId) {
                headers['X-Preview-Role-Id'] = String(window.PACHIN_AUTH_CONTEXT.previewRoleId);
            }
        }
        return headers;
    }

    async function apiCall(path, method = 'GET', body = null) {
        const headers = buildAuthHeaders();
        const opts = { method, headers };
        if (body !== null) {
            headers['Content-Type'] = 'application/json';
            opts.body = JSON.stringify(body);
        }
        const res = await fetch(`${apiBase}/oms/${path}`, opts);
        const data = await res.json().catch(() => ({ success: false, message: `HTTP ${res.status}` }));
        if (!res.ok || !data.success) {
            const err = new Error(data.message || `HTTP ${res.status}`);
            err.httpStatus = res.status;
            err.errorCode = data.error_code || '';
            err.context = data.context || {};
            throw err;
        }
        return data;
    }

    async function enqueueRealPrintQueue(printType, payload, opts = {}) {
        const forceReal = Boolean(opts.forceReal);
        if (isSandboxMode && !forceReal) return { skipped_sandbox: true };
        const res = await fetch(`${apiBase}/print_queue.php`, {
            method: 'POST',
            headers: buildAuthHeaders({ 'Content-Type': 'application/json' }, !forceReal),
            body: JSON.stringify({ action: 'enqueue', print_type: printType, is_manual: 1, ...payload }),
        });
        const data = await res.json().catch(() => ({ success: false, message: `HTTP ${res.status}` }));
        if (!res.ok || !data.success) {
            throw new Error(data.message || 'خطا در ارسال به صف چاپگر مغازه');
        }
        return data;
    }

    function focusMainInput() {
        if (document.querySelector('.modal.show')) return;
        const el = document.getElementById('odSmartInput');
        if (el && window.innerWidth >= 992) {
            el.focus();
        }
    }

    // -------------------------------------------------------------------------
    // Data Loading & Normalization (Express + Normal unified!)
    // -------------------------------------------------------------------------
    async function loadAllData(silent = false) {
        try {
            const summary = await apiCall('hub_summary.php');
            const cancelBadge = document.getElementById('odCancelAlertBadge');
            if (cancelBadge && summary.cancellations) {
                const cTotal = Number(summary.cancellations.open_post_handover_total || 0);
                cancelBadge.textContent = cTotal;
                cancelBadge.classList.toggle('d-none', cTotal <= 0);
            }
            state.summaryCounts = summary.counts || {};
            state.hubSettings = summary.hub_settings || {};
            if (Array.isArray(summary.vendors)) state.vendors = summary.vendors;
            if (Array.isArray(summary.warehouses)) state.warehouses = summary.warehouses;

            // Update global header notification badges if present
            const totalUnpicked = Number(state.summaryCounts.pack_pending_total ?? 0);
            window.dispatchEvent(new CustomEvent('pachin:oms-pending-count', { detail: { count: totalUnpicked } }));

            const tasks = [];
            if (rbac.canStation2 !== false) {
                tasks.push(
                    apiCall('express_ops.php?action=queue')
                        .then((d) => { state.expressQueue = d; })
                        .catch(() => {})
                );
            }
            if (rbac.canStation1 !== false) {
                const vendorIds = state.vendors.length > 0
                    ? state.vendors.map((v) => v.id)
                    : [1];
                vendorIds.forEach((vid) => {
                    tasks.push(
                        apiCall(`normal_ops.php?action=queue&vendor_id=${encodeURIComponent(vid)}`)
                            .then((d) => { state.normalQueuesByVendor[vid] = d; })
                            .catch(() => {})
                    );
                });
            }
            await Promise.all(tasks);
            rebuildUnifiedLists();
            renderHeroCards();
            renderTables();
            checkNewlyArrivedOrders();

            // Keep open handover modal synced if refreshed
            if (state.handoverOrder && document.getElementById('odHandoverModal')?.classList.contains('show')) {
                const updated = state.readyOrders.find((o) => o.order_number === state.handoverOrder.order_number);
                if (updated) {
                    state.handoverOrder = updated;
                    renderHandoverItems();
                }
            }
        } catch (err) {
            if (isSandboxMode && err.errorCode === 'SANDBOX_NOT_INITIALIZED' && !state._sbAutoTried) {
                state._sbAutoTried = true;
                try {
                    await apiCall('sandbox/init-or-reset', 'POST', {});
                    return loadAllData(silent);
                } catch (e2) {}
            }
            if (!silent) showToast(err.message, 'danger');
        }
    }

    function rebuildUnifiedLists() {
        const pickList = [];
        const readyList = [];

        // 1. Express / Website / FBM Pending (need picking)
        (state.expressQueue.pending || []).forEach((order) => {
            const units = Array.isArray(order.units) && order.units.length > 0 ? order.units : [order];
            units.forEach((u) => {
                if (u.state === 'RESERVED') {
                    const uid = Number(u.unit_id || u.id);
                    pickList.push({
                        kind: 'express',
                        kindLabel: order.channel_label || order.shipping_type || 'اکسپرس',
                        unit_id: uid,
                        barcode_tag: `U-${uid}`,
                        order_number: order.order_number || String(uid),
                        snapp_order_number: order.snapp_order_number || '',
                        customer_name: order.customer_name || 'مشتری',
                        sku: u.shipped_sku || u.ordered_sku || order.shipped_sku || order.ordered_sku || '',
                        product_name: u.shipped_name || u.full_name || u.model_name || u.shipped_sku || u.ordered_sku || '',
                        size: u.shipped_size || u.size || '-',
                        color_name: u.color_name || '',
                        image_url: u.image_url || order.image_url || '',
                        warehouse_label: u.display_source_label || u.display_source_code || order.display_source_label || 'خودکار',
                        delivery_time: u.delivery_time || order.delivery_time || '',
                        delivery_time_display: u.delivery_time_display || order.delivery_time_display || '',
                        requires_pop: Boolean(order.requires_pop),
                        is_snapp_express: Boolean(order.is_snapp_express),
                        needs_snapp_confirm: Boolean(order.needs_snapp_confirm),
                        snapp_status: order.snapp_status || '',
                        snapp_approved_at: order.snapp_approved_at || null,
                        is_canceled_by_snapp: Boolean(order.is_canceled_by_snapp || u.is_canceled_by_snapp),
                        cancel_stage: order.cancel_stage || u.cancel_stage || null,
                        created_at: order.created_at || u.created_at || '',
                        raw_order: order,
                        raw_unit: u,
                    });
                }
            });
        });

        // 2. Normal Warehouse Due Items (need setting aside)
        Object.entries(state.normalQueuesByVendor).forEach(([vid, nq]) => {
            const vendorObj = state.vendors.find((v) => String(v.id) === String(vid));
            const vendorName = vendorObj ? (vendorObj.name || vendorObj.code || '') : '';
            const dueRows = [
                ...(nq.commitment_due || []).map((r) => ({ ...r, _subLabel: 'ارسال به انبار' })),
                ...(nq.consignment_due || []).map((r) => ({ ...r, _subLabel: 'امانی انبار' })),
            ];
            dueRows.forEach((r) => {
                const uid = Number(r.unit_id || r.id);
                pickList.push({
                    kind: 'normal',
                    kindLabel: vendorName ? `انبار (${vendorName})` : r._subLabel,
                    vendor_id: parseInt(vid, 10),
                    unit_id: uid,
                    barcode_tag: `U-${uid}`,
                    order_number: r.order_number || String(uid),
                    customer_name: vendorName || 'انبار اسنپ',
                    sku: r.ordered_sku || '',
                    product_name: r.full_name || r.ordered_sku || '',
                    size: r.size || '-',
                    color_name: r.color_name || '',
                    image_url: r.image_url || '',
                    warehouse_label: r.source_location_code || 'خودکار',
                    created_at: r.pickup_date || r.created_at || '',
                    raw_unit: r,
                });
            });
        });

        // 3. Ready for Courier Handover (Express / Website / FBM awaiting_handover)
        (state.expressQueue.awaiting_handover || []).forEach((order) => {
            const units = Array.isArray(order.units) && order.units.length > 0 ? order.units : [order];
            readyList.push({
                kind: 'express',
                order_number: order.order_number || String(order.unit_id),
                snapp_order_number: order.snapp_order_number || '',
                unit_id: Number(order.unit_id || units[0]?.unit_id || 0),
                customer_name: order.customer_name || 'مشتری',
                channel_label: order.channel_label || order.shipping_type || 'اکسپرس',
                shipping_type: order.shipping_type || 'EXPRESS',
                requires_pop: Boolean(order.requires_pop),
                is_snapp_express: Boolean(order.is_snapp_express),
                needs_snapp_confirm: Boolean(order.needs_snapp_confirm),
                delivery_time: order.delivery_time || '',
                delivery_time_display: order.delivery_time_display || '',
                snapp_status: order.snapp_status || '',
                snapp_approved_at: order.snapp_approved_at || null,
                biker_name: order.biker_name || '',
                biker_mobile: order.biker_mobile || '',
                customer_mobile: order.customer_mobile || '',
                customer_neighborhood: order.customer_neighborhood || '',
                is_canceled_by_snapp: Boolean(order.is_canceled_by_snapp),
                cancel_stage: order.cancel_stage || null,
                state: order.state,
                units,
                raw_order: order,
            });
        });

        state.pickItems = pickList;
        state.readyOrders = readyList;
    }

    function checkNewlyArrivedOrders() {
        const currentExpressKeys = new Set();
        const newlyArrivedOrders = [];

        (state.expressQueue.pending || []).forEach((o) => {
            const key = `E:${o.order_number || o.unit_id}`;
            currentExpressKeys.add(key);
            if (state.firstLoadDone && !state.knownOrderKeys.has(key)) {
                newlyArrivedOrders.push(o);
            }
        });
        state.pickItems.filter((x) => x.kind === 'normal').forEach((x) => {
            const key = `N:${x.unit_id}`;
            currentExpressKeys.add(key);
            if (state.firstLoadDone && !state.knownOrderKeys.has(key)) {
                playNewOrderChime();
            }
        });

        if (newlyArrivedOrders.length > 0) {
            playNewOrderChime();
            showToast(`${toFa(newlyArrivedOrders.length)} سفارش جدید وارد شد — در لیست جمع‌آوری بالا قرار گرفت.`, 'warning');
        }

        state.knownOrderKeys = currentExpressKeys;
        state.firstLoadDone = true;
    }

    // -------------------------------------------------------------------------
    // Render Hero Cards & Clean 2-Tab Tables
    // -------------------------------------------------------------------------
    function renderHeroCards() {
        const normalNew = state.pickItems.filter((i) => i.kind === 'normal').length;
        const expressNew = state.pickItems.filter((i) => i.kind === 'express').length;
        const normalReady = Number(state.summaryCounts.ready_handover_normal ?? 0);
        const expressReady = state.readyOrders.length;

        const setCount = (id, val, isRedBox = false) => {
            const el = document.getElementById(id);
            if (!el) return;
            el.textContent = toFa(val);
            if (isRedBox) el.classList.toggle('is-zero', val === 0);
        };

        setCount('odNormalNewCount', normalNew, true);
        setCount('odNormalReadyCount', normalReady, false);
        setCount('odExpressNewCount', expressNew, true);
        setCount('odExpressReadyCount', expressReady, false);
        setCount('odTabPickBadge', state.pickItems.length, false);
        setCount('odTabReadyBadge', state.readyOrders.length, false);

        const isNormalActive = state.mainTab === 'pick' && state.pickScope === 'normal';
        const isExpressActive = state.mainTab === 'pick' && state.pickScope === 'express';
        const isHandoverActive = state.mainTab === 'ready';

        const cardNormal = document.getElementById('odCardNormal');
        cardNormal?.classList.toggle('od-hero-primary', isNormalActive);
        cardNormal?.classList.toggle('od-hero-active', isNormalActive);

        const cardExpress = document.getElementById('odCardExpress');
        cardExpress?.classList.toggle('od-hero-primary', isExpressActive);
        cardExpress?.classList.toggle('od-hero-active', isExpressActive);

        const cardHandover = document.getElementById('odCardCourierHandover');
        cardHandover?.classList.toggle('od-hero-primary', isHandoverActive);
        cardHandover?.classList.toggle('od-hero-active', isHandoverActive);
    }

    function fmtDeliveryTimeFa(raw, display) {
        if (display && String(display).trim() !== '') return String(display).trim();
        const s = String(raw || '').trim();
        if (!s) return '';
        const toFaLocal = (v) => String(v).replace(/\d/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[Number(d)]);
        const toEnLocal = (v) => String(v).replace(/[۰-۹]/g, (d) => String('۰۱۲۳۴۵۶۷۸۹'.indexOf(d))).replace(/[٠-٩]/g, (d) => String('٠١٢٣٤٥٦٧٨٩'.indexOf(d)));
        let prefix = '';
        let body = s;
        if (body.startsWith('ثبت:')) {
            prefix = 'ثبت: ';
            body = body.slice('ثبت:'.length).trim();
        }
        const g2j = (gy, gm, gd) => {
            const gdm = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];
            const gy2 = gm > 2 ? gy + 1 : gy;
            let days = 355666 + (365 * gy) + Math.floor((gy2 + 3) / 4) - Math.floor((gy2 + 99) / 100) + Math.floor((gy2 + 399) / 400) + gd + gdm[gm - 1];
            let jy = -1595 + (33 * Math.floor(days / 12053));
            days %= 12053;
            jy += 4 * Math.floor(days / 1461);
            days %= 1461;
            if (days > 365) { jy += Math.floor((days - 1) / 365); days = (days - 1) % 365; }
            const jm = days < 186 ? 1 + Math.floor(days / 31) : 7 + Math.floor((days - 186) / 30);
            const jd = days < 186 ? 1 + (days % 31) : 1 + ((days - 186) % 30);
            return [jy, jm, jd];
        };
        const parseDt = (txt) => {
            const t = toEnLocal(txt.trim());
            let m = t.match(/^(\d{1,2})[-\/](\d{1,2})[-\/](\d{4})(?:[ T]+(\d{1,2}):(\d{2})(?::\d{2})?)?$/);
            let y, mo, d, h = 0, mi = 0, hasTime = false;
            if (m) {
                d = +m[1]; mo = +m[2]; y = +m[3];
                if (m[4] !== undefined) { hasTime = true; h = +m[4]; mi = +m[5]; }
            } else {
                m = t.match(/^(\d{4})[-\/](\d{1,2})[-\/](\d{1,2})(?:[ T]+(\d{1,2}):(\d{2})(?::\d{2})?)?$/);
                if (!m) return null;
                y = +m[1]; mo = +m[2]; d = +m[3];
                if (m[4] !== undefined) { hasTime = true; h = +m[4]; mi = +m[5]; }
            }
            const dt = new Date(y, mo - 1, d, h, mi, 0);
            if (isNaN(dt.getTime())) return null;
            return { y, mo, d, dt, hasTime, timeStr: `${String(h).padStart(2, '0')}:${String(mi).padStart(2, '0')}`, key: `${y}-${String(mo).padStart(2, '0')}-${String(d).padStart(2, '0')}` };
        };
        const now = new Date();
        const today = new Date(now.getFullYear(), now.getMonth(), now.getDate());
        const wNames = ['یکشنبه', 'دوشنبه', 'سه‌شنبه', 'چهارشنبه', 'پنجشنبه', 'جمعه', 'شنبه'];
        const mNames = ['', 'فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور', 'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند'];
        const fmtD = (p) => {
            const diff = Math.round((new Date(p.y, p.mo - 1, p.d) - today) / 86400000);
            const rel = diff === 0 ? 'امروز ' : diff === 1 ? 'فردا ' : diff === 2 ? 'پسفردا ' : diff === -1 ? 'دیروز ' : '';
            const [, jm, jd] = g2j(p.y, p.mo, p.d);
            return toFaLocal(`${rel}${wNames[p.dt.getDay()]} ${jd} ${mNames[jm]}`);
        };
        const parts = body.split(/\s+(?:تا|to|-)\s+/i);
        if (parts.length === 2) {
            const p1 = parseDt(parts[0]);
            const p2 = parseDt(parts[1]);
            if (p1 && p2) {
                if (p1.key === p2.key) {
                    return prefix + toFaLocal(p1.hasTime && p2.hasTime ? `${fmtD(p1)} ساعت ${p1.timeStr} تا ${p2.timeStr}` : fmtD(p1));
                }
                const s1 = fmtD(p1) + (p1.hasTime ? ` ساعت ${p1.timeStr}` : '');
                const s2 = fmtD(p2) + (p2.hasTime ? ` ساعت ${p2.timeStr}` : '');
                return prefix + toFaLocal(`${s1} تا ${s2}`);
            }
        }
        const single = parseDt(body);
        if (single) return prefix + toFaLocal(single.hasTime ? `${fmtD(single)} ساعت ${single.timeStr}` : fmtD(single));
        return prefix + toFaLocal(body);
    }

    function renderTables() {
        // Tab 1: Picking Table
        const pickBody = document.getElementById('odPickTableBody');
        if (pickBody) {
            const rows = state.pickItems.filter((it) => state.pickScope === 'all' || it.kind === state.pickScope);
            if (rows.length === 0) {
                pickBody.innerHTML = `
                    <tr>
                        <td colspan="5" class="text-center py-5">
                            <i class="bi bi-check-circle-fill text-success fs-1 d-block mb-2"></i>
                            <div class="fw-bold fs-6">عالی! هیچ سفارشی در صف جمع‌آوری نمانده است.</div>
                            <div class="small text-muted">به محض ورود سفارش جدید، اینجا نمایش داده می‌شود.</div>
                        </td>
                    </tr>
                `;
            } else {
                pickBody.innerHTML = rows.map((it) => {
                    const kindBadge = it.kind === 'express'
                        ? `<span class="badge bg-danger-subtle text-danger border border-danger-subtle">${esc(it.kindLabel)}</span>`
                        : `<span class="badge bg-primary-subtle text-primary border border-primary-subtle">${esc(it.kindLabel)}</span>`;
                    const delBadge = it.delivery_time
                        ? `<span class="badge bg-warning-subtle text-dark border border-warning-subtle" title="${esc(it.delivery_time)}"><i class="bi bi-clock"></i> ${esc(fmtDeliveryTimeFa(it.delivery_time, it.delivery_time_display))}</span>`
                        : '';
                    const confirmBadge = it.needs_snapp_confirm
                        ? `<span class="badge bg-warning text-dark">منتظر تایید اسنپ</span>`
                        : '';
                    const isUrgent = it.kind === 'express';
                    const isCanceled = Boolean(it.is_canceled_by_snapp);
                    const cancelStrikeStyle = isCanceled ? 'text-decoration:line-through; text-decoration-color:#dc2626; text-decoration-thickness:2px;' : '';
                    const cancelBadge = isCanceled
                        ? '<span class="badge bg-danger"><i class="bi bi-x-octagon-fill me-1"></i>لغوشده — تحویل مسدود</span>'
                        : '';
                    return `
                        <tr class="od-pick-row ${isCanceled ? 'is-canceled table-danger' : (isUrgent ? 'od-row-urgent' : '')}" onclick="OperatorDesk.openPickModal(${it.unit_id}, '${it.kind}')">
                            <td>
                                <div class="d-flex align-items-center gap-2">
                                    ${thumbHtml(it.image_url, 46)}
                                    <div>
                                        <div class="fw-bold" style="${cancelStrikeStyle}">${esc(it.product_name)}</div>
                                        <div class="d-flex flex-wrap align-items-center gap-1 mt-1">
                                            <span class="badge bg-dark">سایز ${esc(it.size)}</span>
                                            ${rbac.showSalesSource !== false ? kindBadge : ''}
                                            ${delBadge}
                                            ${confirmBadge}
                                            ${cancelBadge}
                                            <span class="small text-muted">${esc(it.customer_name)}</span>
                                        </div>
                                    </div>
                                </div>
                            </td>
                            <td>
                                <div class="fw-bold font-monospace" style="${cancelStrikeStyle}">#${esc(it.order_number)}</div>
                                <div class="small font-monospace text-muted">${esc(it.barcode_tag)} · ${esc(it.sku)}</div>
                            </td>
                            <td>
                                <span class="badge bg-secondary-subtle text-dark border">${esc(it.warehouse_label)}</span>
                            </td>
                            <td class="fw-bold">۱ جفت</td>
                            <td class="text-center text-nowrap">
                                <div class="d-inline-flex flex-wrap gap-1 justify-content-center">
                                    ${it.needs_snapp_confirm ? `
                                        <button type="button" class="btn btn-xs btn-success fw-bold" onclick="event.stopPropagation(); OperatorDesk.approveExpressOrder(${it.unit_id})" title="تایید سفارش در پنل اسنپ پیش از تحویل پیک">
                                            <i class="bi bi-check2-circle"></i> تایید اسنپ
                                        </button>
                                    ` : ''}
                                    ${(rbac.canStation2Print !== false || rbac.canStation1 !== false) ? `
                                        <button type="button" class="btn btn-xs btn-outline-dark fw-bold" onclick="event.stopPropagation(); OperatorDesk.printOrderByUnit(${it.unit_id})" title="چاپ فیش ۵۷mm و بارکدهای تکی (U-ID) برای چسباندن روی جعبه">
                                            <i class="bi bi-printer"></i> چاپ بارکد
                                        </button>
                                    ` : ''}
                                    <button type="button" class="btn btn-xs btn-primary fw-bold" onclick="event.stopPropagation(); OperatorDesk.openPickModal(${it.unit_id}, '${it.kind}')">
                                        <i class="bi bi-check2-square"></i> کنارگذاری
                                    </button>
                                </div>
                            </td>
                        </tr>
                    `;
                }).join('');
            }
        }

        // Tab 2: Ready for Courier Handover Table
        const readyBody = document.getElementById('odReadyTableBody');
        if (readyBody) {
            if (state.readyOrders.length === 0) {
                readyBody.innerHTML = `
                    <tr>
                        <td colspan="5" class="text-center py-5 text-muted">
                            <i class="bi bi-inbox fs-2 d-block mb-2"></i>
                            سفارشی در انتظار تحویل به پیک نیست.
                        </td>
                    </tr>
                `;
            } else {
                readyBody.innerHTML = state.readyOrders.map((ord) => {
                    const tot = ord.units.length;
                    const first = ord.units[0] || {};
                    const summaryTitle = tot > 1
                        ? `${esc(first.full_name || first.ordered_sku || '')} و ${toFa(tot - 1)} قلم دیگر`
                        : `${esc(first.full_name || first.ordered_sku || '')} (سایز ${esc(first.size || '-')})`;
                    const isCanceledOrd = Boolean(ord.is_canceled_by_snapp);
                    const ordStrikeStyle = isCanceledOrd ? 'text-decoration:line-through; text-decoration-color:#dc2626; text-decoration-thickness:2px;' : '';
                    const statusBadge = isCanceledOrd
                        ? '<span class="badge bg-danger"><i class="bi bi-x-octagon-fill me-1"></i>لغوشده — تحویل مسدود</span>'
                        : (ord.state === 'HANDOVER_PENDING_VERIFICATION'
                            ? '<span class="badge bg-warning text-dark">در انتظار تایید شبکه اسنپ</span>'
                            : (ord.requires_pop
                                ? '<span class="badge bg-warning-subtle text-dark border border-warning">در انبار کنارگذاری — منتظر POP</span>'
                                : '<span class="badge bg-success-subtle text-success border border-success-subtle">در انبار کنارگذاری — آماده تحویل به پست/پیک</span>'));
                    const handoverBtnLabel = ord.requires_pop
                        ? '<i class="bi bi-bicycle me-1"></i> تحویل به پیک (POP)'
                        : '<i class="bi bi-box-arrow-up-right me-1"></i> تحویل به پست/پیک';
                    return `
                        <tr class="od-pick-row ${isCanceledOrd ? 'is-canceled table-danger' : ''}" onclick="OperatorDesk.openHandoverModal('${esc(ord.order_number)}')">
                            <td>
                                <div class="d-flex align-items-center gap-2">
                                    ${thumbHtml(first.image_url, 42)}
                                    <div>
                                        <div class="fw-bold" style="${ordStrikeStyle}">${esc(ord.customer_name)}</div>
                                        <div class="small font-monospace text-muted" style="${ordStrikeStyle}">#${esc(ord.order_number)}</div>
                                        ${ord.delivery_time ? `<div class="small text-warning-emphasis fw-semibold" title="${esc(ord.delivery_time)}"><i class="bi bi-clock"></i> ${esc(fmtDeliveryTimeFa(ord.delivery_time, ord.delivery_time_display))}</div>` : ''}
                                    </div>
                                </div>
                            </td>
                            <td>
                                <div class="fw-semibold small" style="${ordStrikeStyle}">${summaryTitle}</div>
                                <span class="badge bg-primary-subtle text-primary border border-primary-subtle">${toFa(tot)} قلم</span>
                            </td>
                            <td>
                                <span class="badge bg-info-subtle text-dark border">${esc(ord.channel_label)}</span>
                            </td>
                            <td>${statusBadge}</td>
                            <td class="text-center text-nowrap">
                                <div class="d-inline-flex flex-wrap gap-1 justify-content-center">
                                    ${ord.needs_snapp_confirm ? `
                                        <button type="button" class="btn btn-sm btn-outline-success fw-bold" onclick="event.stopPropagation(); OperatorDesk.approveExpressOrder(${ord.unit_id})">
                                            <i class="bi bi-check2-circle"></i> تایید اسنپ
                                        </button>
                                    ` : ''}
                                    ${(!isCanceledOrd && ord.state === 'PICKED_AND_PACKED' && tot === 1) ? `
                                        <button type="button" class="btn btn-sm btn-outline-danger fw-bold" onclick="event.stopPropagation(); OperatorDesk.undoPickUnit(${first.unit_id || ord.unit_id})" title="بازگشت به نیازمند کنارگذاری">
                                            <i class="bi bi-arrow-counterclockwise"></i> بازگشت
                                        </button>
                                    ` : ''}
                                    <button type="button" class="btn btn-sm btn-success fw-bold px-3" onclick="event.stopPropagation(); OperatorDesk.openHandoverModal('${esc(ord.order_number)}')">
                                        ${handoverBtnLabel}
                                    </button>
                                </div>
                            </td>
                        </tr>
                    `;
                }).join('');
            }
        }
    }

    function switchMainTab(tab) {
        state.mainTab = tab;
        document.getElementById('odTabBtnPick')?.classList.toggle('active', tab === 'pick');
        document.getElementById('odTabBtnReady')?.classList.toggle('active', tab === 'ready');
        document.getElementById('odPanePick')?.classList.toggle('d-none', tab !== 'pick');
        document.getElementById('odPaneReady')?.classList.toggle('d-none', tab !== 'ready');
        document.getElementById('odScopeFilterWrap')?.classList.toggle('d-none', tab !== 'pick');
        renderHeroCards();
    }

    function filterPickScope(scope) {
        if (state.mainTab === 'pick' && state.pickScope === scope && (scope === 'normal' || scope === 'express')) {
            scope = 'all';
        }
        state.pickScope = scope;
        if (state.mainTab !== 'pick') switchMainTab('pick');
        ['all', 'express', 'normal'].forEach((k) => {
            const btn = document.getElementById(`odFilter${k.charAt(0).toUpperCase() + k.slice(1)}`);
            if (!btn) return;
            btn.className = `btn fw-bold ${scope === k ? 'btn-primary' : 'btn-outline-secondary'}`;
        });
        renderHeroCards();
        renderTables();
    }

    // -------------------------------------------------------------------------
    // Central Smart Scanner Routing & Instant Suggestions
    // -------------------------------------------------------------------------
    function parseUnitBarcode(raw) {
        const clean = normalizeScannedBarcode(raw);
        const m = clean.match(/^U[\-\s]?(\d+)$/);
        return m ? parseInt(m[1], 10) : null;
    }

    function handleSmartScan(rawValue) {
        const qOrig = normalizeDigits(rawValue).trim();
        const qCode = normalizeScannedBarcode(rawValue);
        hideSuggestions();
        if (!qOrig) return;

        const qCodeLower = qCode.toLowerCase();
        const qOrigLower = qOrig.toLowerCase();
        const unitIdFromTag = parseUnitBarcode(qCode);

        // 1. Check Picking Queue using barcode/code-normalized value first (exact unit U-id, SKU, or order #)
        let pickMatch = null;
        if (unitIdFromTag) {
            pickMatch = state.pickItems.find((i) => i.unit_id === unitIdFromTag);
        }
        if (!pickMatch && qCodeLower) {
            pickMatch = state.pickItems.find((i) =>
                (i.sku && i.sku.toLowerCase() === qCodeLower) ||
                (i.order_number && i.order_number.toLowerCase() === qCodeLower) || (i.snapp_order_number && i.snapp_order_number.toLowerCase() === qCodeLower)
            );
        }
        if (pickMatch) {
            playDing();
            openPickModal(pickMatch.unit_id, pickMatch.kind);
            return;
        }

        // 2. Check Ready-for-Handover Queue (code match first, then original Persian customer name)
        let readyMatch = null;
        if (unitIdFromTag) {
            readyMatch = state.readyOrders.find((o) => o.units.some((u) => Number(u.unit_id || u.id) === unitIdFromTag));
        }
        if (!readyMatch && qCodeLower) {
            readyMatch = state.readyOrders.find((o) =>
                (o.order_number && o.order_number.toLowerCase() === qCodeLower) || (o.snapp_order_number && o.snapp_order_number.toLowerCase() === qCodeLower) ||
                o.units.some((u) => (u.ordered_sku || '').toLowerCase() === qCodeLower || (u.shipped_sku || '').toLowerCase() === qCodeLower)
            );
        }
        if (!readyMatch) {
            readyMatch = state.readyOrders.find((o) =>
                (o.order_number && o.order_number.toLowerCase() === qOrigLower) ||
                (o.customer_name && o.customer_name.toLowerCase().includes(qOrigLower))
            );
        }
        if (readyMatch) {
            playDing();
            openHandoverModal(readyMatch.order_number, unitIdFromTag || null);
            return;
        }

        // 3. Fall back to original Persian string for customer or product/model name search
        const partialPick = state.pickItems.find((i) =>
            (i.customer_name || '').toLowerCase().includes(qOrigLower) ||
            (i.product_name || '').toLowerCase().includes(qOrigLower)
        );
        if (partialPick) {
            openPickModal(partialPick.unit_id, partialPick.kind);
            return;
        }

        playBuzzer();
        showToast(`موردی با کد یا نام «${qOrig}» در صف جمع‌آوری یا تحویل پیدا نشد.`, 'warning');
    }

    function renderSmartSuggestions(rawValue) {
        const box = document.getElementById('odSuggestDropdown');
        if (!box) return;
        const q = normalizeDigits(rawValue).trim().toLowerCase();
        if (q.length < 2) {
            hideSuggestions();
            return;
        }

        const hits = [];
        state.readyOrders.forEach((o) => {
            if ((o.customer_name || '').toLowerCase().includes(q) || (o.order_number || '').toLowerCase().includes(q) || (o.snapp_order_number || '').toLowerCase().includes(q)) {
                hits.push({
                    type: 'handover',
                    title: `${o.customer_name} — #${o.order_number}`,
                    sub: `آماده تحویل پیک (${toFa(o.units.length)} قلم)`,
                    badge: 'تحویل پیک',
                    badgeCls: 'bg-success',
                    action: () => openHandoverModal(o.order_number),
                });
            }
        });
        state.pickItems.forEach((i) => {
            if (
                (i.customer_name || '').toLowerCase().includes(q) ||
                (i.order_number || '').toLowerCase().includes(q) ||
                (i.product_name || '').toLowerCase().includes(q) ||
                (i.sku || '').toLowerCase().includes(q) ||
                i.barcode_tag.toLowerCase().includes(q)
            ) {
                hits.push({
                    type: 'pick',
                    title: `${i.product_name} (سایز ${i.size})`,
                    sub: `${i.customer_name} · #${i.order_number} · ${i.barcode_tag}`,
                    badge: 'کنارگذاری',
                    badgeCls: 'bg-primary',
                    action: () => openPickModal(i.unit_id, i.kind),
                });
            }
        });

        const top = hits.slice(0, 8);
        if (top.length === 0) {
            hideSuggestions();
            return;
        }

        box.innerHTML = top.map((h, idx) => `
            <div class="od-suggest-item" data-sidx="${idx}">
                <div>
                    <div class="fw-bold small">${esc(h.title)}</div>
                    <div class="small text-muted">${esc(h.sub)}</div>
                </div>
                <span class="badge ${h.badgeCls}">${h.badge}</span>
            </div>
        `).join('');
        box.querySelectorAll('.od-suggest-item').forEach((el) => {
            el.addEventListener('click', () => {
                const idx = parseInt(el.getAttribute('data-sidx'), 10);
                hideSuggestions();
                document.getElementById('odSmartInput').value = '';
                if (top[idx]) top[idx].action();
            });
        });
        box.classList.remove('d-none');
    }

    function hideSuggestions() {
        document.getElementById('odSuggestDropdown')?.classList.add('d-none');
    }

    function openCourierQuickSearch() {
        switchMainTab('ready');
        const inp = document.getElementById('odSmartInput');
        if (inp) {
            inp.value = '';
            inp.focus();
            inp.placeholder = 'نام مشتری یا شماره سفارش پیک را تایپ یا اسکن کنید...';
        }
        if (state.readyOrders.length === 1) {
            openHandoverModal(state.readyOrders[0].order_number);
        } else if (state.readyOrders.length === 0) {
            showToast('در حال حاضر سفارشی در صف تحویل به پیک نیست.', 'info');
        }
    }

    // -------------------------------------------------------------------------
    // WORKFLOW A: DOUBLE-SCAN PICK VERIFICATION MODAL
    // -------------------------------------------------------------------------
    function openPickModal(unitId, kind = null) {
        const item = state.pickItems.find((i) => i.unit_id === Number(unitId) && (!kind || i.kind === kind));
        if (!item) {
            showToast('این قلم قبلاً پردازش شده است.', 'info');
            return;
        }
        state.pickModalItem = item;
        state.pickModalOpenedAt = Date.now();

        document.getElementById('odPvTypeBadge').textContent = item.kindLabel;
        document.getElementById('odPvTypeBadge').className = `badge fs-6 ${item.kind === 'express' ? 'bg-danger' : 'bg-primary'}`;
        document.getElementById('odPvOrderTitle').textContent = `سفارش #${item.order_number}`;
        document.getElementById('odPvCustomerMeta').textContent = `${item.customer_name} · SKU: ${item.sku}`;
        document.getElementById('odPvProductName').textContent = item.product_name;
        document.getElementById('odPvSizeBadge').textContent = `سایز ${item.size}`;
        document.getElementById('odPvWarehouseBadge').textContent = item.warehouse_label;
        document.getElementById('odPvBarcodeText').textContent = `${item.barcode_tag}  |  ${item.sku}`;

        const photoBox = document.getElementById('odPvPhotoBox');
        photoBox.innerHTML = item.image_url
            ? `<img src="${esc(item.image_url)}" alt="${esc(item.product_name)}">`
            : '<i class="bi bi-image display-2 text-muted"></i>';

        const scanInp = document.getElementById('odPvSecondScanInput');
        scanInp.value = '';
        document.getElementById('odPvMismatchAlert').classList.add('d-none');
        document.getElementById('odPvScanBox').classList.remove('is-error');
        document.getElementById('odPvSubDrawer').classList.add('d-none');

        // Show express-only buttons (substitution, cancel, receipt print, Snapp delivery/confirm)
        const isExpress = item.kind === 'express';
        const subBtn = document.getElementById('odPvToggleSubBtn');
        if (subBtn) subBtn.classList.toggle('d-none', !isExpress || !rbac.allowFreeSubstitution);
        const cancelBtn = document.getElementById('odPvCancelItemBtn');
        if (cancelBtn) cancelBtn.classList.toggle('d-none', !isExpress);
        const printBtn = document.getElementById('odPvPrintBtn');
        if (printBtn) printBtn.classList.toggle('d-none', !(rbac.canStation2Print !== false || rbac.canStation1 !== false));

        const snappMetaRow = document.getElementById('odPvSnappMetaRow');
        const delTextEl = document.getElementById('odPvDeliveryTimeText');
        const appBtn = document.getElementById('odPvApproveSnappBtn');
        if (snappMetaRow && delTextEl && appBtn) {
            const showSnappMeta = Boolean(item.is_snapp_express || item.delivery_time || item.needs_snapp_confirm);
            snappMetaRow.classList.toggle('d-none', !showSnappMeta);
            delTextEl.textContent = item.delivery_time ? fmtDeliveryTimeFa(item.delivery_time, item.delivery_time_display) : (item.is_snapp_express ? 'در حال دریافت از اسنپ...' : '-');
            if (item.delivery_time) delTextEl.setAttribute('title', item.delivery_time);
            appBtn.classList.toggle('d-none', !item.needs_snapp_confirm);
            if (item.is_snapp_express && !item.delivery_time) {
                apiCall(`express_ops.php?action=snapp_details&unit_id=${encodeURIComponent(item.unit_id)}`).then((det) => {
                    if (!det || !state.pickModalItem || state.pickModalItem.unit_id !== item.unit_id) return;
                    if (det.delivery_time) {
                        item.delivery_time = det.delivery_time;
                        item.delivery_time_display = det.delivery_time_display || '';
                        delTextEl.textContent = fmtDeliveryTimeFa(det.delivery_time, det.delivery_time_display);
                        delTextEl.setAttribute('title', det.delivery_time);
                    }
                    if (det.needs_snapp_confirm !== undefined) {
                        item.needs_snapp_confirm = Boolean(det.needs_snapp_confirm);
                        appBtn.classList.toggle('d-none', !item.needs_snapp_confirm);
                    }
                }).catch(() => {});
            }
        }

        const modalEl = document.getElementById('odPickVerifyModal');
        const wasOpen = modalEl.classList.contains('show');
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
        if (wasOpen) {
            scanInp.focus({ preventScroll: true });
            scanInp.select();
        }
    }

    function doesCodeMatchPickItem(code, item) {
        const clean = normalizeScannedBarcode(code);
        if (!clean) return true; // empty Enter = manual confirmation
        const parsedUid = parseUnitBarcode(clean);
        if (parsedUid && parsedUid === item.unit_id) return true;
        if (item.sku && item.sku.toUpperCase() === clean) return true;
        if (item.order_number && item.order_number.toUpperCase() === clean) return true;
        return false;
    }

    async function handlePickSecondScan(rawCode) {
        const item = state.pickModalItem;
        if (!item) return;

        // 400ms anti-bounce guard so scanner double-trigger never skips photo check
        if (Date.now() - state.pickModalOpenedAt < 400) {
            return;
        }

        const clean = normalizeScannedBarcode(rawCode);
        if (clean !== '' && !doesCodeMatchPickItem(clean, item)) {
            playBuzzer();
            const alertEl = document.getElementById('odPvMismatchAlert');
            alertEl.textContent = `خطا: بارکد «${clean}» با این کالا (${item.barcode_tag} / ${item.sku}) مطابقت ندارد!`;
            alertEl.classList.remove('d-none');
            document.getElementById('odPvScanBox').classList.add('is-error');
            const inp = document.getElementById('odPvSecondScanInput');
            inp.select();
            inp.focus({ preventScroll: true });
            return;
        }

        await commitPickItem(item, clean);
    }

    async function commitPickItem(item, scannedBarcode = '', substitutionOpts = {}) {
        const btn = document.getElementById('odPvConfirmBtn');
        if (btn) btn.disabled = true;
        try {
            if (item.kind === 'express') {
                const useBarcode = substitutionOpts.barcode || item.sku || scannedBarcode;
                const res = await apiCall('express_ops.php?action=scan', 'POST', {
                    unit_id: item.unit_id,
                    barcode: useBarcode,
                    source_location_id: null,
                    allow_no_barcode: !substitutionOpts.free_substitution,
                    free_substitution: Boolean(substitutionOpts.free_substitution),
                    substitution_type: substitutionOpts.substitution_type || 'NONE',
                    actor_id: currentUserId,
                    actor_username: currentUsername,
                });
                playDing();
                if (res.already_staged) {
                    showToast(res.message || 'این قلم قبلاً جمع‌آوری شده و داخل سبد ارسال (STG-1) قرار دارد.', 'info');
                } else {
                    showToast(
                        res.substituted
                            ? `جایگزینی و کنارگذاری ثبت شد (${res.ordered_size} ← ${res.shipped_size}).`
                            : `قلم در انبار کنارگذاری قرار گرفت (${toFa(res.order_packed_units || 1)} از ${toFa(res.order_total_units || 1)}).`,
                        'success'
                    );
                }
            } else {
                await apiCall('normal_ops.php?action=stage_item', 'POST', {
                    vendor_id: item.vendor_id || 1,
                    unit_id: item.unit_id,
                    source_location_id: null,
                    actor_id: currentUserId,
                    actor_username: currentUsername,
                });
                playDing();
                showToast('کالای ارسال به انبار کنار گذاشته شد و از موجودی رزرو گردید.', 'success');
            }

            bootstrap.Modal.getOrCreateInstance(document.getElementById('odPickVerifyModal')).hide();
            state.pickModalItem = null;
            document.getElementById('odSmartInput').value = '';
            await loadAllData(true);
            focusMainInput();
        } catch (err) {
            playBuzzer();
            showToast(err.message, 'danger');
        } finally {
            if (btn) btn.disabled = false;
        }
    }

    async function cancelPickItemOutOfStock() {
        const item = state.pickModalItem;
        if (!item) return;
        const ok = window.confirm(`⚠️ هشدار عدم موجودی:\nآیا مطمئن هستید که «${item.product_name} (سایز ${item.size})» موجود نیست و باید به عنوان کنسل/عدم موجودی ثبت شود؟`);
        if (!ok) return;

        try {
            await apiCall('returns_ops.php?action=multi_channel_process', 'POST', {
                unit_id: item.unit_id,
                action_type: 'CANCEL',
                condition: 'SALABLE',
                destination_location_id: state.warehouses[0]?.id || null,
                note: 'عدم موجودی هنگام جمع‌آوری در میز کار اپراتور',
                is_manager: Boolean(cfg.isManager),
                actor_id: currentUserId,
                actor_username: currentUsername,
            });
            playDing();
            showToast('این قلم به عنوان عدم موجودی (کنسل) ثبت شد.', 'warning');
            bootstrap.Modal.getOrCreateInstance(document.getElementById('odPickVerifyModal')).hide();
            state.pickModalItem = null;
            await loadAllData(true);
        } catch (err) {
            playBuzzer();
            showToast(err.message, 'danger');
        }
    }

    // -------------------------------------------------------------------------
    // WORKFLOW B: TWO-STEP COURIER HANDOVER MODAL (Scan -> Green -> Partial/Sub -> POP)
    // -------------------------------------------------------------------------
    function openHandoverModal(orderNumber, preScanUnitId = null) {
        const order = state.readyOrders.find((o) => String(o.order_number) === String(orderNumber));
        if (!order) {
            showToast('این سفارش در صف تحویل به پیک یافت نشد.', 'warning');
            return;
        }
        state.handoverOrder = order;
        state.handoverStep = 1;
        state.handoverPendingUnitId = null;
        state.handoverSubTargetUnitId = null;
        state.handoverVerifiedLocal = new Set();
        state.handoverCanceledLocal = new Set();

        // Pre-populate already basket-checked units from backend
        order.units.forEach((u) => {
            const uid = Number(u.unit_id || u.id);
            if (u.basket_checked_at) state.handoverVerifiedLocal.add(uid);
            if (u.state === 'CANCELED') state.handoverCanceledLocal.add(uid);
        });

        document.getElementById('odHoCustomerTitle').textContent = order.customer_name || 'مشتری';
        document.getElementById('odHoOrderBadge').textContent = `#${order.order_number}`;
        const metaParts = [order.channel_label];
        if (order.delivery_time) metaParts.push(`تحویل: ${fmtDeliveryTimeFa(order.delivery_time, order.delivery_time_display)}`);
        if (order.biker_name) metaParts.push(`پیک: ${order.biker_name}`);
        document.getElementById('odHoMetaLine').textContent = metaParts.join(' · ');

        // Adapt Step 2 UI: mandatory POP for Snapp Express vs explicit direct handover for non-POP channels
        const popWrap = document.getElementById('odHoPopFieldWrap');
        const submitBtn = document.getElementById('odHoFinalSubmitBtn');
        if (popWrap) popWrap.classList.toggle('d-none', !order.requires_pop);
        const isOrderCanceledModal = Boolean(order.is_canceled_by_snapp);
        const popInputEl = document.getElementById('odHoPopInput');
        if (popInputEl) popInputEl.disabled = isOrderCanceledModal;
        if (submitBtn) {
            submitBtn.disabled = isOrderCanceledModal;
            submitBtn.innerHTML = isOrderCanceledModal
                ? '<i class="bi bi-x-octagon-fill fs-5 me-1"></i> لغوشده توسط اسنپ — تحویل مسدود'
                : (order.requires_pop
                    ? '<i class="bi bi-check2-all fs-5 me-1"></i> ثبت نهایی POP و تحویل به پیک'
                    : '<i class="bi bi-box-arrow-up-right fs-5 me-1"></i> ثبت نهایی و تحویل به پست/پیک');
        }

        // Pre-fill Step 2 fields
        document.getElementById('odHoPopInput').value = '';
        document.getElementById('odHoPhoneInput').value = order.customer_mobile || '';
        document.getElementById('odHoNeighborhoodInput').value = order.customer_neighborhood || '';
        document.getElementById('odHoPopError').classList.add('d-none');

        const reqMob = Boolean(state.hubSettings.require_mobile_express_pop);
        const reqNb = Boolean(state.hubSettings.require_neighborhood_express_pop);
        document.getElementById('odHoPhoneLabel').textContent = reqMob
            ? 'شماره موبایل مشتری (الزامی) *'
            : 'شماره موبایل مشتری (دریافت از پیک - اختیاری)';
        document.getElementById('odHoNeighborhoodLabel').textContent = reqNb
            ? 'محله / محدوده تحویل (الزامی) *'
            : 'محله / محدوده تحویل (اختیاری)';

        setHandoverStep(1);
        document.getElementById('odHoConfirmPreview').classList.add('d-none');
        document.getElementById('odHoPartialWarnBox').classList.add('d-none');
        document.getElementById('odHoSubBox').classList.add('d-none');
        document.getElementById('odHoScanInput').value = '';
        renderHandoverItems();

        state._pendingPreScanUnitId = preScanUnitId || null;
        const modalEl = document.getElementById('odHandoverModal');
        const wasOpen = modalEl.classList.contains('show');
        bootstrap.Modal.getOrCreateInstance(modalEl).show();

        if (wasOpen) {
            if (state._pendingPreScanUnitId) {
                const uid = state._pendingPreScanUnitId;
                state._pendingPreScanUnitId = null;
                stageHandoverUnitPreview(uid);
            } else {
                const hoInp = document.getElementById('odHoScanInput');
                hoInp?.focus({ preventScroll: true });
            }
        }
    }

    function setHandoverStep(step) {
        state.handoverStep = step;
        document.getElementById('odHoStep1').classList.toggle('d-none', step !== 1);
        document.getElementById('odHoStep2').classList.toggle('d-none', step !== 2);
        const modalEl = document.getElementById('odHandoverModal');
        if (modalEl && modalEl.classList.contains('show')) {
            const targetId = step === 2 ? 'odHoPopInput' : 'odHoScanInput';
            requestAnimationFrame(() => document.getElementById(targetId)?.focus({ preventScroll: true }));
        }
    }

    function renderHandoverItems() {
        const order = state.handoverOrder;
        if (!order) return;
        const activeUnits = order.units.filter((u) => !state.handoverCanceledLocal.has(Number(u.unit_id || u.id)));
        const verifiedCount = activeUnits.filter((u) => state.handoverVerifiedLocal.has(Number(u.unit_id || u.id))).length;

        const progBadge = document.getElementById('odHoProgressBadge');
        progBadge.textContent = `${toFa(verifiedCount)} / ${toFa(activeUnits.length)} تایید شده`;
        progBadge.className = `badge fs-6 ${activeUnits.length > 0 && verifiedCount === activeUnits.length ? 'bg-success' : 'bg-primary'}`;

        const listEl = document.getElementById('odHoItemsList');
        listEl.innerHTML = order.units.map((u, idx) => {
            const uid = Number(u.unit_id || u.id);
            const isVerified = state.handoverVerifiedLocal.has(uid);
            const isCanceled = state.handoverCanceledLocal.has(uid);
            const isPending = state.handoverPendingUnitId === uid;
            const sku = u.shipped_sku || u.ordered_sku || '';
            const size = u.shipped_size || u.size || '-';
            const title = u.shipped_name || u.full_name || u.model_name || sku;

            const rowCls = isCanceled
                ? 'is-canceled'
                : (isVerified ? 'is-verified' : (isPending ? 'is-pending-confirm' : ''));

            const statusBadge = isCanceled
                ? '<span class="badge bg-danger"><i class="bi bi-x-circle me-1"></i>کنسل (عدم موجودی)</span>'
                : (isVerified
                    ? '<span class="badge bg-success fs-6"><i class="bi bi-check-lg me-1"></i>تایید شد</span>'
                    : '<span class="badge bg-secondary-subtle text-dark border">منتظر اسکن</span>');

            return `
                <div class="od-handover-item ${rowCls} d-flex align-items-center justify-content-between gap-2"
                     onclick="${isCanceled || isVerified ? '' : `OperatorDesk.tapHandoverUnit(${uid})`}">
                    <div class="d-flex align-items-center gap-2 flex-grow-1">
                        ${thumbHtml(u.image_url, 48)}
                        <div>
                            <div class="fw-bold">${toFa(idx + 1)}. ${esc(title)}</div>
                            <div class="small text-muted d-flex flex-wrap gap-2 mt-1">
                                <span class="badge bg-dark">سایز ${esc(size)}</span>
                                <span class="font-monospace">U-${uid}</span>
                                <span class="font-monospace">${esc(sku)}</span>
                            </div>
                        </div>
                    </div>

                    <div class="d-flex align-items-center gap-2 flex-shrink-0">
                        ${statusBadge}
                        ${!isCanceled ? `
                        <div class="dropdown" onclick="event.stopPropagation()">
                            <button type="button" class="btn btn-sm btn-outline-secondary px-2 py-1" data-bs-toggle="dropdown" title="جایگزینی یا عدم موجودی">
                                <i class="bi bi-three-dots-vertical"></i>
                            </button>
                            <ul class="dropdown-menu dropdown-menu-end shadow-sm">
                                ${rbac.allowFreeSubstitution ? `
                                <li><a class="dropdown-item small fw-bold text-primary" href="#" onclick="event.preventDefault(); OperatorDesk.openHandoverSubBox(${uid})"><i class="bi bi-arrow-left-right me-1"></i> جایگزینی کالا / سایز</a></li>
                                ` : ''}
                                <li><a class="dropdown-item small fw-bold text-danger" href="#" onclick="event.preventDefault(); OperatorDesk.cancelHandoverUnit(${uid})"><i class="bi bi-x-octagon me-1"></i> عدم موجودی (تحویل ناقص)</a></li>
                            </ul>
                        </div>
                        ` : ''}
                    </div>
                </div>
            `;
        }).join('');
    }

    function tapHandoverUnit(unitId) {
        const uid = Number(unitId);
        // If this unit is ALREADY in preview (2nd tap), confirm it!
        if (state.handoverPendingUnitId === uid && (Date.now() - state.handoverPendingOpenedAt >= 400)) {
            confirmPendingHandoverUnit();
            return;
        }
        stageHandoverUnitPreview(uid);
    }

    function stageHandoverUnitPreview(unitId) {
        const order = state.handoverOrder;
        if (!order) return;
        const u = order.units.find((x) => Number(x.unit_id || x.id) === Number(unitId));
        if (!u) return;
        const uid = Number(u.unit_id || u.id);
        if (state.handoverVerifiedLocal.has(uid) || state.handoverCanceledLocal.has(uid)) return;

        state.handoverPendingUnitId = uid;
        state.handoverPendingOpenedAt = Date.now();

        document.getElementById('odHoPreviewTitle').textContent = u.full_name || u.model_name || u.ordered_sku;
        document.getElementById('odHoPreviewSize').textContent = `سایز ${u.shipped_size || u.size || '-'}`;
        document.getElementById('odHoPreviewPhoto').innerHTML = u.image_url
            ? `<img src="${esc(u.image_url)}" style="width:100%;height:100%;object-fit:contain;">`
            : '<i class="bi bi-image fs-2 text-muted"></i>';
        document.getElementById('odHoConfirmPreview').classList.remove('d-none');
        renderHandoverItems();
        document.getElementById('odHoScanInput')?.focus();
    }

    async function handleHandoverScanInput(rawCode) {
        const order = state.handoverOrder;
        if (!order) return;
        const clean = normalizeScannedBarcode(rawCode);
        const inp = document.getElementById('odHoScanInput');
        if (inp) inp.value = '';

        // Empty Enter while preview is open => confirm!
        if (clean === '') {
            if (state.handoverPendingUnitId && (Date.now() - state.handoverPendingOpenedAt >= 400)) {
                await confirmPendingHandoverUnit();
            }
            return;
        }

        const parsedUid = parseUnitBarcode(clean);
        const cleanLower = clean.toLowerCase();

        // Find matching unverified, uncanceled unit
        let matched = null;
        if (parsedUid) {
            matched = order.units.find((u) => Number(u.unit_id || u.id) === parsedUid);
        }
        if (!matched) {
            matched = order.units.find((u) => {
                const uid = Number(u.unit_id || u.id);
                if (state.handoverVerifiedLocal.has(uid) || state.handoverCanceledLocal.has(uid)) return false;
                return (u.shipped_sku || '').toLowerCase() === cleanLower || (u.ordered_sku || '').toLowerCase() === cleanLower;
            });
        }

        if (!matched) {
            playBuzzer();
            showToast(`بارکد «${clean}» متعلق به اقلام باقی‌مانده این سفارش نیست!`, 'danger');
            return;
        }

        const uid = Number(matched.unit_id || matched.id);
        if (state.handoverVerifiedLocal.has(uid)) {
            showToast('این کالا قبلاً تایید شده است.', 'info');
            return;
        }

        // Double-scan check: 1st scan shows photo preview, 2nd scan confirms!
        if (state.handoverPendingUnitId === uid) {
            if (Date.now() - state.handoverPendingOpenedAt < 400) return;
            await confirmPendingHandoverUnit(clean);
        } else {
            playTone(620, 0.08, 'sine', 0.12);
            stageHandoverUnitPreview(uid);
        }
    }

    async function confirmPendingHandoverUnit(scannedBarcode = '') {
        const order = state.handoverOrder;
        const uid = state.handoverPendingUnitId;
        if (!order || !uid) return;

        try {
            await apiCall('express_ops.php?action=basket_check', 'POST', {
                order_number: order.order_number,
                unit_id: uid,
                barcode: scannedBarcode || `U-${uid}`,
                manual_fallback: scannedBarcode === '',
                actor_id: currentUserId,
                actor_username: currentUsername,
            });
            state.handoverVerifiedLocal.add(uid);
            state.handoverPendingUnitId = null;
            document.getElementById('odHoConfirmPreview').classList.add('d-none');
            playDing();
            renderHandoverItems();
            document.getElementById('odHoScanInput')?.focus();
        } catch (err) {
            playBuzzer();
            showToast(err.message, 'danger');
        }
    }

    async function cancelHandoverUnit(unitId, skipConfirm = false) {
        const order = state.handoverOrder;
        if (!order) return;
        const u = order.units.find((x) => Number(x.unit_id || x.id) === Number(unitId));
        if (!u) return;

        if (!skipConfirm) {
            const ok = window.confirm(`⚠️ هشدار تحویل ناقص:\nقلم «${u.full_name || u.ordered_sku} (سایز ${u.size || '-'})» به عنوان کنسل (عدم موجودی) ثبت می‌شود و از این تحویل حذف می‌گردد. ادامه می‌دهید؟`);
            if (!ok) return;
        }

        try {
            await apiCall('returns_ops.php?action=multi_channel_process', 'POST', {
                unit_id: Number(unitId),
                action_type: 'CANCEL',
                condition: 'SALABLE',
                destination_location_id: state.warehouses[0]?.id || null,
                note: 'تحویل ناقص (عدم موجودی قلم هنگام تحویل پیک)',
                is_manager: Boolean(cfg.isManager),
                actor_id: currentUserId,
                actor_username: currentUsername,
            });
            state.handoverCanceledLocal.add(Number(unitId));
            if (state.handoverPendingUnitId === Number(unitId)) {
                state.handoverPendingUnitId = null;
                document.getElementById('odHoConfirmPreview').classList.add('d-none');
            }
            playDing();
            showToast('قلم انتخابی به عنوان عدم موجودی کنسل شد.', 'warning');
            renderHandoverItems();
            await loadAllData(true);
        } catch (err) {
            playBuzzer();
            showToast(err.message, 'danger');
        }
    }

    function openHandoverSubBox(unitId) {
        state.handoverSubTargetUnitId = Number(unitId);
        const u = state.handoverOrder?.units.find((x) => Number(x.unit_id || x.id) === Number(unitId));
        document.getElementById('odHoSubBoxTitle').textContent = `جایگزینی برای: ${u?.full_name || u?.ordered_sku || ''} (سایز ${u?.size || '-'})`;
        document.getElementById('odHoSubBox').classList.remove('d-none');
        const inp = document.getElementById('odHoSubSearchInput');
        inp.value = '';
        document.getElementById('odHoSubResults').innerHTML = '';
        inp.focus();
    }

    async function applyHandoverSubstitution(newSku) {
        const uid = state.handoverSubTargetUnitId;
        const cleanSku = normalizeScannedBarcode(newSku);
        if (!uid || !cleanSku) return;
        const prevOrderNum = state.handoverOrder?.order_number || '';
        try {
            await apiCall('express_ops.php?action=correct_mistake', 'POST', {
                unit_id: uid,
                actual_shipped_barcode: cleanSku,
                substitution_type: 'AGREED',
                note: 'جایگزینی هنگام تحویل پیک از میز کار اپراتور',
                actor_id: currentUserId,
                actor_username: currentUsername,
            });
            playDing();
            showToast(`کالای جایگزین (${cleanSku}) ثبت شد.`, 'success');
            document.getElementById('odHoSubBox').classList.add('d-none');
            await loadAllData(true);
            if (prevOrderNum) {
                const updatedOrder = (state.readyOrders || []).find((o) => String(o.order_number) === String(prevOrderNum));
                if (updatedOrder) {
                    state.handoverOrder = updatedOrder;
                }
            }
            renderHandoverItems();
        } catch (err) {
            playBuzzer();
            showToast(err.message, 'danger');
        }
    }

    function tryProceedToPopStep() {
        const order = state.handoverOrder;
        if (!order) return;
        const activeUnits = order.units.filter((u) => !state.handoverCanceledLocal.has(Number(u.unit_id || u.id)));
        if (activeUnits.length === 0) {
            playBuzzer();
            showToast('هیچ قلم فعالی برای تحویل به پیک باقی نمانده است.', 'danger');
            return;
        }
        const unverified = activeUnits.filter((u) => !state.handoverVerifiedLocal.has(Number(u.unit_id || u.id)));
        if (unverified.length > 0) {
            const names = unverified.map((u) => `«${u.full_name || u.ordered_sku} سایز ${u.size || '-'}»`).join('، ');
            document.getElementById('odHoPartialWarnText').textContent =
                `${toFa(unverified.length)} قلم هنوز اسکن/تایید نشده است (${names}). آیا می‌خواهید این اقلام به عنوان عدم موجودی کنسل شوند و بقیه اقلام تاییدشده با کد POP تحویل پیک گردد؟`;
            document.getElementById('odHoPartialWarnBox').classList.remove('d-none');
            return;
        }

        document.getElementById('odHoPartialWarnBox').classList.add('d-none');
        document.getElementById('odHoStep2Summary').textContent = order.requires_pop
            ? `${toFa(activeUnits.length)} قلم تایید شد — کد تحویل پیک (POP) را وارد کنید`
            : `${toFa(activeUnits.length)} قلم تایید شد — آماده تحویل به پست/پیک`;
        setHandoverStep(2);
    }

    async function confirmPartialAndGoStep2() {
        const order = state.handoverOrder;
        if (!order) return;
        const activeUnits = order.units.filter((u) => !state.handoverCanceledLocal.has(Number(u.unit_id || u.id)));
        const unverified = activeUnits.filter((u) => !state.handoverVerifiedLocal.has(Number(u.unit_id || u.id)));
        const verified = activeUnits.filter((u) => state.handoverVerifiedLocal.has(Number(u.unit_id || u.id)));

        if (verified.length === 0) {
            playBuzzer();
            showToast('برای تحویل ناقص باید حداقل یک قلم را اسکن و تایید کرده باشید.', 'warning');
            return;
        }

        for (const u of unverified) {
            await cancelHandoverUnit(Number(u.unit_id || u.id), true);
        }
        document.getElementById('odHoPartialWarnBox').classList.add('d-none');
        document.getElementById('odHoStep2Summary').textContent =
            `تحویل ناقص: ${toFa(verified.length)} قلم تایید شد (${toFa(unverified.length)} قلم عدم موجودی)`;
        setHandoverStep(2);
    }

    async function submitFinalPopHandover(e) {
        e.preventDefault();
        const order = state.handoverOrder;
        if (!order) return;

        const errBox = document.getElementById('odHoPopError');
        errBox.classList.add('d-none');

        const popCode = normalizeDigits(document.getElementById('odHoPopInput').value).trim();
        if (order.requires_pop !== false && !popCode) {
            errBox.textContent = 'لطفاً کد تحویل اعلامی پیک (POP) را وارد کنید.';
            errBox.classList.remove('d-none');
            document.getElementById('odHoPopInput').focus();
            playBuzzer();
            return;
        }

        const reqMob = Boolean(order.requires_pop) && Boolean(state.hubSettings.require_mobile_express_pop);
        const reqNb = Boolean(order.requires_pop) && Boolean(state.hubSettings.require_neighborhood_express_pop);
        const mobCheck = validateIranianMobile(document.getElementById('odHoPhoneInput').value, !reqMob);
        if (!mobCheck.valid) {
            errBox.textContent = mobCheck.message;
            errBox.classList.remove('d-none');
            document.getElementById('odHoPhoneInput').focus();
            playBuzzer();
            return;
        }
        const neighborhood = document.getElementById('odHoNeighborhoodInput').value.trim();
        if (reqNb && neighborhood === '') {
            errBox.textContent = 'ثبت محله / محدوده تحویل الزامی است.';
            errBox.classList.remove('d-none');
            document.getElementById('odHoNeighborhoodInput').focus();
            playBuzzer();
            return;
        }

        const submitBtn = document.getElementById('odHoFinalSubmitBtn');
        submitBtn.disabled = true;
        try {
            const res = await apiCall('express_ops.php?action=verify_pop', 'POST', {
                unit_id: order.unit_id,
                order_number: order.order_number,
                pop_code: popCode,
                simulate_mode: (isSandboxMode && popCode === '123456') ? 'OK' : '',
                customer_mobile: mobCheck.normalized,
                customer_neighborhood: neighborhood,
                biker_name: order.biker_name || '',
                biker_mobile: order.biker_mobile || '',
                actor_id: currentUserId,
            });
            playDing();
            showToast(res.message || `سفارش #${order.order_number} با موفقیت به پیک تحویل داده شد.`, 'success');
            bootstrap.Modal.getOrCreateInstance(document.getElementById('odHandoverModal')).hide();
            state.handoverOrder = null;
            await loadAllData(true);
            focusMainInput();
        } catch (err) {
            playBuzzer();
            errBox.textContent = err.message;
            errBox.classList.remove('d-none');
        } finally {
            submitBtn.disabled = false;
        }
    }

    // -------------------------------------------------------------------------
    // SKU Live Search (for Substitution in Pick & Handover Modals)
    // -------------------------------------------------------------------------
    let subSearchTimer = null;
    function bindSkuSearch(inputId, resultsId, onSelect) {
        const inp = document.getElementById(inputId);
        const resEl = document.getElementById(resultsId);
        if (!inp || !resEl) return;

        inp.addEventListener('input', () => {
            clearTimeout(subSearchTimer);
            const q = normalizeDigits(inp.value).trim();
            if (q.length < 2) {
                resEl.innerHTML = '';
                return;
            }
            subSearchTimer = setTimeout(async () => {
                try {
                    const data = await apiCall(`hub_summary.php?action=sku_search&q=${encodeURIComponent(q)}`);
                    const rows = data.items || [];
                    if (rows.length === 0) {
                        resEl.innerHTML = '<div class="list-group-item small text-muted text-center">موردی یافت نشد.</div>';
                        return;
                    }
                    resEl.innerHTML = rows.slice(0, 12).map((r) => `
                        <button type="button" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center py-2" data-sku="${esc(r.sku)}">
                            <div class="d-flex align-items-center gap-2 text-start">
                                ${thumbHtml(r.image_url, 32)}
                                <div>
                                    <div class="fw-bold small">${esc(r.full_name || r.sku)}</div>
                                    <div class="font-monospace small text-muted">${esc(r.sku)} · سایز ${esc(r.size || '-')}</div>
                                </div>
                            </div>
                            <span class="badge bg-primary">انتخاب</span>
                        </button>
                    `).join('');
                    resEl.querySelectorAll('button[data-sku]').forEach((b) => {
                        b.addEventListener('click', () => onSelect(b.getAttribute('data-sku')));
                    });
                } catch (e) {}
            }, 220);
        });
    }

    // -------------------------------------------------------------------------
    // PRINTING: Invoice 57mm + Per-Unit Barcodes Immediately After
    // -------------------------------------------------------------------------
    function printOrderByUnit(unitId) {
        const item = state.pickItems.find((i) => i.unit_id === Number(unitId));
        if (!item) return;
        printOrderInvoiceAndBarcodes(item.raw_order || item, { silentToast: false });
    }

    async function printOrderInvoiceAndBarcodes(orderOrUnit, opts = {}) {
        try {
            const res = await apiCall('express_ops.php?action=print_initial', 'POST', {
                order_number: orderOrUnit.order_number || '',
                unit_id: orderOrUnit.unit_id,
                skip_print_queue: true,
                is_manual: 1,
            });
            const labels = res.unit_labels || [];
            const slip = res.receipt_payload || {
                order_id: orderOrUnit.order_number || orderOrUnit.unit_id,
                buyer_name: orderOrUnit.customer_name || 'مشتری',
                channel_name: orderOrUnit.channel_label || 'اسنپ‌شاپ',
                delivery_type: 'EXPRESS',
                items: (orderOrUnit.units || [orderOrUnit]).map((u) => ({
                    sku: u.ordered_sku || u.sku || '',
                    product_name: u.full_name || u.product_name || u.ordered_sku || '',
                    size: u.size || '-',
                    quantity: 1,
                })),
            };

            state.lastPrintPayload = { slip, labels };
            // پیش‌نمایش باز می‌شود تا کاربر روش چاپ را انتخاب کند
            if (isSandboxMode || !opts.silentToast) {
                openPrintPreviewModal(slip, labels);
            }
        } catch (err) {
            playBuzzer();
            showToast(err.message, 'danger');
        }
    }

    function isSnappWarehouseOrNormalSlip(slip) {
        const dt = String(slip?.delivery_type || '').trim().toUpperCase();
        if (['NORMAL', 'WAREHOUSE', 'CONSIGNMENT', 'NORMAL_COMMITMENT'].includes(dt)) return true;
        const ch = String(slip?.channel_name || '').trim();
        return ch.includes('انبار اسنپ') || ch.includes('تحویل انبار') || ch.toUpperCase().includes('FBS');
    }

    function buildPromoFooterHtml(slip, forWebPrint = false) {
        const ps = state.printSettings || {};
        if (ps.receipt_promo_enabled === false || isSnappWarehouseOrNormalSlip(slip)) return '';
        const text = String(ps.receipt_promo_text || '').trim();
        const phone = String(ps.receipt_promo_phone || '').trim();
        if (!text && !phone) return '';
        if (forWebPrint) {
            return `
                <div class="rcp-promo">
                    ${text ? `<div class="rcp-promo-text">${esc(text)}</div>` : ''}
                    ${phone ? `<div class="rcp-promo-phone">${esc(phone)}</div>` : ''}
                </div>
            `;
        }
        return `
            <div class="border-top mt-2 pt-2 text-center" style="border-top-style: dashed !important;">
                ${text ? `<div class="small text-dark mb-1" style="line-height:1.5; unicode-bidi:plaintext;">${esc(text)}</div>` : ''}
                ${phone ? `<div class="small fw-bold text-dark" style="unicode-bidi:plaintext;">${esc(phone)}</div>` : ''}
            </div>
        `;
    }

    function openPrintPreviewModal(slip, labels) {
        const body = document.getElementById('odPrintPreviewBody');
        document.getElementById('odPrintPreviewTitle').innerHTML =
            `<i class="bi bi-printer me-1"></i> فاکتور ۵۷mm و ${toFa(labels.length)} بارکد چسبدار اقلام`;

        const slipItemsHtml = (slip.items || []).map((it) => `
            <div class="border-bottom py-2">
                <div class="fw-bold text-dark mb-1" style="line-height:1.5;">${esc(it.product_name || it.sku)}</div>
                <div class="d-flex justify-content-between small font-monospace text-dark">
                    <span>${esc(it.sku || '')}</span>
                    <span>سایز ${esc(it.size || '-')} × ${toFa(it.quantity || 1)}</span>
                </div>
            </div>
        `).join('');

        const labelsHtml = (labels || []).map((lbl, idx) => `
            <div class="bg-white border border-dark rounded p-2 text-center shadow-sm" style="width: 220px; color:#000; page-break-after: always;">
                <div class="fw-bold small mb-1">${esc(lbl.customer_name || slip.buyer_name || 'مشتری')}</div>
                <div class="d-flex justify-content-between small border-bottom pb-1 mb-1">
                    <span class="font-monospace fw-bold">#${esc(lbl.order_number || slip.order_id)}</span>
                    <span class="badge bg-dark">${esc(lbl.counter_fa || lbl.counter_label || '')}</span>
                </div>
                <div class="fw-bold small mb-2" style="line-height:1.45;">${esc(lbl.model_color_size || lbl.product_name || lbl.sku)}</div>
                <svg id="odLblSvg_${idx}" class="w-100" style="max-height:52px;"></svg>
                <div class="font-monospace small fw-bold mt-1">${esc(lbl.barcode)}</div>
            </div>
        `).join('');

        const headerTitle = isSnappWarehouseOrNormalSlip(slip)
            ? 'برگه جمع‌آوری انبار (داخلی — در بسته نگذارید)'
            : esc((state.printSettings && state.printSettings.receipt_header_title) || 'پاچین — فاکتور ۵۷mm');

        body.innerHTML = `
            <div class="bg-white border border-dark p-3 shadow-sm" style="width: 240px; font-size: 12px; color:#000; page-break-after: always;">
                <div class="text-center border-bottom pb-2 mb-2" style="unicode-bidi: plaintext;">
                    <div class="fw-bold fs-6 mb-1">${headerTitle}</div>
                    <div class="font-monospace fw-bold">#${esc(slip.order_id)}</div>
                    <div class="small fw-bold">${esc(slip.buyer_name || '')}</div>
                </div>
                ${slipItemsHtml}
                ${buildPromoFooterHtml(slip, false)}
            </div>
            <div class="d-flex flex-column gap-2">${labelsHtml}</div>
        `;

        if (typeof window.JsBarcode === 'function') {
            (labels || []).forEach((lbl, idx) => {
                const svg = document.getElementById(`odLblSvg_${idx}`);
                if (svg) {
                    try {
                        window.JsBarcode(svg, String(lbl.barcode), {
                            format: 'CODE128',
                            width: 1.5,
                            height: 44,
                            displayValue: false,
                            margin: 12,
                            background: '#ffffff',
                            lineColor: '#000000'
                        });
                    } catch (e) {}
                }
            });
        }

        bootstrap.Modal.getOrCreateInstance(document.getElementById('odPrintPreviewModal')).show();
    }

    async function sendPreviewToAgent() {
        const p = state.lastPrintPayload;
        if (!p || !p.slip) return;
        const btn = document.getElementById('odBtnSendPrintAgent');
        btn.disabled = true;
        try {
            const unitBarcodes = (p.labels || []).map((lbl, idx) => ({
                unit_id: Number(lbl.unit_id || 0),
                barcode: String(lbl.barcode || lbl.sku || `${p.slip.order_id}-${idx + 1}`),
                sku: String(lbl.sku || ''),
                product_name: String(lbl.model_color_size || lbl.product_name || lbl.sku || ''),
                size: String(lbl.size || ''),
                counter_label: String(lbl.counter_label || lbl.counter_fa || `${idx + 1}/${(p.labels || []).length}`),
                order_number: String(lbl.order_number || p.slip.order_id || ''),
                customer_name: String(lbl.customer_name || p.slip.buyer_name || 'مشتری'),
            }));

            const res = await enqueueRealPrintQueue('ORDER_RECEIPT', {
                order_id: String(p.slip.order_id || ''),
                order_number: String(p.slip.order_id || ''),
                snapp_order_number: String(p.slip.snapp_order_number || p.slip.order_id || ''),
                channel_name: p.slip.channel_name || 'اسنپ‌شاپ',
                delivery_type: p.slip.delivery_type || 'EXPRESS',
                is_express: p.slip.delivery_type === 'EXPRESS' ? 1 : 0,
                buyer_name: p.slip.buyer_name || 'مشتری',
                buyer_phone: p.slip.buyer_phone || '',
                buyer_neighborhood: p.slip.buyer_neighborhood || '',
                biker_name: p.slip.biker_name || '',
                items: p.slip.items || [],
                unit_barcodes: unitBarcodes,
                is_manual: 1,
            }, { forceReal: true });

            const jobId = res.job_id || res.id || '';
            playDing();
            showToast(jobId
                ? `در صف پرینتر مغازه ثبت شد (شماره صف #${toFa(jobId)})`
                : 'فاکتور و بارکدها در صف پرینتر مغازه ثبت شدند.', 'success');
        } catch (err) {
            playBuzzer();
            showToast(err.message || 'خطا در ارسال به صف پرینتر مغازه', 'danger');
        } finally {
            btn.disabled = false;
        }
    }

    function printPreviewViaBrowser(mode = 'all') {
        const p = state.lastPrintPayload;
        if (!p) {
            showToast('محتوایی برای چاپ موجود نیست.', 'warning');
            return;
        }
        const slip = p.slip || {};
        const labels = p.labels || [];
        const includeReceipt = (mode !== 'labels');

        if (!includeReceipt && labels.length === 0) {
            showToast('بارکدی برای چاپ موجود نیست.', 'warning');
            return;
        }

        const w = window.open('', '_blank', 'width=380,height=640');
        if (!w) {
            showToast('پاپ‌آپ مرورگر مسدود شده است.', 'warning');
            return;
        }

        const slips = [];
        if (includeReceipt) {
            const itemsHtml = (slip.items || []).map((it) => `
                <div class="rcp-item">
                    <div class="rcp-name">${esc(it.product_name || it.sku)}</div>
                    <div class="rcp-meta">
                        <span class="mono">${esc(it.sku || '')}</span>
                        <span>سایز ${esc(it.size || '-')} × ${toFa(it.quantity || 1)}</span>
                    </div>
                </div>
            `).join('');

            const headerTitle = isSnappWarehouseOrNormalSlip(slip)
            ? 'برگه جمع‌آوری انبار (داخلی — در بسته نگذارید)'
            : esc((state.printSettings && state.printSettings.receipt_header_title) || 'پاچین — فاکتور ۵۷mm');
            slips.push(`
                <div class="thermal-slip">
                    <div class="rcp-head">
                        <div class="rcp-title">${headerTitle}</div>
                        <div class="rcp-ord mono">#${esc(slip.order_id || '')}</div>
                        <div class="rcp-cust">${esc(slip.buyer_name || '')}</div>
                    </div>
                    ${itemsHtml}
                    ${buildPromoFooterHtml(slip, true)}
                </div>
            `);
        }

        labels.forEach((lbl, idx) => {
            const svgEl = document.getElementById(`odLblSvg_${idx}`);
            const svgHtml = svgEl ? svgEl.outerHTML : '';
            slips.push(`
                <div class="thermal-slip lbl-slip">
                    <div class="lbl-cust">${esc(lbl.customer_name || slip.buyer_name || 'مشتری')}</div>
                    <div class="lbl-top-row">
                        <span class="mono fw-bold">#${esc(lbl.order_number || slip.order_id || '')}</span>
                        <span class="lbl-counter">${esc(lbl.counter_fa || lbl.counter_label || '')}</span>
                    </div>
                    <div class="lbl-title">${esc(lbl.model_color_size || lbl.product_name || lbl.sku || '')}</div>
                    <div class="lbl-bc-wrap">${svgHtml}</div>
                    <div class="lbl-code mono">${esc(lbl.barcode || '')}</div>
                </div>
            `);
        });

        w.document.write(`<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<title>چاپ حرارتی پاچین</title>
<style>
    @page { size: 50mm auto; margin: 0; }
    * { box-sizing: border-box; }
    html, body {
        margin: 0;
        padding: 0;
        background: #fff;
        color: #000;
    }
    body {
        width: 48mm;
        max-width: 48mm;
        margin: 0 auto;
        padding: 1.5mm;
        font-family: Tahoma, Arial, sans-serif;
        font-size: 10px;
        line-height: 1.55;
        direction: rtl;
        word-break: break-word;
        overflow-wrap: anywhere;
    }
    .mono {
        font-family: "Courier New", Consolas, monospace;
        direction: ltr;
        unicode-bidi: isolate;
    }
    .fw-bold { font-weight: 700; }
    .thermal-slip {
        width: 100%;
        padding: 2mm 0;
        page-break-after: always;
        break-after: page;
    }
    .thermal-slip:last-child {
        page-break-after: auto;
        break-after: auto;
    }
    .rcp-head {
        text-align: center;
        border-bottom: 1.5px solid #000;
        padding-bottom: 4px;
        margin-bottom: 5px;
        unicode-bidi: plaintext;
    }
    .rcp-title { font-size: 11px; font-weight: 700; margin-bottom: 2px; unicode-bidi: plaintext; }
    .rcp-ord { font-size: 11px; font-weight: 700; margin-top: 2px; }
    .rcp-cust { font-size: 10px; font-weight: 700; margin-top: 2px; unicode-bidi: plaintext; }
    .rcp-item {
        border-bottom: 1px dashed #000;
        padding: 4px 0;
        margin-bottom: 5px;
    }
    .rcp-item:last-child { border-bottom: none; margin-bottom: 0; }
    .rcp-name { font-size: 10px; font-weight: 700; margin-bottom: 2px; unicode-bidi: plaintext; }
    .rcp-meta {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 4px;
        font-size: 9px;
        margin-top: 3px;
    }
    .rcp-promo {
        border-top: 1px dashed #000;
        margin-top: 6px;
        padding-top: 5px;
        text-align: center;
        unicode-bidi: plaintext;
    }
    .rcp-promo-text {
        font-size: 9px;
        line-height: 1.55;
        margin-bottom: 3px;
    }
    .rcp-promo-phone {
        font-size: 10px;
        font-weight: 700;
        unicode-bidi: plaintext;
    }
    .lbl-slip {
        border: 1.2px solid #000;
        border-radius: 3px;
        padding: 2mm 1.5mm;
        text-align: center;
    }
    .lbl-cust {
        font-size: 10px;
        font-weight: 700;
        margin-bottom: 2px;
    }
    .lbl-top-row {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 4px;
        border-bottom: 1px solid #000;
        padding-bottom: 2px;
        margin-bottom: 3px;
        font-size: 9.5px;
    }
    .lbl-counter {
        background: #000;
        color: #fff;
        font-weight: 700;
        font-size: 9px;
        padding: 1px 5px;
        border-radius: 3px;
    }
    .lbl-title {
        font-size: 9.5px;
        font-weight: 700;
        margin-bottom: 2px;
    }
    .lbl-bc-wrap {
        width: 100%;
        text-align: center;
    }
    svg {
        width: 100%;
        max-width: 45mm;
        height: auto;
        display: block;
        margin: 2px auto;
    }
    .lbl-code {
        font-size: 9.5px;
        font-weight: 700;
        margin-top: 1px;
    }
</style>
</head>
<body>${slips.join('')}</body>
</html>`);
        w.document.close();
        w.focus();
        setTimeout(() => { w.print(); w.close(); }, 300);
    }

    // -------------------------------------------------------------------------
    // MOBILE CAMERA BARCODE SCANNER (Html5Qrcode + Native BarcodeDetector + Zoom)
    // -------------------------------------------------------------------------
    function setupCameraTrackEnhancements(track) {
        if (!track) return;
        const torchBtn = document.getElementById('odCameraTorchBtn');
        const zoomWrap = document.getElementById('odCameraZoomWrap');
        const zoomSlider = document.getElementById('odCameraZoomSlider');
        const zoomVal = document.getElementById('odCameraZoomVal');

        try {
            if (typeof track.getCapabilities === 'function') {
                const caps = track.getCapabilities() || {};
                if (caps.torch && torchBtn) {
                    torchBtn.classList.remove('d-none');
                }
                if (Array.isArray(caps.focusMode) && caps.focusMode.includes('continuous')) {
                    track.applyConstraints({ advanced: [{ focusMode: 'continuous' }] }).catch(() => {});
                }
                if (caps.zoom && zoomWrap && zoomSlider && zoomVal) {
                    const zMin = Math.max(1, Number(caps.zoom.min || 1));
                    const zMax = Math.min(3, Number(caps.zoom.max || 3));
                    if (zMax > zMin) {
                        const zStep = Number(caps.zoom.step || 0.1);
                        const zInit = Math.min(zMax, Math.max(zMin, 1.5));
                        zoomSlider.min = String(zMin);
                        zoomSlider.max = String(zMax);
                        zoomSlider.step = String(zStep);
                        zoomSlider.value = String(zInit);
                        zoomVal.textContent = `${zInit.toFixed(1)}x`;
                        zoomWrap.classList.remove('d-none');
                        track.applyConstraints({ advanced: [{ zoom: zInit }] }).catch(() => {});
                        zoomSlider.oninput = () => {
                            const val = Number(zoomSlider.value || 1);
                            zoomVal.textContent = `${val.toFixed(1)}x`;
                            track.applyConstraints({ advanced: [{ zoom: val }] }).catch(() => {});
                        };
                    }
                }
            }
        } catch (e) {}
    }

    function handleCameraDecodedHit(rawValue) {
        const val = String(rawValue || '').trim();
        if (!val || state.cameraHandlingHit) return;
        state.cameraHandlingHit = true;
        playDing();
        closeCameraScanner();
        routeScannedCameraValue(val);
    }

    async function startNativeBarcodeLoop(videoEl, onHit) {
        if (!('BarcodeDetector' in window) || !videoEl) return false;
        try {
            const desired = ['code_128', 'code_39', 'ean_13', 'ean_8', 'qr_code', 'codabar'];
            let formats = desired;
            if (typeof window.BarcodeDetector.getSupportedFormats === 'function') {
                const supported = await window.BarcodeDetector.getSupportedFormats();
                formats = desired.filter((f) => supported.includes(f));
            }
            if (formats.length === 0) return false;

            const detector = new window.BarcodeDetector({ formats });
            const tick = async () => {
                if (state.cameraHandlingHit || (!state.cameraHtml5Qr && !state.cameraStream)) return;
                if (videoEl.readyState >= 2) {
                    try {
                        const codes = await detector.detect(videoEl);
                        if (codes && codes.length > 0 && codes[0].rawValue) {
                            onHit(codes[0].rawValue);
                            return;
                        }
                    } catch (e) {}
                }
                state.cameraDetectTimer = setTimeout(tick, 140);
            };
            state.cameraDetectTimer = setTimeout(tick, 180);
            return true;
        } catch (e) {
            return false;
        }
    }

    async function openCameraScanner(target = 'main') {
        state.cameraTarget = target;
        state.cameraHandlingHit = false;
        const modalEl = document.getElementById('odCameraModal');
        const statusEl = document.getElementById('odCameraStatus');
        const torchBtn = document.getElementById('odCameraTorchBtn');
        const zoomWrap = document.getElementById('odCameraZoomWrap');
        const readerEl = document.getElementById('odCameraReader');
        const videoEl = document.getElementById('odCameraVideo');

        torchBtn?.classList.add('d-none');
        zoomWrap?.classList.add('d-none');
        state.cameraTorchOn = false;

        bootstrap.Modal.getOrCreateInstance(modalEl).show();

        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            statusEl.textContent = 'مرورگر یا اتصال غیرامن (HTTP) اجازه دسترسی به دوربین را نمی‌دهد. صفحه را با HTTPS باز کنید.';
            return;
        }

        // 1. Primary cross-device engine: local Html5Qrcode (1D Code128 + QR on iOS Safari & Android Chrome)
        if (typeof window.Html5Qrcode === 'function' && readerEl) {
            try {
                readerEl.classList.remove('d-none');
                videoEl?.classList.add('d-none');
                statusEl.textContent = 'در حال باز کردن دوربین پشت...';

                const formats = [];
                if (window.Html5QrcodeSupportedFormats) {
                    const F = window.Html5QrcodeSupportedFormats;
                    [F.CODE_128, F.CODE_39, F.EAN_13, F.EAN_8, F.QR_CODE].forEach((fmt) => {
                        if (fmt !== undefined) formats.push(fmt);
                    });
                }

                const html5Qr = new window.Html5Qrcode('odCameraReader', {
                    verbose: false,
                    formatsToSupport: formats.length ? formats : undefined,
                    experimentalFeatures: { useBarCodeDetectorIfSupported: false },
                });
                state.cameraHtml5Qr = html5Qr;

                await html5Qr.start(
                    { facingMode: { ideal: 'environment' } },
                    {
                        fps: 12,
                        qrbox: (viewfinderWidth, viewfinderHeight) => ({
                            width: Math.max(180, Math.floor(viewfinderWidth * 0.88)),
                            height: Math.max(90, Math.floor(viewfinderHeight * 0.42)),
                        }),
                        aspectRatio: 1.777778,
                        videoConstraints: {
                            facingMode: { ideal: 'environment' },
                            width: { ideal: 1280 },
                            height: { ideal: 720 },
                            advanced: [{ focusMode: 'continuous' }],
                        },
                    },
                    (decodedText) => handleCameraDecodedHit(decodedText),
                    () => {}
                );

                // Attach track enhancements (Zoom + Torch + Continuous Focus) and optional native BarcodeDetector assist
                const activeVideo = readerEl.querySelector('video');
                if (activeVideo && activeVideo.srcObject) {
                    state.cameraStream = activeVideo.srcObject;
                    const track = activeVideo.srcObject.getVideoTracks()[0];
                    setupCameraTrackEnhancements(track);
                    startNativeBarcodeLoop(activeVideo, handleCameraDecodedHit);
                }

                statusEl.textContent = 'دوربین آماده است — بارکد را افقی در خط قرمز قرار دهید...';
                return;
            } catch (qrErr) {
                // Fall back to direct getUserMedia + BarcodeDetector if Html5Qrcode fails
                if (state.cameraHtml5Qr) {
                    try { await state.cameraHtml5Qr.stop(); } catch (e) {}
                    try { state.cameraHtml5Qr.clear(); } catch (e) {}
                    state.cameraHtml5Qr = null;
                }
            }
        }

        // 2. Fallback: direct getUserMedia + native BarcodeDetector
        try {
            readerEl?.classList.add('d-none');
            videoEl?.classList.remove('d-none');
            statusEl.textContent = 'در حال باز کردن دوربین پشت...';
            const stream = await navigator.mediaDevices.getUserMedia({
                video: {
                    facingMode: { ideal: 'environment' },
                    width: { ideal: 1280 },
                    height: { ideal: 720 },
                    advanced: [{ focusMode: 'continuous' }],
                },
                audio: false,
            });
            state.cameraStream = stream;
            videoEl.srcObject = stream;
            await videoEl.play();

            const track = stream.getVideoTracks()[0];
            setupCameraTrackEnhancements(track);

            const startedNative = await startNativeBarcodeLoop(videoEl, handleCameraDecodedHit);
            statusEl.textContent = startedNative
                ? 'دوربین آماده است — بارکد را در کادر قرمز قرار دهید...'
                : 'دوربین باز شد، اما موتور اسکن بارکد در این مرورگر فعال نشد. کد را دستی وارد کنید.';
        } catch (err) {
            statusEl.textContent = `عدم دسترسی به دوربین: ${err.message}`;
        }
    }

    function closeCameraScanner() {
        if (state.cameraLoopId) {
            cancelAnimationFrame(state.cameraLoopId);
            state.cameraLoopId = null;
        }
        if (state.cameraDetectTimer) {
            clearTimeout(state.cameraDetectTimer);
            state.cameraDetectTimer = null;
        }
        if (state.cameraHtml5Qr) {
            const inst = state.cameraHtml5Qr;
            state.cameraHtml5Qr = null;
            Promise.resolve()
                .then(() => inst.stop())
                .catch(() => {})
                .finally(() => {
                    try { inst.clear(); } catch (e) {}
                });
        }
        if (state.cameraStream) {
            state.cameraStream.getTracks().forEach((t) => t.stop());
            state.cameraStream = null;
        }
        const video = document.getElementById('odCameraVideo');
        if (video) video.srcObject = null;
        const zoomSlider = document.getElementById('odCameraZoomSlider');
        if (zoomSlider) zoomSlider.oninput = null;
        const modalEl = document.getElementById('odCameraModal');
        bootstrap.Modal.getInstance(modalEl)?.hide();
    }

    async function toggleCameraTorch() {
        const track = state.cameraStream?.getVideoTracks?.()[0];
        if (!track) return;
        try {
            state.cameraTorchOn = !state.cameraTorchOn;
            await track.applyConstraints({ advanced: [{ torch: state.cameraTorchOn }] });
        } catch (e) {}
    }

    function routeScannedCameraValue(val) {
        if (state.cameraTarget === 'pick') {
            const inp = document.getElementById('odPvSecondScanInput');
            if (inp) inp.value = val;
            handlePickSecondScan(val);
        } else if (state.cameraTarget === 'handover') {
            handleHandoverScanInput(val);
        } else {
            const inp = document.getElementById('odSmartInput');
            if (inp) inp.value = val;
            handleSmartScan(val);
        }
    }

    // -------------------------------------------------------------------------
    // Sandbox Quick Order Spawners (for safe testing)
    // -------------------------------------------------------------------------
    async function spawnSandboxOrder(preset) {
        try {
            const res = await apiCall('sandbox/spawn-order', 'POST', { preset });
            playNewOrderChime();
            showToast(res.message || 'سفارش آزمایشی ثبت شد.', 'success');
            await loadAllData(true);
            if (res.order_number && preset === 'express') {
                const ord = (state.expressQueue.pending || []).find((o) => String(o.order_number) === String(res.order_number));
                if (ord) await printOrderInvoiceAndBarcodes(ord);
            }
        } catch (err) {
            playBuzzer();
            showToast(err.message, 'danger');
        }
    }

    // -------------------------------------------------------------------------
    // Event Wiring & Keyboard Shortcuts (Zero-Mouse)
    // -------------------------------------------------------------------------
    function bindEvents() {
        const smartInp = document.getElementById('odSmartInput');
        if (smartInp) {
            smartInp.addEventListener('keydown', (e) => {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    const v = smartInp.value;
                    smartInp.value = '';
                    handleSmartScan(v);
                } else if (e.key === 'Escape') {
                    smartInp.value = '';
                    hideSuggestions();
                }
            });
            smartInp.addEventListener('input', () => renderSmartSuggestions(smartInp.value));
        }

        document.addEventListener('click', (e) => {
            if (!e.target.closest('.od-smart-input-wrap')) hideSuggestions();
        });

        document.getElementById('odBtnSmartClear')?.addEventListener('click', () => {
            const el = document.getElementById('odSmartInput');
            if (el) { el.value = ''; el.focus(); }
            hideSuggestions();
        });

        document.getElementById('odBtnManualRefresh')?.addEventListener('click', () => {
            loadAllData(false).then(() => showToast('لیست‌ها بروزرسانی شدند.', 'info'));
        });

        // Fetch central print_settings on startup (even if toggle is hidden) and sync auto-print toggle
        const autoPrintEl = document.getElementById('odAutoPrintToggle');
        fetch(`${apiBase}/print_settings.php?_t=${Date.now()}`, {
            headers: buildAuthHeaders()
        })
            .then((r) => r.json())
            .then((j) => {
                if (j && j.success && j.print_settings) {
                    state.printSettings = j.print_settings;
                    state.autoPrintEnabled = j.print_settings.auto_print_new_orders !== false;
                    if (autoPrintEl) autoPrintEl.checked = state.autoPrintEnabled;
                }
            })
            .catch(() => {});

        if (autoPrintEl) {
            autoPrintEl.addEventListener('change', async () => {
                const desired = autoPrintEl.checked;
                state.autoPrintEnabled = desired;
                try {
                    const resp = await fetch(`${apiBase}/print_settings.php`, {
                        method: 'POST',
                        headers: buildAuthHeaders({ 'Content-Type': 'application/json' }),
                        body: JSON.stringify({
                            print_settings: { auto_print_new_orders: desired }
                        }),
                    });
                    const j = await resp.json().catch(() => ({}));
                    if (!resp.ok || !j.success) {
                        throw new Error(j.message || 'خطا در ذخیره تنظیم چاپ خودکار');
                    }
                    showToast(desired ? 'چاپ خودکار سفارش جدید (سرور و مامور محلی) فعال شد.' : 'چاپ خودکار سفارش جدید غیرفعال شد.', 'info');
                } catch (err) {
                    autoPrintEl.checked = !desired;
                    state.autoPrintEnabled = !desired;
                    playBuzzer();
                    showToast(err.message, 'danger');
                }
            });
        }

        // Camera triggers
        document.getElementById('odBtnCameraScan')?.addEventListener('click', () => openCameraScanner('main'));
        document.getElementById('odPvCameraBtn')?.addEventListener('click', () => openCameraScanner('pick'));
        document.getElementById('odHoCameraBtn')?.addEventListener('click', () => openCameraScanner('handover'));
        document.getElementById('odCameraTorchBtn')?.addEventListener('click', toggleCameraTorch);
        document.getElementById('odCameraModal')?.addEventListener('hidden.bs.modal', closeCameraScanner);
        document.getElementById('odPvApproveSnappBtn')?.addEventListener('click', () => {
            if (state.pickModalItem?.unit_id) {
                approveExpressOrder(state.pickModalItem.unit_id);
            }
        });

        // Pick Verify Modal events
        const pickModalEl = document.getElementById('odPickVerifyModal');
        pickModalEl?.addEventListener('shown.bs.modal', () => {
            const scanInp = document.getElementById('odPvSecondScanInput');
            if (!scanInp) return;
            scanInp.focus({ preventScroll: true });
            scanInp.select();
            requestAnimationFrame(() => {
                scanInp.focus({ preventScroll: true });
                scanInp.select();
            });
        });
        pickModalEl?.addEventListener('keydown', (e) => {
            if (e.ctrlKey || e.altKey || e.metaKey) return;
            const active = document.activeElement;
            if (active && ['INPUT', 'TEXTAREA', 'SELECT'].includes(active.tagName)) return;

            const scanInp = document.getElementById('odPvSecondScanInput');
            const subHidden = document.getElementById('odPvSubDrawer')?.classList.contains('d-none');

            if (e.key === 'Enter') {
                e.preventDefault();
                const val = scanInp ? scanInp.value : '';
                if (scanInp) scanInp.value = '';
                handlePickSecondScan(val);
            } else if (e.key === 'Escape') {
                bootstrap.Modal.getInstance(pickModalEl)?.hide();
            } else if (e.key.length === 1 && subHidden && scanInp) {
                e.preventDefault();
                scanInp.focus({ preventScroll: true });
                scanInp.value += e.key;
            }
        });
        document.getElementById('odPvSecondScanInput')?.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                const val = e.target.value;
                e.target.value = '';
                handlePickSecondScan(val);
            } else if (e.key === 'Escape') {
                bootstrap.Modal.getInstance(document.getElementById('odPickVerifyModal'))?.hide();
            }
        });
        document.getElementById('odPvConfirmBtn')?.addEventListener('click', () => {
            if (state.pickModalItem) commitPickItem(state.pickModalItem, '');
        });
        document.getElementById('odPvPrintBtn')?.addEventListener('click', () => {
            if (state.pickModalItem) printOrderInvoiceAndBarcodes(state.pickModalItem.raw_order || state.pickModalItem);
        });
        document.getElementById('odPvToggleSubBtn')?.addEventListener('click', () => {
            const dr = document.getElementById('odPvSubDrawer');
            dr.classList.toggle('d-none');
            if (!dr.classList.contains('d-none')) document.getElementById('odPvSubSearchInput')?.focus();
        });
        document.getElementById('odPvCancelItemBtn')?.addEventListener('click', cancelPickItemOutOfStock);
        pickModalEl?.addEventListener('hidden.bs.modal', () => {
            state.pickModalItem = null;
            focusMainInput();
        });

        bindSkuSearch('odPvSubSearchInput', 'odPvSubResults', (sku) => {
            if (state.pickModalItem) {
                commitPickItem(state.pickModalItem, sku, {
                    barcode: sku,
                    free_substitution: true,
                    substitution_type: 'CUSTOMER_AGREED',
                });
            }
        });

        // Handover Modal events
        const hoModalEl = document.getElementById('odHandoverModal');
        hoModalEl?.addEventListener('shown.bs.modal', () => {
            if (state._pendingPreScanUnitId) {
                const uid = state._pendingPreScanUnitId;
                state._pendingPreScanUnitId = null;
                stageHandoverUnitPreview(uid);
            }
            const targetId = state.handoverStep === 2 ? 'odHoPopInput' : 'odHoScanInput';
            const targetEl = document.getElementById(targetId);
            if (!targetEl) return;
            targetEl.focus({ preventScroll: true });
            requestAnimationFrame(() => targetEl.focus({ preventScroll: true }));
        });
        hoModalEl?.addEventListener('keydown', (e) => {
            if (state.handoverStep !== 1 || e.ctrlKey || e.altKey || e.metaKey) return;
            const active = document.activeElement;
            if (active && ['INPUT', 'TEXTAREA', 'SELECT'].includes(active.tagName)) return;

            const hoScanInp = document.getElementById('odHoScanInput');
            const subHidden = document.getElementById('odHoSubBox')?.classList.contains('d-none');

            if (e.key === 'Enter') {
                e.preventDefault();
                handleHandoverScanInput(hoScanInp ? hoScanInp.value : '');
            } else if (e.key === 'Escape') {
                if (state.handoverPendingUnitId) {
                    state.handoverPendingUnitId = null;
                    document.getElementById('odHoConfirmPreview').classList.add('d-none');
                    renderHandoverItems();
                } else {
                    bootstrap.Modal.getInstance(hoModalEl)?.hide();
                }
            } else if (e.key.length === 1 && subHidden && hoScanInp) {
                e.preventDefault();
                hoScanInp.focus({ preventScroll: true });
                hoScanInp.value += e.key;
            }
        });
        document.getElementById('odHoScanInput')?.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                handleHandoverScanInput(e.target.value);
            } else if (e.key === 'Escape' && state.handoverPendingUnitId) {
                state.handoverPendingUnitId = null;
                document.getElementById('odHoConfirmPreview').classList.add('d-none');
                renderHandoverItems();
            }
        });
        document.getElementById('odHoPreviewConfirmBtn')?.addEventListener('click', () => confirmPendingHandoverUnit(''));
        document.getElementById('odHoPreviewCancelBtn')?.addEventListener('click', () => {
            state.handoverPendingUnitId = null;
            document.getElementById('odHoConfirmPreview').classList.add('d-none');
            renderHandoverItems();
            document.getElementById('odHoScanInput')?.focus({ preventScroll: true });
        });
        document.getElementById('odHoGoStep2Btn')?.addEventListener('click', tryProceedToPopStep);
        document.getElementById('odHoConfirmPartialBtn')?.addEventListener('click', confirmPartialAndGoStep2);
        document.getElementById('odHoBackStep1Btn')?.addEventListener('click', () => setHandoverStep(1));
        document.getElementById('odHoPopForm')?.addEventListener('submit', submitFinalPopHandover);
        hoModalEl?.addEventListener('hidden.bs.modal', () => {
            state.handoverOrder = null;
            state.handoverPendingUnitId = null;
            state._pendingPreScanUnitId = null;
            focusMainInput();
        });

        bindSkuSearch('odHoSubSearchInput', 'odHoSubResults', applyHandoverSubstitution);

        // Print modal buttons
        document.getElementById('odBtnSendPrintAgent')?.addEventListener('click', sendPreviewToAgent);
        document.getElementById('odBtnPrintLabelsBrowser')?.addEventListener('click', () => printPreviewViaBrowser('labels'));
        document.getElementById('odBtnPrintBrowser')?.addEventListener('click', () => printPreviewViaBrowser('all'));

        // Sandbox buttons
        document.getElementById('odSbSpawnExpress')?.addEventListener('click', () => spawnSandboxOrder('express'));
        document.getElementById('odSbSpawnNormal')?.addEventListener('click', () => spawnSandboxOrder('normal_early'));
    }

    async function approveExpressOrder(unitId) {
        if (!unitId) return;
        try {
            const res = await apiCall('express_ops.php?action=approve_express', 'POST', {
                unit_id: Number(unitId),
                actor_id: currentUserId,
                actor_username: currentUsername,
            });
            playDing();
            showToast(res.message || 'سفارش با موفقیت در اسنپ تایید و آماده ارسال شد.', 'success');
            if (state.pickModalItem && state.pickModalItem.unit_id === Number(unitId)) {
                state.pickModalItem.needs_snapp_confirm = false;
                document.getElementById('odPvApproveSnappBtn')?.classList.add('d-none');
            }
            await loadAllData(true);
        } catch (err) {
            playBuzzer();
            showToast(err.message, 'danger');
        }
    }

    document.addEventListener('DOMContentLoaded', () => {
        bindEvents();
        loadAllData(false);
        focusMainInput();
        state.pollTimer = setInterval(() => loadAllData(true), 12000);
    });

    async function undoPickUnit(unitId) {
        if (!confirm('آیا از بازگشت این کالا به لیست «نیازمند کنارگذاری» (Undo) و برگشت موجودی انبار کنارگذاری مطمئن هستید؟')) {
            return;
        }
        try {
            await apiCall('express_ops.php?action=undo_pick', 'POST', {
                unit_id: Number(unitId),
                reason: 'کنارگذاری اشتباهی در میز کار اپراتور',
                actor_id: currentUserId,
                actor_username: currentUsername,
            });
            playDing();
            showToast('کالا با موفقیت به لیست «نیازمند کنارگذاری» بازگردانده شد.', 'success');
            await loadAllData(true);
        } catch (err) {
            playBuzzer();
            showToast(err.message, 'danger');
        }
    }

    window.OperatorDesk = {
        switchMainTab,
        filterPickScope,
        openPickModal,
        openHandoverModal,
        openCourierQuickSearch,
        tapHandoverUnit,
        cancelHandoverUnit,
        openHandoverSubBox,
        printOrderByUnit,
        approveExpressOrder,
        undoPickUnit,
        loadAllData,
    };
})();
