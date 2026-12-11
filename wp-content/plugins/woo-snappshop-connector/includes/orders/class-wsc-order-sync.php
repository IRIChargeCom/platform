<?php
/**
 * فایل: includes/orders/class-wsc-order-sync.php
 * 
 * هماهنگ‌کننده همگام‌سازی سفارشات از API اسنپ شاپ
 * 
 * مسئولیت‌ها:
 * - دریافت رویدادهای سفارش از API (NEW_ORDER, CANCELLATION, RETURN_REQUESTED, RETURN_CONFIRMED)
 * - ذخیره یا به‌روزرسانی سفارش در جدول محلی wsc_snapp_orders
 * - ایجاد سفارش در ووکامرس فقط برای NEW_ORDER (با کاهش موجودی خودکار)
 * - ثبت اعلان برای ادمین هنگام رویدادهای مهم
 * - مدیریت خطاهای SKU و لاگ‌گیری
 * 
 * @package WooCommerce SnappShop Connector
 * @since 2.0.0
 * @version 2.0.1 (رفع مشکل حلقه بی‌نهایت ناشی از event_at نامعتبر)
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WSC_Order_Sync {

    /**
     * @var WSC_API_Service سرویس API
     */
    private $api_service;

    /**
     * @var WSC_Order_Sync_Repository ریپازیتوری سفارشات محلی
     */
    private $order_repo;

    /**
     * @var WSC_Notification_Manager مدیریت اعلان‌ها
     */
    private $notification_manager;

    /**
     * @var WSC_Mapping_Repository ریپازیتوری نگاشت SKU ↔ SnappID
     */
    private $mapping_repo;

    private $vendor_account_id = 1;
    private $vendor_code = '';
    private $vendor_label = '';

    public function __construct( $vendor_account_id = null ) {
        if ( class_exists( 'WSC_Vendor_Repository' ) ) {
            $v_repo = new WSC_Vendor_Repository();
            $vendor = $vendor_account_id ? $v_repo->get_by_id( $vendor_account_id ) : $v_repo->get_primary();
            if ( $vendor ) {
                $this->vendor_account_id = (int) $vendor['id'];
                $this->vendor_code       = (string) $vendor['vendor_code'];
                $this->vendor_label      = (string) $vendor['label'];
            }
        }
        $this->api_service          = WSC_Plugin::get_instance()->get_api_service( $this->vendor_account_id );
        $this->order_repo           = new WSC_Order_Sync_Repository();
        $this->notification_manager = new WSC_Notification_Manager();
        $this->mapping_repo         = new WSC_Mapping_Repository();
    }

    private function panel_prefix() {
        $lbl = $this->vendor_label !== '' ? $this->vendor_label : ( '#' . $this->vendor_account_id );
        return '[' . $lbl . '] ';
    }

    /**
     * نمونه همگام‌سازی اختصاصی یک پنل
     *
     * @param int|null $vendor_account_id
     * @return self
     */
    public static function for_vendor( $vendor_account_id = null ) {
        return new self( $vendor_account_id );
    }

    private function get_cursor() {
        if ( class_exists( 'WSC_Vendor_Repository' ) ) {
            $v_repo = new WSC_Vendor_Repository();
            $vendor = $v_repo->get_by_id( $this->vendor_account_id );
            if ( $vendor ) {
                return (string) ( $vendor['last_order_cursor'] ?? '' );
            }
        }
        return (string) get_option( 'wsc_last_order_cursor', '' );
    }

    private function save_cursor( $cursor ) {
        if ( class_exists( 'WSC_Vendor_Repository' ) ) {
            $v_repo = new WSC_Vendor_Repository();
            $v_repo->update_runtime_state( $this->vendor_account_id, array( 'last_order_cursor' => (string) $cursor ) );
        } else {
            update_option( 'wsc_last_order_cursor', (string) $cursor );
        }
    }

    /**
     * شروع همگام‌سازی (فراخوانی کرون جاب)
     * 
     * آخرین زمان poll شده را از پنل می‌خواند و رویدادهای جدیدتر را دریافت می‌کند.
     */
    public function sync_events( $ignore_date_limit = false ) {
        $cursor = $this->get_cursor();
        $is_first_run = empty( $cursor );
        
        WSC_Logger::info( "Fetching order events [vendor={$this->vendor_account_id}] starting with cursor: " . ( $cursor ? $cursor : '(none/oldest)' ) );

        $vendor_id = $this->get_vendor_id();
        if ( ! $vendor_id ) {
            $err_msg = 'Vendor ID missing for order sync';
            WSC_Logger::error( $err_msg );
            return new WP_Error( 'missing_vendor_id', __( 'شناسه فروشگاه (Vendor ID) در تنظیمات یافت نشد.', 'woo-snappshop-connector' ) );
        }

        $has_more = true;
        $pages_fetched = 0;
        $total_processed_events = 0;
        $saved_count = 0;
        $skipped_count = 0;
        $failed_count = 0;
        $failures = array();
        $sample_events = array();

        while ( $has_more ) {
            $pages_fetched++;
            
            // جلوگیری از سرریز حافظه یا لوپ بی‌نهایت
            if ( $pages_fetched > 20 ) {
                WSC_Logger::warning( "Reached max page fetch limit (20) in a single order sync execution. Stopping." );
                break;
            }

            $result = $this->api_service->get_order_events( $cursor );

            if ( is_wp_error( $result ) ) {
                WSC_Logger::error( "Order events fetch failed on page {$pages_fetched}: " . $result->get_error_message() );
                if ( $pages_fetched > 1 ) {
                    WSC_Logger::warning( "Sync events partially failed on page {$pages_fetched} but returning previously fetched records." );
                    break;
                }
                $this->notification_manager->add(
                    'sync_error',
                    $this->panel_prefix() . 'خطا در دریافت رویدادهای سفارش',
                    'دریافت رویدادها از API اسنپ شاپ با خطا مواجه شد: ' . $result->get_error_message()
                );
                return $result;
            }

            $events = isset( $result['data'] ) ? $result['data'] : array();
            
            if ( ! empty( $events ) ) {
                foreach ( $events as $event ) {
                    if ( count( $sample_events ) < 5 ) {
                        $sample_events[] = array(
                            'event_type'   => isset( $event['event_type'] ) ? $event['event_type'] : 'unknown',
                            'order_number' => isset( $event['order_number'] ) ? $event['order_number'] : 'unknown',
                            'event_at'     => isset( $event['event_at'] ) ? $event['event_at'] : 'unknown'
                        );
                    }

                    $res = $this->process_event( $event, $is_first_run, $ignore_date_limit );
                    $total_processed_events++;

                    if ( is_array( $res ) ) {
                        if ( $res['status'] === 'saved' ) {
                            $saved_count++;
                        } elseif ( in_array( $res['status'], array( 'skipped_old', 'skipped_duplicate' ), true ) ) {
                            $skipped_count++;
                        } elseif ( in_array( $res['status'], array( 'failed', 'db_failed' ), true ) ) {
                            $failed_count++;
                            $failures[] = isset( $res['error'] ) ? $res['error'] : 'Unknown error';
                        }
                    } else {
                        $saved_count++;
                    }
                }
            }

            $pagination = isset( $result['meta']['pagination'] ) ? $result['meta']['pagination'] : array();
            $has_more = isset( $pagination['has_more'] ) ? (bool) $pagination['has_more'] : false;
            $next_cursor = isset( $pagination['next_cursor'] ) ? $pagination['next_cursor'] : null;

            if ( ! empty( $next_cursor ) ) {
                $cursor = $next_cursor;
                $this->save_cursor( $cursor );
                WSC_Logger::info( "Page {$pages_fetched} processed [vendor={$this->vendor_account_id}]. next_cursor updated to: {$cursor}" );
            } else {
                $has_more = false;
            }
        }

        WSC_Logger::info( "Sync events completed. Processed {$total_processed_events} events across {$pages_fetched} pages. Saved: {$saved_count}, Skipped: {$skipped_count}, Failed: {$failed_count}." );
        
        return array(
            'total_processed_events' => $total_processed_events,
            'pages_fetched'          => $pages_fetched,
            'last_cursor'            => $cursor,
            'saved_count'            => $saved_count,
            'skipped_count'          => $skipped_count,
            'failed_count'           => $failed_count,
            'failures'               => array_slice( array_unique( $failures ), 0, 5 ),
            'sample_events'          => $sample_events
        );
    }

    public function process_external_event( array $event, $is_webhook = false ) {
        $res = $this->process_event( $event, false, true );
        if ( $is_webhook && class_exists( 'WSC_Settings' ) && WSC_Settings::is_central_oms_enabled() && class_exists( 'WSC_OMS_Client' ) ) {
            $oms = new WSC_OMS_Client();
            $oms->dispatch_snapp_push_queue( 50, false );
            $oms->dispatch_woo_push_queue( 50 );
        }
        return $res;
    }

    public function normalize_event_for_oms( array $event ) {
        $event_type   = strtoupper( trim( (string) ( $event['event_type'] ?? '' ) ) );
        $order_number = trim( (string) ( $event['order_number'] ?? '' ) );
        $event_at     = isset( $event['event_at'] ) ? (string) $event['event_at'] : current_time( 'mysql' );
        $event_id     = isset( $event['uuid'] ) ? trim( (string) $event['uuid'] ) : '';
        if ( $event_id === '' ) {
            $event_id = 'det:' . hash( 'sha256', wp_json_encode( array(
                'v' => $this->vendor_account_id,
                't' => $event_type,
                'o' => $order_number,
                'd' => $event_at,
                'i' => $event['items'] ?? array(),
                's' => $event['new_status'] ?? null,
            ) ) );
        }

        $payload = array(
            'order_number'  => $order_number,
            'event_at'      => $event_at,
            'items'         => isset( $event['items'] ) && is_array( $event['items'] ) ? $event['items'] : array(),
            'new_status'    => $event['new_status'] ?? null,
            'delivery_type' => $event['delivery_type'] ?? ( $event['order']['delivery_type'] ?? null ),
            'item_origin'   => $event['item_origin'] ?? ( $event['order']['item_origin'] ?? 'UNKNOWN' ),
            'order'         => isset( $event['order'] ) && is_array( $event['order'] ) ? $event['order'] : null,
        );

        return array(
            'vendor_id'    => $this->vendor_account_id,
            'event_id'     => $event_id,
            'event_type'   => $event_type,
            'order_number' => $order_number,
            'occurred_at'  => $event_at,
            'payload'      => $payload,
        );
    }

    /**
     * پردازش یک رویداد سفارش
     *
     * @param array $event داده‌های رویداد از API
     * @param bool  $is_first_run آیا اولین اجرا است (بدون cursor قبلی)
     * @param bool  $ignore_date_limit آیا محدودیت ۷ روزه نادیده گرفته شود
     * @return array
     */
    private function process_event( $event, $is_first_run = false, $ignore_date_limit = false ) {
        // اعتبارسنجی اولیه رویداد
        if ( empty( $event['event_type'] ) || empty( $event['order_number'] ) ) {
            WSC_Logger::warning( 'Invalid event structure: missing event_type or order_number', print_r( $event, true ) );
            return array( 'status' => 'failed', 'error' => 'Invalid event structure: missing event_type or order_number' );
        }

        $event_type   = $event['event_type'];
        $order_number = $event['order_number'];
        $event_at     = isset( $event['event_at'] ) ? $event['event_at'] : current_time( 'mysql' );
        $event_uuid   = isset( $event['uuid'] ) ? trim( (string) $event['uuid'] ) : '';

        // حذف رویداد تکراری بر اساس uuid یکتای رویداد (آماده برای Polling و Webhook آینده)
        if ( $event_uuid !== '' && $this->order_repo->has_processed_event_uuid( $event_uuid ) ) {
            WSC_Logger::info( "Skipping duplicate event uuid={$event_uuid} ({$event_type}) for order {$order_number}" );
            return array( 'status' => 'skipped_duplicate', 'order_number' => $order_number, 'uuid' => $event_uuid );
        }

        // جلوگیری از پردازش رویدادهای خیلی قدیمی در اولین اجرای بدون Cursor (بیشتر از ۷ روز)
        $event_at_timestamp = strtotime( $event_at );
        if ( ! $ignore_date_limit && $is_first_run && $event_at_timestamp < strtotime( '-7 days' ) ) {
            WSC_Logger::info( "Skipping old event {$event_type} for order {$order_number} (Date: {$event_at}) during first run." );
            return array( 'status' => 'skipped_old', 'order_number' => $order_number );
        }

        // جلوگیری از ثبت سفارشات قبل از تاریخ شروع همگام‌سازی مشخص شده در تنظیمات
        $settings = new WSC_Settings();
        $options = $settings->get_options();
        $config_start_date = isset( $options['accounting_sync_start_date'] ) ? trim( $options['accounting_sync_start_date'] ) : '';
        if ( ! empty( $config_start_date ) ) {
            $config_start_timestamp = strtotime( $config_start_date . ' 00:00:00' );
            if ( $event_at_timestamp < $config_start_timestamp ) {
                WSC_Logger::info( "Skipping event {$event_type} for order {$order_number} (Date: {$event_at}) because it is before the configured start date ({$config_start_date})." );
                return array( 'status' => 'skipped_old', 'order_number' => $order_number );
            }
        }

        WSC_Logger::info( "Processing event: {$event_type} for order {$order_number}" );

        $use_central_oms = class_exists( 'WSC_Settings' ) && WSC_Settings::is_central_oms_enabled() && class_exists( 'WSC_OMS_Client' );
        $oms_client      = $use_central_oms ? new WSC_OMS_Client() : null;
        if ( $use_central_oms ) {
            $oms_event  = $this->normalize_event_for_oms( $event );
            $oms_ingest = $oms_client->ingest_snapp_events( array( $oms_event ) );
            if ( is_wp_error( $oms_ingest ) ) {
                WSC_Logger::warning( "central_api event ingest error for {$order_number}: " . $oms_ingest->get_error_message() );
            } elseif ( isset( $oms_ingest['status'] ) && $oms_ingest['status'] === 'DEAD_LETTER' ) {
                WSC_Logger::warning( "central_api quarantined event {$oms_event['event_id']} to DEAD_LETTER: " . ( $oms_ingest['error_message'] ?? '' ) );
            }
        }

        // آماده‌سازی داده برای ذخیره
        $save_data = array(
            'vendor_account_id' => $this->vendor_account_id,
            'order_number'      => $order_number,
            'event_type'        => $event_type,
            'event_at'          => $event_at,
            'event_uuid'        => $event_uuid,
            'items'             => isset( $event['items'] ) ? $event['items'] : array(),
            'total_amount'      => $this->calculate_total( isset( $event['items'] ) ? $event['items'] : array() ),
        );

        // اگر snapp_order_id در رویداد وجود داشت اضافه کن
        if ( isset( $event['snapp_order_id'] ) ) {
            $save_data['snapp_order_id'] = $event['snapp_order_id'];
        }

        // ذخیره یا به‌روزرسانی در جدول محلی (local table)
        $local_id = $this->order_repo->save_order_from_event( $save_data );

        if ( ! $local_id || is_wp_error( $local_id ) ) {
            $err_msg = is_wp_error( $local_id ) ? $local_id->get_error_message() : 'Failed to save order in local table';
            WSC_Logger::error( "Failed to save order {$order_number} in local table: " . $err_msg );
            return array( 'status' => 'db_failed', 'order_number' => $order_number, 'error' => $err_msg );
        }

        // ثبت اعلان برای رویدادهای مهم
        if ( $event_type === 'NEW_ORDER' ) {

			// جلوگیری از ایجاد سفارش تکراری
			$existing_order_id = $this->order_repo->get_wc_order_id_by_snapp_order( $order_number );

			if ( $existing_order_id ) {
				WSC_Logger::info( "WC order already exists for Snapp order {$order_number}: #{$existing_order_id}" );
				if ( $event_uuid !== '' ) {
					$this->order_repo->record_processed_event_uuid( $event_uuid, $this->vendor_account_id, $event_type, $order_number, $event_at, 'polling' );
				}
				return array( 'status' => 'skipped_duplicate', 'order_number' => $order_number, 'uuid' => $event_uuid );
			}

			// استعلام جزئیات سفارش برای بررسی نوع ارسال، انبار اسنپ و مشخصات خریدار
			$embedded_order = isset( $event['order'] ) && is_array( $event['order'] ) ? $event['order'] : null;
			$order_details  = $embedded_order
				? array( 'data' => $embedded_order )
				: $this->api_service->get_order_details( $order_number );
			$is_fulfilled_by_snapp_warehouse = false;
			$item_origin = 'VENDOR';
			$delivery_type = 'NORMAL';
			$customer_data = array();

			if ( ! is_wp_error( $order_details ) && isset( $order_details['data'] ) ) {
				$order_data = $order_details['data'];
				if ( isset( $order_data['item_origin'] ) ) {
					$item_origin = strtoupper( trim( $order_data['item_origin'] ) );
					$this->order_repo->update_item_origin( $order_number, $item_origin );
					if ( $item_origin !== 'VENDOR' ) {
						$is_fulfilled_by_snapp_warehouse = true;
						WSC_Logger::info( "Snapp Order {$order_number} has item_origin = '{$item_origin}'. Shipped from Snapp Warehouse." );
					}
				}
				if ( isset( $order_data['delivery_type'] ) ) {
					$delivery_type = strtoupper( trim( $order_data['delivery_type'] ) );
				}
				if ( isset( $order_data['customer'] ) && is_array( $order_data['customer'] ) ) {
					$customer_data = $order_data['customer'];
				}
				if ( $use_central_oms && $oms_client ) {
					$oms_client->send_order_details( array(
						'vendor_id'     => $this->vendor_account_id,
						'order_number'  => $order_number,
						'item_origin'   => $item_origin,
						'delivery_type' => $delivery_type,
						'items'         => isset( $order_data['items'] ) && is_array( $order_data['items'] ) ? $order_data['items'] : array(),
					) );
				}
			} else {
				if ( is_wp_error( $order_details ) ) {
					WSC_Logger::warning( "Failed to fetch order details for {$order_number}: " . $order_details->get_error_message() );
				} else {
					WSC_Logger::warning( "Order details for {$order_number} returned invalid format." );
				}
			}

			if ( empty( $customer_data ) && isset( $event['customer'] ) && is_array( $event['customer'] ) ) {
				$customer_data = $event['customer'];
			}

			$this->create_wc_order( $order_number, $save_data['items'], $local_id, $is_fulfilled_by_snapp_warehouse, $item_origin, $delivery_type, $customer_data );
			if ( $use_central_oms && $oms_client ) {
				$oms_client->dispatch_snapp_push_queue( 50, false );
				$oms_client->dispatch_woo_push_queue( 50 );
			}
		} elseif ( $event_type === 'CHANGE_STATUS' ) {
			if ( $use_central_oms && $oms_client ) {
				$oms_client->dispatch_snapp_push_queue( 50, false );
				$oms_client->dispatch_woo_push_queue( 50 );
			}
		}
		elseif ( $event_type === 'RETURN_REQUESTED' ) {
            $this->notification_manager->add(
                'return_requested',
                $this->panel_prefix() . sprintf( 'درخواست مرجوعی برای سفارش #%s', $order_number ),
                sprintf( 'خریدار درخواست مرجوعی برای سفارش شماره %s ثبت کرده است. لطفاً بررسی نمایید.', $order_number ),
                $local_id
            );
        } elseif ( $event_type === 'RETURN_CONFIRMED' ) {

			$this->notification_manager->add(
				'return_confirmed',
				$this->panel_prefix() . sprintf( 'مرجوعی سفارش #%s تأیید شد', $order_number ),
				sprintf( 'مرجوعی سفارش شماره %s توسط اسنپ شاپ تأیید شده است.', $order_number ),
				$local_id
			);

			$wc_order_id = $this->order_repo->get_wc_order_id_by_snapp_order( $order_number );

			if ( $wc_order_id ) {

				$wc_order = wc_get_order( $wc_order_id );

				if ( $wc_order ) {

					if ( $wc_order->get_status() !== 'snapp-returned' ) {

						$wc_order->update_status(
							'snapp-returned',
							'Return confirmed by SnappShop'
						);

					}

				}

			}
			if ( $use_central_oms && $oms_client ) {
				$oms_client->dispatch_snapp_push_queue( 50, false );
				$oms_client->dispatch_woo_push_queue( 50 );
			}

		}elseif ( $event_type === 'CANCELLATION' ) {

			WSC_Logger::info( "Order {$order_number} cancelled at {$event_at}" );

			$wc_order_id = $this->order_repo->get_wc_order_id_by_snapp_order( $order_number );

			if ( $wc_order_id ) {

				$wc_order = wc_get_order( $wc_order_id );

				if ( $wc_order ) {

					// استفاده از status سفارشی تا stock برنگردد
					if ( $wc_order->get_status() !== 'snapp-cancelled' ) {

						$wc_order->update_status(
							'snapp-cancelled',
							'Order cancelled from SnappShop'
						);

					}

				}

			}
			if ( $use_central_oms && $oms_client ) {
				$oms_client->dispatch_snapp_push_queue( 50, false );
				$oms_client->dispatch_woo_push_queue( 50 );
			}
		} elseif ( $event_type === 'CHANGE_STATUS' ) {
			if ( $use_central_oms && $oms_client ) {
				$oms_client->dispatch_snapp_push_queue( 50, false );
				$oms_client->dispatch_woo_push_queue( 50 );
			}
		}

        if ( $event_uuid !== '' ) {
            $this->order_repo->record_processed_event_uuid( $event_uuid, $this->vendor_account_id, $event_type, $order_number, $event_at, 'polling' );
        }

        return array( 'status' => 'saved', 'order_number' => $order_number, 'local_id' => $local_id, 'event_type' => $event_type, 'uuid' => $event_uuid );
    }

    /**
     * ایجاد سفارش در ووکامرس (فقط برای NEW_ORDER)
     * 
     * - بررسی وجود SKU در ووکامرس
     * - افزودن محصولات به سفارش
     * - تنظیم متادیتا برای شناسایی سفارش اسنپ
     * - ذخیره سفارش (موجودی به صورت خودکار توسط ووکامرس کاهش می‌یابد)
     * - به‌روزرسانی جدول محلی با wc_order_id
     * - ثبت اعلان موفقیت یا خطا
     *
     * @param string $order_number
     * @param array  $items
     * @param int    $local_id
     * @param bool   $is_fulfilled_by_snapp_warehouse
     * @param string $item_origin
     * @param string $delivery_type
     * @param array  $customer
     */
    private function create_wc_order( $order_number, $items, $local_id, $is_fulfilled_by_snapp_warehouse = false, $item_origin = 'VENDOR', $delivery_type = 'NORMAL', $customer = array() ) {
        global $wpdb;

        // --- [Duplicate Protection Layer 0: MySQL Advisory Lock] ---
        // قبل از هر بررسی، یک قفل اتمیک MySQL برای این شماره سفارش می‌گیریم.
        // اگر یک پروسس دیگر همزمان در حال ایجاد همین سفارش باشد، اینجا منتظر می‌ماند.
        $lock_name    = 'wsc_create_order_' . $order_number;
        $lock_timeout = 5; // حداکثر ۵ ثانیه صبر می‌کنیم
        $lock_result  = $wpdb->get_var( $wpdb->prepare( "SELECT GET_LOCK(%s, %d)", $lock_name, $lock_timeout ) );

        if ( $lock_result !== '1' ) {
            WSC_Logger::warning( "[Lock Failed] Could not acquire lock for Snapp order {$order_number}. Skipping to avoid race condition." );
            return;
        }

        try {
            // --- [Duplicate Protection Layer 1: Repository Check] ---
            $existing_wc_order_id = $this->order_repo->get_wc_order_id_by_snapp_order( $order_number );
            if ( $existing_wc_order_id ) {
                WSC_Logger::info( "[Skip] WC order already exists for Snapp order {$order_number} (DB linked to #{$existing_wc_order_id})" );
                $wpdb->get_var( $wpdb->prepare( "SELECT RELEASE_LOCK(%s)", $lock_name ) );
                return;
            }

            // --- [Duplicate Protection Layer 2: Woo Meta Check] ---
            $existing_orders = wc_get_orders( array(
                'limit'      => 1,
                'meta_key'   => '_snapp_order_number',
                'meta_value' => $order_number,
                'status'     => array_keys( wc_get_order_statuses() ),
                'orderby'    => 'date',
                'order'      => 'DESC',
            ) );
            if ( ! empty( $existing_orders ) ) {
                $found_order = array_shift( $existing_orders );
                WSC_Logger::warning( "[Duplicate Protection] Found existing WC order {$found_order->get_id()} by meta _snapp_order_number = {$order_number}, skipping creation." );
                // لینک کردن به جدول محلی در صورتی که هنوز نشده
                $this->order_repo->mark_wc_order_created( $order_number, $found_order->get_id() );
                $wpdb->get_var( $wpdb->prepare( "SELECT RELEASE_LOCK(%s)", $lock_name ) );
                return;
            }

        // اعتبارسنجی آیتم‌ها
            if ( empty( $items ) || ! is_array( $items ) ) {
                $error = 'Order has no items, cannot create WC order';
                $this->order_repo->add_sync_error( $order_number, $error );
                WSC_Logger::warning( $error );
                return;
            }

            $missing_skus = array();
            $products = array();

            foreach ( $items as $item ) {
                $sku = isset( $item['sku'] ) ? trim( $item['sku'] ) : null;
                
                // اگر اسنپ فیلد SKU را خالی فرستاده بود، از روی vendor_product_info_id در جدول نگاشت شناسایی کن
                if ( empty( $sku ) && ! empty( $item['vendor_product_info_id'] ) ) {
                    $vpi_key = trim( (string) $item['vendor_product_info_id'] );
                    $mapping = method_exists( $this->mapping_repo, 'get_by_vpi' )
                        ? $this->mapping_repo->get_by_vpi( $vpi_key, $this->vendor_account_id )
                        : null;
                    if ( ! $mapping ) {
                        $mapping = $this->mapping_repo->get_by_snapp_id( $vpi_key );
                    }
                    if ( $mapping && ! empty( $mapping->wc_variation_sku ) ) {
                        $sku = $mapping->wc_variation_sku;
                    }
                }

                if ( empty( $sku ) ) {
                    $missing_skus[] = ! empty( $item['vendor_product_info_id'] ) ? 'SnappID:' . $item['vendor_product_info_id'] : '(SKU not provided)';
                    continue;
                }
                $product_id = wc_get_product_id_by_sku( $sku );
                // اگر با SKU یافت نشد، از روی vendor_product_info_id در جدول نگاشت جستجو کن
                if ( ! $product_id && ! empty( $item['vendor_product_info_id'] ) ) {
                    $mapping = $this->mapping_repo->get_by_snapp_id( trim( $item['vendor_product_info_id'] ) );
                    if ( $mapping && ! empty( $mapping->wc_variation_sku ) ) {
                        $mapped_pid = wc_get_product_id_by_sku( trim( $mapping->wc_variation_sku ) );
                        if ( $mapped_pid ) {
                            $product_id = $mapped_pid;
                        }
                    }
                }
                if ( ! $product_id ) {
                    $missing_skus[] = $sku;
                    continue;
                }
                $qty = isset( $item['deliverable_quantity'] ) ? (int) $item['deliverable_quantity'] : ( isset( $item['quantity'] ) ? (int) $item['quantity'] : 1 );
                if ( $qty <= 0 || ( isset( $item['item_status'] ) && in_array( strtoupper( trim( $item['item_status'] ) ), array( 'CANCELED', 'CANCELLED' ), true ) ) ) {
                    continue;
                }
                $products[] = array(
                    'product_id' => $product_id,
                    'quantity'   => $qty,
                    'price'      => isset( $item['final_price'] ) ? (int) $item['final_price'] : 0,
                );
            }

            // اگر SKU ای یافت نشد، فقط لاگ و اعلان ثبت شود (سفارش ووکامرس ایجاد نمی‌شود)
            if ( ! empty( $missing_skus ) ) {
                $error = sprintf( 'SKU not found in WooCommerce: %s', implode( ', ', $missing_skus ) );
                $is_new_error = ! $this->order_repo->has_sync_error( $order_number, $error );
                $this->order_repo->add_sync_error( $order_number, $error );
                WSC_Logger::warning( "Cannot create WC order for {$order_number}: {$error}" );
                if ( $is_new_error ) {
                    $this->notification_manager->add(
                        'sync_error',
                        $this->panel_prefix() . sprintf( 'خطا در ایجاد سفارش #%s', $order_number ),
                        $error,
                        $local_id
                    );
                }
                return;
            }

            // if there are no products to add (e.g. all were canceled or skipped), do not create the order
            if ( empty( $products ) ) {
                $error = __( 'سفارش فاقد آیتم‌های فعال یا معتبر است (احتمالاً تمامی آیتم‌ها لغو شده‌اند).', 'woo-snappshop-connector' );
                $this->order_repo->add_sync_error( $order_number, $error );
                WSC_Logger::info( "Cannot create WC order for {$order_number}: {$error}" );
                return;
            }

            // ایجاد سفارش ووکامرس
            $order = wc_create_order();
            if ( is_wp_error( $order ) ) {
                $this->order_repo->add_sync_error( $order_number, 'WC create order failed: ' . $order->get_error_message() );
                $this->notification_manager->add(
                    'sync_error',
                    $this->panel_prefix() . sprintf( 'خطا در ایجاد سفارش #%s', $order_number ),
                    'ایجاد سفارش در ووکامرس با خطا مواجه شد: ' . $order->get_error_message(),
                    $local_id
                );
                return;
            }

            foreach ( $products as $prod ) {
                $product = wc_get_product( $prod['product_id'] );
                if ( ! $product ) {
                    continue;
                }
                $order->add_product( $product, $prod['quantity'] );
            }

            // ثبت اطلاعات نام و آدرس خریدار در سفارش ووکامرس
            $first_name  = isset( $customer['first_name'] ) ? sanitize_text_field( trim( $customer['first_name'] ) ) : '';
            $last_name   = isset( $customer['last_name'] ) ? sanitize_text_field( trim( $customer['last_name'] ) ) : '';
            $phone       = isset( $customer['phone'] ) ? sanitize_text_field( trim( $customer['phone'] ) ) : '';
            $national_id = isset( $customer['national_id'] ) ? sanitize_text_field( trim( $customer['national_id'] ) ) : '';

            $address_data = array(
                'first_name' => $first_name,
                'last_name'  => $last_name,
                'phone'      => $phone,
            );

            if ( isset( $customer['address'] ) && is_array( $customer['address'] ) ) {
                $addr = $customer['address'];
                if ( ! empty( $addr['city'] ) ) {
                    $address_data['city'] = sanitize_text_field( $addr['city'] );
                }
                if ( ! empty( $addr['province'] ) || ! empty( $addr['state'] ) ) {
                    $address_data['state'] = sanitize_text_field( ! empty( $addr['province'] ) ? $addr['province'] : $addr['state'] );
                }
                if ( ! empty( $addr['address'] ) || ! empty( $addr['address_1'] ) ) {
                    $address_data['address_1'] = sanitize_text_field( ! empty( $addr['address'] ) ? $addr['address'] : $addr['address_1'] );
                }
                if ( ! empty( $addr['postal_code'] ) || ! empty( $addr['postcode'] ) ) {
                    $address_data['postcode'] = sanitize_text_field( ! empty( $addr['postal_code'] ) ? $addr['postal_code'] : $addr['postcode'] );
                }
            }

            if ( ! empty( $first_name ) || ! empty( $last_name ) || ! empty( $phone ) || ! empty( $address_data['city'] ) ) {
                $order->set_address( $address_data, 'billing' );
                $order->set_address( $address_data, 'shipping' );
            }

            if ( ! empty( $national_id ) ) {
                $order->update_meta_data( '_billing_national_id', $national_id );
                $order->update_meta_data( '_snapp_customer_national_id', $national_id );
            }

            // متادیتا برای تشخیص سفارش اسنپ و پنل مبدأ
            $order->update_meta_data( '_snapp_order_number', $order_number );
            $order->update_meta_data( '_is_snapp_order', 'yes' );
            $order->update_meta_data( '_snapp_sync_source', 'snappshop_api' );
            $order->update_meta_data( '_wsc_vendor_account_id', $this->vendor_account_id );
            if ( $this->vendor_code !== '' ) {
                $order->update_meta_data( '_wsc_vendor_code', $this->vendor_code );
            }
            if ( $this->vendor_label !== '' ) {
                $order->update_meta_data( '_wsc_vendor_label', $this->vendor_label );
            }
            $order->update_meta_data( '_snapp_item_origin', $item_origin );
            $order->update_meta_data( '_snapp_delivery_type', $delivery_type );
            if ( ! empty( $first_name ) || ! empty( $last_name ) ) {
                $order->update_meta_data( '_snapp_buyer_name', trim( "{$first_name} {$last_name}" ) );
            }
            if ( ! empty( $phone ) ) {
                $order->update_meta_data( '_snapp_buyer_phone', $phone );
            }
            if ( $is_fulfilled_by_snapp_warehouse ) {
                $order->update_meta_data( '_snapp_fulfilled_by_warehouse', 'yes' );
            }
            $order->calculate_totals();
            
            $status_note = __( 'Order created from Snapp! Shop', 'woo-snappshop-connector' );
            if ( $is_fulfilled_by_snapp_warehouse ) {
                $status_note .= ' - ' . __( 'ارسال از انبار اسنپ (بدون کسر موجودی فروشگاه)', 'woo-snappshop-connector' );
            }
            $order->set_status( 'snapp-pending', $status_note );
            $order->save();
            
            // اگر سفارش از انبار اسنپ ارسال می‌شود، یادداشت خصوصی ثبت کن
            if ( $is_fulfilled_by_snapp_warehouse ) {
                $order->add_order_note( __( 'این سفارش از انبار اسنپ ارسال شده است (آیتم مرجوعی قبلی). نیازی به بسته‌بندی و ارسال مجدد توسط فروشگاه نیست و موجودی فروشگاه کاهش نیافته است.', 'woo-snappshop-connector' ) );
            }
            WSC_Logger::info( "WC order saved to database with ID {$order->get_id()} for Snapp order {$order_number}" );

            // به‌روزرسانی جدول محلی
            $this->order_repo->mark_wc_order_created( $order_number, $order->get_id() );
            WSC_Logger::info( "WC order #{$order->get_id()} created for Snapp order {$order_number} [vendor={$this->vendor_account_id}]" );

            // همگام‌سازی فوری موجودی جدید به تمام پنل‌های اسنپ (به‌خصوص وقتی موجودی ۱ به ۰ می‌رسد)
            $ssot_mode = class_exists( 'WSC_Settings' ) && WSC_Settings::is_central_oms_enabled();
            if ( ! $ssot_mode && ! $is_fulfilled_by_snapp_warehouse && WSC_Settings::get( 'immediate_cross_panel_stock_sync', 1 ) ) {
                $affected_ids = array();
                foreach ( $products as $prod ) {
                    if ( ! empty( $prod['product_id'] ) ) {
                        $affected_ids[] = (int) $prod['product_id'];
                    }
                }
                $affected_ids = array_values( array_unique( $affected_ids ) );
                if ( ! empty( $affected_ids ) ) {
                    try {
                        WSC_Plugin::get_instance()->get_sync_coordinator()->sync_stock_only_bulk( $affected_ids );
                        WSC_Logger::info( "Immediate cross-panel stock-only sync dispatched after order {$order_number} for WC IDs: " . implode( ',', $affected_ids ) );
                    } catch ( Exception $sync_ex ) {
                        WSC_Logger::warning( "Immediate stock sync error after order {$order_number}: " . $sync_ex->getMessage() );
                    }
                }
            }

            // اعلان به ادمین
            $this->notification_manager->add(
                'new_order',
                $this->panel_prefix() . sprintf( 'سفارش جدید از اسنپ شاپ #%s', $order_number ),
                sprintf( 'سفارش شماره %s (%s) با موفقیت در ووکامرس ثبت شد. شماره سفارش ووکامرس: #%d', $order_number, $this->vendor_label ?: 'پنل اصلی', $order->get_id() ),
                $local_id
            );

        } finally {
            // آزادسازی قفل MySQL در تمام حالت‌ها (موفق یا با خطا)
            $wpdb->get_var( $wpdb->prepare( "SELECT RELEASE_LOCK(%s)", $lock_name ) );
        }
    }

    /**
     * محاسبه جمع کل از آیتم‌های سفارش
     *
     * @param array $items
     * @return int
     */
    private function calculate_total( $items ) {
        $total = 0;
        foreach ( $items as $item ) {
            $qty = isset( $item['deliverable_quantity'] ) ? (int) $item['deliverable_quantity'] : ( isset( $item['quantity'] ) ? (int) $item['quantity'] : 1 );
            $price = isset( $item['final_price'] ) ? (int) $item['final_price'] : 0;
            $total += $qty * $price;
        }
        return $total;
    }

    /**
     * دریافت vendor_id از تنظیمات افزونه
     *
     * @return string
     */
    private function get_vendor_id() {
        if ( $this->vendor_code !== '' ) {
            return $this->vendor_code;
        }
        $settings = new WSC_Settings();
        $options = $settings->get_options();
        return isset( $options['api_vendor_id'] ) ? $options['api_vendor_id'] : '';
    }

    /**
     * تلاش مجدد برای ایجاد سفارش ووکامرس از یک سفارش معلق در جدول محلی
     *
     * @param string $order_number
     * @return array|WP_Error
     */
    public function retry_wc_order( $order_number ) {
        $order_row = $this->order_repo->get_order_by_number( $order_number );
        if ( ! $order_row ) {
            return new WP_Error( 'order_not_found', __( 'سفارش در جدول محلی یافت نشد.', 'woo-snappshop-connector' ) );
        }

        if ( ! empty( $order_row->vendor_account_id ) && (int) $order_row->vendor_account_id !== $this->vendor_account_id && class_exists( 'WSC_Plugin' ) ) {
            return WSC_Plugin::get_instance()->get_order_sync( (int) $order_row->vendor_account_id )->retry_wc_order( $order_number );
        }

        if ( ! empty( $order_row->wc_order_id ) ) {
            return array(
                'wc_order_id'     => (int) $order_row->wc_order_id,
                'already_created' => true,
            );
        }

        if ( $order_row->snapp_status !== 'NEW_ORDER' ) {
            return new WP_Error( 'invalid_status', __( 'فقط برای سفارش‌هایی با وضعیت NEW_ORDER امکان ثبت در ووکامرس وجود دارد.', 'woo-snappshop-connector' ) );
        }

        $local_items = json_decode( $order_row->items_json, true );
        if ( ! is_array( $local_items ) ) {
            $local_items = array();
        }

        $is_fulfilled_by_snapp_warehouse = false;
        $item_origin   = 'VENDOR';
        $delivery_type = 'NORMAL';
        $customer_data = array();
        $items_to_use  = $local_items;

        $order_details = $this->api_service->get_order_details( $order_number );
        if ( ! is_wp_error( $order_details ) && isset( $order_details['data'] ) && is_array( $order_details['data'] ) ) {
            $order_data = $order_details['data'];
            if ( isset( $order_data['item_origin'] ) ) {
                $item_origin = strtoupper( trim( $order_data['item_origin'] ) );
                $this->order_repo->update_item_origin( $order_number, $item_origin );
                if ( $item_origin !== 'VENDOR' ) {
                    $is_fulfilled_by_snapp_warehouse = true;
                }
            }
            if ( isset( $order_data['delivery_type'] ) ) {
                $delivery_type = strtoupper( trim( $order_data['delivery_type'] ) );
            }
            if ( isset( $order_data['customer'] ) && is_array( $order_data['customer'] ) ) {
                $customer_data = $order_data['customer'];
            }

            // اگر API اسنپ SKU جدید و معتبری برای آیتم برگرداند، آن را جایگزین کن؛ در غیر این صورت SKU اصلاح‌شده محلی را نگه دار
            if ( ! empty( $order_data['items'] ) && is_array( $order_data['items'] ) ) {
                foreach ( $order_data['items'] as $idx => $api_item ) {
                    $api_sku = isset( $api_item['sku'] ) ? trim( (string) $api_item['sku'] ) : '';
                    if ( $api_sku !== '' && wc_get_product_id_by_sku( $api_sku ) && isset( $items_to_use[ $idx ] ) ) {
                        $items_to_use[ $idx ]['sku'] = $api_sku;
                    }
                }
            }
        }

        $this->create_wc_order(
            $order_number,
            $items_to_use,
            (int) $order_row->id,
            $is_fulfilled_by_snapp_warehouse,
            $item_origin,
            $delivery_type,
            $customer_data
        );

        $wc_order_id = $this->order_repo->get_wc_order_id_by_snapp_order( $order_number );
        if ( $wc_order_id ) {
            return array(
                'wc_order_id'     => (int) $wc_order_id,
                'already_created' => false,
            );
        }

        $updated_row = $this->order_repo->get_order_by_number( $order_number );
        $err_msg = ( $updated_row && ! empty( $updated_row->sync_errors ) )
            ? $updated_row->sync_errors
            : __( 'سفارش ووکامرس ایجاد نشد. لطفاً کد محصول (SKU) را بررسی کنید.', 'woo-snappshop-connector' );

        return new WP_Error( 'retry_failed', $err_msg );
    }

    /**
     * همگام‌سازی سفارشات به صورت مستقیم از اندپوینت لیست سفارشات (به عنوان Fallback)
     *
     * @param int $days تعداد روزهای اخیر برای بررسی
     * @return array|WP_Error
     */
    public function sync_orders_from_list( $days = 7 ) {
        $start_date = date( 'Y-m-d', strtotime( "-{$days} days" ) );
        $end_date   = date( 'Y-m-d', strtotime( '+1 day' ) ); // شامل کل روز امروز

        WSC_Logger::info( "Fallback Sync: Fetching orders from list endpoint for date range: {$start_date} to {$end_date}" );

        $cursor        = '';
        $has_more      = true;
        $pages_fetched = 0;
        $max_pages     = 20;
        $processed     = 0;
        $saved         = 0;
        $skipped       = 0;
        $failed        = 0;
        $failures      = array();

        while ( $has_more ) {
            if ( $pages_fetched >= $max_pages ) {
                WSC_Logger::warning( "Fallback Sync: Reached max page fetch limit ({$max_pages}). Stopping." );
                break;
            }
            $pages_fetched++;

            $params = array(
                'start_date' => $start_date,
                'end_date'   => $end_date,
            );
            if ( ! empty( $cursor ) ) {
                $params['cursor'] = $cursor;
            }

            $result = $this->api_service->get_orders_list( $params );

            if ( is_wp_error( $result ) ) {
                WSC_Logger::error( "Fallback Sync failed on page {$pages_fetched}: " . $result->get_error_message() );
                if ( $pages_fetched > 1 ) {
                    WSC_Logger::warning( "Fallback Sync partially failed on page {$pages_fetched}; returning previously fetched records." );
                    $pages_fetched--;
                    break;
                }
                return $result;
            }

            $orders = isset( $result['data'] ) && is_array( $result['data'] ) ? $result['data'] : array();

            foreach ( $orders as $order ) {
                $order_number = $order['order_number'];

                // نگاشت آیتم‌ها
                $mapped_items = array();
                if ( ! empty( $order['items'] ) ) {
                    foreach ( $order['items'] as $item ) {
                        $mapped_items[] = array(
                            'sku'                    => isset( $item['sku'] ) ? $item['sku'] : null,
                            'vendor_product_info_id' => isset( $item['vendor_product_info_id'] ) ? $item['vendor_product_info_id'] : '',
                            'canceled_quantity'      => isset( $item['canceled_quantity'] ) ? intval( $item['canceled_quantity'] ) : 0,
                            'deliverable_quantity'   => isset( $item['quantity'] ) ? intval( $item['quantity'] ) : 0,
                            'final_price'            => isset( $item['final_price'] ) ? floatval( $item['final_price'] ) : 0,
                            'item_status'            => isset( $item['item_status'] ) ? $item['item_status'] : 'CONFIRMED'
                        );
                    }
                }

                // تعیین نوع رویداد فرضی بر اساس وضعیت سفارش
                $event_type = 'NEW_ORDER';
                if ( isset( $order['order_status'] ) ) {
                    $status = strtoupper( trim( $order['order_status'] ) );
                    if ( $status === 'CANCELED' || $status === 'CANCELLED' ) {
                        $event_type = 'CANCELLATION';
                    } elseif ( $status === 'RETURNED' ) {
                        $event_type = 'RETURN_CONFIRMED';
                    }
                }

                $pseudo_event = array(
                    'event_type'   => $event_type,
                    'order_number' => $order_number,
                    'event_at'     => isset( $order['created_at'] ) ? $order['created_at'] : current_time( 'mysql' ),
                    'items'        => $mapped_items,
                    'customer'     => isset( $order['customer'] ) && is_array( $order['customer'] ) ? $order['customer'] : array(),
                );

                // ارسال به متد پردازش رویداد
                $res = $this->process_event( $pseudo_event, false, true );
                $processed++;

                if ( is_array( $res ) ) {
                    if ( $res['status'] === 'saved' ) {
                        $saved++;
                    } elseif ( in_array( $res['status'], array( 'skipped_old', 'skipped_duplicate' ), true ) ) {
                        $skipped++;
                    } elseif ( in_array( $res['status'], array( 'failed', 'db_failed' ), true ) ) {
                        $failed++;
                        $failures[] = isset( $res['error'] ) ? $res['error'] : 'Unknown error';
                    }
                } else {
                    $saved++;
                }
            }

            $pagination  = isset( $result['meta']['pagination'] ) ? $result['meta']['pagination'] : array();
            $has_more    = ! empty( $pagination['has_more'] );
            $next_cursor = isset( $pagination['next_cursor'] ) ? (string) $pagination['next_cursor'] : '';

            if ( $has_more && ! empty( $next_cursor ) && $next_cursor !== $cursor ) {
                $cursor = $next_cursor;
                WSC_Logger::info( "Fallback Sync: Page {$pages_fetched} processed (" . count( $orders ) . " orders). Fetching next page." );
            } else {
                $has_more = false;
            }
        }

        WSC_Logger::info( "Fallback Sync Completed. Pages: {$pages_fetched}, Processed: {$processed}, Saved: {$saved}, Skipped: {$skipped}, Failed: {$failed}" );

        return array(
            'total_processed_events' => $processed,
            'saved_count'            => $saved,
            'skipped_count'          => $skipped,
            'failed_count'           => $failed,
            'failures'               => array_slice( array_unique( $failures ), 0, 5 ),
            'pages_fetched'          => $pages_fetched,
            'last_cursor'            => $cursor ?: null
        );
    }
}