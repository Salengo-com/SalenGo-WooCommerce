<?php
/**
 * Background jobs, run by WooCommerce's Action Scheduler (group "salengo"):
 * - salengo_wc_push : one WooCommerce object to SalenGo, queued from save hooks.
 * - salengo_wc_pull : recurring pull of one batch per entity from SalenGo.
 */

defined( 'ABSPATH' ) || exit;

class SalenGo_WC_Scheduler {

	const GROUP = 'salengo';
	const PUSH  = 'salengo_wc_push';
	const PULL  = 'salengo_wc_pull';

	public static function init() {
		add_action( self::PUSH, array( __CLASS__, 'run_push' ), 10, 2 );
		add_action( self::PULL, array( __CLASS__, 'run_pull' ) );
		add_action( 'init', array( __CLASS__, 'ensure_scheduled' ) );
	}

	/** Queues a push, once per object while a push for it is pending. */
	public static function queue_push( $entity, $id ) {
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}
		$args = array( $entity, (int) $id );
		if ( as_has_scheduled_action( self::PUSH, $args, self::GROUP ) ) {
			return;
		}
		as_enqueue_async_action( self::PUSH, $args, self::GROUP );
	}

	public static function run_push( $entity, $id ) {
		$plugin = SalenGo_WC_Plugin::instance();
		if ( ! $plugin->api()->is_configured() ) {
			return;
		}
		try {
			switch ( $entity ) {
				case 'product':
					$plugin->products()->push( $id );
					break;
				case 'product_delete':
					$plugin->products()->push_delete( $id );
					break;
				case 'customer':
					$plugin->customers()->push( $id );
					break;
				case 'order':
					$plugin->orders()->push( $id );
					break;
			}
		} catch ( Exception $e ) {
			SalenGo_WC_Logger::error( "Push {$entity} {$id} failed: " . $e->getMessage() );
			throw $e; // Marks the action as failed in Action Scheduler.
		}
	}

	public static function run_pull() {
		$plugin = SalenGo_WC_Plugin::instance();
		if ( ! $plugin->api()->is_configured() ) {
			return;
		}

		$jobs = array(
			'customers' => array( $plugin->customers(), 'pull' ),
			'products'  => array( $plugin->products(), 'pull' ),
			'orders'    => array( $plugin->orders(), 'pull' ),
		);
		foreach ( $jobs as $entity => $callback ) {
			if ( ! SalenGo_WC_Settings::pull_enabled( $entity ) ) {
				continue;
			}
			try {
				call_user_func( $callback );
			} catch ( Exception $e ) {
				SalenGo_WC_Logger::error( "Pull {$entity} failed: " . $e->getMessage() );
			}
		}
		update_option( 'salengo_wc_last_pull', time(), false );
	}

	public static function interval() {
		return max( 5, (int) get_option( 'salengo_wc_pull_interval', 15 ) ) * MINUTE_IN_SECONDS;
	}

	public static function ensure_scheduled() {
		if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::PULL, array(), self::GROUP ) ) {
			as_schedule_recurring_action( time() + MINUTE_IN_SECONDS, self::interval(), self::PULL, array(), self::GROUP );
		}
	}

	public static function reschedule() {
		self::unschedule();
		self::ensure_scheduled();
	}

	public static function unschedule() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::PULL, array(), self::GROUP );
		}
	}

	/** "Run full sync now": push every product and customer, then pull. */
	public static function queue_full_sync() {
		if ( SalenGo_WC_Settings::push_enabled( 'products' ) ) {
			foreach ( wc_get_products( array( 'limit' => -1, 'return' => 'ids', 'type' => array( 'simple', 'variable', 'external' ) ) ) as $id ) {
				self::queue_push( 'product', $id );
			}
		}
		if ( SalenGo_WC_Settings::push_enabled( 'customers' ) ) {
			foreach ( get_users( array( 'role' => 'customer', 'fields' => 'ID' ) ) as $id ) {
				self::queue_push( 'customer', $id );
			}
		}
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::PULL, array(), self::GROUP );
		}
	}
}
