<?php
/**
 * Settings tab: WooCommerce > Settings > SalenGo.
 */

defined( 'ABSPATH' ) || exit;

class SalenGo_WC_Settings {

	const TAB = 'salengo';

	public static function init() {
		add_filter( 'woocommerce_settings_tabs_array', array( __CLASS__, 'add_tab' ), 50 );
		add_action( 'woocommerce_settings_tabs_' . self::TAB, array( __CLASS__, 'output' ) );
		add_action( 'woocommerce_update_options_' . self::TAB, array( __CLASS__, 'save' ) );
		add_action( 'admin_post_salengo_wc_test', array( __CLASS__, 'handle_test' ) );
		add_action( 'admin_post_salengo_wc_sync_now', array( __CLASS__, 'handle_sync_now' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
	}

	public static function add_tab( $tabs ) {
		$tabs[ self::TAB ] = __( 'SalenGo', 'salengo-woocommerce' );
		return $tabs;
	}

	public static function fields() {
		return array(
			array(
				'title' => __( 'SalenGo connection', 'salengo-woocommerce' ),
				'type'  => 'title',
				'desc'  => __( 'Create an API key in SalenGo under Settings > API keys, then paste it here.', 'salengo-woocommerce' ),
				'id'    => 'salengo_wc_connection',
			),
			array(
				'title'   => __( 'API URL', 'salengo-woocommerce' ),
				'id'      => 'salengo_wc_api_url',
				'type'    => 'url',
				'default' => SalenGo_WC_API::DEFAULT_URL,
			),
			array(
				'title' => __( 'API key', 'salengo-woocommerce' ),
				'id'    => 'salengo_wc_api_key',
				'type'  => 'password',
			),
			array(
				'type' => 'sectionend',
				'id'   => 'salengo_wc_connection',
			),

			array(
				'title' => __( 'What to sync', 'salengo-woocommerce' ),
				'type'  => 'title',
				'id'    => 'salengo_wc_sync',
			),
			self::direction_field( 'products', __( 'Products', 'salengo-woocommerce' ) ),
			self::direction_field( 'customers', __( 'Customers', 'salengo-woocommerce' ) ),
			self::direction_field( 'orders', __( 'Orders', 'salengo-woocommerce' ) ),
			array(
				'title'   => __( 'Sync stock', 'salengo-woocommerce' ),
				'id'      => 'salengo_wc_sync_stock',
				'type'    => 'checkbox',
				'default' => 'yes',
				'desc'    => __( 'Needs the SalenGo stock API; skipped automatically while it is not available.', 'salengo-woocommerce' ),
			),
			array(
				'title'   => __( 'WooCommerce orders become', 'salengo-woocommerce' ),
				'id'      => 'salengo_wc_order_document_type',
				'type'    => 'select',
				'default' => 'INVOICE',
				'options' => array(
					'INVOICE'       => __( 'Invoice', 'salengo-woocommerce' ),
					'ESTIMATE'      => __( 'Estimate', 'salengo-woocommerce' ),
					'DELIVERYORDER' => __( 'Delivery order', 'salengo-woocommerce' ),
				),
			),
			array(
				'title'   => __( 'Send orders when status is', 'salengo-woocommerce' ),
				'id'      => 'salengo_wc_order_statuses',
				'type'    => 'multiselect',
				'class'   => 'wc-enhanced-select',
				'default' => array( 'processing', 'completed' ),
				'options' => function_exists( 'wc_get_order_statuses' ) ? self::order_status_options() : array(),
			),
			array(
				'title'   => __( 'Record payments', 'salengo-woocommerce' ),
				'id'      => 'salengo_wc_record_payments',
				'type'    => 'checkbox',
				'default' => 'yes',
				'desc'    => __( 'Add a payment to the SalenGo invoice when the WooCommerce order is paid.', 'salengo-woocommerce' ),
			),
			array(
				'title'             => __( 'Pull from SalenGo every (minutes)', 'salengo-woocommerce' ),
				'id'                => 'salengo_wc_pull_interval',
				'type'              => 'number',
				'default'           => 15,
				'custom_attributes' => array( 'min' => 5 ),
			),
			array(
				'title'   => __( 'Debug log', 'salengo-woocommerce' ),
				'id'      => 'salengo_wc_debug',
				'type'    => 'checkbox',
				'default' => 'no',
				'desc'    => __( 'Log every API call under WooCommerce > Status > Logs (source "salengo").', 'salengo-woocommerce' ),
			),
			array(
				'type' => 'sectionend',
				'id'   => 'salengo_wc_sync',
			),
		);
	}

	private static function direction_field( $key, $label ) {
		return array(
			'title'   => $label,
			'id'      => 'salengo_wc_direction_' . $key,
			'type'    => 'select',
			'default' => 'both',
			'options' => array(
				'both'       => __( 'Both ways', 'salengo-woocommerce' ),
				'to_salengo' => __( 'WooCommerce to SalenGo only', 'salengo-woocommerce' ),
				'to_woo'     => __( 'SalenGo to WooCommerce only', 'salengo-woocommerce' ),
				'off'        => __( 'Off', 'salengo-woocommerce' ),
			),
		);
	}

	private static function order_status_options() {
		$options = array();
		foreach ( wc_get_order_statuses() as $key => $label ) {
			$options[ substr( $key, 3 ) ] = $label;
		}
		return $options;
	}

	/** True when the entity is pushed to SalenGo. */
	public static function push_enabled( $entity ) {
		return in_array( get_option( 'salengo_wc_direction_' . $entity, 'both' ), array( 'both', 'to_salengo' ), true );
	}

	/** True when the entity is pulled from SalenGo. */
	public static function pull_enabled( $entity ) {
		return in_array( get_option( 'salengo_wc_direction_' . $entity, 'both' ), array( 'both', 'to_woo' ), true );
	}

	public static function output() {
		woocommerce_admin_fields( self::fields() );

		$test_url = wp_nonce_url( admin_url( 'admin-post.php?action=salengo_wc_test' ), 'salengo_wc_test' );
		$sync_url = wp_nonce_url( admin_url( 'admin-post.php?action=salengo_wc_sync_now' ), 'salengo_wc_sync_now' );
		$last     = get_option( 'salengo_wc_last_pull' );

		echo '<p>';
		echo '<a class="button" href="' . esc_url( $test_url ) . '">' . esc_html__( 'Test connection', 'salengo-woocommerce' ) . '</a> ';
		echo '<a class="button" href="' . esc_url( $sync_url ) . '">' . esc_html__( 'Run full sync now', 'salengo-woocommerce' ) . '</a>';
		echo '</p>';
		if ( $last ) {
			/* translators: %s: date and time */
			echo '<p>' . esc_html( sprintf( __( 'Last pull from SalenGo: %s', 'salengo-woocommerce' ), wp_date( 'Y-m-d H:i', (int) $last ) ) ) . '</p>';
		}
	}

	public static function save() {
		woocommerce_update_options( self::fields() );
		SalenGo_WC_Scheduler::reschedule();
	}

	public static function handle_test() {
		check_admin_referer( 'salengo_wc_test' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'salengo-woocommerce' ) );
		}
		try {
			( new SalenGo_WC_API() )->ping();
			set_transient( 'salengo_wc_notice', array( 'success', __( 'Connected to SalenGo.', 'salengo-woocommerce' ) ), 60 );
		} catch ( Exception $e ) {
			set_transient( 'salengo_wc_notice', array( 'error', $e->getMessage() ), 60 );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=wc-settings&tab=' . self::TAB ) );
		exit;
	}

	public static function handle_sync_now() {
		check_admin_referer( 'salengo_wc_sync_now' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'salengo-woocommerce' ) );
		}
		SalenGo_WC_Scheduler::queue_full_sync();
		set_transient( 'salengo_wc_notice', array( 'success', __( 'Full sync queued. It runs in the background (WooCommerce > Status > Scheduled Actions).', 'salengo-woocommerce' ) ), 60 );
		wp_safe_redirect( admin_url( 'admin.php?page=wc-settings&tab=' . self::TAB ) );
		exit;
	}

	public static function notices() {
		$notice = get_transient( 'salengo_wc_notice' );
		if ( ! $notice ) {
			return;
		}
		delete_transient( 'salengo_wc_notice' );
		printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $notice[0] ), esc_html( $notice[1] ) );
	}
}
