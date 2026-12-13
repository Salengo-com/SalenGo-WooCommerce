<?php
/**
 * Orders: WooCommerce order <-> SalenGo document (Invoice by default, see settings).
 *
 * Woo -> SalenGo: when an order reaches one of the selected statuses, a SalenGo document is
 * created with general.ponumber = Woo order number and general.source = "woocommerce".
 * Cancelled/refunded orders void the document. Payments are recorded on invoices.
 *
 * SalenGo -> Woo: documents created in SalenGo (not by this plugin) after the plugin was
 * activated become WooCommerce orders; status changes in SalenGo (paid, void) are mirrored.
 */

defined( 'ABSPATH' ) || exit;

class SalenGo_WC_Sync_Orders {

	const SOURCE     = 'woocommerce';
	const META_DOC   = '_salengo_document_id';
	const META_PAID  = '_salengo_payment_recorded';
	const PULL_BATCH = 50;

	/** @var SalenGo_WC_API */
	private $api;

	/** @var SalenGo_WC_Sync_Customers */
	private $customers;

	/** @var SalenGo_WC_Sync_Products */
	private $products;

	public function __construct( SalenGo_WC_API $api, SalenGo_WC_Sync_Customers $customers, SalenGo_WC_Sync_Products $products ) {
		$this->api       = $api;
		$this->customers = $customers;
		$this->products  = $products;
	}

	public static function document_type() {
		return get_option( 'salengo_wc_order_document_type', 'INVOICE' );
	}

	/* ------------------------------------------------------------------ */
	/* WooCommerce -> SalenGo                                              */
	/* ------------------------------------------------------------------ */

	public function push( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || $order->get_meta( '_salengo_imported' ) ) {
			return; // Orders imported from SalenGo are not sent back.
		}

		$status      = $order->get_status();
		$document_id = $order->get_meta( self::META_DOC );

		if ( in_array( $status, array( 'cancelled', 'refunded', 'failed' ), true ) ) {
			if ( $document_id ) {
				$this->api->set_document_status( $document_id, 'VOID' );
				$order->add_order_note( __( 'SalenGo document voided.', 'salengo-woocommerce' ) );
				SalenGo_WC_Logger::info( "Order {$order_id}: SalenGo document {$document_id} voided" );
			}
			return;
		}

		$statuses = (array) get_option( 'salengo_wc_order_statuses', array( 'processing', 'completed' ) );
		if ( ! $document_id && ! in_array( $status, $statuses, true ) ) {
			return;
		}

		if ( ! $document_id ) {
			$client_id = $this->customers->client_for_order( $order );
			if ( ! $client_id ) {
				throw new SalenGo_WC_API_Exception( "Order {$order_id}: no SalenGo client." );
			}

			$document    = $this->document_from_order( $order, $client_id );
			$document_id = $this->api->save_document( $document );
			if ( ! $document_id ) {
				throw new SalenGo_WC_API_Exception( "Order {$order_id}: SalenGo did not return a document id." );
			}

			$order->update_meta_data( self::META_DOC, $document_id );
			$order->add_order_note(
				/* translators: %s: SalenGo document type */
				sprintf( __( 'Sent to SalenGo as %s.', 'salengo-woocommerce' ), strtolower( self::document_type() ) )
			);
			$order->save();
			SalenGo_WC_Map::link( SalenGo_WC_Map::ORDER, $order->get_id(), $document_id );
			SalenGo_WC_Logger::info( "Order {$order_id} pushed to SalenGo document {$document_id}" );
		}

