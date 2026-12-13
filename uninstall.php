<?php
/**
 * Removes the plugin's options and link table. SalenGo and WooCommerce data are left untouched.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}salengo_map" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

foreach (
	array(
		'salengo_wc_api_url',
		'salengo_wc_api_key',
		'salengo_wc_direction_products',
		'salengo_wc_direction_customers',
		'salengo_wc_direction_orders',
		'salengo_wc_sync_stock',
		'salengo_wc_order_document_type',
		'salengo_wc_order_statuses',
		'salengo_wc_record_payments',
		'salengo_wc_pull_interval',
		'salengo_wc_debug',
		'salengo_wc_db_version',
		'salengo_wc_activated_at',
		'salengo_wc_last_pull',
		'salengo_wc_products_cursor',
		'salengo_wc_customers_cursor',
		'salengo_wc_orders_cursor',
		'salengo_wc_products_since',
		'salengo_wc_customers_since',
		'salengo_wc_orders_since',
	) as $option
) {
	delete_option( $option );
}

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( '', array(), 'salengo' );
}
