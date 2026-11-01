<?php
namespace WP_Arvan\CDN;

use WP_Arvan\API\HTTP\Request_Arvan;
use WP_Arvan\API\Key\Api_Key;
use WP_Arvan\CDN\Cache\Page_Rules;
use WP_Arvan\Helper;

class CDN_Options {
     /**
	 * Save options with ajax req
	 *
	 * @return void
	 */
	public static function ajax_saving_options() {

		// checking for nonce
		if ( ! check_ajax_referer( 'ar-cdn-options-nonce', 'security', false ) ) {
	  
			wp_send_json_error( __('Invalid security token sent.', 'arvancloud-cdn' ), 403 );
			wp_die();

		}

		//checking for allowed option name
		if (! isset($_GET['option_item']['name']) || !self::is_caching_option_allowed( sanitize_text_field($_GET['option_item']['name'])) ) {

			wp_send_json_error( __('Invalid item sent.', 'arvancloud-cdn' ), 403 );
			wp_die();

		}

		if ( sanitize_text_field($_GET['option_item']['name']) == 'setup_recommended_rules' ) {

			/*if ( $_GET['option_item']['status'] == 'true' ) {
                Page_Rules::setup_recommended_rules();
			} else {
				Page_Rules::update_recommended_rules(false);
			}*/
            self::setup_wordpress_optimum_settings();
			wp_send_json_success();
			wp_die();
		}

		// request is correct
		$item = array_map( 'sanitize_text_field', $_GET['option_item'] );

		if ( isset($item[ 'name' ] ) && $item[ 'name' ] == 'automatic_cleaning' ) {
			update_option('arvan-cloud-cdn-automatic-cleaning', ($item['status'] == 'true') ? 1 : 0);
			wp_send_json_success();
			wp_die();
		}


		// should send request to arvancloud
        if($item['name'] == 'ddos_protection_mode')
        {
            $endpoint = '/ddos/settings';
            $data = array('protection_mode' => ($item['status'] == 'true') ? 'javascript' : 'off');
            $response = Request_Arvan::patch($endpoint, json_encode($data));
        }else if($item['name'] == 'cache_status')
        {

            $endpoint = '/caching';
            $data = array('cache_status' => ($item['status'] == 'true') ? 'query_string' : 'off');
            $response = Request_Arvan::patch($endpoint, json_encode($data));
        }else{
            $endpoint = '/caching';
            $data = array($item[ 'name' ] => ($item['status'] == 'true') ? 1 : 0);
            $response = Request_Arvan::patch($endpoint, json_encode($data));
        }


		$http_code = $response->status_code;

		if ($http_code == 500) {
			wp_send_json_error( __( 'ArvanCloud is not responding right now. please try again later.', 'arvancloud-cdn' ), 403 );
		} else if ($http_code == 401) {
			wp_send_json_error( __( 'ArvanCloud API key is invalid. Please try again.', 'arvancloud-cdn' ), 403 );
			Api_Key::reset_api_key();
		} else if ($http_code == 200) {
			wp_send_json_success();
		}
		wp_die();
	}


	private static function is_caching_option_allowed( $option ) {
		$allowed_options = [
			'automatic_cleaning',
			'cache_consistent_uptime',
			'cache_developer_mode',
			'cache_status',
			'cache_page_200',
			'cache_page_any',
			'cache_browser',
			'cache_scheme',
			'cache_ignore_sc',
			'cache_cookie',
			'cache_args',
			'cache_arg',
			'setup_recommended_rules',
            'ddos_protection_mode'
		];

		return in_array($option, $allowed_options);
	}

    /**
	 * Retrieve CDN Settings
	 *
	 * @return void
	 */
	public static function get_cdn_options() {
		$domain = Helper::get_site_domain();

        return Request_Arvan::get("domains/$domain/caching");
	}

    public static function setup_wordpress_optimum_settings(){

        self::wp_optimum_set_waf_rules();
        self::wp_optimum_set_global_rules();
        self::wp_optimum_set_acceleration_rules();
        self::wp_optimum_set_firewall_rules();
        self::wp_optimum_set_page_rules();
    }

    private static function wp_optimum_set_global_rules(){
        /*
         * Set caching data
         */

        $endpoint = '/caching';
        $data = array(
            'cache_status' => 'query_string',
            'cache_developer_mode'=>false,
            'cache_page_200'=>'30d',
            'cache_page_any'=>'0s',
            'cache_browser'=>'5h',
        );
        Request_Arvan::patch($endpoint, json_encode($data));

        $endpoint = '/ddos/settings';
        $data = array(
            "protection_mode"=> "cookie",
        );

        $response = Request_Arvan::patch($endpoint, json_encode($data));

    }


