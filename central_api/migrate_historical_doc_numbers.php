<?php
// central_api/migrate_historical_doc_numbers.php
// اسکریپت مهاجرت داده‌های قدیمی برای بازسازی اسنپ‌شات‌ها و اصلاح شماره اسناد

header('Content-Type: text/plain; charset=UTF-8');

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/Database.php';

function getDocumentSourceFromEventType(string $eventType): ?string {
    if (str_contains($eventType, 'PURCHASE_ORDER')) {
        return 'vorod_order';
    }
    if (str_contains($eventType, 'PROFORMA')) {
        return 'khoroj_order';
    }
    if (str_contains($eventType, 'VOROD') || str_contains($eventType, 'PURCHASE') || str_contains($eventType, 'SALE_RETURN')) {
        return 'vorod';
    }
    if (str_contains($eventType, 'KHOROJ') || str_contains($eventType, 'SALE_INVOICE')) {
        return 'khoroj';
    }
    return null;
}

try {
    $database = new Database();
    $db = $database->getConnection();

    echo "=== شروع عملیات مهاجرت داده‌های تاریخی ===\n";

    // 1. دریافت تمام لاگ‌های رویدادها از جدول events_log
    $stmt = $db->query("SELECT id, event_type, payload, created_at FROM events_log ORDER BY id ASC");
    $events = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo "تعداد کل لاگ‌های یافت شده: " . count($events) . "\n";

    $snapshots_reconstructed = 0;
    $movements_updated = 0;

    foreach ($events as $event) {
        $payload = json_decode($event['payload'], true);
        if (!$payload) continue;

        // استخراج اطلاعات اصلی از payload
        $originalPayload = $payload['original_payload'] ?? null;
        if (!$originalPayload) continue;

        $eventType = $originalPayload['EventType'] ?? null;
        $documentCode = $originalPayload['DocumentCode'] ?? null;
        $snapshot = $originalPayload['Snapshot'] ?? null;

        if (!$eventType || !$documentCode || !$snapshot) continue;

        $documentSource = getDocumentSourceFromEventType($eventType);
        if (!$documentSource) continue;

        // الف) بازسازی اسنپ‌شات در جدول accounting_document_snapshots (به ویژه برای اسناد SKIPPED)
        // بررسی اینکه آیا اسنپ‌شات قبلاً ذخیره شده یا خیر
        $checkStmt = $db->prepare("
            SELECT COUNT(*) FROM accounting_document_snapshots 
            WHERE document_code = :doc_code AND document_type = :doc_type
        ");
        $checkStmt->execute([
            ':doc_code' => $documentCode,
            ':doc_type' => $documentSource
        ]);
        $exists = $checkStmt->fetchColumn() > 0;

        if (!$exists) {
            $insertStmt = $db->prepare("
                INSERT INTO accounting_document_snapshots (document_code, document_type, snapshot_data, last_updated_at)
                VALUES (:doc_code, :doc_type, :snapshot_data, :updated_at)
            ");
            $insertStmt->execute([
                ':doc_code' => $documentCode,
                ':doc_type' => $documentSource,
                ':snapshot_data' => json_encode($snapshot, JSON_UNESCAPED_UNICODE),
                ':updated_at' => $event['created_at']
            ]);
            $snapshots_reconstructed++;
        }

        // ب) اصلاح شماره اسناد در جدول inventory_movements
        // استخراج شماره فاکتور واقعی (InvoiceNumber / fshom)
        $invoiceNumber = $snapshot['Header']['InvoiceNumber'] ?? null;
        if ($invoiceNumber !== null) {
            // یافتن و بروزرسانی لاگ‌های حرکتی که با کد داخلی (documentCode) ثبت شده‌اند
            $updateStmt = $db->prepare("
                UPDATE inventory_movements 
                SET reference_id = :invoice_num 
                WHERE reference_id = :doc_code
            ");
            $updateStmt->execute([
                ':invoice_num' => (string)$invoiceNumber,
                ':doc_code' => (string)$documentCode
            ]);
            $rowsAffected = $updateStmt->rowCount();
            if ($rowsAffected > 0) {
                $movements_updated += $rowsAffected;
                echo "بروزرسانی سند کد {$documentCode} به شماره واقعی فاکتور {$invoiceNumber} (تعداد ردیف‌های اصلاح شده: {$rowsAffected})\n";
            }
        }
    }

    echo "=== پایان عملیات مهاجرت ===\n";
    echo "تعداد اسنپ‌شات‌های بازسازی شده: {$snapshots_reconstructed}\n";
    echo "تعداد ردیف‌های تاریخچه اصلاح شده: {$movements_updated}\n";

} catch (Throwable $e) {
    echo "خطا در اجرای مهاجرت: " . $e->getMessage() . "\n";
}
