<?php
/**
 * Thin wrapper around the WooCommerce logger (WooCommerce > Status > Logs, source "salengo").
 */

defined( 'ABSPATH' ) || exit;

class SalenGo_WC_Logger {

	const SOURCE = 'salengo';

	public static function info( $message, array $context = array() ) {
		self::log( 'info', $message, $context );
	}

	public static function error( $message, array $context = array() ) {
		self::log( 'error', $message, $context );
	}

	public static function debug( $message, array $context = array() ) {
		if ( 'yes' === get_option( 'salengo_wc_debug', 'no' ) ) {
			self::log( 'debug', $message, $context );
		}
	}

	private static function log( $level, $message, array $context ) {
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		$context['source'] = self::SOURCE;
		wc_get_logger()->log( $level, $message, $context );
	}
}
