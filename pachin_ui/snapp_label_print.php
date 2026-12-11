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
    <link rel="stylesheet" href="assets/css/snapp_label_print.css?v=<?= filemtime(__DIR__ . '/assets/css/snapp_label_print.css') ?>">
</head>
<body class="preset-50x30 panel-style-pill-dark">

<div class="toolbar">
    <div class="toolbar-row">
        <div class="toolbar-group">
            <strong>🖨️ چاپ لیبل انبار اسنپ</strong>
            <span id="labels-count-badge" style="background:#ecfdf5;color:#047857;padding:4px 10px;border-radius:20px;font-size:12px;font-weight:700;">۰ لیبل</span>
            <select id="preset-select" onchange="onStyleSettingChange()">
                <option value="50x30">برچسب حرارتی ۵۰×۳۰mm (تکی)</option>
                <option value="roll57">رول حرارتی ۵۷mm پیوسته</option>
                <option value="a4-3col">برگه A4 (۳ ستونه)</option>
                <option value="a4-4col">برگه A4 (۴ ستونه)</option>
            </select>
            <label class="chk-label"><input type="checkbox" id="chk-show-panel" checked onchange="onStyleSettingChange()"> نام فروشگاه</label>
            <label class="chk-label"><input type="checkbox" id="chk-show-title" checked onchange="onStyleSettingChange()"> نام کالا</label>
            <label class="chk-label"><input type="checkbox" id="chk-show-sku" checked onchange="onStyleSettingChange()"> SKU</label>
            <button type="button" class="btn-style-toggle" onclick="toggleStylePanel()">🎨 شخصی‌سازی استایل</button>
        </div>
        <div class="toolbar-group">
            <button type="button" class="btn-thermal" onclick="sendToThermalQueue()" id="btn-send-thermal">⚡ ارسال به پرینتر حرارتی (مامور محلی)</button>
            <button type="button" class="btn-print" onclick="window.print()">🖨️ پرینت مستقیم مرورگر</button>
            <button type="button" class="btn-close-win" onclick="window.close()">بستن</button>
        </div>
    </div>

    <div id="toolbar-style-row" class="toolbar-row toolbar-style-row d-none">
        <div class="style-ctrl">
            <span>جایگاه فروشگاه:</span>
            <select id="st-panel-pos" onchange="onStyleSettingChange()">
                <option value="top">بالای لیبل (هدر)</option>
                <option value="bottom">پایین لیبل (کنار SKU)</option>
            </select>
        </div>
        <div class="style-ctrl">
            <span>استایل فروشگاه:</span>
            <select id="st-panel-style" onchange="onStyleSettingChange()">
                <option value="pill-dark">کادر مشکی بولد</option>
                <option value="pill-outline">کادر خط‌دار بولد</option>
                <option value="bold-plain">متن ساده بولد</option>
            </select>
        </div>
        <div class="style-ctrl">
            <span>فونت فروشگاه (pt):</span>
            <input type="number" id="st-panel-size" min="6.5" max="13" step="0.5" value="8.5" style="width:62px;" onchange="onStyleSettingChange()">
        </div>
        <div class="style-ctrl">
            <span>فونت کالا (pt):</span>
            <input type="number" id="st-title-size" min="6" max="11" step="0.5" value="7.5" style="width:62px;" onchange="onStyleSettingChange()">
        </div>
        <div class="style-ctrl">
            <span>ارتفاع بارکد:</span>
            <input type="number" id="st-bc-height" min="24" max="58" step="2" value="36" style="width:62px;" onchange="onStyleSettingChange()">
        </div>
        <div class="style-ctrl">
            <span>ضخامت خط:</span>
            <input type="number" id="st-bc-width" min="1.1" max="2.2" step="0.1" value="1.5" style="width:62px;" onchange="onStyleSettingChange()">
        </div>
        <button type="button" class="btn-reset-style" onclick="resetWebPrintStyle()">بازنشانی پیش‌فرض</button>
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

const WEB_STYLE_STORAGE_KEY = 'snapp_web_label_style_v1';
const DEFAULT_WEB_STYLE = {
    preset: '50x30',
    showPanel: true,
    showTitle: true,
    showSku: true,
    panelPos: 'top',
    panelStyle: 'pill-dark',
    panelSize: 8.5,
    titleSize: 7.5,
    bcHeight: 36,
    bcWidth: 1.5
};

let loadedItems = [];
let currentWebStyle = { ...DEFAULT_WEB_STYLE };

