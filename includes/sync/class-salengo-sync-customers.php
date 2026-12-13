<?php
/**
 * Customers: WooCommerce customer <-> SalenGo client (m_Clients.Client).
 *
 * Matching key: External_Reference_Id = "wc:<customer id>", then e-mail.
 * Billing address -> principal address (invoices), shipping address -> second address (orders).
 */

defined( 'ABSPATH' ) || exit;

class SalenGo_WC_Sync_Customers {

	/** Page size of api/Client/list/clients (fixed by SalenGo). */
	const LIST_PAGE = 30;

	const PULL_BATCH = 100;

	/** @var SalenGo_WC_API */
	private $api;

	public function __construct( SalenGo_WC_API $api ) {
		$this->api = $api;
	}

	public static function external_id( $customer_id ) {
		return 'wc:' . (int) $customer_id;
	}

	/* ------------------------------------------------------------------ */
	/* WooCommerce -> SalenGo                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * Pushes a registered customer. Returns the SalenGo client id.
	 */
	public function push( $customer_id ) {
		$customer = new WC_Customer( $customer_id );
		if ( ! $customer->get_id() ) {
			return null;
		}
		return $this->push_data( $this->fields_from_customer( $customer ), $customer->get_id() );
	}

	/**
	 * Returns the SalenGo client for an order, creating it if needed (guest orders included).
	 */
	public function client_for_order( WC_Order $order ) {
		$customer_id = $order->get_customer_id();
		if ( $customer_id ) {
			$id = SalenGo_WC_Map::get_salengo_id( SalenGo_WC_Map::CUSTOMER, $customer_id );
			return $id ? $id : $this->push( $customer_id );
		}
		// Guest checkout: no WooCommerce customer to map, match by e-mail.
		return $this->push_data( $this->fields_from_order( $order ), 0 );
	}

	private function push_data( array $f, $wc_id ) {
		$hash = SalenGo_WC_Map::hash( $f );
		$map  = $wc_id ? SalenGo_WC_Map::get_by_wc( SalenGo_WC_Map::CUSTOMER, $wc_id ) : null;

		if ( $map && $map->hash === $hash ) {
			return $map->salengo_id;
		}

		$existing = null;
		if ( $map ) {
			$existing = $this->api->get_client( $map->salengo_id );
		} else {
			$existing = $this->api->find_client( $wc_id ? self::external_id( $wc_id ) : '', $f['email'] );
		}

		$client = $this->merge_into_client( is_array( $existing ) ? $existing : array(), $f, $wc_id );
		$saved  = $this->api->save_client( $client );

		if ( ! $saved['id'] ) {
			throw new SalenGo_WC_API_Exception( 'SalenGo did not return a client id for ' . $f['email'] );
		}

		// Shipping address, when different from billing, as a second (order) address.
		if ( $f['shipping'] && $f['shipping'] !== $f['billing'] ) {
			$shipping_id = $this->find_address_id( $existing, $f['shipping'] );
			$this->api->save_client_address( $saved['id'], $this->address( $f['shipping'], false ), $shipping_id );
		}

		if ( $wc_id ) {
			SalenGo_WC_Map::link( SalenGo_WC_Map::CUSTOMER, $wc_id, $saved['id'], $hash );
		}
		SalenGo_WC_Logger::info( "Customer {$f['email']} pushed to SalenGo {$saved['id']}" );
		return $saved['id'];
	}

	private function fields_from_customer( WC_Customer $c ) {
		return array(
			'first_name' => $c->get_billing_first_name() ? $c->get_billing_first_name() : $c->get_first_name(),
			'last_name'  => $c->get_billing_last_name() ? $c->get_billing_last_name() : $c->get_last_name(),
			'company'    => $c->get_billing_company(),
			'email'      => $c->get_billing_email() ? $c->get_billing_email() : $c->get_email(),
			'phone'      => $c->get_billing_phone(),
			'billing'    => self::wc_address( $c, 'billing' ),
			'shipping'   => self::wc_address( $c, 'shipping' ),
		);
	}

	private function fields_from_order( WC_Order $o ) {
		return array(
			'first_name' => $o->get_billing_first_name(),
			'last_name'  => $o->get_billing_last_name(),
			'company'    => $o->get_billing_company(),
			'email'      => $o->get_billing_email(),
			'phone'      => $o->get_billing_phone(),
			'billing'    => self::wc_address( $o, 'billing' ),
			'shipping'   => $o->has_shipping_address() ? self::wc_address( $o, 'shipping' ) : null,
		);
	}