    private static function wp_optimum_set_acceleration_rules(){
        $endpoint 	= '/acceleration';

        $data = array(
            "status"=> "on",
            "extensions"=> []
        );
        array_push( $data['extensions'], 'js', 'css' );

        if(Domain_Info::$plan_level > 1)
        {
            array_push( $data['extensions'], 'gif', 'jpeg', 'png' );
        }
        /*
         * acceleration for professional account should be implemented
         */
        $response = Request_Arvan::patch($endpoint, json_encode($data));

    }

    private static function wp_optimum_set_page_rules(){

        $acceleration = [
            'status' => 'off',
            'extensions' => []
        ];


        $data = [
            'seq'=>'5',
            'cache_status' => 'off',
            'cache_browser'=>'0s',
            'cache_page_any'=>'0s',
            'cache_page_200'=>'0s',
            'cache_ignore_sc'=>false,
            'cache_args'=>false,
            'acceleration' => $acceleration,
            'image_resize'=> [
                'status'=>'off'
            ],
        ];

        if(Page_Rules::is_rule_exist('/wp-admin/*')){
            Page_Rules::remove_rule('/wp-admin/*');
        }
        Page_Rules::add_rule('/wp-admin/*', 'off', $data);

        if ( in_array( 'woocommerce/woocommerce.php', apply_filters( 'active_plugins', get_option( 'active_plugins' ) ) ) ) {

            if(Page_Rules::is_rule_exist('/cart')){
                Page_Rules::remove_rule('/cart');
            }
            Page_Rules::add_rule('/cart', 'off', $data);

            if(Page_Rules::is_rule_exist('/checkout')){
                Page_Rules::remove_rule('/checkout');
            }
            Page_Rules::add_rule('/checkout', 'off', $data);

            if(Page_Rules::is_rule_exist('/my-account')){
                Page_Rules::remove_rule('/my-account');
            }
            Page_Rules::add_rule('/my-account', 'off', $data);
        }

        /*
         * wp upload folder based on acceleration settings
         */

        $acceleration = Acceleration::get_options();

        $data = [
            'seq'=>'5',
            'cache_status' => 'off',
            'cache_browser'=>'0s',
            'cache_page_any'=>'0s',
            'cache_page_200'=>'0s',
            'cache_ignore_sc'=>false,
            'cache_args'=>false,
            'acceleration' => $acceleration,
            'image_resize'=> [
                'status'=>'off'
            ],
        ];

        if(Page_Rules::is_rule_exist('/wp-content/uploads/*')){
            Page_Rules::remove_rule('/wp-content/uploads/*');
        }
        Page_Rules::add_rule('/wp-content/uploads/*', 'off', $data);

    }

    private static function wp_optimum_set_firewall_rules(){
        $data = array(
            'action'        => 'deny',
            'name'          => 'xmlrpcphp Blocking',
            'filter_expr'   => "((http.request.uri.path contains \"/xmlrpc.php**\"))",
            'is_enabled'    => true,
        );

        $endpoint = 'domains/' . Helper::get_site_domain() . '/firewall/rules';

        $response = Request_Arvan::post( $endpoint, json_encode( $data));
    }

    public function wp_optimum_set_waf_rules(){
        
        $dm_info = Domain_Info::get_domain_info();
		if($dm_info['plan_level']>2){
			$waf_enable = Request_Arvan::patch('/waf/settings',json_encode(['mode'=>'protect']));
			
			if($waf_enable->status_code==200){
				$disable = [40002,41001,40026,41018,41029,41032,41033,41035,42069,51001,51033,51037,51039,90025];
				$pak_enable = Request_Arvan::patch('/waf/packages/default',json_encode(['is_enabled'=>true, 'disabled_rules'=>$disable]));
				
				if($pak_enable->status_code==200){
					$disable = [920220,920240,920272,920274,942421];
					$pak_enable = Request_Arvan::patch('/waf/packages/crs',json_encode(['is_enabled'=>true, 'disabled_rules'=>$disable]));
				}
				
				if($pak_enable->status_code==200){
					$disable = [];
					$pak_enable = Request_Arvan::patch('/waf/packages/comodo',json_encode(['is_enabled'=>true, 'disabled_rules'=>$disable]));
				}
				
				if($pak_enable->status_code != 200)
					Helper::show_admin_notice('Unable connect to active packages');
			}else
            	Helper::show_admin_notice('Unable connect to arvan server');
		}
    }
}