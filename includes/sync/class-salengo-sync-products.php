<?php
/**
 * Products: WooCommerce product <-> SalenGo catalog item (m_catalog.item).
 *
 * Matching key: SKU <-> information.Reference.
 * Simple products and each variation of a variable product sync as their own SalenGo item.
 */

defined( 'ABSPATH' ) || exit;

class SalenGo_WC_Sync_Products {

	/** Products fetched from SalenGo per pull run. */
	const PULL_BATCH = 100;

	/** @var SalenGo_WC_API */
	private $api;

	public function __construct( SalenGo_WC_API $api ) {
		$this->api = $api;
	}

	/* ------------------------------------------------------------------ */
	/* WooCommerce -> SalenGo                                              */
	/* ------------------------------------------------------------------ */

	public function push( $product_id ) {
		$product = wc_get_product( $product_id );
		if ( ! $product || $product->is_type( 'variable' ) || $product->is_type( 'grouped' ) ) {
			if ( $product && $product->is_type( 'variable' ) ) {
				foreach ( $product->get_children() as $child_id ) {
					$this->push( $child_id );
				}
			}
			return;
		}

		$fields = $this->fields_from_wc( $product );
		$hash   = SalenGo_WC_Map::hash( $fields );
		$map    = SalenGo_WC_Map::get_by_wc( SalenGo_WC_Map::PRODUCT, $product->get_id() );

		if ( $map && $map->hash === $hash ) {
			return; // Nothing changed since the last sync.
		}

		$salengo_id = $map ? $map->salengo_id : null;
		$existing   = null;

		if ( $salengo_id ) {
			$existing = $this->api->get_product( $salengo_id );
		} elseif ( $fields['sku'] ) {
			$existing   = $this->api->find_product_by_reference( $fields['sku'] );
			$salengo_id = isset( $existing['item_id'] ) ? $existing['item_id'] : null;
		}

		$item       = $this->merge_into_item( is_array( $existing ) ? $existing : array(), $fields );
		$salengo_id = $this->api->save_product( $item );

		if ( ! $salengo_id ) {
			throw new SalenGo_WC_API_Exception( 'SalenGo did not return a product id for WooCommerce product ' . $product->get_id() );
		}

		if ( null !== $fields['stock'] && 'yes' === get_option( 'salengo_wc_sync_stock', 'yes' ) ) {
			$this->api->set_stock_level( $salengo_id, $fields['stock'], 'WooCommerce stock update' );
		}

		SalenGo_WC_Map::link( SalenGo_WC_Map::PRODUCT, $product->get_id(), $salengo_id, $hash );
		SalenGo_WC_Logger::info( "Product {$product->get_id()} pushed to SalenGo {$salengo_id}" );
	}

	public function push_delete( $product_id ) {
		$salengo_id = SalenGo_WC_Map::get_salengo_id( SalenGo_WC_Map::PRODUCT, $product_id );
		if ( ! $salengo_id ) {
			return;
		}
		// Deactivate rather than delete: SalenGo documents may still reference the item.
		$item              = $this->api->get_product( $salengo_id );
		$item['is_active'] = false;
		$this->api->save_product( $item );
		SalenGo_WC_Map::unlink( SalenGo_WC_Map::PRODUCT, $product_id );
	}

	/** The WooCommerce fields we sync, in a neutral shape (also used for the hash). */
	private function fields_from_wc( WC_Product $product ) {
		$tax_rate = self::tax_rate( $product->get_tax_class() );
		$price    = (float) $product->get_regular_price();
		if ( wc_prices_include_tax() && $tax_rate > 0 ) {
			$price = $price / ( 1 + $tax_rate / 100 );
		}

		$name = $product->get_name();
		$desc = $product->get_short_description() ? $product->get_short_description() : $product->get_description();

		return array(
			'sku'         => (string) $product->get_sku(),
			'name'        => $name,
			'description' => wp_strip_all_tags( (string) $desc ),
			'price'       => round( $price, 4 ),
			'tax_rate'    => $tax_rate,
			'active'      => 'publish' === get_post_status( $product->get_parent_id() ? $product->get_parent_id() : $product->get_id() ),
			'service'     => $product->is_virtual(),
			'weight'      => (float) $product->get_weight(),
			'length'      => (float) $product->get_length(),
			'width'       => (float) $product->get_width(),
			'height'      => (float) $product->get_height(),
			'stock'       => $product->managing_stock() ? (float) $product->get_stock_quantity() : null,
		);
	}

