<?php
/**
 * Walks a SalenGo change list ({ total, page, pagesize, items: [ { id, updated_at|created_at } ] })
 * and remembers the newest date seen, so the next run asks only for what changed after it.
 */

defined( 'ABSPATH' ) || exit;

class SalenGo_WC_Pull {

	/** Pages read per run, so one run stays short. */
	const MAX_PAGES = 5;

	/**
	 * @param callable $fetch    function( int $page ): array|null|false — one page of the change list.
	 * @param callable $handle   function( string $id ) — pulls one record.
	 * @param string   $option   Option that stores the "since" timestamp.
	 * @param string   $date_key Item field holding the change date.
	 * @return bool|null True when the list was read to the end, false when more is left for the
	 *                   next run, null when SalenGo has no change-list endpoint (use the fallback).
	 */
	public static function changes( callable $fetch, callable $handle, $option, $date_key = 'updated_at' ) {
		$newest = (int) get_option( $option, 0 );

		for ( $page = 1; $page <= self::MAX_PAGES; $page++ ) {
			$result = call_user_func( $fetch, $page );
			if ( null === $result && 1 === $page ) {
				return null;
			}
			$items = is_array( $result ) && isset( $result['items'] ) ? (array) $result['items'] : array();

			foreach ( $items as $item ) {
				if ( empty( $item['id'] ) ) {
					continue;
				}
				call_user_func( $handle, (string) $item['id'] );
				if ( ! empty( $item[ $date_key ] ) ) {
					// SalenGo dates are UTC without a zone suffix.
					$ts     = strtotime( rtrim( $item[ $date_key ], 'Z' ) . 'Z' );
					$newest = max( $newest, (int) $ts );
				}
			}

			$pagesize = isset( $result['pagesize'] ) ? (int) $result['pagesize'] : count( $items );
			if ( count( $items ) < max( 1, $pagesize ) ) {
				update_option( $option, $newest, false );
				return true;
			}
		}

		// More pages left: the list is ordered oldest first, so the next run starts at the newest date seen.
		update_option( $option, $newest, false );
		return false;
	}
}
