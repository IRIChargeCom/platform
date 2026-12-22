/**
 * Zero-Mouse Online Orders Operations Hub (Stations 1, 2, 3 + Global Alerts)
 * High-speed keyboard-wedge barcode workflow + Web Audio API synthesized feedback.
 */
(function () {
    const cfg = window.OPS_HUB_CONFIG || {};
    const apiBase = cfg.apiBaseUrl || '/central_api/api';
    const apiKey = cfg.apiKey || '';
    const currentUserId = cfg.currentUserId || null;
    const currentUsername = cfg.currentUsername || '';
    const isSandboxMode = Boolean(cfg.sandboxMode);

    const state = {
        activeStation: cfg.defaultStation || 'normal',
        vendors: [],
        warehouses: [],
        hubSettings: {
            require_mobile_manual_order: false,
            require_neighborhood_manual_order: false,
            require_mobile_express_pop: false,
            require_neighborhood_express_pop: false,
            unit_barcode_print_mode: 'BIXOLON',
        },
        labelSettings: {
            roll_mode: 'DIE_CUT',
            paper_width_mm: 55,
            label_width_mm: 50,
            label_height_mm: 30,
            show_panel_label: true,
            show_product_name: true,
            show_sku: true,
        },
        hubTransferCart: [],
        salesChannels: [],
        mcCart: [],
        mcOrders: [],
        urgentRecallItems: [],
        normalQueue: null,
        selectedExpectedUnitId: null,
        activePrintLock: null,
        printPollTimer: null,
        activeGateShipmentId: null,
        expressQueue: { pending: [], awaiting_handover: [], history: [] },
        expressSubtab: 'pending',
        expressQueueFilter: '',
        selectedExpressOrder: null,
        selectedExpressUnitId: null,
        lastPendingExpressCount: null,
        returnsQueue: [],
        selectedReturnUnit: null,
        scannedReturnBoxBarcode: '',
        scannedReturnUnitIds: new Set(),
        claimsSubtab: 'ready',
        claimsData: null,
        lastPreviewPayload: null,
        snappFetchedUnitIds: new Set(),
        flashMode: null, // null | 'EXPRESS_SIZE_MISMATCH' | 'HARD_BLOCK'
        flashContext: null,
        audioCtx: null,
    };

    function getAudioCtx() {
        if (!state.audioCtx) {
            const Ctx = window.AudioContext || window.webkitAudioContext;
            if (Ctx) state.audioCtx = new Ctx();
        }
        if (state.audioCtx && state.audioCtx.state === 'suspended') {
            state.audioCtx.resume().catch(() => {});
        }
        return state.audioCtx;
    }

    function playDing() {
        try {
            const ctx = getAudioCtx();
            if (!ctx) return;
            const now = ctx.currentTime;
            const osc = ctx.createOscillator();
            const gain = ctx.createGain();
            osc.type = 'sine';
            osc.frequency.setValueAtTime(880, now);
            osc.frequency.setValueAtTime(1320, now + 0.08);
            gain.gain.setValueAtTime(0.16, now);
            gain.gain.exponentialRampToValueAtTime(0.001, now + 0.22);
            osc.connect(gain);
            gain.connect(ctx.destination);
            osc.start(now);
            osc.stop(now + 0.24);
        } catch (e) {}
    }

    function playBuzzer() {
        try {
            const ctx = getAudioCtx();
            if (!ctx) return;
            const now = ctx.currentTime;
            [180, 235].forEach((freq) => {
                const osc = ctx.createOscillator();
                const gain = ctx.createGain();
                osc.type = 'sawtooth';
                osc.frequency.setValueAtTime(freq, now);
                gain.gain.setValueAtTime(0.18, now);
                gain.gain.exponentialRampToValueAtTime(0.001, now + 0.42);
                osc.connect(gain);
                gain.connect(ctx.destination);
                osc.start(now);
                osc.stop(now + 0.44);
            });
        } catch (e) {}
    }

    function playNewOrderPing() {
        try {
            const ctx = getAudioCtx();
            if (!ctx) return;
            const now = ctx.currentTime;
            const osc = ctx.createOscillator();
            const gain = ctx.createGain();
            osc.type = 'triangle';
            osc.frequency.setValueAtTime(1046.5, now);
            gain.gain.setValueAtTime(0.12, now);
            gain.gain.exponentialRampToValueAtTime(0.001, now + 0.25);
            osc.connect(gain);
            gain.connect(ctx.destination);
            osc.start(now);
            osc.stop(now + 0.26);
        } catch (e) {}
    }

    function esc(v) {
        return String(v ?? '').replace(/[&<>"']/g, (ch) => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;',
        }[ch]));
    }

    function normalizeDigits(str) {
        return String(str ?? '')
            .replace(/[\u06F0-\u06F9]/g, (c) => String(c.charCodeAt(0) - 0x06F0))
            .replace(/[\u0660-\u0669]/g, (c) => String(c.charCodeAt(0) - 0x0660));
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

    function normalizeMobileInput(str) {
        return normalizeDigits(str).replace(/[\s\-()]+/g, '').trim();
    }

    function validateIranianMobile(raw, allowEmpty = false) {
        const cleaned = normalizeMobileInput(raw);
        if (cleaned === '') {
            if (allowEmpty) return { valid: true, normalized: '', message: '' };
            return { valid: false, normalized: '', message: 'شماره موبایل مشتری الزامی است (۱۱ رقم، شروع با ۰۹).' };
        }
        if (!/^09\d{9}$/.test(cleaned)) {
            return {
                valid: false,
                normalized: cleaned,
                message: 'شماره موبایل نامعتبر است! باید دقیقاً ۱۱ رقم انگلیسی و با ۰۹ شروع شود (مثلاً 09123456789).',
            };
        }
        return { valid: true, normalized: cleaned, message: '' };
    }

    function bindMobileInputValidation(inputId, errorId, allowEmpty = true) {
        const inp = document.getElementById(inputId);
        const errEl = document.getElementById(errorId);
        if (!inp) return;
        const runCheck = () => {
            const cleaned = normalizeMobileInput(inp.value);
            if (inp.value !== cleaned) inp.value = cleaned;
            const res = validateIranianMobile(cleaned, allowEmpty);
            inp.classList.toggle('is-invalid', !res.valid);
            inp.classList.toggle('is-valid', res.valid && cleaned !== '');
            if (errEl) {
                errEl.textContent = res.message || '';
                errEl.classList.toggle('d-none', res.valid);
            }
            return res;
        };
        inp.addEventListener('input', runCheck);
        inp.addEventListener('blur', runCheck);
        inp._validateMobile = runCheck;
    }

    const UNIT_STATE_FA = {
        RESERVED: 'رزروشده',
        PICKED_AND_PACKED: 'بسته‌بندی‌شده',
        HANDOVER_PENDING_VERIFICATION: 'در انتظار تایید پیک',
        WITH_COURIER: 'نزد پیک',
        DELIVERED: 'تحویل مشتری',
        RETURN_IN_TRANSIT: 'در مسیر برگشت',
        RETURNED_TO_SNAPP: 'مرجوعی انبار اسنپ',
        RECEIVED_OK_W1: 'برگشت سالم به انبار ۱',
        RECEIVED_DAMAGED: 'مرجوعی آسیب‌دیده',
        RECEIVED_QC: 'مرجوعی قرنطینه',
        AT_FBS: 'موجود در انبار اسنپ',
        FBS_SOLD: 'فروش‌رفته در اسنپ',
        LOST_SUSPECTED: 'مشکوک به مفقودی',
        CLAIM_REQUESTED: 'درخواست خسارت ثبت‌شده',
        CLAIM_APPROVED: 'خسارت تاییدشده',
        CLAIM_PAID: 'خسارت تسویه‌شده',
        IN_TRANSIT_TO_SNAPP: 'در مسیر ارسال به اسنپ',
    };

    const RETURN_METHOD_FA = {
        POST: 'پست',
        TIPAX: 'تیپاکس',
        COURIER: 'پیک',
        IN_PERSON: 'تحویل حضوری',
    };

    function stateLabelFa(st) {
        return UNIT_STATE_FA[st] || st || '-';
    }

    function initTooltips(rootEl = document) {
        if (!window.bootstrap || !window.bootstrap.Tooltip) return;
        rootEl.querySelectorAll('[data-bs-toggle="tooltip"]').forEach((el) => {
            const existing = bootstrap.Tooltip.getInstance(el);
            if (existing) existing.dispose();
            new bootstrap.Tooltip(el, { trigger: 'hover' });
        });
    }

    function thumbTag(url, size = 38) {
        if (!url) {
            return `<span class="d-inline-flex align-items-center justify-content-center bg-light border rounded text-muted" style="width:${size}px;height:${size}px;"><i class="bi bi-image"></i></span>`;
        }
        return `<img src="${esc(url)}" alt="img" class="rounded border" style="width:${size}px;height:${size}px;object-fit:cover;">`;
    }

    function fmtShamsiDate(v) {
        if (!v) return '-';
        return window.OmsJalali ? window.OmsJalali.formatDate(v) : String(v);
    }

    function fmtShamsiDateTime(v) {
        if (!v) return '-';
        return window.OmsJalali ? window.OmsJalali.formatDateTime(v) : String(v);
    }

    function renderWarehouseStockBadges(stocks, activeLocId = null) {
        if (!Array.isArray(stocks) || stocks.length === 0) {
            return '';
        }
        return stocks.map((ws) => {
            const isSel = activeLocId && Number(ws.location_id) === Number(activeLocId);
            const qty = Number(ws.on_hand || 0);
            const cls = isSel ? 'bg-primary text-white' : (qty > 0 ? 'bg-light text-dark border' : 'bg-danger-subtle text-danger border');
            return `<span class="badge ${cls} me-1">${esc(ws.name || ws.code)}: ${qty}</span>`;
        }).join('');
    }

    function showToast(msg, variant = 'success') {
        const box = document.getElementById('opsToastBox');
        if (box) {
            box.className = `badge fs-6 py-2 px-3 bg-${variant}`;
            box.textContent = msg;
            box.classList.remove('d-none');
            clearTimeout(box._timer);
            box._timer = setTimeout(() => box.classList.add('d-none'), 4000);
        }
        const stack = document.getElementById('opsToastContainer');
        if (!stack) return;
        const bgCls = variant === 'danger' ? 'text-bg-danger' : (variant === 'warning' ? 'text-bg-warning' : (variant === 'info' ? 'text-bg-info' : 'text-bg-success'));
        const toastEl = document.createElement('div');
        toastEl.className = `toast align-items-center ${bgCls} border-0 shadow show`;
        toastEl.setAttribute('role', 'alert');
        toastEl.innerHTML = `
            <div class="d-flex">
                <div class="toast-body fw-bold">${esc(msg)}</div>
                <button type="button" class="btn-close ${variant === 'warning' || variant === 'info' ? '' : 'btn-close-white'} me-2 m-auto" aria-label="بستن"></button>
            </div>
        `;
        toastEl.querySelector('.btn-close')?.addEventListener('click', () => toastEl.remove());
        stack.appendChild(toastEl);
        setTimeout(() => toastEl.remove(), 4500);
    }

    function openActionModal(options) {
        const modalEl = document.getElementById('opsActionModal');
        const hdr = document.getElementById('opsActionModalHeader');
        const titleEl = document.getElementById('opsActionModalTitle');
        const msgEl = document.getElementById('opsActionModalMessage');
        const fieldsEl = document.getElementById('opsActionModalFields');
        const submitBtn = document.getElementById('opsActionModalSubmitBtn');
        const form = document.getElementById('opsActionModalForm');

        hdr.className = `modal-header ${options.headerClass || 'bg-primary text-white'}`;
        titleEl.textContent = options.title || 'تایید عملیات';
        msgEl.textContent = options.message || '';
        msgEl.classList.toggle('d-none', !options.message);
        submitBtn.className = `btn fw-bold ${options.submitClass || 'btn-primary'}`;
        submitBtn.textContent = options.submitLabel || 'تایید';

        const fields = options.fields || [];
        fieldsEl.innerHTML = fields.map((f) => `
            <div class="mb-3">
                <label class="form-label fw-bold small" for="oam_${esc(f.name)}">${esc(f.label)}</label>
                <input type="${esc(f.type || 'text')}"
                       id="oam_${esc(f.name)}"
                       name="${esc(f.name)}"
                       class="form-control"
                       ${f.dir ? `style="direction:${esc(f.dir)};"` : ''}
                       ${f.min !== undefined ? `min="${esc(f.min)}"` : ''}
                       value="${esc(f.defaultValue ?? '')}"
                       placeholder="${esc(f.placeholder || '')}"
                       ${f.required ? 'required' : ''}>
            </div>
        `).join('');

        return new Promise((resolve) => {
            const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
            let settled = false;

            const cleanup = () => {
                form.removeEventListener('submit', onSubmit);
                modalEl.removeEventListener('hidden.bs.modal', onHidden);
            };
            const onSubmit = (e) => {
                e.preventDefault();
                const values = {};
                fields.forEach((f) => {
                    const el = document.getElementById(`oam_${f.name}`);
                    values[f.name] = el ? normalizeDigits(el.value).trim() : '';
                });
                settled = true;
                cleanup();
                modal.hide();
                resolve({ confirmed: true, values });
            };
            const onHidden = () => {
                if (!settled) {
                    settled = true;
                    cleanup();
                    resolve({ confirmed: false, values: {} });
                }
            };

            form.addEventListener('submit', onSubmit);
            modalEl.addEventListener('hidden.bs.modal', onHidden);
            modal.show();
            setTimeout(() => {
                const firstInp = fieldsEl.querySelector('input');
                if (firstInp) firstInp.focus();
            }, 180);
        });
    }

    /**
     * Unified Pachin Fast Search component shared across OMS stations and modals.
     * Renders floating menus as a body-attached fixed portal (z-index 99999) so suggestions never clip.
     */
    function attachPachinFastSearch(opts) {
        const inp = typeof opts.input === 'string' ? document.getElementById(opts.input) : opts.input;
        const menu = typeof opts.dropdown === 'string' ? document.getElementById(opts.dropdown) : opts.dropdown;
        if (!inp || !menu) return null;

        const isPortal = opts.dropdownMode !== 'inline';
        if (isPortal) {
            menu.classList.add('pachin-fast-search-portal');
            if (menu.parentElement !== document.body) {
                document.body.appendChild(menu);
            }
        }

        let timer = null;
        let lastReqId = 0;

        const positionPortal = () => {
            if (!isPortal || menu.classList.contains('d-none')) return;
            const rect = inp.getBoundingClientRect();
            const vw = window.innerWidth || document.documentElement.clientWidth;
            const targetWidth = Math.min(Math.max(rect.width, 360), vw - 16);
            let leftPos = rect.left;
            if (leftPos + targetWidth > vw - 8) {
                leftPos = Math.max(8, vw - targetWidth - 8);
            }
            menu.style.left = `${Math.max(8, leftPos)}px`;
            menu.style.top = `${Math.max(8, rect.bottom + 4)}px`;
            menu.style.width = `${targetWidth}px`;
        };

        const showMenu = () => {
            menu.classList.remove('d-none');
            positionPortal();
        };

        const hideMenu = () => {
            if (isPortal) {
                menu.classList.add('d-none');
            }
            if (opts.clearOnEmpty) menu.innerHTML = '';
        };

        const runSearch = async (rawVal) => {
            const term = normalizeDigits(rawVal).trim();
            if (term.length < (opts.minLength || 2)) {
                hideMenu();
                return;
            }
            const reqId = ++lastReqId;
            try {
                const res = await apiCall(`hub_summary.php?action=sku_search&q=${encodeURIComponent(term)}&limit=${opts.limit || 12}`);
                if (reqId !== lastReqId) return;
                const items = res.items || [];
                if (items.length === 0) {
                    menu.innerHTML = '<div class="list-group-item small text-muted py-2">کالایی با این مشخصات یافت نشد.</div>';
                    showMenu();
                    return;
                }
                menu.innerHTML = '';
                items.forEach((it) => {
                    const row = document.createElement('div');
                    row.className = 'list-group-item pachin-fast-search-item py-2 px-2 d-flex align-items-center justify-content-between gap-2';
                    const stockBadgeCls = Number(it.current_stock) > 0 ? 'bg-success' : 'bg-danger';
                    const whBadges = Array.isArray(it.warehouse_stocks) && it.warehouse_stocks.length > 0
                        ? `<div class="mt-1">${renderWarehouseStockBadges(it.warehouse_stocks)}</div>`
                        : '';
                    row.innerHTML = `
                        <div class="d-flex align-items-center gap-2">
                            ${thumbTag(it.image_url, 36)}
                            <div class="small">
                                <div class="fw-bold text-dark">${esc(it.full_name || it.sku)}</div>
                                <div class="text-muted">
                                    <span class="font-monospace">${esc(it.sku)}</span>
                                    | سایز: <strong class="text-dark">${esc(it.size || '-')}</strong>
                                    | کل انبارها: <span class="badge ${stockBadgeCls}">${Number(it.current_stock ?? 0)}</span>
                                </div>
                                ${whBadges}
                            </div>
                        </div>
                        <div class="pfs-actions flex-shrink-0"></div>
                    `;
                    const actionsSlot = row.querySelector('.pfs-actions');
                    if (typeof opts.renderActions === 'function') {
                        opts.renderActions(it, actionsSlot, () => hideMenu());
                    } else {
                        const pickBtn = document.createElement('span');
                        pickBtn.className = 'badge bg-primary';
                        pickBtn.textContent = opts.actionLabel || 'انتخاب';
                        actionsSlot.appendChild(pickBtn);
                        row.addEventListener('click', () => {
                            hideMenu();
                            if (typeof opts.onSelect === 'function') opts.onSelect(it);
                        });
                    }
                    menu.appendChild(row);
                });
                showMenu();
            } catch (err) {
                menu.innerHTML = `<div class="list-group-item small text-danger">${esc(err.message)}</div>`;
                showMenu();
            }
        };

        inp.addEventListener('input', () => {
            clearTimeout(timer);
            const val = inp.value;
            timer = setTimeout(() => runSearch(val), 190);
        });

        if (isPortal) {
            window.addEventListener('scroll', positionPortal, true);
            window.addEventListener('resize', positionPortal);
            document.addEventListener('click', (e) => {
                if (!menu.contains(e.target) && e.target !== inp) {
                    menu.classList.add('d-none');
                }
            });
            inp.addEventListener('keydown', (e) => {
                if (e.key === 'Escape') {
                    menu.classList.add('d-none');
                } else if (e.key === 'Enter' && !opts.keepMenuOnEnter) {
                    menu.classList.add('d-none');
                }
            });
        }

        return { hideMenu, runSearch };
    }

    /**
     * Print isolated 57mm receipt or BIXOLON label HTML in a hidden iframe (zero dashboard print chrome).
     */
    function printIsolatedHtml(innerHtml, type = 'ORDER_RECEIPT') {
        const isLabel = type === 'WAREHOUSE_LABEL';
        const ls = state.labelSettings || {};
        const lblW = Math.max(20, Number(ls.label_width_mm || 50));
        const lblH = Math.max(15, Number(ls.label_height_mm || 30));
        const isCont = ls.roll_mode === 'CONTINUOUS_ROLL';
        const pageSizeCss = isLabel
            ? (isCont ? `size: ${Number(ls.paper_width_mm || 55)}mm auto; margin: 0;` : `size: ${lblW}mm ${lblH}mm; margin: 0;`)
            : 'size: 57mm auto; margin: 0;';
        const docHtml = `<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<style>
  @page { ${pageSizeCss} }
  *, *::before, *::after {
    box-sizing: border-box;
    -webkit-print-color-adjust: exact !important;
    print-color-adjust: exact !important;
  }
  html, body {
    margin: 0;
    padding: ${isLabel ? '1.2mm' : '2mm'};
    width: 100%;
    max-width: 100%;
    overflow-x: hidden;
    font-family: Tahoma, Vazirmatn, sans-serif;
    font-size: ${isLabel ? '11px' : '12px'};
    font-weight: 700;
    line-height: 1.35;
    color: #000 !important;
    background: #fff !important;
    direction: rtl;
    -webkit-font-smoothing: none;
  }
  body * {
    color: #000 !important;
    font-weight: 700 !important;
  }
  #sbPrintPreviewArea {
    width: 100% !important;
    max-width: 100% !important;
    padding: 0 !important;
    margin: 0 !important;
    border: none !important;
    box-shadow: none !important;
  }
  .label-card, .wh-label, .bix-label-inner {
    width: 100% !important;
    max-width: 100% !important;
    margin: 0 auto 2mm auto !important;
    padding: 1.5mm !important;
    border: 1.5px solid #000 !important;
    border-radius: 3px;
    box-sizing: border-box !important;
  }
  svg, svg * {
    shape-rendering: crispEdges !important;
  }
  svg {
    display: block;
    width: 100% !important;
    max-width: 100% !important;
    height: auto !important;
    margin: 1mm auto !important;
  }
  .border-bottom { border-bottom: 1.5px dashed #000 !important; padding-bottom: 3px; margin-bottom: 4px; }
  .border, .border-dark { border: 1.5px solid #000 !important; padding: 3px; }
  .fw-bold { font-weight: 800 !important; }
  .text-center { text-align: center; }
  .d-flex { display: flex; }
  .justify-content-between { justify-content: space-between; align-items: center; }
  .font-monospace { font-family: 'Courier New', Consolas, monospace; direction: ltr; letter-spacing: 0.2px; }
  .small { font-size: ${isLabel ? '10px' : '10.5px'}; font-weight: 700 !important; }
  .text-muted { color: #000 !important; opacity: 1 !important; }
  .w-100 { width: 100% !important; }
  .mb-1 { margin-bottom: 3px !important; }
  .mb-2 { margin-bottom: 5px !important; }
  .mt-1 { margin-top: 3px !important; }
  .mt-2 { margin-top: 5px !important; }
  .py-1 { padding-top: 3px !important; padding-bottom: 3px !important; }
  .pb-1 { padding-bottom: 3px !important; }
  .pb-2 { padding-bottom: 5px !important; }
  .badge {
    display: inline-block;
    padding: 2px 5px;
    border: 1.5px solid #000 !important;
    border-radius: 3px;
    font-weight: 800 !important;
    font-size: ${isLabel ? '10.5px' : '11px'};
  }
  .bg-dark, .badge.bg-dark {
    background: #000 !important;
    color: #fff !important;
  }
  .bg-dark *, .badge.bg-dark * {
    color: #fff !important;
  }
</style>
</head>
<body>${innerHtml}</body>
</html>`;

        const iframe = document.createElement('iframe');
        iframe.style.position = 'fixed';
        iframe.style.right = '0';
        iframe.style.bottom = '0';
        iframe.style.width = '0';
        iframe.style.height = '0';
        iframe.style.border = '0';
        document.body.appendChild(iframe);

        const cw = iframe.contentWindow;
        cw.document.open();
        cw.document.write(docHtml);
        cw.document.close();

        setTimeout(() => {
            cw.focus();
            cw.print();
            setTimeout(() => iframe.remove(), 1500);
        }, 120);
    }

    function printCurrentPreviewIsolated() {
        const areaEl = document.getElementById('sbPrintPreviewArea');
        if (!areaEl) return;
        const type = state.lastPreviewPayload?.printType || 'ORDER_RECEIPT';
        printIsolatedHtml(areaEl.innerHTML, type);
    }

    function buildPrintQueueHeaders() {
        const headers = {
            'Content-Type': 'application/json',
            'X-Api-Key': apiKey,
        };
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

    async function enqueueRealPrintQueue(printType, payload) {
        if (isSandboxMode) return { skipped_sandbox: true };
        const res = await fetch(`${apiBase}/print_queue.php`, {
            method: 'POST',
            headers: buildPrintQueueHeaders(),
            body: JSON.stringify({
                action: 'enqueue',
                print_type: printType,
                ...payload,
            }),
        });
        const data = await res.json().catch(() => ({ success: false, message: `HTTP ${res.status}` }));
        if (!res.ok || !data.success) {
            throw new Error(data.message || 'خطا در ارسال به صف چاپگر حرارتی');
        }
        return data;
    }

    function buildReceipt57mmPayloadFromExpress(o) {
        const units = Array.isArray(o.units) && o.units.length > 0 ? o.units : [o];
        const grouped = {};
        units.forEach((u) => {
            const sku = u.shipped_sku || u.ordered_sku;
            if (!grouped[sku]) {
                grouped[sku] = {
                    sku,
                    product_name: u.full_name || u.model_name || u.ordered_sku,
                    size: u.shipped_size || u.size || '-',
                    quantity: 0,
                    location_code: u.display_source_code || u.display_source_label || '',
                };
            }
            grouped[sku].quantity += 1;
        });
        return {
            order_id: o.order_number || String(o.unit_id),
            channel_name: o.channel_label || o.channel || o.shipping_type || 'EXPRESS',
            delivery_type: o.shipping_type || 'EXPRESS',
            buyer_name: o.customer_name || 'مشتری',
            buyer_phone: o.customer_mobile || '',
            buyer_neighborhood: o.customer_neighborhood || '',
            biker_name: o.biker_name || '',
            order_date: fmtShamsiDateTime(o.delivered_at || new Date()),
            items: Object.values(grouped),
        };
    }

    async function printStation2InitialOrderBundle(orderOrUnit) {
        if (!orderOrUnit) return;
        try {
            const res = await apiCall('express_ops.php?action=print_initial', 'POST', {
                order_number: orderOrUnit.order_number || '',
                unit_id: orderOrUnit.unit_id,
                skip_print_queue: true,
            });
            const labels = res.unit_labels || [];
            const slip = res.receipt_payload || buildReceipt57mmPayloadFromExpress(orderOrUnit);
            // پیش‌نمایش باز می‌شود تا کاربر روش چاپ (مامور محلی یا مرورگر) را انتخاب کند
            showStation2ReceiptAndLabelsPreview(slip, labels, res.print_mode || 'BIXOLON');
        } catch (err) {
            playBuzzer();
            showToast(err.message, 'danger');
        }
    }

    async function printOrderReceipt57(slip) {
        if (!slip || !slip.order_id) return;
        if (!isSandboxMode) {
            try {
                await enqueueRealPrintQueue('ORDER_RECEIPT', {
                    order_number: String(slip.order_id),
                    delivery_type: slip.delivery_type || 'EXPRESS',
                    channel_name: slip.channel_name || 'اسنپ‌شاپ',
                    buyer_name: slip.buyer_name || 'مشتری',
                    buyer_phone: slip.buyer_phone || '',
                    buyer_address: slip.buyer_neighborhood ? `محله: ${slip.buyer_neighborhood}` : '',
                    order_date: slip.order_date || '',
                    items: slip.items || [],
                    payload: slip,
                });
                playDing();
                showToast(`فیش ۵۷mm سفارش #${slip.order_id} به صف چاپگر پچین ارسال شد.`);
                return;
            } catch (err) {
                playBuzzer();
                showToast(`${err.message} — پیش‌نمایش چاپ مرورگر باز شد.`, 'warning');
            }
        }
        showSandboxReceiptPreview(slip);
    }

    function openSnappLabelWebPrint(labels) {
        if (!Array.isArray(labels) || labels.length === 0) return;
        const normalized = labels.map((l) => ({
            barcode: l.barcode || l.snapp_barcode || l.label_serial || '',
            product_name: l.product_name || l.title || l.full_name || l.sku || '',
            sku: l.sku || '',
            size: l.size || '',
            panel_label: l.panel_label || l.panel_name || 'اسنپ‌شاپ',
            order_number: l.order_number || l.order_code || '-',
        }));
        if (isSandboxMode) {
            showSandboxBixolonPreview(normalized[0]);
            return;
        }
        const form = document.createElement('form');
        form.method = 'POST';
        form.action = 'snapp_label_print.php';
        form.target = '_blank';
        const inp = document.createElement('input');
        inp.type = 'hidden';
        inp.name = 'payload';
        inp.value = JSON.stringify({ labels: normalized });
        form.appendChild(inp);
        document.body.appendChild(form);
        form.submit();
        form.remove();
    }

    function flashGreenSuccess() {
        playDing();
        const ov = document.getElementById('opsFlashOverlay');
        const cnt = document.getElementById('opsFlashContent');
        cnt.innerHTML = '';
        ov.className = 'fullscreen-flash-overlay fullscreen-flash-success show';
        setTimeout(() => {
            if (!state.flashMode) ov.classList.remove('show');
        }, 260);
    }

    function showHardRedBlock(title, subtitle) {
        playBuzzer();
        state.flashMode = 'HARD_BLOCK';
        const ov = document.getElementById('opsFlashOverlay');
        const cnt = document.getElementById('opsFlashContent');
        cnt.innerHTML = `
            <div class="p-4 rounded-4 border border-3 border-white bg-danger shadow-lg">
                <i class="bi bi-x-octagon-fill" style="font-size: 4rem;"></i>
                <h2 class="fw-bold mt-2">${esc(title)}</h2>
                ${subtitle ? `<p class="fs-5 mt-2 mb-4">${esc(subtitle)}</p>` : ''}
                <button type="button" class="btn btn-light btn-lg fw-bold px-5" onclick="OpsHub.dismissFlash()">
                    [ESC] اسکن مجدد
                </button>
            </div>
        `;
        ov.className = 'fullscreen-flash-overlay fullscreen-flash-error show';
    }

    function showExpressSizeMismatchOverlay(ctxData) {
        playBuzzer();
        state.flashMode = 'EXPRESS_SIZE_MISMATCH';
        state.flashContext = ctxData;
        const ord = ctxData.ordered_variant || {};
        const scn = ctxData.scanned_variant || {};
        const modelColor = `${ord.model_name || ord.full_name || ''} ${ord.color_name || ''}`.trim();
        const ov = document.getElementById('opsFlashOverlay');
        const cnt = document.getElementById('opsFlashContent');
        cnt.innerHTML = `
            <div class="p-4 rounded-4 border border-3 border-white bg-danger shadow-lg">
                <i class="bi bi-exclamation-triangle-fill" style="font-size: 3.5rem;"></i>
                <h2 class="fw-bold mt-2">مغایرت سایز!</h2>
                <p class="fs-4 fw-bold mb-4">
                    سفارش: ${esc(modelColor)} <span class="badge bg-light text-dark fs-4">${esc(ord.size || ord.sku)}</span>
                    | اسکن‌شده: <span class="badge bg-warning text-dark fs-4">${esc(scn.size || scn.sku)}</span>
                </p>
                <div class="d-grid gap-3">
                    <button type="button" class="btn btn-light btn-lg fw-bold py-3" onclick="OpsHub.dismissFlash()">
                        <span class="kbd-hint bg-dark text-white">F1</span> یا <span class="kbd-hint bg-dark text-white">ESC</span> — اشتباه برداشتم (اسکن مجدد)
                    </button>
                    <button type="button" class="btn btn-warning btn-lg fw-bold py-3 text-dark" onclick="OpsHub.submitExpressSubstitution('AGREED')">
                        <span class="kbd-hint bg-dark text-white">F2</span> — ارسال جایگزین با هماهنگی مشتری (AGREED)
                    </button>
                    <button type="button" class="btn btn-info btn-lg fw-bold py-3 text-dark" onclick="OpsHub.submitExpressSubstitution('STOCKOUT')">
                        <span class="kbd-hint bg-dark text-white">F3</span> — ارسال جایگزین به علت نبود سایز (STOCKOUT)
                    </button>
                </div>
            </div>
        `;
        ov.className = 'fullscreen-flash-overlay fullscreen-flash-error show';
    }

    function dismissFlash() {
        state.flashMode = null;
        state.flashContext = null;
        const ov = document.getElementById('opsFlashOverlay');
        ov.classList.remove('show');
        focusActiveInput();
    }

    async function apiCall(path, method = 'GET', body = null) {
        const headers = { 'X-Api-Key': apiKey };
        if (isSandboxMode) headers['X-OMS-SANDBOX'] = '1';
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

    function focusActiveInput() {
        if (state.flashMode) return;
        if (document.querySelector('.modal.show')) return;
        if (state.activeStation === 'normal') {
            document.getElementById('s1BarcodeInput')?.focus();
        } else if (state.activeStation === 'express') {
            const popSec = document.getElementById('s2PopSection');
            if (popSec && !popSec.classList.contains('d-none')) {
                document.getElementById('s2PopInput')?.focus();
            } else {
                document.getElementById('s2BarcodeInput')?.focus();
            }
        } else if (state.activeStation === 'returns') {
            if (state.selectedReturnUnit) {
                document.getElementById('s3BoxBarcodeInput')?.focus();
            } else {
                document.getElementById('s3LookupInput')?.focus();
            }
        }
    }

    function switchStation(station, subtab) {
        const rbac = cfg.rbac || {};
        if (station === 'normal' && rbac.canStation1 === false) station = cfg.defaultStation || 'express';
        if (station === 'express' && rbac.canStation2 === false) station = cfg.defaultStation || 'normal';
        if (station === 'returns' && rbac.canStation3 === false) station = cfg.defaultStation || 'express';
        if (station === 'claims' && rbac.canStation4 === false) station = cfg.defaultStation || 'express';

        state.activeStation = station;
        document.getElementById('stationNormal')?.classList.toggle('d-none', station !== 'normal');
        document.getElementById('stationExpress')?.classList.toggle('d-none', station !== 'express');
        document.getElementById('stationReturns')?.classList.toggle('d-none', station !== 'returns');
        document.getElementById('stationClaims')?.classList.toggle('d-none', station !== 'claims');
        document.getElementById('stationCancellations')?.classList.toggle('d-none', station !== 'cancellations');

        const tabNorm = document.getElementById('tabBtnNormal');
        const tabExp = document.getElementById('tabBtnExpress');
        const tabRet = document.getElementById('tabBtnReturns');
        const tabClm = document.getElementById('tabBtnClaims');
        const tabCnl = document.getElementById('tabBtnCancellations');
        if (tabNorm) tabNorm.className = station === 'normal' ? 'btn btn-primary station-tab-btn' : 'btn btn-outline-primary station-tab-btn';
        if (tabExp) tabExp.className = station === 'express' ? 'btn btn-primary station-tab-btn' : 'btn btn-outline-primary station-tab-btn';
        if (tabRet) tabRet.className = station === 'returns' ? 'btn btn-primary station-tab-btn' : 'btn btn-outline-primary station-tab-btn';
        if (tabClm) tabClm.className = station === 'claims' ? 'btn btn-danger station-tab-btn' : 'btn btn-outline-primary station-tab-btn';
        if (tabCnl) tabCnl.className = station === 'cancellations' ? 'btn btn-danger station-tab-btn position-relative' : 'btn btn-outline-danger station-tab-btn position-relative';

        if (station === 'normal' && rbac.canStation1 !== false) loadNormalQueue();
        if (station === 'express' && rbac.canStation2 !== false) loadExpressQueue();
        if (station === 'returns' && rbac.canStation3 !== false) {
            loadReturnsQueue();
            loadMultiChannelOrders();
        }
        if (station === 'claims' && rbac.canStation4 !== false) loadClaimsDashboard();
        if (station === 'cancellations') {
            if (subtab) state.cancelSubtab = subtab;
            loadCancellations();
        }
        setTimeout(focusActiveInput, 60);
    }

    // =========================================================================
    // GLOBAL HUB SUMMARY, URGENT RECALLS & DLQ MODAL
    // =========================================================================

    async function refreshHubSummary() {
        try {
            const data = await apiCall('hub_summary.php');
            const c = data.counts || {};
            const setTxt = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };
            setTxt('hdrPackTotal', c.pack_pending_total ?? 0);
            setTxt('hdrPackNormal', c.normal_pending ?? 0);
            setTxt('hdrPackExpress', c.express_pending ?? 0);
            setTxt('hdrPackFbm', c.fbm_pending ?? 0);
            setTxt('hdrHandoverTotal', c.ready_handover_total ?? 0);
            setTxt('hdrHandoverNormal', c.ready_handover_normal ?? 0);
            setTxt('hdrHandoverExpress', c.ready_handover_express ?? 0);
            setTxt('hdrReturnExpected', c.return_expected ?? 0);
            setTxt('hdrDlqCount', c.dlq_count ?? 0);
            setTxt('hdrFbsReadyClaim', c.fbs_ready_for_claim_count ?? 0);
            setTxt('hdrFbsModeBadge', c.fbs_reconcile_mode === 'ACTIVE' ? 'عملیاتی فعال' : 'حالت گزارش');

            const cnl = c.cancellations || data.cancellations || {};
            const cnlTotal = Number(cnl.open_post_handover_total || 0);
            const cnlUrgent = Number(cnl.express_new_urgent || 0);
            setTxt('hdrCanceledAtSnapp', cnlTotal);
            setTxt('hdrCancelExpress', Number(cnl.express_open || 0));
            setTxt('hdrCancelNormal', Number(cnl.normal_open || 0));
            setTxt('cancelCntExpress', Number(cnl.express_open || 0));
            setTxt('cancelCntNormal', Number(cnl.normal_open || 0));
            setTxt('cancelCntPre', Number(cnl.pre_handover_open || 0));
            const tabBadge = document.getElementById('tabCancelBadge');
            if (tabBadge) {
                tabBadge.textContent = cnlTotal + Number(cnl.pre_handover_open || 0);
                tabBadge.classList.toggle('d-none', (cnlTotal + Number(cnl.pre_handover_open || 0)) <= 0);
            }
            const cnlBanner = document.getElementById('urgentExpressCancelBanner');
            if (cnlBanner) {
                if (cnlUrgent > 0) {
                    setTxt('urgentExpressCancelBannerText', `${cnlUrgent} سفارش اکسپرس پس از تحویل به پیک لغو شده — نیاز به تماس فوری با مشتری`);
                    cnlBanner.classList.remove('d-none');
                } else {
                    cnlBanner.classList.add('d-none');
                }
            }
            if (cnl.last_sync_at) {
                setTxt('cancelLastSyncBadge', `آخرین استعلام: ${cnl.last_sync_at}`);
            }

            state.urgentRecallItems = data.urgent_recall_items || [];
            const banner = document.getElementById('urgentRecallBanner');
            if (state.urgentRecallItems.length > 0) {
                document.getElementById('urgentRecallBannerText').textContent =
                    `هشدار فوری: ${state.urgentRecallItems.length} جفت کالای جایگزین‌شده به انبار اسنپ مرجوع شده است — فوری درخواست عودت از انبار اسنپ ثبت کنید تا با سایز اشتباه مجدداً فروخته نشود!`;
                banner.classList.remove('d-none');
            } else {
                banner.classList.add('d-none');
            }

            if (Array.isArray(data.vendors) && data.vendors.length > 0 && state.vendors.length === 0) {
                state.vendors = data.vendors;
                populateVendorSelectors();
            }
            if (Array.isArray(data.warehouses)) {
                state.warehouses = data.warehouses;
                populateWarehouseSelectors();
            }
            if (data.hub_settings) {
                state.hubSettings = data.hub_settings;
                applyHubSettingsToForms();
            }
            if (data.label_settings) {
                state.labelSettings = data.label_settings;
            }
            if (data.print_settings) {
                state.printSettings = data.print_settings;
            }
            if (Array.isArray(data.sales_channels) && data.sales_channels.length > 0 && state.salesChannels.length === 0) {
                state.salesChannels = data.sales_channels;
                populateChannelSelectors();
            }
        } catch (err) {
            if (isSandboxMode && err.errorCode === 'SANDBOX_NOT_INITIALIZED' && !state._sandboxAutoInitTried) {
                state._sandboxAutoInitTried = true;
                try {
                    await apiCall('sandbox/init-or-reset', 'POST', {});
                    await refreshHubSummary();
                    await loadNormalQueue();
                    return;
                } catch (e2) {}
            }
            console.warn('Hub summary error:', err);
        }
    }

    function populateWarehouseSelectors() {
        const list = state.warehouses || [];
        const autoOpt = '<option value="">خودکار طبق اولویت فعال</option>';
        const whOpts = list.map((w, idx) => `<option value="${w.id}">${esc((w.name || w.code) + ' (' + w.code + ')' + (idx === 0 ? ' ★ اولویت ۱' : ''))}</option>`).join('');

        ['s1SourceWarehouseSelect', 's2SourceWarehouseSelect', 'mcSourceWarehouseSelect'].forEach((id) => {
            const el = document.getElementById(id);
            if (el) {
                const prev = el.value;
                el.innerHTML = autoOpt + whOpts;
                if (prev && list.some((w) => String(w.id) === prev)) el.value = prev;
            }
        });

        ['s3ReturnDestWarehouseSelect', 'exchReturnDestLoc'].forEach((id) => {
            const el = document.getElementById(id);
            if (el) {
                const prev = el.value;
                el.innerHTML = whOpts || '<option value="1">انبار ۱ ویانزا (W1)</option>';
                if (prev && list.some((w) => String(w.id) === prev)) {
                    el.value = prev;
                } else if (list.length > 0) {
                    el.value = String(list[0].id);
                }
            }
        });
        syncReturnDestButtonLabel();
    }

    function syncReturnDestButtonLabel() {
        const sel = document.getElementById('s3ReturnDestWarehouseSelect');
        const lbl = document.getElementById('s3BtnOkWhLabel');
        if (!sel || !lbl) return;
        const opt = sel.options[sel.selectedIndex];
        lbl.textContent = opt ? opt.textContent.replace(/\s*★.*$/, '') : 'انبار اولویت اول';
    }

    function applyHubSettingsToForms() {
        const s = state.hubSettings || {};
        const setLabel = (elId, baseText, required) => {
            const el = document.getElementById(elId);
            if (el) {
                el.innerHTML = `${baseText} ${required ? '<span class="badge bg-danger ms-1">الزامی</span>' : '<span class="text-muted">(اختیاری)</span>'}`;
            }
        };
        setLabel('mcCustomerMobileLabel', 'شماره موبایل (۰۹xxxxxxxxx)', Boolean(s.require_mobile_manual_order));
        setLabel('mcCustomerNeighborhoodLabel', 'محله / محدوده آدرس', Boolean(s.require_neighborhood_manual_order));
        setLabel('s2CrmPhoneLabel', 'شماره موبایل مشتری (۰۹xxxxxxxxx)', Boolean(s.require_mobile_express_pop));
        setLabel('s2CrmNeighborhoodLabel', 'محله / محدوده تحویل', Boolean(s.require_neighborhood_express_pop));
    }

    function populateChannelSelectors() {
        const mcSel = document.getElementById('mcChannelCode');
        const filterSel = document.getElementById('s3McChannelFilter');
        const nonBerelian = state.salesChannels.filter((c) => c.code !== 'POS_BERELIAN');
        if (mcSel) {
            mcSel.innerHTML = nonBerelian.map((c) => `<option value="${esc(c.code)}">${esc(c.name)} (${esc(c.code)})</option>`).join('');
            const bas = nonBerelian.find((c) => c.code === 'BASALAM');
            if (bas) mcSel.value = 'BASALAM';
        }
        if (filterSel) {
            filterSel.innerHTML = '<option value="">همه کانال‌ها</option>' +
                state.salesChannels.map((c) => `<option value="${esc(c.code)}">${esc(c.name)}</option>`).join('');
        }
    }

    function populateVendorSelectors() {
        const s1 = document.getElementById('s1VendorSelect');
        const s2 = document.getElementById('s2VendorFilter');
        const s3 = document.getElementById('s3VendorSelect');
        const s4 = document.getElementById('s4VendorSelect');

        const opts = state.vendors.map((v) => `<option value="${v.id}">${esc(v.label)} (${esc(v.vendor_code)})</option>`).join('');
        if (s1) s1.innerHTML = opts;
        if (s2) s2.innerHTML = `<option value="">همه پنل‌ها</option>${opts}`;
        if (s3) s3.innerHTML = `<option value="">همه پنل‌ها</option>${opts}`;
        if (s4) s4.innerHTML = `<option value="">همه پنل‌ها</option>${opts}`;
    }

    function openUrgentRecallModal() {
        const body = document.getElementById('urgentRecallModalBody');
        if (state.urgentRecallItems.length === 0) {
            body.innerHTML = '<div class="alert alert-success">هیچ مورد عودت فوری باز وجود ندارد.</div>';
        } else {
            body.innerHTML = `
                <table class="table table-bordered align-middle">
                    <thead class="table-danger">
                        <tr>
                            <th>سفارش</th>
                            <th>پنل فروشنده</th>
                            <th>سایز سفارش‌شده</th>
                            <th>سایز واقعی ارسال‌شده</th>
                            <th>اقدام</th>
                        </tr>
                    </thead>
                    <tbody>
                        ${state.urgentRecallItems.map((it) => `
                            <tr>
                                <td class="fw-bold font-monospace">${esc(it.order_number)}</td>
                                <td>${esc(it.vendor_label || it.vendor_code)}</td>
                                <td>${esc(it.ordered_size || it.ordered_sku)} <small class="text-muted">(${esc(it.ordered_sku)})</small></td>
                                <td class="text-danger fw-bold">${esc(it.shipped_size || it.shipped_sku)} <small class="text-muted">(${esc(it.shipped_sku)})</small></td>
                                <td>
                                    <button type="button" class="btn btn-sm btn-danger fw-bold" onclick="OpsHub.ackUrgentRecall(${it.unit_id}, this)">
                                        ثبت درخواست عودت انجام شد
                                    </button>
                                </td>
                            </tr>
                        `).join('')}
                    </tbody>
                </table>
            `;
        }
        bootstrap.Modal.getOrCreateInstance(document.getElementById('urgentRecallModal')).show();
    }

    async function ackUrgentRecall(unitId, btn) {
        btn.disabled = true;
        try {
            await apiCall('hub_summary.php?action=ack_recall', 'POST', { unit_id: unitId, actor_id: currentUserId });
            playDing();
            await refreshHubSummary();
            openUrgentRecallModal();
        } catch (err) {
            playBuzzer();
            showToast(err.message, 'danger');
            btn.disabled = false;
        }
    }

    async function openDlqModal() {
        const body = document.getElementById('dlqModalBody');
        body.innerHTML = '<div class="text-center py-4"><span class="spinner-border"></span> در حال دریافت صف خطا...</div>';
        bootstrap.Modal.getOrCreateInstance(document.getElementById('dlqModal')).show();
        try {
            const res = await apiCall('dead_letter.php');
            const items = res.items || [];
            if (items.length === 0) {
                body.innerHTML = '<div class="alert alert-success mb-0">صف خطای رویدادهای اسنپ (DLQ) خالی است.</div>';
                return;
            }
            body.innerHTML = items.map((ev) => {
                let parsed = {};
                try { parsed = JSON.parse(ev.payload || '{}'); } catch (e) {}
                const vpiGuess = parsed.vendor_product_info_id || parsed.vpi || (parsed.items && parsed.items[0] && parsed.items[0].vendor_product_info_id) || '';
                const needsVpi = String(ev.error_message || '').toLowerCase().includes('vpi') || vpiGuess !== '';
                return `
                    <div class="card mb-3 border-warning">
                        <div class="card-body">
                            <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-2">
                                <div>
                                    <span class="badge bg-danger">#${ev.id}</span>
                                    <span class="badge bg-dark">${esc(ev.event_type)}</span>
                                    <span class="fw-bold ms-2">سفارش: ${esc(ev.order_number || '-')}</span>
                                    <span class="text-muted small ms-2">پنل: ${esc(ev.vendor_label || ev.vendor_id)}</span>
                                </div>
                                <small class="text-muted">${esc(ev.received_at)}</small>
                            </div>
                            <div class="alert alert-danger py-1 px-2 small mb-2">${esc(ev.error_message)}</div>
                            <div class="row g-2 align-items-end">
                                ${needsVpi ? `
                                    <div class="col-md-3">
                                        <label class="form-label small fw-bold">کد VPI اسنپ</label>
                                        <input type="text" class="form-control form-control-sm dlq-vpi" data-id="${ev.id}" value="${esc(vpiGuess)}">
                                    </div>
                                    <div class="col-md-5">
                                        <label class="form-label small fw-bold">SKU محلی متناظر</label>
                                        <input type="text" class="form-control form-control-sm dlq-sku" data-id="${ev.id}" list="dlqSkuDatalist" placeholder="جستجو یا وارد کردن SKU..." oninput="OpsHub.searchDlqSkus(this.value)">
                                    </div>
                                    <div class="col-md-4">
                                        <button type="button" class="btn btn-sm btn-primary fw-bold w-100" onclick="OpsHub.mapAndReplayDlq(${ev.id}, ${ev.vendor_id})">
                                            ثبت مپینگ VPI + پردازش مجدد (Replay)
                                        </button>
                                    </div>
                                ` : `
                                    <div class="col-md-12 text-end">
                                        <button type="button" class="btn btn-sm btn-warning fw-bold" onclick="OpsHub.replayDlqOnly(${ev.id})">
                                            پردازش مجدد (Replay)
                                        </button>
                                    </div>
                                `}
                            </div>
                        </div>
                    </div>
                `;
            }).join('') + '<datalist id="dlqSkuDatalist"></datalist>';
        } catch (err) {
            body.innerHTML = `<div class="alert alert-danger">${esc(err.message)}</div>`;
        }
    }

    let skuSearchTimer = null;
    function searchDlqSkus(q) {
        clearTimeout(skuSearchTimer);
        skuSearchTimer = setTimeout(async () => {
            if (!q || q.length < 2) return;
            try {
                const res = await apiCall(`hub_summary.php?action=sku_search&q=${encodeURIComponent(q)}&limit=15`);
                const dl = document.getElementById('dlqSkuDatalist');
                if (dl) {
                    dl.innerHTML = (res.items || []).map((it) => `<option value="${esc(it.sku)}">${esc(it.full_name)} (سایز ${esc(it.size)})</option>`).join('');
                }
            } catch (e) {}
        }, 250);
    }

    async function mapAndReplayDlq(rawId, vendorId) {
        const vpi = document.querySelector(`.dlq-vpi[data-id="${rawId}"]`)?.value.trim() || '';
        const sku = document.querySelector(`.dlq-sku[data-id="${rawId}"]`)?.value.trim() || '';
        if (!vpi || !sku) {
            showToast('کد تنوع اسنپ (VPI) و SKU محلی الزامی است.', 'warning');
            return;
        }
        try {
            await apiCall('vpi_map_and_replay.php', 'POST', {
                raw_event_id: rawId,
                vendor_id: vendorId,
                vendor_product_info_id: vpi,
                local_sku: sku,
            });
            playDing();
            showToast('مپینگ تنوع اسنپ ثبت و رویداد مجدداً پردازش شد.');
            await refreshHubSummary();
            await openDlqModal();
        } catch (err) {
            playBuzzer();
            showToast(err.message, 'danger');
        }
    }

    async function replayDlqOnly(rawId) {
        try {
            await apiCall('dead_letter.php', 'POST', { id: rawId });
            playDing();
            showToast('رویداد مجدداً پردازش شد.');
            await refreshHubSummary();
            await openDlqModal();
        } catch (err) {
            playBuzzer();
            showToast(err.message, 'danger');
        }
    }

    // =========================================================================
    // STATION 1: NORMAL HANDOVER + BIXOLON PRINT-CONFIRMED COMMIT
    // =========================================================================

    let s1AutoSelectedVendor = false;

    async function loadNormalPanelsSummary() {
        const strip = document.getElementById('s1PanelTabsStrip');
        try {
            const data = await apiCall('normal_ops.php?action=panels_summary');
            const panels = data.panels || [];
            const sel = document.getElementById('s1VendorSelect');
            if (!s1AutoSelectedVendor && sel && data.recommended_vendor_id) {
                sel.value = String(data.recommended_vendor_id);
                s1AutoSelectedVendor = true;
            }
            const curVid = Number(sel?.value || 0);
            if (strip) {
                strip.innerHTML = panels.map((p) => {
                    const active = Number(p.vendor_id) === curVid;
                    return `
                        <button type="button" class="btn btn-sm ${active ? 'btn-primary' : 'btn-outline-secondary'} fw-bold d-flex align-items-center gap-2 px-3 py-2"
                                onclick="OpsHub.switchNormalPanel(${p.vendor_id})">
                            <span>${esc(p.label)}</span>
                            <code class="${active ? 'text-light' : 'text-muted'} small">${esc(p.vendor_code)}</code>
                            ${p.ready_count > 0 ? `<span class="badge bg-success">${p.ready_count} آماده RTS</span>` : ''}
                            ${p.staged_count > 0 ? `<span class="badge bg-warning text-dark">${p.staged_count} کنارگذاری</span>` : ''}
                            ${p.due_count > 0 ? `<span class="badge bg-danger">${p.due_count} انتظار</span>` : ''}
                            ${p.active_rts_count > 0 ? `<span class="badge bg-info text-dark">${p.active_rts_count} محموله باز</span>` : ''}
                        </button>
                    `;
                }).join('');
            }
        } catch (e) {}
    }

    async function switchNormalPanel(vendorId) {
        const sel = document.getElementById('s1VendorSelect');
        if (sel) sel.value = String(vendorId);
        s1AutoSelectedVendor = true;
        await loadNormalQueue();
    }

    async function loadNormalQueue() {
        await loadNormalPanelsSummary();
        const vendorId = document.getElementById('s1VendorSelect')?.value || 1;
        try {
            const data = await apiCall(`normal_ops.php?action=queue&vendor_id=${encodeURIComponent(vendorId)}`);
            state.normalQueue = data;
            renderNormalQueue();
        } catch (err) {
            showToast(err.message, 'danger');
        }
    }

    function renderNormalQueue() {
        const q = state.normalQueue;
        if (!q) return;
        const s = q.summary || {};
        document.getElementById('s1CommStats').textContent = `${s.commitment_packed}/${s.commitment_total}`;
        document.getElementById('s1ConsStats').textContent = `${s.consignment_packed}/${s.consignment_total}`;
        const pct = s.total_due > 0 ? Math.round((s.total_scanned / s.total_due) * 100) : 0;
        const bar = document.getElementById('s1ProgressBar');
        bar.style.width = `${pct}%`;
        bar.textContent = `${s.total_scanned} / ${s.total_due}`;

        const rtsReadyCount = s.unassigned_packed_count ?? s.packed_ready_count ?? 0;
        const gatePendingCount = s.rts_pending_gate_count ?? 0;
        const rtsBadge = document.getElementById('s1RtsReadyBadge');
        if (rtsBadge) rtsBadge.textContent = rtsReadyCount;
        const rtsBtn = document.getElementById('s1BtnOpenRtsCreate');
        if (rtsBtn) rtsBtn.disabled = !(rtsReadyCount > 0);
        const gateBadge = document.getElementById('s1GatePendingBadge');
        if (gateBadge) gateBadge.textContent = gatePendingCount;
        const gateBtn = document.getElementById('s1BtnOpenGateScan');
        if (gateBtn) gateBtn.disabled = !((q.active_rts_shipments || []).length > 0);

        const dueAll = [
            ...(q.commitment_due || []).map((r) => ({ ...r, _kindLabel: 'تعهد سفارش', _kindCls: 'bg-primary' })),
            ...(q.consignment_due || []).map((r) => ({ ...r, _kindLabel: 'امانی', _kindCls: 'bg-info text-dark' })),
        ];
        document.getElementById('s1DueCountBadge').textContent = dueAll.length;
        document.getElementById('s1DueTableBody').innerHTML = dueAll.length === 0
            ? '<tr><td colspan="4" class="text-center text-muted py-3">اقلام در انتظار اسکن برای این پنل وجود ندارد.</td></tr>'
            : dueAll.map((r) => {
                const isSel = state.selectedExpectedUnitId === r.unit_id;
                return `
                <tr class="oms-selectable-row ${isSel ? 'table-primary oms-row-selected' : ''}" onclick="OpsHub.selectNormalUnit(${r.unit_id})" title="برای هدف‌گذاری این ردیف کلیک کنید">
                    <td>
                        <div class="d-flex align-items-center gap-1">
                            ${thumbTag(r.image_url, 34)}
                            <span class="badge ${r._kindCls}">${r._kindLabel}</span>
                        </div>
                    </td>
                    <td><div class="fw-bold font-monospace">${esc(r.order_number)}</div><small class="text-muted">${esc(r.ordered_sku)}</small></td>
                    <td>
                        <div class="d-flex align-items-center gap-1 flex-wrap">
                            <span>${esc(r.full_name || r.ordered_sku)}</span>
                            ${isSel ? '<span class="badge bg-primary">هدف</span>' : ''}
                        </div>
                        <span class="badge bg-dark">سایز ${esc(r.size || '-')}</span>
                    </td>
                    <td class="text-nowrap">
                        <div class="oms-row-actions">
                            <button type="button" class="btn btn-xs btn-warning text-dark fw-bold text-nowrap" onclick="event.stopPropagation(); OpsHub.stageNormalUnit(${r.unit_id})" data-bs-toggle="tooltip" title="کنارگذاری ۲۴ ساعته قبل از صدور بارکد اسنپ">
                                <i class="bi bi-box-seam"></i> کنارگذاری
                            </button>
                        </div>
                    </td>
                </tr>
            `;
            }).join('');

        const staged = q.staged_units || [];
        const stagedBadge = document.getElementById('s1StagedCountBadge');
        if (stagedBadge) stagedBadge.textContent = staged.length;
        const stagedBody = document.getElementById('s1StagedTableBody');
        if (stagedBody) {
            stagedBody.innerHTML = staged.length === 0
                ? '<tr><td colspan="3" class="text-center text-muted py-3">کالایی در انتظار بارکد اسنپ نیست.</td></tr>'
                : staged.map((r) => `
                    <tr>
                        <td>
                            <div class="d-flex align-items-center gap-2">
                                ${thumbTag(r.image_url, 32)}
                                <div>
                                    <div class="fw-bold font-monospace">${esc(r.order_number)} <span class="badge bg-info-subtle text-dark border ms-1">U-${r.unit_id}</span></div>
                                    <small>${esc(r.ordered_sku)} | سایز ${esc(r.size || '-')}</small>
                                </div>
                            </div>
                        </td>
                        <td class="small">
                            <span class="badge bg-secondary">${esc(r.source_location_code || '-')}</span>
                            <div class="text-muted">${esc(r.staged_by_username || '')}</div>
                        </td>
                        <td class="text-nowrap">
                            <div class="oms-row-actions">
                                <button type="button" class="btn btn-xs btn-success fw-bold text-nowrap" onclick="OpsHub.printStagedNormalUnit(${r.unit_id})" data-bs-toggle="tooltip" title="چاپ لیبل BIXOLON و ثبت آماده ارسال">
                                    <i class="bi bi-printer-fill"></i> چاپ لیبل
                                </button>
                                <button type="button" class="btn btn-xs btn-outline-danger fw-bold text-nowrap" onclick="OpsHub.undoPickUnit(${r.unit_id})" data-bs-toggle="tooltip" title="بازگشت به نیازمند کنارگذاری (Undo)">
                                    <i class="bi bi-arrow-counterclockwise"></i> بازگشت
                                </button>
                            </div>
                        </td>
                    </tr>
                `).join('');
        }

        const packed = q.packed_units || [];
        document.getElementById('s1PackedCountBadge').textContent = packed.length;
        document.getElementById('s1PackedTableBody').innerHTML = packed.length === 0
            ? '<tr><td colspan="4" class="text-center text-muted py-4">هنوز موردی چاپ و بسته‌بندی نشده است.</td></tr>'
            : packed.map((r) => `
                <tr>
                    <td>
                        <div class="d-flex align-items-center gap-2">
                            ${thumbTag(r.image_url, 32)}
                            <div>
                                <div class="fw-bold font-monospace">${esc(r.order_number)}</div>
                                <small>${esc(r.ordered_sku)}</small>
                                ${r.pickup_date ? `<span class="badge bg-light text-dark border ms-1">${esc(fmtShamsiDate(r.pickup_date))}</span>` : ''}
                            </div>
                        </div>
                    </td>
                    <td>
                        <span class="badge bg-dark font-monospace">${esc(r.label_serial || '-')}</span>
                        ${r.rts_shipment_id ? `<div class="small text-success fw-bold mt-1">محموله RTS #${r.rts_shipment_id} <button type="button" class="btn btn-link btn-sm p-0 text-danger small ms-1" onclick="event.stopPropagation(); OpsHub.detachRtsUnit(${r.rts_shipment_id}, ${r.unit_id})" title="خروج از محموله پیش‌نویس">خروج</button></div>` : ''}
                        ${r.dispatched_at ? `<div class="small text-primary">خروج ثبت شد</div>` : ''}
                    </td>
                    <td><span class="badge bg-secondary">${esc(r.source_location_code || '-')}</span></td>
                    <td class="text-nowrap">
                        <div class="oms-row-actions">
                            <div class="btn-group btn-group-sm oms-split-action">
                                <button type="button" class="btn btn-outline-primary text-nowrap" onclick="OpsHub.reprintNormalLabel(${r.unit_id})" data-bs-toggle="tooltip" title="چاپ مجدد لیبل BIXOLON با همان سریال صادرشده اسنپ">
                                    <i class="bi bi-printer-fill"></i> چاپ
                                </button>
                                <button type="button" class="btn btn-outline-primary dropdown-toggle dropdown-toggle-split" data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' aria-expanded="false" title="گزینه‌های بیشتر چاپ">
                                    <span class="visually-hidden">گزینه‌های چاپ</span>
                                </button>
                                <ul class="dropdown-menu dropdown-menu-end shadow-sm">
                                    <li>
                                        <a class="dropdown-item small fw-bold" href="#" onclick="event.preventDefault(); OpsHub.reprintNormalLabel(${r.unit_id})">
                                            <i class="bi bi-printer me-1 text-primary"></i> چاپ مجدد BIXOLON (صف محلی)
                                        </a>
                                    </li>
                                    <li>
                                        <a class="dropdown-item small fw-bold" href="#" onclick="event.preventDefault(); OpsHub.printPackedWebLabel(${r.unit_id})">
                                            <i class="bi bi-window-dock me-1 text-info"></i> چاپ وب از مرورگر
                                        </a>
                                    </li>
                                </ul>
                            </div>
                        </div>
                    </td>
                </tr>
            `).join('');
        initTooltips(document.getElementById('stationNormal'));
    }

    function selectNormalUnit(unitId) {
        state.selectedExpectedUnitId = state.selectedExpectedUnitId === unitId ? null : unitId;
        const unit = (state.normalQueue?.expected_units || []).find((u) => u.unit_id === state.selectedExpectedUnitId);
        const stockStrip = document.getElementById('s1SelectedSkuStocks');
        if (stockStrip) {
            const selWh = document.getElementById('s1SourceWarehouseSelect')?.value || null;
            stockStrip.innerHTML = unit && Array.isArray(unit.warehouse_stocks)
                ? renderWarehouseStockBadges(unit.warehouse_stocks, selWh)
                : '';
        }
        renderNormalQueue();
        focusActiveInput();
    }

    async function stageNormalUnit(unitId) {
        const vendorId = parseInt(document.getElementById('s1VendorSelect').value, 10);
        const srcLocVal = document.getElementById('s1SourceWarehouseSelect')?.value || '';
        try {
            await apiCall('normal_ops.php?action=stage_item', 'POST', {
                vendor_id: vendorId,
                unit_id: unitId,
                source_location_id: srcLocVal ? parseInt(srcLocVal, 10) : null,
                actor_id: currentUserId,
                actor_username: currentUsername,
            });
            flashGreenSuccess();
            showToast('کالا کنار گذاشته شد و موجودی رزرو/کسر گردید (در انتظار بارکد اسنپ).');
            await refreshHubSummary();
            await loadNormalQueue();
        } catch (err) {
            playBuzzer();
            showToast(err.message, 'danger');
        }
    }

    function findNormalQueueUnit(unitId) {
        const q = state.normalQueue || {};
        const pools = [
            ...(q.staged_units || []),
            ...(q.packed_units || []),
            ...(q.expected_units || []),
            ...(q.commitment_due || []),
            ...(q.consignment_due || []),
        ];
        return pools.find((x) => Number(x.unit_id || x.id) === Number(unitId)) || null;
    }

    async function printStagedNormalUnit(unitId) {
        const cachedUnit = findNormalQueueUnit(unitId);
        try {
            const res = await apiCall('normal_ops.php?action=print_staged', 'POST', {
                unit_id: unitId,
                actor_id: currentUserId,
                actor_username: currentUsername,
            });
            flashGreenSuccess();
            showToast(`لیبل BIXOLON ارسال شد (سریال: ${res.snapp_label_serial})`);
            if (isSandboxMode && res.unit) {
                const skuVal = res.unit.shipped_sku || res.unit.ordered_sku || cachedUnit?.ordered_sku || '';
                const realTitle = res.unit.full_name || res.unit.product_name || cachedUnit?.full_name || cachedUnit?.model_name || '';
                const realSize = res.unit.size || cachedUnit?.size || '';
                showSandboxBixolonPreview({
                    barcode: res.snapp_label_serial,
                    product_name: realTitle || skuVal,
                    sku: skuVal,
                    size: realSize,
                    panel_label: res.unit.vendor_label || (Number(res.unit.vendor_id) === 2 ? 'نصر' : 'ویانزا'),
                    order_number: res.unit.order_number || cachedUnit?.order_number || '-',
                });
            }
            await refreshHubSummary();
            await loadNormalQueue();
        } catch (err) {
            playBuzzer();
            showToast(err.message, 'danger');
        }
    }

    async function handleNormalScan(barcode, allowNoBarcode = false) {
        barcode = allowNoBarcode ? '' : normalizeScannedBarcode(barcode);
        const vendorId = parseInt(document.getElementById('s1VendorSelect').value, 10);
        const mode = document.getElementById('s1ScanMode').value;
        const srcLocVal = document.getElementById('s1SourceWarehouseSelect')?.value || '';
        const statusText = document.getElementById('s1PrintStatusText');
        const actionRow = document.getElementById('s1PrintActionRow');

        statusText.innerHTML = '<span class="spinner-border spinner-border-sm text-primary"></span> در حال قفل موقت و تخصیص سریال اسنپ...';
        actionRow.classList.add('d-none');

        try {
            const lockRes = await apiCall('normal_ops.php?action=scan_lock', 'POST', {
                vendor_id: vendorId,
                barcode,
                allow_no_barcode: allowNoBarcode,
                mode,
                source_location_id: srcLocVal ? parseInt(srcLocVal, 10) : null,
                expected_unit_id: state.selectedExpectedUnitId,
                actor_id: currentUserId,
                actor_username: currentUsername,
            });
            state.activePrintLock = lockRes;
            state.selectedExpectedUnitId = null;

            const autoConfirm = document.getElementById('s1AutoConfirmLocalSpooler').checked;
            statusText.innerHTML = `سریال <strong class="font-monospace">${esc(lockRes.snapp_label_serial)}</strong> به صف BIXOLON ارسال شد (انبار: ${esc(lockRes.source_location?.code)}). در انتظار تایید چاپ...`;

            if (autoConfirm || isSandboxMode) {
                if (isSandboxMode && lockRes.label_payload) {
                    showSandboxBixolonPreview(lockRes.label_payload);
                }
                await confirmNormalPrintLock(lockRes.print_token);
            } else {
                startSpoolerPolling(lockRes.print_token);
            }
        } catch (err) {
            if (err.errorCode === 'SUBSTITUTION_FORBIDDEN_IN_NORMAL') {
                showHardRedBlock('جایگزینی سایز در ارسال Normal اکیداً ممنوع است!', err.message);
            } else {
                playBuzzer();
                statusText.innerHTML = `<span class="text-danger fw-bold">${esc(err.message)}</span>`;
            }
        }
    }

    function startSpoolerPolling(printToken) {
        clearInterval(state.printPollTimer);
        const actionRow = document.getElementById('s1PrintActionRow');
        actionRow.classList.remove('d-none');
        actionRow.innerHTML = `
            <button type="button" class="btn btn-sm btn-success fw-bold" onclick="OpsHub.confirmNormalPrintLock('${esc(printToken)}')">
                تایید چاپ BIXOLON (ثبت کسر موجودی)
            </button>
            <button type="button" class="btn btn-sm btn-outline-danger fw-bold" onclick="OpsHub.failAndRollbackPrint('${esc(printToken)}', 'خطای کاغذ یا قطع ارتباط پرینتر BIXOLON')">
                شبیه‌سازی/اعلام خطای پرینتر
            </button>
        `;

        let ticks = 0;
        state.printPollTimer = setInterval(async () => {
            ticks++;
            try {
                const st = await apiCall(`normal_ops.php?action=print_status&print_token=${encodeURIComponent(printToken)}`);
                if (st.queue_status === 'PRINTED') {
                    clearInterval(state.printPollTimer);
                    await confirmNormalPrintLock(printToken);
                } else if (st.queue_status === 'FAILED') {
                    clearInterval(state.printPollTimer);
                    await failAndRollbackPrint(printToken, st.queue_error || 'خطای اسپولر BIXOLON');
                } else if (ticks >= 15) {
                    clearInterval(state.printPollTimer);
                    await failAndRollbackPrint(printToken, 'عدم پاسخ پرینتر BIXOLON در زمان مجاز (Rollback خودکار)');
                }
            } catch (e) {
                clearInterval(state.printPollTimer);
            }
        }, 1200);
    }

    async function confirmNormalPrintLock(printToken) {
        clearInterval(state.printPollTimer);
        try {
            const res = await apiCall('normal_ops.php?action=confirm_print', 'POST', {
                print_token: printToken,
                actor_id: currentUserId,
            });
            state.activePrintLock = null;
            document.getElementById('s1PrintActionRow').classList.add('d-none');
            document.getElementById('s1PrintStatusText').innerHTML =
                `<span class="text-success fw-bold"><i class="bi bi-check-circle-fill"></i> چاپ تایید و موجودی کسر شد (سریال: ${esc(res.unit?.label_serial)})</span>`;
            flashGreenSuccess();
            await refreshHubSummary();
            await loadNormalQueue();
            focusActiveInput();
        } catch (err) {
            playBuzzer();
            document.getElementById('s1PrintStatusText').innerHTML = `<span class="text-danger fw-bold">${esc(err.message)}</span>`;
        }
    }

    async function failAndRollbackPrint(printToken, reason) {
        clearInterval(state.printPollTimer);
        try {
            const lastLock = state.activePrintLock;
            await apiCall('normal_ops.php?action=rollback_print', 'POST', { print_token: printToken, reason });
            playBuzzer();
            document.getElementById('s1PrintStatusText').innerHTML =
                `<span class="text-danger fw-bold"><i class="bi bi-exclamation-octagon-fill"></i> چاپ ناموفق (${esc(reason)}) — قفل آزاد شد و هیچ موجودی کسر نگردید!</span>`;
            const actionRow = document.getElementById('s1PrintActionRow');
            actionRow.classList.remove('d-none');
            actionRow.innerHTML = lastLock ? `
                <button type="button" class="btn btn-warning btn-lg fw-bold w-100" onclick="OpsHub.retryLastNormalScan('${esc(lastLock.scanned_sku)}', ${lastLock.unit_id})">
                    <i class="bi bi-arrow-clockwise"></i> تلاش مجدد چاپ — بدون کسر موجودی
                </button>
            ` : '';
        } catch (err) {
            showToast(err.message, 'danger');
        }
    }

    async function retryLastNormalScan(sku, expectedUnitId) {
        state.selectedExpectedUnitId = expectedUnitId || null;
        await handleNormalScan(sku);
    }

    async function reprintNormalLabel(unitId) {
        const cachedUnit = findNormalQueueUnit(unitId);
        try {
            const res = await apiCall('normal_ops.php?action=reprint_label', 'POST', {
                unit_id: unitId,
                same_serial: true,
                actor_id: currentUserId,
            });
            playDing();
            showToast(`چاپ مجدد لیبل ثبت شد (سریال: ${res.reprinted_serial})`);
            if (isSandboxMode && res.unit) {
                const skuVal = res.unit.shipped_sku || res.unit.ordered_sku || cachedUnit?.ordered_sku || '';
                const realTitle = res.unit.full_name || res.unit.product_name || cachedUnit?.full_name || cachedUnit?.model_name || '';
                const realSize = res.unit.size || cachedUnit?.size || '';
                showSandboxBixolonPreview({
                    barcode: res.reprinted_serial,
                    product_name: realTitle || skuVal,
                    sku: skuVal,
                    size: realSize,
                    panel_label: res.unit.vendor_label || (Number(res.unit.vendor_id) === 2 ? 'نصر' : 'ویانزا'),
                    order_number: res.unit.order_number || cachedUnit?.order_number || '-',
                });
            }
            await loadNormalQueue();
        } catch (err) {
            playBuzzer();
            showToast(err.message, 'danger');
        }
    }

    function printPackedWebLabel(unitId) {
        const packed = state.normalQueue?.packed_units || [];
        const r = packed.find((x) => Number(x.unit_id) === Number(unitId));
        if (!r) return;
        openSnappLabelWebPrint([{
            snapp_barcode: r.label_serial,
            sku: r.shipped_sku || r.ordered_sku,
            title: r.full_name || r.ordered_sku,
            size: r.size || '',
            order_code: r.order_number || '',
            panel_name: r.vendor_id === 2 ? 'نصر' : 'ویانزا',
        }]);
    }

    function isoLocalDate(offsetDays = 0) {
        const d = new Date(Date.now() + offsetDays * 86400000);
        const yyyy = d.getFullYear();
        const mm = String(d.getMonth() + 1).padStart(2, '0');
        const dd = String(d.getDate()).padStart(2, '0');
        return `${yyyy}-${mm}-${dd}`;
    }

    function getSelectedRtsPickupDate() {
        const isTomorrow = document.getElementById('s1RtsDateTomorrow')?.checked;
        return isoLocalDate(isTomorrow ? 1 : 0);
    }

    function getSelectedRtsUnitIds() {
        return Array.from(document.querySelectorAll('.s1-rts-unit-chk:checked')).map((el) => parseInt(el.value, 10)).filter((n) => n > 0);
    }

    function updateRtsSelectionUi() {
        const allChks = Array.from(document.querySelectorAll('.s1-rts-unit-chk'));
        const checkedChks = allChks.filter((c) => c.checked);
        const selAll = document.getElementById('s1RtsSelectAll');
        if (selAll) selAll.checked = allChks.length > 0 && checkedChks.length === allChks.length;
        const confirmBtn = document.getElementById('s1BtnConfirmRtsCreate');
        if (confirmBtn) confirmBtn.disabled = checkedChks.length === 0;
        const warnEl = document.getElementById('s1RtsPartialWarning');
        const totalPendingForPanel = (state.normalQueue?.commitment_due || []).length + (state.normalQueue?.staged_units || []).length;
        if (warnEl) {
            if (checkedChks.length < allChks.length || totalPendingForPanel > 0) {
                warnEl.classList.remove('d-none');
                warnEl.innerHTML = `<i class="bi bi-exclamation-triangle-fill me-1"></i><strong>محموله‌سازی جزئی:</strong> ${checkedChks.length} از ${allChks.length} کالای آماده‌شده انتخاب شده` +
                    (totalPendingForPanel > 0 ? ` (و ${totalPendingForPanel} قلم دیگر از این پنل هنوز آماده نیست).` : '.') +
                    ` محموله محلی فقط برای اقلام انتخاب‌شده ساخته می‌شود.`;
            } else {
                warnEl.classList.add('d-none');
            }
        }
    }

    function renderRtsDatePreview() {
        const pickedDate = getSelectedRtsPickupDate();
        const packed = state.normalQueue?.packed_units || [];
        const unassigned = packed.filter((u) => !u.rts_shipment_id && u.label_status === 'ACTIVE');
        const dateMatched = unassigned.filter((u) => !u.pickup_date || u.pickup_date === pickedDate);
        const targetUnits = dateMatched.length > 0 ? dateMatched : unassigned;

        const sumEl = document.getElementById('s1RtsPreviewSummary');
        const tbody = document.getElementById('s1RtsPreviewUnitsBody');
        const curVendorId = Number(document.getElementById('s1VendorSelect')?.value || 0);
        const curVendor = state.vendors.find((v) => Number(v.id) === curVendorId);
        if (sumEl) {
            sumEl.textContent = `پنل: ${curVendor ? `${curVendor.label} (${curVendor.vendor_code})` : curVendorId} — تعداد ${targetUnits.length} قلم بسته‌بندی‌شده برای تاریخ تحویل ${fmtShamsiDate(pickedDate)} آماده انتخاب جهت ثبت محموله است.`;
        }
        if (tbody) {
            tbody.innerHTML = targetUnits.length === 0
                ? '<tr><td colspan="5" class="text-center text-muted py-3">کالای لیبل‌خورده‌ای بدون محموله یافت نشد.</td></tr>'
                : targetUnits.map((u) => `
                    <tr>
                        <td><input type="checkbox" class="form-check-input s1-rts-unit-chk" value="${u.unit_id}" checked></td>
                        <td><span class="fw-bold font-monospace">${esc(u.order_number)}</span><div class="small text-muted">${esc(u.ordered_sku)}</div></td>
                        <td class="small">${esc(u.full_name || u.ordered_sku)} (سایز ${esc(u.size || '-')})</td>
                        <td><span class="badge bg-dark font-monospace">${esc(u.label_serial || '-')}</span></td>
                        <td><span class="badge bg-light text-dark border">${esc(fmtShamsiDate(u.pickup_date || pickedDate))}</span></td>
                    </tr>
                `).join('');
            tbody.querySelectorAll('.s1-rts-unit-chk').forEach((chk) => chk.addEventListener('change', updateRtsSelectionUi));
        }
        const selAll = document.getElementById('s1RtsSelectAll');
        if (selAll) {
            selAll.checked = targetUnits.length > 0;
            selAll.onchange = () => {
                document.querySelectorAll('.s1-rts-unit-chk').forEach((c) => { c.checked = selAll.checked; });
                updateRtsSelectionUi();
            };
        }
        updateRtsSelectionUi();
        return targetUnits;
    }

    function openRtsCreateModal() {
        const todayStr = isoLocalDate(0);
        const tomorrowStr = isoLocalDate(1);
        document.getElementById('s1RtsTodayLabel').textContent = fmtShamsiDate(todayStr);
        document.getElementById('s1RtsTomorrowLabel').textContent = fmtShamsiDate(tomorrowStr);
        document.getElementById('s1RtsDateToday').checked = true;
        const apiChk = document.getElementById('s1RtsSubmitSnappApi');
        if (apiChk) apiChk.checked = false;
        renderRtsDatePreview();
        bootstrap.Modal.getOrCreateInstance(document.getElementById('s1RtsCreateModal')).show();
    }

    async function confirmRtsCreate() {
        const vendorId = parseInt(document.getElementById('s1VendorSelect').value, 10);
        const vendorObj = state.vendors.find((v) => Number(v.id) === vendorId);
        const pickupDate = getSelectedRtsPickupDate();
        const vehicleType = document.getElementById('s1RtsVehicleType').value || 'motorcycle';
        const selectedUnitIds = getSelectedRtsUnitIds();
        if (selectedUnitIds.length === 0) {
            showToast('لطفاً حداقل یک کالا را برای ساخت محموله انتخاب کنید.', 'warning');
            return;
        }
        const callSnappRts = Boolean(document.getElementById('s1RtsSubmitSnappApi')?.checked);
        const totalPendingForPanel = (state.normalQueue?.commitment_due || []).length + (state.normalQueue?.staged_units || []).length;
        const totalUnassigned = (state.normalQueue?.packed_units || []).filter((u) => !u.rts_shipment_id && u.label_status === 'ACTIVE').length;
        if (callSnappRts && (selectedUnitIds.length < totalUnassigned || totalPendingForPanel > 0)) {
            if (!confirm(`توجه: درخواست RTS اسنپ برای کل تعهدات امروز پنل «${vendorObj?.label || vendorId}» ثبت می‌شود و برخی اقلام این پنل هنوز در این محموله نیستند.\nآیا ادامه می‌دهید؟`)) {
                return;
            }
        }

        const btn = document.getElementById('s1BtnConfirmRtsCreate');
        btn.disabled = true;
        try {
            let snappResp = { mode: isSandboxMode ? 'SANDBOX_MOCK' : 'LOCAL_OMS', pickup_date: pickupDate, vehicle_type: vehicleType, vendor_code: vendorObj?.vendor_code || '' };
            if (!isSandboxMode && callSnappRts && vendorObj?.vendor_code) {
                try {
                    const fd = new URLSearchParams();
                    fd.set('action', 'request_normal_rts');
                    fd.set('panel_id', vendorObj.vendor_code);
                    fd.set('pickup_time', pickupDate);
                    fd.set('vehicle_type', vehicleType);
                    const snappRes = await fetch('snapp_action.php', { method: 'POST', body: fd });
                    const snappJson = await snappRes.json().catch(() => null);
                    if (snappJson && snappJson.success) {
                        snappResp = { ...snappResp, snapp_rts_submitted: true, response: snappJson };
                    } else if (Number(snappJson?.status_code) === 422) {
                        snappResp = { ...snappResp, snapp_rts_already_exists: true, status_code: 422, message: snappJson?.message || 'درخواست RTS قبلاً برای این تاریخ ثبت شده است' };
                        showToast('توجه: درخواست RTS در اسنپ قبلاً ثبت شده (422)؛ ساخت محموله محلی ادامه می‌یابد.', 'warning');
                    } else {
                        snappResp = { ...snappResp, snapp_rts_error: snappJson?.message || 'خطا در ارتباط با اسنپ' };
                        showToast('هشدار RTS اسنپ: ' + (snappJson?.message || 'ناموفق') + ' — محموله محلی ثبت می‌شود.', 'warning');
                    }
                } catch (e) {
                    snappResp = { ...snappResp, snapp_rts_error: e.message };
                }
            }

            const res = await apiCall('normal_ops.php?action=create_rts_shipment', 'POST', {
                vendor_id: vendorId,
                pickup_date: pickupDate,
                vehicle_type: vehicleType,
                unit_ids: selectedUnitIds,
                snapp_response: snappResp,
                actor_id: currentUserId,
                actor_username: currentUsername,
            });
            bootstrap.Modal.getOrCreateInstance(document.getElementById('s1RtsCreateModal')).hide();
            flashGreenSuccess();
            showToast(`محموله ${res.shipment?.shipment_code || ''} با ${res.assigned_count} قلم ثبت شد. اکنون وارد مرحله «اسکن خروج» شوید.`);
            await refreshHubSummary();
            await loadNormalQueue();
        } catch (err) {
            playBuzzer();
            showToast(err.message, 'danger');
        } finally {
            btn.disabled = false;
        }
    }

    async function detachRtsUnit(shipmentId, unitId) {
        if (!confirm(`کالای واحد U-${unitId} از محموله پیش‌نویس #${shipmentId} خارج شود؟`)) return;
        try {
            await apiCall('normal_ops.php?action=detach_rts_unit', 'POST', {
                rts_shipment_id: shipmentId,
                unit_id: unitId,
                actor_id: currentUserId,
                actor_username: currentUsername,
            });
            showToast('کالا از محموله خارج شد و برای محموله‌سازی جزئی آماده است.');
            await refreshHubSummary();
            await loadNormalQueue();
            if (document.getElementById('s1GateScanModal')?.classList.contains('show')) {
                renderGateShipmentDetails();
            }
        } catch (err) {
            playBuzzer();
            showToast(err.message, 'danger');
        }
    }

    async function cancelDraftRtsShipment(shipmentId) {
        if (!confirm(`محموله پیش‌نویس #${shipmentId} بازنشانی/لغو شود؟ اقلام تحویل‌نشده آزاد می‌شوند.`)) return;
        try {
            const res = await apiCall('normal_ops.php?action=cancel_rts_shipment', 'POST', {
                rts_shipment_id: shipmentId,
                actor_id: currentUserId,
                actor_username: currentUsername,
            });
            showToast(`محموله به‌روزرسانی شد (${res.detached_count} قلم آزاد شد).`);
            await refreshHubSummary();
            await loadNormalQueue();
        } catch (err) {
            playBuzzer();
            showToast(err.message, 'danger');
        }
    }

    async function undoPickUnit(unitId) {
        const reason = prompt('دلیل بازگشت این کالا به مرحله «نیازمند کنارگذاری»:', 'کنارگذاری اشتباهی');
        if (reason === null) return;
        if (!confirm('آیا از بازگشت این کالا به مرحله قبل (و برگشت موجودی + انبار کنارگذاری) مطمئن هستید؟')) return;
        try {
            await apiCall('normal_ops.php?action=undo_pick', 'POST', {
                unit_id: unitId,
                reason: reason || 'کنارگذاری اشتباهی',
                actor_id: currentUserId,
                actor_username: currentUsername,
            });
            showToast('کالا با موفقیت به لیست «نیازمند کنارگذاری» بازگردانده شد.');
            await refreshHubSummary();
            await loadNormalQueue();
        } catch (err) {
            playBuzzer();
            showToast(err.message, 'danger');
        }
    }

    function openGateScanModal(preselectShipmentId = null) {
        const shipments = state.normalQueue?.active_rts_shipments || [];
        if (shipments.length === 0) {
            showToast('هیچ محموله آماده اسکن خروج (RTS) ثبت نشده است. ابتدا مرحله ۱ «ساخت محموله» را انجام دهید.', 'warning');
            return;
        }
        const sel = document.getElementById('s1GateShipmentSelect');
        sel.innerHTML = shipments.map((sh) => `
            <option value="${sh.id}">
                ${esc(sh.shipment_code)} — تاریخ: ${esc(fmtShamsiDate(sh.pickup_date))} (${sh.scanned_count}/${sh.unit_count})
            </option>
        `).join('');
        if (preselectShipmentId) {
            sel.value = String(preselectShipmentId);
        } else if (state.activeGateShipmentId && shipments.some((s) => Number(s.id) === Number(state.activeGateShipmentId))) {
            sel.value = String(state.activeGateShipmentId);
        }
        state.activeGateShipmentId = parseInt(sel.value, 10);
        document.getElementById('s1GateAlertBox').classList.add('d-none');
        document.getElementById('s1GateManualPanel').classList.add('d-none');
        renderGateShipmentDetails();
        bootstrap.Modal.getOrCreateInstance(document.getElementById('s1GateScanModal')).show();
        setTimeout(() => document.getElementById('s1GateScanInput')?.focus(), 200);
    }

    function renderGateShipmentDetails() {
        const shipments = state.normalQueue?.active_rts_shipments || [];
        const selId = parseInt(document.getElementById('s1GateShipmentSelect').value, 10);
        state.activeGateShipmentId = selId;
        const sh = shipments.find((s) => Number(s.id) === selId);
        if (!sh) return;

        const units = sh.units || [];
        const scannedCount = units.filter((u) => Boolean(u.dispatched_at)).length;
        const totalCount = units.length;
        const pct = totalCount > 0 ? Math.round((scannedCount / totalCount) * 100) : 0;

        document.getElementById('s1GateProgressText').textContent = `${scannedCount} / ${totalCount}`;
        const bar = document.getElementById('s1GateProgressBar');
        bar.style.width = `${pct}%`;
        bar.textContent = `${scannedCount} / ${totalCount}`;

        document.getElementById('s1GateShipmentMeta').innerHTML = `
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                <div>
                    <div>کد: <strong class="font-monospace">${esc(sh.shipment_code)}</strong></div>
                    <div>خودرو: <strong>${sh.vehicle_type === 'pickup_truck' ? 'وانت' : 'موتور'}</strong> | تاریخ: <strong>${esc(fmtShamsiDate(sh.pickup_date))}</strong></div>
                </div>
                <button type="button" class="btn btn-xs btn-outline-danger fw-bold" onclick="OpsHub.cancelDraftRtsShipment(${sh.id})">
                    <i class="bi bi-x-circle"></i> آزادسازی اقلام تحویل‌نشده محموله
                </button>
            </div>
        `;

        const tbody = document.getElementById('s1GateUnitsBody');
        tbody.innerHTML = units.map((u) => {
            const done = Boolean(u.dispatched_at);
            return `
                <tr class="${done ? 'table-success' : ''}">
                    <td>
                        ${done
                            ? '<span class="badge bg-success"><i class="bi bi-check-circle-fill"></i> تحویل راننده</span>'
                            : '<span class="badge bg-warning text-dark">در انتظار اسکن کارتن</span>'}
                    </td>
                    <td class="font-monospace fw-bold">${esc(u.label_serial || '-')}</td>
                    <td><div class="fw-bold font-monospace">#${esc(u.order_number)}</div><small class="text-muted">${esc(u.ordered_sku)}</small></td>
                    <td class="small">${esc(u.full_name || u.ordered_sku)} (سایز ${esc(u.size || '-')})</td>
                    <td class="small">
                        ${done ? `<div>${esc(fmtShamsiDateTime(u.dispatched_at))}</div><small class="text-muted">${esc(u.gate_scan_username || '')}</small>` : '-'}
                        ${u.gate_scan_manual_reason ? `<div class="text-warning-emphasis small">${esc(u.gate_scan_manual_reason)}</div>` : ''}
                    </td>
                    <td>
                        ${!done ? `
                            <div class="d-inline-flex gap-1">
                                <button type="button" class="btn btn-xs btn-outline-warning text-dark fw-bold" onclick="OpsHub.openGateManualConfirm(${u.unit_id}, '${esc(u.label_serial || '')}', '${esc(u.order_number || '')}')">
                                    تایید دستی (مخدوش)
                                </button>
                                <button type="button" class="btn btn-xs btn-outline-danger fw-bold" onclick="OpsHub.detachRtsUnit(${sh.id}, ${u.unit_id})">
                                    خروج از محموله
                                </button>
                            </div>
                        ` : '<span class="text-success small fw-bold">ثبت شد</span>'}
                    </td>
                </tr>
            `;
        }).join('');
    }

    function showGateAlert(msg, variant = 'danger') {
        const box = document.getElementById('s1GateAlertBox');
        if (!box) return;
        box.className = `alert mt-2 fw-bold alert-${variant}`;
        box.textContent = msg;
        box.classList.remove('d-none');
    }

    async function handleGateScanInput(barcode) {
        const cleaned = normalizeScannedBarcode(barcode);
        if (!cleaned || !state.activeGateShipmentId) return;
        try {
            const res = await apiCall('normal_ops.php?action=gate_scan', 'POST', {
                rts_shipment_id: state.activeGateShipmentId,
                barcode: cleaned,
                actor_id: currentUserId,
                actor_username: currentUsername,
            });
            flashGreenSuccess();
            showGateAlert(`تایید شد (${res.scanned_count}/${res.total_count}) — ${res.completed ? 'تمام اقلام این محموله تحویل راننده داده شد!' : 'اسکن با موفقیت ثبت شد.'}`, 'success');
            await refreshHubSummary();
            await loadNormalQueue();
            renderGateShipmentDetails();
        } catch (err) {
            playBuzzer();
            showGateAlert(`خطا و توقف خروج: ${err.message}`, 'danger');
        }
    }

    function openGateManualConfirm(unitId, serial, orderNum) {
        document.getElementById('s1GateManualUnitId').value = String(unitId);
        document.getElementById('s1GateManualTargetText').textContent = `تایید اضطراری خروج بدون اسکن بارکد برای سفارش #${orderNum} (سریال: ${serial})`;
        document.getElementById('s1GateManualPanel').classList.remove('d-none');
        document.getElementById('s1GateManualReason').focus();
    }

    async function confirmGateScanManual() {
        const unitId = parseInt(document.getElementById('s1GateManualUnitId').value, 10);
        const reason = document.getElementById('s1GateManualReason').value.trim();
        if (!reason) {
            showToast('لطفاً علت تایید دستی خروج را بنویسید.', 'warning');
            return;
        }
        try {
            const res = await apiCall('normal_ops.php?action=gate_scan', 'POST', {
                rts_shipment_id: state.activeGateShipmentId,
                manual_confirm: true,
                unit_id: unitId,
                manual_reason: reason,
                actor_id: currentUserId,
                actor_username: currentUsername,
            });
            document.getElementById('s1GateManualPanel').classList.add('d-none');
            flashGreenSuccess();
            showGateAlert(`خروج دستی ثبت شد (${res.scanned_count}/${res.total_count}) توسط ${currentUsername || 'کاربر'}.`, 'success');
            await refreshHubSummary();
            await loadNormalQueue();
            renderGateShipmentDetails();
        } catch (err) {
            playBuzzer();
            showGateAlert(err.message, 'danger');
        }
    }

    // =========================================================================
    // STATION 2: EXPRESS / FBM / SBS + VERIFY-POP + RAPID SUBSTITUTION
    // =========================================================================

    function getOrderActionUnit(orderObj) {
        if (!orderObj) return null;
        const units = Array.isArray(orderObj.units) && orderObj.units.length > 0 ? orderObj.units : [orderObj];
        if (state.selectedExpressUnitId) {
            const found = units.find((u) => Number(u.unit_id || u.id) === Number(state.selectedExpressUnitId));
            if (found) return found;
        }
        return units.find((u) => u.state === 'RESERVED') || units[0];
    }

    async function loadExpressQueue() {
        const vendorId = document.getElementById('s2VendorFilter')?.value || '';
        try {
            const data = await apiCall(`express_ops.php?action=queue${vendorId ? `&vendor_id=${encodeURIComponent(vendorId)}` : ''}`);
            const newPendingLen = (data.pending || []).length;
            if (state.lastPendingExpressCount !== null && newPendingLen > state.lastPendingExpressCount) {
                playNewOrderPing();
            }
            state.lastPendingExpressCount = newPendingLen;
            state.expressQueue = data;

            document.getElementById('s2CntPending').textContent = (data.pending || []).length;
            document.getElementById('s2CntAwaiting').textContent = (data.awaiting_handover || []).length;
            document.getElementById('s2CntHistory').textContent = (data.history || []).length;

            const allList = [...(data.pending || []), ...(data.awaiting_handover || []), ...(data.history || [])];
            if (state.selectedExpressOrder) {
                const prevKey = state.selectedExpressOrder.order_number || String(state.selectedExpressOrder.unit_id);
                state.selectedExpressOrder = allList.find((x) =>
                    (x.order_number && x.order_number === prevKey) || x.unit_id === state.selectedExpressOrder.unit_id
                ) || null;
            }
            if (!state.selectedExpressOrder && (data.pending || []).length > 0 && state.expressSubtab === 'pending') {
                state.selectedExpressOrder = data.pending[0];
                state.selectedExpressUnitId = null;
            }
            const curUnit = getOrderActionUnit(state.selectedExpressOrder);
            state.selectedExpressUnitId = curUnit ? Number(curUnit.unit_id || curUnit.id) : null;
            renderExpressQueue();
            renderActiveExpressOrder();
        } catch (err) {
            showToast(err.message, 'danger');
        }
    }

    function setExpressSubtab(tab) {
        state.expressSubtab = tab;
        document.getElementById('s2SubtabPending').classList.toggle('active', tab === 'pending');
        document.getElementById('s2SubtabHandover').classList.toggle('active', tab === 'awaiting');
        document.getElementById('s2SubtabHistory').classList.toggle('active', tab === 'history');
        renderExpressQueue();
    }

    function renderExpressQueue() {
        const listEl = document.getElementById('s2QueueList');
        let rows = state.expressSubtab === 'pending'
            ? (state.expressQueue.pending || [])
            : (state.expressSubtab === 'awaiting' ? (state.expressQueue.awaiting_handover || []) : (state.expressQueue.history || []));

        const qFilter = normalizeDigits(state.expressQueueFilter || '').trim().toLowerCase();
        if (qFilter !== '') {
            rows = rows.filter((r) => {
                const cust = normalizeDigits(r.customer_name || '').toLowerCase();
                const ord = normalizeDigits(r.order_number || '').toLowerCase();
                const snappOrd = normalizeDigits(r.snapp_order_number || '').toLowerCase(); return cust.includes(qFilter) || ord.includes(qFilter) || snappOrd.includes(qFilter);
            });
        }

        if (rows.length === 0) {
            listEl.innerHTML = '<div class="p-4 text-center text-muted">سفارشی با این مشخصات در لیست نیست.</div>';
            return;
        }
        const toFa = window.OmsJalali ? OmsJalali.toFaDigits : (v) => String(v);
        listEl.innerHTML = rows.map((r) => {
            const isActive = state.selectedExpressOrder && (
                (r.order_number && state.selectedExpressOrder.order_number === r.order_number) ||
                state.selectedExpressOrder.unit_id === r.unit_id
            );
            const tot = Number(r.total_units || (r.units ? r.units.length : 1));
            const pck = Number(r.packed_units || (r.state === 'RESERVED' ? 0 : tot));
            const progressBadge = tot > 1
                ? `<span class="badge ${pck >= tot ? 'bg-success' : 'bg-warning text-dark'}">${toFa(tot)} قلم (${toFa(pck)}/${toFa(tot)} آماده)</span>`
                : `<span class="badge bg-secondary-subtle text-dark border">۱ قلم</span>`;
            const isCanceled = Boolean(r.is_canceled_by_snapp);
            const stBadge = isCanceled
                ? '<span class="badge bg-danger"><i class="bi bi-x-octagon-fill me-1"></i>لغوشده توسط اسنپ</span>'
                : (r.state === 'HANDOVER_PENDING_VERIFICATION'
                    ? '<span class="badge bg-warning text-dark">در انتظار تایید POP</span>'
                    : (r.state === 'WITH_COURIER' ? '<span class="badge bg-success">تحویل پیک</span>'
                        : (r.state === 'PICKED_AND_PACKED'
                            ? (r.requires_pop ? '<span class="badge bg-warning-subtle text-dark border border-warning">در سبد ارسال — منتظر POP</span>' : '<span class="badge bg-info text-dark">آماده تحویل به پست/پیک</span>')
                            : `<span class="badge bg-primary">${esc(r.channel_label || r.shipping_type)}</span>`)));
            const strikeCls = isCanceled ? 'cancel-strike' : '';
            return `
                <div class="list-group-item express-order-card-item ${isCanceled ? 'is-canceled-order' : ''} ${isActive ? 'active' : ''}" onclick="OpsHub.selectExpressOrder(${r.unit_id})">
                    <div class="d-flex align-items-center gap-2">
                        ${thumbTag(r.image_url, 42)}
                        <div class="flex-grow-1">
                            <div class="d-flex justify-content-between align-items-center gap-1">
                                <span class="fw-bold fs-6 ${strikeCls}">${esc(r.customer_name || 'مشتری بی‌نام')}</span>
                                ${stBadge}
                            </div>
                            <div class="d-flex flex-wrap align-items-center gap-1 mt-1 small">
                                <span class="font-monospace fw-bold ${strikeCls}">#${esc(r.order_number)}</span>
                                <span class="badge bg-dark-subtle text-dark">${esc(r.channel_label || r.shipping_type)}</span>
                                ${progressBadge}
                                ${r.delivery_time ? `<span class="badge bg-warning-subtle text-dark border" title="${esc(r.delivery_time)}"><i class="bi bi-clock"></i> ${esc(fmtDeliveryTimeFa(r.delivery_time, r.delivery_time_display))}</span>` : ''}
                                ${r.needs_snapp_confirm && !isCanceled ? '<span class="badge bg-warning text-dark">نیاز به تایید اسنپ</span>' : ''}
                            </div>
                            <div class="d-flex justify-content-between align-items-center mt-1 small text-muted">
                                <span class="${strikeCls}">${tot > 1 ? esc(r.model_name || r.full_name) + ` و ${toFa(tot - 1)} مورد` : `${esc(r.full_name || r.ordered_sku)} | سایز ${esc(r.size || '-')}`}</span>
                                ${state.expressSubtab === 'history' ? `
                                    <button type="button" class="btn btn-xs btn-outline-warning py-0 px-2" onclick="event.stopPropagation(); OpsHub.openMistakeModal(${r.unit_id})">
                                        اصلاح کالای ارسالی
                                    </button>
                                ` : ''}
                            </div>
                        </div>
                    </div>
                </div>
            `;
        }).join('');
    }

    function fmtDeliveryTimeFa(raw, display) {
        if (display && String(display).trim() !== '') return String(display).trim();
        const s = String(raw || '').trim();
        if (!s) return '';
        const toFa = (v) => String(v).replace(/\d/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[Number(d)]);
        const toEn = (v) => String(v).replace(/[۰-۹]/g, (d) => String('۰۱۲۳۴۵۶۷۸۹'.indexOf(d))).replace(/[٠-٩]/g, (d) => String('٠١٢٣٤٥٦٧٨٩'.indexOf(d)));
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
            const t = toEn(txt.trim());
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
            return toFa(`${rel}${wNames[p.dt.getDay()]} ${jd} ${mNames[jm]}`);
        };
        const parts = body.split(/\s+(?:تا|to|-)\s+/i);
        if (parts.length === 2) {
            const p1 = parseDt(parts[0]);
            const p2 = parseDt(parts[1]);
            if (p1 && p2) {
                if (p1.key === p2.key) {
                    return prefix + toFa(p1.hasTime && p2.hasTime ? `${fmtD(p1)} ساعت ${p1.timeStr} تا ${p2.timeStr}` : fmtD(p1));
                }
                const s1 = fmtD(p1) + (p1.hasTime ? ` ساعت ${p1.timeStr}` : '');
                const s2 = fmtD(p2) + (p2.hasTime ? ` ساعت ${p2.timeStr}` : '');
                return prefix + toFa(`${s1} تا ${s2}`);
            }
        }
        const single = parseDt(body);
        if (single) return prefix + toFa(single.hasTime ? `${fmtD(single)} ساعت ${single.timeStr}` : fmtD(single));
        return prefix + toFa(body);
    }

    function selectExpressOrder(unitId, subUnitId = null) {
        const all = [
            ...(state.expressQueue.pending || []),
            ...(state.expressQueue.awaiting_handover || []),
            ...(state.expressQueue.history || []),
        ];
        state.selectedExpressOrder = all.find((x) =>
            x.unit_id === unitId || (Array.isArray(x.units) && x.units.some((u) => Number(u.unit_id || u.id) === Number(unitId)))
        ) || null;
        if (subUnitId) {
            state.selectedExpressUnitId = Number(subUnitId);
        } else {
            const defUnit = getOrderActionUnit(state.selectedExpressOrder);
            state.selectedExpressUnitId = defUnit ? Number(defUnit.unit_id || defUnit.id) : null;
        }
        renderExpressQueue();
        renderActiveExpressOrder();
        focusActiveInput();
    }

    function renderActiveExpressOrder() {
        const o = state.selectedExpressOrder;
        const emptyEl = document.getElementById('s2EmptyState');
        const detEl = document.getElementById('s2DetailState');
        if (!o) {
            emptyEl.classList.remove('d-none');
            detEl.classList.add('d-none');
            return;
        }
        emptyEl.classList.add('d-none');
        detEl.classList.remove('d-none');

        const units = Array.isArray(o.units) && o.units.length > 0 ? o.units : [o];
        const u = getOrderActionUnit(o) || o;
        const activeUid = Number(u.unit_id || u.id);
        state.selectedExpressUnitId = activeUid;
        const toFa = window.OmsJalali ? OmsJalali.toFaDigits : (v) => String(v);

        const custHeading = document.getElementById('s2CustomerHeading');
        if (custHeading) {
            custHeading.textContent = o.customer_name || 'مشتری بی‌نام';
        }
        const ordBadgeEl = document.getElementById('s2OrderNumberBadge');
        ordBadgeEl.textContent = `#${o.order_number || activeUid}`;
        const isOrderCanceled = Boolean(o.is_canceled_by_snapp);
        ordBadgeEl.classList.toggle('s2-canceled-strike', isOrderCanceled);
        ordBadgeEl.classList.toggle('text-danger', isOrderCanceled);
        const cancelBanner = document.getElementById('s2CanceledAlertBanner');
        if (cancelBanner) {
            if (isOrderCanceled) {
                const stageMap = {
                    EXPRESS_POST_HANDOVER: 'اکسپرس پس از تحویل به پیک — نیاز به تماس فوری با مشتری',
                    NORMAL_POST_HANDOVER: 'عادی پس از تحویل — نزد انبار اسنپ',
                    PRE_HANDOVER: 'پیش از تحویل — تحویل مسدود شد',
                };
                const stText = stageMap[o.cancel_stage] || (o.cancel_stage || '');
                document.getElementById('s2CanceledAlertText').textContent =
                    `این سفارش توسط اسنپ لغو شده است${stText ? ' (' + stText + ')' : ''}`;
                cancelBanner.classList.remove('d-none');
            } else {
                cancelBanner.classList.add('d-none');
            }
        }
        const popInputEl = document.getElementById('s2PopInput');
        const popSubmitEl = document.getElementById('s2PopSubmitBtn');
        const blockPop = isOrderCanceled && o.cancel_stage === 'PRE_HANDOVER';
        if (popInputEl) popInputEl.disabled = blockPop;
        if (popSubmitEl) popSubmitEl.disabled = blockPop;
        document.getElementById('s2ShippingTypeBadge').textContent = o.channel_label || o.shipping_type || 'EXPRESS';
        document.getElementById('s2VendorBadge').textContent = o.vendor_label || o.vendor_code || (o.channel_label || '');
        document.getElementById('s2SourceLocBadge').textContent = `انبار: ${u.display_source_label || o.display_source_label || o.display_source_code || '-'}`;
        const delBadge = document.getElementById('s2DeliveryTimeBadge');
        if (delBadge) {
            if (o.delivery_time) {
                delBadge.innerHTML = `<i class="bi bi-clock"></i> ${esc(fmtDeliveryTimeFa(o.delivery_time, o.delivery_time_display))}`;
                delBadge.setAttribute('title', o.delivery_time);
                delBadge.classList.remove('d-none');
            } else {
                delBadge.classList.add('d-none');
            }
        }
        const approveBtn = document.getElementById('s2BtnApproveSnappExpress');
        if (approveBtn) {
            approveBtn.classList.toggle('d-none', !o.needs_snapp_confirm);
        }
        const actorBadge = document.getElementById('s2LastActorBadge');
        if (actorBadge) actorBadge.textContent = u.last_actor_username || o.last_actor_username || 'سیستم';
        const uIsSwapped = Boolean(u.shipped_sku && u.ordered_sku && u.shipped_sku !== u.ordered_sku);
        document.getElementById('s2ModelTitle').textContent = (uIsSwapped && u.shipped_name) ? u.shipped_name : (u.model_name || u.full_name || u.ordered_sku);
        document.getElementById('s2ColorName').textContent = u.color_name || '-';
        document.getElementById('s2OrderedSize').textContent = `سایز ${(uIsSwapped && u.shipped_size) ? u.shipped_size : (u.size || u.ordered_sku)}`;

        const subSummaryEl = document.getElementById('s2SubSummaryBadge');
        if (subSummaryEl) {
            if (uIsSwapped) {
                subSummaryEl.innerHTML = `<i class="bi bi-arrow-left-right me-1"></i> جایگزین شده: <code class="text-dark">${esc(u.ordered_sku)}</code> ← <strong class="font-monospace">${esc(u.shipped_sku)}</strong>${u.shipped_name ? ` (${esc(u.shipped_name)})` : ''}`;
                subSummaryEl.classList.remove('d-none');
            } else {
                subSummaryEl.classList.add('d-none');
            }
        }

        const s2StocksEl = document.getElementById('s2SelectedSkuStocks');
        if (s2StocksEl) {
            const selWh = document.getElementById('s2SourceWarehouseSelect')?.value || null;
            s2StocksEl.innerHTML = renderWarehouseStockBadges(u.warehouse_stocks || [], selWh);
        }

        // Render Multi-Item Interactive Unit Checklist
        const unitsPanel = document.getElementById('s2OrderUnitsPanel');
        const unitsListEl = document.getElementById('s2OrderUnitsChecklist');
        const progBadge = document.getElementById('s2OrderProgressBadge');
        const packedCount = units.filter((it) => it.state !== 'RESERVED').length;
        if (unitsPanel && unitsListEl && progBadge) {
            unitsPanel.classList.remove('d-none');
            progBadge.textContent = `${toFa(packedCount)} / ${toFa(units.length)} آماده`;
            progBadge.className = `badge ${packedCount === units.length ? 'bg-success' : 'bg-primary'}`;
            unitsListEl.innerHTML = units.map((it, idx) => {
                const uid = Number(it.unit_id || it.id);
                const isSel = uid === activeUid;
                const isPacked = it.state !== 'RESERVED';
                const isSwapped = Boolean(it.shipped_sku && it.ordered_sku && it.shipped_sku !== it.ordered_sku);
                const effTitle = (isSwapped && it.shipped_name) ? it.shipped_name : (it.model_name || it.full_name || it.ordered_sku);
                const effSize = (isSwapped && it.shipped_size) ? it.shipped_size : (it.size || '-');
                const effSku = it.shipped_sku || it.ordered_sku || '';
                const isPostHo = ['WITH_COURIER', 'IN_TRANSIT_TO_SNAPP', 'DELIVERED'].includes(it.state);
                const swapBtnLabel = isPostHo ? 'اصلاح کالا' : 'تعویض کالا';
                const swapBtnCls = isPostHo ? 'btn-outline-warning' : 'btn-outline-primary';
                const canSwapHere = ['RESERVED', 'PICKED_AND_PACKED', 'HANDOVER_PENDING_VERIFICATION', 'WITH_COURIER', 'IN_TRANSIT_TO_SNAPP', 'DELIVERED'].includes(it.state);
                return `
                    <div class="border rounded px-2 py-1 d-flex flex-wrap justify-content-between align-items-center gap-1 small ${isSel ? 'border-primary bg-primary-subtle' : 'bg-white'}" style="cursor:pointer;" onclick="OpsHub.selectExpressOrder(${o.unit_id}, ${uid})">
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <span class="badge ${isPacked ? 'bg-success' : 'bg-secondary'}">${toFa(idx + 1)} از ${toFa(units.length)}</span>
                            <span class="fw-bold">${esc(effTitle)}</span>
                            <span class="text-muted">سایز <strong>${esc(effSize)}</strong></span>
                            <code class="text-dark">U-${uid}</code>
                            ${isSwapped ? `<span class="badge bg-warning text-dark" title="سفارش اولیه: ${esc(it.ordered_sku)}"><i class="bi bi-arrow-left-right"></i> ${esc(effSku)}</span>` : ''}
                        </div>
                        <div class="d-flex align-items-center gap-1">
                            ${it.basket_checked_at ? '<span class="badge bg-info text-dark">اسکن خروج</span>' : ''}
                            <span class="badge ${isPacked ? 'bg-success-subtle text-success border border-success' : 'bg-warning-subtle text-dark border border-warning'}">${esc(stateLabelFa(it.state))}</span>
                            ${canSwapHere ? `<button type="button" class="btn btn-xs ${swapBtnCls} fw-bold py-0 px-2" onclick="event.stopPropagation(); OpsHub.openMistakeModal(${uid})"><i class="bi bi-arrow-left-right"></i> ${swapBtnLabel}</button>` : ''}
                        </div>
                    </div>
                `;
            }).join('');
        }

        // CRM & Biker display strip
        const crmName = document.getElementById('s2CrmName');
        const crmMob = document.getElementById('s2CrmMobileDisplay');
        const crmNb = document.getElementById('s2CrmNeighborhoodDisplay');
        const crmDel = document.getElementById('s2DeliveredAtDisplay');
        const crmBiker = document.getElementById('s2BikerDisplay');
        if (crmName) crmName.textContent = o.customer_name || '-';
        if (crmMob) crmMob.textContent = o.customer_mobile || 'ثبت‌نشده';
        if (crmNb) crmNb.textContent = o.customer_neighborhood || 'ثبت‌نشده';
        if (crmDel) {
            crmDel.textContent = o.delivery_time ? fmtDeliveryTimeFa(o.delivery_time, o.delivery_time_display) : fmtShamsiDateTime(o.delivered_at || o.handed_over_at);
            if (o.delivery_time) crmDel.setAttribute('title', o.delivery_time);
        }
        if (crmBiker) {
            crmBiker.textContent = o.biker_name
                ? `${o.biker_name}${o.biker_mobile ? ` (${o.biker_mobile})` : ''}`
                : 'در حال بررسی / نامشخص';
        }

        // Pre-fill POP CRM inputs
        const popPhoneEl = document.getElementById('s2CrmPhone');
        const popNbEl = document.getElementById('s2CrmNeighborhood');
        if (popPhoneEl) {
            popPhoneEl.value = o.customer_mobile || '';
            popPhoneEl.classList.remove('is-invalid', 'is-valid');
            document.getElementById('s2CrmPhoneErr')?.classList.add('d-none');
        }
        if (popNbEl) popNbEl.value = o.customer_neighborhood || '';

        // Fetch live Snapp biker + delivery_time details once per Snapp Express unit
        if ((o.is_snapp_express || (o.shipping_type === 'EXPRESS' && o.channel === 'SNAPP')) && (!o.biker_name || !o.delivery_time) && !state.snappFetchedUnitIds.has(o.unit_id)) {
            state.snappFetchedUnitIds.add(o.unit_id);
            apiCall(`express_ops.php?action=snapp_details&unit_id=${encodeURIComponent(o.unit_id)}`).then((det) => {
                if (!det) return;
                if (det.biker_name) o.biker_name = det.biker_name;
                if (det.biker_mobile) o.biker_mobile = det.biker_mobile;
                if (det.delivery_time) o.delivery_time = det.delivery_time;
                if (det.delivery_time_display) o.delivery_time_display = det.delivery_time_display;
                if (det.needs_snapp_confirm !== undefined) o.needs_snapp_confirm = Boolean(det.needs_snapp_confirm);
                if (det.customer_name && !o.customer_name) o.customer_name = det.customer_name;
                if (state.selectedExpressOrder && state.selectedExpressOrder.unit_id === o.unit_id) {
                    if (crmBiker && det.biker_name) {
                        crmBiker.textContent = `${det.biker_name}${det.biker_mobile ? ` (${det.biker_mobile})` : ''}`;
                    }
                    const delTxt = det.delivery_time ? fmtDeliveryTimeFa(det.delivery_time, det.delivery_time_display) : '';
                    if (crmDel && delTxt) {
                        crmDel.textContent = delTxt;
                        crmDel.setAttribute('title', det.delivery_time);
                    }
                    if (delBadge && delTxt) {
                        delBadge.innerHTML = `<i class="bi bi-clock"></i> ${esc(delTxt)}`;
                        delBadge.setAttribute('title', det.delivery_time);
                        delBadge.classList.remove('d-none');
                    }
                    if (approveBtn) approveBtn.classList.toggle('d-none', !o.needs_snapp_confirm);
                    if (crmName && det.customer_name) crmName.textContent = det.customer_name;
                    if (custHeading && det.customer_name) custHeading.textContent = det.customer_name;
                }
            }).catch(() => {});
        }

        const img = document.getElementById('s2OrderPhoto');
        const imgPh = document.getElementById('s2OrderPhotoPlaceholder');
        if (u.image_url) {
            img.src = u.image_url;
            img.classList.remove('d-none');
            imgPh.classList.add('d-none');
        } else {
            img.classList.add('d-none');
            imgPh.classList.remove('d-none');
        }

        const subBadge = document.getElementById('s2SubSummaryBadge');
        if (u.substitution_type && u.substitution_type !== 'NONE' && u.shipped_sku) {
            subBadge.textContent = `${u.size || u.ordered_sku} ← ارسال واقعی: ${u.shipped_size || u.shipped_sku} (${u.substitution_type})`;
            subBadge.classList.remove('d-none');
        } else {
            subBadge.classList.add('d-none');
        }

        const scanSec = document.getElementById('s2ScanSection');
        const popSec = document.getElementById('s2PopSection');
        const popLockNotice = document.getElementById('s2PopLockNotice');
        const popLockRem = document.getElementById('s2PopLockRemaining');
        const allPacked = units.every((it) => it.state !== 'RESERVED');
        const anyAwaitingPop = units.some((it) => it.state === 'PICKED_AND_PACKED' || it.state === 'HANDOVER_PENDING_VERIFICATION');

        if (u.state === 'RESERVED') {
            scanSec.classList.remove('d-none');
            popSec.classList.add('d-none');
            if (popLockNotice && !allPacked && units.length > 1) {
                popLockNotice.classList.remove('d-none');
                if (popLockRem) popLockRem.textContent = toFa(units.filter((it) => it.state === 'RESERVED').length);
            } else {
                popLockNotice?.classList.add('d-none');
            }
        } else if (allPacked && anyAwaitingPop) {
            scanSec.classList.add('d-none');
            popLockNotice?.classList.add('d-none');
            popSec.classList.remove('d-none');
            document.getElementById('s2PopInputWrap')?.classList.toggle('d-none', !o.requires_pop);
            document.getElementById('s2DirectHandoverWrap')?.classList.toggle('d-none', Boolean(o.requires_pop));
            const checkedCnt = units.filter((it) => Boolean(it.basket_checked_at)).length;
            const bProg = document.getElementById('s2BasketProgressBadge');
            const bBadges = document.getElementById('s2BasketUnitsBadges');
            if (bProg) bProg.textContent = `${toFa(checkedCnt)} / ${toFa(units.length)} تایید خروج`;
            if (bBadges) {
                bBadges.innerHTML = units.map((it, i) => {
                    const uid = Number(it.unit_id || it.id);
                    const chk = Boolean(it.basket_checked_at);
                    return `<span class="badge ${chk ? 'bg-success' : 'bg-light text-dark border'}">${chk ? '✓ ' : ''}${toFa(i + 1)}/${toFa(units.length)}: U-${uid} (${esc(it.size || '-')})</span>`;
                }).join('');
            }
        } else if (!allPacked) {
            // Selected unit is packed, but another unit in this order still needs packing
            scanSec.classList.add('d-none');
            popSec.classList.add('d-none');
            if (popLockNotice) {
                popLockNotice.classList.remove('d-none');
                if (popLockRem) popLockRem.textContent = toFa(units.filter((it) => it.state === 'RESERVED').length);
            }
        } else {
            scanSec.classList.add('d-none');
            popSec.classList.add('d-none');
            popLockNotice?.classList.add('d-none');
        }
    }

    async function handleExpressScan(barcode, substitutionType = 'NONE', supervisorOverride = false, supervisorPin = '', extraOpts = {}) {
        barcode = extraOpts.allow_no_barcode ? '' : normalizeScannedBarcode(barcode);
        const orderObj = state.selectedExpressOrder;
        const activeUnit = getOrderActionUnit(orderObj);
        if (!orderObj || !activeUnit) {
            showToast('ابتدا یک سفارش را از صف انتخاب کنید.', 'warning');
            return;
        }
        const targetUnitId = Number(activeUnit.unit_id || activeUnit.id);
        const srcLocVal = document.getElementById('s2SourceWarehouseSelect')?.value || '';
        try {
            const res = await apiCall('express_ops.php?action=scan', 'POST', {
                unit_id: targetUnitId,
                barcode,
                source_location_id: srcLocVal ? parseInt(srcLocVal, 10) : null,
                allow_no_barcode: Boolean(extraOpts.allow_no_barcode),
                free_substitution: Boolean(extraOpts.free_substitution),
                substitution_type: substitutionType,
                supervisor_override: supervisorOverride,
                supervisor_pin: supervisorPin,
                actor_id: currentUserId,
                actor_username: currentUsername,
            });
            dismissFlash();
            flashGreenSuccess();
            if (res.already_staged) {
                showToast(res.message || 'این قلم قبلاً اسکن شده و داخل سبد ارسال (STG-1) قرار دارد.', 'info');
            } else if (res.substituted) {
                showToast(`جایگزینی ثبت شد: ${res.ordered_size} ← ${res.shipped_size}`, 'warning');
            } else {
                showToast(`قلم اسکن و در انبار کنارگذاری قرار گرفت (${res.order_packed_units || 1}/${res.order_total_units || 1}).`);
            }
            if (!res.already_staged && res.order_all_packed && orderObj.order_number) {
                await printStation2InitialOrderBundle({ order_number: orderObj.order_number, unit_id: targetUnitId });
            }
            await refreshHubSummary();
            await loadExpressQueue();
            if (res.order_all_packed) {
                document.getElementById('s2BasketScanInput')?.focus();
            }
        } catch (err) {
            if (err.errorCode === 'SIZE_MISMATCH_SAME_MODEL') {
                showExpressSizeMismatchOverlay({
                    unit_id: targetUnitId,
                    barcode,
                    ordered_variant: err.context.ordered_variant,
                    scanned_variant: err.context.scanned_variant,
                });
            } else if (err.errorCode === 'MODEL_COLOR_MISMATCH') {
                playBuzzer();
                state.flashContext = { unit_id: targetUnitId, barcode };
                document.getElementById('supMismatchDesc').textContent = err.message;
                document.getElementById('supPinInput').value = '';
                bootstrap.Modal.getOrCreateInstance(document.getElementById('supervisorPinModal')).show();
            } else {
                playBuzzer();
                showHardRedBlock('خطا در اسکن جعبه', err.message);
            }
        }
    }

    async function handleBasketExitCheck(barcode = '', manualFallback = false) {
        const orderObj = state.selectedExpressOrder;
        if (!orderObj) return;
        try {
            const res = await apiCall('express_ops.php?action=basket_check', 'POST', {
                order_number: orderObj.order_number,
                unit_id: state.selectedExpressUnitId || orderObj.unit_id,
                barcode: normalizeDigits(barcode).trim(),
                manual_fallback: manualFallback,
                actor_id: currentUserId,
                actor_username: currentUsername,
            });
            flashGreenSuccess();
            showToast(manualFallback
                ? `تایید دستی خروج سبد ثبت شد (${res.checked_count}/${res.total_count})`
                : `برچسب سبد تایید شد (${res.checked_count}/${res.total_count})`);
            await loadExpressQueue();
            if (res.all_checked) {
                document.getElementById('s2PopInput')?.focus();
            }
        } catch (err) {
            playBuzzer();
            showToast(err.message, 'danger');
        }
    }

    async function submitExpressSubstitution(type) {
        if (!state.flashContext) return;
        const { barcode } = state.flashContext;
        await handleExpressScan(barcode, type);
    }

    async function handleVerifyPop() {
        if (!state.selectedExpressOrder) return;
        const o = state.selectedExpressOrder;
        const units = Array.isArray(o.units) && o.units.length > 0 ? o.units : [o];
        if (units.some((it) => it.state === 'RESERVED')) {
            playBuzzer();
            showToast('ابتدا تمام اقلام این سفارش چندقلمی را بسته‌بندی کنید.', 'warning');
            return;
        }
        const popInput = document.getElementById('s2PopInput');
        const popCode = normalizeDigits(popInput.value).trim();
        const simOk = document.getElementById('s2SimPopOk').checked;
        if (o.requires_pop !== false && !popCode && !simOk) {
            playBuzzer();
            popInput.focus();
            showToast('کد تحویل پیک (POP) را وارد کنید.', 'warning');
            return;
        }
        const reqMob = Boolean(o.requires_pop) && Boolean(state.hubSettings?.require_mobile_express_pop);
        const reqNb = Boolean(o.requires_pop) && Boolean(state.hubSettings?.require_neighborhood_express_pop);
        const mobCheck = validateIranianMobile(document.getElementById('s2CrmPhone')?.value || '', !reqMob);
        if (!mobCheck.valid) {
            playBuzzer();
            document.getElementById('s2CrmPhone')?._validateMobile?.();
            document.getElementById('s2CrmPhone')?.focus();
            showToast(mobCheck.message, 'danger');
            return;
        }
        const neighborhood = (document.getElementById('s2CrmNeighborhood')?.value || '').trim();
        if (reqNb && neighborhood === '') {
            playBuzzer();
            document.getElementById('s2CrmNeighborhood')?.focus();
            showToast('ثبت منطقه / محله طبق تنظیمات سیستم الزامی است.', 'danger');
            return;
        }
        try {
            const res = await apiCall('express_ops.php?action=verify_pop', 'POST', {
                unit_id: o.unit_id,
                order_number: o.order_number,
                pop_code: popCode,
                simulate_mode: simOk ? 'OK' : '',
                customer_mobile: mobCheck.normalized,
                customer_neighborhood: neighborhood,
                biker_name: o.biker_name || '',
                biker_mobile: o.biker_mobile || '',
                actor_id: currentUserId,
            });
            popInput.value = '';
            if (res.status === 'PENDING_VERIFICATION') {
                showToast(res.message, 'warning');
            } else {
                flashGreenSuccess();
                showToast(res.message, 'success');
            }
            state.selectedExpressOrder = null;
            state.selectedExpressUnitId = null;
            await refreshHubSummary();
            await loadExpressQueue();
            focusActiveInput();
        } catch (err) {
            playBuzzer();
            showToast(err.message, 'danger');
        }
    }

    function openEditCrmModal() {
        const o = state.selectedExpressOrder;
        if (!o) return;
        document.getElementById('s2EditCrmUnitId').value = String(o.unit_id);
        document.getElementById('s2EditCrmName').value = o.customer_name || '';
        const phEl = document.getElementById('s2EditCrmPhone');
        phEl.value = o.customer_mobile || '';
        phEl.classList.remove('is-invalid', 'is-valid');
        document.getElementById('s2EditCrmPhoneErr')?.classList.add('d-none');
        document.getElementById('s2EditCrmNeighborhood').value = o.customer_neighborhood || '';
        bootstrap.Modal.getOrCreateInstance(document.getElementById('s2EditCrmModal')).show();
    }

    function openMistakeModal(unitId) {
        const uidNum = Number(unitId);
        const allOrders = [
            ...(state.expressQueue.pending || []),
            ...(state.expressQueue.awaiting_handover || []),
            ...(state.expressQueue.history || []),
        ];
        let matchedOrder = null;
        let matchedUnit = null;
        for (const ord of allOrders) {
            if (Array.isArray(ord.units)) {
                const sub = ord.units.find((u) => Number(u.unit_id || u.id) === uidNum);
                if (sub) {
                    matchedOrder = ord;
                    matchedUnit = sub;
                    break;
                }
            }
            if (Number(ord.unit_id) === uidNum) {
                matchedOrder = ord;
                matchedUnit = ord;
                break;
            }
        }
        if (!matchedOrder || !matchedUnit) return;

        const st = String(matchedUnit.state || matchedOrder.state || '');
        const isPostHo = ['WITH_COURIER', 'IN_TRANSIT_TO_SNAPP', 'DELIVERED'].includes(st);
        const effSku = matchedUnit.shipped_sku || matchedUnit.ordered_sku || matchedOrder.shipped_sku || matchedOrder.ordered_sku || '';
        const effName = (matchedUnit.shipped_sku && matchedUnit.shipped_sku !== matchedUnit.ordered_sku && matchedUnit.shipped_name)
            ? matchedUnit.shipped_name
            : (matchedUnit.full_name || matchedUnit.model_name || effSku);

        document.getElementById('mistakeUnitId').value = String(uidNum);
        const modeEl = document.getElementById('mistakeMode');
        if (modeEl) modeEl.value = isPostHo ? 'mistake' : 'swap';
        const titleEl = document.getElementById('mistakeModalTitle');
        if (titleEl) titleEl.textContent = isPostHo ? 'اصلاح کالای ارسالی (ثبت اشتباه سهوی)' : 'تعویض / جایگزینی کالای سفارش';
        const labelEl = document.getElementById('mistakeBarcodeLabel');
        if (labelEl) labelEl.textContent = isPostHo ? 'جستجو، بارکد یا کد کالای واقعی ارسال‌شده برای مشتری' : 'جستجو، بارکد یا کد کالای جایگزین';
        const submitEl = document.getElementById('mistakeSubmitBtn');
        if (submitEl) submitEl.textContent = isPostHo ? 'ثبت اصلاح کالای ارسالی' : 'ثبت تعویض کالا';
        const noteEl = document.getElementById('mistakeNote');
        if (noteEl) noteEl.value = isPostHo ? 'اشتباه سهوی در بسته‌بندی ارسال‌شده' : 'تعویض / جایگزینی کالا پیش از تحویل';

        document.getElementById('mistakeOrderInfo').textContent = `سفارش #${matchedOrder.order_number} (U-${uidNum}) — فعلی: ${effName} (${effSku})`;
        document.getElementById('mistakeActualBarcode').value = '';
        const resBox = document.getElementById('mistakeSkuSearchResults');
        if (resBox) {
            resBox.innerHTML = '';
            resBox.classList.add('d-none');
        }
        bootstrap.Modal.getOrCreateInstance(document.getElementById('mistakeFixModal')).show();
        setTimeout(() => document.getElementById('mistakeActualBarcode')?.focus(), 250);
    }

    // =========================================================================
    // STATION 3: PHYSICAL RETURN RECEIVING + SELF-HEALING + CLAIMS
    // =========================================================================

    async function loadReturnsQueue() {
        const vendorId = document.getElementById('s3VendorSelect')?.value || '';
        try {
            const data = await apiCall(`returns_ops.php?action=queue${vendorId ? `&vendor_id=${encodeURIComponent(vendorId)}` : ''}`);
            state.returnsQueue = data.items || [];
            renderReturnsQueue();
        } catch (err) {
            showToast(err.message, 'danger');
        }
    }

    function renderReturnsQueue() {
        const rows = state.returnsQueue || [];
        document.getElementById('s3QueueCountBadge').textContent = rows.length;
        const tbody = document.getElementById('s3QueueTableBody');
        if (rows.length === 0) {
            tbody.innerHTML = '<tr><td colspan="4" class="text-center text-muted py-4">مرجوعی باز در صف نیست.</td></tr>';
            return;
        }
        tbody.innerHTML = rows.map((r) => {
            const methodLabel = r.return_shipping_method ? (RETURN_METHOD_FA[r.return_shipping_method] || r.return_shipping_method) : '';
            const isInTransit = r.state === 'RETURN_IN_TRANSIT';
            return `
                <tr class="oms-selectable-row ${state.selectedReturnUnit && state.selectedReturnUnit.unit_id === r.unit_id ? 'table-primary oms-row-selected' : ''}" onclick="OpsHub.selectReturnUnit(${r.unit_id})" title="برای انتخاب و دریافت فیزیکی این مرجوعی کلیک کنید">
                    <td>
                        <div class="d-flex align-items-center gap-2">
                            ${thumbTag(r.image_url, 32)}
                            <div>
                                <div class="fw-bold font-monospace">#${esc(r.order_number)}</div>
                                <small class="text-muted">${esc(r.label_serial || r.channel_label || '-')}</small>
                            </div>
                        </div>
                    </td>
                    <td>
                        <div>${esc(r.ordered_name || r.ordered_sku)}</div>
                        ${r.substitution_type !== 'NONE' ? `<span class="badge bg-warning text-dark">جایگزین: ${esc(r.ordered_size)} ← ${esc(r.shipped_size)}</span>` : ''}
                    </td>
                    <td>
                        <span class="badge ${isInTransit ? 'bg-warning text-dark' : 'bg-info text-dark'}">${esc(stateLabelFa(r.state))}</span>
                        ${(methodLabel || r.return_tracking_code) ? `<div class="small text-muted mt-1">${esc(methodLabel)} ${r.return_tracking_code ? `<span class="font-monospace">${esc(r.return_tracking_code)}</span>` : ''}</div>` : ''}
                    </td>
                    <td class="text-nowrap">
                        <div class="oms-row-actions d-inline-flex gap-1">
                            <button type="button" class="btn btn-xs btn-outline-secondary" onclick="event.stopPropagation(); OpsHub.openEditInTransitModal(${r.unit_id})" data-bs-toggle="tooltip" title="ویرایش کد رهگیری، روش برگشت و ثبت یادداشت">
                                <i class="bi bi-pencil-square"></i>
                            </button>
                            ${isInTransit ? `
                                <button type="button" class="btn btn-xs btn-outline-danger" onclick="event.stopPropagation(); OpsHub.openCancelReturnModal(${r.unit_id})" data-bs-toggle="tooltip" title="انصراف از مرجوعی و بازگشت به وضعیت قبلی">
                                    <i class="bi bi-x-lg"></i>
                                </button>
                            ` : ''}
                        </div>
                    </td>
                </tr>
            `;
        }).join('');
        initTooltips(tbody);
    }

    async function handleReturnLookup(query) {
        const vendorId = document.getElementById('s3VendorSelect')?.value || '';
        const normCode = normalizeScannedBarcode(query);
        const cleaned = /^(U-\d+|[A-Z0-9]+-[A-Z0-9\-]+|\d{4,})$/i.test(normCode)
            ? normCode
            : normalizeDigits(query).trim();
        const mode = document.getElementById('s3TornLabelFallback').checked ? 'fallback_sku' : 'auto';
        try {
            const res = await apiCall(`returns_ops.php?action=lookup&q=${encodeURIComponent(cleaned)}&mode=${mode}${vendorId ? `&vendor_id=${encodeURIComponent(vendorId)}` : ''}`);
            const unit = (res.units || [])[0];
            if (!unit) throw new Error('واحد مرجوعی یافت نشد.');
            playDing();
            selectReturnUnitObject(unit, Boolean(res.fifo_suggested_active));
            document.getElementById('s3BoxBarcodeInput').focus();
        } catch (err) {
            playBuzzer();
            showToast(err.message, 'danger');
        }
    }

    function selectReturnUnit(unitId) {
        const u = state.returnsQueue.find((x) => x.unit_id === unitId);
        if (u) {
            selectReturnUnitObject(u, false);
            document.getElementById('s3BoxBarcodeInput').focus();
        }
    }

    function selectReturnUnitObject(u, isFifoActiveSuggestion = false) {
        state.selectedReturnUnit = u;
        state.scannedReturnBoxBarcode = '';
        document.getElementById('s3NoUnitSelected').classList.add('d-none');
        document.getElementById('s3ActiveReturnPanel').classList.remove('d-none');
        document.getElementById('s3RetOrderNum').textContent = `#${u.order_number || u.unit_id}`;
        document.getElementById('s3RetState').textContent = stateLabelFa(u.state);
        document.getElementById('s3RetProductName').textContent = u.ordered_name || u.ordered_sku;
        document.getElementById('s3RetOrderedSku').textContent = u.ordered_sku;
        document.getElementById('s3RetOrderedSize').textContent = u.ordered_size || '-';
        const retPhoto = document.getElementById('s3RetPhoto');
        const retPhotoPh = document.getElementById('s3RetPhotoPlaceholder');
        if (retPhoto) {
            if (u.image_url) {
                retPhoto.src = u.image_url;
                retPhoto.classList.remove('d-none');
                retPhotoPh?.classList.add('d-none');
            } else {
                retPhoto.classList.add('d-none');
                retPhotoPh?.classList.remove('d-none');
            }
        }
        document.getElementById('s3BoxBarcodeInput').value = '';
        document.getElementById('s3FastSearchResults')?.classList.add('d-none');
        document.getElementById('s3PezhvakGuardNote')?.classList.add('d-none');

        const healBanner = document.getElementById('s3SelfHealBanner');
        if (isFifoActiveSuggestion) {
            healBanner.innerHTML = `پیشنهاد هوشمند FIFO: این کالا در صف انتظار مرجوعی ثبت نشده بود، اما قدیمی‌ترین سفارش ارسالی/تحویلی مطابق این SKU با شماره <strong>#${esc(u.order_number)}</strong> انتخاب شد.`;
            healBanner.classList.remove('d-none');
        } else {
            healBanner.classList.add('d-none');
        }

        const subBanner = document.getElementById('s3RecordedSubBanner');
        if (u.substitution_type && u.substitution_type !== 'NONE' && u.shipped_sku) {
            subBanner.textContent = `توجه: سفارش ${u.ordered_size || u.ordered_sku} بوده اما سایز واقعی ارسالی ${u.shipped_size || u.shipped_sku} بوده است`;
            subBanner.classList.remove('d-none');
        } else {
            subBanner.classList.add('d-none');
        }
        renderReturnsQueue();
    }

    async function handleReturnBoxScan(barcode) {
        barcode = normalizeScannedBarcode(barcode);
        const u = state.selectedReturnUnit;
        if (!u) return;
        state.scannedReturnBoxBarcode = barcode;
        const healBanner = document.getElementById('s3SelfHealBanner');

        if (barcode !== u.ordered_sku && u.substitution_type === 'NONE') {
            try {
                const res = await apiCall(`hub_summary.php?action=sku_search&q=${encodeURIComponent(barcode)}&limit=1`);
                const v = (res.items || [])[0];
                const scannedLabel = v ? (v.size || v.sku) : barcode;
                if (!v || v.sku !== u.ordered_sku) {
                    healBanner.innerHTML = `سفارش <strong>${esc(u.ordered_size || u.ordered_sku)}</strong> بوده اما کفش برگشتی <strong>${esc(scannedLabel)}</strong> است — با زدن <span class="kbd-hint bg-dark text-white">Enter</span> کاردکس امانی ${esc(u.ordered_size || u.ordered_sku)} بسته شده و موجودی ${esc(scannedLabel)} به انبار ۱ برمی‌گردد (اصلاح خودکار).`;
                    healBanner.classList.remove('d-none');
                    playDing();
                    return;
                }
            } catch (e) {}
        }
        healBanner.classList.add('d-none');
        playDing();
    }

    async function submitReturnDisposition(condition, wrongItemClaim = false, allowNoBarcode = false) {
        const u = state.selectedReturnUnit;
        if (!u) return;
        const boxInput = document.getElementById('s3BoxBarcodeInput');
        const rawBoxVal = boxInput.value.trim();
        const actualBarcode = (wrongItemClaim || allowNoBarcode)
            ? normalizeScannedBarcode(rawBoxVal || state.scannedReturnBoxBarcode)
            : normalizeScannedBarcode(rawBoxVal || state.scannedReturnBoxBarcode || (u.shipped_sku || u.ordered_sku));
        if (!actualBarcode && !wrongItemClaim && !allowNoBarcode) {
            playBuzzer();
            boxInput.focus();
            showToast('ابتدا بارکد جعبه کفش را اسکن یا جستجو کنید.', 'warning');
            return;
        }

        const agreedCb = document.getElementById('s3AgreedPezhvakReturn');
        const refundCb = document.getElementById('s3RefundPezhvakFee');
        const guardNoteEl = document.getElementById('s3PezhvakGuardNote');
        let agreedPezhvak = agreedCb?.checked || false;
        let refundFee = refundCb?.checked || false;

        if (condition !== 'SALABLE' && agreedPezhvak) {
            agreedPezhvak = false;
            refundFee = false;
            if (agreedCb) agreedCb.checked = false;
            if (refundCb) {
                refundCb.checked = false;
                refundCb.disabled = true;
            }
            const msg = 'عودت توافقی به پژواک فقط برای کالای سالم مجاز است؛ برای مرجوعی خراب یا قرنطینه به‌صورت خودکار غیرفعال شد.';
            if (guardNoteEl) {
                guardNoteEl.textContent = msg;
                guardNoteEl.classList.remove('d-none');
            }
            showToast(msg, 'warning');
        }

        let photoData = null;
        const fileEl = document.getElementById('s3DamagePhotoInput');
        if (fileEl && fileEl.files && fileEl.files[0]) {
            photoData = await new Promise((resolve) => {
                const r = new FileReader();
                r.onload = () => resolve(typeof r.result === 'string' ? r.result : null);
                r.onerror = () => resolve(null);
                r.readAsDataURL(fileEl.files[0]);
            });
        }

        const destWhId = document.getElementById('s3ReturnDestWarehouseSelect')?.value || '';
        try {
            const res = await apiCall('returns_ops.php?action=receive', 'POST', {
                unit_id: u.unit_id,
                actual_scanned_barcode: actualBarcode,
                allow_no_barcode: allowNoBarcode,
                condition,
                destination_location_id: (condition === 'SALABLE' && destWhId) ? parseInt(destWhId, 10) : null,
                wrong_item_claim: wrongItemClaim,
                agreed_pezhvak_return: agreedPezhvak,
                refund_pezhvak_fee: refundFee,
                is_manager: Boolean(cfg.isManager),
                photo_data: photoData,
                actor_id: currentUserId,
                actor_username: currentUsername,
            });
            state.scannedReturnUnitIds.add(u.unit_id);
            state.selectedReturnUnit = null;
            if (fileEl) fileEl.value = '';
            document.getElementById('s3ActiveReturnPanel').classList.add('d-none');
            document.getElementById('s3NoUnitSelected').classList.remove('d-none');
            flashGreenSuccess();
            if (res.found_reversed) {
                showToast('کالای گمشده پیدا شد، به انبار برگشت و پرونده خسارت معکوس گردید!', 'success');
            } else if (res.self_healed) {
                showToast('مرجوعی ثبت و مغایرت سایز به‌صورت خودکار اصلاح شد!');
            } else if (res.matched_discrepancy) {
                showToast('مرجوعی ثبت و مغایرت انبار اسنپ بسته شد!');
            } else {
                showToast('مرجوعی با موفقیت در انبار ثبت شد.');
            }
            await refreshHubSummary();
            await loadReturnsQueue();
            await loadMultiChannelOrders();
            document.getElementById('s3LookupInput').value = '';
            document.getElementById('s3LookupInput').focus();
        } catch (err) {
            playBuzzer();
            showToast(err.message, 'danger');
        }
    }

    function closeReturnBatchLost() {
        const remaining = (state.returnsQueue || [])
            .filter((r) => !state.scannedReturnUnitIds.has(r.unit_id));
        if (remaining.length === 0) {
            showToast('اقلام اسکن‌نشده‌ای در صف باقی نمانده است.', 'info');
            return;
        }
        const tbody = document.getElementById('s3CloseBatchItemsBody');
        tbody.innerHTML = remaining.map((r, idx) => `
            <tr>
                <td>${idx + 1}</td>
                <td class="font-monospace fw-bold">#${esc(r.order_number)}</td>
                <td class="small">${esc(r.ordered_name || r.ordered_sku)} <span class="font-monospace text-muted">(${esc(r.ordered_sku)})</span></td>
                <td class="font-monospace small">${esc(r.label_serial || r.return_tracking_code || '-')}</td>
                <td><span class="badge bg-secondary">${esc(stateLabelFa(r.state))}</span></td>
            </tr>
        `).join('');
        state._pendingCloseBatchIds = remaining.map((r) => r.unit_id);
        bootstrap.Modal.getOrCreateInstance(document.getElementById('s3CloseBatchModal')).show();
    }

    async function confirmCloseReturnBatchLost() {
        const remainingIds = state._pendingCloseBatchIds || [];
        if (remainingIds.length === 0) return;
        const note = document.getElementById('s3CloseBatchNote')?.value.trim() || '';
        const btn = document.getElementById('s3BtnConfirmCloseBatch');
        btn.disabled = true;
        try {
            const res = await apiCall('returns_ops.php?action=mark_lost', 'POST', {
                unit_ids: remainingIds,
                note,
                actor_id: currentUserId,
            });
            bootstrap.Modal.getOrCreateInstance(document.getElementById('s3CloseBatchModal')).hide();
            playDing();
            showToast(`${res.marked_lost_count} مورد گمشده ثبت و وارد صف پیگیری خسارت شد.`, 'warning');
            await refreshHubSummary();
            await loadReturnsQueue();
        } catch (err) {
            playBuzzer();
            showToast(err.message, 'danger');
        } finally {
            btn.disabled = false;
        }
    }

    function openDeclareReturnModal(unitId) {
        const u = state.mcOrders.find((x) => Number(x.unit_id) === Number(unitId));
        if (!u) return;
        document.getElementById('s3DeclUnitId').value = String(u.unit_id);
        document.getElementById('s3DeclOrderInfo').textContent = `سفارش #${u.order_number} (${u.channel_label || u.channel}) — ${u.shipped_name || u.ordered_name || u.ordered_sku}`;
        document.getElementById('s3DeclMethod').value = 'POST';
        document.getElementById('s3DeclTracking').value = '';
        document.getElementById('s3DeclNote').value = '';
        bootstrap.Modal.getOrCreateInstance(document.getElementById('s3DeclareReturnModal')).show();
    }

    function openEditInTransitModal(unitId) {
        const u = state.returnsQueue.find((x) => Number(x.unit_id) === Number(unitId));
        if (!u) return;
        document.getElementById('s3EditItUnitId').value = String(u.unit_id);
        document.getElementById('s3EditItInfo').textContent = `سفارش #${u.order_number} (${stateLabelFa(u.state)}) — ${u.ordered_name || u.ordered_sku}`;
        document.getElementById('s3EditItMethod').value = u.return_shipping_method || 'POST';
        document.getElementById('s3EditItTracking').value = u.return_tracking_code || '';
        document.getElementById('s3EditItNote').value = '';

        let notes = [];
        try {
            notes = Array.isArray(u.return_notes) ? u.return_notes : JSON.parse(u.return_notes_json || '[]');
        } catch (e) { notes = []; }
        const histEl = document.getElementById('s3EditItNotesHistory');
        histEl.innerHTML = notes.length === 0
            ? 'هنوز یادداشتی ثبت نشده است.'
            : notes.slice().reverse().map((n) => `
                <div class="border-bottom py-1">
                    <span class="badge bg-dark">${esc(n.username || 'کاربر')}</span>
                    <span class="text-muted font-monospace ms-1">${esc(n.created_at || n.at || '')}</span>
                    <div class="text-dark mt-1">${esc(n.note || '')}</div>
                </div>
            `).join('');
        bootstrap.Modal.getOrCreateInstance(document.getElementById('s3EditInTransitModal')).show();
    }

    function openCancelReturnModal(unitId) {
        const u = state.returnsQueue.find((x) => Number(x.unit_id) === Number(unitId));
        if (!u) return;
        document.getElementById('s3CancelItUnitId').value = String(u.unit_id);
        document.getElementById('s3CancelItInfo').textContent = `سفارش #${u.order_number} از «${stateLabelFa(u.state)}» به وضعیت قبلی (${stateLabelFa(u.return_previous_state || 'DELIVERED')}) بازمی‌گردد.`;
        document.getElementById('s3CancelItReason').value = '';
        bootstrap.Modal.getOrCreateInstance(document.getElementById('s3CancelReturnModal')).show();
    }

    // =========================================================================
    // STATION 4: 3-WAY FBS RECONCILIATION, SHADOW MODE, CUTOVER & CLAIMS
    // =========================================================================

    function setClaimsSubtab(tab) {
        state.claimsSubtab = tab;
        document.getElementById('s4PaneReady').classList.toggle('d-none', tab !== 'ready');
        document.getElementById('s4PaneClaims').classList.toggle('d-none', tab !== 'claims');
        document.getElementById('s4PaneDisc').classList.toggle('d-none', tab !== 'discrepancies');

        document.getElementById('s4SubtabBtnReady').className = tab === 'ready' ? 'btn btn-danger fw-bold' : 'btn btn-outline-danger fw-bold';
        document.getElementById('s4SubtabBtnClaims').className = tab === 'claims' ? 'btn btn-primary fw-bold' : 'btn btn-outline-primary fw-bold';
        document.getElementById('s4SubtabBtnDisc').className = tab === 'discrepancies' ? 'btn btn-secondary fw-bold' : 'btn btn-outline-secondary fw-bold';
    }

    async function loadClaimsDashboard() {
        const vendorId = document.getElementById('s4VendorSelect')?.value || '';
        try {
            const data = await apiCall(`fbs_ops.php?action=dashboard${vendorId ? `&vendor_id=${encodeURIComponent(vendorId)}` : ''}`);
            state.claimsData = data;
            renderClaimsDashboard(data);
        } catch (err) {
            showToast(err.message, 'danger');
        }
    }

    const CLAIM_REASON_FA = {
        LOST_IN_FBS: 'مفقودی در انبار اسنپ',
        DAMAGED_RETURN: 'برگشت آسیب‌دیده',
        WRONG_ITEM_RETURNED: 'برگشت کالای اشتباه',
        LOST_IN_TRANSIT: 'مفقودی در مسیر پیک',
    };

    const CLAIM_STATUS_FA = {
        REQUESTED: 'درخواست ثبت‌شده',
        APPROVED: 'تاییدشده توسط اسنپ',
        PAID: 'تسویه‌شده',
        REJECTED: 'رد شده (زیان قطعی)',
        REVERSED_FOUND: 'پیداشده و برگشت به انبار',
    };

    const DISC_STATUS_FA = {
        PENDING_STABILIZATION: 'در حال تثبیت',
        OPEN: 'مغایرت باز',
        LOST_SUSPECTED: 'مشکوک به مفقودی',
        MATCHED_RETURN: 'تطبیق با مرجوعی',
        WRITTEN_OFF: 'زیان قطعی',
        RESOLVED: 'بسته‌شده',
    };

    function renderClaimsDashboard(data) {
        const cfgObj = data.config || {};
        const s = data.summary || {};
        const modeSel = document.getElementById('s4ReconcileMode');
        const graceIn = document.getElementById('s4GraceHours');
        if (modeSel && cfgObj.oms_fbs_reconcile_mode) modeSel.value = cfgObj.oms_fbs_reconcile_mode;
        if (graceIn && cfgObj.fbs_claim_grace_hours) graceIn.value = cfgObj.fbs_claim_grace_hours;

        // Hide/disable Day-1 Cutover if already completed
        const cutoverCompletedAt = (cfgObj.oms_fbs_cutover_completed_at || '').trim();
        const cutoverBtn = document.getElementById('s4BtnOpenCutover');
        const cutoverBadge = document.getElementById('s4CutoverDoneBadge');
        if (cutoverCompletedAt) {
            cutoverBtn?.classList.add('d-none');
            if (cutoverBadge) {
                cutoverBadge.innerHTML = `<i class="bi bi-check-circle-fill"></i> نقطه شروع روز اول تثبیت شد (${esc(cutoverCompletedAt)})`;
                cutoverBadge.classList.remove('d-none');
            }
        } else {
            cutoverBtn?.classList.remove('d-none');
            cutoverBadge?.classList.add('d-none');
        }

        document.getElementById('s4StatPending').textContent = s.pending_stabilization_count ?? 0;
        document.getElementById('s4StatOpen').textContent = s.open_discrepancies_count ?? 0;
        document.getElementById('s4StatReady').textContent = s.ready_for_claim_count ?? 0;
        document.getElementById('s4StatReq').textContent = (s.claims_requested_count ?? 0) + (s.claims_approved_count ?? 0);
        document.getElementById('s4StatPaid').textContent = `${Number(s.total_approved_amount ?? 0).toLocaleString()} / ${Number(s.total_paid_amount ?? 0).toLocaleString()}`;

        const readyBody = document.getElementById('s4ReadyTableBody');
        const readyItems = data.ready_for_claim || [];
        readyBody.innerHTML = readyItems.length === 0
            ? '<tr><td colspan="7" class="text-center text-muted py-4">مورد آماده ثبت خسارت وجود ندارد.</td></tr>'
            : readyItems.map((r) => {
                const defaultAmt = Math.round(Number(r.unit_cost || r.purchase_price || 0));
                return `
                    <tr>
                        <td><span class="badge bg-dark">#${r.unit_id}</span> <span class="font-monospace small">${esc(r.order_number || '-')}</span></td>
                        <td>${esc(r.vendor_label || r.vendor_code || r.vendor_id)}</td>
                        <td><div class="fw-bold">${esc(r.product_name || r.ordered_sku)}</div><small class="font-monospace text-muted">${esc(r.ordered_sku)} (${esc(r.size || '-')})</small></td>
                        <td><span class="badge bg-danger">${esc(stateLabelFa(r.state))}</span></td>
                        <td class="small"><div>${esc(r.label_serial || '-')}</div><span class="text-muted">${esc(r.handed_over_at || r.updated_at || '-')}</span></td>
                        <td class="fw-bold">${defaultAmt.toLocaleString()}</td>
                        <td>
                            <button type="button" class="btn btn-sm btn-danger fw-bold" onclick="OpsHub.requestFbsClaim(${r.unit_id}, ${defaultAmt})" data-bs-toggle="tooltip" title="ثبت رسمی پرونده مطالبه خسارت با مستندات انبار و عکس/اسنپ‌شات">
                                ثبت درخواست خسارت
                            </button>
                        </td>
                    </tr>
                `;
            }).join('');

        const claimsBody = document.getElementById('s4ClaimsTableBody');
        const claims = data.claims || [];
        claimsBody.innerHTML = claims.length === 0
            ? '<tr><td colspan="8" class="text-center text-muted py-4">پرونده خسارتی ثبت نشده است.</td></tr>'
            : claims.map((c) => {
                const stBadge = c.status === 'PAID' ? 'bg-success' : c.status === 'APPROVED' ? 'bg-info text-dark' : c.status === 'REVERSED_FOUND' ? 'bg-dark' : c.status === 'REJECTED' ? 'bg-secondary' : 'bg-warning text-dark';
                let actionsHtml = '';
                if (c.status === 'REQUESTED') {
                    const defApp = Math.round(Number(c.amount_claimed || 0));
                    actionsHtml = `
                        <div class="d-flex gap-1">
                            <button type="button" class="btn btn-sm btn-success fw-bold" onclick="OpsHub.approveFbsClaim(${c.id}, ${defApp})" data-bs-toggle="tooltip" title="ثبت مبلغ تاییدشده توسط اسنپ و صف‌بندی سند حسابداری">تایید مبلغ</button>
                            ${cfg.isManager ? `<button type="button" class="btn btn-sm btn-outline-danger" onclick="OpsHub.rejectFbsClaim(${c.id})" data-bs-toggle="tooltip" title="بستن پرونده به عنوان زیان قطعی (محدود به مدیر)">رد (زیان قطعی)</button>` : ''}
                        </div>
                    `;
                } else if (c.status === 'APPROVED') {
                    const defPaid = Math.round(Number(c.amount_approved || c.amount_claimed || 0));
                    actionsHtml = `<button type="button" class="btn btn-sm btn-primary fw-bold" onclick="OpsHub.markFbsClaimPaid(${c.id}, ${defPaid})" data-bs-toggle="tooltip" title="ثبت واریز مبلغ خسارت و صدور سند تسویه">ثبت تسویه نهایی</button>`;
                } else if (c.status === 'REVERSED_FOUND') {
                    actionsHtml = '<span class="badge bg-dark">پیداشده و برگشت به انبار</span>';
                } else {
                    actionsHtml = `<span class="text-muted small">${esc(c.decision_note || '-')}</span>`;
                }
                return `
                    <tr>
                        <td><div class="fw-bold">#${c.id}</div><small class="text-muted">${esc(c.snapp_ticket_no || '-')}</small></td>
                        <td>${esc(c.vendor_label || c.vendor_code || c.vendor_id)}</td>
                        <td><div class="small fw-bold">${esc(c.product_name || c.ordered_sku || '-')}</div><small class="font-monospace text-muted">${esc(c.order_number || '-')}</small></td>
                        <td><span class="badge bg-light text-dark border">${esc(CLAIM_REASON_FA[c.claim_reason] || c.claim_reason)}</span></td>
                        <td><span class="badge ${stBadge}">${esc(CLAIM_STATUS_FA[c.status] || c.status)}</span></td>
                        <td class="small">
                            <div>مطالبه: <strong>${Number(c.amount_claimed || 0).toLocaleString()}</strong></div>
                            ${c.amount_approved !== null ? `<div>تایید: <strong class="text-info">${Number(c.amount_approved).toLocaleString()}</strong></div>` : ''}
                            ${c.amount_paid !== null ? `<div>پرداخت: <strong class="text-success">${Number(c.amount_paid).toLocaleString()}</strong></div>` : ''}
                        </td>
                        <td>
                            <button type="button" class="btn btn-sm btn-outline-dark" onclick="OpsHub.openClaimEvidence(${c.id})">مشاهده اسناد</button>
                        </td>
                        <td>${actionsHtml}</td>
                    </tr>
                `;
            }).join('');

        const discBody = document.getElementById('s4DiscTableBody');
        const discs = data.discrepancies || [];
        discBody.innerHTML = discs.length === 0
            ? '<tr><td colspan="7" class="text-center text-muted py-4">مغایرتی در جدول گزارش وجود ندارد.</td></tr>'
            : discs.map((d) => {
                const wb = d.would_be_actions || {};
                const wbSummary = wb.would_transition
                    ? `در حالت عملیاتی: انتقال ${(wb.candidate_unit_ids || []).length} جفت به انتظار تایید خسارت`
                    : (wb.tag ? `${wb.tag}` : (d.resolution_note || '-'));
                const modeLabel = d.reconcile_mode === 'ACTIVE' ? 'عملیاتی فعال' : 'حالت گزارش';
                const statusLabel = DISC_STATUS_FA[d.status] || d.status;
                return `
                    <tr>
                        <td>${esc(d.vendor_label || d.vendor_code || d.vendor_id)}</td>
                        <td><div class="font-monospace small fw-bold">${esc(d.vendor_product_info_id)}</div><small class="text-muted">${esc(d.local_sku)}</small></td>
                        <td class="fw-bold ${d.delta < 0 ? 'text-danger' : (d.delta > 0 ? 'text-primary' : 'text-success')}">${d.delta}</td>
                        <td class="text-center">${d.consecutive_hits}</td>
                        <td><span class="badge bg-secondary">${esc(modeLabel)}</span> <span class="badge bg-warning text-dark">${esc(statusLabel)}</span></td>
                        <td class="small">${esc(wbSummary)}</td>
                        <td class="small text-muted">${esc(d.updated_at || d.opened_at)}</td>
                    </tr>
                `;
            }).join('');
        initTooltips(document.getElementById('stationClaims'));
    }

    async function saveFbsConfig() {
        const mode = document.getElementById('s4ReconcileMode').value;
        const graceHours = parseInt(document.getElementById('s4GraceHours').value, 10) || 72;
        try {
            await apiCall('fbs_ops.php?action=config', 'POST', {
                oms_fbs_reconcile_mode: mode,
                fbs_claim_grace_hours: graceHours,
                is_manager: Boolean(cfg.isManager),
                actor_id: currentUserId,
            });
            playDing();
            const modeFa = mode === 'ACTIVE' ? 'حالت عملیاتی فعال' : 'حالت گزارش';
            showToast(`تنظیمات تطبیق انبار اسنپ ذخیره شد (${modeFa} / مهلت ${graceHours} ساعت).`);
            await refreshHubSummary();
            await loadClaimsDashboard();
        } catch (err) {
            playBuzzer();
            showToast(err.message, 'danger');
        }
    }

    async function promoteGraceExpired() {
        const vendorId = document.getElementById('s4VendorSelect')?.value || '';
        try {
            const res = await apiCall('fbs_ops.php?action=promote_grace', 'POST', {
                vendor_id: vendorId ? parseInt(vendorId, 10) : null,
            });
            playDing();
            showToast(`${res.promoted_count || 0} مورد منقضی‌شده به صف آماده ثبت خسارت منتقل شد.`, 'info');
            await refreshHubSummary();
            await loadClaimsDashboard();
        } catch (err) {
            playBuzzer();
            showToast(err.message, 'danger');
        }
    }

    async function requestFbsClaim(unitId, defaultAmt) {
        const dlg = await openActionModal({
            title: 'ثبت درخواست خسارت به اسنپ‌شاپ',
            message: `ثبت پرونده خسارت برای واحد #${unitId} همراه با ضمیمه مستندات انبار و اسنپ‌شات‌ها:`,
            headerClass: 'bg-danger text-white',
            submitLabel: 'ثبت درخواست خسارت',
            submitClass: 'btn-danger',
            fields: [
                { name: 'amount_claimed', label: 'مبلغ مطالبه خسارت (تومان/ریال)', type: 'number', min: 1, dir: 'ltr', defaultValue: String(defaultAmt || 0), required: true },
                { name: 'snapp_ticket_no', label: 'شماره تیکت ثبت‌شده در پنل اسنپ (اختیاری)', type: 'text', dir: 'ltr', placeholder: 'مثلاً 104523' },
            ],
        });
        if (!dlg.confirmed) return;
        try {
            await apiCall('fbs_ops.php?action=claim_request', 'POST', {
                unit_id: unitId,
                amount_claimed: Number(dlg.values.amount_claimed) || 0,
                snapp_ticket_no: (dlg.values.snapp_ticket_no || '').trim(),
                actor_id: currentUserId,
            });
            playDing();
            showToast('درخواست خسارت همراه با بسته مستندات ثبت شد.');
            await refreshHubSummary();
            await loadClaimsDashboard();
        } catch (err) {
            playBuzzer();
            showToast(err.message, 'danger');
        }
    }

    async function approveFbsClaim(claimId, defaultAmt) {
        const dlg = await openActionModal({
            title: 'تایید مبلغ خسارت توسط اسنپ‌شاپ',
            message: `مبلغ نهایی تاییدشده برای پرونده #${claimId} را وارد کنید:`,
            headerClass: 'bg-success text-white',
            submitLabel: 'ثبت تایید خسارت',
            submitClass: 'btn-success',
            fields: [
                { name: 'amount_approved', label: 'مبلغ تاییدشده', type: 'number', min: 1, dir: 'ltr', defaultValue: String(defaultAmt || 0), required: true },
            ],
        });
        if (!dlg.confirmed) return;
        const amt = Number(dlg.values.amount_approved);
        if (!amt || amt <= 0) {
            showToast('مبلغ تاییدشده باید بزرگتر از صفر باشد.', 'warning');
            return;
        }
        try {
            await apiCall('fbs_ops.php?action=claim_approve', 'POST', {
                claim_id: claimId,
                amount_approved: amt,
                actor_id: currentUserId,
            });
            playDing();
            showToast('خسارت تایید و سند حسابداری برلیان صف‌بندی شد.');
            await loadClaimsDashboard();
        } catch (err) {
            playBuzzer();
            showToast(err.message, 'danger');
        }
    }

    async function rejectFbsClaim(claimId) {
        const dlg = await openActionModal({
            title: 'رد پرونده و ثبت زیان قطعی (محدود به مدیر)',
            message: `آیا به‌عنوان مدیر مطمئن هستید که پرونده #${claimId} رد و به عنوان زیان قطعی بسته شود؟`,
            headerClass: 'bg-danger text-white',
            submitLabel: 'تایید مدیر و بستن پرونده',
            submitClass: 'btn-danger',
            fields: [
                { name: 'note', label: 'علت رد / ثبت زیان قطعی', type: 'text', defaultValue: 'رد شده توسط اسنپ‌شاپ', required: true },
            ],
        });
        if (!dlg.confirmed) return;
        try {
            await apiCall('fbs_ops.php?action=claim_reject', 'POST', {
                claim_id: claimId,
                is_manager: Boolean(cfg.isManager),
                confirm_write_off: true,
                note: dlg.values.note || 'رد شده توسط مدیر',
                actor_id: currentUserId,
            });
            playDing();
            showToast('پرونده خسارت با تایید مدیر رد و بسته شد.', 'warning');
            await loadClaimsDashboard();
        } catch (err) {
            playBuzzer();
            showToast(err.message, 'danger');
        }
    }

    async function markFbsClaimPaid(claimId, defaultAmt) {
        const dlg = await openActionModal({
            title: 'ثبت واریز و تسویه نهایی خسارت',
            message: `مبلغ واریزشده به حساب برای پرونده #${claimId} را وارد کنید:`,
            headerClass: 'bg-primary text-white',
            submitLabel: 'ثبت تسویه نهایی',
            submitClass: 'btn-primary',
            fields: [
                { name: 'amount_paid', label: 'مبلغ تسویه‌شده', type: 'number', min: 1, dir: 'ltr', defaultValue: String(defaultAmt || 0), required: true },
            ],
        });
        if (!dlg.confirmed) return;
        const amt = Number(dlg.values.amount_paid);
        if (!amt || amt <= 0) {
            showToast('مبلغ تسویه‌شده باید بزرگتر از صفر باشد.', 'warning');
            return;
        }
        try {
            await apiCall('fbs_ops.php?action=claim_paid', 'POST', {
                claim_id: claimId,
                amount_paid: amt,
                actor_id: currentUserId,
            });
            playDing();
            showToast('پرداخت خسارت ثبت و سند تسویه برلیان ایجاد شد.');
            await loadClaimsDashboard();
        } catch (err) {
            playBuzzer();
            showToast(err.message, 'danger');
        }
    }

    function openClaimEvidence(claimId) {
        const claim = (state.claimsData?.claims || []).find((c) => c.id === claimId);
        if (!claim) return;
        const ev = claim.evidence || {};
        const snaps = ev.snapshots_before_after || [];
        const body = document.getElementById('fbsEvidenceModalBody');
        body.innerHTML = `
            <div class="mb-3">
                <div><strong>سریال لیبل:</strong> <span class="font-monospace">${esc(ev.label_serial || claim.label_serial || '-')}</span></div>
                <div><strong>زمان تحویل:</strong> ${esc(ev.handover_timestamp || '-')}</div>
                <div><strong>SKU / VPI:</strong> <span class="font-monospace">${esc(ev.ordered_sku || claim.ordered_sku || '-')} / ${esc(ev.vendor_product_info_id || '-')}</span></div>
                ${ev.note ? `<div><strong>توضیح:</strong> ${esc(ev.note)}</div>` : ''}
            </div>
            ${ev.photo_data ? `<div class="mb-3"><img src="${esc(ev.photo_data)}" class="img-fluid rounded border" style="max-height:240px;"></div>` : ''}
            <h6 class="fw-bold">تایم‌لاین اسنپ‌شات‌های موجودی انبار اسنپ (قبل/بعد)</h6>
            <table class="table table-sm table-bordered">
                <thead class="table-light"><tr><th>شناسه</th><th>زمان</th><th>warehouse_stock</th><th>remote_stock</th></tr></thead>
                <tbody>
                    ${snaps.length === 0 ? '<tr><td colspan="4" class="text-center text-muted">اسنپ‌شاتی ثبت نشده است.</td></tr>' : snaps.map((s) => `
                        <tr><td>#${s.id}</td><td>${esc(s.fetched_at)}</td><td class="fw-bold">${s.warehouse_stock}</td><td>${s.remote_stock}</td></tr>
                    `).join('')}
                </tbody>
            </table>
        `;
        bootstrap.Modal.getOrCreateInstance(document.getElementById('fbsEvidenceModal')).show();
    }

    async function runFbsCutover(dryRun) {
        if (!dryRun) {
            const c1 = document.getElementById('s4CutoverStep1Check')?.checked;
            const c2 = (document.getElementById('s4CutoverStep2Input')?.value || '').trim() === 'تثبیت';
            if (!c1 || !c2) {
                showToast('لطفاً تایید دو مرحله‌ای مدیر را تکمیل کنید.', 'warning');
                return;
            }
        }
        const allowCached = document.getElementById('s4CutoverAllowCached')?.checked ?? true;
        const vendorId = document.getElementById('s4VendorSelect')?.value || '';
        const box = document.getElementById('fbsCutoverReportBody');
        box.innerHTML = '<div class="text-center py-3">در حال محاسبه و ارتباط با اسنپ‌شاپ...</div>';
        try {
            const res = await apiCall('fbs_ops.php?action=cutover', 'POST', {
                dry_run: Boolean(dryRun),
                vendor_id: vendorId ? parseInt(vendorId, 10) : null,
                allow_cached_fallback: allowCached,
                actor_id: currentUserId,
            });
            const warns = (res.warnings || []).map((w) => `<div class="alert alert-${w.severity === 'WARNING' ? 'warning' : 'info'} py-2 mb-2">${esc(w.message)}</div>`).join('');
            const rows = (res.vendors || []).map((v) => `
                <tr>
                    <td class="fw-bold">${esc(v.vendor_label)} (${esc(v.vendor_code)})</td>
                    <td class="text-success fw-bold">${v.opening_live_fbs_count}</td>
                    <td>${Number(v.opening_live_fbs_value || 0).toLocaleString()}</td>
                    <td>${v.legacy_guessed_total}</td>
                    <td class="text-warning fw-bold">${v.quarantined_legacy_count}</td>
                    <td>${Number(v.quarantined_legacy_value || 0).toLocaleString()}</td>
                </tr>
            `).join('');
            box.innerHTML = `
                <div class="badge bg-${res.dry_run ? 'info text-dark' : 'success'} mb-2 fs-6">${res.dry_run ? 'پیش‌نمایش آزمایشی (بدون تغییر در دیتابیس)' : 'تثبیت و اجرا شده در دیتابیس'}</div>
                ${warns}
                <table class="table table-sm table-bordered mt-2">
                    <thead class="table-light">
                        <tr><th>پنل</th><th>موجودی زنده افتتاحیه در اسنپ</th><th>ارزش افتتاحیه</th><th>تخمین افزونه قدیم</th><th>موارد نیازمند بررسی قرنطینه</th><th>ارزش قرنطینه</th></tr>
                    </thead>
                    <tbody>${rows}</tbody>
                </table>
            `;
            const applyBtn = document.getElementById('s4BtnCutoverApply');
            const alreadyDone = Boolean(state.claimsData?.config?.oms_fbs_cutover_completed_at);
            if (applyBtn) {
                applyBtn.classList.toggle('d-none', !res.dry_run || alreadyDone);
            }
            if (!res.dry_run) {
                playDing();
                showToast('تثبیت نقطه شروع روز اول با موفقیت انجام شد!');
                bootstrap.Modal.getOrCreateInstance(document.getElementById('s4CutoverConfirmModal')).hide();
                bootstrap.Modal.getOrCreateInstance(document.getElementById('fbsCutoverModal')).hide();
                await refreshHubSummary();
                await loadClaimsDashboard();
            }
        } catch (err) {
            playBuzzer();
            box.innerHTML = `<div class="alert alert-danger">${esc(err.message)}</div>`;
        }
    }

    // =========================================================================
    // EVENT BINDINGS & GLOBAL KEYBOARD SHORTCUTS (F1-F4, Enter, ESC)
    // =========================================================================

    document.addEventListener('DOMContentLoaded', () => {
        const urlTab = new URLSearchParams(window.location.search).get('tab');
        if (urlTab === 'cancellations') {
            state.activeStation = 'cancellations';
        }
        refreshHubSummary().then(() => switchStation(state.activeStation));
        setInterval(refreshHubSummary, 15000);
        initTooltips(document);
        let cnlSearchTimer = null;
        document.getElementById('cancelSearchInput')?.addEventListener('input', () => {
            clearTimeout(cnlSearchTimer);
            cnlSearchTimer = setTimeout(loadCancellations, 300);
        });

        // Mobile input real-time ^09\d{9}$ validation bindings
        bindMobileInputValidation('mcCustomerMobile', 'mcCustomerMobileErr', true);
        bindMobileInputValidation('s2CrmPhone', 's2CrmPhoneErr', true);
        bindMobileInputValidation('s2EditCrmPhone', 's2EditCrmPhoneErr', false);

        // Unified Pachin Fast Search across ALL 5 required places (+ exchange picker)
        attachPachinFastSearch({
            input: 's1BarcodeInput',
            dropdown: 's1FastSearchResults',
            actionLabel: 'انتخاب و اسکن',
            onSelect: (it) => {
                document.getElementById('s1BarcodeInput').value = '';
                handleNormalScan(it.sku);
            },
        });
        attachPachinFastSearch({
            input: 's2FreeSubSearchInput',
            dropdown: 's2FreeSubResults',
            dropdownMode: 'inline',
            clearOnEmpty: true,
            renderActions: (it, slot) => {
                slot.innerHTML = `
                    <div class="btn-group btn-group-sm">
                        <button type="button" class="btn btn-outline-success">توافقی</button>
                        <button type="button" class="btn btn-outline-warning text-dark">کسری</button>
                    </div>
                `;
                slot.querySelector('.btn-outline-success')?.addEventListener('click', () => applyFreeSubstitution(it.sku, 'AGREED'));
                slot.querySelector('.btn-outline-warning')?.addEventListener('click', () => applyFreeSubstitution(it.sku, 'STOCKOUT'));
            },
        });
        attachPachinFastSearch({
            input: 'mcSkuSearchInput',
            dropdown: 'mcSkuSearchResults',
            dropdownMode: 'inline',
            clearOnEmpty: true,
            actionLabel: 'افزودن به سفارش',
            onSelect: (it) => {
                addMcCartItem({ sku: it.sku, name: it.full_name || it.sku, price: it.base_selling_price || it.purchase_price || 0 });
                document.getElementById('mcSkuSearchInput').value = '';
                document.getElementById('mcSkuSearchResults').innerHTML = '';
            },
        });
        attachPachinFastSearch({
            input: 'mistakeActualBarcode',
            dropdown: 'mistakeSkuSearchResults',
            actionLabel: 'انتخاب کالا',
            onSelect: (it) => {
                document.getElementById('mistakeActualBarcode').value = it.sku;
            },
        });
        attachPachinFastSearch({
            input: 's3BoxBarcodeInput',
            dropdown: 's3FastSearchResults',
            actionLabel: 'انتخاب کالا',
            onSelect: (it) => {
                document.getElementById('s3BoxBarcodeInput').value = it.sku;
                handleReturnBoxScan(it.sku);
            },
        });
        attachPachinFastSearch({
            input: 'exchSearchInput',
            dropdown: 'exchSearchResults',
            dropdownMode: 'inline',
            clearOnEmpty: true,
            actionLabel: 'تعویض به این کالا',
            onSelect: (it) => submitExchange(it.sku),
        });

        document.getElementById('btnOpenDlqModal')?.addEventListener('click', openDlqModal);
        document.getElementById('s1VendorSelect')?.addEventListener('change', loadNormalQueue);
        document.getElementById('s1BtnOpenRtsCreate')?.addEventListener('click', openRtsCreateModal);
        document.getElementById('s1RtsDateToday')?.addEventListener('change', renderRtsDatePreview);
        document.getElementById('s1RtsDateTomorrow')?.addEventListener('change', renderRtsDatePreview);
        document.getElementById('s1BtnConfirmRtsCreate')?.addEventListener('click', confirmRtsCreate);
        document.getElementById('s1BtnOpenGateScan')?.addEventListener('click', () => openGateScanModal(null));
        document.getElementById('s1GateShipmentSelect')?.addEventListener('change', renderGateShipmentDetails);
        document.getElementById('s1GateManualConfirmBtn')?.addEventListener('click', confirmGateScanManual);
        document.getElementById('s1GateScanInput')?.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                const val = normalizeDigits(e.target.value).trim();
                if (!val) return;
                e.target.value = '';
                handleGateScanInput(val);
            }
        });

        document.getElementById('s1BarcodeInput')?.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                const val = normalizeScannedBarcode(e.target.value);
                if (!val) return;
                e.target.value = '';
                handleNormalScan(val);
            }
        });
        document.getElementById('s1BtnNoBarcodeStage')?.addEventListener('click', () => {
            if (!state.selectedExpectedUnitId) {
                showToast('ابتدا یک ردیف از لیست انتظار انتخاب (هدف‌گذاری) کنید یا روی دکمه «کنار گذاشته شد» همان ردیف بزنید.', 'warning');
                return;
            }
            stageNormalUnit(state.selectedExpectedUnitId);
        });
        document.getElementById('s1BtnNoBarcodePrint')?.addEventListener('click', () => {
            if (!state.selectedExpectedUnitId) {
                showToast('ابتدا یک ردیف را از لیست انتظار هدف‌گذاری کنید.', 'warning');
                return;
            }
            handleNormalScan('', true);
        });

        document.getElementById('s2VendorFilter')?.addEventListener('change', loadExpressQueue);
        document.getElementById('s2QueueSearchInput')?.addEventListener('input', (e) => {
            state.expressQueueFilter = e.target.value || '';
            renderExpressQueue();
        });
        document.getElementById('s2SourceWarehouseSelect')?.addEventListener('change', renderActiveExpressOrder);
        document.getElementById('s1SourceWarehouseSelect')?.addEventListener('change', () => {
            if (state.selectedExpectedUnitId) selectNormalUnit(state.selectedExpectedUnitId);
        });
        document.getElementById('s3ReturnDestWarehouseSelect')?.addEventListener('change', syncReturnDestButtonLabel);

        document.getElementById('btnOpenHubSettingsModal')?.addEventListener('click', () => {
            const s = state.hubSettings || {};
            const ls = state.labelSettings || {};
            document.getElementById('hubSetReqMobManual').checked = Boolean(s.require_mobile_manual_order);
            document.getElementById('hubSetReqNbManual').checked = Boolean(s.require_neighborhood_manual_order);
            document.getElementById('hubSetReqMobPop').checked = Boolean(s.require_mobile_express_pop);
            document.getElementById('hubSetReqNbPop').checked = Boolean(s.require_neighborhood_express_pop);
            document.getElementById('hubSetUnitPrintMode').value = s.unit_barcode_print_mode || 'BIXOLON';

            document.getElementById('hubSetRollMode').value = ls.roll_mode || 'DIE_CUT';
            document.getElementById('hubSetLabelW').value = ls.label_width_mm ?? 50;
            document.getElementById('hubSetLabelH').value = ls.label_height_mm ?? 30;
            document.getElementById('hubSetPaperW').value = ls.paper_width_mm ?? 55;
            document.getElementById('hubSetShowPanel').checked = ls.show_panel_label !== false;
            document.getElementById('hubSetShowTitle').checked = ls.show_product_name !== false;
            document.getElementById('hubSetShowSku').checked = ls.show_sku !== false;
            bootstrap.Modal.getOrCreateInstance(document.getElementById('hubSettingsModal')).show();
        });

        document.getElementById('hubSettingsModalForm')?.addEventListener('submit', async (e) => {
            e.preventDefault();
            try {
                const res = await apiCall('hub_summary.php?action=save_settings', 'POST', {
                    action: 'save_settings',
                    require_mobile_manual_order: document.getElementById('hubSetReqMobManual').checked,
                    require_neighborhood_manual_order: document.getElementById('hubSetReqNbManual').checked,
                    require_mobile_express_pop: document.getElementById('hubSetReqMobPop').checked,
                    require_neighborhood_express_pop: document.getElementById('hubSetReqNbPop').checked,
                    unit_barcode_print_mode: document.getElementById('hubSetUnitPrintMode').value,
                    label_settings: {
                        roll_mode: document.getElementById('hubSetRollMode').value,
                        label_width_mm: Number(document.getElementById('hubSetLabelW').value || 50),
                        label_height_mm: Number(document.getElementById('hubSetLabelH').value || 30),
                        paper_width_mm: Number(document.getElementById('hubSetPaperW').value || 55),
                        show_panel_label: document.getElementById('hubSetShowPanel').checked,
                        show_product_name: document.getElementById('hubSetShowTitle').checked,
                        show_sku: document.getElementById('hubSetShowSku').checked,
                    },
                });
                state.hubSettings = res.settings || state.hubSettings;
                state.labelSettings = res.label_settings || state.labelSettings;
                applyHubSettingsToForms();
                bootstrap.Modal.getOrCreateInstance(document.getElementById('hubSettingsModal')).hide();
                showToast('تنظیمات با موفقیت ذخیره شد.');
            } catch (err) {
                playBuzzer();
                showToast(err.message, 'danger');
            }
        });

        document.getElementById('btnOpenHubTransferModal')?.addEventListener('click', openHubTransferModal);
        document.getElementById('hubTrfSubmitBtn')?.addEventListener('click', submitHubTransfer);
        attachPachinFastSearch({
            input: 'hubTrfSkuInput',
            dropdown: 'hubTrfFastSearchMenu',
            actionLabel: 'افزودن به انتقال',
            onSelect: (it) => {
                addHubTransferItem(it);
                document.getElementById('hubTrfSkuInput').value = '';
            },
        });
        document.getElementById('hubTrfSkuInput')?.addEventListener('keydown', async (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                const q = normalizeDigits(e.target.value).trim();
                if (!q) return;
                try {
                    const res = await apiCall(`hub_summary.php?action=sku_search&q=${encodeURIComponent(q)}&limit=5`);
                    const rows = res.items || [];
                    const exact = rows.find((r) => r.sku === q) || (rows.length === 1 ? rows[0] : null);
                    if (exact) {
                        addHubTransferItem(exact);
                        e.target.value = '';
                    }
                } catch (err) {}
            }
        });

        document.getElementById('s2BtnNoBarcodePack')?.addEventListener('click', () => {
            if (!state.selectedExpressOrder) return;
            handleExpressScan('', 'NONE', false, '', { allow_no_barcode: true });
        });
        document.getElementById('s2BasketScanInput')?.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                const val = normalizeScannedBarcode(e.target.value);
                if (!val) return;
                e.target.value = '';
                handleBasketExitCheck(val, false);
            }
        });
        document.getElementById('s2BtnBasketManualFallback')?.addEventListener('click', () => {
            handleBasketExitCheck('', true);
        });
        document.getElementById('s2BtnOpenManualOrderModal')?.addEventListener('click', openManualChannelOrderModal);
        document.getElementById('s2BtnOpenUnitHistory')?.addEventListener('click', () => {
            const actU = getOrderActionUnit(state.selectedExpressOrder);
            if (actU) openUnitHistoryModal(actU.unit_id || actU.id);
        });
        document.getElementById('s2BtnEditCrm')?.addEventListener('click', openEditCrmModal);
        document.getElementById('s2BtnPrintReceipt57')?.addEventListener('click', () => {
            if (!state.selectedExpressOrder) return;
            printStation2InitialOrderBundle(state.selectedExpressOrder);
        });
        document.getElementById('sbBtnPrintLabelsOnly')?.addEventListener('click', () => {
            printLabelsOnlyIsolated();
        });
        document.getElementById('sbBtnSendToLocalAgent')?.addEventListener('click', () => {
            sendCurrentPreviewToLocalAgent();
        });
        document.getElementById('s2EditCrmForm')?.addEventListener('submit', async (e) => {
            e.preventDefault();
            const mobCheck = validateIranianMobile(document.getElementById('s2EditCrmPhone').value, false);
            if (!mobCheck.valid) {
                playBuzzer();
                document.getElementById('s2EditCrmPhone')._validateMobile?.();
                document.getElementById('s2EditCrmPhone').focus();
                showToast(mobCheck.message, 'danger');
                return;
            }
            try {
                await apiCall('express_ops.php?action=update_crm', 'POST', {
                    unit_id: parseInt(document.getElementById('s2EditCrmUnitId').value, 10),
                    customer_name: document.getElementById('s2EditCrmName').value.trim(),
                    customer_mobile: mobCheck.normalized,
                    customer_neighborhood: document.getElementById('s2EditCrmNeighborhood').value.trim(),
                });
                bootstrap.Modal.getOrCreateInstance(document.getElementById('s2EditCrmModal')).hide();
                flashGreenSuccess();
                showToast('اطلاعات موبایل و محله مشتری در باشگاه مشتریان ذخیره شد.');
                await loadExpressQueue();
            } catch (err) {
                playBuzzer();
                showToast(err.message, 'danger');
            }
        });

        document.getElementById('manualChannelOrderForm')?.addEventListener('submit', async (e) => {
            e.preventDefault();
            if (state.mcCart.length === 0) {
                showToast('حداقل یک کالا به سفارش اضافه کنید.', 'warning');
                return;
            }
            const reqMob = Boolean(state.hubSettings?.require_mobile_manual_order);
            const reqNb = Boolean(state.hubSettings?.require_neighborhood_manual_order);
            const mobCheck = validateIranianMobile(document.getElementById('mcCustomerMobile').value, !reqMob);
            if (!mobCheck.valid) {
                playBuzzer();
                document.getElementById('mcCustomerMobile')._validateMobile?.();
                document.getElementById('mcCustomerMobile').focus();
                showToast(mobCheck.message, 'danger');
                return;
            }
            const neighborhood = (document.getElementById('mcCustomerNeighborhood')?.value || '').trim();
            if (reqNb && neighborhood === '') {
                playBuzzer();
                document.getElementById('mcCustomerNeighborhood')?.focus();
                showToast('ثبت منطقه / محله طبق تنظیمات سیستم الزامی است.', 'danger');
                return;
            }
            const wantPrint = document.getElementById('mcPrintReceipt').checked;
            const srcWh = document.getElementById('mcSourceWarehouseSelect')?.value || '';
            try {
                const res = await apiCall('channels_ops.php?action=create_order', 'POST', {
                    channel_code: document.getElementById('mcChannelCode').value,
                    external_order_number: normalizeDigits(document.getElementById('mcOrderNum').value).trim(),
                    customer_name: document.getElementById('mcCustomerName').value.trim(),
                    customer_mobile: mobCheck.normalized,
                    customer_neighborhood: neighborhood,
                    purchase_method: document.getElementById('mcPurchaseMethod').value,
                    source_location_id: srcWh ? parseInt(srcWh, 10) : null,
                    print_receipt: wantPrint,
                    skip_print_queue: isSandboxMode,
                    items: state.mcCart.map((it) => ({ sku: it.sku, qty: it.qty, unit_price: it.unit_price })),
                    actor_id: currentUserId,
                    actor_username: currentUsername,
                });
                bootstrap.Modal.getOrCreateInstance(document.getElementById('manualChannelOrderModal')).hide();
                flashGreenSuccess();
                showToast(`سفارش #${res.manual_order?.order_number} ثبت و موجودی کسر شد.`);
                if (wantPrint && res.receipt_payload) {
                    showStation2ReceiptAndLabelsPreview(res.receipt_payload, res.unit_labels || [], res.print_mode || 'BIXOLON');
                }
                await refreshHubSummary();
                await loadExpressQueue();
            } catch (err) {
                playBuzzer();
                showToast(err.message, 'danger');
            }
        });
        document.getElementById('s3BtnNoBarcodeReturn')?.addEventListener('click', () => submitReturnDisposition('SALABLE', false, true));
        document.getElementById('s3McSearchInput')?.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                loadMultiChannelOrders();
            }
        });
        document.getElementById('s3McChannelFilter')?.addEventListener('change', loadMultiChannelOrders);

        if (isSandboxMode) {
            document.getElementById('sbBtnInitReset')?.addEventListener('click', sandboxInitOrReset);
            document.getElementById('sbBtnSeedScenarios')?.addEventListener('click', sandboxSeedScenarios);
            document.getElementById('sbBtnSpawnOrder')?.addEventListener('click', () => sandboxSpawnOrder('express'));
            document.getElementById('sbBtnUnlock24h')?.addEventListener('click', sandboxUnlock24h);
        }
        document.getElementById('s2BarcodeInput')?.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                const val = normalizeScannedBarcode(e.target.value);
                if (!val) return;
                e.target.value = '';
                handleExpressScan(val);
            }
        });
        document.getElementById('s2PopInput')?.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                handleVerifyPop();
            }
        });
        document.getElementById('s2BtnVerifyPop')?.addEventListener('click', handleVerifyPop);
        document.getElementById('s2BtnDirectHandover')?.addEventListener('click', handleVerifyPop);
        document.getElementById('s2BtnApproveSnappExpress')?.addEventListener('click', async () => {
            const o = state.selectedExpressOrder;
            if (!o) return;
            const btn = document.getElementById('s2BtnApproveSnappExpress');
            if (btn) btn.disabled = true;
            try {
                const res = await apiCall('express_ops.php?action=approve_express', 'POST', {
                    unit_id: o.unit_id,
                    order_number: o.order_number,
                    actor_id: currentUserId,
                    actor_username: currentUsername,
                });
                flashGreenSuccess();
                showToast(res.message || 'سفارش با موفقیت در اسنپ تایید شد.', 'success');
                o.needs_snapp_confirm = false;
                o.snapp_status = 'approved';
                o.snapp_approved_at = res.snapp_approved_at || new Date().toISOString();
                if (btn) btn.classList.add('d-none');
                await loadExpressQueue();
            } catch (err) {
                playBuzzer();
                showToast(err.message, 'danger');
            } finally {
                if (btn) btn.disabled = false;
            }
        });

        document.getElementById('supervisorPinForm')?.addEventListener('submit', async (e) => {
            e.preventDefault();
            const pin = document.getElementById('supPinInput').value;
            if (!state.flashContext) return;
            bootstrap.Modal.getOrCreateInstance(document.getElementById('supervisorPinModal')).hide();
            await handleExpressScan(state.flashContext.barcode, 'AGREED', true, pin);
        });

        document.getElementById('mistakeFixForm')?.addEventListener('submit', async (e) => {
            e.preventDefault();
            const targetUnitId = parseInt(document.getElementById('mistakeUnitId').value, 10);
            const modeVal = document.getElementById('mistakeMode')?.value || 'swap';
            const actualCode = normalizeScannedBarcode(document.getElementById('mistakeActualBarcode').value);
            try {
                await apiCall('express_ops.php?action=correct_mistake', 'POST', {
                    unit_id: targetUnitId,
                    actual_shipped_barcode: actualCode,
                    substitution_type: modeVal === 'mistake' ? 'MISTAKE' : 'AGREED',
                    note: document.getElementById('mistakeNote').value.trim(),
                    actor_id: currentUserId,
                });
                bootstrap.Modal.getOrCreateInstance(document.getElementById('mistakeFixModal')).hide();
                flashGreenSuccess();
                showToast(modeVal === 'mistake' ? 'اشتباه سهوی در دفترکل اصلاح شد.' : `تعویض کالا با ${actualCode} انجام و موجودی‌ها / STG-1 به‌روزرسانی شدند.`, 'success');
                const prevOrderUid = state.selectedExpressOrder?.unit_id || targetUnitId;
                await refreshHubSummary();
                await loadExpressQueue();
                selectExpressOrder(prevOrderUid, targetUnitId);
            } catch (err) {
                playBuzzer();
                showToast(err.message, 'danger');
            }
        });

        document.getElementById('s3VendorSelect')?.addEventListener('change', loadReturnsQueue);
        document.getElementById('s3LookupInput')?.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                const val = normalizeDigits(e.target.value).trim();
                if (val) handleReturnLookup(val);
            }
        });
        document.getElementById('s3BoxBarcodeInput')?.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                const val = normalizeScannedBarcode(e.target.value);
                if (val && state.scannedReturnBoxBarcode !== val) {
                    handleReturnBoxScan(val);
                } else if (state.selectedReturnUnit) {
                    submitReturnDisposition('SALABLE', false);
                }
            }
        });
        document.getElementById('s3BtnOkW1')?.addEventListener('click', () => submitReturnDisposition('SALABLE', false));
        document.getElementById('s3BtnDamaged')?.addEventListener('click', () => submitReturnDisposition('DAMAGED', false));
        document.getElementById('s3BtnQuarantine')?.addEventListener('click', () => submitReturnDisposition('QUARANTINE', true));
        document.getElementById('s3BtnCloseBatchLost')?.addEventListener('click', closeReturnBatchLost);
        document.getElementById('s3BtnConfirmCloseBatch')?.addEventListener('click', confirmCloseReturnBatchLost);

        document.getElementById('s3AgreedPezhvakReturn')?.addEventListener('change', (e) => {
            const feeCb = document.getElementById('s3RefundPezhvakFee');
            document.getElementById('s3PezhvakGuardNote')?.classList.add('d-none');
            if (feeCb) {
                feeCb.disabled = !e.target.checked;
                if (!e.target.checked) feeCb.checked = false;
            }
        });

        document.getElementById('s3DeclareReturnForm')?.addEventListener('submit', async (e) => {
            e.preventDefault();
            try {
                await apiCall('returns_ops.php?action=declare_in_transit', 'POST', {
                    unit_id: parseInt(document.getElementById('s3DeclUnitId').value, 10),
                    return_shipping_method: document.getElementById('s3DeclMethod').value,
                    return_tracking_code: normalizeDigits(document.getElementById('s3DeclTracking').value).trim(),
                    note: document.getElementById('s3DeclNote').value.trim(),
                    actor_id: currentUserId,
                    actor_username: currentUsername,
                });
                bootstrap.Modal.getOrCreateInstance(document.getElementById('s3DeclareReturnModal')).hide();
                flashGreenSuccess();
                showToast('سفارش در وضعیت «در مسیر برگشت» ثبت و به صف انتظار مرجوعی اضافه شد (بدون تغییر موجودی).');
                await refreshHubSummary();
                await loadReturnsQueue();
                await loadMultiChannelOrders();
            } catch (err) {
                playBuzzer();
                showToast(err.message, 'danger');
            }
        });

        document.getElementById('s3EditInTransitForm')?.addEventListener('submit', async (e) => {
            e.preventDefault();
            try {
                await apiCall('returns_ops.php?action=update_in_transit', 'POST', {
                    unit_id: parseInt(document.getElementById('s3EditItUnitId').value, 10),
                    return_shipping_method: document.getElementById('s3EditItMethod').value,
                    return_tracking_code: normalizeDigits(document.getElementById('s3EditItTracking').value).trim(),
                    note: document.getElementById('s3EditItNote').value.trim(),
                    actor_id: currentUserId,
                    actor_username: currentUsername,
                });
                bootstrap.Modal.getOrCreateInstance(document.getElementById('s3EditInTransitModal')).hide();
                flashGreenSuccess();
                showToast('کد رهگیری و یادداشت مرجوعی بروزرسانی شد.');
                await loadReturnsQueue();
            } catch (err) {
                playBuzzer();
                showToast(err.message, 'danger');
            }
        });

        document.getElementById('s3CancelReturnForm')?.addEventListener('submit', async (e) => {
            e.preventDefault();
            try {
                await apiCall('returns_ops.php?action=cancel_in_transit', 'POST', {
                    unit_id: parseInt(document.getElementById('s3CancelItUnitId').value, 10),
                    reason: document.getElementById('s3CancelItReason').value.trim(),
                    actor_id: currentUserId,
                    actor_username: currentUsername,
                });
                bootstrap.Modal.getOrCreateInstance(document.getElementById('s3CancelReturnModal')).hide();
                flashGreenSuccess();
                showToast('انصراف از مرجوعی ثبت و سفارش به وضعیت قبلی بازگردانده شد (بدون تغییر موجودی).');
                await refreshHubSummary();
                await loadReturnsQueue();
                await loadMultiChannelOrders();
            } catch (err) {
                playBuzzer();
                showToast(err.message, 'danger');
            }
        });

        document.getElementById('s4VendorSelect')?.addEventListener('change', loadClaimsDashboard);
        document.getElementById('s4BtnSaveConfig')?.addEventListener('click', saveFbsConfig);
        document.getElementById('s4BtnPromoteGrace')?.addEventListener('click', promoteGraceExpired);
        document.getElementById('s4BtnOpenCutover')?.addEventListener('click', () => {
            bootstrap.Modal.getOrCreateInstance(document.getElementById('fbsCutoverModal')).show();
        });
        document.getElementById('s4BtnCutoverDryRun')?.addEventListener('click', () => runFbsCutover(true));
        document.getElementById('s4BtnCutoverApply')?.addEventListener('click', () => {
            document.getElementById('s4CutoverStep1Check').checked = false;
            document.getElementById('s4CutoverStep2Input').value = '';
            document.getElementById('s4BtnCutoverFinalExecute').disabled = true;
            bootstrap.Modal.getOrCreateInstance(document.getElementById('s4CutoverConfirmModal')).show();
        });
        const updateCutoverConfirmGate = () => {
            const c1 = document.getElementById('s4CutoverStep1Check')?.checked;
            const c2 = (document.getElementById('s4CutoverStep2Input')?.value || '').trim() === 'تثبیت';
            const btn = document.getElementById('s4BtnCutoverFinalExecute');
            if (btn) btn.disabled = !(c1 && c2);
        };
        document.getElementById('s4CutoverStep1Check')?.addEventListener('change', updateCutoverConfirmGate);
        document.getElementById('s4CutoverStep2Input')?.addEventListener('input', updateCutoverConfirmGate);
        document.getElementById('s4BtnCutoverFinalExecute')?.addEventListener('click', () => runFbsCutover(false));

        // Global F1-F4 & ESC keyboard-wedge shortcuts
        document.addEventListener('keydown', (e) => {
            if (['F1', 'F2', 'F3', 'F4'].includes(e.key)) {
                e.preventDefault();
            }
            if (e.key === 'Escape') {
                if (state.flashMode) {
                    dismissFlash();
                    return;
                }
            }
            if (state.flashMode === 'EXPRESS_SIZE_MISMATCH') {
                if (e.key === 'F1') { dismissFlash(); return; }
                if (e.key === 'F2') { submitExpressSubstitution('AGREED'); return; }
                if (e.key === 'F3') { submitExpressSubstitution('STOCKOUT'); return; }
            }
            if (state.activeStation === 'returns' && state.selectedReturnUnit && !state.flashMode) {
                if (e.key === 'F3') { submitReturnDisposition('DAMAGED', false); return; }
                if (e.key === 'F4') { submitReturnDisposition('QUARANTINE', true); return; }
            }
        });
    });

    // =========================================================================
    // PHASE 6 HELPERS: FREE SUBSTITUTION, MULTI-CHANNEL ORDERS, HISTORY, RETURNS
    // =========================================================================

    async function applyFreeSubstitution(sku, substitutionType) {
        await handleExpressScan(sku, substitutionType, false, '', { free_substitution: true });
        const inp = document.getElementById('s2FreeSubSearchInput');
        if (inp) inp.value = '';
        const resBox = document.getElementById('s2FreeSubResults');
        if (resBox) resBox.innerHTML = '';
    }

    function openManualChannelOrderModal() {
        state.mcCart = [];
        document.getElementById('mcOrderNum').value = '';
        document.getElementById('mcCustomerName').value = '';
        const mobEl = document.getElementById('mcCustomerMobile');
        mobEl.value = '';
        mobEl.classList.remove('is-invalid', 'is-valid');
        document.getElementById('mcCustomerMobileErr')?.classList.add('d-none');
        const nbEl = document.getElementById('mcCustomerNeighborhood');
        if (nbEl) nbEl.value = '';
        document.getElementById('mcSkuSearchInput').value = '';
        document.getElementById('mcSkuSearchResults').innerHTML = '';
        renderMcCart();
        bootstrap.Modal.getOrCreateInstance(document.getElementById('manualChannelOrderModal')).show();
    }

    function addMcCartItem(item) {
        const existing = state.mcCart.find((x) => x.sku === item.sku);
        if (existing) {
            existing.qty += 1;
        } else {
            state.mcCart.push({ sku: item.sku, name: item.name, qty: 1, unit_price: Number(item.price || 0) });
        }
        renderMcCart();
    }

    function removeMcCartItem(idx) {
        state.mcCart.splice(idx, 1);
        renderMcCart();
    }

    function renderMcCart() {
        const tbody = document.getElementById('mcSelectedItemsBody');
        if (!tbody) return;
        const showPrices = !cfg.rbac || cfg.rbac.showPrices !== false;
        const colSpan = showPrices ? 5 : 4;
        tbody.innerHTML = state.mcCart.length === 0
            ? `<tr><td colspan="${colSpan}" class="text-center text-muted small py-2">کالایی انتخاب نشده است.</td></tr>`
            : state.mcCart.map((it, idx) => `
                <tr>
                    <td class="font-monospace small">${esc(it.sku)}</td>
                    <td class="small">${esc(it.name)}</td>
                    <td><input type="number" min="1" class="form-control form-control-sm" style="width:65px" value="${it.qty}" onchange="OpsHub.updateMcQty(${idx}, this.value)"></td>
                    ${showPrices ? `<td><input type="number" min="0" class="form-control form-control-sm" style="width:100px" value="${it.unit_price}" onchange="OpsHub.updateMcPrice(${idx}, this.value)"></td>` : ''}
                    <td><button type="button" class="btn btn-xs btn-outline-danger" onclick="OpsHub.removeMcCartItem(${idx})">حذف</button></td>
                </tr>
            `).join('');
    }
    function updateMcQty(idx, val) { if (state.mcCart[idx]) state.mcCart[idx].qty = Math.max(1, parseInt(val, 10) || 1); }
    function updateMcPrice(idx, val) { if (state.mcCart[idx]) state.mcCart[idx].unit_price = Math.max(0, Number(val) || 0); }

    async function openUnitHistoryModal(unitId) {
        const modalEl = document.getElementById('unitHistoryModal');
        const bodyEl = document.getElementById('unitHistoryModalBody');
        bodyEl.innerHTML = 'در حال بارگذاری تاریخچه...';
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
        try {
            const res = await apiCall(`express_ops.php?action=unit_history&unit_id=${encodeURIComponent(unitId)}`);
            const logs = res.history || [];
            bodyEl.innerHTML = logs.length === 0
                ? '<div class="text-muted">لاگی یافت نشد.</div>'
                : `<table class="table table-sm table-striped">
                    <thead><tr><th>زمان</th><th>کاربر</th><th>تغییر وضعیت</th><th>منبع</th><th>توضیح</th></tr></thead>
                    <tbody>
                        ${logs.map((l) => `
                            <tr>
                                <td class="small" dir="ltr">${esc(fmtShamsiDateTime(l.created_at))}</td>
                                <td><span class="badge bg-dark">${esc(l.actor_username || 'system')}</span>${l.external_actor_code ? ` <small>(برلیان:${esc(l.external_actor_code)})</small>` : ''}</td>
                                <td class="small">${esc(l.from_state || '-')} ← <strong>${esc(l.to_state)}</strong></td>
                                <td class="small">${esc(l.trigger_source)}</td>
                                <td class="small">${esc(l.note || '')}</td>
                            </tr>
                        `).join('')}
                    </tbody>
                </table>`;
        } catch (err) {
            bodyEl.innerHTML = `<div class="alert alert-danger">${esc(err.message)}</div>`;
        }
    }

    async function loadMultiChannelOrders() {
        const q = document.getElementById('s3McSearchInput')?.value.trim() || '';
        const ch = document.getElementById('s3McChannelFilter')?.value || '';
        const tbody = document.getElementById('s3McOrdersTableBody');
        if (!tbody) return;
        try {
            const res = await apiCall(`returns_ops.php?action=recent_orders&q=${encodeURIComponent(q)}&channel_code=${encodeURIComponent(ch)}&limit=40`);
            const items = res.items || [];
            state.mcOrders = items;
            tbody.innerHTML = items.length === 0
                ? '<tr><td colspan="6" class="text-center text-muted py-3">سفارشی یافت نشد.</td></tr>'
                : items.map((r) => `
                    <tr>
                        <td>${thumbTag(r.image_url, 36)}</td>
                        <td>
                            <div class="fw-bold font-monospace">#${esc(r.order_number)}</div>
                            <span class="badge bg-info text-dark">${esc(r.channel_label || r.channel_code || r.channel)}</span>
                        </td>
                        <td class="small">
                            <div>${esc(r.customer_name || '-')}</div>
                            <div class="text-muted" dir="ltr">${esc(r.customer_mobile || '')}</div>
                            ${r.customer_neighborhood ? `<div class="text-muted small">${esc(r.customer_neighborhood)}</div>` : ''}
                        </td>
                        <td class="small">
                            <div>${esc(r.shipped_name || r.ordered_name || r.ordered_sku)}</div>
                            <span class="font-monospace">${esc(r.shipped_sku || r.ordered_sku)}</span> (سایز ${esc(r.shipped_size || r.ordered_size || '-')})
                        </td>
                        <td class="small">
                            <span class="badge bg-secondary">${esc(stateLabelFa(r.state))}</span>
                            <div class="text-muted">کاربر: ${esc(r.last_actor_username || r.order_actor_username || '-')}</div>
                        </td>
                        <td class="text-nowrap">
                            <div class="oms-row-actions d-inline-flex align-items-center gap-1">
                                ${['PICKED_AND_PACKED', 'IN_TRANSIT_TO_SNAPP', 'WITH_COURIER', 'DELIVERED', 'HANDOVER_PENDING_VERIFICATION', 'FBS_SOLD'].includes(r.state) ? `
                                    <button type="button" class="btn btn-xs btn-warning text-dark fw-bold text-nowrap" onclick="OpsHub.openDeclareReturnModal(${r.unit_id})" data-bs-toggle="tooltip" title="ثبت سفارش در لیست انتظار مرجوعی (در مسیر برگشت)">
                                        <i class="bi bi-truck"></i> در مسیر
                                    </button>
                                ` : ''}
                                <div class="dropdown d-inline-block">
                                    <button type="button" class="btn btn-xs btn-outline-primary dropdown-toggle fw-bold" data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' aria-expanded="false">
                                        عملیات
                                    </button>
                                    <ul class="dropdown-menu dropdown-menu-end shadow-sm">
                                        <li><a class="dropdown-item small fw-bold text-success" href="#" onclick="event.preventDefault(); OpsHub.processMcAction(${r.unit_id}, 'RETURN')"><i class="bi bi-box-arrow-in-down me-1"></i> مرجوعی سالم به انبار</a></li>
                                        <li><a class="dropdown-item small fw-bold text-primary" href="#" onclick="event.preventDefault(); OpsHub.openExchangeModal(${r.unit_id})"><i class="bi bi-arrow-left-right me-1"></i> تعویض کالا</a></li>
                                        <li><a class="dropdown-item small fw-bold text-danger" href="#" onclick="event.preventDefault(); OpsHub.processMcAction(${r.unit_id}, 'CANCEL')"><i class="bi bi-x-circle me-1"></i> کنسلی سفارش</a></li>
                                        <li><hr class="dropdown-divider my-1"></li>
                                        <li><a class="dropdown-item small" href="#" onclick="event.preventDefault(); OpsHub.openUnitHistoryModal(${r.unit_id})"><i class="bi bi-clock-history me-1"></i> تاریخچه عملیات</a></li>
                                    </ul>
                                </div>
                            </div>
                        </td>
                    </tr>
                `).join('');
            initTooltips(tbody);
        } catch (err) {
            showToast(err.message, 'danger');
        }
    }

    async function processMcAction(unitId, actionType) {
        const label = actionType === 'CANCEL' ? 'کنسلی و برگشت به انبار منتخب' : 'ثبت مرجوعی سالم به انبار منتخب';
        const whOpts = (state.warehouses || []).map((w) => ({ value: String(w.id), label: `${w.name || w.code} (${w.code})` }));
        const dlg = await openActionModal({
            title: label,
            message: `آیا مطمئن هستید که ${label} انجام شود؟`,
            headerClass: actionType === 'CANCEL' ? 'bg-danger text-white' : 'bg-success text-white',
            submitLabel: 'تایید و ثبت موجودی',
            submitClass: actionType === 'CANCEL' ? 'btn-danger' : 'btn-success',
            fields: [
                ...(whOpts.length > 0 ? [{ name: 'destination_location_id', label: 'انبار مقصد', type: 'select', options: whOpts, defaultValue: whOpts[0].value }] : []),
                { name: 'note', label: 'توضیح (اختیاری)', type: 'text', defaultValue: label },
            ],
        });
        if (!dlg.confirmed) return;
        try {
            await apiCall('returns_ops.php?action=multi_channel_process', 'POST', {
                unit_id: unitId,
                action_type: actionType,
                condition: 'SALABLE',
                destination_location_id: dlg.values.destination_location_id ? parseInt(dlg.values.destination_location_id, 10) : null,
                note: dlg.values.note || label,
                is_manager: Boolean(cfg.isManager),
                actor_id: currentUserId,
                actor_username: currentUsername,
            });
            flashGreenSuccess();
            showToast(`${label} با موفقیت انجام شد.`);
            await refreshHubSummary();
            await loadMultiChannelOrders();
            await loadReturnsQueue();
        } catch (err) {
            playBuzzer();
            showToast(err.message, 'danger');
        }
    }

    function openExchangeModal(unitId) {
        const u = state.mcOrders.find((x) => x.unit_id === unitId);
        document.getElementById('exchUnitId').value = unitId;
        document.getElementById('exchOrderInfo').textContent = u
            ? `سفارش #${u.order_number} (${u.channel_label || u.channel}) — کالای فعلی: ${u.shipped_sku || u.ordered_sku} (سایز ${u.shipped_size || u.ordered_size || '-'})`
            : `واحد #${unitId}`;
        document.getElementById('exchSearchInput').value = '';
        document.getElementById('exchSearchResults').innerHTML = '';
        bootstrap.Modal.getOrCreateInstance(document.getElementById('multiChannelExchangeModal')).show();
    }

    async function submitExchange(exchangeSku) {
        const unitId = parseInt(document.getElementById('exchUnitId').value, 10);
        const condition = document.getElementById('exchCondition').value;
        const destWhId = document.getElementById('exchReturnDestLoc')?.value || '';
        const note = document.getElementById('exchNote').value.trim();
        try {
            await apiCall('returns_ops.php?action=multi_channel_process', 'POST', {
                unit_id: unitId,
                action_type: 'EXCHANGE',
                condition,
                destination_location_id: (condition === 'SALABLE' && destWhId) ? parseInt(destWhId, 10) : null,
                exchange_sku: exchangeSku,
                substitution_type: 'AGREED',
                note,
                is_manager: Boolean(cfg.isManager),
                actor_id: currentUserId,
                actor_username: currentUsername,
            });
            bootstrap.Modal.getOrCreateInstance(document.getElementById('multiChannelExchangeModal')).hide();
            flashGreenSuccess();
            showToast(`تعویض با ${exchangeSku} ثبت و موجودی‌ها بروزرسانی شدند.`);
            await refreshHubSummary();
            await loadMultiChannelOrders();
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

    function renderReceipt57Html(slip) {
        const ps = state.printSettings || {};
        const itemsHtml = (slip.items || []).map((it) => {
            const pName = String(it.product_name || '').trim();
            const skuVal = String(it.sku || '').trim();
            const sameSku = pName !== '' && skuVal !== '' && pName.toLowerCase() === skuVal.toLowerCase();
            return `
            <div class="border-bottom py-2" style="margin-bottom:4px;">
                <div class="fw-bold text-dark mb-1" style="line-height:1.5; unicode-bidi:plaintext;">${esc(pName || skuVal)}</div>
                <div class="d-flex justify-content-between font-monospace small fw-bold text-dark">
                    <span>${sameSku ? '' : esc(skuVal)}</span>
                    <span>سایز: ${esc(it.size || '-')} × ${esc(it.quantity || 1)}</span>
                </div>
                ${it.location_code ? `<div class="small fw-bold text-dark mt-1">انبار: ${esc(it.location_code)}</div>` : ''}
            </div>
        `;
        }).join('');

        const promoEnabled = ps.receipt_promo_enabled !== false;
        const promoText = String(ps.receipt_promo_text || '').trim();
        const promoPhone = String(ps.receipt_promo_phone || '').trim();
        const showPromo = promoEnabled && !isSnappWarehouseOrNormalSlip(slip) && (promoText !== '' || promoPhone !== '');
        const promoHtml = showPromo ? `
            <div class="border-top mt-2 pt-2 text-center" style="border-top-style:dashed !important; unicode-bidi:plaintext;">
                ${promoText ? `<div class="small text-dark mb-1" style="line-height:1.55;">${esc(promoText)}</div>` : ''}
                ${promoPhone ? `<div class="small fw-bold text-dark">${esc(promoPhone)}</div>` : ''}
            </div>
        ` : '';

        const headerTitle = isSnappWarehouseOrNormalSlip(slip)
            ? 'برگه جمع‌آوری انبار (داخلی — در بسته نگذارید)'
            : esc(ps.receipt_header_title || 'پاچین — فیش ۵۷mm');

        return `
            <div class="text-center border-bottom pb-2 mb-2" style="unicode-bidi:plaintext;">
                <div class="fw-bold fs-6 text-dark mb-1">${headerTitle}</div>
                <div class="badge bg-dark text-white">${esc(slip.channel_name || 'اسنپ‌شاپ')} | ${esc(slip.delivery_type || '')}</div>
                <div class="font-monospace fw-bold text-dark mt-1">#${esc(slip.order_id)}</div>
                <div class="fw-bold small text-dark mt-1" style="unicode-bidi:plaintext;">${esc(slip.buyer_name || '')} ${slip.buyer_phone ? `(${esc(slip.buyer_phone)})` : ''}</div>
                ${slip.buyer_neighborhood ? `<div class="small fw-bold text-dark">محله: ${esc(slip.buyer_neighborhood)}</div>` : ''}
                ${slip.biker_name ? `<div class="small fw-bold text-dark">پیک: ${esc(slip.biker_name)}</div>` : ''}
                <div class="small fw-bold text-dark">${esc(fmtShamsiDateTime(slip.order_date))}</div>
            </div>
            ${itemsHtml}
            ${promoHtml}
            <div class="text-center small fw-bold text-dark mt-2">${isSandboxMode ? '--- پیش‌نمایش آموزشی (بدون ارسال به صف واقعی) ---' : '--- نسخه چاپ مجزای ۵۷mm ---'}</div>
        `;
    }

    function buildSingleLabelHtml(lbl, svgId = null) {
        return `
            <div class="label-card text-center border border-dark rounded p-2 mb-2 bg-white text-dark" style="width: 100%; max-width: 220px; page-break-after: always; color:#000; font-weight:700;">
                <div class="fw-bold text-dark" style="font-size:13px;">${esc(lbl.customer_name || lbl.panel_label || 'مشتری')}</div>
                <div class="d-flex justify-content-between small border-bottom pb-1 mb-1 fw-bold text-dark">
                    <span class="font-monospace fw-bold">#${esc(lbl.order_number || '-')}</span>
                    <span class="badge bg-dark text-white">${esc(lbl.counter_fa || lbl.counter_label || '')}</span>
                </div>
                <div class="fw-bold small text-dark mb-1">${esc(lbl.model_color_size || lbl.product_name || lbl.sku)}</div>
                ${svgId
                    ? `<svg id="${svgId}" class="w-100" style="max-height:48px;"></svg>`
                    : `<div class="my-1 p-1 bg-light border font-monospace fw-bold">||| ${esc(lbl.barcode)} |||</div>`}
                <div class="font-monospace small fw-bold text-dark">${esc(lbl.barcode)}</div>
            </div>
        `;
    }

    async function sendCurrentPreviewToLocalAgent() {
        const payload = state.lastPreviewPayload;
        if (!payload) {
            showToast('موردی برای ارسال به صف چاپ یافت نشد.', 'warning');
            return;
        }
        const btn = document.getElementById('sbBtnSendToLocalAgent');
        if (btn) btn.disabled = true;
        try {
            let sentCount = 0;
            const postQueue = async (body) => {
                const res = await fetch(`${apiBase}/print_queue.php`, {
                    method: 'POST',
                    headers: buildPrintQueueHeaders(),
                    body: JSON.stringify({ action: 'enqueue', ...body }),
                });
                const data = await res.json().catch(() => ({ success: false }));
                if (!res.ok || !data.success) {
                    throw new Error(data.message || `خطا در ارسال به صف چاپ (HTTP ${res.status})`);
                }
                sentCount++;
            };

            if (payload.slip) {
                await postQueue({
                    print_type: 'ORDER_RECEIPT',
                    order_id: String(payload.slip.order_id || ''),
                    order_number: String(payload.slip.order_id || ''),
                    channel_name: payload.slip.channel_name || 'اسنپ‌شاپ',
                    delivery_type: payload.slip.delivery_type || 'EXPRESS',
                    is_express: (payload.slip.is_express || String(payload.slip.delivery_type || '').toUpperCase() === 'EXPRESS') ? 1 : 0,
                    buyer_name: payload.slip.buyer_name || 'مشتری',
                    buyer_phone: payload.slip.buyer_phone || '',
                    buyer_address: payload.slip.buyer_neighborhood ? `محله: ${payload.slip.buyer_neighborhood}` : '',
                    order_date: payload.slip.order_date || '',
                    items: payload.slip.items || [],
                });
            }
            if (Array.isArray(payload.unitLabels) && payload.unitLabels.length > 0) {
                await postQueue({
                    print_type: 'WAREHOUSE_LABEL',
                    order_id: String(payload.slip?.order_id || payload.unitLabels[0].order_number || ''),
                    snapp_order_number: String(payload.slip?.order_id || payload.unitLabels[0].order_number || ''),
                    buyer_name: payload.unitLabels[0].customer_name || 'مشتری',
                    product_name: payload.unitLabels[0].product_name || payload.unitLabels[0].sku,
                    sku: payload.unitLabels[0].sku || '',
                    panel_label: payload.unitLabels[0].customer_name || 'پچین',
                    labels: payload.unitLabels,
                });
            } else if (payload.lbl) {
                await postQueue({
                    print_type: 'WAREHOUSE_LABEL',
                    order_id: String(payload.lbl.order_number || ''),
                    snapp_order_number: String(payload.lbl.order_number || ''),
                    buyer_name: payload.lbl.panel_label || 'اسنپ‌شاپ',
                    product_name: payload.lbl.product_name || payload.lbl.sku,
                    sku: payload.lbl.sku || '',
                    panel_label: payload.lbl.panel_label || 'اسنپ‌شاپ',
                    labels: [payload.lbl],
                });
            }
            playDing();
            showToast(`با موفقیت در صف پرینتر ایجنت محلی ثبت شد (${sentCount} مورد).`);
        } catch (err) {
            playBuzzer();
            showToast(err.message, 'danger');
        } finally {
            if (btn) btn.disabled = false;
        }
    }

    function openHubTransferModal() {
        state.hubTransferCart = [];
        const srcEl = document.getElementById('hubTrfSourceLoc');
        const dstEl = document.getElementById('hubTrfDestLoc');
        const list = state.warehouses || [];
        const opts = list.map((w) => `<option value="${w.id}">${esc((w.name || w.code) + ' (' + w.code + ')')}</option>`).join('');
        if (srcEl) srcEl.innerHTML = opts;
        if (dstEl) {
            dstEl.innerHTML = opts;
            if (list.length > 1) dstEl.selectedIndex = 1;
        }
        document.getElementById('hubTrfSkuInput').value = '';
        document.getElementById('hubTrfNote').value = '';
        renderHubTransferCart();
        bootstrap.Modal.getOrCreateInstance(document.getElementById('hubTransferModal')).show();
    }

    function addHubTransferItem(row) {
        const ex = state.hubTransferCart.find((x) => x.sku === row.sku);
        if (ex) {
            ex.qty += 1;
            ex.warehouse_stocks = row.warehouse_stocks || ex.warehouse_stocks;
        } else {
            state.hubTransferCart.push({
                sku: row.sku,
                full_name: row.full_name || row.sku,
                warehouse_stocks: row.warehouse_stocks || [],
                qty: 1,
                item_note: '',
            });
        }
        renderHubTransferCart();
    }

    function renderHubTransferCart() {
        const tbody = document.getElementById('hubTrfBasketBody');
        if (!tbody) return;
        const srcId = Number(document.getElementById('hubTrfSourceLoc')?.value || 0);
        if (!state.hubTransferCart.length) {
            tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-3">هنوز کالایی اضافه نشده است.</td></tr>';
            return;
        }
        tbody.innerHTML = state.hubTransferCart.map((it, idx) => `
            <tr>
                <td class="small fw-bold">${esc(it.full_name)}</td>
                <td class="font-monospace small">${esc(it.sku)}</td>
                <td>${renderWarehouseStockBadges(it.warehouse_stocks, srcId)}</td>
                <td><input type="number" min="1" class="form-control form-control-sm text-center fw-bold" value="${it.qty}" onchange="OpsHub.updateHubTrfQty(${idx}, this.value)"></td>
                <td><input type="text" class="form-control form-control-sm" value="${esc(it.item_note)}" onchange="OpsHub.updateHubTrfNote(${idx}, this.value)" placeholder="یادداشت..."></td>
                <td><button type="button" class="btn btn-xs btn-outline-danger" onclick="OpsHub.removeHubTrfItem(${idx})"><i class="bi bi-trash"></i></button></td>
            </tr>
        `).join('');
    }

    function updateHubTrfQty(idx, val) { if (state.hubTransferCart[idx]) state.hubTransferCart[idx].qty = Math.max(1, parseInt(val, 10) || 1); }
    function updateHubTrfNote(idx, val) { if (state.hubTransferCart[idx]) state.hubTransferCart[idx].item_note = val; }
    function removeHubTrfItem(idx) { state.hubTransferCart.splice(idx, 1); renderHubTransferCart(); }

    async function submitHubTransfer() {
        const srcId = Number(document.getElementById('hubTrfSourceLoc').value || 0);
        const dstId = Number(document.getElementById('hubTrfDestLoc').value || 0);
        if (!srcId || !dstId || srcId === dstId) {
            showToast('انبار مبدا و مقصد نمی‌توانند یکسان باشند.', 'danger');
            return;
        }
        if (!state.hubTransferCart.length) {
            showToast('حداقل یک کالا اضافه کنید.', 'warning');
            return;
        }
        const btn = document.getElementById('hubTrfSubmitBtn');
        btn.disabled = true;
        try {
            const res = await apiCall('transfers_ops.php?action=execute', 'POST', {
                action: 'execute',
                from_location_id: srcId,
                to_location_id: dstId,
                note: document.getElementById('hubTrfNote').value.trim(),
                items: state.hubTransferCart.map((it) => ({ sku: it.sku, qty: it.qty, item_note: it.item_note })),
                actor_id: currentUserId,
                actor_username: currentUsername,
            });
            bootstrap.Modal.getOrCreateInstance(document.getElementById('hubTransferModal')).hide();
            flashGreenSuccess();
            showToast(`سند انتقال ${res.transfer?.transfer_number || ''} با موفقیت ثبت شد.`);
            await refreshHubSummary();
        } catch (err) {
            playBuzzer();
            showToast(err.message, 'danger');
        } finally {
            btn.disabled = false;
        }
    }

    function showStation2ReceiptAndLabelsPreview(slip, unitLabels = [], printMode = 'BIXOLON') {
        const titleEl = document.getElementById('sbPrintPreviewTitle');
        const bodyEl = document.getElementById('sbPrintPreviewBody');
        if (!titleEl || !bodyEl || !slip) return;
        const labelsHtml = (unitLabels || []).map((lbl, idx) => buildSingleLabelHtml(lbl, `sbCode128_${idx}`)).join('');
        state.lastPreviewPayload = { printType: 'ORDER_RECEIPT', slip, unitLabels, printMode };
        titleEl.innerHTML = `<i class="bi bi-receipt"></i> فیش ۵۷mm تجمیعی و ${unitLabels.length} برچسب سبد (${esc(printMode)})`;
        bodyEl.innerHTML = `
            <div id="sbPrintPreviewArea" class="bg-white border border-dark p-3 shadow-sm" style="width: 240px; font-family: Tahoma, sans-serif; font-size: 12px; direction: rtl;">
                ${renderReceipt57Html(slip)}
            </div>
            ${unitLabels.length > 0 ? `
                <div id="sbLabelsPreviewArea" class="d-flex flex-column gap-2" style="font-family: Tahoma, sans-serif; direction: rtl;">
                    ${labelsHtml}
                </div>
            ` : ''}
        `;
        if (typeof window.JsBarcode === 'function') {
            (unitLabels || []).forEach((lbl, idx) => {
                const svgEl = document.getElementById(`sbCode128_${idx}`);
                if (svgEl) {
                    try {
                        window.JsBarcode(svgEl, String(lbl.barcode), {
                            format: 'CODE128',
                            width: 1.7,
                            height: 38,
                            displayValue: false,
                            margin: 2,
                        });
                    } catch (e) {}
                }
            });
        }
        bootstrap.Modal.getOrCreateInstance(document.getElementById('sandboxPrintPreviewModal')).show();
    }

    function printLabelsOnlyIsolated() {
        const labelsArea = document.getElementById('sbLabelsPreviewArea');
        if (!labelsArea) {
            showToast('برچسبی برای چاپ یافت نشد.', 'warning');
            return;
        }
        printIsolatedHtml(labelsArea.innerHTML, 'WAREHOUSE_LABEL');
    }

    function showSandboxReceiptPreview(slip) {
        showStation2ReceiptAndLabelsPreview(slip, [], 'ORDER_RECEIPT');
    }

    function showSandboxBixolonPreview(lbl) {
        const titleEl = document.getElementById('sbPrintPreviewTitle');
        const bodyEl = document.getElementById('sbPrintPreviewBody');
        if (!titleEl || !bodyEl || !lbl) return;
        const skuText = String(lbl.sku || '').trim();
        const rawTitle = String(lbl.product_name || '').trim();
        const sizeText = String(lbl.size || '').trim();
        const titleText = rawTitle || skuText;
        const isDuplicateSku = skuText !== '' && titleText.toLowerCase() === skuText.toLowerCase();
        const metaParts = [];
        if (skuText && !isDuplicateSku) metaParts.push(esc(skuText));
        if (sizeText) metaParts.push(`سایز ${esc(sizeText)}`);
        const metaLineHtml = metaParts.length > 0
            ? `<div class="font-monospace fw-bold small text-dark mb-1">${metaParts.join(' | ')}</div>`
            : '';

        state.lastPreviewPayload = { printType: 'WAREHOUSE_LABEL', lbl };
        titleEl.innerHTML = '<i class="bi bi-upc-scan"></i> پیش‌نمایش لیبل BIXOLON (آموزشی)';
        bodyEl.innerHTML = `
            <div id="sbPrintPreviewArea" class="bg-white p-2 shadow-sm" style="width: 240px; font-family: Tahoma, sans-serif; font-size: 12px; color:#000; font-weight:700; direction: rtl;">
                <div class="bix-label-inner text-center border border-dark rounded p-2 bg-white text-dark">
                    <div class="badge bg-dark text-white w-100 mb-1" style="font-size:11px;">${esc(lbl.panel_label || 'اسنپ‌شاپ')}</div>
                    ${titleText ? `<div class="fw-bold text-dark mb-1" style="font-size:11.5px;">${esc(titleText)}</div>` : ''}
                    ${metaLineHtml}
                    <svg id="sbBixBarcodeSvg" class="w-100" style="max-height:46px;"></svg>
                    <div class="font-monospace fw-bold small text-dark">${esc(lbl.barcode)}</div>
                    ${lbl.order_number ? `<div class="small fw-bold text-dark mt-1">سفارش: ${esc(lbl.order_number)}</div>` : ''}
                </div>
            </div>
        `;
        if (typeof window.JsBarcode === 'function' && lbl.barcode) {
            try {
                window.JsBarcode('#sbBixBarcodeSvg', String(lbl.barcode), {
                    format: 'CODE128',
                    width: 1.7,
                    height: 38,
                    displayValue: false,
                    margin: 2,
                });
            } catch (e) {}
        }
        bootstrap.Modal.getOrCreateInstance(document.getElementById('sandboxPrintPreviewModal')).show();
    }

    async function sandboxInitOrReset() {
        const dlg = await openActionModal({
            title: 'ریست محیط آموزش',
            message: 'آیا مطمئن هستید که محیط آموزش از دیتابیس واقعی ریست و بازسازی شود؟',
            headerClass: 'bg-danger text-white',
            submitLabel: 'تایید و ریست کامل',
            submitClass: 'btn-danger',
            fields: [],
        });
        if (!dlg.confirmed) return;
        try {
            const res = await apiCall('sandbox/init-or-reset', 'POST', {});
            flashGreenSuccess();
            showToast(res.message || 'محیط آموزش ریست شد.');
            await refreshHubSummary();
            switchStation(state.activeStation);
        } catch (e) {
            playBuzzer();
            showToast(e.message, 'danger');
        }
    }

    async function sandboxSeedScenarios() {
        try {
            const res = await apiCall('sandbox/seed-scenarios', 'POST', {});
            flashGreenSuccess();
            showToast(`${res.created_count} سفارش آزمایشی در ایستگاه‌های ۱ تا ۴ ساخته شد.`);
            await refreshHubSummary();
            switchStation(state.activeStation);
        } catch (e) {
            playBuzzer();
            showToast(e.message, 'danger');
        }
    }

    async function sandboxSpawnOrder(type = 'express') {
        try {
            const res = await apiCall('sandbox/spawn-order', 'POST', { type });
            flashGreenSuccess();
            showToast(`سفارش #${res.summary?.order_number} ثبت شد.`);
            if (res.picking_slip) {
                showSandboxReceiptPreview(res.picking_slip);
            }
            await refreshHubSummary();
            switchStation(state.activeStation);
        } catch (e) {
            playBuzzer();
            showToast(e.message, 'danger');
        }
    }

    async function sandboxUnlock24h() {
        try {
            const res = await apiCall('sandbox/unlock-staged-barcodes', 'POST', {});
            playDing();
            showToast(res.message || 'بارکد ۲۴ ساعته باز شد.');
            await refreshHubSummary();
            await loadNormalQueue();
        } catch (e) {
            playBuzzer();
            showToast(e.message, 'danger');
        }
    }

    // =========================================================================
    // SNAPPSHOP CANCELLATIONS TRACKING, ALERTS & FOLLOW-UP
    // =========================================================================
    const CANCEL_REASON_FA = {
        COURIER_NO_SHOW: 'عدم تحویل/مراجعه پیک',
        CUSTOMER_CHANGED_MIND: 'انصراف مشتری',
        WRONG_ADDRESS_PHONE: 'آدرس/شماره اشتباه',
        DELAY: 'تأخیر در ارسال',
        SNAPP_SYSTEM_CANCEL: 'لغو سیستمی اسنپ',
        OTHER: 'سایر موارد',
    };
    const CANCEL_STATUS_FA = {
        NEW: '<span class="badge bg-danger">جدید — فوری</span>',
        CALLED_WAITING_RETURN: '<span class="badge bg-warning text-dark">تماس گرفته شد</span>',
        MOVED_TO_RETURNS: '<span class="badge bg-info text-dark">ارجاع به ایستگاه ۳</span>',
        ESCALATED_TO_CLAIM: '<span class="badge bg-dark">ارجاع به خسارت</span>',
        RESOLVED: '<span class="badge bg-success">مختومه</span>',
    };
    const CANCEL_UNIT_STATE_FA = {
        TOMBSTONE: '<span class="badge bg-secondary-subtle text-dark border">خارج از صف OMS</span>',
        LEGACY_PAST_PICKUP: '<span class="badge bg-warning-subtle text-dark border border-warning">سفارش قبلی (موعد تحویل گذشته)</span>',
        RESERVED: '<span class="badge bg-primary-subtle text-primary border">رزروشده (برداشته نشده)</span>',
        CANCELLED_PRE_PICK: '<span class="badge bg-primary-subtle text-primary border">رزروشده (برداشته نشده)</span>',
        PICKED_AND_PACKED: '<span class="badge bg-warning-subtle text-dark border border-warning">در سبد کنارگذاری</span>',
        PICKED_OR_RESERVED: '<span class="badge bg-warning-subtle text-dark border border-warning">در سبد / رزرو</span>',
        CANCELLED_POST_PICK_RESTOCKED_W1: '<span class="badge bg-warning-subtle text-dark border border-warning">در سبد کنارگذاری</span>',
        HANDOVER_PENDING_VERIFICATION: '<span class="badge bg-warning text-dark">در انتظار تایید POP</span>',
        WITH_COURIER: '<span class="badge bg-danger-subtle text-danger border">تحویل پیک</span>',
        IN_TRANSIT_TO_SNAPP: '<span class="badge bg-danger-subtle text-danger border">تحویل انبار اسنپ</span>',
        AT_FBS: '<span class="badge bg-danger-subtle text-danger border">موجود در انبار اسنپ</span>',
        DELIVERED: '<span class="badge bg-info-subtle text-dark border">تحویل‌شده</span>',
    };

    function setCancelSubtab(stage) {
        state.cancelSubtab = stage;
        const bExp = document.getElementById('cancelSubtabExpress');
        const bNor = document.getElementById('cancelSubtabNormal');
        const bPre = document.getElementById('cancelSubtabPre');
        if (bExp) bExp.className = stage === 'EXPRESS_POST_HANDOVER' ? 'btn btn-danger fw-bold' : 'btn btn-outline-danger fw-bold';
        if (bNor) bNor.className = stage === 'NORMAL_POST_HANDOVER' ? 'btn btn-warning text-dark fw-bold' : 'btn btn-outline-warning text-dark fw-bold';
        if (bPre) bPre.className = stage === 'PRE_HANDOVER' ? 'btn btn-secondary fw-bold' : 'btn btn-outline-secondary fw-bold';
        loadCancellations();
    }

    async function loadCancellations() {
        const stage = state.cancelSubtab || 'EXPRESS_POST_HANDOVER';
        const vendorSel = document.getElementById('cancelVendorFilter');
        if (vendorSel && vendorSel.options.length <= 1 && Array.isArray(state.vendors)) {
            state.vendors.forEach((v) => {
                const opt = document.createElement('option');
                opt.value = v.id;
                opt.textContent = v.label || v.vendor_code;
                vendorSel.appendChild(opt);
            });
        }
        const vendorId = vendorSel?.value || 0;
        const statusFilter = document.getElementById('cancelStatusFilter')?.value || '';
        const search = document.getElementById('cancelSearchInput')?.value.trim() || '';

        const thead = document.getElementById('cancelTableHead');
        const tbody = document.getElementById('cancelTableBody');
        if (!thead || !tbody) return;
        tbody.innerHTML = '<tr><td colspan="8" class="text-center text-muted py-4">در حال بارگذاری...</td></tr>';

        try {
            const qs = new URLSearchParams({
                cancel_stage: stage,
                vendor_id: vendorId,
                followup_status: statusFilter,
                search,
            });
            const res = await apiCall(`cancellations_ops.php?${qs.toString()}`);
            const items = res.items || [];
            const showPhone = (cfg.rbac || {}).showCustomerPhone !== false;

            if (stage === 'EXPRESS_POST_HANDOVER') {
                thead.innerHTML = '<tr><th>سفارش / پنل</th><th>کالا / سایز / SKU</th><th>مشتری و موبایل</th><th>پیک و زمان تحویل</th><th>زمان کنسلی</th><th>وضعیت و علت</th><th>عملیات</th></tr>';
                tbody.innerHTML = items.length === 0
                    ? '<tr><td colspan="7" class="text-center text-success py-4">موردی در این بخش وجود ندارد.</td></tr>'
                    : items.map((it) => {
                        const mobileHtml = it.customer_mobile_missing
                            ? `<div class="text-warning small fw-bold"><i class="bi bi-exclamation-circle"></i> شماره ثبت نشده</div>` +
                              (showPhone ? `<div class="input-group input-group-sm mt-1" style="max-width:170px;"><input type="tel" class="form-control form-control-sm" id="qmob_${it.id}" placeholder="09..."><button class="btn btn-outline-primary" type="button" onclick="OpsHub.saveCancelQuickMobile(${it.id}, '${esc(it.order_number)}', ${it.vendor_id})">ثبت</button></div>` : '')
                            : (showPhone
                                ? `<a href="tel:${esc(it.customer_mobile)}" class="fw-bold text-decoration-none font-monospace">${esc(it.customer_mobile)}</a> <button type="button" class="btn btn-link btn-sm p-0 ms-1" title="کپی شماره" onclick="navigator.clipboard.writeText('${esc(it.customer_mobile)}');"><i class="bi bi-clipboard"></i></button>`
                                : '<span class="text-muted">محرمانه</span>');
                        const reasonTxt = it.customer_reason_code ? `<div class="small text-muted mt-1">${esc(CANCEL_REASON_FA[it.customer_reason_code] || it.customer_reason_code)}</div>` : '';
                        return `<tr>
                            <td><div class="fw-bold font-monospace">${esc(it.order_number)}</div><span class="badge bg-light text-dark border">${esc(it.vendor_label || it.vendor_code)}</span></td>
                            <td><div>${esc(it.product_title || it.sku || '-')}</div><small class="text-muted font-monospace">${esc(it.sku)} ${it.variant_size ? '| سایز ' + esc(it.variant_size) : ''} (×${it.canceled_qty})</small></td>
                            <td><div>${esc(it.customer_name || '-')}</div>${mobileHtml}${it.address_area ? `<div class="small text-muted">${esc(it.address_area)}</div>` : ''}</td>
                            <td><div>${esc(it.biker_name || '-')}</div><small class="text-muted">${esc(it.biker_phone || '')}</small><div class="small text-muted">${esc((it.handed_over_at || '').substring(0, 16))}</div></td>
                            <td class="small">${esc((it.canceled_at || '').substring(0, 16))}</td>
                            <td>${CANCEL_STATUS_FA[it.followup_status] || esc(it.followup_status)}${reasonTxt}${it.followup_note ? `<div class="small text-truncate" style="max-width:150px;" title="${esc(it.followup_note)}">${esc(it.followup_note)}</div>` : ''}</td>
                            <td><div class="d-flex flex-column gap-1">
                                <button type="button" class="btn btn-sm btn-outline-primary py-0" onclick="OpsHub.openCancelFollowupModal(${it.id}, 'followup')">ثبت تماس و علت</button>
                                <button type="button" class="btn btn-sm btn-outline-info py-0" onclick="OpsHub.cancelMoveToReturns(${it.id})">انتقال به ایستگاه ۳</button>
                                ${it.followup_status !== 'RESOLVED' ? `<button type="button" class="btn btn-sm btn-outline-secondary py-0" onclick="OpsHub.openCancelFollowupModal(${it.id}, 'resolve')">مختومه</button>` : ''}
                            </div></td>
                        </tr>`;
                    }).join('');
            } else if (stage === 'NORMAL_POST_HANDOVER') {
                thead.innerHTML = '<tr><th>سفارش / پنل</th><th>سریال لیبل اسنپ</th><th>کالا / سایز / SKU</th><th>خروج و کنسلی</th><th>روزهای سپری‌شده</th><th>وضعیت</th><th>عملیات</th></tr>';
                tbody.innerHTML = items.length === 0
                    ? '<tr><td colspan="7" class="text-center text-success py-4">موردی در این بخش وجود ندارد.</td></tr>'
                    : items.map((it) => `<tr>
                        <td><div class="fw-bold font-monospace">${esc(it.order_number)}</div><span class="badge bg-light text-dark border">${esc(it.vendor_label || it.vendor_code)}</span></td>
                        <td class="font-monospace fw-bold">${esc(it.label_serial || '-')}</td>
                        <td><div>${esc(it.product_title || it.sku || '-')}</div><small class="text-muted font-monospace">${esc(it.sku)} (×${it.canceled_qty})</small></td>
                        <td class="small"><div>خروج: ${esc((it.handed_over_at || '-').substring(0, 16))}</div><div>کنسلی: ${esc((it.canceled_at || '').substring(0, 16))}</div></td>
                        <td><span class="badge ${it.days_elapsed >= 7 ? 'bg-danger' : 'bg-secondary'}">${it.days_elapsed} روز</span></td>
                        <td>${CANCEL_STATUS_FA[it.followup_status] || esc(it.followup_status)}${it.followup_note ? `<div class="small text-muted">${esc(it.followup_note)}</div>` : ''}</td>
                        <td><div class="d-flex flex-column gap-1">
                            <button type="button" class="btn btn-sm btn-outline-info py-0" onclick="OpsHub.cancelMoveToReturns(${it.id})">انتقال به ایستگاه ۳</button>
                            <button type="button" class="btn btn-sm btn-outline-danger py-0" onclick="OpsHub.cancelEscalateToClaim(${it.id})">ارجاع به خسارت (ایستگاه ۴)</button>
                            ${it.followup_status !== 'RESOLVED' ? `<button type="button" class="btn btn-sm btn-outline-secondary py-0" onclick="OpsHub.openCancelFollowupModal(${it.id}, 'resolve')">یادداشت / مختومه</button>` : ''}
                        </div></td>
                    </tr>`).join('');
            } else {
                thead.innerHTML = '<tr><th>سفارش / پنل</th><th>کالا / سایز / SKU</th><th>تعداد</th><th>وضعیت هنگام لغو</th><th>زمان کنسلی</th><th>وضعیت</th><th>عملیات</th></tr>';
                tbody.innerHTML = items.length === 0
                    ? '<tr><td colspan="7" class="text-center text-success py-4">موردی در این بخش وجود ندارد.</td></tr>'
                    : items.map((it) => {
                        const rawSt = String(it.unit_state_at_cancel || '').toUpperCase();
                        const stateBadge = CANCEL_UNIT_STATE_FA[rawSt] || `<span class="badge bg-light text-dark border">${esc(rawSt || '-')}</span>`;
                        const isNotPicked = ['TOMBSTONE', 'RESERVED', 'CANCELLED_PRE_PICK'].includes(rawSt);
                        const ackBtnLabel = isNotPicked ? 'دیده شد / مختومه' : 'تایید بازگشت به قفسه';
                        const custLine = it.customer_name ? `<div class="small text-muted">${esc(it.customer_name)}</div>` : '';
                        return `<tr>
                            <td><div class="fw-bold font-monospace">${esc(it.order_number)}</div><span class="badge bg-light text-dark border">${esc(it.vendor_label || it.vendor_code)}</span>${custLine}</td>
                            <td><div>${esc(it.product_title || it.sku || '-')}</div><small class="text-muted font-monospace">${esc(it.sku || '')}${it.variant_size ? ' | سایز ' + esc(it.variant_size) : ''}</small></td>
                            <td>${it.canceled_qty}</td>
                            <td class="small">${stateBadge}</td>
                            <td class="small">${esc((it.canceled_at || '').substring(0, 16))}</td>
                            <td>${CANCEL_STATUS_FA[it.followup_status] || esc(it.followup_status)}</td>
                            <td>${it.followup_status !== 'RESOLVED' ? `<button type="button" class="btn btn-sm btn-success fw-bold py-0" onclick="OpsHub.ackPreHandoverCancel(${it.id})">${ackBtnLabel}</button>` : '<span class="text-success small">تایید شده</span>'}</td>
                        </tr>`;
                    }).join('');
            }
        } catch (e) {
            tbody.innerHTML = `<tr><td colspan="7" class="text-center text-danger py-4">${esc(e.message)}</td></tr>`;
        }
    }

    async function syncCancellationsNow() {
        const btn = document.getElementById('btnCancelManualSync');
        if (btn) btn.disabled = true;
        try {
            const vendorId = Number(document.getElementById('cancelVendorFilter')?.value || 0);
            const res = await apiCall('cancellations_ops.php?action=sync_now', 'POST', { vendor_id: vendorId });
            if (res.sandbox) {
                showToast(res.message, 'warning');
            } else if (res.cooldown) {
                showToast(res.message, 'warning');
            } else {
                const enriched = Number(res.enriched_count || res.sku_enriched_count || 0);
                const errCount = Array.isArray(res.errors) ? res.errors.length : 0;
                const coolCount = Number(res.skipped_cooldown || 0);
                const parts = [`هشدار جدید: ${res.alerts_created || 0}`];
                if (enriched > 0) parts.push(`تکمیل SKU/اطلاعات: ${enriched}`);
                if (coolCount > 0) parts.push(`ردشده (کول‌داون): ${coolCount}`);
                if (errCount > 0) parts.push(`خطا: ${errCount} (${res.errors[0].error || ''})`);
                if (res.has_more) parts.push('رویدادهای بیشتری باقی مانده');
                showToast(`استعلام انجام شد — ${parts.join(' | ')}`, errCount > 0 ? 'warning' : 'success');
                if (res.counts && res.counts.last_sync_at) {
                    const lsEl = document.getElementById('cancelLastSyncBadge');
                    if (lsEl) lsEl.textContent = `آخرین استعلام: ${res.counts.last_sync_at}`;
                }
            }
            await refreshHubSummary();
            await loadCancellations();
        } catch (e) {
            playBuzzer();
            showToast(e.message, 'danger');
        } finally {
            if (btn) btn.disabled = false;
        }
    }

    function openCancelFollowupModal(alertId, mode) {
        document.getElementById('cfAlertId').value = alertId;
        document.getElementById('cfMode').value = mode;
        document.getElementById('cfNoteInput').value = '';
        document.getElementById('cfReasonGroup').classList.toggle('d-none', mode === 'resolve');
        document.getElementById('cfStatusGroup').classList.toggle('d-none', mode === 'resolve');
        document.getElementById('cancelFollowupModalTitle').textContent = mode === 'resolve' ? 'مختومه کردن هشدار کنسلی' : 'ثبت تماس و علت کنسلی';
        bootstrap.Modal.getOrCreateInstance(document.getElementById('cancelFollowupModal')).show();
    }

    async function submitCancelFollowup() {
        const alertId = Number(document.getElementById('cfAlertId').value || 0);
        const mode = document.getElementById('cfMode').value;
        const note = document.getElementById('cfNoteInput').value.trim();
        try {
            if (mode === 'resolve') {
                await apiCall('cancellations_ops.php?action=resolve', 'POST', { alert_id: alertId, followup_note: note });
                showToast('هشدار کنسلی مختومه شد.');
            } else {
                await apiCall('cancellations_ops.php?action=log_followup', 'POST', {
                    alert_id: alertId,
                    customer_reason_code: document.getElementById('cfReasonSelect').value,
                    followup_status: document.getElementById('cfStatusSelect').value,
                    followup_note: note,
                });
                showToast('اطلاعات تماس و علت کنسلی ثبت شد.');
            }
            bootstrap.Modal.getOrCreateInstance(document.getElementById('cancelFollowupModal')).hide();
            await refreshHubSummary();
            await loadCancellations();
        } catch (e) {
            playBuzzer();
            showToast(e.message, 'danger');
        }
    }

    async function cancelMoveToReturns(alertId) {
        try {
            await apiCall('cancellations_ops.php?action=move_to_returns', 'POST', { alert_id: alertId });
            playDing();
            showToast('کالا به صف انتظار مرجوعی (ایستگاه ۳) منتقل شد — موجودی W1 تغییر نکرد.');
            await refreshHubSummary();
            await loadCancellations();
        } catch (e) {
            playBuzzer();
            showToast(e.message, 'danger');
        }
    }

    async function cancelEscalateToClaim(alertId) {
        try {
            await apiCall('cancellations_ops.php?action=escalate_to_claim', 'POST', { alert_id: alertId });
            playDing();
            showToast('پرونده به صف خسارت اسنپ (ایستگاه ۴) ارجاع شد.');
            await refreshHubSummary();
            await loadCancellations();
        } catch (e) {
            playBuzzer();
            showToast(e.message, 'danger');
        }
    }

    async function ackPreHandoverCancel(alertId) {
        try {
            await apiCall('cancellations_ops.php?action=ack_pre_handover', 'POST', { alert_id: alertId });
            playDing();
            showToast('بازگشت کالا به قفسه تایید شد (بدون تغییر مضاعف موجودی).');
            await refreshHubSummary();
            await loadCancellations();
        } catch (e) {
            playBuzzer();
            showToast(e.message, 'danger');
        }
    }

    async function saveCancelQuickMobile(alertId, orderNumber, vendorId) {
        const inp = document.getElementById(`qmob_${alertId}`);
        const mobile = inp?.value.trim() || '';
        try {
            await apiCall('cancellations_ops.php?action=save_customer_mobile', 'POST', {
                order_number: orderNumber,
                vendor_id: vendorId,
                customer_mobile: mobile,
            });
            playDing();
            showToast('شماره موبایل مشتری در CRM ثبت شد.');
            await loadCancellations();
        } catch (e) {
            playBuzzer();
            showToast(e.message, 'danger');
        }
    }

    async function sandboxSimulateCancel(type) {
        try {
            const action = type === 'normal' ? 'simulate_normal_cancel' : 'simulate_express_cancel';
            const res = await apiCall(`sandbox_ops.php?action=${action}`, 'POST', {});
            playDing();
            showToast(res.message || 'شبیه‌سازی کنسلی انجام شد.', 'warning');
            await refreshHubSummary();
            switchStation('cancellations', type === 'normal' ? 'NORMAL_POST_HANDOVER' : 'EXPRESS_POST_HANDOVER');
        } catch (e) {
            playBuzzer();
            showToast(e.message, 'danger');
        }
    }

    window.OpsHub = {
        sandboxSpawnOrder,
        sandboxSimulateCancel,
        switchStation,
        setCancelSubtab,
        loadCancellations,
        syncCancellationsNow,
        openCancelFollowupModal,
        submitCancelFollowup,
        cancelMoveToReturns,
        cancelEscalateToClaim,
        ackPreHandoverCancel,
        saveCancelQuickMobile,
        dismissFlash,
        openUrgentRecallModal,
        ackUrgentRecall,
        searchDlqSkus,
        mapAndReplayDlq,
        replayDlqOnly,
        selectNormalUnit,
        switchNormalPanel,
        stageNormalUnit,
        printStagedNormalUnit,
        confirmNormalPrintLock,
        failAndRollbackPrint,
        retryLastNormalScan,
        reprintNormalLabel,
        printPackedWebLabel,
        openRtsCreateModal,
        detachRtsUnit,
        cancelDraftRtsShipment,
        undoPickUnit,
        openGateScanModal,
        openGateManualConfirm,
        setExpressSubtab,
        selectExpressOrder,
        submitExpressSubstitution,
        applyFreeSubstitution,
        openMistakeModal,
        openManualChannelOrderModal,
        addMcCartItem,
        removeMcCartItem,
        updateMcQty,
        updateMcPrice,
        openUnitHistoryModal,
        selectReturnUnit,
        openDeclareReturnModal,
        openEditInTransitModal,
        openCancelReturnModal,
        loadMultiChannelOrders,
        processMcAction,
        openExchangeModal,
        submitExchange,
        printCurrentPreviewIsolated,
        updateHubTrfQty,
        updateHubTrfNote,
        removeHubTrfItem,
        setClaimsSubtab,
        loadClaimsDashboard,
        requestFbsClaim,
        approveFbsClaim,
        rejectFbsClaim,
        markFbsClaimPaid,
        openClaimEvidence,
    };
})();
