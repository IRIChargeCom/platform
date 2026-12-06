<?php
// File: woo-snappshop-connector/includes/admin/class-wsc-orphaned-products-page.php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * صفحه مدیریت محصولات ناموجود در ووکامرس
 * 
 * @since 2.1.0
 */
class WSC_Orphaned_Products_Page {

    public function render_page() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( __( 'شما دسترسی کافی برای مشاهده این صفحه ندارید.', 'woo-snappshop-connector' ) );
        }

        // پردازش Bulk Actions
        $this->process_bulk_actions();

        $vendor_id = isset( $_REQUEST['vendor_id'] ) ? (int) $_REQUEST['vendor_id'] : 0;
        $table = new WSC_Orphaned_List_Table();
        $table->prepare_items();

        $mapping_repo = new WSC_Mapping_Repository();
        $orphaned_count = $mapping_repo->count_orphaned( $vendor_id );

        ?>
        <div class="wrap wsc-orphaned-wrap">
            <h1 class="wp-heading-inline">
                <?php _e( 'محصولات ناموجود در ووکامرس', 'woo-snappshop-connector' ); ?>
                <?php if ( $orphaned_count > 0 ) : ?>
                    <span class="wsc-count-badge"><?php echo number_format_i18n( $orphaned_count ); ?></span>
                <?php endif; ?>
            </h1>

            <p class="wsc-page-desc">
                <?php _e( 'این محصولات در اسنپ‌شاپ ثبت شده‌اند اما در ووکامرس شما وجود ندارند. ممکن است SKU نداشته باشند یا SKU آن‌ها با هیچ محصول ووکامرسی تطابق نداشته باشد.', 'woo-snappshop-connector' ); ?>
            </p>

            <div class="wsc-stats-row">
                <div class="wsc-stat-card wsc-stat-card--danger">
                    <span class="wsc-stat-number"><?php echo number_format_i18n( $orphaned_count ); ?></span>
                    <span class="wsc-stat-label"><?php _e( 'نیاز به بررسی', 'woo-snappshop-connector' ); ?></span>
                </div>
            </div>

            <form method="get" class="wsc-orphaned-form">
                <input type="hidden" name="page" value="wsc-orphaned-products" />
                <?php
                $table->search_box( __( 'جستجو...', 'woo-snappshop-connector' ), 'wsc-orphaned-search' );
                $table->display();
                ?>
            </form>
        </div>

        <style>
            /* ===== Base ===== */
            .wsc-orphaned-wrap { max-width: 1200px; }
            .wsc-orphaned-wrap h1 { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
            .wsc-page-desc { color: #646970; font-size: 14px; margin-bottom: 16px; }

            /* ===== Count Badge (Header) ===== */
            .wsc-count-badge {
                display: inline-flex; align-items: center; justify-content: center;
                min-width: 24px; height: 24px; padding: 0 8px;
                background: #d63638; color: #fff; border-radius: 12px;
                font-size: 13px; font-weight: 600;
            }

            /* ===== Stats Row ===== */
            .wsc-stats-row { display: flex; gap: 12px; margin-bottom: 16px; flex-wrap: wrap; }
            .wsc-stat-card {
                display: flex; flex-direction: column; align-items: center; justify-content: center;
                padding: 14px 24px; border-radius: 8px; min-width: 120px;
                background: #fff; border: 1px solid #ddd;
            }
            .wsc-stat-card--danger { border-color: #d63638; background: #fef1f1; }
            .wsc-stat-number { font-size: 28px; font-weight: 700; color: #1d2327; line-height: 1; }
            .wsc-stat-label { font-size: 12px; color: #646970; margin-top: 4px; }

            /* ===== Badges ===== */
            .wsc-badge {
                display: inline-block; padding: 3px 10px; border-radius: 12px;
                font-size: 12px; font-weight: 500; line-height: 1.4;
                white-space: nowrap;
            }
            .wsc-badge--danger  { background: #fef1f1; color: #d63638; border: 1px solid #d63638; }
            .wsc-badge--warning { background: #fef8ee; color: #996800; border: 1px solid #dba617; }
            .wsc-badge--muted   { background: #f0f0f1; color: #646970; border: 1px solid #c3c4c7; }

            /* ===== Ignore/Restore Button ===== */
            .wsc-ignore-btn { font-size: 12px !important; padding: 2px 10px !important; }
            .wsc-btn--ignore { color: #996800 !important; border-color: #dba617 !important; }
            .wsc-btn--ignore:hover { background: #fef8ee !important; }
            .wsc-btn--restore { color: #00a32a !important; border-color: #00a32a !important; }
            .wsc-btn--restore:hover { background: #f0f7f1 !important; }

            /* ===== Toggle ===== */
            .wsc-toggle-label {
                display: inline-flex; align-items: center; gap: 6px;
                font-size: 13px; cursor: pointer; user-select: none;
                padding: 4px 0;
            }
            .wsc-toggle-label input[type="checkbox"] { margin: 0; }

            /* ===== Responsive (Mobile-First) ===== */
            @media screen and (max-width: 782px) {
                .wsc-orphaned-wrap .wp-list-table thead .column-cb,
                .wsc-orphaned-wrap .wp-list-table tbody .column-cb { display: none; }

                .wsc-orphaned-wrap .wp-list-table {
                    display: block; border: 0;
                }
                .wsc-orphaned-wrap .wp-list-table thead { display: none; }
                .wsc-orphaned-wrap .wp-list-table tbody { display: block; }
                .wsc-orphaned-wrap .wp-list-table tfoot { display: none; }

                .wsc-orphaned-wrap .wp-list-table tr {
                    display: block;
                    border: 1px solid #ddd;
                    border-radius: 8px;
                    margin-bottom: 12px;
                    padding: 12px;
                    background: #fff;
                    box-shadow: 0 1px 3px rgba(0,0,0,0.06);
                }

                .wsc-orphaned-wrap .wp-list-table td {
                    display: flex;
                    justify-content: space-between;
                    align-items: center;
                    padding: 6px 0;
                    border: 0;
                    font-size: 14px;
                }
                .wsc-orphaned-wrap .wp-list-table td::before {
                    content: attr(data-colname);
                    font-weight: 600;
                    color: #1d2327;
                    flex-shrink: 0;
                    margin-left: 12px;
                }

                /* دکمه عملیات در موبایل */
                .wsc-orphaned-wrap .wp-list-table td.column-actions {
                    justify-content: flex-end;
                    padding-top: 10px;
                    border-top: 1px solid #f0f0f1;
                    margin-top: 4px;
                }

                .wsc-stat-card { flex: 1; min-width: 90px; padding: 10px 14px; }
                .wsc-stat-number { font-size: 22px; }

                .wsc-orphaned-wrap .search-box { float: none; margin-bottom: 12px; }
                .wsc-orphaned-wrap .search-box input[type="search"] { width: 100%; max-width: 100%; }

                .wsc-orphaned-wrap .tablenav .tablenav-pages { float: none; text-align: center; }
            }
        </style>

        <script>
        jQuery(document).ready(function($) {
            // کلیک روی دکمه نادیده‌گرفتن/بازگرداندن
            $(document).on('click', '.wsc-ignore-btn', function() {
                var $btn = $(this);
                var mappingId = $btn.data('id');
                var action    = $btn.data('action'); // ignore / unignore

                $btn.prop('disabled', true).text('...');

                $.post(ajaxurl, {
                    action: 'wsc_toggle_orphaned_ignore',
                    mapping_id: mappingId,
                    do_action: action,
                    _ajax_nonce: '<?php echo wp_create_nonce( 'wsc_orphaned_nonce' ); ?>'
                }, function(response) {
                    if (response.success) {
                        // رفرش ردیف — ساده‌ترین و مطمئن‌ترین روش
                        location.reload();
                    } else {
                        alert(response.data.message || 'خطایی رخ داد');
                        $btn.prop('disabled', false);
                    }
                }).fail(function() {
                    alert('خطا در ارتباط با سرور');
                    $btn.prop('disabled', false);
                });
            });
        });
        </script>
        <?php
    }

    /**
     * پردازش Bulk Actions (نادیده‌گرفتن/بازگرداندن دسته‌ای)
     */
    private function process_bulk_actions() {
        if ( ! isset( $_REQUEST['action'] ) || ! isset( $_REQUEST['mapping_ids'] ) ) {
            return;
        }

        $action = $_REQUEST['action'];
        if ( $action === '-1' && isset( $_REQUEST['action2'] ) ) {
            $action = $_REQUEST['action2'];
        }

        if ( ! in_array( $action, array( 'ignore_selected', 'unignore_selected' ) ) ) {
            return;
        }

        $mapping_ids = array_map( 'intval', $_REQUEST['mapping_ids'] );
        if ( empty( $mapping_ids ) ) {
            return;
        }

        $mapping_repo = new WSC_Mapping_Repository();
        $ignored = ( $action === 'ignore_selected' );

        foreach ( $mapping_ids as $id ) {
            $mapping_repo->set_ignored( $id, $ignored );
        }

        $count = count( $mapping_ids );
        $message = $ignored
            ? sprintf( __( '%d محصول نادیده گرفته شد.', 'woo-snappshop-connector' ), $count )
            : sprintf( __( '%d محصول بازگردانی شد.', 'woo-snappshop-connector' ), $count );

        echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $message ) . '</p></div>';
    }
}
