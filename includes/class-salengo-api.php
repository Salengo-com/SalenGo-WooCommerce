<?php
/**
 * SalenGo REST API client.
 *
 * Auth: "X-API-KEY" header (SalenGo > Settings > API keys).
 * Every write endpoint answers a ws_result: { r: bool, id: string, content: string, ... }.
 *
 * Calls marked "OPTIONAL" are not in the SalenGo API yet (see docs/API-GAPS.md). The client
 * tries them once, remembers a 404 for a day, and falls back to calls that exist today.
 */

defined( 'ABSPATH' ) || exit;

class SalenGo_WC_API_Exception extends Exception {

	/** @var int */
	public $status;

	/** @var string */
	public $body;

	public function __construct( $message, $status = 0, $body = '' ) {
		parent::__construct( $message );
		$this->status = (int) $status;
		$this->body   = (string) $body;
	}
}

class SalenGo_WC_API {

	const DEFAULT_URL = 'https://dashboard.salengo.com';

	/** @var string */
	private $base_url;

	/** @var string */
	private $api_key;

	public function __construct( $base_url = null, $api_key = null ) {
		$this->base_url = untrailingslashit( $base_url ? $base_url : get_option( 'salengo_wc_api_url', self::DEFAULT_URL ) );
		$this->api_key  = (string) ( $api_key ? $api_key : get_option( 'salengo_wc_api_key', '' ) );
	}

	public function is_configured() {
		return '' !== $this->api_key && '' !== $this->base_url;
	}

	/**
	 * Low-level request.
	 *
	 * @param string     $method GET|POST|PUT|PATCH|DELETE.
	 * @param string     $path   Path under the base URL, e.g. "api/Catalog/product".
	 * @param array      $query  Query-string parameters.
	 * @param array|null $body   JSON body.
	 * @return mixed Decoded JSON.
	 * @throws SalenGo_WC_API_Exception On transport or HTTP error.
	 */
	public function request( $method, $path, array $query = array(), $body = null ) {
		if ( ! $this->is_configured() ) {
			throw new SalenGo_WC_API_Exception( 'SalenGo API URL or key is not set.' );
		}

		$url = $this->base_url . '/' . ltrim( $path, '/' );
		if ( $query ) {
			$url = add_query_arg( array_map( array( $this, 'scalar' ), $query ), $url );
		}

		$args = array(
			'method'  => $method,
			'timeout' => 30,
			'headers' => array(
				'X-API-KEY'    => $this->api_key,
				'Accept'       => 'application/json',
				'Content-Type' => 'application/json',
				'lang'         => substr( get_locale(), 0, 2 ),
			),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}

		SalenGo_WC_Logger::debug( "{$method} {$url}", array( 'body' => $body ) );

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			throw new SalenGo_WC_API_Exception( $response->get_error_message() );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$raw    = wp_remote_retrieve_body( $response );
		$data   = json_decode( $raw, true );

		if ( $status < 200 || $status >= 300 ) {
			throw new SalenGo_WC_API_Exception( "SalenGo API {$method} {$path} returned HTTP {$status}: " . substr( (string) $raw, 0, 500 ), $status, (string) $raw );
		}

		return null === $data ? $raw : $data;
	}

	/**
	 * Same as request() but checks a ws_result answer and returns its id.
	 *
	 * @throws SalenGo_WC_API_Exception When r is false.
	 */
	private function write( $method, $path, array $query = array(), $body = null ) {
		$result = $this->request( $method, $path, $query, $body );
		if ( is_array( $result ) && array_key_exists( 'r', $result ) && ! $result['r'] ) {
			$msg = isset( $result['content'] ) ? $result['content'] : ( isset( $result['error'] ) ? $result['error'] : 'unknown error' );
			throw new SalenGo_WC_API_Exception( "SalenGo refused {$method} {$path}: {$msg}" );
		}
		return $result;
	}

