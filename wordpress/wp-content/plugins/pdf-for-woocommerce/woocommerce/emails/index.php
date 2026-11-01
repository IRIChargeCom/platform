<?php
if (! defined('ABSPATH')) {
	exit;
}
global $yeepdf_woocommerce_settings_main;
class Yeepdf_Add_Attachments_Woocommerce
{
	function __construct()
	{
		add_filter('woocommerce_email_attachments', array($this, 'add_pdf'), 9999, 4);
		add_filter('woocommerce_settings_tabs_array', array($this, "add_settings_tab"), 50);
		add_action('woocommerce_settings_tabs_settings_pdfs', array($this, 'settings_tab'));
		add_action('add_meta_boxes', array($this, 'add_metabox'));
		add_filter('woocommerce_my_account_my_orders_actions', array($this, "add_action_download"), 10, 2);
		add_action('woocommerce_update_options_settings_pdfs', array($this, 'update_settings'));
		add_action("woocommerce_order_details_before_order_table", array($this, "add_buton_download_pdf_frontend"));
		add_action('manage_shop_order_posts_custom_column', array($this, 'add_buton_link'), 10, 2);
		add_action('manage_woocommerce_page_wc-orders_custom_column', array($this, 'add_buton_link'), 10, 2);
		//add_filter('bulk_actions-edit-shop_order', array($this,"acc_actions"),10, 2);  ///7.8 don't update
		add_action("woocommerce_email_sent", array($this, "yeepdf_remove_all_file"));
		add_action("woocommerce_order_status_changed", array($this, "woocommerce_order_status_changed"), 10, 3);
		add_action("yeepdf_woo_pass_settings", array($this, "add_settings_option"));
		add_action("yeepdf_woo_dropbox_settings", array($this, "add_settings_option"));
		add_action("yeepdf_woo_conditional_settings", array($this, "add_settings_option"));
	}
	function add_settings_option()
	{
		esc_html_e("Upgrade to pro version", 'pdf-for-woocommerce');
	}
	function create_pdf($data, $order_id, $order = null)
	{
		$name = $data["name"];
		$password = $data["password"];
		$name = do_shortcode($name);
		$name = sanitize_file_name($name);
		$password = do_shortcode($password);
		$template_id = $data["template_id"];
		$data_send_settings = array(
			"id_template"     => $template_id,
			"type"            => "html",
			"name"            => $name,
			"datas"           => array(),
			"woo_order_id"    => $order_id,
			"return_html" => true,
		);
		$message = Yeepdf_Create_PDF::pdf_creator_preview($data_send_settings);
		$save_dropbox = get_option("yeepdf_woo_save_dropbox_" . $data["id"]);
		if ($save_dropbox  == "yes") {
			$save_dropbox = true;
		} else {
			$save_dropbox = false;
		}
		$data_send_settings_download = array(
			"id_template" => $template_id,
			"type" => "upload",
			"name" => $name,
			"datas" => array(),
			"woo_order_id" => $order_id,
			"woo_shortcode" => false,
			"password" => $password,
			"html" => $message,
			"save_dropbox" => $save_dropbox,
		);
		$data_send_settings_download = apply_filters("pdf_before_render_datas", $data_send_settings_download);
		$folder_uploads = Yeepdf_Create_PDF::pdf_creator_preview($data_send_settings_download);
		return $folder_uploads;
	}
	function woocommerce_order_status_changed($order_id, $old_status, $new_status)
	{
		global $wpdb;
		$order = wc_get_order($order_id);
		if ($order && is_object($order) && method_exists($order, 'get_id')) {
			$order_status = $order->get_status();
			$table_name = $wpdb->prefix . "vc_pdf_invoices";
			$order_id = $order->get_id();
			$datas = $wpdb->get_results("SELECT * FROM $table_name WHERE enable = 1", ARRAY_A);
			$yeepdf_data = $order->get_meta('_yeepdf');
			if (!is_array($yeepdf_data)) {
				$yeepdf_data = array();
			}
			$order_shortcode = new Yeepdf_Addons_Woocommerce_Shortcodes();
			$order_shortcode->set_order_id($order_id);
			foreach ($datas as $data) {
				if (isset($data["enable_order"])) {
					$status = $this->check_conditional_logic($data, $order_id, $order);
					$enable_order = json_decode($data["enable_order"]);
					//create pdf
					if ($status && is_array($enable_order) && in_array($order_status, $enable_order)) {
						$folder_uploads = $this->create_pdf($data, $order_id, $order);
						$yeepdf_data[$order_id . "-" . $data["id"]] = array(
							"label" => $data["label"],
							"link" => $folder_uploads["url"],
							"path" => $folder_uploads["path"],
							"date" => wp_date(get_option('date_format')),
							"order_status" => $new_status
						);
					}
				}
			}
			$order->update_meta_data('_yeepdf', $yeepdf_data);
			$order->save();
		}
	}
	function add_pdf($attachments, $email_id, $order, $email)
	{
		global $wpdb;
		if (! is_object($order) || ! method_exists($order, 'get_id')) {
			return $attachments;
		}
		$table_name = $wpdb->prefix . "vc_pdf_invoices";
		$order_id = $order->get_id();
		$datas = $wpdb->get_results("SELECT * FROM $table_name WHERE enable = 1", ARRAY_A);
		foreach ($datas as $data) {
			if (isset($data["attachments"])) {
				$enable_attas = json_decode($data["attachments"]);
				if (!is_array($enable_attas)) {
					$enable_attas = array();
				}
				$yeepdf_data = $order->get_meta('_yeepdf');
				if (! is_array($yeepdf_data)) {
					$yeepdf_data = array();
				}
				if (in_array($email_id, $enable_attas)) {
					if (isset($yeepdf_data[$order_id . "-" . $data["id"]])) {
						$path = isset($yeepdf_data[$order_id . "-" . $data["id"]]["path"]) ? $yeepdf_data[$order_id . "-" . $data["id"]]["path"] : '';
						// If the cached file is missing, regenerate the PDF and refresh the cache.
						if (! empty($path) && file_exists($path)) {
							$status       = $this->check_conditional_logic($data, $order_id, $order);
							if ($status) {
								$attachments[] = $path;
							}
						} else {
							$order_status = $order->get_status();
							$enable_order = json_decode($data["enable_order"]);
							$status       = $this->check_conditional_logic($data, $order_id, $order);
							if ($status && is_array($enable_order) && in_array($order_status, $enable_order)) {
								$folder_uploads = $this->create_pdf($data, $order_id, $order);
								if (is_array($folder_uploads) && ! empty($folder_uploads["path"])) {
									$attachments[] = $folder_uploads["path"];
									// Update the cached meta so next email send can reuse it.
									$yeepdf_data[$order_id . "-" . $data["id"]] = array(
										"label"        => $data["label"],
										"link"         => isset($folder_uploads["url"]) ? $folder_uploads["url"] : '',
										"path"         => $folder_uploads["path"],
										"date"         => wp_date(get_option('date_format')),
										"order_status" => $order_status,
									);
									$order->update_meta_data('_yeepdf', $yeepdf_data);
									$order->save();
								}
							}
						}
					} else {
						$order_status = $order->get_status();
						$enable_order = json_decode($data["enable_order"]);
						$status = $this->check_conditional_logic($data, $order_id, $order);
						if ($status && is_array($enable_order) && in_array($order_status, $enable_order)) {
							$folder_uploads = $this->create_pdf($data, $order_id, $order);
							$attachments[] = $folder_uploads["path"];
						}
					}
				}
			}
		}
		return $attachments;
	}
	function yeepdf_remove_all_file()
	{
		$check_settings = get_option("pdf_creator_save_pdf");
		if ($check_settings == "yes") {
			Yeepdf_Settings_Main::destroy_all_files();
		}
	}
	function acc_actions($actions)
	{
		$actions['pdf_creator'] = esc_html__('Invoices PDF', 'pdf-for-woocommerce');
		return $actions;
	}
	public static function get_link_dowload_by_order_id($order_id)
	{
		global $wpdb;
		$table_name = $wpdb->prefix . "vc_pdf_invoices";
		if (is_numeric($order_id)) {
			$order = wc_get_order($order_id);
		} else {
			$order = $order_id;
		}
		if (! is_object($order) || ! method_exists($order, 'get_id')) {
			return [];
		}
		$order_id = $order->get_id();
		$order_status  = $order->get_status();
		$link_download_pdfs = array();
		$datas = $wpdb->get_results("SELECT * FROM $table_name WHERE enable = 1", ARRAY_A);
		$order_shortcode = new Yeepdf_Addons_Woocommerce_Shortcodes();
		foreach ($datas as $data) {
			$my_account_buttons = $data["my_account_buttons"];
			if (isset($data["enable_order"])) {
				$available = false;
				$enable_order = json_decode($data["enable_order"]);
				if (is_array($enable_order) && in_array($order_status, $enable_order)) {
					switch ($my_account_buttons) {
						case "available":
							$yeepdf_data = $order->get_meta('_yeepdf');
							if (is_array($yeepdf_data)) {
								foreach ($yeepdf_data as $id => $pdf) {
									if (isset($pdf["path"]) && file_exists($pdf["path"])) {
										$link_download_pdfs[$id] = $pdf;
									}
								}
							}
							break;
						case "custom":
							$my_account_order_status = json_decode($data["my_account_order_status"]);
							if ($my_account_order_status == "") {
								$my_account_order_status = array();
							}
							if (is_array($my_account_order_status) && in_array($order_status, $my_account_order_status)) {
								$available = true;
							}
							break;
						case "always":
							$available = true;
							break;
					}
					$enable_order = json_decode($data["enable_order"]);
					if ($available) {
						$link_download_home = get_home_url();
						$name = $data["name"];
						$password = $data["password"];
						$order_shortcode->set_order_id($order_id);
						$name = do_shortcode($name);
						$name = urlencode($name);
						$password = urlencode($password);
						$link_download = add_query_arg(array("pdf_preview" => "preview", "id" => $data["template_id"], "download" => "1", "woo_order" => $order_id, "pdf_name" => $name, "pdf_password" => $password), $link_download_home);
						$link_download_pdf = wp_nonce_url($link_download, "yeepdf");
						$link_download_pdfs[$data["id"]] =  array("link" => $link_download_pdf, "label" => $data["label"], "date" => wp_date(get_option('date_format')));
					}
				}
			}
		}
		return $link_download_pdfs;
	}
	function add_buton_download_pdf_frontend($order_id)
	{
		$link_download_pdfs = self::get_link_dowload_by_order_id($order_id);
		if (count($link_download_pdfs) > 0) {
			foreach ($link_download_pdfs as $id => $pdf) {
?>
				<p><strong><?php echo esc_html($pdf["label"]) ?>: </strong> <a href="<?php echo esc_url($pdf["link"]) ?>"><?php esc_html_e("Download", "pdf-for-woocommerce") ?></a></p>
				<?php
			}
		}
	}
	function add_action_download($actions, $order)
	{
		if (! is_object($order) || ! method_exists($order, 'get_id')) {
			return $actions;
		}
		$link_download_pdfs = self::get_link_dowload_by_order_id($order);
		$order_id = $order->get_id();
		if (count($link_download_pdfs) > 0) {
			foreach ($link_download_pdfs as $id => $pdf) {
				$actions["yeepdf_" . $order_id . "_" . $id] = array("url" => $pdf["link"], "name" => $pdf["label"]);
			}
		}
		return $actions;
	}
	public function add_metabox()
	{
		add_meta_box(
			'pdf_creator-woo',
			esc_html__('PDF', 'pdf-for-woocommerce'),
			array($this, 'render_metabox_hight_performation'),
			wc_get_page_screen_id('shop-order'),
			'side',
			'default'
		);
	}
	function render_metabox_hight_performation($object)
	{
		global $wpdb;
		$table_name = $wpdb->prefix . "vc_pdf_invoices";
		$order = is_a($object, 'WP_Post') ? wc_get_order($object->ID) : $object;
		if (! is_object($order) || ! method_exists($order, 'get_id')) {
			return;
		}
		$order_id = $order->get_id();
		$order_status  = $order->get_status();
		$link_download_home = get_home_url();
		$datas = $wpdb->get_results("SELECT * FROM $table_name WHERE enable = 1", ARRAY_A);
		$check  = false;
		foreach ($datas as $data) {
			if (isset($data["enable_order"])) {
				$enable_order = json_decode($data["enable_order"]);
				if (is_array($enable_order) && in_array($order_status, $enable_order)) {
					$check = true;
					$name = $data["name"];
					$order_shortcode = new Yeepdf_Addons_Woocommerce_Shortcodes();
					$order_shortcode->set_order_id($order_id);
					$name = do_shortcode($name);
					$name = urlencode($name);
					$link_download = add_query_arg(array("pdf_preview" => "preview", "id" => $data["template_id"], "download" => "1", "woo_order" => $order_id, "pdf_name" => $name), $link_download_home);
					$link_preview = add_query_arg(array("pdf_preview" => "preview", "id" => $data["template_id"], "woo_order" => $order_id, "pdf_name" => $name), $link_download_home);
				?>
					<h3><?php echo esc_attr($data["label"]) ?></h3>
					<div>
						<a class="button button-primary" href="<?php echo esc_url($link_download) ?>"><?php esc_html_e("Download", 'pdf-for-woocommerce') ?></a>
						<a target="_blank" class="button" href="<?php echo esc_url($link_preview) ?>"><?php esc_html_e("Preview", 'pdf-for-woocommerce') ?></a>
					</div>
			<?php
				}
			}
		}
		if (!$check) {
			esc_html_e("No PDF - ", 'pdf-for-woocommerce');
			?>
			<a target="_blank" href="<?php echo esc_url(admin_url('admin.php?page=wc-settings&tab=settings_pdfs&subview=pdf_creator_form_settings')) ?>"><?php esc_html_e("Manager PDF", 'pdf-for-woocommerce') ?></a>
			<?php
		}
	}
	function add_buton_link($column, $post_id)
	{
		switch ($column) {
			case "pdf_creator":
				$link_download_pdfs = self::get_link_dowload_by_order_id($post_id);
				if (count($link_download_pdfs) > 0) {
					foreach ($link_download_pdfs as $id => $pdf) {
			?>
						<strong><?php echo esc_html($pdf["label"]) ?>: </strong> <a download href="<?php echo esc_url($pdf["link"]) ?>"><span class="dashicons dashicons-download"></span></a>
		<?php
					}
				}
				break;
		}
	}
	function add_settings_tab($settings_tabs)
	{
		$settings_tabs['settings_pdfs'] = esc_html__('PDF', 'pdf-for-woocommerce');
		return $settings_tabs;
	}
	function update_settings()
	{
		global $wpdb;
		$table_name =  $wpdb->prefix . "vc_pdf_invoices";
		//save tempalte
		$id = 0;
		if (isset($_POST["pdf_id"])) {
			$id = sanitize_text_field(wp_unslash($_POST["pdf_id"]));
		}
		$logic = "";
		if (isset($_POST["logic"])) {
			$logic = sanitize_text_field(wp_unslash($_POST["logic"]));
		}
		$yeepdf_logic = array();
		if ($logic == 1 && isset($_POST["yeepdf_logic"])) {
			$yeepdf_logic = map_deep(wp_unslash($_POST["yeepdf_logic"]), 'sanitize_text_field');
		}
		$enable = 0;
		if (isset($_POST["yeepdf_woocommerce_enabled"])) {
			$enable = 1;
		}
		if (isset($_POST["yeepdf_woocommerce_save_dropbox"])) {
			$save_dropbox = "yes";
		} else {
			$save_dropbox = "no";
		}
		$template_id = 0;
		if (isset($_POST["template_id"])) {
			$template_id = sanitize_text_field(wp_unslash($_POST["template_id"]));
		}
		$enable_order = array();
		if (isset($_POST["enable_order"])) {
			$enable_order = map_deep(wp_unslash($_POST["enable_order"]), 'sanitize_text_field');
		}
		$attachments = array();
		if (isset($_POST["attachments"])) {
			$attachments = map_deep(wp_unslash($_POST["attachments"]), 'sanitize_text_field');
		}
		$my_account_order_status = array();
		if (isset($_POST["my_account_order_status"])) {
			$my_account_order_status = map_deep(wp_unslash($_POST["my_account_order_status"]), 'sanitize_text_field');
		}
		$label = "";
		if (isset($_POST["label"])) {
			$label = sanitize_text_field(wp_unslash($_POST["label"]));
		}
		$name = "";
		if (isset($_POST["name"])) {
			$name = sanitize_text_field(wp_unslash($_POST["name"]));
		}
		$password = "";
		if (isset($_POST["password"])) {
			$password = sanitize_text_field(wp_unslash($_POST["password"]));
		}
		$my_account_buttons = "";
		if (isset($_POST["my_account_buttons"])) {
			$my_account_buttons = sanitize_text_field(wp_unslash($_POST["my_account_buttons"]));
		}
		$atts = array(
			"enable" => $enable,
			"label" => $label,
			"template_id" => $template_id,
			"name" => $name,
			"enable_order" => json_encode($enable_order),
			"attachments" => json_encode($attachments),
			"password" => $password,
			"conditional_logic" => $logic,
			"my_account_buttons" => $my_account_buttons,
			"my_account_order_status" => json_encode($my_account_order_status),
			"conditional_logic_datas" => json_encode($yeepdf_logic)
		);
		if ($id < 1) {
			$wpdb->insert(
				$table_name,
				$atts
			);
			$id = $wpdb->insert_id;
			update_option("yeepdf_woo_save_dropbox_" . $id, $save_dropbox);
		} else {
			//update
			$id_done = $wpdb->update(
				$table_name,
				$atts,
				array(
					'id' => $id
				),
			);
			update_option("yeepdf_woo_save_dropbox_" . $id, $save_dropbox);
		}
		$location = admin_url('admin.php?page=wc-settings&tab=settings_pdfs&subview=pdf_creator_form_settings&pdf_id=' . $id);
		wp_redirect($location);
	}
	function settings_tab()
	{
		global $wpdb;
		$table_name = $wpdb->prefix . "vc_pdf_invoices";
		$pdf_id  = isset($_GET['pdf_id']) ? intval(sanitize_text_field($_GET['pdf_id'])) : -1;
		$orders_types_ol = array(
			"new_order" => esc_html__("New order", 'pdf-for-woocommerce'),
			"cancelled_order" => esc_html__("Cancelled order", 'pdf-for-woocommerce'),
			"failed_order" => esc_html__("Failed order", 'pdf-for-woocommerce'),
			"on-hold" => esc_html__("Order on-hold", 'pdf-for-woocommerce'),
			"processing_order" => esc_html__("Processing order", 'pdf-for-woocommerce'),
			"completed" => esc_html__("Completed order", 'pdf-for-woocommerce'),
			"refunded" => esc_html__("Refunded order", 'pdf-for-woocommerce'),
			"failed" => esc_html__("Failed order", 'pdf-for-woocommerce'),
			"customer_invoice" => esc_html__("Customer invoice", 'pdf-for-woocommerce'),
			"customer_note" => esc_html__("Customer note", 'pdf-for-woocommerce'),
		);
		$wc_emails = WC()->mailer()->get_emails();
		$statuses_raw = wc_get_order_statuses();
		$statuses = array();
		foreach ($statuses_raw as $key => $label) {
			$clean_key = str_replace('wc-', '', $key); // Loại bỏ wc-
			$statuses[$clean_key] = $label;
		}
		$orders_types = array();
		foreach ($wc_emails as $key => $email) {
			$array_remove = array("customer_reset_password", "customer_new_account", "failed_order");
			$orders_types[$email->id] = $email->title;
		}
		?>
		<h3><?php esc_html_e("PDF Invoices", 'pdf-for-woocommerce') ?></h3>
		<p><a href="admin.php?page=wc-settings&tab=settings_pdfs&subview=pdf_creator_form_settings&pdf_id=0" class="button-primary button"><?php esc_attr_e("Add new PDF", 'pdf-for-woocommerce') ?></a></p>
		<?php
		if ($pdf_id >= 0) {
			//remove
			if (isset($_REQUEST['action']) && $_REQUEST['action'] == "delete" && isset($_REQUEST['nonce']) && wp_verify_nonce($_REQUEST['nonce'], "yeepdf_woocommerce_remove")) {
				$wpdb->query(
					$wpdb->prepare(
						"DELETE FROM $table_name WHERE id = %d",
						$pdf_id
					)
				);
				$location = admin_url('admin.php?page=wc-settings&tab=settings_pdfs');
				wp_redirect($location);
			}
			if ($pdf_id == 0) {
				$settings = array(
					"enable" => 1,
					"label" => "",
					"template_id" => "",
					"name" => '[yeepdf_order_id]-invoice',
					"enable_order" => array(),
					"attachments" => array(),
					"password" => "",
					"my_account_buttons" => "available",
					"my_account_order_status" => array(),
					"conditional_logic" => "",
					"conditional_logic_datas" => "",
				);
			} else {
				$settings = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table_name WHERE id = %d", $pdf_id), ARRAY_A);
			}
			if ($settings) {
		?>
				<div class="yeepdf-container-tab">
					<h3>PDF</h3>
					<div class="yeepdf-container-inner-tab">
						<input type="hidden" name="pdf_id" value="<?php echo esc_attr($pdf_id) ?>" />
						<table class="form-table">
							<tr valign="top">
								<th scope="row" class="titledesc">
									<label for="yeepdf_woocommerce_enabled"><?php esc_attr_e("Enable/Disable", "pdf-for-woocommerce") ?></label>
								</th>
								<td class="forminp">
									<fieldset>
										<legend class="screen-reader-text"><span><?php esc_attr_e("Enable/Disable", "pdf-for-woocommerce") ?></span></legend>
										<label for="yeepdf_woocommerce_enabled">
											<input class="" type="checkbox" name="yeepdf_woocommerce_enabled" id="yeepdf_woocommerce_enabled" value="1" <?php checked(1, $settings["enable"]) ?>> <?php esc_attr_e("Enable this PDF", "pdf-for-woocommerce") ?></label><br>
									</fieldset>
								</td>
							</tr>
							<tr valign="top">
								<th scope="row" class="titledesc">
									<label><?php esc_html_e("Label", 'pdf-for-woocommerce') ?></label>
								</th>
								<td class="forminp">
									<input type="text" class="regular-text" name="label" value="<?php echo esc_attr($settings["label"]) ?>" required>
									<div class="yeepdf-settings-description">
										<label><?php esc_html_e("Add a descriptive label to help you  differentiate between multiple PDF settings.", 'pdf-for-woocommerce') ?></label>
									</div>
								</td>
							</tr>
							<tr valign="top">
								<th scope="row" class="titledesc">
									<label><?php esc_html_e("PDF Template", 'pdf-for-woocommerce') ?></label>
								</th>
								<td class="forminp">
									<select name="template_id" class="regular-text">
										<?php
										$pdf_templates = get_posts(array("post_type" => "yeepdf", "numberposts" => -1));
										foreach ($pdf_templates as $pdf_template) {
											$k = $pdf_template->ID;
										?>
											<option <?php selected($k, $settings["template_id"]) ?> value="<?php echo esc_attr($k) ?>"><?php echo esc_html($pdf_template->post_title) ?></option>
										<?php } ?>
									</select>
								</td>
							</tr>
							<tr valign="top">
								<th scope="row" class="titledesc">
									<label><?php esc_html_e("PDF Name", 'pdf-for-woocommerce') ?></label>
								</th>
								<td class="forminp">
									<?php
									Yeepdf_Settings_Main::add_number_seletor("name", $settings["name"]);
									?>
									<div class="yeepdf-settings-description">
										<label><?php esc_html_e("Set the filename for the generated PDF", 'pdf-for-woocommerce') ?></label>
									</div>
								</td>
							</tr>
							<tr valign="top">
								<th scope="row" class="titledesc">
									<label><?php esc_html_e("Enable when order status", 'pdf-for-woocommerce') ?></label>
								</th>
								<td class="forminp">
									<div class="yeepdf-settings-boxcontent">
										<?php
										$enable_order = $settings["enable_order"];
										if (!is_array($enable_order)) {
											$enable_order = json_decode($enable_order, true);
											if (!$enable_order) {
												$enable_order = array();
											}
										}
										foreach ($statuses as $key => $value) {
											$checked = "";
											if (is_array($enable_order) && in_array($key, $enable_order)) {
												$checked = "checked";
											}
										?>
											<input id="yeepdf_woocommerce_pdf_enable_<?php echo esc_attr($key) ?>" <?php echo esc_html($checked) ?> value="<?php echo esc_attr($key) ?>" type="checkbox" name="enable_order[]"> <label for="yeepdf_woocommerce_pdf_enable_<?php echo esc_attr($key) ?>"><?php echo esc_html($value) ?></label><br>
										<?php
										}
										do_action("yeepdf_enable_status", $enable_order);
										?>
										<br>
									</div>
								</td>
							</tr>
							<tr valign="top">
								<th scope="row" class="titledesc">
									<label><?php esc_html_e("Attachment to", 'pdf-for-woocommerce') ?></label>
								</th>
								<td class="forminp">
									<div class="yeepdf-settings-boxcontent">
										<?php
										foreach ($orders_types as $key => $value) {
											$checked = "";
											$attachments = $settings["attachments"];
											if (!is_array($attachments)) {
												$attachments = json_decode($attachments, true);
												if (!$attachments) {
													$attachments = array();
												}
											}
											if (is_array($attachments) && in_array($key, $attachments)) {
												$checked = "checked";
											}
										?>
											<input id="yeepdf_woocommerce_pdf_atta_<?php echo esc_attr($key) ?>" <?php echo esc_html($checked) ?> value="<?php echo esc_attr($key) ?>" type="checkbox" name="attachments[]"><label for="yeepdf_woocommerce_pdf_atta_<?php echo esc_attr($key) ?>"> <?php echo esc_html($value) ?></label><br>
										<?php
										} ?>
									</div>
								</td>
							</tr>
							<tr valign="top">
								<th scope="row" class="titledesc">
									<label><?php esc_html_e("Password", 'pdf-for-woocommerce') ?></label>
								</th>
								<td class="forminp">
									<?php
									do_action("yeepdf_woo_pass_settings", $settings, $pdf_id);
									?>
									<div class="yeepdf-settings-description">
										<label><?php esc_html_e("You have the option to password-protect your PDF documents", 'pdf-for-woocommerce') ?></label>
									</div>
								</td>
							</tr>
							<tr valign="top">
								<th scope="row" class="titledesc">
									<label for="yeepdf_woocommerce_save_dropbox"><?php esc_attr_e("Save PDF to Dropbox", "pdf-for-woocommerce") ?></label>
								</th>
								<td class="forminp">
									<?php
									do_action("yeepdf_woo_dropbox_settings", $settings, $pdf_id);
									?>
									<div class="yeepdf-settings-description">
										<label><?php esc_html_e("You can save this PDF file in Dropbox", 'pdf-for-woocommerce') ?></label>
									</div>
								</td>
							</tr>
							<tr valign="top">
								<th scope="row" class="titledesc">
									<label><?php esc_html_e("Allow My Account invoice download", 'pdf-for-woocommerce') ?></label>
								</th>
								<td class="forminp">
									<select name="my_account_buttons" class="yeepdf_my_account_buttons">
										<option <?php selected($settings["my_account_buttons"], "available") ?> value="available"><?php esc_html_e("Only when an invoice is already created/emailed", 'pdf-for-woocommerce') ?></option>
										<option <?php selected($settings["my_account_buttons"], "custom") ?> value="custom"><?php esc_html_e("Only for specific order statuses (define below)", 'pdf-for-woocommerce') ?></option>
										<option <?php selected($settings["my_account_buttons"], "always") ?> value="always"><?php esc_html_e("Always", 'pdf-for-woocommerce') ?></option>
										<option <?php selected($settings["my_account_buttons"], "never") ?> value="never"><?php esc_html_e("Never", 'pdf-for-woocommerce') ?></option>
									</select>
									<div class="yeepdf-settings-boxcontent yeepdf_my_account_buttons_custom <?php echo esc_attr(($settings["my_account_buttons"] != "custom") ? "hidden" : "show");  ?>">
										<?php
										foreach ($statuses as $key => $value) {
											$checked = "";
											$my_account_order_status = $settings["my_account_order_status"];
											if (!is_array($my_account_order_status)) {
												$my_account_order_status = json_decode($my_account_order_status, true);
												if (!$my_account_order_status) {
													$my_account_order_status = array();
												}
											}
											if (is_array($my_account_order_status) && in_array($key, $my_account_order_status)) {
												$checked = "checked";
											}
										?>
											<input id="yeepdf_woocommerce_pdf_my_account_<?php echo esc_attr($key) ?>" <?php echo esc_html($checked) ?> value="<?php echo esc_attr($key) ?>" type="checkbox" name="my_account_order_status[]"><label for="yeepdf_woocommerce_pdf_my_account_<?php echo esc_attr($key) ?>"> <?php echo esc_html($value) ?></label><br>
										<?php
										} ?>
									</div>
								</td>
							</tr>
							<tr valign="top">
								<th scope="row" class="titledesc">
									<label><?php esc_html_e("Conditional Logic", 'pdf-for-woocommerce') ?></label>
								</th>
								<td class="forminp">
									<div class="yeepdf-settings-boxcontent">
										<?php
										do_action("yeepdf_woo_conditional_settings", $settings, $pdf_id);
										?>
									</div>
								</td>
							</tr>
						</table>
					</div>
				</div>
<?php
			} else {
				esc_html_e("404 not found", 'pdf-for-woocommerce');
			}
		} else {
			//show table
			$table = new YeePDF_Woocommerce_List_Table();
			$table->prepare_items();
			$table->display();
		}
	}
	function check_conditional_logic($data, $order_id, $order)
	{
		$send_status = true;
		if (isset($data["conditional_logic"]) && $data["conditional_logic"] == "1") {
			if (class_exists('Yeepdf_Addons_Woocommerce_Shortcodes')) {
				$order_shortcode = new Yeepdf_Addons_Woocommerce_Shortcodes();
				$order_shortcode->set_order_id($order_id);
			}
			$settings = json_decode($data["conditional_logic_datas"], true);
			$display = $settings["type"];
			$trigger = $settings["logic"];
			$datas = $settings["conditional"];
			$rs = array();
			foreach ($datas as $logic_key => $logic_values) {
				$shortcode = $logic_values['name'];
				if ($shortcode != "" && (strpos($shortcode, '[') === false || strpos($shortcode, ']') === false)) {
					$shortcode = '[' . $logic_values['name'] . ']';
				}
				$value_id = do_shortcode($shortcode);
				$operator = $logic_values["rule"];
				$value = $logic_values["value"];
				$rs[] = $this->conditional_logic_check_single($value_id, $operator, $value);
			}
			if ($trigger == "all") {
				$check_rs = true;
				foreach ($rs as $fkey => $fvalue) {
					if ($fvalue == false) {
						$check_rs = false;
						break;
					}
				}
			} else {
				$check_rs = false;
				foreach ($rs as $fkey => $fvalue) {
					if ($fvalue == true) {
						$check_rs = true;
						break;
					}
				}
			}
			if ($display == "show") {
				if ($check_rs == true) {
					$send_status = true;
				} else {
					$send_status = false;
				}
			} else {
				if ($check_rs == true) {
					$send_status = false;
				} else {
					$send_status = true;
				}
			}
		}
		return $send_status;
	}
	function conditional_logic_check_single($value_id, $operator, $value)
	{
		$rs = false;
		switch ($operator) {
			case "is":
				if ($value_id == $value) {
					$rs = true;
				}
				break;
			case "isnot":
				if ($value_id != $value) {
					$rs = true;
				}
				break;
			case "e":
				if ($value_id == "") {
					$rs = true;
				}
				break;
			case "!e":
				if ($value_id != "") {
					$rs = true;
				}
				break;
			case "contains":
				if (str_contains($value_id, $value)) {
					$rs = true;
				}
				break;
			case "notcontains":
				if (!str_contains($value_id, $value)) {
					$rs = true;
				}
				break;
			case "starts_with":
				if (str_starts_with($value_id, $value)) {
					$rs = true;
				}
				break;
			case "ends_with":
				if (str_ends_with($value_id, $value)) {
					$rs = true;
				}
				break;
			case "greater_than":
				if ($value_id > $value) {
					$rs = true;
				}
				break;
			case "less_than":
				if ($value_id < $value) {
					$rs = true;
				}
				break;
			case "array":
				$values = array_map('trim', explode(',', $value));
				if (in_array($value_id, $values)) {
					$rs = true;
				}
				break;
			case "!array":
				$values = array_map('trim', explode(',', $value));
				if (!in_array($value_id, $values)) {
					$rs = true;
				}
				break;
			case "array_contain":
				$values = array_map('trim', explode(',', $value));
				foreach ($values as $vl) {
					if (str_contains($value_id, $vl)) {
						$rs = true;
					}
				}
				break;
			case "!array_contain":
				$values = array_map('trim', explode(',', $value));
				$rs = true;
				foreach ($values as $vl) {
					if (str_contains($value_id, $vl)) {
						$rs = false;
					}
				}
				break;
			default:
				break;
		}
		return $rs;
	}
}
$yeepdf_woocommerce_settings_main = new Yeepdf_Add_Attachments_Woocommerce;
