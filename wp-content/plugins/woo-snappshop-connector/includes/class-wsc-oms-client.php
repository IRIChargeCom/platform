<?php
/**
 * Thin Channel Adapter Client & Versioned Push Dispatcher communicating with central_api (OMS SSOT).
 *
 * Responsibilities:
 * - Forward SnappShop order events (webhook & poller) and order-details to central_api
 * - Sync VPI mappings from wp_wsc_snappshop_mapping -> central_api oms_snapp_vpi_map
 * - Pull versioned push queues (SNAPP & WOO), enforce MySQL GET_LOCK('sync:{vendor_id}:{vpi}', 3)
 *   plus pre-PATCH stale check (SKIPPED_STALE), send Stock-Only PATCH batches to SnappShop, and ACK
 * - Reserve / cancel WooCommerce storefront checkout orders against central_api
 */

if ( ! defined( 'ABSPATH' ) ) {
    if ( php_sapi_name() !== 'cli' ) {
        exit;
    }
}

class WSC_OMS_Client {

    private $base_url;
    private $api_key;
    private $transport;
    private $api_resolver;
    private $lock_provider;

    /**
     * @param string|null   $base_url
     * @param string|null   $api_key
     * @param callable|null $transport     Optional custom HTTP transport fn(string $method, string $url, array $headers, ?string $body) -> array{code:int,body:string}|WP_Error
     * @param callable|null $api_resolver  Optional fn(int $vendor_id) -> object with patch_products_stock_only()
     * @param callable|null $lock_provider Optional fn(string $action, string $lock_name, int $timeout) -> bool
     */
    public function __construct(
        $base_url = null,
        $api_key = null,
        ?callable $transport = null,
        ?callable $api_resolver = null,
        ?callable $lock_provider = null
    ) {
        $this->base_url      = $base_url !== null ? rtrim( (string) $base_url, '/' ) : WSC_Settings::get_central_oms_base_url();
        $this->api_key       = $api_key !== null ? (string) $api_key : WSC_Settings::get_central_oms_api_key();
        $this->transport     = $transport;
        $this->api_resolver  = $api_resolver;
        $this->lock_provider = $lock_provider;
    }

    public function ingest_snapp_events( array $events ) {
        $payload = count( $events ) === 1 ? reset( $events ) : array( 'events' => array_values( $events ) );
        return $this->request_with_fallback( 'POST', '/snapp/events', '/events_ingest.php', $payload );
    }

    public function send_order_details( array $details ) {
        return $this->request_with_fallback( 'POST', '/snapp/order-details', '/snapp_order_details.php', $details );
    }

    public function sync_vpi_map( array $mappings ) {
        if ( empty( $mappings ) ) {
            return array( 'success' => true, 'synced_count' => 0, 'skipped_count' => 0, 'errors' => array() );
        }
        return $this->request_with_fallback(
            'POST',
            '/snapp/vpi-map/sync',
            '/vpi_map_sync.php',
            array( 'mappings' => array_values( $mappings ) )
        );
    }

    public function ingest_fbs_snapshots( array $snapshots ) {
        if ( empty( $snapshots ) ) {
            return array( 'success' => true, 'ingested_count' => 0, 'skipped_count' => 0, 'stock_push_triggered_count' => 0 );
        }
        return $this->request_with_fallback(
            'POST',
            '/fbs/snapshots/ingest',
            '/fbs_ops.php?action=ingest_snapshots',
            array( 'snapshots' => array_values( $snapshots ) )
        );
    }

    public function run_fbs_cutover( bool $dry_run = true, ?int $vendor_id = null, bool $allow_cached_fallback = false, ?array $live_products = null ) {
        $payload = array(
            'dry_run'               => $dry_run,
            'allow_cached_fallback' => $allow_cached_fallback,
        );
        if ( $vendor_id !== null && $vendor_id > 0 ) {
            $payload['vendor_id'] = $vendor_id;
        }
        if ( $live_products !== null ) {
            $payload['live_products'] = array_values( $live_products );
        }
        return $this->request_with_fallback(
            'POST',
            '/fbs/cutover',
            '/fbs_ops.php?action=cutover',
            $payload
        );
    }

