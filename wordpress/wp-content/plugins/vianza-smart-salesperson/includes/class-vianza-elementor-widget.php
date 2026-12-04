<?php
/**
 * Dedicated Elementor Widget for Vianza Smart Salesperson.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( '\Elementor\Widget_Base' ) ) {
	return;
}

class Vianza_Elementor_Widget extends \Elementor\Widget_Base {

	public function get_name() {
		return 'vianza_smart_studio';
	}

	public function get_title() {
		return 'فروشنده هوشمند ویانزا';
	}

	public function get_icon() {
		return 'eicon-store';
	}

	public function get_categories() {
		return array( 'vianza-studio', 'general' );
	}

	public function get_keywords() {
		return array( 'vianza', 'ویانزا', 'فروشنده', 'هوشمند', 'کیوسک' );
	}

	protected function register_controls() {
		$this->start_controls_section(
			'vianza_info_section',
			array(
				'label' => 'تنظیمات استودیو',
				'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
			)
		);

		$this->add_control(
			'vianza_note',
			array(
				'type'            => \Elementor\Controls_Manager::RAW_HTML,
				'raw'             => 'این ویجت تجربه ۴ گامه فروشنده هوشمند ویانزا را با اتصال زنده به ووکامرس نمایش می‌دهد. تنظیمات مناسبت و کاراکترها از منوی «فروشنده ویانزا» در پیشخوان وردپرس انجام می‌شود.',
				'content_classes' => 'elementor-descriptor',
			)
		);

		$this->end_controls_section();
	}

	protected function render() {
		echo do_shortcode( '[vianza_studio]' );
	}
}