		$this->maybe_record_payment( $order, $document_id );
	}

	private function document_from_order( WC_Order $order, $client_id ) {
		$items = array();
		$pos   = 0;

		foreach ( $order->get_items( 'line_item' ) as $line ) {
			/** @var WC_Order_Item_Product $line */
			$product    = $line->get_product();
			$product_id = $product ? $product->get_id() : 0;
			$salengo_id = $product_id ? SalenGo_WC_Map::get_salengo_id( SalenGo_WC_Map::PRODUCT, $product_id ) : null;

			if ( ! $salengo_id && $product && SalenGo_WC_Settings::push_enabled( 'products' ) ) {
				try {
					$this->products->push( $product_id );
					$salengo_id = SalenGo_WC_Map::get_salengo_id( SalenGo_WC_Map::PRODUCT, $product_id );
				} catch ( Exception $e ) {
					SalenGo_WC_Logger::error( "Order {$order->get_id()}: product {$product_id} push failed: " . $e->getMessage() );
				}
			}

			$qty   = (float) $line->get_quantity();
			$net   = (float) $line->get_total();
			$tax   = (float) $line->get_total_tax();
			$items[] = $this->row(
				++$pos,
				$salengo_id,
				$product ? $product->get_sku() : '',
				$line->get_name(),
				$qty,
				$qty ? $net / $qty : $net,
				$net > 0 ? round( $tax / $net * 100, 2 ) : 0,
				$net,
				$net + $tax
			);
		}

		foreach ( $order->get_items( array( 'shipping', 'fee' ) ) as $line ) {
			$net = (float) $line->get_total();
			$tax = (float) $line->get_total_tax();
			if ( 0.0 === $net && 0.0 === $tax ) {
				continue;
			}
			$items[] = $this->row( ++$pos, null, '', $line->get_name(), 1, $net, $net > 0 ? round( $tax / $net * 100, 2 ) : 0, $net, $net + $tax );
		}

		$note = $order->get_customer_note();

		return array(
			'type'     => self::document_type(),
			'status'   => 'DRAFT',
			'general'  => array(
				'buyer'       => array(
					'Is_Company'   => '' !== $order->get_billing_company(),
					'Client_id'    => $client_id,
					'Company_Name' => $order->get_billing_company() ? $order->get_billing_company() : $order->get_formatted_billing_full_name(),
				),
				'ponumber'    => $order->get_order_number(),
				'source'      => self::SOURCE,
				'source_show' => false,
				'currency'    => $order->get_currency(),
				/* translators: %s: order number */
				'description' => sprintf( __( 'WooCommerce order #%s', 'salengo-woocommerce' ), $order->get_order_number() ),
				'smarttags'   => array( 'WooCommerce' ),
			),
			'template' => array(
				'language' => substr( get_locale(), 0, 2 ),
			),
			'items'    => $items,
			'Notes'    => $note ? $note : null,
		);
	}

	private function row( $pos, $item_id, $reference, $title, $qty, $unit_net, $tax_rate, $total_net, $total_gross ) {
		return array(
			'position'    => $pos,
			'row_type'    => 'BASIC_ROW',
			'item_id'     => $item_id,
			'Reference'   => $reference,
			'Title'       => $title,
			'Quantity'    => $qty,
			'Unit_Price'  => round( $unit_net, 4 ),
			'TaxRate1'    => $tax_rate,
			'Total_Net'   => round( $total_net, 2 ),
			'Total_Gross' => round( $total_gross, 2 ),
		);
	}

	private function maybe_record_payment( WC_Order $order, $document_id ) {
		if ( 'yes' !== get_option( 'salengo_wc_record_payments', 'yes' ) || 'INVOICE' !== self::document_type() ) {
			return;
		}
		if ( ! $order->is_paid() || $order->get_meta( self::META_PAID ) ) {
			return;
		}

		$paid = $order->get_date_paid() ? $order->get_date_paid() : $order->get_date_created();
		$this->api->save_payment(
			array(
				'document_id'   => $document_id,
				'client_id'     => SalenGo_WC_Map::get_salengo_id( SalenGo_WC_Map::CUSTOMER, $order->get_customer_id() ),
				'payment_type'  => 'CREDIT',
				'method'        => self::payment_method( $order->get_payment_method() ),
				'currency'      => $order->get_currency(),
				'document_type' => 'INVOICE',
				'date'          => gmdate( 'c', $paid->getTimestamp() ),
				'amount'        => (float) $order->get_total(),
				'reference'     => $order->get_transaction_id() ? $order->get_transaction_id() : $order->get_order_number(),
				/* translators: 1: order number, 2: payment method title */
				'notes'         => sprintf( __( 'WooCommerce order #%1$s, %2$s', 'salengo-woocommerce' ), $order->get_order_number(), $order->get_payment_method_title() ),
			)
		);
		$order->update_meta_data( self::META_PAID, 1 );
		$order->save();
		SalenGo_WC_Logger::info( "Order {$order->get_id()}: payment recorded on SalenGo document {$document_id}" );
	}

	private static function payment_method( $gateway ) {
		$map = array(
			'bacs'   => 'BANK_TRANSFER',
			'cheque' => 'CHECK',
			'cod'    => 'CASH',
			'paypal' => 'PAYPAL',
			'ppcp-gateway' => 'PAYPAL',
			'stripe' => 'CREDIT_CARD',
			'woocommerce_payments' => 'CREDIT_CARD',
		);
		return isset( $map[ $gateway ] ) ? $map[ $gateway ] : 'OTHER';
	}

	/* ------------------------------------------------------------------ */
	/* SalenGo -> WooCommerce                                              */
	/* ------------------------------------------------------------------ */

	public function pull() {
		$this->refresh_linked_statuses();

		// New documents created in SalenGo since the plugin was activated (or since the last run).
		$since = (int) get_option( 'salengo_wc_orders_since', (int) get_option( 'salengo_wc_activated_at', time() ) );
		$api   = $this->api;
		$type  = self::document_type();
		$done  = SalenGo_WC_Pull::changes(
			function ( $page ) use ( $api, $type, $since ) {
				return $api->document_changes( $type, $since, $page, self::PULL_BATCH );
			},
			array( $this, 'pull_id' ),
			'salengo_wc_orders_since',
			'created_at'
		);
		if ( null !== $done ) {
			return $done;
		}

		$start = max( 0, (int) get_option( 'salengo_wc_orders_cursor', 0 ) );
		$rows  = $this->api->list_documents( $type, $start, self::PULL_BATCH );

		foreach ( $rows as $row ) {
			$id = SalenGo_WC_API::row_id( $row );
			if ( $id ) {
				$this->pull_id( $id );
			}
		}

		$next = count( $rows ) < self::PULL_BATCH ? 0 : $start + self::PULL_BATCH;
		update_option( 'salengo_wc_orders_cursor', $next, false );
		return 0 === $next;
	}

	public function pull_id( $id ) {
		try {
			$doc = $this->api->get_document( $id );
			if ( is_array( $doc ) ) {
				$this->pull_one( $doc );
			}
		} catch ( Exception $e ) {
			SalenGo_WC_Logger::error( "Pull of SalenGo document {$id} failed: " . $e->getMessage() );
		}
	}

	/**
	 * SalenGo documents have no "updated" date, so the status of documents linked to open
	 * WooCommerce orders is read one by one (at most 50 per run, oldest sync first).
	 */
	private function refresh_linked_statuses() {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT wc_id, salengo_id FROM ' . SalenGo_WC_Map::table() . ' WHERE entity = %s ORDER BY synced_at ASC LIMIT 50', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				SalenGo_WC_Map::ORDER
			)
		);
		foreach ( (array) $rows as $row ) {
			// Touch the link first so the next run moves on to other orders.
			SalenGo_WC_Map::link( SalenGo_WC_Map::ORDER, $row->wc_id, $row->salengo_id );
			$order = wc_get_order( (int) $row->wc_id );
			if ( ! $order || $order->has_status( array( 'cancelled', 'refunded', 'completed' ) ) ) {
				continue;
			}
			$this->pull_id( $row->salengo_id );
		}
	}

	public function pull_one( array $doc ) {
		if ( empty( $doc['document_id'] ) ) {
			return;
		}

		$order_id = SalenGo_WC_Map::get_wc_id( SalenGo_WC_Map::ORDER, $doc['document_id'] );
		$status   = isset( $doc['status'] ) ? $doc['status'] : 'DRAFT';

		if ( $order_id ) {
			$this->mirror_status( wc_get_order( $order_id ), $status );
			return;
		}

		$source = isset( $doc['general']['source'] ) ? $doc['general']['source'] : '';
		if ( self::SOURCE === $source || 'DRAFT' === $status ) {
			return; // Ours (already linked or pending), or not final yet.
		}

		$issued    = isset( $doc['general']['dateissue'] ) ? strtotime( $doc['general']['dateissue'] ) : 0;
		$activated = (int) get_option( 'salengo_wc_activated_at', time() );
		if ( $issued && $issued < $activated ) {
			return; // Do not import history from before the plugin was installed.
		}

		$this->import_document( $doc );
	}

	private function mirror_status( $order, $status ) {
		if ( ! $order ) {
			return;
		}
		$target = null;
		if ( in_array( $status, array( 'PAID', 'AUTOPAID' ), true ) && ! $order->is_paid() ) {
			$target = 'processing';
		} elseif ( in_array( $status, array( 'VOID', 'CANCELED', 'DECLINED' ), true ) && ! $order->has_status( array( 'cancelled', 'refunded' ) ) ) {
			$target = 'cancelled';
		}
		if ( ! $target ) {
			return;
		}
		SalenGo_WC_Plugin::$applying_remote = true;
		try {
			if ( 'processing' === $target ) {
				$order->payment_complete();
				$order->add_order_note( __( 'Marked paid in SalenGo.', 'salengo-woocommerce' ) );
			} else {
				$order->update_status( $target, __( 'Voided in SalenGo.', 'salengo-woocommerce' ) );
			}
		} finally {
			SalenGo_WC_Plugin::$applying_remote = false;
		}
	}

	private function import_document( array $doc ) {
		$client_id   = isset( $doc['general']['buyer']['Client_id'] ) ? $doc['general']['buyer']['Client_id'] : null;
		$customer_id = $client_id ? SalenGo_WC_Map::get_wc_id( SalenGo_WC_Map::CUSTOMER, $client_id ) : null;

		SalenGo_WC_Plugin::$applying_remote = true;
		try {
			$order = wc_create_order(
				array(
					'customer_id' => $customer_id ? $customer_id : 0,
					'created_via' => 'salengo',
				)
			);
			if ( is_wp_error( $order ) ) {
				throw new SalenGo_WC_API_Exception( $order->get_error_message() );
			}

			foreach ( isset( $doc['items'] ) ? (array) $doc['items'] : array() as $row ) {
				if ( ! empty( $row['is_invisible'] ) || ( isset( $row['row_type'] ) && 'BASIC_ROW' !== $row['row_type'] ) ) {
					continue;
				}
				$qty        = isset( $row['Quantity'] ) ? (float) $row['Quantity'] : 1;
				$net        = isset( $row['Total_Net'] ) ? (float) $row['Total_Net'] : 0;
				$product_id = ! empty( $row['item_id'] ) ? SalenGo_WC_Map::get_wc_id( SalenGo_WC_Map::PRODUCT, $row['item_id'] ) : null;

				$item = new WC_Order_Item_Product();
				$item->set_name( isset( $row['Title'] ) ? $row['Title'] : '' );
				$item->set_quantity( $qty );
				if ( $product_id ) {
					$item->set_product_id( $product_id );
				}
				$item->set_subtotal( $net );
				$item->set_total( $net );
				$order->add_item( $item );
			}

			if ( $customer_id ) {
				$customer = new WC_Customer( $customer_id );
				$order->set_address( $customer->get_billing(), 'billing' );
				$order->set_address( $customer->get_shipping(), 'shipping' );
			}
			$order->set_currency( isset( $doc['general']['currency'] ) ? $doc['general']['currency'] : get_woocommerce_currency() );
			$order->update_meta_data( self::META_DOC, $doc['document_id'] );
			$order->update_meta_data( '_salengo_imported', 1 );
			// Taxes are recomputed from the shop's tax rates.
			$order->calculate_totals( true );
			$paid = in_array( isset( $doc['status'] ) ? $doc['status'] : '', array( 'PAID', 'AUTOPAID' ), true );
			$order->set_status( $paid ? 'completed' : 'on-hold' );
			/* translators: %s: SalenGo document number */
			$order->add_order_note( sprintf( __( 'Imported from SalenGo document %s.', 'salengo-woocommerce' ), isset( $doc['general']['number'] ) ? $doc['general']['number'] : $doc['document_id'] ) );
			$order->save();
		} finally {
			SalenGo_WC_Plugin::$applying_remote = false;
		}

		SalenGo_WC_Map::link( SalenGo_WC_Map::ORDER, $order->get_id(), $doc['document_id'] );
		SalenGo_WC_Logger::info( "SalenGo document {$doc['document_id']} imported as WooCommerce order {$order->get_id()}" );
	}
}
