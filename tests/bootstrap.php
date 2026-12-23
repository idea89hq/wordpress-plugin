<?php
/**
 * PHPUnit bootstrap. Brain Monkey stubs WordPress functions, so no WordPress
 * install is required to run these tests.
 */

require_once __DIR__ . '/../vendor/autoload.php';

define( 'IDEA89_TESTING', true );
define( 'ABSPATH', '/tmp/wordpress/' );
define( 'IDEA89_VERSION', '1.0.0' );
define( 'IDEA89_PLUGIN_FILE', __DIR__ . '/../idea89-assistant.php' );
define( 'IDEA89_PLUGIN_DIR', dirname( __DIR__ ) . '/' );
define( 'IDEA89_PLUGIN_URL', 'https://example.test/wp-content/plugins/idea89-assistant/' );

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public $code;
		public $message;
		public $data;
		public function __construct( $code = '', $message = '', $data = null ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}
		public function get_error_message() {
			return $this->message;
		}
		public function get_error_data() {
			return $this->data;
		}
	}
}

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}

if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}

if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}

/**
 * Minimal stand-ins for the WP REST API classes Task 6.5's checkout and ACP
 * feed routes use. Real WordPress supplies these; Brain Monkey stubs only
 * WordPress FUNCTIONS, not these classes, so both CheckoutRestTest.php and
 * AcpFeedTest.php need them declared once, here, rather than each declaring
 * their own and colliding with the other's declaration.
 */
if ( ! class_exists( 'WP_REST_Request' ) ) {
	class WP_REST_Request {
		/**
		 * @var array<string,string>
		 */
		private $headers = array();

		/**
		 * @var array<string,mixed>
		 */
		private $json_params = array();

		/**
		 * @var array<string,mixed>
		 */
		private $params = array();

		/**
		 * @param string $key   Header name, any case.
		 * @param string $value Header value.
		 * @return void
		 */
		public function set_header( $key, $value ) {
			$this->headers[ strtolower( (string) $key ) ] = (string) $value;
		}

		/**
		 * @param string $key Header name, any case.
		 * @return string|null
		 */
		public function get_header( $key ) {
			$key = strtolower( (string) $key );
			return isset( $this->headers[ $key ] ) ? $this->headers[ $key ] : null;
		}

		/**
		 * @param array<string,mixed> $params Decoded JSON body.
		 * @return void
		 */
		public function set_json_params( array $params ) {
			$this->json_params = $params;
		}

		/**
		 * @return array<string,mixed>
		 */
		public function get_json_params() {
			return $this->json_params;
		}

		/**
		 * @param string $key   Param name.
		 * @param mixed  $value Param value.
		 * @return void
		 */
		public function set_param( $key, $value ) {
			$this->params[ $key ] = $value;
		}

		/**
		 * @param string $key Param name.
		 * @return mixed
		 */
		public function get_param( $key ) {
			if ( array_key_exists( $key, $this->params ) ) {
				return $this->params[ $key ];
			}
			return isset( $this->json_params[ $key ] ) ? $this->json_params[ $key ] : null;
		}
	}
}

if ( ! class_exists( 'WP_REST_Response' ) ) {
	class WP_REST_Response {
		/**
		 * @var mixed
		 */
		public $data;

		/**
		 * @var int
		 */
		public $status;

		/**
		 * @var array<string,string>
		 */
		public $headers = array();

		/**
		 * @param mixed $data   Response body.
		 * @param int   $status HTTP status code.
		 */
		public function __construct( $data = null, $status = 200 ) {
			$this->data   = $data;
			$this->status = $status;
		}

		/**
		 * @return mixed
		 */
		public function get_data() {
			return $this->data;
		}

		/**
		 * @return int
		 */
		public function get_status() {
			return $this->status;
		}

		/**
		 * @param string $key   Header name.
		 * @param string $value Header value.
		 * @return void
		 */
		public function header( $key, $value ) {
			$this->headers[ $key ] = $value;
		}
	}
}

if ( ! class_exists( 'WP_REST_Server' ) ) {
	class WP_REST_Server {
		const READABLE = 'GET';
		const CREATABLE = 'POST';
	}
}

/**
 * Minimal stand-ins for the WooCommerce product API surface the serializer
 * touches. Not a mock framework: a plain object whose getters return whatever
 * the test set, so a test reads as data in, data out.
 */
class Fake_WC_Product {
	public $data = array();

