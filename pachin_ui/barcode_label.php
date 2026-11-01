<?php
/**
 * چاپ لیبل بارکد بسته (Pack Label Generator)
 * 
 * باز شدن با: barcode_label.php?pack_id=5
 * یا چندتایی: barcode_label.php?pack_ids=5,6,7
 * 
 * خروجی: صفحه قابل پرینت با بارکد Code128 (SVG) + اطلاعات بسته
 */

require_once __DIR__ . '/includes/api_client.php';
session_start();

// خواندن پارامترها
$packIds = [];
if (!empty($_GET['pack_id'])) {
    $packIds = [(int)$_GET['pack_id']];
} elseif (!empty($_GET['pack_ids'])) {
    $packIds = array_map('intval', explode(',', $_GET['pack_ids']));
}

if (empty($packIds)) {
    die('<h2 style="text-align:center;margin-top:50px;font-family:Tahoma">⚠️ pack_id یا pack_ids الزامی است.</h2>');
}

// واکشی اطلاعات بسته‌ها از API
$packs = [];
foreach ($packIds as $pid) {
    try {
        $data = apiRequest("bulk_packs.php?id={$pid}");
        if (!empty($data['data'])) {
            $packs[] = $data['data'];
        }
    } catch(Exception $e) {}
}

if (empty($packs)) {
    die('<h2 style="text-align:center;margin-top:50px;font-family:Tahoma">❌ بسته‌ای یافت نشد.</h2>');
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <title>چاپ لیبل بسته</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        @page { 
            size: 100mm 60mm; 
            margin: 0; 
        }
        body { 
            font-family: 'Tahoma', 'Vazirmatn', Arial, sans-serif; 
            background: #f0f2f5;
        }
        
        .label-container {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            padding: 15px;
            justify-content: center;
        }
        
        .label {
            width: 95mm;
            min-height: 55mm;
            border: 2px solid #333;
            border-radius: 6px;
            padding: 8px 12px;
            background: #fff;
            display: flex;
            flex-direction: column;
            page-break-inside: avoid;
            break-inside: avoid;
        }
        
        .label-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            border-bottom: 2px solid #333;
            padding-bottom: 5px;
            margin-bottom: 6px;
        }
        .label-header .brand {
            font-size: 14pt;
            font-weight: 900;
            letter-spacing: 1px;
        }
        .label-header .logo {
            width: 24px; height: 24px;
            background: linear-gradient(135deg, #667eea, #764ba2);
            border-radius: 6px;
            display: flex; align-items: center; justify-content: center;
            color: #fff; font-weight: bold; font-size: 12px;
        }
        
        .label-body {
            flex: 1;
            display: flex;
            flex-direction: column;
            gap: 3px;
        }
        
        .label-row {
            display: flex;
            justify-content: space-between;
            font-size: 9pt;
        }
        .label-row .key { color: #666; font-weight: 600; }
        .label-row .val { font-weight: 700; color: #111; }
        
        .barcode-area {
            text-align: center;
            margin-top: 6px;
            border-top: 1px dashed #ccc;
            padding-top: 6px;
        }
        .barcode-area svg { max-width: 100%; height: 30px; }
        .barcode-text {
            font-family: 'Courier New', monospace;
            font-size: 10pt;
            font-weight: 900;
            letter-spacing: 2px;
            margin-top: 2px;
        }
        
        /* Print Controls */
        .print-controls {
            text-align: center;
            padding: 15px;
            background: #fff;
            border-bottom: 1px solid #ddd;
        }
        .print-controls button {
            padding: 10px 30px;
            font-size: 14px;
            font-weight: 700;
            border: none;
            border-radius: 12px;
            cursor: pointer;
            margin: 0 5px;
        }
        .btn-print {
            background: linear-gradient(135deg, #667eea, #764ba2);
            color: #fff;
        }
        .btn-back {
            background: #f1f5f9;
            color: #475569;
        }
        
        @media print {
            .print-controls { display: none !important; }
            body { background: #fff; }
            .label-container { padding: 0; gap: 0; }
            .label { 
                border-radius: 0; 
                width: 100mm; 
                min-height: 60mm;
                margin: 0;
            }
        }
    </style>
</head>
<body>

<div class="print-controls">
    <button class="btn-print" onclick="window.print()">
        🖨️ پرینت لیبل‌ها
    </button>
    <button class="btn-back" onclick="history.back()">
        ← بازگشت
    </button>
    <span style="margin-right:15px;color:#64748b;font-size:0.9rem">
        تعداد: <strong><?php echo count($packs); ?></strong> لیبل
    </span>
</div>

<div class="label-container">
<?php foreach ($packs as $pack): 
    $uid = $pack['pack_uid'] ?? 'N/A';
    $brand = $pack['brand_name'] ?? $pack['product_name'] ?? '-';
    $model = $pack['model_name'] ?? '';
    $qty = $pack['current_quantity'] ?? $pack['initial_quantity'] ?? 0;
    $warehouse = $pack['warehouse_name'] ?? '-';
    $date = date('Y/m/d');
    $price = $pack['calculated_toman_price'] ?? 0;
?>
<div class="label">
    <div class="label-header">
        <span class="brand"><?php echo htmlspecialchars($brand); ?></span>
        <div class="logo">P</div>
    </div>
    <div class="label-body">
        <?php if ($model): ?>
        <div class="label-row">
            <span class="key">مدل:</span>
            <span class="val"><?php echo htmlspecialchars($model); ?></span>
        </div>
        <?php endif; ?>
        <div class="label-row">
            <span class="key">تعداد:</span>
            <span class="val"><?php echo $qty; ?> عدد</span>
        </div>
        <div class="label-row">
            <span class="key">انبار:</span>
            <span class="val"><?php echo htmlspecialchars($warehouse); ?></span>
        </div>
        <?php if ($price > 0): ?>
        <div class="label-row">
            <span class="key">قیمت:</span>
            <span class="val"><?php echo number_format($price); ?> تومان</span>
        </div>
        <?php endif; ?>
        <div class="label-row">
            <span class="key">تاریخ:</span>
            <span class="val"><?php echo $date; ?></span>
        </div>
    </div>
    <div class="barcode-area">
        <svg class="barcode-svg" data-value="<?php echo htmlspecialchars($uid); ?>"></svg>
        <div class="barcode-text"><?php echo htmlspecialchars($uid); ?></div>
    </div>
</div>
<?php endforeach; ?>
</div>

<!-- JsBarcode (Lightweight, No Dependencies) -->
<script src="https://cdn.jsdelivr.net/npm/jsbarcode@3.11.6/dist/JsBarcode.all.min.js"></script>
<script>
document.querySelectorAll('.barcode-svg').forEach(svg => {
    try {
        JsBarcode(svg, svg.dataset.value, {
            format: "CODE128",
            width: 1.5,
            height: 30,
            displayValue: false,
            margin: 0
        });
    } catch(e) {
        svg.parentElement.innerHTML = '<div style="color:red;font-size:8pt">خطا در تولید بارکد</div>';
    }
});
</script>

</body>
</html>
