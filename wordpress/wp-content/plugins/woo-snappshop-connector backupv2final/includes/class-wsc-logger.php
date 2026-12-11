<?php
/**
 * فایل: class-wsc-logger.php
 * مسیر: woo-snappshop-connector/includes/class-wsc-logger.php
 * 
 * کلاس ساده برای لاگ‌گیری یکسان در سراسر افزونه
 * 
 * @package WooCommerce SnappShop Connector
 * @since 2.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WSC_Logger {

    /**
     * ثبت پیام در error_log با سطح مشخص
     *
     * @param string $message
     * @param string $level (info, warning, error)
     */
    public static function log( $message, $level = 'info' ) {
        $prefix = 'WSC [' . strtoupper( $level ) . ']';
        error_log( $prefix . ' ' . $message );
    }

    public static function error( $message ) {
        self::log( $message, 'error' );
    }

    public static function warning( $message ) {
        self::log( $message, 'warning' );
    }

    public static function info( $message ) {
        self::log( $message, 'info' );
    }
}