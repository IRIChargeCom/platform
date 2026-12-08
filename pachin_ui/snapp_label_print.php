<?php
/**
 * pachin_ui/snapp_label_print.php
 * چاپ مدل ۱ (مستقیم از مرورگر) برای لیبل‌های بارکد تحویل به انبار اسنپ‌شاپ
 * پشتیبانی از ارسال دسته‌ای با POST، بارگذاری مستقیم از API با GET و انتخاب قالب برچسب / رول ۵۷mm / A4
 */

session_start();
require_once __DIR__ . '/config.php';

if (!isset($_SESSION['user_id']) && !isset($_SESSION['user_role'])) {
    die('<h3 style="text-align:center;margin-top:50px;font-family:Tahoma">لطفاً ابتدا وارد سامانه پاچین شوید.</h3>');
}

$postedPayload = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['payload'])) {
    $decoded = json_decode($_POST['payload'], true);
    if (is_array($decoded)) {
        $postedPayload = $decoded;
    }
}

$getPanelId = trim($_GET['panel_id'] ?? '');
$getInvId   = trim($_GET['inventory_product_id'] ?? '');
$getPickup  = trim($_GET['pickup_time'] ?? '');
$getTitle   = trim($_GET['product_name'] ?? '');
$getSnapp   = trim($_GET['snapp_title'] ?? '');
$getSku     = trim($_GET['sku'] ?? '');
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>چاپ لیبل انبار اسنپ‌شاپ</title>
    <link href="assets/css/vazir.css" rel="stylesheet" type="text/css" />
    <style id="dynamic-page-style">
        @page { size: 50mm 30mm; margin: 0; }
    </style>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: 'Vazirmatn', 'Tahoma', Arial, sans-serif;
            background: #f1f5f9;
            color: #0f172a;
        }
        .toolbar {
            background: #ffffff;
            border-bottom: 1px solid #e2e8f0;
            padding: 12px 20px;
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            position: sticky;
            top: 0;
            z-index: 100;
            box-shadow: 0 2px 10px rgba(0,0,0,0.04);
        }
        .toolbar-group {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 10px;
        }
        .toolbar select, .toolbar button {
            font-family: inherit;
            font-size: 13px;
            padding: 8px 14px;
            border-radius: 10px;
            border: 1px solid #cbd5e1;
            background: #fff;
        }
        .toolbar button {
            cursor: pointer;
            font-weight: 700;
            border: none;
        }
        .btn-print {
            background: #059669;
            color: #fff;
        }
        .btn-print:hover { background: #047857; }
        .btn-thermal {
            background: #7c3aed;
            color: #fff;
        }
        .btn-thermal:hover { background: #6d28d9; }
        .btn-close-win {
            background: #e2e8f0;
            color: #334155;
        }
        .chk-label {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            font-size: 12.5px;
            cursor: pointer;
            user-select: none;
        }

        .labels-stage {
            padding: 20px;
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            justify-content: center;
        }

        /* قالب پیش‌فرض: برچسب 50x30mm */
        .wh-label {
            background: #ffffff;
            border: 1px dashed #94a3b8;
            border-radius: 4px;
            padding: 2mm 2.5mm;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: space-between;
            text-align: center;
            overflow: hidden;
            page-break-inside: avoid;
            break-inside: avoid;
        }

        body.preset-50x30 .wh-label {
            width: 50mm;
            height: 30mm;
        }
        body.preset-roll57 .labels-stage {
            flex-direction: column;
            align-items: center;
            gap: 0;
        }
        body.preset-roll57 .wh-label {
            width: 55mm;
            min-height: 28mm;
            border: none;
            border-bottom: 1px dashed #000;
            border-radius: 0;
            padding: 2.5mm 2mm;
        }
        body.preset-a4-3col .labels-stage {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 4mm;
            max-width: 194mm;
            margin: 0 auto;
        }
        body.preset-a4-3col .wh-label {
            width: 100%;
            min-height: 33mm;
            border: 1px solid #cbd5e1;
        }
        body.preset-a4-4col .labels-stage {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 3mm;
            max-width: 198mm;
            margin: 0 auto;
        }
        body.preset-a4-4col .wh-label {
            width: 100%;
            min-height: 27mm;
            border: 1px solid #cbd5e1;
        }

        .lbl-title {
            font-size: 7.5pt;
            font-weight: 700;
            line-height: 1.25;
            max-height: 2.5em;
            overflow: hidden;
            width: 100%;
            color: #000;
        }
        .lbl-meta {
            font-size: 6.5pt;
            color: #334155;
            font-family: 'Courier New', monospace;
            font-weight: 700;
            width: 100%;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .lbl-barcode-wrap {
            width: 100%;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
        }
        .lbl-barcode-wrap svg {
            max-width: 100%;
            height: auto;
        }
        .lbl-code-text {
            font-family: 'Courier New', monospace;
            font-size: 8pt;
            font-weight: 900;
            letter-spacing: 0.8px;
            color: #000;
            margin-top: 1px;
        }

        .hide-title .lbl-title { display: none; }
        .hide-sku .lbl-sku { display: none; }
        .hide-panel .lbl-panel { display: none; }

        .status-msg {
            margin: 30px auto;
            max-width: 520px;
            background: #fff;
            padding: 24px;
            border-radius: 14px;
            text-align: center;
            box-shadow: 0 4px 16px rgba(0,0,0,0.06);
        }

        @media print {
            .toolbar { display: none !important; }
            body { background: #fff !important; }
            .labels-stage { padding: 0 !important; gap: 0 !important; }
            body.preset-50x30 .wh-label {
                border: none !important;
                border-radius: 0 !important;
                page-break-after: always;
                break-after: page;
            }
            body.preset-50x30 .wh-label:last-child {
                page-break-after: auto;
                break-after: auto;
            }
            body.preset-a4-3col .labels-stage { gap: 3mm !important; }
            body.preset-a4-4col .labels-stage { gap: 2mm !important; }
        }
    </style>
</head>
<body class="preset-50x30">

<div class="toolbar">
    <div class="toolbar-group">
        <strong>🖨️ چاپ لیبل انبار اسنپ</strong>
        <span id="labels-count-badge" style="background:#ecfdf5;color:#047857;padding:4px 10px;border-radius:20px;font-size:12px;font-weight:700;">۰ لیبل</span>
        <select id="preset-select" onchange="applyPreset(this.value)">
            <option value="50x30">برچسب حرارتی ۵۰×۳۰mm (تکی)</option>
            <option value="roll57">رول حرارتی ۵۷mm پیوسته</option>
            <option value="a4-3col">برگه A4 (۳ ستونه)</option>
            <option value="a4-4col">برگه A4 (۴ ستونه)</option>
        </select>
        <label class="chk-label"><input type="checkbox" id="chk-show-title" checked onchange="toggleField('title', this.checked)"> نام کالا</label>
        <label class="chk-label"><input type="checkbox" id="chk-show-sku" checked onchange="toggleField('sku', this.checked)"> SKU</label>
        <label class="chk-label"><input type="checkbox" id="chk-show-panel" onchange="toggleField('panel', this.checked)"> نام پنل</label>
    </div>
    <div class="toolbar-group">
        <button type="button" class="btn-thermal" onclick="sendToThermalQueue()" id="btn-send-thermal">⚡ ارسال به پرینتر حرارتی (مامور محلی)</button>
        <button type="button" class="btn-print" onclick="window.print()">🖨️ پرینت مستقیم مرورگر</button>
        <button type="button" class="btn-close-win" onclick="window.close()">بستن</button>
    </div>
</div>

<div id="labels-stage" class="labels-stage">
    <div class="status-msg">در حال آماده‌سازی لیبل‌ها...</div>
</div>

<script src="assets/js/JsBarcode.all.min.js"></script>
<script>
const POSTED_PAYLOAD = <?= json_encode($postedPayload, JSON_UNESCAPED_UNICODE) ?>;
const GET_PARAMS = {
    panel_id: <?= json_encode($getPanelId) ?>,
    inventory_product_id: <?= json_encode($getInvId) ?>,
    pickup_time: <?= json_encode($getPickup) ?>,
    product_name: <?= json_encode($getTitle) ?>,
    snapp_title: <?= json_encode($getSnapp) ?>,
    sku: <?= json_encode($getSku) ?>
};
const CENTRAL_API_BASE = <?= json_encode(rtrim(API_BASE_URL, '/')) ?>;
const UI_KEY = <?= json_encode(defined('UI_API_KEY') ? UI_API_KEY : '') ?>;

let loadedItems = [];

function escapeHtml(str) {
    if (str === null || str === undefined) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

function applyPreset(preset) {
    document.body.classList.remove('preset-50x30', 'preset-roll57', 'preset-a4-3col', 'preset-a4-4col');
    document.body.classList.add('preset-' + preset);
    const pageStyle = document.getElementById('dynamic-page-style');
    if (preset === '50x30') {
        pageStyle.textContent = '@page { size: 50mm 30mm; margin: 0; }';
    } else if (preset === 'roll57') {
        pageStyle.textContent = '@page { size: 57mm auto; margin: 0; }';
    } else if (preset === 'a4-3col') {
        pageStyle.textContent = '@page { size: A4 portrait; margin: 8mm; }';
    } else {
        pageStyle.textContent = '@page { size: A4 portrait; margin: 6mm; }';
    }
}

function toggleField(field, visible) {
    document.body.classList.toggle('hide-' + field, !visible);
}

function renderLabels(items) {
    loadedItems = items || [];
    const stage = document.getElementById('labels-stage');
    const badge = document.getElementById('labels-count-badge');
    badge.textContent = `${loadedItems.length} لیبل`;

    if (!loadedItems.length) {
        stage.innerHTML = '<div class="status-msg">هیچ لیبلی برای چاپ یافت نشد. ممکن است اسنپ هنوز برای این تاریخ لیبل تولید نکرده باشد.</div>';
        return;
    }

    stage.innerHTML = '';
    loadedItems.forEach((item, idx) => {
        const barcode = String(item.barcode || item.label || '').trim();
        const title = String(item.product_name || item.snapp_title || 'کالای انبار اسنپ').trim();
        const sku = String(item.sku || '').trim();
        const panel = String(item.panel_label || '').trim();

        const div = document.createElement('div');
        div.className = 'wh-label';
        div.innerHTML = `
            <div class="lbl-title">${escapeHtml(title)}</div>
            <div class="lbl-barcode-wrap">
                <svg id="bc-${idx}"></svg>
                <div class="lbl-code-text">${escapeHtml(barcode)}</div>
            </div>
            <div class="lbl-meta">
                ${sku ? `<span class="lbl-sku">SKU: ${escapeHtml(sku)}</span>` : ''}
                ${panel ? `<span class="lbl-panel">${sku ? ' | ' : ''}${escapeHtml(panel)}</span>` : ''}
            </div>
        `;
        stage.appendChild(div);

        try {
            JsBarcode(`#bc-${idx}`, barcode, {
                format: 'CODE128',
                width: 1.5,
                height: 36,
                displayValue: false,
                margin: 2
            });
        } catch (e) {
            const svg = document.getElementById(`bc-${idx}`);
            if (svg && svg.parentElement) {
                svg.parentElement.innerHTML = `<div style="color:#dc2626;font-size:10px">خطا در بارکد: ${escapeHtml(barcode)}</div>`;
            }
        }
    });

    if (!document.getElementById('chk-show-panel').checked) {
        document.body.classList.add('hide-panel');
    }
}

async function sendToThermalQueue() {
    if (!loadedItems.length) {
        alert('هیچ لیبلی در لیست نیست.');
        return;
    }
    const btn = document.getElementById('btn-send-thermal');
    const prev = btn.textContent;
    btn.disabled = true;
    btn.textContent = 'در حال ارسال به صف...';

    try {
        const first = loadedItems[0] || {};
        const res = await fetch(`${CENTRAL_API_BASE}/print_queue.php`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-Api-Key': UI_KEY
            },
            body: JSON.stringify({
                action: 'enqueue',
                print_type: 'WAREHOUSE_LABEL',
                inventory_product_id: GET_PARAMS.inventory_product_id || '',
                product_name: first.product_name || GET_PARAMS.product_name || 'لیبل انبار اسنپ',
                sku: first.sku || GET_PARAMS.sku || '',
                panel_label: first.panel_label || '',
                pickup_time: first.pickup_time || GET_PARAMS.pickup_time || '',
                labels: loadedItems
            })
        });
        const data = await res.json();
        if (data.success) {
            alert('✅ ' + (data.message || 'لیبل‌ها در صف چاپ حرارتی ثبت شدند.'));
        } else {
            alert('❌ ' + (data.message || 'خطا در ثبت صف پرینت.'));
        }
    } catch (e) {
        alert('خطا در ارتباط با سرور مرکزی: ' + e.message);
    } finally {
        btn.disabled = false;
        btn.textContent = prev;
    }
}

document.addEventListener('DOMContentLoaded', async () => {
    if (POSTED_PAYLOAD && Array.isArray(POSTED_PAYLOAD.labels)) {
        renderLabels(POSTED_PAYLOAD.labels);
        return;
    }

    if (GET_PARAMS.inventory_product_id) {
        try {
            const qs = new URLSearchParams({
                action: 'get_normal_labels',
                inventory_product_id: GET_PARAMS.inventory_product_id,
                panel_id: GET_PARAMS.panel_id,
                pickup_time: GET_PARAMS.pickup_time,
                sku: GET_PARAMS.sku
            });
            const res = await fetch(`snapp_action.php?${qs.toString()}`);
            const json = await res.json();
            if (!json.success || !json.data) {
                document.getElementById('labels-stage').innerHTML = `<div class="status-msg">${escapeHtml(json.message || 'خطا در دریافت لیبل‌ها')}</div>`;
                return;
            }
            const d = json.data;
            const title = d.pachin_title || GET_PARAMS.product_name || GET_PARAMS.snapp_title || 'کالای انبار اسنپ';
            const items = (d.labels || []).map(code => ({
                barcode: code,
                product_name: title,
                snapp_title: GET_PARAMS.snapp_title || '',
                sku: GET_PARAMS.sku || '',
                panel_label: d.panel_label || '',
                pickup_time: d.pickup_time || GET_PARAMS.pickup_time || ''
            }));
            renderLabels(items);
        } catch (err) {
            document.getElementById('labels-stage').innerHTML = `<div class="status-msg">خطا در ارتباط با سرور: ${escapeHtml(err.message)}</div>`;
        }
        return;
    }

    document.getElementById('labels-stage').innerHTML = '<div class="status-msg">داده‌ای برای چاپ ارسال نشده است.</div>';
});
</script>
</body>
</html>