	/** @param WC_Customer|WC_Order $obj */
	private static function wc_address( $obj, $type ) {
		$get = function ( $field ) use ( $obj, $type ) {
			$method = "get_{$type}_{$field}";
			return (string) $obj->$method();
		};
		$address = array(
			'company'   => $get( 'company' ),
			'address_1' => $get( 'address_1' ),
			'address_2' => $get( 'address_2' ),
			'city'      => $get( 'city' ),
			'state'     => $get( 'state' ),
			'postcode'  => $get( 'postcode' ),
			'country'   => $get( 'country' ),
		);
		return '' === $address['address_1'] && '' === $address['city'] ? null : $address;
	}

	private function merge_into_client( array $client, array $f, $wc_id ) {
		$full_name = trim( $f['first_name'] . ' ' . $f['last_name'] );
		$is_company = '' !== (string) $f['company'];

		if ( empty( $client['client_id'] ) ) {
			$client['is_private'] = ! $is_company;
			$client['culture']    = substr( get_locale(), 0, 2 );
			$client['currency']   = get_woocommerce_currency();
			$client['smarttags']  = array( 'WooCommerce' );
		}
		if ( $wc_id ) {
			$client['External_Reference_Id'] = self::external_id( $wc_id );
		}

		$company                  = isset( $client['company'] ) && is_array( $client['company'] ) ? $client['company'] : array();
		$company['name']          = $is_company ? $f['company'] : $full_name;
		$company['email']         = $f['email'];
		$company['phone_business'] = $f['phone'];
		$client['company']        = $company;

		// Principal contact first: SalenGo saves contacts[0] as the principal contact.
		$contact = array();
		foreach ( isset( $client['contacts'] ) ? (array) $client['contacts'] : array() as $c ) {
			if ( ! empty( $c['is_principal'] ) ) {
				$contact = $c;
				break;
			}
		}
		$contact['is_principal'] = true;
		$contact['FirstName']    = $f['first_name'];
		$contact['LastName']     = $f['last_name'];
		$contact['Email']        = $f['email'];
		$contact['Phone']        = $f['phone'];
		$client['contacts']      = array( $contact );

		// Principal address = billing address.
		if ( $f['billing'] ) {
			$address = array();
			foreach ( isset( $client['addresses'] ) ? (array) $client['addresses'] : array() as $a ) {
				if ( ! empty( $a['is_principal'] ) ) {
					$address = $a;
					break;
				}
			}
			$client['addresses'] = array( array_merge( $address, $this->address( $f['billing'], true ) ) );
		} else {
			unset( $client['addresses'] );
		}

		return $client;
	}

	private function address( array $a, $principal ) {
		return array(
			'is_principal'   => $principal,
			'Name'           => $principal ? 'Billing' : 'Shipping',
			'Tradename'      => $a['company'],
			'Street1'        => $a['address_1'],
			'Street2'        => $a['address_2'],
			'City'           => $a['city'],
			'State'          => $a['state'],
			'ZipCode'        => $a['postcode'],
			'Country'        => $a['country'],
			'Target_Invoice' => $principal,
			'Target_Order'   => true,
		);
	}

	private function find_address_id( $client, array $a ) {
		foreach ( is_array( $client ) && isset( $client['addresses'] ) ? (array) $client['addresses'] : array() as $existing ) {
			if ( empty( $existing['is_principal'] ) && isset( $existing['Name'] ) && 'Shipping' === $existing['Name'] ) {
				return isset( $existing['Address_id'] ) ? $existing['Address_id'] : null;
			}
		}
		return null;
	}

	/* ------------------------------------------------------------------ */
	/* SalenGo -> WooCommerce                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * Updates WooCommerce customers already linked to SalenGo clients, and links
	 * SalenGo clients whose principal e-mail matches a WooCommerce user.
	 * It never creates WordPress user accounts: shoppers create their own accounts.
	 */
	public function pull() {
		$since = (int) get_option( 'salengo_wc_customers_since', 0 );
		$api   = $this->api;
		$done  = SalenGo_WC_Pull::changes(
			function ( $page ) use ( $api, $since ) {
				return $api->client_changes( $since, $page, self::PULL_BATCH );
			},
			array( $this, 'pull_id' ),
			'salengo_wc_customers_since'
		);
		if ( null !== $done ) {
			return $done;
		}

		$page   = max( 1, (int) get_option( 'salengo_wc_customers_cursor', 1 ) );
		$result = $this->api->search_clients( '', $page );
		$rows   = SalenGo_WC_API::items( $result );

		foreach ( $rows as $row ) {
			$id = SalenGo_WC_API::row_id( $row );
			if ( $id ) {
				$this->pull_id( $id );
			}
		}

		$next = count( $rows ) < self::LIST_PAGE ? 1 : $page + 1;
		update_option( 'salengo_wc_customers_cursor', $next, false );
		return 1 === $next;
	}