	/**
	 * Calls an endpoint that may not exist yet.
	 *
	 * Returns the decoded answer; false when the endpoint exists but answered "record not found"
	 * (404 with a JSON problem body); null when the endpoint does not exist on this SalenGo server
	 * (404/405 with no body), which is remembered for a day.
	 */
	private function optional( $key, $method, $path, array $query = array(), $body = null ) {
		$flag = 'salengo_wc_missing_' . $key;
		if ( get_transient( $flag ) ) {
			return null;
		}
		try {
			return $this->request( $method, $path, $query, $body );
		} catch ( SalenGo_WC_API_Exception $e ) {
			if ( 404 === $e->status && '' !== trim( $e->body ) ) {
				return false;
			}
			if ( in_array( $e->status, array( 404, 405 ), true ) ) {
				set_transient( $flag, 1, DAY_IN_SECONDS );
				return null;
			}
			throw $e;
		}
	}

	private function scalar( $value ) {
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		return $value;
	}

	/* ------------------------------------------------------------------ */
	/* Connection                                                          */
	/* ------------------------------------------------------------------ */

	/** Ping: every SalenGo controller answers its root with the server time. */
	public function ping() {
		return $this->request( 'GET', 'api/Catalog' );
	}

	/* ------------------------------------------------------------------ */
	/* Products (CatalogController)                                        */
	/* ------------------------------------------------------------------ */

	public function get_product( $product_id ) {
		return $this->request( 'GET', 'api/Catalog/product', array( 'product_id' => $product_id ) );
	}

	/** Create (no item_id) or update (item_id set). Returns the SalenGo product id. */
	public function save_product( array $item ) {
		$result = $this->write( 'POST', 'api/Catalog/product', array(), $item );
		return isset( $result['id'] ) ? $result['id'] : ( isset( $item['item_id'] ) ? $item['item_id'] : null );
	}

	public function delete_product( $product_id ) {
		return $this->write( 'DELETE', 'api/Catalog/product', array( 'product_id' => $product_id ) );
	}

	/**
	 * One page of products: [ 'total' => int, 'items' => [ [ 'id' => guid, 'text' => ... ], ... ] ].
	 */
	public function search_products( $query = '', $page = 1, $pagesize = 50 ) {
		$params = array(
			'type'           => 'PRODUCT',
			'query'          => $query,
			'page'           => $page,
			'pagesize'       => $pagesize,
			'include_bundle' => false,
			'visibility'     => 'EVERYWHERE',
		);
		return $this->request( 'GET', 'api/Catalog/products', $params );
	}

	/** Finds a SalenGo product by SKU (information.Reference). Returns the product array or null. */
	public function find_product_by_reference( $reference ) {
		if ( '' === (string) $reference ) {
			return null;
		}

		// OPTIONAL endpoint.
		$found = $this->optional( 'product_by_reference', 'GET', 'api/Catalog/product/by-reference', array( 'reference' => $reference ) );
		if ( is_array( $found ) && ! empty( $found['item_id'] ) ) {
			return $found;
		}
		if ( false === $found ) {
			return null;
		}

		// Fallback: is the reference used at all? Then search and compare.
		$available = $this->request( 'GET', 'api/Catalog/product/reference_available', array( 'reference' => $reference ) );
		if ( true === $available || ( is_array( $available ) && ! empty( $available['r'] ) ) ) {
			return null;
		}
		$page = $this->search_products( $reference, 1, 20 );
		foreach ( self::items( $page ) as $row ) {
			$id = self::row_id( $row );
			if ( ! $id ) {
				continue;
			}
			$product = $this->get_product( $id );
			if ( isset( $product['information']['Reference'] ) && 0 === strcasecmp( $product['information']['Reference'], $reference ) ) {
				return $product;
			}
		}
		return null;
	}

	/* ------------------------------------------------------------------ */
	/* Stock (OPTIONAL: StockController actions are private today)         */
	/* ------------------------------------------------------------------ */

	public function get_stock_level( $product_id ) {
		$result = $this->optional( 'stock', 'GET', 'api/Stock/level', array( 'product_id' => $product_id ) );
		if ( is_array( $result ) && isset( $result['quantity'] ) ) {
			return (float) $result['quantity'];
		}
		return null;
	}