    /**
     * Stream existing wp_wsc_snappshop_mapping rows into central_api oms_snapp_vpi_map.
     */
    public function sync_all_mappings_to_central( $vendor_account_id = null, $batch_size = 500 ) {
        global $wpdb;
        if ( ! isset( $wpdb ) ) {
            return array( 'success' => false, 'message' => 'wpdb unavailable' );
        }
        $table  = $wpdb->prefix . ( defined( 'WSC_MAPPING_TABLE' ) ? WSC_MAPPING_TABLE : 'wsc_snappshop_mapping' );
        $where  = "vendor_product_info_id IS NOT NULL AND vendor_product_info_id != '' AND wc_variation_sku != '' AND wc_variation_sku NOT LIKE '\\_\\_no\\_sku\\_\\_%'";
        $params = array();
        if ( $vendor_account_id !== null && (int) $vendor_account_id > 0 ) {
            $where   .= ' AND vendor_account_id = %d';
            $params[] = (int) $vendor_account_id;
        }

        $sql = "SELECT IFNULL(vendor_account_id, 1) AS vendor_id,
                       vendor_product_info_id,
                       snapp_shop_id AS snapp_inventory_product_id,
                       wc_variation_sku AS local_sku,
                       snapp_stock AS last_api_stock,
                       snapp_warehouse_stock AS last_api_warehouse_stock,
                       snapp_active AS is_active
                FROM {$table}
                WHERE {$where}
                ORDER BY id ASC";
        $rows = ! empty( $params )
            ? $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A )
            : $wpdb->get_results( $sql, ARRAY_A );

        if ( empty( $rows ) ) {
            return array( 'success' => true, 'synced_count' => 0, 'skipped_count' => 0 );
        }

        $total_synced  = 0;
        $total_skipped = 0;
        $errors        = array();
        foreach ( array_chunk( $rows, max( 1, (int) $batch_size ) ) as $chunk ) {
            $res = $this->sync_vpi_map( $chunk );
            if ( is_wp_error( $res ) ) {
                return $res;
            }
            $total_synced  += (int) ( $res['synced_count'] ?? 0 );
            $total_skipped += (int) ( $res['skipped_count'] ?? 0 );
            if ( ! empty( $res['errors'] ) && count( $errors ) < 25 ) {
                $errors = array_merge( $errors, array_slice( (array) $res['errors'], 0, 25 - count( $errors ) ) );
            }
        }

