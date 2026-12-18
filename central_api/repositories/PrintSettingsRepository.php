<?php
/**
 * PrintSettingsRepository
 *
 * مخزن یکپارچه تنظیمات چاپ (چاپ خودکار سفارش، بارکد اقلام، فیش ۵۷mm، لیبل BIXOLON و وضعیت مامور محلی).
 */
class PrintSettingsRepository
{
    private PDO $conn;

    public const KEY_PRINT_SETTINGS = 'print_settings';
    public const KEY_LABEL_SETTINGS = 'snapp_warehouse_label_settings';
    public const KEY_HUB_UNIT_MODE  = 'unit_barcode_print_mode';
    public const AGENT_ONLINE_TTL_SEC = 420; // 7 دقیقه (پینگ هر ۵ دقیقه)

    public function __construct(PDO $db)
    {
        $this->conn = $db;
    }

    public function getDefaultPrintSettings(): array
    {
        return [
            'auto_print_new_orders'                => true,
            'auto_print_unit_barcodes_with_invoice' => true,
            'unit_barcode_print_mode'              => 'RECEIPT_57MM', // RECEIPT_57MM | BIXOLON
            'receipt_header_title'                 => 'برگه آماده‌سازی و تحویل',
            'receipt_show_phone'                   => true,
            'receipt_copies'                       => 1,
            'receipt_promo_enabled'                => true,
            'receipt_promo_text'                   => 'از خرید شما سپاسگزاریم! برای مشاهده مدل‌های جدید و سفارش مستقیم با ما در تماس باشید:',
            'receipt_promo_phone'                  => '',
        ];
    }

    public function getPrintSettings(): array
    {
        $defaults = $this->getDefaultPrintSettings();
        try {
            $stmt = $this->conn->prepare(
                "SELECT setting_value FROM system_settings WHERE setting_key = :k LIMIT 1"
            );
            $stmt->execute([':k' => self::KEY_PRINT_SETTINGS]);
            $raw = $stmt->fetchColumn();
            if ($raw) {
                $decoded = json_decode((string)$raw, true);
                if (is_array($decoded)) {
                    $merged = array_merge($defaults, $decoded);
                    $merged['auto_print_new_orders'] = !empty($merged['auto_print_new_orders']);
                    $merged['auto_print_unit_barcodes_with_invoice'] = !empty($merged['auto_print_unit_barcodes_with_invoice']);
                    $merged['unit_barcode_print_mode'] = $this->normalizeUnitBarcodeMode((string)($merged['unit_barcode_print_mode'] ?? 'RECEIPT_57MM'));
                    $merged['receipt_header_title'] = trim((string)($merged['receipt_header_title'] ?? '')) ?: $defaults['receipt_header_title'];
                    $merged['receipt_show_phone'] = !empty($merged['receipt_show_phone']);
                    $merged['receipt_copies'] = max(1, min(3, (int)($merged['receipt_copies'] ?? 1)));
                    $merged['receipt_promo_enabled'] = array_key_exists('receipt_promo_enabled', $merged) ? !empty($merged['receipt_promo_enabled']) : true;
                    $merged['receipt_promo_text'] = trim((string)($merged['receipt_promo_text'] ?? $defaults['receipt_promo_text']));
                    $merged['receipt_promo_phone'] = trim((string)($merged['receipt_promo_phone'] ?? ''));
                    return $merged;
                }
            }
        } catch (Throwable $e) {
            // fallback to defaults
        }
        return $defaults;
    }