	/** Sets the physical stock to an absolute quantity (SalenGo logs the difference as a movement). */
	public function set_stock_level( $product_id, $quantity, $reason = 'WooCommerce' ) {
		return null !== $this->optional(
			'stock',
			'POST',
			'api/Stock/level',
			array(),
			array(
				'product_id' => $product_id,
				'quantity'   => max( 0, (float) $quantity ),
				'notes'      => $reason,
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* Change lists (OPTIONAL): { total, page, pagesize, items: [ { id, updated_at, ... } ] } */
	/* ------------------------------------------------------------------ */

	/** Products changed since a timestamp, or null when SalenGo does not offer the endpoint. */
	public function product_changes( $since, $page = 1, $pagesize = 100 ) {
		return $this->optional( 'changes_products', 'GET', 'api/Catalog/products/sync', self::change_query( 'updated_since', $since, $page, $pagesize ) );
	}

	public function client_changes( $since, $page = 1, $pagesize = 100 ) {
		return $this->optional( 'changes_clients', 'GET', 'api/Client/sync', self::change_query( 'updated_since', $since, $page, $pagesize ) );
	}

	public function document_changes( $type, $since, $page = 1, $pagesize = 100 ) {
		$query         = self::change_query( 'created_since', $since, $page, $pagesize );
		$query['type'] = $type;
		return $this->optional( 'changes_documents', 'GET', 'api/Document/sync', $query );
	}

	private static function change_query( $key, $since, $page, $pagesize ) {
		$query = array(
			'page'     => $page,
			'pagesize' => $pagesize,
		);
		if ( $since ) {
			$query[ $key ] = gmdate( 'Y-m-d\TH:i:s\Z', $since );
		}
		return $query;
	}

	/* ------------------------------------------------------------------ */
	/* Customers (ClientController)                                        */
	/* ------------------------------------------------------------------ */

	public function get_client( $client_id ) {
		return $this->request(
			'GET',
			'api/Client',
			array(
				'client_id' => $client_id,
				'fullinfo'  => true,
			)
		);
	}

	/**
	 * Create (no client_id) or update. contacts[0] and addresses[0] are saved as principal.
	 *
	 * @return array{id:string, contact_id:?string, address_id:?string}
	 */
	public function save_client( array $client ) {
		$result = $this->write( 'POST', 'api/Client', array(), $client );
		return array(
			'id'         => isset( $result['id'] ) ? $result['id'] : ( isset( $client['client_id'] ) ? $client['client_id'] : null ),
			'contact_id' => isset( $result['data_new']['contact_id'] ) ? $result['data_new']['contact_id'] : null,
			'address_id' => isset( $result['data_new']['address_id'] ) ? $result['data_new']['address_id'] : null,
		);
	}

	public function save_client_address( $client_id, array $address, $address_id = null ) {
		$result = $this->write(
			'POST',
			'api/Client/address',
			array(),
			array(
				'client_id'  => $client_id,
				'address_id' => $address_id,
				'data'       => $address,
			)
		);
		return isset( $result['id'] ) ? $result['id'] : $address_id;
	}

	/** One page of clients (SalenGo returns 30 per page): [ 'items' => [...] ]. */
	public function search_clients( $query = '', $page = 1 ) {
		return $this->request(
			'GET',
			'api/Client/list/clients',
			array(
				'query' => $query,
				'page'  => $page,
			)
		);
	}

	/** Finds a client by its External_Reference_Id, then by e-mail. */
	public function find_client( $external_reference_id, $email ) {
		$endpoints = false;
		if ( $external_reference_id ) {
			$found = $this->optional( 'client_by_external', 'GET', 'api/Client/by-external', array( 'external_reference_id' => $external_reference_id ) );
			if ( is_array( $found ) && ! empty( $found['client_id'] ) ) {
				return $found;
			}
			$endpoints = null !== $found;
		}
		if ( $email ) {
			$found = $this->optional( 'client_by_email', 'GET', 'api/Client/by-email', array( 'email' => $email ) );
			if ( is_array( $found ) && ! empty( $found['client_id'] ) ) {
				return $found;
			}
			if ( null !== $found ) {
				return null; // The lookup exists and found nobody.
			}
		} elseif ( $endpoints ) {
			return null;
		}

		// Fallback: search the client list and compare.
		$needle = $email ? $email : '';
		if ( '' === $needle ) {
			return null;
		}
		foreach ( self::items( $this->search_clients( $needle ) ) as $row ) {
			$id = self::row_id( $row );
			if ( ! $id ) {
				continue;
			}
			$client = $this->get_client( $id );
			if ( isset( $client['External_Reference_Id'] ) && $client['External_Reference_Id'] === $external_reference_id ) {
				return $client;
			}
			foreach ( isset( $client['contacts'] ) ? (array) $client['contacts'] : array() as $contact ) {
				if ( isset( $contact['Email'] ) && 0 === strcasecmp( $contact['Email'], $email ) ) {
					return $client;
				}
			}
		}
		return null;
	}

	/* ------------------------------------------------------------------ */
	/* Documents (DocumentController)                                      */
	/* ------------------------------------------------------------------ */

	public function get_document( $document_id ) {
		return $this->request( 'GET', 'api/Document/get', array( 'document_id' => $document_id ) );
	}

	/** Creates or updates a document. Returns its id. */
	public function save_document( array $document ) {
		$result = $this->write( 'POST', 'api/Document/create', array(), $document );
		return isset( $result['id'] ) ? $result['id'] : ( isset( $document['document_id'] ) ? $document['document_id'] : null );
	}

	/**
	 * One page of documents of a type (DataTables request). Returns the "Data" rows.
	 */
	public function list_documents( $type, $start = 0, $length = 50 ) {
		$body = array(
			'Draw'                     => 1,
			'Start'                    => $start,
			'Length'                   => $length,
			'document_type'            => $type,
			'include_shipping_details' => true,
		);
		$result = $this->request( 'POST', 'api/Document/list', array(), $body );
		return isset( $result['Data'] ) ? (array) $result['Data'] : ( isset( $result['data'] ) ? (array) $result['data'] : array() );
	}

	/** Sets one document's status, e.g. "VOID". */
	public function set_document_status( $document_id, $status ) {
		$result = $this->optional(
			'document_status',
			'PATCH',
			'api/Document/status',
			array(),
			array(
				'document_id' => $document_id,
				'status'      => $status,
			)
		);
		if ( null !== $result ) {
			if ( is_array( $result ) && empty( $result['r'] ) ) {
				throw new SalenGo_WC_API_Exception( "SalenGo refused status {$status} for document {$document_id}" );
			}
			return $result;
		}
		return $this->document_action( $document_id, 'STATUS_' . $status );
	}

	/** Runs a document list action, e.g. "STATUS_VOID". */
	public function document_action( $document_id, $command ) {
		return $this->write(
			'POST',
			'api/Document/list/action',
			array(),
			array(
				'item_ids'   => array( $document_id ),
				'command'    => $command,
				'section'    => 'document',
				'is_confirm' => true,
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* Payments                                                            */
	/* ------------------------------------------------------------------ */

	public function save_payment( array $payment ) {
		return $this->write( 'POST', 'api/Payment/payment', array(), $payment );
	}

	/* ------------------------------------------------------------------ */
	/* Helpers                                                             */
	/* ------------------------------------------------------------------ */

	/** Rows of a select2 page ({ total, items }) or a plain list. */
	public static function items( $page ) {
		if ( isset( $page['items'] ) && is_array( $page['items'] ) ) {
			return $page['items'];
		}
		return is_array( $page ) ? $page : array();
	}

	public static function row_id( $row ) {
		foreach ( array( 'id', 'item_id', 'client_id', 'document_id', 'Id' ) as $key ) {
			if ( ! empty( $row[ $key ] ) ) {
				return (string) $row[ $key ];
			}
		}
		return null;
	}
}
