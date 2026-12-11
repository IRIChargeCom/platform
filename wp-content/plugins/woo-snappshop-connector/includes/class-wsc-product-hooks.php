<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WSC_Product_Hooks {

    /**
     * @var WSC_Queue_Manager
     */
    private $queue_manager;

    /**
     * In-memory lock for current request
     */
    private static $in_memory_locks = array();

    public function __construct( WSC_Queue_Manager $queue_manager ) {
        $this->queue_manager = $queue_manager;

        add_action( 'woocommerce_reduce_stock', array( $this, 'handle_stock_reduction' ), 10, 1 );
        add_action( 'woocommerce_product_set_stock', array( $this, 'handle_stock_change' ), 10, 1 );
        add_action( 'woocommerce_variation_set_stock', array( $this, 'handle_stock_change' ), 10, 1 );
        add_action( 'woocommerce_update_product_variation', array( $this, 'handle_variation_update' ), 10, 1 );
        add_action( 'woocommerce_update_product', array( $this, 'handle_simple_product_update' ), 10, 1 );
    }

    /**
     * بررسی قفل
     */
    private function is_locked( $product_id ) {
        return isset( self::$in_memory_locks[ $product_id ] ) && self::$in_memory_locks[ $product_id ] === true;
    }

    /**
     * ایجاد قفل
     */
    private function lock( $product_id ) {
        self::$in_memory_locks[ $product_id ] = true;
    }

    /**
     * پاک کردن قفل
     */
    public function unlock( $product_id ) {
        if ( isset( self::$in_memory_locks[ $product_id ] ) ) {
            unset( self::$in_memory_locks[ $product_id ] );
        }
    }

    /**
     * زمان‌بندی sync با جلوگیری از loop
     *
     * @param int    $product_id
     * @param string $priority
     * @param string $mode 'full'|'stock_only'
     */
    private function schedule_sync( $product_id, $priority = 'batch', $mode = 'full' ) {
        // جلوگیری از حلقه در صورت اجرای sync خود افزونه
        if ( defined( 'DOING_WSC_SYNC' ) && DOING_WSC_SYNC ) {
            return;
        }

        if ( ! $product_id ) {
            return;
        }

        if ( function_exists( 'set_transient' ) ) {
            $existing_mode = get_transient( 'wsc_sync_mode_' . $product_id );
            // حالت full بر stock_only اولویت دارد تا تغییر هم‌زمان قیمت از دست نرود
            $next_mode = ( $existing_mode === 'full' || $mode === 'full' ) ? 'full' : 'stock_only';
            set_transient( 'wsc_sync_mode_' . $product_id, $next_mode, 600 );
        }
        
        // جلوگیری از ثبت چندباره در یک ریکوئست
        if ( $this->is_locked( $product_id ) ) {
            return;
        }

        $this->lock( $product_id );

        $this->queue_manager->schedule_product_sync(
            $product_id,
            $priority
        );
    }

    /**
     * کاهش موجودی هنگام ثبت سفارش
     */
    public function handle_stock_reduction( $order_item ) {
        if ( class_exists( 'WSC_Settings' ) && WSC_Settings::is_central_oms_enabled() ) {
            // In SSOT mode, central_api owns stock pushes via oms_integration_outbox.
            return;
        }
        if ( ! $order_item ) {
            return;
        }

        $product = $order_item->get_product();
        if ( ! $product ) {
            return;
        }

        $this->schedule_sync(
            $product->get_id(),
            'realtime',
            'stock_only'
        );
    }

    /**
     * تغییر موجودی محصول یا variation
     */
    public function handle_stock_change( $product ) {
        if ( class_exists( 'WSC_Settings' ) && WSC_Settings::is_central_oms_enabled() ) {
            // In SSOT mode, central_api owns stock pushes via oms_integration_outbox.
            return;
        }
        if ( ! $product ) {
            return;
        }

        // اگر موجودی کالا صفر یا کمتر شده، با اولویت آنی ارسال کن تا از بیش‌فروشی جلوگیری شود
        $priority = 'batch';
        if ( is_a( $product, 'WC_Product' ) && $product->managing_stock() && $product->get_stock_quantity() !== null && $product->get_stock_quantity() <= 0 ) {
            $priority = 'realtime';
        }

        $this->schedule_sync(
            $product->get_id(),
            $priority,
            'stock_only'
        );
    }

    /**
     * آپدیت variation
     */
    public function handle_variation_update( $variation_id ) {
        if ( ! $variation_id ) {
            return;
        }

        $variation = wc_get_product( $variation_id );
        $priority = 'batch';
        if ( $variation && $variation->managing_stock() && $variation->get_stock_quantity() !== null && $variation->get_stock_quantity() <= 0 ) {
            $priority = 'realtime';
        }

        $this->schedule_sync(
            $variation_id,
            $priority
        );
    }

    /**
     * آپدیت محصول ساده
     */
    public function handle_simple_product_update( $product_id ) {
        if ( ! $product_id ) {
            return;
        }

        $product = wc_get_product( $product_id );

        // variable را اینجا sync نکن (variation ها جداگانه مدیریت می‌شوند)
        if ( ! $product || $product->is_type( 'variable' ) ) {
            return;
        }

        $priority = 'batch';
        if ( $product->managing_stock() && $product->get_stock_quantity() !== null && $product->get_stock_quantity() <= 0 ) {
            $priority = 'realtime';
        }

        $this->schedule_sync(
            $product_id,
            $priority
        );
    }
}
