<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../services/oms/OutboxService.php';

oms_require_method('GET');

oms_handle_endpoint(function (PDO $db): array {
    $sku = trim((string) ($_GET['sku'] ?? ''));
    if ($sku === '') {
        throw new OmsValidationException('Query parameter sku is required.');
    }

    $outbox = new OutboxService($db);
    $atp = $outbox->calculateSkuAtp($sku);

    $stmt = $db->prepare(
        "SELECT l.code AS location_code, l.location_type, l.owner_type,
                COALESCE(b.on_hand, 0) AS on_hand, COALESCE(b.stock_version, 1) AS stock_version,
                COALESCE(res.active_reserved, 0) AS active_reserved
         FROM oms_locations l
         LEFT JOIN oms_stock_balances b ON b.location_id = l.id AND b.sku = :sku_bal
         LEFT JOIN (
             SELECT location_id, SUM(qty) AS active_reserved
             FROM oms_reservations
             WHERE sku = :sku_res AND status = 'ACTIVE'
             GROUP BY location_id
         ) res ON res.location_id = l.id
         WHERE l.is_sellable_online = 1
         ORDER BY l.allocation_priority ASC, l.id ASC"
    );
    $stmt->execute([':sku_bal' => $sku, ':sku_res' => $sku]);
    $locations = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $pushStmt = $db->prepare(
        "SELECT p.*, v.vendor_code, v.label AS vendor_label
         FROM oms_channel_stock_push p
         INNER JOIN oms_vendors v ON v.id = p.vendor_id
         WHERE p.local_sku = :sku
         ORDER BY p.vendor_id ASC"
    );
    $pushStmt->execute([':sku' => $sku]);
    $channelPushes = $pushStmt->fetchAll(PDO::FETCH_ASSOC);

    return [
        'sku' => $sku,
        'atp' => $atp,
        'locations' => $locations,
        'channel_pushes' => $channelPushes,
    ];
}, false, false);
