<?php
/**
 * Link table between WooCommerce objects and SalenGo records.
 *
 * One row per (entity, wc_id). "hash" is a fingerprint of the data last written by the sync,
 * used to skip unchanged records and to avoid echoing a change back to where it came from.
 */

defined( 'ABSPATH' ) || exit;

class SalenGo_WC_Map {

	const PRODUCT  = 'product';
	const CUSTOMER = 'customer';
	const ORDER    = 'order';

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'salengo_map';
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$collate = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				entity varchar(20) NOT NULL,
				wc_id bigint(20) unsigned NOT NULL,
				salengo_id char(36) NOT NULL,
				hash char(32) NOT NULL DEFAULT '',
				synced_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY entity_wc (entity, wc_id),
				KEY entity_salengo (entity, salengo_id)
			) {$collate};"
		);
	}

	public static function get_salengo_id( $entity, $wc_id ) {
		$row = self::get_by_wc( $entity, $wc_id );
		return $row ? $row->salengo_id : null;
	}

	public static function get_wc_id( $entity, $salengo_id ) {
		$row = self::get_by_salengo( $entity, $salengo_id );
		return $row ? (int) $row->wc_id : null;
	}

	public static function get_by_wc( $entity, $wc_id ) {
		global $wpdb;
		return $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE entity = %s AND wc_id = %d', $entity, $wc_id ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		);
	}

	public static function get_by_salengo( $entity, $salengo_id ) {
		global $wpdb;
		return $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE entity = %s AND salengo_id = %s', $entity, strtolower( $salengo_id ) ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		);
	}

	public static function link( $entity, $wc_id, $salengo_id, $hash = '' ) {
		global $wpdb;
		$wpdb->replace(
			self::table(),
			array(
				'entity'     => $entity,
				'wc_id'      => (int) $wc_id,
				'salengo_id' => strtolower( (string) $salengo_id ),
				'hash'       => (string) $hash,
				'synced_at'  => current_time( 'mysql', true ),
			),
			array( '%s', '%d', '%s', '%s', '%s' )
		);
	}

	public static function unlink( $entity, $wc_id ) {
		global $wpdb;
		$wpdb->delete(
			self::table(),
			array(
				'entity' => $entity,
				'wc_id'  => (int) $wc_id,
			),
			array( '%s', '%d' )
		);
	}

	/** Stable fingerprint of the synced fields. */
	public static function hash( array $data ) {
		ksort( $data );
		return md5( wp_json_encode( $data ) );
	}
}