	public function __construct( array $data = array() ) {
		$this->data = array_merge(
			array(
				'id'                    => 1,
				'type'                  => 'simple',
				'sku'                   => 'SKU-1',
				'name'                  => 'Test Product',
				'description'           => 'A long description.',
				'short_description'     => 'Short.',
				'price'                 => '19.99',
				'sale_price'            => '',
				'on_sale'               => false,
				'in_stock'              => true,
				'stock_quantity'        => 5,
				'permalink'             => 'https://shop.example.test/p/1',
				'image_id'              => 11,
				'average_rating'        => '4.5',
				'review_count'          => 3,
				'featured'              => false,
				'date_created'          => '2026-08-01',
				'total_sales'           => 12,
				'attributes'            => array(),
				'available_variations'  => array(),
				'parent_id'             => 0,
			),
			$data
		);
	}

	public function get_id() { return $this->data['id']; }
	public function get_type() { return $this->data['type']; }
	public function is_type( $type ) { return $this->data['type'] === $type; }
	public function get_parent_id() { return $this->data['parent_id']; }
	public function get_sku() { return $this->data['sku']; }
	public function get_name() { return $this->data['name']; }
	public function get_description() { return $this->data['description']; }
	public function get_short_description() { return $this->data['short_description']; }
	public function get_price() { return $this->data['price']; }
	public function get_sale_price() { return $this->data['sale_price']; }
	public function is_on_sale() { return $this->data['on_sale']; }
	public function is_in_stock() { return $this->data['in_stock']; }
	public function get_stock_quantity() { return $this->data['stock_quantity']; }
	public function get_permalink() { return $this->data['permalink']; }
	public function get_image_id() { return $this->data['image_id']; }
	public function get_average_rating() { return $this->data['average_rating']; }
	public function get_review_count() { return $this->data['review_count']; }
	public function is_featured() { return $this->data['featured']; }
	public function get_date_created() { return $this->data['date_created']; }
	public function get_total_sales() { return $this->data['total_sales']; }
	public function get_attributes() { return $this->data['attributes']; }
	public function get_available_variations() { return $this->data['available_variations']; }
}

/**
 * Configurable WC_Order stand-in, shared by OrderLookupStatusTest (id and
 * status only) and StaffOrderTest (the full read surface). Defined here, not
 * in either test, so load order cannot decide which shape a test gets.
 */
if ( ! class_exists( 'WC_Order' ) ) {
	class WC_Order {
		public $data = array();

		public function __construct( $id = 0, $status = 'processing', array $data = array() ) {
			$this->data = array_merge(
				array(
					'id'              => $id,
					'status'          => $status,
					'order_number'    => (string) $id,
					'currency'        => 'GBP',
					'subtotal'        => '30.00',
					'shipping_total'  => '4.50',
					'discount_total'  => '3.00',
					'total'           => '31.50',
					'shipping_method' => 'Royal Mail Tracked 48',
					'billing_email'   => 'jane@example.com',
					'shipping_postcode' => 'SW1A 1AA',
					'has_shipping'    => true,
					'date_created'    => null,
					'items'           => array(),
					'meta'            => array(),
					'edit_url'        => 'https://store.example/wp-admin/post.php?post=45&action=edit',
				),
				$data
			);
		}

		public function get_id() { return $this->data['id']; }
		public function get_order_number() { return $this->data['order_number']; }
		public function get_status() { return $this->data['status']; }
		public function get_currency() { return $this->data['currency']; }
		public function get_subtotal() { return $this->data['subtotal']; }
		public function get_shipping_total() { return $this->data['shipping_total']; }
		public function get_discount_total() { return $this->data['discount_total']; }
		public function get_total() { return $this->data['total']; }
		public function get_shipping_method() { return $this->data['shipping_method']; }
		public function get_billing_email() { return $this->data['billing_email']; }
		public function get_shipping_postcode() { return $this->data['shipping_postcode']; }
		public function has_shipping_address() { return $this->data['has_shipping']; }
		public function get_date_created() { return $this->data['date_created']; }
		public function get_date_modified() { return isset( $this->data['date_modified'] ) ? $this->data['date_modified'] : null; }
		public function get_items() { return $this->data['items']; }
		public function get_meta( $key, $single = true ) { return isset( $this->data['meta'][ $key ] ) ? $this->data['meta'][ $key ] : ''; }
		public function get_edit_order_url() { return $this->data['edit_url']; }
	}
}