	/** Writes our fields into a SalenGo item, keeping every other SalenGo field as it is. */
	private function merge_into_item( array $item, array $f ) {
		$item['is_active'] = $f['active'];

		$info                = isset( $item['information'] ) && is_array( $item['information'] ) ? $item['information'] : array();
		$info['Type']        = $f['service'] ? 'SERVICE' : ( isset( $info['Type'] ) ? $info['Type'] : 'PRODUCT' );
		$info['Reference']   = $f['sku'] ? $f['sku'] : ( isset( $info['Reference'] ) ? $info['Reference'] : null );
		$info['Name']        = $f['name'];
		$info['description'] = $f['description'];
		$item['information'] = $info;

		$price             = isset( $item['Price'] ) && is_array( $item['Price'] ) ? $item['Price'] : array();
		$price['price']    = $f['price'];
		$price['taxrate1'] = $f['tax_rate'];
		$item['Price']     = $price;

		$delivery                       = isset( $item['delivery'] ) && is_array( $item['delivery'] ) ? $item['delivery'] : array();
		$packaging                      = isset( $delivery['packaging'] ) && is_array( $delivery['packaging'] ) ? $delivery['packaging'] : array();
		$packaging['weight']            = $f['weight'];
		$packaging['depth']             = $f['length'];
		$packaging['width']             = $f['width'];
		$packaging['height']            = $f['height'];
		$delivery['packaging']          = $packaging;
		$item['delivery']               = $delivery;

		return $item;
	}

	/* ------------------------------------------------------------------ */
	/* SalenGo -> WooCommerce                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * Pulls SalenGo products changed since the last run (change-list endpoint), or walks the
	 * whole catalog one batch per run on SalenGo servers without it.
	 */
	public function pull() {
		$since = (int) get_option( 'salengo_wc_products_since', 0 );
		$api   = $this->api;
		$done  = SalenGo_WC_Pull::changes(
			function ( $page ) use ( $api, $since ) {
				return $api->product_changes( $since, $page, self::PULL_BATCH );
			},
			array( $this, 'pull_id' ),
			'salengo_wc_products_since'
		);
		if ( null !== $done ) {
			return $done;
		}

		$page   = max( 1, (int) get_option( 'salengo_wc_products_cursor', 1 ) );
		$result = $this->api->search_products( '', $page, self::PULL_BATCH );
		$rows   = SalenGo_WC_API::items( $result );

		foreach ( $rows as $row ) {
			$id = SalenGo_WC_API::row_id( $row );
			if ( $id ) {
				$this->pull_id( $id );
			}
		}

		$next = count( $rows ) < self::PULL_BATCH ? 1 : $page + 1;
		update_option( 'salengo_wc_products_cursor', $next, false );
		return 1 === $next; // True when the whole catalog has been walked.
	}

	public function pull_id( $id ) {
		try {
			$this->pull_one( $this->api->get_product( $id ) );
		} catch ( Exception $e ) {
			SalenGo_WC_Logger::error( "Pull of SalenGo product {$id} failed: " . $e->getMessage() );
		}
	}

	public function pull_one( $item ) {
		if ( ! is_array( $item ) || empty( $item['item_id'] ) || ! empty( $item['is_bundle'] ) ) {
			return;
		}

		$fields = $this->fields_from_item( $item );
		$hash   = SalenGo_WC_Map::hash( $fields );
		$map    = SalenGo_WC_Map::get_by_salengo( SalenGo_WC_Map::PRODUCT, $item['item_id'] );

		if ( $map && $map->hash === $hash ) {
			return;
		}

		$product = null;
		if ( $map ) {
			$product = wc_get_product( $map->wc_id );
		}
		if ( ! $product && $fields['sku'] ) {
			$found   = wc_get_product_id_by_sku( $fields['sku'] );
			$product = $found ? wc_get_product( $found ) : null;
		}
		if ( ! $product ) {
			if ( ! $fields['active'] ) {
				return; // Do not create inactive SalenGo items in the shop.
			}
			$product = new WC_Product_Simple();
		}

		// Last change wins: keep WooCommerce's version if it was edited after SalenGo's.
		if ( $product->get_id() && $map && ! empty( $item['updated_at'] ) ) {
			$wc_modified = $product->get_date_modified() ? $product->get_date_modified()->getTimestamp() : 0;
			if ( $wc_modified > strtotime( $item['updated_at'] ) && $wc_modified > strtotime( $map->synced_at . ' UTC' ) ) {
				return;
			}
		}

		SalenGo_WC_Plugin::$applying_remote = true;
		try {
			$this->apply_to_wc( $product, $fields );
		} finally {
			SalenGo_WC_Plugin::$applying_remote = false;
		}

		// Store the hash of the WooCommerce shape so the save does not bounce back.
		SalenGo_WC_Map::link( SalenGo_WC_Map::PRODUCT, $product->get_id(), $item['item_id'], SalenGo_WC_Map::hash( $this->fields_from_wc( wc_get_product( $product->get_id() ) ) ) );
		SalenGo_WC_Logger::info( "SalenGo product {$item['item_id']} pulled into WooCommerce {$product->get_id()}" );
	}

