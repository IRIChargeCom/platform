/**
 * Zero-Mouse Online Orders Operations Hub (Stations 1, 2, 3 + Global Alerts)
 * High-speed keyboard-wedge barcode workflow + Web Audio API synthesized feedback.
 */
(function () {
    const cfg = window.OPS_HUB_CONFIG || {};
    const apiBase = cfg.apiBaseUrl || '/central_api/api';
    const apiKey = cfg.apiKey || '';
    const currentUserId = cfg.currentUserId || null;

    const state = {
        activeStation: 'normal',
        vendors: [],
        urgentRecallItems: [],
        normalQueue: null,
        selectedExpectedUnitId: null,
        activePrintLock: null,
        printPollTimer: null,
        expressQueue: { pending: [], awaiting_handover: [], history: [] },
        expressSubtab: 'pending',
        selectedExpressOrder: null,
        lastPendingExpressCount: null,
        returnsQueue: [],
        selectedReturnUnit: null,
        scannedReturnBoxBarcode: '',
        scannedReturnUnitIds: new Set(),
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

    function showToast(msg, variant = 'success') {
        const box = document.getElementById('opsToastBox');
        if (!box) return;
        box.className = `badge fs-6 py-2 px-3 bg-${variant}`;
        box.textContent = msg;
        box.classList.remove('d-none');
        clearTimeout(box._timer);
        box._timer = setTimeout(() => box.classList.add('d-none'), 4000);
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
        if (currentUserId) headers['X-User-Id'] = String(currentUserId);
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

    function switchStation(station) {
        state.activeStation = station;
        document.getElementById('stationNormal').classList.toggle('d-none', station !== 'normal');
        document.getElementById('stationExpress').classList.toggle('d-none', station !== 'express');
        document.getElementById('stationReturns').classList.toggle('d-none', station !== 'returns');

        document.getElementById('tabBtnNormal').className = station === 'normal' ? 'btn btn-primary station-tab-btn' : 'btn btn-outline-primary station-tab-btn';
        document.getElementById('tabBtnExpress').className = station === 'express' ? 'btn btn-primary station-tab-btn' : 'btn btn-outline-primary station-tab-btn';
        document.getElementById('tabBtnReturns').className = station === 'returns' ? 'btn btn-primary station-tab-btn' : 'btn btn-outline-primary station-tab-btn';

        if (station === 'normal') loadNormalQueue();
        if (station === 'express') loadExpressQueue();
        if (station === 'returns') loadReturnsQueue();
        setTimeout(focusActiveInput, 60);
    }

    // =========================================================================
    // GLOBAL HUB SUMMARY, URGENT RECALLS & DLQ MODAL
    // =========================================================================

    async function refreshHubSummary() {
        try {
            const data = await apiCall('hub_summary.php');
            const c = data.counts || {};
            document.getElementById('hdrPackTotal').textContent = c.pack_pending_total ?? 0;
            document.getElementById('hdrPackNormal').textContent = c.normal_pending ?? 0;
            document.getElementById('hdrPackExpress').textContent = c.express_pending ?? 0;
            document.getElementById('hdrPackFbm').textContent = c.fbm_pending ?? 0;
            document.getElementById('hdrHandoverTotal').textContent = c.ready_handover_total ?? 0;
            document.getElementById('hdrHandoverNormal').textContent = c.ready_handover_normal ?? 0;
            document.getElementById('hdrHandoverExpress').textContent = c.ready_handover_express ?? 0;
            document.getElementById('hdrReturnExpected').textContent = c.return_expected ?? 0;
            document.getElementById('hdrDlqCount').textContent = c.dlq_count ?? 0;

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
        } catch (err) {
            console.warn('Hub summary error:', err);
        }
    }

    function populateVendorSelectors() {
        const s1 = document.getElementById('s1VendorSelect');
        const s2 = document.getElementById('s2VendorFilter');
        const s3 = document.getElementById('s3VendorSelect');

        const opts = state.vendors.map((v) => `<option value="${v.id}">${esc(v.label)} (${esc(v.vendor_code)})</option>`).join('');
        if (s1) s1.innerHTML = opts;
        if (s2) s2.innerHTML = `<option value="">همه پنل‌ها</option>${opts}`;
        if (s3) s3.innerHTML = `<option value="">همه پنل‌ها</option>${opts}`;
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
            alert(err.message);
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
            alert('کد VPI و SKU محلی الزامی است.');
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
            showToast('مپینگ VPI ثبت و رویداد مجدداً پردازش شد.');
            await refreshHubSummary();
            await openDlqModal();
        } catch (err) {
            playBuzzer();
            alert(err.message);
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
            alert(err.message);
        }
    }

    // =========================================================================
    // STATION 1: NORMAL HANDOVER + BIXOLON PRINT-CONFIRMED COMMIT
    // =========================================================================

    async function loadNormalQueue() {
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

        document.getElementById('s1PackedReadyCount').textContent = s.packed_ready_count || 0;
        document.getElementById('s1BtnBatchHandover').disabled = !(s.packed_ready_count > 0);

        const dueAll = [
            ...(q.commitment_due || []).map((r) => ({ ...r, _kindLabel: 'تعهد سفارش', _kindCls: 'bg-primary' })),
            ...(q.consignment_due || []).map((r) => ({ ...r, _kindLabel: 'امانی', _kindCls: 'bg-info text-dark' })),
        ];
        document.getElementById('s1DueCountBadge').textContent = dueAll.length;
        document.getElementById('s1DueTableBody').innerHTML = dueAll.length === 0
            ? '<tr><td colspan="4" class="text-center text-muted py-4">اقلام در انتظار اسکن برای این پنل وجود ندارد.</td></tr>'
            : dueAll.map((r) => `
                <tr class="${state.selectedExpectedUnitId === r.unit_id ? 'table-primary' : ''}">
                    <td><span class="badge ${r._kindCls}">${r._kindLabel}</span></td>
                    <td><div class="fw-bold font-monospace">${esc(r.order_number)}</div><small class="text-muted">${esc(r.ordered_sku)}</small></td>
                    <td><div>${esc(r.full_name || r.ordered_sku)}</div><span class="badge bg-dark">سایز ${esc(r.size || '-')}</span></td>
                    <td>
                        <button type="button" class="btn btn-sm ${state.selectedExpectedUnitId === r.unit_id ? 'btn-primary' : 'btn-outline-secondary'}" onclick="OpsHub.selectNormalUnit(${r.unit_id})">
                            ${state.selectedExpectedUnitId === r.unit_id ? 'انتخاب‌شده' : 'هدف‌گذاری'}
                        </button>
                    </td>
                </tr>
            `).join('');

        const packed = q.packed_units || [];
        document.getElementById('s1PackedCountBadge').textContent = packed.length;
        document.getElementById('s1PackedTableBody').innerHTML = packed.length === 0
            ? '<tr><td colspan="4" class="text-center text-muted py-4">هنوز موردی چاپ و بسته‌بندی نشده است.</td></tr>'
            : packed.map((r) => `
                <tr>
                    <td><div class="fw-bold font-monospace">${esc(r.order_number)}</div><small>${esc(r.ordered_sku)}</small></td>
                    <td><span class="badge bg-dark font-monospace">${esc(r.label_serial || '-')}</span></td>
                    <td><span class="badge bg-secondary">${esc(r.source_location_code || '-')}</span></td>
                    <td>
                        <div class="btn-group btn-group-sm">
                            <button type="button" class="btn btn-outline-primary" onclick="OpsHub.reprintNormalLabel(${r.unit_id}, false)" title="سریال جایگزین (ابطال قبلی)">چاپ مجدد (جدید)</button>
                            <button type="button" class="btn btn-outline-secondary" onclick="OpsHub.reprintNormalLabel(${r.unit_id}, true)" title="تکرار همان سریال">همان سریال</button>
                        </div>
                    </td>
                </tr>
            `).join('');
    }

    function selectNormalUnit(unitId) {
        state.selectedExpectedUnitId = state.selectedExpectedUnitId === unitId ? null : unitId;
        renderNormalQueue();
        focusActiveInput();
    }

    async function handleNormalScan(barcode) {
        const vendorId = parseInt(document.getElementById('s1VendorSelect').value, 10);
        const mode = document.getElementById('s1ScanMode').value;
        const statusText = document.getElementById('s1PrintStatusText');
        const actionRow = document.getElementById('s1PrintActionRow');

        statusText.innerHTML = '<span class="spinner-border spinner-border-sm text-primary"></span> در حال قفل موقت و تخصیص سریال اسنپ...';
        actionRow.classList.add('d-none');

        try {
            const lockRes = await apiCall('normal_ops.php?action=scan_lock', 'POST', {
                vendor_id: vendorId,
                barcode,
                mode,
                expected_unit_id: state.selectedExpectedUnitId,
                actor_id: currentUserId,
            });
            state.activePrintLock = lockRes;
            state.selectedExpectedUnitId = null;

            const autoConfirm = document.getElementById('s1AutoConfirmLocalSpooler').checked;
            statusText.innerHTML = `سریال <strong class="font-monospace">${esc(lockRes.snapp_label_serial)}</strong> به صف BIXOLON ارسال شد (انبار: ${esc(lockRes.source_location?.code)}). در انتظار تایید چاپ...`;

            if (autoConfirm) {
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
            alert(err.message);
        }
    }

    async function retryLastNormalScan(sku, expectedUnitId) {
        state.selectedExpectedUnitId = expectedUnitId || null;
        await handleNormalScan(sku);
    }

    async function reprintNormalLabel(unitId, sameSerial) {
        try {
            const res = await apiCall('normal_ops.php?action=reprint_label', 'POST', {
                unit_id: unitId,
                same_serial: sameSerial,
                actor_id: currentUserId,
            });
            playDing();
            showToast(`چاپ مجدد لیبل ثبت شد (سریال: ${res.reprinted_serial})`);
            await loadNormalQueue();
        } catch (err) {
            playBuzzer();
            alert(err.message);
        }
    }

    async function executeNormalBatchHandover() {
        const vendorId = parseInt(document.getElementById('s1VendorSelect').value, 10);
        const btn = document.getElementById('s1BtnBatchHandover');
        btn.disabled = true;
        try {
            const res = await apiCall('normal_ops.php?action=batch_handover', 'POST', {
                vendor_id: vendorId,
                actor_id: currentUserId,
            });
            flashGreenSuccess();
            showToast(`تحویل محموله (${res.handed_over_count} جفت) به اسنپ ثبت شد.`);
            await refreshHubSummary();
            await loadNormalQueue();
        } catch (err) {
            playBuzzer();
            alert(err.message);
        } finally {
            btn.disabled = false;
        }
    }

    // =========================================================================
    // STATION 2: EXPRESS / FBM / SBS + VERIFY-POP + RAPID SUBSTITUTION
    // =========================================================================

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

            // Keep selected order synced or pick first pending
            const allList = [...(data.pending || []), ...(data.awaiting_handover || []), ...(data.history || [])];
            if (state.selectedExpressOrder) {
                state.selectedExpressOrder = allList.find((x) => x.unit_id === state.selectedExpressOrder.unit_id) || null;
            }
            if (!state.selectedExpressOrder && (data.pending || []).length > 0 && state.expressSubtab === 'pending') {
                state.selectedExpressOrder = data.pending[0];
            }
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
        const rows = state.expressSubtab === 'pending'
            ? (state.expressQueue.pending || [])
            : (state.expressSubtab === 'awaiting' ? (state.expressQueue.awaiting_handover || []) : (state.expressQueue.history || []));

        if (rows.length === 0) {
            listEl.innerHTML = '<div class="p-4 text-center text-muted">سفارشی در این لیست نیست.</div>';
            return;
        }
        listEl.innerHTML = rows.map((r) => {
            const isActive = state.selectedExpressOrder && state.selectedExpressOrder.unit_id === r.unit_id;
            const stBadge = r.state === 'HANDOVER_PENDING_VERIFICATION'
                ? '<span class="badge bg-warning text-dark">در انتظار تایید POP</span>'
                : (r.state === 'WITH_COURIER' ? '<span class="badge bg-success">تحویل پیک</span>' : `<span class="badge bg-primary">${esc(r.shipping_type)}</span>`);
            return `
                <div class="list-group-item express-order-card-item ${isActive ? 'active' : ''}" onclick="OpsHub.selectExpressOrder(${r.unit_id})">
                    <div class="d-flex justify-content-between align-items-center">
                        <span class="fw-bold font-monospace">#${esc(r.order_number)}</span>
                        ${stBadge}
                    </div>
                    <div class="small fw-bold mt-1">${esc(r.full_name || r.ordered_sku)}</div>
                    <div class="d-flex justify-content-between align-items-center mt-1 small text-muted">
                        <span>سایز: <strong>${esc(r.size || '-')}</strong> | انبار: <strong>${esc(r.display_source_label)}</strong></span>
                        ${state.expressSubtab === 'history' ? `
                            <button type="button" class="btn btn-xs btn-outline-warning py-0 px-2" onclick="event.stopPropagation(); OpsHub.openMistakeModal(${r.unit_id})">
                                اصلاح کالای ارسالی
                            </button>
                        ` : ''}
                    </div>
                </div>
            `;
        }).join('');
    }

    function selectExpressOrder(unitId) {
        const all = [
            ...(state.expressQueue.pending || []),
            ...(state.expressQueue.awaiting_handover || []),
            ...(state.expressQueue.history || []),
        ];
        state.selectedExpressOrder = all.find((x) => x.unit_id === unitId) || null;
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

        document.getElementById('s2OrderNumberBadge').textContent = `#${o.order_number || o.unit_id}`;
        document.getElementById('s2ShippingTypeBadge').textContent = o.shipping_type || 'EXPRESS';
        document.getElementById('s2VendorBadge').textContent = o.vendor_label || o.vendor_code || '';
        document.getElementById('s2SourceLocBadge').textContent = `انبار: ${o.display_source_label || o.display_source_code}`;
        document.getElementById('s2ModelTitle').textContent = o.model_name || o.full_name || o.ordered_sku;
        document.getElementById('s2ColorName').textContent = o.color_name || '-';
        document.getElementById('s2OrderedSize').textContent = `سایز ${o.size || o.ordered_sku}`;

        const img = document.getElementById('s2OrderPhoto');
        const imgPh = document.getElementById('s2OrderPhotoPlaceholder');
        if (o.image_url) {
            img.src = o.image_url;
            img.classList.remove('d-none');
            imgPh.classList.add('d-none');
        } else {
            img.classList.add('d-none');
            imgPh.classList.remove('d-none');
        }

        const subBadge = document.getElementById('s2SubSummaryBadge');
        if (o.substitution_type && o.substitution_type !== 'NONE' && o.shipped_sku) {
            subBadge.textContent = `${o.size || o.ordered_sku} ← ارسال واقعی: ${o.shipped_size || o.shipped_sku} (${o.substitution_type})`;
            subBadge.classList.remove('d-none');
        } else {
            subBadge.classList.add('d-none');
        }

        const scanSec = document.getElementById('s2ScanSection');
        const popSec = document.getElementById('s2PopSection');
        if (o.state === 'RESERVED') {
            scanSec.classList.remove('d-none');
            popSec.classList.add('d-none');
        } else if (o.state === 'PICKED_AND_PACKED' || o.state === 'HANDOVER_PENDING_VERIFICATION') {
            scanSec.classList.add('d-none');
            popSec.classList.remove('d-none');
        } else {
            scanSec.classList.add('d-none');
            popSec.classList.add('d-none');
        }
    }

    async function handleExpressScan(barcode, substitutionType = 'NONE', supervisorOverride = false, supervisorPin = '') {
        if (!state.selectedExpressOrder) {
            showToast('ابتدا یک سفارش را از صف انتخاب کنید.', 'warning');
            return;
        }
        try {
            const res = await apiCall('express_ops.php?action=scan', 'POST', {
                unit_id: state.selectedExpressOrder.unit_id,
                barcode,
                substitution_type: substitutionType,
                supervisor_override: supervisorOverride,
                supervisor_pin: supervisorPin,
                actor_id: currentUserId,
            });
            dismissFlash();
            flashGreenSuccess();
            if (res.substituted) {
                showToast(`جایگزینی ثبت شد: ${res.ordered_size} ← ${res.shipped_size}`, 'warning');
            } else {
                showToast('اسکن با موفقیت ثبت شد.');
            }
            await refreshHubSummary();
            await loadExpressQueue();
            if (res.requires_pop) {
                document.getElementById('s2PopInput')?.focus();
            } else {
                // Auto-handover non-POP (FBM/SBS/pop_enabled=0)
                await apiCall('express_ops.php?action=verify_pop', 'POST', {
                    unit_id: res.unit.id,
                    pop_code: '',
                    actor_id: currentUserId,
                });
                await refreshHubSummary();
                await loadExpressQueue();
            }
        } catch (err) {
            if (err.errorCode === 'SIZE_MISMATCH_SAME_MODEL') {
                showExpressSizeMismatchOverlay({
                    unit_id: state.selectedExpressOrder.unit_id,
                    barcode,
                    ordered_variant: err.context.ordered_variant,
                    scanned_variant: err.context.scanned_variant,
                });
            } else if (err.errorCode === 'MODEL_COLOR_MISMATCH') {
                playBuzzer();
                state.flashContext = { unit_id: state.selectedExpressOrder.unit_id, barcode };
                document.getElementById('supMismatchDesc').textContent = err.message;
                document.getElementById('supPinInput').value = '';
                bootstrap.Modal.getOrCreateInstance(document.getElementById('supervisorPinModal')).show();
            } else {
                playBuzzer();
                showHardRedBlock('خطا در اسکن جعبه', err.message);
            }
        }
    }

    async function submitExpressSubstitution(type) {
        if (!state.flashContext) return;
        const { barcode } = state.flashContext;
        await handleExpressScan(barcode, type);
    }

    async function handleVerifyPop() {
        if (!state.selectedExpressOrder) return;
        const popInput = document.getElementById('s2PopInput');
        const popCode = popInput.value.trim();
        const simOk = document.getElementById('s2SimPopOk').checked;
        if (!popCode && !simOk) {
            playBuzzer();
            popInput.focus();
            return;
        }
        try {
            const res = await apiCall('express_ops.php?action=verify_pop', 'POST', {
                unit_id: state.selectedExpressOrder.unit_id,
                pop_code: popCode,
                simulate_mode: simOk ? 'OK' : '',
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
            await refreshHubSummary();
            await loadExpressQueue();
            focusActiveInput();
        } catch (err) {
            playBuzzer();
            alert(err.message);
        }
    }

    function openMistakeModal(unitId) {
        const all = [...(state.expressQueue.history || []), ...(state.expressQueue.awaiting_handover || [])];
        const o = all.find((x) => x.unit_id === unitId);
        if (!o) return;
        document.getElementById('mistakeUnitId').value = o.unit_id;
        document.getElementById('mistakeOrderInfo').textContent = `سفارش #${o.order_number} — ثبت‌شده فعلی: ${o.shipped_sku || o.ordered_sku}`;
        document.getElementById('mistakeActualBarcode').value = '';
        bootstrap.Modal.getOrCreateInstance(document.getElementById('mistakeFixModal')).show();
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
        tbody.innerHTML = rows.map((r) => `
            <tr class="${state.selectedReturnUnit && state.selectedReturnUnit.unit_id === r.unit_id ? 'table-primary' : ''}">
                <td>
                    <div class="fw-bold font-monospace">#${esc(r.order_number)}</div>
                    <small class="text-muted">${esc(r.label_serial || '-')}</small>
                </td>
                <td>
                    <div>${esc(r.ordered_name || r.ordered_sku)}</div>
                    ${r.substitution_type !== 'NONE' ? `<span class="badge bg-warning text-dark">جایگزین: ${esc(r.ordered_size)} → ${esc(r.shipped_size)}</span>` : ''}
                </td>
                <td><span class="badge bg-info text-dark">${esc(r.state)}</span></td>
                <td><button type="button" class="btn btn-sm btn-outline-primary" onclick="OpsHub.selectReturnUnit(${r.unit_id})">انتخاب</button></td>
            </tr>
        `).join('');
    }

    async function handleReturnLookup(query) {
        const vendorId = document.getElementById('s3VendorSelect')?.value || '';
        const mode = document.getElementById('s3TornLabelFallback').checked ? 'fallback_sku' : 'auto';
        try {
            const res = await apiCall(`returns_ops.php?action=lookup&q=${encodeURIComponent(query)}&mode=${mode}${vendorId ? `&vendor_id=${encodeURIComponent(vendorId)}` : ''}`);
            const unit = (res.units || [])[0];
            if (!unit) throw new Error('واحد مرجوعی یافت نشد.');
            playDing();
            selectReturnUnitObject(unit);
            document.getElementById('s3BoxBarcodeInput').focus();
        } catch (err) {
            playBuzzer();
            showToast(err.message, 'danger');
        }
    }

    function selectReturnUnit(unitId) {
        const u = state.returnsQueue.find((x) => x.unit_id === unitId);
        if (u) {
            selectReturnUnitObject(u);
            document.getElementById('s3BoxBarcodeInput').focus();
        }
    }

    function selectReturnUnitObject(u) {
        state.selectedReturnUnit = u;
        state.scannedReturnBoxBarcode = '';
        document.getElementById('s3NoUnitSelected').classList.add('d-none');
        document.getElementById('s3ActiveReturnPanel').classList.remove('d-none');
        document.getElementById('s3RetOrderNum').textContent = `#${u.order_number || u.unit_id}`;
        document.getElementById('s3RetState').textContent = u.state;
        document.getElementById('s3RetProductName').textContent = u.ordered_name || u.ordered_sku;
        document.getElementById('s3RetOrderedSku').textContent = u.ordered_sku;
        document.getElementById('s3RetOrderedSize').textContent = u.ordered_size || '-';
        document.getElementById('s3BoxBarcodeInput').value = '';
        document.getElementById('s3SelfHealBanner').classList.add('d-none');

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

    async function submitReturnDisposition(condition, wrongItemClaim = false) {
        const u = state.selectedReturnUnit;
        if (!u) return;
        const boxInput = document.getElementById('s3BoxBarcodeInput');
        const actualBarcode = boxInput.value.trim() || state.scannedReturnBoxBarcode || (wrongItemClaim ? '' : (u.shipped_sku || u.ordered_sku));
        if (!actualBarcode && !wrongItemClaim) {
            playBuzzer();
            boxInput.focus();
            return;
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

        const agreedPezhvak = document.getElementById('s3AgreedPezhvakReturn')?.checked || false;
        const refundFee = document.getElementById('s3RefundPezhvakFee')?.checked || false;

        try {
            const res = await apiCall('returns_ops.php?action=receive', 'POST', {
                unit_id: u.unit_id,
                actual_scanned_barcode: actualBarcode,
                condition,
                wrong_item_claim: wrongItemClaim,
                agreed_pezhvak_return: agreedPezhvak,
                refund_pezhvak_fee: refundFee,
                is_manager: Boolean(cfg.isManager),
                photo_data: photoData,
                actor_id: currentUserId,
            });
            state.scannedReturnUnitIds.add(u.unit_id);
            state.selectedReturnUnit = null;
            if (fileEl) fileEl.value = '';
            document.getElementById('s3ActiveReturnPanel').classList.add('d-none');
            document.getElementById('s3NoUnitSelected').classList.remove('d-none');
            flashGreenSuccess();
            showToast(res.self_healed ? 'مرجوعی ثبت و مغایرت سایز به‌صورت خودکار اصلاح شد!' : 'مرجوعی با موفقیت در انبار ثبت شد.');
            await refreshHubSummary();
            await loadReturnsQueue();
            document.getElementById('s3LookupInput').value = '';
            document.getElementById('s3LookupInput').focus();
        } catch (err) {
            playBuzzer();
            alert(err.message);
        }
    }

    async function closeReturnBatchLost() {
        const remainingIds = (state.returnsQueue || [])
            .map((r) => r.unit_id)
            .filter((id) => !state.scannedReturnUnitIds.has(id));
        if (remainingIds.length === 0) {
            showToast('اقلام اسکن‌نشده‌ای در صف باقی نمانده است.', 'info');
            return;
        }
        if (!confirm(`آیا مطمئن هستید که ${remainingIds.length} مورد اسکن‌نشده به عنوان «گمشده در مسیر (LOST_SUSPECTED)» با پرونده Claim ثبت شوند؟`)) {
            return;
        }
        try {
            const res = await apiCall('returns_ops.php?action=mark_lost', 'POST', {
                unit_ids: remainingIds,
                actor_id: currentUserId,
            });
            playDing();
            showToast(`${res.marked_lost_count} مورد گمشده و پرونده Claim ثبت شد.`, 'warning');
            await refreshHubSummary();
            await loadReturnsQueue();
        } catch (err) {
            playBuzzer();
            alert(err.message);
        }
    }

    // =========================================================================
    // EVENT BINDINGS & GLOBAL KEYBOARD SHORTCUTS (F1-F4, Enter, ESC)
    // =========================================================================

    document.addEventListener('DOMContentLoaded', () => {
        refreshHubSummary().then(() => loadNormalQueue());
        setInterval(refreshHubSummary, 15000);

        document.getElementById('btnOpenDlqModal')?.addEventListener('click', openDlqModal);
        document.getElementById('s1VendorSelect')?.addEventListener('change', loadNormalQueue);
        document.getElementById('s1BtnBatchHandover')?.addEventListener('click', executeNormalBatchHandover);

        document.getElementById('s1BarcodeInput')?.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                const val = e.target.value.trim();
                if (!val) return;
                e.target.value = '';
                handleNormalScan(val);
            }
        });

        document.getElementById('s2VendorFilter')?.addEventListener('change', loadExpressQueue);
        document.getElementById('s2BarcodeInput')?.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                const val = e.target.value.trim();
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

        document.getElementById('supervisorPinForm')?.addEventListener('submit', async (e) => {
            e.preventDefault();
            const pin = document.getElementById('supPinInput').value;
            if (!state.flashContext) return;
            bootstrap.Modal.getOrCreateInstance(document.getElementById('supervisorPinModal')).hide();
            await handleExpressScan(state.flashContext.barcode, 'AGREED', true, pin);
        });

        document.getElementById('mistakeFixForm')?.addEventListener('submit', async (e) => {
            e.preventDefault();
            try {
                await apiCall('express_ops.php?action=correct_mistake', 'POST', {
                    unit_id: parseInt(document.getElementById('mistakeUnitId').value, 10),
                    actual_shipped_barcode: document.getElementById('mistakeActualBarcode').value.trim(),
                    note: document.getElementById('mistakeNote').value.trim(),
                    actor_id: currentUserId,
                });
                bootstrap.Modal.getOrCreateInstance(document.getElementById('mistakeFixModal')).hide();
                flashGreenSuccess();
                showToast('اشتباه سهوی در دفترکل اصلاح شد.');
                await loadExpressQueue();
            } catch (err) {
                playBuzzer();
                alert(err.message);
            }
        });

        document.getElementById('s3VendorSelect')?.addEventListener('change', loadReturnsQueue);
        document.getElementById('s3LookupInput')?.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                const val = e.target.value.trim();
                if (val) handleReturnLookup(val);
            }
        });
        document.getElementById('s3BoxBarcodeInput')?.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                const val = e.target.value.trim();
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

        document.getElementById('s3AgreedPezhvakReturn')?.addEventListener('change', (e) => {
            const feeCb = document.getElementById('s3RefundPezhvakFee');
            if (feeCb) {
                feeCb.disabled = !e.target.checked;
                if (!e.target.checked) feeCb.checked = false;
            }
        });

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

    window.OpsHub = {
        switchStation,
        dismissFlash,
        openUrgentRecallModal,
        ackUrgentRecall,
        searchDlqSkus,
        mapAndReplayDlq,
        replayDlqOnly,
        selectNormalUnit,
        confirmNormalPrintLock,
        failAndRollbackPrint,
        retryLastNormalScan,
        reprintNormalLabel,
        setExpressSubtab,
        selectExpressOrder,
        submitExpressSubstitution,
        openMistakeModal,
        selectReturnUnit,
    };
})();