	public function pull_id( $id ) {
		try {
			$client = $this->api->get_client( $id );
			if ( is_array( $client ) ) {
				$this->pull_one( $client );
			}
		} catch ( Exception $e ) {
			SalenGo_WC_Logger::error( "Pull of SalenGo client {$id} failed: " . $e->getMessage() );
		}
	}

	public function pull_one( array $client ) {
		if ( empty( $client['client_id'] ) ) {
			return;
		}

		$wc_id = SalenGo_WC_Map::get_wc_id( SalenGo_WC_Map::CUSTOMER, $client['client_id'] );

		if ( ! $wc_id && ! empty( $client['External_Reference_Id'] ) && 0 === strpos( $client['External_Reference_Id'], 'wc:' ) ) {
			$wc_id = (int) substr( $client['External_Reference_Id'], 3 );
		}

		$contact = array();
		foreach ( isset( $client['contacts'] ) ? (array) $client['contacts'] : array() as $c ) {
			if ( ! empty( $c['is_principal'] ) || ! $contact ) {
				$contact = $c;
			}
		}
		$email = isset( $contact['Email'] ) ? $contact['Email'] : ( isset( $client['company']['email'] ) ? $client['company']['email'] : '' );

		if ( ! $wc_id && $email ) {
			$user  = get_user_by( 'email', $email );
			$wc_id = $user ? $user->ID : null;
		}
		if ( ! $wc_id ) {
			return;
		}

		$customer = new WC_Customer( $wc_id );
		if ( ! $customer->get_id() ) {
			return;
		}

		$billing = array();
		foreach ( isset( $client['addresses'] ) ? (array) $client['addresses'] : array() as $a ) {
			if ( ! empty( $a['is_principal'] ) || ! $billing ) {
				$billing = $a;
			}
		}

		$f = array(
			'first_name' => isset( $contact['FirstName'] ) ? (string) $contact['FirstName'] : '',
			'last_name'  => isset( $contact['LastName'] ) ? (string) $contact['LastName'] : '',
			'company'    => empty( $client['is_private'] ) && isset( $client['company']['name'] ) ? (string) $client['company']['name'] : '',
			'email'      => (string) $email,
			'phone'      => isset( $contact['Phone'] ) ? (string) $contact['Phone'] : '',
			'billing'    => $billing ? array(
				'company'   => isset( $billing['Tradename'] ) ? (string) $billing['Tradename'] : '',
				'address_1' => (string) ( isset( $billing['Street1'] ) ? $billing['Street1'] : '' ),
				'address_2' => (string) ( isset( $billing['Street2'] ) ? $billing['Street2'] : '' ),
				'city'      => (string) ( isset( $billing['City'] ) ? $billing['City'] : '' ),
				'state'     => (string) ( isset( $billing['State'] ) ? $billing['State'] : '' ),
				'postcode'  => (string) ( isset( $billing['ZipCode'] ) ? $billing['ZipCode'] : '' ),
				'country'   => (string) ( isset( $billing['Country'] ) ? $billing['Country'] : '' ),
			) : null,
		);

		$current = $this->fields_from_customer( $customer );
		$f['shipping'] = $current['shipping']; // Shipping stays managed by WooCommerce.

		if ( SalenGo_WC_Map::hash( $f ) === SalenGo_WC_Map::hash( $current ) ) {
			SalenGo_WC_Map::link( SalenGo_WC_Map::CUSTOMER, $wc_id, $client['client_id'], SalenGo_WC_Map::hash( $current ) );
			return;
		}

		SalenGo_WC_Plugin::$applying_remote = true;
		try {
			$customer->set_billing_first_name( $f['first_name'] );
			$customer->set_billing_last_name( $f['last_name'] );
			$customer->set_billing_company( $f['company'] );
			$customer->set_billing_phone( $f['phone'] );
			if ( $f['email'] && is_email( $f['email'] ) ) {
				$customer->set_billing_email( $f['email'] );
			}
			if ( $f['billing'] ) {
				$customer->set_billing_address_1( $f['billing']['address_1'] );
				$customer->set_billing_address_2( $f['billing']['address_2'] );
				$customer->set_billing_city( $f['billing']['city'] );
				$customer->set_billing_state( $f['billing']['state'] );
				$customer->set_billing_postcode( $f['billing']['postcode'] );
				$customer->set_billing_country( $f['billing']['country'] );
			}
			$customer->save();
		} finally {
			SalenGo_WC_Plugin::$applying_remote = false;
		}

		SalenGo_WC_Map::link( SalenGo_WC_Map::CUSTOMER, $wc_id, $client['client_id'], SalenGo_WC_Map::hash( $this->fields_from_customer( new WC_Customer( $wc_id ) ) ) );
		SalenGo_WC_Logger::info( "SalenGo client {$client['client_id']} pulled into WooCommerce customer {$wc_id}" );
	}
}