    public function savePrintSettings(array $input): array
    {
        $curr = $this->getPrintSettings();
        $clean = [
            'auto_print_new_orders' => array_key_exists('auto_print_new_orders', $input)
                ? $this->toBool($input['auto_print_new_orders'])
                : $curr['auto_print_new_orders'],
            'auto_print_unit_barcodes_with_invoice' => array_key_exists('auto_print_unit_barcodes_with_invoice', $input)
                ? $this->toBool($input['auto_print_unit_barcodes_with_invoice'])
                : $curr['auto_print_unit_barcodes_with_invoice'],
            'unit_barcode_print_mode' => array_key_exists('unit_barcode_print_mode', $input)
                ? $this->normalizeUnitBarcodeMode((string)$input['unit_barcode_print_mode'])
                : $curr['unit_barcode_print_mode'],
            'receipt_header_title' => array_key_exists('receipt_header_title', $input)
                ? (mb_substr(trim((string)$input['receipt_header_title']), 0, 80, 'UTF-8') ?: 'برگه آماده‌سازی و تحویل')
                : $curr['receipt_header_title'],
            'receipt_show_phone' => array_key_exists('receipt_show_phone', $input)
                ? $this->toBool($input['receipt_show_phone'])
                : $curr['receipt_show_phone'],
            'receipt_copies' => array_key_exists('receipt_copies', $input)
                ? max(1, min(3, (int)$input['receipt_copies']))
                : (int)$curr['receipt_copies'],
            'receipt_promo_enabled' => array_key_exists('receipt_promo_enabled', $input)
                ? $this->toBool($input['receipt_promo_enabled'])
                : $curr['receipt_promo_enabled'],
            'receipt_promo_text' => array_key_exists('receipt_promo_text', $input)
                ? mb_substr(trim((string)$input['receipt_promo_text']), 0, 300, 'UTF-8')
                : $curr['receipt_promo_text'],
            'receipt_promo_phone' => array_key_exists('receipt_promo_phone', $input)
                ? mb_substr(trim((string)$input['receipt_promo_phone']), 0, 120, 'UTF-8')
                : $curr['receipt_promo_phone'],
        ];

        $stmt = $this->conn->prepare(
            "INSERT INTO system_settings (setting_key, setting_value, description)
             VALUES (:k, :v, :d)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
        );
        $stmt->execute([
            ':k' => self::KEY_PRINT_SETTINGS,
            ':v' => json_encode($clean, JSON_UNESCAPED_UNICODE),
            ':d' => 'تنظیمات متمرکز چاپ خودکار و فیش ۵۷mm',
        ]);

        // همگام‌سازی کلید قدیمی هاب عملیات آنلاین
        $legacyHubMode = ($clean['unit_barcode_print_mode'] === 'BIXOLON') ? 'BIXOLON' : 'THERMAL_57_SLIP';
        $stmt->execute([
            ':k' => self::KEY_HUB_UNIT_MODE,
            ':v' => $legacyHubMode,
            ':d' => self::KEY_HUB_UNIT_MODE,
        ]);

        return $clean;
    }

    public function getDefaultLabelPrintSettings(): array
    {
        return [
            'roll_mode'                  => 'CONTINUOUS_ROLL',
            'paper_width_mm'             => 55.0,
            'label_width_mm'             => 50.0,
            'label_height_mm'            => 30.0,
            'continuous_label_height_mm' => 30.0,
            'columns'                    => 1,
            'gap_x_mm'                   => 2.0,
            'gap_y_mm'                   => 2.0,
            'margin_top_mm'              => 1.0,
            'margin_left_mm'             => 1.0,
            'show_product_name'          => true,
            'show_sku'                   => true,
            'show_panel_label'           => true,
            'panel_position'             => 'top',
            'panel_style'                => 'pill-dark',
            'panel_font_size_pt'         => 8.5,
            'panel_height_px'            => 28,
            'font_size_pt'               => 7.5,
            'title_height_px'            => 38,
            'barcode_height_px'          => 54,
            'barcode_module_px'          => 0,
            'meta_height_px'             => 22,
            'section_gap_px'             => 4,
        ];
    }

