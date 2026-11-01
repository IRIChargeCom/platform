<?php
/**
 * فایل: class-wsc-migration-runner.php
 * اجرای Migration به صورت Chunked + Resume + Crash-Safe
 *
 * این نسخه 100% سازگار با:
 * - class-wsc-activator.php (382 lines)
 * - wsc-jobs.php (138 lines)
 * - class-wsc-queue-manager.php (137 lines)
 * - class-wsc-sync-coordinator.php (477 lines)
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WSC_Migration_Runner {

    private $old_version;
    private $state;
    private $batch_size = 200; // قابل تنظیم

    public function __construct( $old_version ) {
        $this->old_version = $old_version;
        $this->state = get_option( 'wsc_migration_state', array() );

        if ( empty( $this->state ) ) {
            $this->state = array(
                'mapping' => array(
                    'last_offset' => 0,
                    'status'      => 'pending'
                ),
                'version_from' => $old_version,
                'version_to'   => WSC_Activator::DB_SCHEMA_VERSION
            );
            update_option( 'wsc_migration_state', $this->state );
        }
    }

    /**
     * اجرای تمام مهاجرت‌ها
     */
    public function run_all() {
        $this->migrate_mapping_table();
        $this->finish_if_complete();
    }

    /**
     * مرحله 1: مهاجرت جدول mapping با Chunk-Based
     */
    private function migrate_mapping_table() {
        global $wpdb;

        if ( version_compare( $this->old_version, '2.0.0', '>=' ) ) {
            return;
        }

        $table = $wpdb->prefix . WSC_MAPPING_TABLE;

        $status = $this->state['mapping']['status'];
        $offset = $this->state['mapping']['last_offset'];

        if ( $status === 'completed' ) {
            return;
        }

        // 1: پر کردن wc_product_id
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, wc_variation_sku 
                 FROM {$table}
                 WHERE wc_product_id = 0 
                 LIMIT %d OFFSET %d",
                $this->batch_size,
                $offset
            )
        );

        if ( empty( $rows ) ) {
            // رفتن به مرحله بعد: حذف Duplicate‌ها
            $this->remove_mapping_duplicates();
            $this->add_unique_keys();
            $this->finalize_mapping_migration();
            return;
        }

        foreach ( $rows as $row ) {
            $pid = wc_get_product_id_by_sku( $row->wc_variation_sku );

            if ( $pid ) {
                $wpdb->update(
                    $table,
                    array( 'wc_product_id' => $pid ),
                    array( 'id' => $row->id ),
                    array( '%d' ),
                    array( '%d' )
                );
            }
        }

        // ثبت پیشرفت
        $this->state['mapping']['last_offset'] = $offset + $this->batch_size;
        $this->state['mapping']['status'] = 'running';
        update_option( 'wsc_migration_state', $this->state );

        // زمان‌بندی ادامه مهاجرت
        as_schedule_single_action(
            time() + 5,
            'wsc_run_background_migration',
            array( $this->old_version ),
            'wsc-migrations'
        );

        WSC_Logger::info( "Mapping migration chunk processed. Offset now: " . $this->state['mapping']['last_offset'] );
    }

    /**
     * حذف رکوردهای تکراری
     */
    private function remove_mapping_duplicates() {
        global $wpdb;
        $table = $wpdb->prefix . WSC_MAPPING_TABLE;

        $wpdb->query(
            "DELETE t1 FROM {$table} t1
             INNER JOIN {$table} t2
             WHERE t1.id > t2.id
             AND t1.wc_variation_sku = t2.wc_variation_sku
             AND t1.snapp_shop_id = t2.snapp_shop_id"
        );
    }

    /**
     * افزودن کلیدهای یکتا (حل Race Condition)
     */
    private function add_unique_keys() {
        global $wpdb;
        $table = $wpdb->prefix . WSC_MAPPING_TABLE;

        // UNIQUE mapping
        $wpdb->query(
            "ALTER TABLE {$table}
             ADD UNIQUE KEY unique_mapping (wc_variation_sku, snapp_shop_id)"
        );

        // UNIQUE snapp ID
        $wpdb->query(
            "ALTER TABLE {$table}
             ADD UNIQUE KEY unique_snapp_id (snapp_shop_id)"
        );
    }

    /**
     * پایان مرحله مهاجرت mapping
     */
    private function finalize_mapping_migration() {
        $this->state['mapping']['status'] = 'completed';
        update_option( 'wsc_migration_state', $this->state );

        WSC_Logger::info( "Mapping table migration completed." );
    }

    /**
     * اگر همه چیز تمام شد → حذف state
     */
    private function finish_if_complete() {
        if ( $this->state['mapping']['status'] === 'completed' ) {
            delete_option( 'wsc_migration_state' );
            WSC_Logger::info( "All migrations completed successfully." );
        }
    }
}
