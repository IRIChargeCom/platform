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

        $mapping_repo   = new WSC_Mapping_Repository();
        $orphaned_count = $mapping_repo->count_orphaned( $vendor_id );
        $v_repo         = class_exists( 'WSC_Vendor_Repository' ) ? new WSC_Vendor_Repository() : null;
        $all_vendors    = $v_repo ? $v_repo->get_all( true ) : array();
        $default_target = $vendor_id > 0 ? $vendor_id : ( $v_repo ? $v_repo->get_default_vendor_id() : 1 );
        $default_source = 0;
        foreach ( $all_vendors as $av ) {
            if ( (int) $av['id'] !== (int) $default_target ) {
                $default_source = (int) $av['id'];
                break;
            }
        }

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

            <?php if ( ! empty( $all_vendors ) ) : ?>
            <!-- باکس مستقل و کم‌مصرف تبدیل SKUهای قدیمی (فقط با کلیک کاربر اجرا می‌شود) -->
            <details id="wsc-sku-migrator-box" style="background:#fff; border:1px solid #cbd5e1; border-right:4px solid #2563eb; border-radius:8px; padding:12px 16px; margin-bottom:18px;">
                <summary style="cursor:pointer; font-weight:700; font-size:14px; color:#1e3a8a; user-select:none;">
                    <?php _e( '🪄 ابزار راه‌اندازی و تبدیل SKUهای قدیمی پنل (اجرای دستی فقط در زمان نیاز — بدون بارگذاری خودکار)', 'woo-snappshop-connector' ); ?>
                </summary>
                <div style="margin-top:12px; padding-top:12px; border-top:1px solid #e2e8f0;">
                    <p style="margin:0 0 10px 0; color:#475569; font-size:13px;">
                        <?php _e( 'اگر در پنل جدید محصولاتی با SKU قدیمی دارید، این ابزار فهرست پنل مقصد را صفحه به صفحه می‌خواند و از روی شناسه مدل اسنپ (parent_product_number)، سایز و نام محصول با پنل مرجع و ووکامرس تطبیق می‌دهد تا با نمایش هم‌زمان هر سه نام محصول بتوانید SKU جدید را تایید و مستقیم در اسنپ‌شاپ و ووکامرس ثبت کنید.', 'woo-snappshop-connector' ); ?>
                    </p>
                    <div style="display:flex; gap:10px; flex-wrap:wrap; align-items:center;">
                        <label style="font-weight:600; font-size:12px;">
                            <?php _e( 'پنل مقصد (دارای SKU قدیمی):', 'woo-snappshop-connector' ); ?>
                            <select id="wsc-mig-target-vendor">
                                <?php foreach ( $all_vendors as $av ) : ?>
                                    <option value="<?php echo (int) $av['id']; ?>" <?php selected( $default_target, (int) $av['id'] ); ?>>
                                        <?php echo esc_html( $av['label'] . ' (' . $av['vendor_code'] . ')' ); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label style="font-weight:600; font-size:12px;">
                            <?php _e( 'پنل مرجع (دارای SKU صحیح):', 'woo-snappshop-connector' ); ?>
                            <select id="wsc-mig-source-vendor">
                                <option value="0"><?php _e( 'همه پنل‌های مپ‌شده ووکامرس', 'woo-snappshop-connector' ); ?></option>
                                <?php foreach ( $all_vendors as $av ) : ?>
                                    <option value="<?php echo (int) $av['id']; ?>" <?php selected( $default_source, (int) $av['id'] ); ?>>
                                        <?php echo esc_html( $av['label'] . ' (' . $av['vendor_code'] . ')' ); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <button type="button" id="wsc-mig-scan-btn" class="button button-primary">
                            <?php _e( '🔍 اسکن و پیشنهاد تطبیق SKU (۵۰تایی)', 'woo-snappshop-connector' ); ?>
                        </button>
                        <button type="button" id="wsc-mig-stop-btn" class="button" style="display:none; color:#b91c1c; border-color:#fca5a5;">
                            <?php _e( '⏹ توقف اسکن', 'woo-snappshop-connector' ); ?>
                        </button>
                    </div>

                    <div id="wsc-mig-progress-wrap" style="display:none; margin-top:12px;">
                        <div style="height:10px; background:#e2e8f0; border-radius:999px; overflow:hidden;">
                            <div id="wsc-mig-progress-bar" style="height:100%; width:0%; background:#2563eb; transition:width 0.25s;"></div>
                        </div>
                        <div id="wsc-mig-status-text" style="font-size:12px; color:#334155; margin-top:5px;"></div>
                    </div>

                    <div id="wsc-mig-results-wrap" style="display:none; margin-top:14px;">
                        <div id="wsc-mig-summary-strip" style="display:flex; gap:10px; flex-wrap:wrap; margin-bottom:10px; font-size:12px;"></div>
                        <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center; justify-content:space-between; margin-bottom:10px; padding:8px 10px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:6px;">
                            <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
                                <select id="wsc-mig-filter">
                                    <option value="all"><?php _e( 'همه پیشنهادها', 'woo-snappshop-connector' ); ?></option>
                                    <option value="strict"><?php _e( 'فقط تطبیق کامل نام و مدل ✅', 'woo-snappshop-connector' ); ?></option>
                                    <option value="review"><?php _e( 'فقط نیازمند بررسی نام ⚠️', 'woo-snappshop-connector' ); ?></option>
                                </select>
                                <input type="text" id="wsc-mig-search" placeholder="<?php esc_attr_e( 'جستجو در نام یا SKU...', 'woo-snappshop-connector' ); ?>" style="width:200px;" />
                                <button type="button" id="wsc-mig-select-strict" class="button button-small"><?php _e( '✅ انتخاب همه مطمئن‌ها', 'woo-snappshop-connector' ); ?></button>
                                <button type="button" id="wsc-mig-unselect-all" class="button button-small"><?php _e( 'لغو انتخاب همه', 'woo-snappshop-connector' ); ?></button>
                            </div>
                            <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
                                <button type="button" id="wsc-mig-export-csv" class="button button-small"><?php _e( '📥 دانلود CSV بکاپ', 'woo-snappshop-connector' ); ?></button>
                                <button type="button" id="wsc-mig-apply-btn" class="button button-primary"><?php _e( '🚀 اعمال تغییر SKU انتخاب‌شده‌ها در اسنپ و ووکامرس', 'woo-snappshop-connector' ); ?></button>
                            </div>
                        </div>

                        <div style="max-height:460px; overflow:auto; border:1px solid #e2e8f0; border-radius:6px;">
                            <table class="wp-list-table widefat fixed striped" style="font-size:12px;">
                                <thead>
                                    <tr>
                                        <th style="width:36px; text-align:center;"><input type="checkbox" id="wsc-mig-check-visible" /></th>
                                        <th style="width:31%;"><?php _e( '۱) کالای فعلی در پنل مقصد (اسنپ)', 'woo-snappshop-connector' ); ?></th>
                                        <th style="width:31%;"><?php _e( '۲) کالای متناظر در پنل مرجع (DoG2mo)', 'woo-snappshop-connector' ); ?></th>
                                        <th style="width:35%;"><?php _e( '۳) محصول هدف در ووکامرس و SKU جدید', 'woo-snappshop-connector' ); ?></th>
                                    </tr>
                                </thead>
                                <tbody id="wsc-mig-tbody"></tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </details>
            <?php endif; ?>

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

            // ===== ابزار مستقل و دستی تبدیل SKUهای قدیمی =====
            var migNonce = '<?php echo wp_create_nonce( 'wsc_orphaned_nonce' ); ?>';
            var migRunning = false;
            var migAllCandidates = [];
            var migStats = { fetched: 0, total: 0, already: 0, strict: 0, review: 0, unmatched: 0 };

            function escHtml(s) {
                return String(s || '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
            }

            function renderMigSummary() {
                $('#wsc-mig-summary-strip').html(
                    '<span class="wsc-badge wsc-badge--muted">اسکن‌شده: <strong>' + migStats.fetched + ' / ' + migStats.total + '</strong></span>' +
                    '<span class="wsc-badge" style="background:#dcfce7;color:#166534;border:1px solid #86efac;">از قبل منطبق با ووکامرس: <strong>' + migStats.already + '</strong></span>' +
                    '<span class="wsc-badge" style="background:#dbeafe;color:#1e40af;border:1px solid #93c5fd;">تطبیق دقیق نام+مدل: <strong>' + migStats.strict + '</strong></span>' +
                    '<span class="wsc-badge wsc-badge--warning">نیازمند بررسی نام: <strong>' + migStats.review + '</strong></span>' +
                    '<span class="wsc-badge wsc-badge--muted">بدون مدل مشترک: <strong>' + migStats.unmatched + '</strong></span>'
                );
            }

            function renderMigTable() {
                var fVal = $('#wsc-mig-filter').val() || 'all';
                var qVal = ($('#wsc-mig-search').val() || '').trim().toLowerCase();
                var rowsHtml = '';

                $.each(migAllCandidates, function(idx, item) {
                    if (fVal === 'strict' && !item.is_strict_match) return;
                    if (fVal === 'review' && item.is_strict_match) return;
                    if (qVal !== '') {
                        var hay = (item.target_title + ' ' + item.source_title + ' ' + item.wc_title + ' ' + item.old_sku + ' ' + item.new_sku + ' ' + item.snapp_id).toLowerCase();
                        if (hay.indexOf(qVal) === -1) return;
                    }

                    var badge = item.is_strict_match
                        ? '<span style="display:inline-block;background:#dcfce7;color:#166534;padding:2px 6px;border-radius:4px;font-size:11px;font-weight:600;">✅ تطبیق کامل نام، مدل و سایز</span>'
                        : '<span style="display:inline-block;background:#fef3c7;color:#92400e;padding:2px 6px;border-radius:4px;font-size:11px;font-weight:600;">⚠️ اختلاف جزئی نام — با دقت بررسی کنید</span>';

                    if (item.match_kind === 'wc_sibling_size') {
                        badge += ' <span style="display:inline-block;background:#e0f2fe;color:#0369a1;padding:2px 6px;border-radius:4px;font-size:10px;">🔎 سایز هم‌خانواده در ووکامرس</span>';
                    }

                    var wcNameHtml = item.wc_edit_url
                        ? '<a href="' + escHtml(item.wc_edit_url) + '" target="_blank" style="font-weight:700;text-decoration:none;">' + escHtml(item.wc_title) + ' ↗</a>'
                        : '<strong>' + escHtml(item.wc_title) + '</strong>';

                    rowsHtml += '<tr data-idx="' + idx + '">' +
                        '<td style="text-align:center;vertical-align:top;"><input type="checkbox" class="wsc-mig-row-cb" data-idx="' + idx + '" ' + (item._checked ? 'checked' : '') + ' /></td>' +
                        '<td style="vertical-align:top;">' +
                            '<div style="font-weight:600;color:#0f172a;">' + escHtml(item.target_title) + '</div>' +
                            (item.attrs_label ? '<div style="color:#475569;margin-top:2px;">' + escHtml(item.attrs_label) + '</div>' : '') +
                            '<div style="margin-top:4px;">SKU قدیم: <code style="background:#fee2e2;color:#991b1b;padding:1px 5px;border-radius:3px;">' + escHtml(item.old_sku || 'خالی') + '</code> | ID: <code>' + escHtml(item.snapp_id) + '</code></div>' +
                            '<div style="color:#64748b;font-size:11px;margin-top:2px;">قیمت: ' + Number(item.price).toLocaleString() + ' ت | موجودی: ' + item.stock + '</div>' +
                        '</td>' +
                        '<td style="vertical-align:top;">' +
                            '<div style="font-weight:600;color:#1e293b;">' + escHtml(item.source_title || '—') + '</div>' +
                            '<div style="margin-top:4px;">SKU مرجع: <code style="background:#eff6ff;color:#1d4ed8;padding:1px 5px;border-radius:3px;">' + escHtml(item.source_sku || '—') + '</code></div>' +
                            '<div style="color:#64748b;font-size:11px;margin-top:2px;">مدل کاتالوگ: <code>' + escHtml(item.model) + '</code>' + (item.source_snapp_id ? ' | ID: <code>' + escHtml(item.source_snapp_id) + '</code>' : '') + '</div>' +
                        '</td>' +
                        '<td style="vertical-align:top;">' +
                            '<div>' + wcNameHtml + '</div>' +
                            '<div style="margin-top:4px;">' + badge + '</div>' +
                            '<div style="margin-top:6px;display:flex;gap:6px;align-items:center;">' +
                                '<span style="font-weight:600;">SKU جدید:</span>' +
                                '<input type="text" class="ltr wsc-mig-new-sku-input" data-idx="' + idx + '" value="' + escHtml(item.new_sku) + '" style="width:170px;font-weight:700;color:#065f46;" />' +
                            '</div>' +
                        '</td>' +
                    '</tr>';
                });

                if (!rowsHtml) {
                    rowsHtml = '<tr><td colspan="4" style="text-align:center;padding:20px;color:#64748b;">موردی با این فیلتر یافت نشد.</td></tr>';
                }
                $('#wsc-mig-tbody').html(rowsHtml);
            }

            $(document).on('change', '.wsc-mig-row-cb', function() {
                var idx = parseInt($(this).data('idx'), 10);
                if (migAllCandidates[idx]) {
                    migAllCandidates[idx]._checked = $(this).is(':checked');
                }
            });
            $(document).on('input', '.wsc-mig-new-sku-input', function() {
                var idx = parseInt($(this).data('idx'), 10);
                if (migAllCandidates[idx]) {
                    migAllCandidates[idx].new_sku = $(this).val().trim();
                }
            });
            $('#wsc-mig-filter').on('change', renderMigTable);
            $('#wsc-mig-search').on('input', renderMigTable);

            $('#wsc-mig-check-visible').on('change', function() {
                var chk = $(this).is(':checked');
                $('.wsc-mig-row-cb').each(function() {
                    var idx = parseInt($(this).data('idx'), 10);
                    $(this).prop('checked', chk);
                    if (migAllCandidates[idx]) migAllCandidates[idx]._checked = chk;
                });
            });

            $('#wsc-mig-select-strict').on('click', function() {
                $.each(migAllCandidates, function(i, it) { it._checked = !!it.is_strict_match; });
                renderMigTable();
            });
            $('#wsc-mig-unselect-all').on('click', function() {
                $.each(migAllCandidates, function(i, it) { it._checked = false; });
                renderMigTable();
            });

            $('#wsc-mig-stop-btn').on('click', function() { migRunning = false; });

            $('#wsc-mig-scan-btn').on('click', function() {
                if (migRunning) return;
                migRunning = true;
                migAllCandidates = [];
                migStats = { fetched: 0, total: 0, already: 0, strict: 0, review: 0, unmatched: 0 };

                var targetVid = $('#wsc-mig-target-vendor').val();
                var sourceVid = $('#wsc-mig-source-vendor').val();
                $('#wsc-mig-scan-btn').prop('disabled', true);
                $('#wsc-mig-stop-btn').show();
                $('#wsc-mig-progress-wrap').show();
                $('#wsc-mig-results-wrap').show();
                $('#wsc-mig-progress-bar').css('width', '2%');
                $('#wsc-mig-status-text').text('در حال شروع اسکن صفحه ۱ از API اسنپ‌شاپ...');

                function scanNext(page) {
                    if (!migRunning) {
                        $('#wsc-mig-status-text').text('اسکن توسط کاربر متوقف شد.');
                        finishScan();
                        return;
                    }
                    $.post(ajaxurl, {
                        action: 'wsc_sku_migrate_scan_page',
                        _ajax_nonce: migNonce,
                        target_vendor_id: targetVid,
                        source_vendor_id: sourceVid,
                        page: page
                    }, function(res) {
                        if (!res || !res.success) {
                            $('#wsc-mig-status-text').text('خطا در اسکن: ' + (res && res.data ? res.data.message : 'نامشخص'));
                            finishScan();
                            return;
                        }
                        var d = res.data;
                        migStats.total      = d.total_products || migStats.total;
                        migStats.fetched   += (d.fetched_count || 0);
                        migStats.already   += (d.already_synced || 0);
                        migStats.strict    += (d.exact_name_cnt || 0);
                        migStats.review    += (d.review_cnt || 0);
                        migStats.unmatched += (d.unmatched_cnt || 0);

                        $.each(d.candidates || [], function(_, c) {
                            c._checked = !!c.is_strict_match;
                            migAllCandidates.push(c);
                        });

                        var pct = d.total_pages > 0 ? Math.min(100, Math.round((page / d.total_pages) * 100)) : 100;
                        $('#wsc-mig-progress-bar').css('width', pct + '%');
                        $('#wsc-mig-status-text').text('صفحه ' + page + ' از ' + d.total_pages + ' بررسی شد (' + migAllCandidates.length + ' پیشنهاد آماده)...');
                        renderMigSummary();
                        renderMigTable();

                        if (migRunning && page < d.total_pages && (d.fetched_count || 0) > 0) {
                            setTimeout(function() { scanNext(page + 1); }, 150);
                        } else {
                            $('#wsc-mig-status-text').text('اسکن کامل شد: ' + migAllCandidates.length + ' محصول دارای پیشنهاد تطبیق یافت شد.');
                            finishScan();
                        }
                    }).fail(function() {
                        $('#wsc-mig-status-text').text('خطای ارتباط با سرور در صفحه ' + page);
                        finishScan();
                    });
                }

                function finishScan() {
                    migRunning = false;
                    $('#wsc-mig-scan-btn').prop('disabled', false);
                    $('#wsc-mig-stop-btn').hide();
                }

                scanNext(1);
            });

            $('#wsc-mig-export-csv').on('click', function() {
                if (!migAllCandidates.length) return;
                var lines = ['"Snapp ID","Old SKU","New SKU","Strict Name Match","Target Title","Source Title","WooCommerce Title","Model ID","Price","Stock"'];
                $.each(migAllCandidates, function(_, c) {
                    var row = [c.snapp_id, c.old_sku, c.new_sku, c.is_strict_match ? 'YES' : 'REVIEW', c.target_title, c.source_title, c.wc_title, c.model, c.price, c.stock].map(function(v) {
                        return '"' + String(v || '').replace(/"/g, '""') + '"';
                    });
                    lines.push(row.join(','));
                });
                var blob = new Blob(["\uFEFF" + lines.join("\r\n")], { type: 'text/csv;charset=utf-8;' });
                var url = URL.createObjectURL(blob);
                var a = document.createElement('a');
                a.href = url;
                a.download = 'snappshop-sku-migration-preview.csv';
                document.body.appendChild(a);
                a.click();
                document.body.removeChild(a);
                URL.revokeObjectURL(url);
            });

            $('#wsc-mig-apply-btn').on('click', function() {
                var selected = [];
                $.each(migAllCandidates, function(idx, c) {
                    if (c._checked && c.new_sku) {
                        selected.push({ idx: idx, payload: c });
                    }
                });
                if (!selected.length) {
                    alert('هیچ ردیفی برای تغییر انتخاب نشده است.');
                    return;
                }
                if (!confirm('آیا مطمئن هستید که SKU تعداد ' + selected.length + ' محصول انتخاب‌شده در اسنپ‌شاپ و جدول افزونه تغییر یابد؟')) {
                    return;
                }

                var targetVid = $('#wsc-mig-target-vendor').val();
                var $btn = $(this).prop('disabled', true);
                var chunkSize = 25;
                var pos = 0, okCnt = 0, failCnt = 0, errMsgs = [];

                function applyChunk() {
                    if (pos >= selected.length) {
                        $btn.prop('disabled', false);
                        var msg = 'تبدیل SKU به پایان رسید.\nموفق: ' + okCnt + '\nناموفق: ' + failCnt;
                        if (errMsgs.length) msg += '\n\nخطاها:\n' + errMsgs.slice(0, 5).join('\n');
                        alert(msg);
                        renderMigTable();
                        return;
                    }
                    var slice = selected.slice(pos, pos + chunkSize);
                    var itemsToSend = slice.map(function(s) { return s.payload; });
                    $('#wsc-mig-status-text').text('در حال اعمال تغییر SKU: ' + pos + ' از ' + selected.length + '...');

                    $.post(ajaxurl, {
                        action: 'wsc_sku_migrate_apply',
                        _ajax_nonce: migNonce,
                        target_vendor_id: targetVid,
                        items_json: JSON.stringify(itemsToSend)
                    }, function(res) {
                        pos += slice.length;
                        if (res && res.success) {
                            okCnt += (res.data.success_count || 0);
                            failCnt += (res.data.failed_count || 0);
                            var okIds = res.data.succeeded || [];
                            migAllCandidates = migAllCandidates.filter(function(c) {
                                return okIds.indexOf(c.snapp_id) === -1;
                            });
                            $.each(res.data.failed || [], function(_, f) {
                                errMsgs.push((f.snapp_id || '') + ': ' + (f.message || ''));
                            });
                        } else {
                            failCnt += slice.length;
                            errMsgs.push(res && res.data ? res.data.message : 'خطا');
                        }
                        setTimeout(applyChunk, 250);
                    }).fail(function() {
                        pos += slice.length;
                        failCnt += slice.length;
                        setTimeout(applyChunk, 250);
                    });
                }

                applyChunk();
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