    public function getLabelPrintSettings(): array
    {
        $defaults = $this->getDefaultLabelPrintSettings();
        try {
            $stmt = $this->conn->prepare(
                "SELECT setting_value FROM system_settings WHERE setting_key = :k LIMIT 1"
            );
            $stmt->execute([':k' => self::KEY_LABEL_SETTINGS]);
            $val = $stmt->fetchColumn();
            if ($val) {
                $decoded = json_decode((string)$val, true);
                if (is_array($decoded)) {
                    return array_merge($defaults, $decoded);
                }
            }
        } catch (Throwable $e) {
            // fallback to defaults
        }
        return $defaults;
    }

    public function saveLabelPrintSettings(array $input): array
    {
        $defaults = $this->getDefaultLabelPrintSettings();
        $rollMode = strtoupper(trim((string)($input['roll_mode'] ?? $defaults['roll_mode'])));
        if ($rollMode === 'DIE_CUT') {
            $rollMode = 'DIE_CUT_LABEL';
        }
        if (!in_array($rollMode, ['CONTINUOUS_ROLL', 'DIE_CUT_LABEL'], true)) {
            $rollMode = 'CONTINUOUS_ROLL';
        }

        $panelPosition = strtolower(trim((string)($input['panel_position'] ?? $defaults['panel_position'])));
        if (!in_array($panelPosition, ['top', 'bottom'], true)) {
            $panelPosition = 'top';
        }

        $panelStyle = strtolower(trim((string)($input['panel_style'] ?? $defaults['panel_style'])));
        if (!in_array($panelStyle, ['pill-dark', 'pill-outline', 'bold-plain'], true)) {
            $panelStyle = 'pill-dark';
        }

        $columns = max(1, min(3, (int)($input['columns'] ?? $defaults['columns'])));
        $labelW  = max(20.0, min(110.0, (float)($input['label_width_mm'] ?? $defaults['label_width_mm'])));
        $labelH  = max(15.0, min(120.0, (float)($input['label_height_mm'] ?? $defaults['label_height_mm'])));
        $contH   = max(15.0, min(150.0, (float)($input['continuous_label_height_mm'] ?? $labelH)));
        $gapX    = max(0.0, min(15.0, (float)($input['gap_x_mm'] ?? $defaults['gap_x_mm'])));
        $gapY    = max(0.0, min(20.0, (float)($input['gap_y_mm'] ?? $defaults['gap_y_mm'])));
        $marginT = max(0.0, min(15.0, (float)($input['margin_top_mm'] ?? $defaults['margin_top_mm'])));
        $marginL = max(0.0, min(15.0, (float)($input['margin_left_mm'] ?? $defaults['margin_left_mm'])));
        $paperW  = (float)($input['paper_width_mm'] ?? 0);
        if ($paperW < 30.0 || $paperW > 120.0) {
            $paperW = ($rollMode === 'CONTINUOUS_ROLL')
                ? 55.0
                : (($columns * $labelW) + (($columns - 1) * $gapX) + (2 * $marginL));
        }

        $clean = [
            'roll_mode'                  => $rollMode,
            'paper_width_mm'             => round($paperW, 1),
            'label_width_mm'             => round($labelW, 1),
            'label_height_mm'            => round($labelH, 1),
            'continuous_label_height_mm' => round($contH, 1),
            'columns'                    => $columns,
            'gap_x_mm'                   => round($gapX, 1),
            'gap_y_mm'                   => round($gapY, 1),
            'margin_top_mm'              => round($marginT, 1),
            'margin_left_mm'             => round($marginL, 1),
            'show_product_name'          => array_key_exists('show_product_name', $input) ? $this->toBool($input['show_product_name']) : true,
            'show_sku'                   => array_key_exists('show_sku', $input) ? $this->toBool($input['show_sku']) : true,
            'show_panel_label'           => array_key_exists('show_panel_label', $input) ? $this->toBool($input['show_panel_label']) : true,
            'panel_position'             => $panelPosition,
            'panel_style'                => $panelStyle,
            'panel_font_size_pt'         => max(5.5, min(16.0, round((float)($input['panel_font_size_pt'] ?? $defaults['panel_font_size_pt']), 1))),
            'panel_height_px'            => max(16, min(120, (int)($input['panel_height_px'] ?? $defaults['panel_height_px']))),
            'font_size_pt'               => max(5.5, min(12.0, round((float)($input['font_size_pt'] ?? $defaults['font_size_pt']), 1))),
            'title_height_px'            => max(18, min(160, (int)($input['title_height_px'] ?? $defaults['title_height_px']))),
            'barcode_height_px'          => max(24, min(200, (int)($input['barcode_height_px'] ?? $defaults['barcode_height_px']))),
            'barcode_module_px'          => max(0, min(3, (int)($input['barcode_module_px'] ?? $defaults['barcode_module_px']))),
            'meta_height_px'             => max(14, min(100, (int)($input['meta_height_px'] ?? $defaults['meta_height_px']))),
            'section_gap_px'             => max(0, min(24, (int)($input['section_gap_px'] ?? $defaults['section_gap_px']))),
        ];

        $sql = "INSERT INTO system_settings (setting_key, setting_value, description)
                VALUES (:k, :v, 'تنظیمات چاپ لیبل انبار اسنپ روی پرینتر حرارتی')
                ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)";
        $stmt = $this->conn->prepare($sql);
        $stmt->execute([
            ':k' => self::KEY_LABEL_SETTINGS,
            ':v' => json_encode($clean, JSON_UNESCAPED_UNICODE),
        ]);