	private function fields_from_item( array $item ) {
		$info  = isset( $item['information'] ) ? (array) $item['information'] : array();
		$price = isset( $item['Price'] ) ? (array) $item['Price'] : array();
		$pack  = isset( $item['delivery']['packaging'] ) ? (array) $item['delivery']['packaging'] : array();
		$stock = isset( $item['stock'] ) ? (array) $item['stock'] : array();

		return array(
			'sku'         => isset( $info['Reference'] ) ? (string) $info['Reference'] : '',
			'name'        => isset( $info['Name'] ) ? (string) $info['Name'] : '',
			'description' => isset( $info['description'] ) ? (string) $info['description'] : '',
			'price'       => isset( $price['price'] ) ? (float) $price['price'] : 0.0,
			'tax_rate'    => isset( $price['taxrate1'] ) ? (float) $price['taxrate1'] : 0.0,
			'active'      => ! isset( $item['is_active'] ) || (bool) $item['is_active'],
			'service'     => isset( $info['Type'] ) && 'SERVICE' === $info['Type'],
			'weight'      => isset( $pack['weight'] ) ? (float) $pack['weight'] : 0.0,
			'length'      => isset( $pack['depth'] ) ? (float) $pack['depth'] : 0.0,
			'width'       => isset( $pack['width'] ) ? (float) $pack['width'] : 0.0,
			'height'      => isset( $pack['height'] ) ? (float) $pack['height'] : 0.0,
			'stock'       => ! empty( $stock['is_enabled'] ) && isset( $stock['stock_level'] ) ? (float) $stock['stock_level'] : null,
		);
	}

	private function apply_to_wc( WC_Product $product, array $f ) {
		$price = $f['price'];
		if ( wc_prices_include_tax() && $f['tax_rate'] > 0 ) {
			$price = $price * ( 1 + $f['tax_rate'] / 100 );
		}

		$product->set_name( $f['name'] );
		if ( $f['sku'] && $product->get_sku() !== $f['sku'] ) {
			try {
				$product->set_sku( $f['sku'] );
			} catch ( WC_Data_Exception $e ) {
				SalenGo_WC_Logger::error( "SKU {$f['sku']} already used in WooCommerce: " . $e->getMessage() );
			}
		}
		if ( ! $product->get_id() ) {
			$product->set_short_description( $f['description'] );
		} elseif ( $product->get_short_description() ) {
			$product->set_short_description( $f['description'] );
		} else {
			$product->set_description( $f['description'] );
		}
		$product->set_regular_price( wc_format_decimal( $price, wc_get_price_decimals() ) );
		$product->set_virtual( $f['service'] );
		if ( ! $product->get_parent_id() ) {
			$product->set_status( $f['active'] ? 'publish' : 'draft' );
		}
		if ( $f['weight'] ) {
			$product->set_weight( $f['weight'] );
		}
		if ( $f['length'] || $f['width'] || $f['height'] ) {
			$product->set_length( $f['length'] );
			$product->set_width( $f['width'] );
			$product->set_height( $f['height'] );
		}
		if ( null !== $f['stock'] && 'yes' === get_option( 'salengo_wc_sync_stock', 'yes' ) ) {
			$product->set_manage_stock( true );
			$product->set_stock_quantity( $f['stock'] );
		}
		$product->save();
	}

	/* ------------------------------------------------------------------ */

	/** Total tax rate (%) of a tax class at the shop's base location. */
	public static function tax_rate( $tax_class ) {
		if ( ! wc_tax_enabled() ) {
			return 0.0;
		}
		$rate = 0.0;
		foreach ( WC_Tax::get_base_tax_rates( $tax_class ) as $r ) {
			$rate += (float) $r['rate'];
		}
		return round( $rate, 4 );
	}
}