        return array(
            'success'       => true,
            'synced_count'  => $total_synced,
            'skipped_count' => $total_skipped,
            'errors'        => $errors,
        );
    }

    public function fetch_push_queue( string $target = 'SNAPP', int $limit = 50, ?int $vendor_id = null ) {
        $qs = '?target=' . rawurlencode( strtoupper( $target ) ) . '&limit=' . max( 1, $limit );
        if ( $vendor_id !== null && $vendor_id > 0 ) {
            $qs .= '&vendor_id=' . (int) $vendor_id;
        }
        return $this->request_with_fallback( 'GET', '/push-queue' . $qs, '/outbox.php' . $qs, null );
    }

    public function claim_push_item( int $outbox_id ) {
        return $this->request_with_fallback(
            'POST',
            '/push-queue/ack',
            '/outbox.php',
            array(
                'action'    => 'claim',
                'outbox_id' => $outbox_id,
            )
        );
    }

    public function ack_push_item( int $outbox_id, string $status, ?string $error = null, ?int $accepted_stock = null ) {
        $body = array(
            'action'    => 'ack',
            'outbox_id' => $outbox_id,
            'status'    => strtoupper( $status ),
        );
        if ( $error !== null ) {
            $body['last_error'] = $error;
        }
        if ( $accepted_stock !== null ) {
            $body['accepted_stock'] = max( 0, (int) $accepted_stock );
        }
        return $this->request_with_fallback( 'POST', '/push-queue/ack', '/outbox.php', $body );
    }

    public function get_sku_atp( string $sku ) {
        return $this->request_json( 'GET', '/atp.php?sku=' . rawurlencode( trim( $sku ) ), null );
    }

    public function reserve_woo_item( string $order_number, string $sku, int $qty, string $idempotency_key ) {
        return $this->request_json( 'POST', '/reserve.php', array(
            'channel'          => 'WOO',
            'vendor_id'        => null,
            'order_number'     => $order_number,
            'sku'              => $sku,
            'qty'              => $qty,
            'reservation_kind' => 'CONFIRMED',
            'idempotency_key'  => $idempotency_key,
        ) );
    }

    public function cancel_woo_order( string $order_number, string $idempotency_key ) {
        return $this->request_json( 'POST', '/cancel_reservation.php', array(
            'channel'         => 'WOO',
            'order_number'    => $order_number,
            'idempotency_key' => $idempotency_key,
            'actor_source'    => 'WP',
        ) );
    }

    public function cancel_unit( int $unit_id, string $idempotency_key, string $note = '' ) {
        return $this->request_json( 'POST', '/cancel_unit.php', array(
            'unit_id'         => $unit_id,
            'idempotency_key' => $idempotency_key,
            'actor_source'    => 'WP',
            'note'            => $note,
        ) );
    }

    /**
     * Pull pending SNAPP outbox items from central_api, serialize each (vendor_id, vpi)
     * with GET_LOCK('sync:{vendor_id}:{vpi}', 3), verify non-stale version before PATCH,
     * push Stock-Only batches (<= 50/vendor) to SnappShop, and ACK back to central_api.
     */
    public function dispatch_snapp_push_queue( int $limit = 50, bool $high_priority_only = false, ?int $vendor_id = null ) {
        $queue_res = $this->fetch_push_queue( 'SNAPP', $limit, $vendor_id );
        if ( is_wp_error( $queue_res ) ) {
            return $queue_res;
        }

        $items = isset( $queue_res['items'] ) && is_array( $queue_res['items'] ) ? $queue_res['items'] : array();
        $stats = array(
            'fetched'       => count( $items ),
            'sent'          => 0,
            'failed'        => 0,
            'skipped_stale' => 0,
            'alerts'        => 0,
        );

        if ( empty( $items ) ) {
            return array( 'success' => true, 'stats' => $stats );
        }

        $held_locks     = array();
        $by_vendor      = array();
        $mapping_repo   = class_exists( 'WSC_Mapping_Repository' ) ? new WSC_Mapping_Repository() : null;

        try {
            foreach ( $items as $item ) {
                $outbox_id  = (int) ( $item['id'] ?? 0 );
                $event_type = strtoupper( (string) ( $item['event_type'] ?? '' ) );
                $priority   = strtoupper( (string) ( $item['priority'] ?? 'NORMAL' ) );
                $payload    = isset( $item['decoded_payload'] ) && is_array( $item['decoded_payload'] )
                    ? $item['decoded_payload']
                    : ( json_decode( (string) ( $item['payload'] ?? '{}' ), true ) ?: array() );

                if ( $outbox_id <= 0 ) {
                    continue;
                }

                if ( $event_type === 'URGENT_FBS_RECALL_ALERT' ) {
                    if ( class_exists( 'WSC_Notification_Manager' ) ) {
                        $nm = new WSC_Notification_Manager();
                        $nm->add(
                            'urgent_fbs_recall',
                            sprintf( 'هشدار فراخوان فوری انبار اسنپ — سفارش #%s', (string) ( $payload['order_number'] ?? '' ) ),
                            (string) ( $payload['message'] ?? 'Substituted unit returned to Snapp FBS; trigger immediate recall.' ),
                            null
                        );
                    }
                    $this->ack_push_item( $outbox_id, 'SENT' );
                    $stats['alerts']++;
                    continue;
                }

                if ( $event_type !== 'STOCK_SYNC' ) {
                    continue;
                }

                if ( $high_priority_only && $priority !== 'HIGH' ) {
                    continue;
                }

                $vid = (int) ( $payload['vendor_id'] ?? 0 );
                $vpi = trim( (string) ( $payload['vendor_product_info_id'] ?? '' ) );
                if ( $vid <= 0 || $vpi === '' ) {
                    continue;
                }

                $lock_name = "sync:{$vid}:{$vpi}";
                if ( ! isset( $held_locks[ $lock_name ] ) ) {
                    if ( ! $this->acquire_lock( $lock_name, 3 ) ) {
                        $stats['failed']++;
                        continue;
                    }
                    $held_locks[ $lock_name ] = true;
                }

                // Pre-PATCH LWW check inside GET_LOCK so stale versions NEVER hit SnappShop
                $claim = $this->claim_push_item( $outbox_id );
                if ( is_wp_error( $claim ) || empty( $claim['dispatchable'] ) ) {
                    $stats['skipped_stale']++;
                    continue;
                }

                $inv_id        = trim( (string) ( $payload['snapp_inventory_product_id'] ?? '' ) );
                $desired_stock = max( 0, (int) ( $payload['desired_stock'] ?? 0 ) );
                $patch_entry   = $inv_id !== ''
                    ? array( 'id' => $inv_id, 'stock' => $desired_stock )
                    : array( 'vendor_product_info_id' => $vpi, 'stock' => $desired_stock );
                $match_key     = $inv_id !== '' ? $inv_id : $vpi;

                $by_vendor[ $vid ][] = array(
                    'outbox_id'     => $outbox_id,
                    'vendor_id'     => $vid,
                    'vpi'           => $vpi,
                    'inv_id'        => $inv_id,
                    'match_key'     => $match_key,
                    'desired_stock' => $desired_stock,
                    'stock_version' => (int) ( $item['stock_version'] ?? ( $payload['stock_version'] ?? 0 ) ),
                    'patch'         => $patch_entry,
                );
            }

            foreach ( $by_vendor as $vid => $vendor_items ) {
                $v_api = $this->resolve_vendor_api( $vid );
                if ( ! $v_api ) {
                    foreach ( $vendor_items as $vi ) {
                        $this->ack_push_item( $vi['outbox_id'], 'FAILED', 'Missing WSC_API_Service for vendor ' . $vid );
                        $stats['failed']++;
                    }
                    continue;
                }

                foreach ( array_chunk( $vendor_items, 50 ) as $chunk ) {
                    $patch_payload = array_column( $chunk, 'patch' );
                    $api_res       = $v_api->patch_products_stock_only( $patch_payload );
                    $resp_by_key   = array();
                    $chunk_err     = '';

                    if ( is_wp_error( $api_res ) ) {
                        if ( count( $chunk ) > 1 ) {
                            foreach ( $chunk as $single ) {
                                $s_res = $v_api->patch_products_stock_only( array( $single['patch'] ) );
                                if ( ! is_wp_error( $s_res ) && ! empty( $s_res['data'][0] ) ) {
                                    $resp_by_key[ $single['match_key'] ] = $s_res['data'][0];
                                } else {
                                    $resp_by_key[ $single['match_key'] ] = array(
                                        'id'       => $single['match_key'],
                                        'status'   => false,
                                        'messages' => array( is_wp_error( $s_res ) ? $s_res->get_error_message() : 'Snapp PATCH error' ),
                                    );
                                }
                            }
                        } else {
                            $chunk_err = $api_res->get_error_message();
                        }
                    } elseif ( ! empty( $api_res['data'] ) && is_array( $api_res['data'] ) ) {
                        foreach ( $api_res['data'] as $ri ) {
                            if ( isset( $ri['id'] ) ) {
                                $resp_by_key[ (string) $ri['id'] ] = $ri;
                            }
                        }
                    }

                    foreach ( $chunk as $vi ) {
                        $resp       = $resp_by_key[ $vi['match_key'] ] ?? ( $resp_by_key[ $vi['vpi'] ] ?? null );
                        $is_success = is_array( $resp ) && isset( $resp['status'] ) && $resp['status'] === true;

                        if ( $is_success ) {
                            $accepted = WSC_Stock_Policy::resolve_accepted_stock( $resp, $vi['desired_stock'] );
                            $this->ack_push_item( $vi['outbox_id'], 'SENT', null, $accepted );
                            if ( $mapping_repo && $vi['inv_id'] !== '' ) {
                                $mapping_repo->update_snapp_stock_only( $vi['inv_id'], $vi['desired_stock'], $vid, $accepted );
                            }
                            $stats['sent']++;
                        } else {
                            $err_msg = $chunk_err !== ''
                                ? $chunk_err
                                : ( ( is_array( $resp ) && ! empty( $resp['messages'] ) )
                                    ? implode( ', ', (array) $resp['messages'] )
                                    : 'Unknown Snapp PATCH failure' );
                            $this->ack_push_item( $vi['outbox_id'], 'FAILED', $err_msg );
                            $stats['failed']++;
                        }
                    }
                }
            }
        } finally {
            foreach ( array_keys( $held_locks ) as $lock_name ) {
                $this->release_lock( $lock_name );
            }
        }

        return array(
            'success' => $stats['failed'] === 0,
            'stats'   => $stats,
        );
    }

    /**
     * Pull pending WOO STOCK_SYNC items from central_api and apply authoritative online_atp
     * to WooCommerce variation/product _stock without triggering circular sync hooks.
     */
    public function dispatch_woo_push_queue( int $limit = 50, ?callable $stock_applier = null ) {
        $queue_res = $this->fetch_push_queue( 'WOO', $limit );
        if ( is_wp_error( $queue_res ) ) {
            return $queue_res;
        }

        $items = isset( $queue_res['items'] ) && is_array( $queue_res['items'] ) ? $queue_res['items'] : array();
        $stats = array( 'fetched' => count( $items ), 'sent' => 0, 'failed' => 0, 'skipped_stale' => 0 );
        if ( empty( $items ) ) {
            return array( 'success' => true, 'stats' => $stats );
        }

        if ( ! defined( 'DOING_WSC_SYNC' ) ) {
            define( 'DOING_WSC_SYNC', true );
        }

        foreach ( $items as $item ) {
            $outbox_id = (int) ( $item['id'] ?? 0 );
            if ( $outbox_id <= 0 || strtoupper( (string) ( $item['event_type'] ?? '' ) ) !== 'STOCK_SYNC' ) {
                continue;
            }
            $claim = $this->claim_push_item( $outbox_id );
            if ( is_wp_error( $claim ) || empty( $claim['dispatchable'] ) ) {
                $stats['skipped_stale']++;
                continue;
            }

            $payload   = isset( $item['decoded_payload'] ) && is_array( $item['decoded_payload'] )
                ? $item['decoded_payload']
                : ( json_decode( (string) ( $item['payload'] ?? '{}' ), true ) ?: array() );
            $sku       = trim( (string) ( $payload['local_sku'] ?? '' ) );
            $onlineAtp = max( 0, (int) ( $payload['online_atp'] ?? 0 ) );

            if ( $sku === '' ) {
                $this->ack_push_item( $outbox_id, 'FAILED', 'Missing local_sku in WOO STOCK_SYNC payload' );
                $stats['failed']++;
                continue;
            }

            $applied = true;
            $err_msg = null;
            if ( $stock_applier !== null ) {
                $res = $stock_applier( $sku, $onlineAtp, $payload );
                if ( $res === false ) {
                    $applied = false;
                    $err_msg = 'Custom stock_applier returned false';
                }
            } elseif ( function_exists( 'wc_get_product_id_by_sku' ) && function_exists( 'wc_update_product_stock' ) ) {
                $pid = (int) wc_get_product_id_by_sku( $sku );
                if ( $pid > 0 ) {
                    $prod = wc_get_product( $pid );
                    if ( $prod ) {
                        if ( ! $prod->managing_stock() ) {
                            $prod->set_manage_stock( true );
                            $prod->save();
                        }
                        wc_update_product_stock( $prod, $onlineAtp, 'set' );
                    }
                }
            }

            if ( $applied ) {
                $this->ack_push_item( $outbox_id, 'SENT', null, $onlineAtp );
                $stats['sent']++;
            } else {
                $this->ack_push_item( $outbox_id, 'FAILED', $err_msg ?? 'Failed updating WC stock' );
                $stats['failed']++;
            }
        }

        return array(
            'success' => $stats['failed'] === 0,
            'stats'   => $stats,
        );
    }

    private function resolve_vendor_api( int $vendor_id ) {
        if ( $this->api_resolver !== null ) {
            return ( $this->api_resolver )( $vendor_id );
        }
        if ( class_exists( 'WSC_Plugin' ) ) {
            return WSC_Plugin::get_instance()->get_api_service( $vendor_id );
        }
        if ( class_exists( 'WSC_API_Service' ) ) {
            return WSC_API_Service::for_vendor( $vendor_id );
        }
        return null;
    }

    private function acquire_lock( string $lock_name, int $timeout_seconds = 3 ): bool {
        if ( $this->lock_provider !== null ) {
            return (bool) ( $this->lock_provider )( 'acquire', $lock_name, $timeout_seconds );
        }
        global $wpdb;
        if ( isset( $wpdb ) ) {
            return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, $timeout_seconds ) ) === '1';
        }
        return true;
    }

    private function release_lock( string $lock_name ): void {
        if ( $this->lock_provider !== null ) {
            ( $this->lock_provider )( 'release', $lock_name, 0 );
            return;
        }
        global $wpdb;
        if ( isset( $wpdb ) ) {
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
        }
    }

    private function request_with_fallback( string $method, string $rest_path, string $php_path, ?array $body ) {
        $res = $this->request_json( $method, $rest_path, $body );
        if ( is_wp_error( $res ) ) {
            $data = $res->get_error_data();
            $code = is_array( $data ) && isset( $data['http_code'] ) ? (int) $data['http_code'] : 0;
            if ( $code === 404 && $php_path !== '' && $php_path !== $rest_path ) {
                return $this->request_json( $method, $php_path, $body );
            }
        }
        return $res;
    }

    private function request_json( string $method, string $path, ?array $body ) {
        $url     = $this->base_url . '/' . ltrim( $path, '/' );
        $headers = array(
            'Content-Type' => 'application/json',
            'Accept'       => 'application/json',
            'X-API-KEY'    => $this->api_key,
        );
        $encoded = $body !== null ? ( function_exists( 'wp_json_encode' ) ? wp_json_encode( $body ) : json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) : null;

        if ( $this->transport !== null ) {
            $resp = ( $this->transport )( strtoupper( $method ), $url, $headers, $encoded );
            if ( is_wp_error( $resp ) ) {
                return $resp;
            }
            $http_code = (int) ( $resp['code'] ?? 0 );
            $raw_body  = (string) ( $resp['body'] ?? '' );
        } elseif ( function_exists( 'wp_remote_request' ) ) {
            $args = array(
                'method'  => strtoupper( $method ),
                'headers' => $headers,
                'timeout' => 15,
            );
            if ( $encoded !== null ) {
                $args['body'] = $encoded;
            }
            $wp_resp = wp_remote_request( $url, $args );
            if ( is_wp_error( $wp_resp ) ) {
                return $wp_resp;
            }
            $http_code = (int) wp_remote_retrieve_response_code( $wp_resp );
            $raw_body  = (string) wp_remote_retrieve_body( $wp_resp );
        } else {
            return new WP_Error( 'no_http_transport', 'No HTTP transport available for WSC_OMS_Client.' );
        }

        $decoded = json_decode( $raw_body, true );
        if ( ! is_array( $decoded ) ) {
            return new WP_Error(
                'oms_invalid_json',
                "Invalid JSON response from central_api (HTTP {$http_code})",
                array( 'http_code' => $http_code, 'raw' => $raw_body )
            );
        }

        if ( $http_code >= 400 || ( isset( $decoded['success'] ) && $decoded['success'] === false ) ) {
            $msg = (string) ( $decoded['message'] ?? "central_api HTTP {$http_code}" );
            return new WP_Error(
                (string) ( $decoded['error_code'] ?? 'oms_http_error' ),
                $msg,
                array( 'http_code' => $http_code, 'response' => $decoded )
            );
        }

        return $decoded;
    }
}