        return $clean;
    }

    public function getAgentHeartbeatStatus(): array
    {
        try {
            $stmt = $this->conn->query(
                "SELECT store_code, public_ip, updated_at, agent_label,
                        TIMESTAMPDIFF(SECOND, updated_at, NOW()) AS age_seconds
                 FROM store_network_heartbeats
                 ORDER BY updated_at DESC
                 LIMIT 5"
            );
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (empty($rows)) {
                return [
                    'online' => false,
                    'store_code' => null,
                    'public_ip' => null,
                    'agent_label' => null,
                    'last_seen_at' => null,
                    'age_seconds' => null,
                    'agents' => [],
                ];
            }

            $agents = [];
            foreach ($rows as $r) {
                $age = isset($r['age_seconds']) ? (int)$r['age_seconds'] : 999999;
                $agents[] = [
                    'store_code' => (string)$r['store_code'],
                    'public_ip' => (string)$r['public_ip'],
                    'agent_label' => (string)($r['agent_label'] ?? ''),
                    'last_seen_at' => (string)$r['updated_at'],
                    'age_seconds' => $age,
                    'online' => ($age >= 0 && $age <= self::AGENT_ONLINE_TTL_SEC),
                ];
            }

            $primary = $agents[0];
            return [
                'online' => $primary['online'],
                'store_code' => $primary['store_code'],
                'public_ip' => $primary['public_ip'],
                'agent_label' => $primary['agent_label'],
                'last_seen_at' => $primary['last_seen_at'],
                'age_seconds' => $primary['age_seconds'],
                'agents' => $agents,
            ];
        } catch (Throwable $e) {
            return [
                'online' => false,
                'store_code' => null,
                'public_ip' => null,
                'agent_label' => null,
                'last_seen_at' => null,
                'age_seconds' => null,
                'agents' => [],
            ];
        }
    }

    public function normalizeUnitBarcodeMode(string $rawMode): string
    {
        $m = strtoupper(trim($rawMode));
        if ($m === 'BIXOLON') {
            return 'BIXOLON';
        }
        // RECEIPT_57MM or legacy THERMAL_57_SLIP
        return 'RECEIPT_57MM';
    }

    private function toBool($val): bool
    {
        if (is_bool($val)) {
            return $val;
        }
        if (is_numeric($val)) {
            return ((int)$val) !== 0;
        }
        $s = strtolower(trim((string)$val));
        return !in_array($s, ['', '0', 'false', 'no', 'off'], true);
    }
}
