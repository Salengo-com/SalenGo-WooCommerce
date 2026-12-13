<?php
/**
 * Bootstraps the plugin and wires WooCommerce hooks to background pushes.
 */

defined( 'ABSPATH' ) || exit;

class SalenGo_WC_Plugin {

	/**
	 * True while the plugin writes data that came from SalenGo, so the save hooks
	 * do not send the same change straight back.
	 *
	 * @var bool
	 */
	public static $applying_remote = false;

	/** @var SalenGo_WC_Plugin|null */
	private static $instance = null;

	/** @var SalenGo_WC_API */
	private $api;

	/** @var SalenGo_WC_Sync_Products */
	private $products;

	/** @var SalenGo_WC_Sync_Customers */
	private $customers;

	/** @var SalenGo_WC_Sync_Orders */
	private $orders;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( $this, 'missing_woocommerce' ) );
			return;
		}

		load_plugin_textdomain( 'salengo-woocommerce', false, dirname( plugin_basename( SALENGO_WC_FILE ) ) . '/languages' );

		$this->api       = new SalenGo_WC_API();
		$this->products  = new SalenGo_WC_Sync_Products( $this->api );
		$this->customers = new SalenGo_WC_Sync_Customers( $this->api );
		$this->orders    = new SalenGo_WC_Sync_Orders( $this->api, $this->customers, $this->products );

		if ( get_option( 'salengo_wc_db_version' ) !== SALENGO_WC_VERSION ) {
			SalenGo_WC_Map::install();
			update_option( 'salengo_wc_db_version', SALENGO_WC_VERSION );
		}

		SalenGo_WC_Settings::init();
		SalenGo_WC_Scheduler::init();
		$this->hooks();

		add_filter( 'plugin_action_links_' . plugin_basename( SALENGO_WC_FILE ), array( $this, 'action_links' ) );
	}

	public function api() {
		return $this->api;
	}

	public function products() {
		return $this->products;
	}

	public function customers() {
		return $this->customers;
	}

	public function orders() {
		return $this->orders;
	}

	private function hooks() {
		// Products and variations.
		foreach ( array( 'woocommerce_new_product', 'woocommerce_update_product', 'woocommerce_new_product_variation', 'woocommerce_update_product_variation' ) as $hook ) {
			add_action( $hook, array( $this, 'on_product_saved' ), 20, 1 );
		}
		add_action( 'woocommerce_product_set_stock', array( $this, 'on_stock_changed' ) );
		add_action( 'woocommerce_variation_set_stock', array( $this, 'on_stock_changed' ) );
		add_action( 'wp_trash_post', array( $this, 'on_product_deleted' ) );
		add_action( 'before_delete_post', array( $this, 'on_product_deleted' ) );

		// Customers.
		add_action( 'woocommerce_created_customer', array( $this, 'on_customer_saved' ) );
		add_action( 'woocommerce_update_customer', array( $this, 'on_customer_saved' ) );

		// Orders.
		add_action( 'woocommerce_order_status_changed', array( $this, 'on_order_changed' ), 20, 1 );
		add_action( 'woocommerce_payment_complete', array( $this, 'on_order_changed' ), 20, 1 );
	}

	public function on_product_saved( $product_id ) {
		if ( self::$applying_remote || ! SalenGo_WC_Settings::push_enabled( 'products' ) ) {
			return;
		}
		SalenGo_WC_Scheduler::queue_push( 'product', $product_id );
	}

	public function on_stock_changed( $product ) {
		if ( self::$applying_remote || 'yes' !== get_option( 'salengo_wc_sync_stock', 'yes' ) || ! SalenGo_WC_Settings::push_enabled( 'products' ) ) {
			return;
		}
		SalenGo_WC_Scheduler::queue_push( 'product', $product->get_id() );
	}

	public function on_product_deleted( $post_id ) {
		if ( self::$applying_remote || ! SalenGo_WC_Settings::push_enabled( 'products' ) ) {
			return;
		}
		if ( ! in_array( get_post_type( $post_id ), array( 'product', 'product_variation' ), true ) ) {
			return;
		}
		if ( SalenGo_WC_Map::get_salengo_id( SalenGo_WC_Map::PRODUCT, $post_id ) ) {
			// Runs now: the product is gone by the time a background job would run.
			try {
				$this->products->push_delete( $post_id );
			} catch ( Exception $e ) {
				SalenGo_WC_Logger::error( "Deactivating SalenGo product for {$post_id} failed: " . $e->getMessage() );
			}
		}
	}

	public function on_customer_saved( $customer_id ) {
		if ( self::$applying_remote || ! SalenGo_WC_Settings::push_enabled( 'customers' ) ) {
			return;
		}
		SalenGo_WC_Scheduler::queue_push( 'customer', $customer_id );
	}

	public function on_order_changed( $order_id ) {
		if ( self::$applying_remote || ! SalenGo_WC_Settings::push_enabled( 'orders' ) ) {
			return;
		}
		SalenGo_WC_Scheduler::queue_push( 'order', $order_id );
	}

	public function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=' . SalenGo_WC_Settings::TAB ) ) . '">' . esc_html__( 'Settings', 'salengo-woocommerce' ) . '</a>' );
		return $links;
	}

	public function missing_woocommerce() {
		echo '<div class="notice notice-error"><p>' . esc_html__( 'SalenGo for WooCommerce needs WooCommerce to be installed and active.', 'salengo-woocommerce' ) . '</p></div>';
	}

	public static function activate() {
		SalenGo_WC_Map::install();
		update_option( 'salengo_wc_db_version', SALENGO_WC_VERSION );
		add_option( 'salengo_wc_activated_at', time() );
	}

	public static function deactivate() {
		SalenGo_WC_Scheduler::unschedule();
	}
}