function escapeHtml(str) {
    if (str === null || str === undefined) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

function toggleStylePanel() {
    document.getElementById('toolbar-style-row')?.classList.toggle('d-none');
}

function loadSavedWebStyle() {
    try {
        const raw = localStorage.getItem(WEB_STYLE_STORAGE_KEY);
        if (raw) {
            currentWebStyle = { ...DEFAULT_WEB_STYLE, ...JSON.parse(raw) };
        }
    } catch (e) {}

    document.getElementById('preset-select').value = currentWebStyle.preset;
    document.getElementById('chk-show-panel').checked = !!currentWebStyle.showPanel;
    document.getElementById('chk-show-title').checked = !!currentWebStyle.showTitle;
    document.getElementById('chk-show-sku').checked = !!currentWebStyle.showSku;
    document.getElementById('st-panel-pos').value = currentWebStyle.panelPos;
    document.getElementById('st-panel-style').value = currentWebStyle.panelStyle;
    document.getElementById('st-panel-size').value = currentWebStyle.panelSize;
    document.getElementById('st-title-size').value = currentWebStyle.titleSize;
    document.getElementById('st-bc-height').value = currentWebStyle.bcHeight;
    document.getElementById('st-bc-width').value = currentWebStyle.bcWidth;

    applyWebStyleToDom();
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

function applyWebStyleToDom() {
    applyPreset(currentWebStyle.preset);
    document.body.classList.toggle('hide-panel', !currentWebStyle.showPanel);
    document.body.classList.toggle('hide-title', !currentWebStyle.showTitle);
    document.body.classList.toggle('hide-sku', !currentWebStyle.showSku);

    document.body.classList.remove('panel-style-pill-dark', 'panel-style-pill-outline', 'panel-style-bold-plain');
    document.body.classList.add('panel-style-' + currentWebStyle.panelStyle);

    const rootStyle = document.documentElement.style;
    rootStyle.setProperty('--lbl-panel-size', `${currentWebStyle.panelSize}pt`);
    rootStyle.setProperty('--lbl-title-size', `${currentWebStyle.titleSize}pt`);
}

function onStyleSettingChange() {
    const prevPos = currentWebStyle.panelPos;
    const prevBcH = currentWebStyle.bcHeight;
    const prevBcW = currentWebStyle.bcWidth;

    currentWebStyle = {
        preset: document.getElementById('preset-select').value,
        showPanel: document.getElementById('chk-show-panel').checked,
        showTitle: document.getElementById('chk-show-title').checked,
        showSku: document.getElementById('chk-show-sku').checked,
        panelPos: document.getElementById('st-panel-pos').value,
        panelStyle: document.getElementById('st-panel-style').value,
        panelSize: Math.max(6.5, Math.min(13, Number(document.getElementById('st-panel-size').value) || 8.5)),
        titleSize: Math.max(6, Math.min(11, Number(document.getElementById('st-title-size').value) || 7.5)),
        bcHeight: Math.max(24, Math.min(58, Number(document.getElementById('st-bc-height').value) || 36)),
        bcWidth: Math.max(1.1, Math.min(2.2, Number(document.getElementById('st-bc-width').value) || 1.5))
    };

    try { localStorage.setItem(WEB_STYLE_STORAGE_KEY, JSON.stringify(currentWebStyle)); } catch (e) {}
    applyWebStyleToDom();

    if (loadedItems.length > 0 && (prevPos !== currentWebStyle.panelPos || prevBcH !== currentWebStyle.bcHeight || prevBcW !== currentWebStyle.bcWidth)) {
        renderLabels(loadedItems);
    }
}

function resetWebPrintStyle() {
    currentWebStyle = { ...DEFAULT_WEB_STYLE };
    try { localStorage.removeItem(WEB_STYLE_STORAGE_KEY); } catch (e) {}
    loadSavedWebStyle();
    if (loadedItems.length > 0) renderLabels(loadedItems);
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
    const panelOnTop = currentWebStyle.panelPos !== 'bottom';

    loadedItems.forEach((item, idx) => {
        const barcode = String(item.barcode || item.label || '').trim();
        const title = String(item.product_name || item.snapp_title || 'کالای انبار اسنپ').trim();
        const sku = String(item.sku || '').trim();
        const panel = String(item.panel_label || '').trim();

        const panelHtml = panel ? `<span class="lbl-panel-badge">${escapeHtml(panel)}</span>` : '';

        const div = document.createElement('div');
        div.className = 'wh-label';
        div.innerHTML = `
            ${panelOnTop ? panelHtml : ''}
            <div class="lbl-title">${escapeHtml(title)}</div>
            <div class="lbl-barcode-wrap">
                <svg id="bc-${idx}"></svg>
                <div class="lbl-code-text">${escapeHtml(barcode)}</div>
            </div>
            <div class="lbl-meta">
                ${!panelOnTop ? panelHtml : ''}
                ${sku ? `<span class="lbl-sku">SKU: ${escapeHtml(sku)}</span>` : ''}
            </div>
        `;
        stage.appendChild(div);

        try {
            JsBarcode(`#bc-${idx}`, barcode, {
                format: 'CODE128',
                width: currentWebStyle.bcWidth,
                height: currentWebStyle.bcHeight,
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

    applyWebStyleToDom();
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
    loadSavedWebStyle();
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
