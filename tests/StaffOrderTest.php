<?php

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;

require_once IDEA89_PLUGIN_DIR . 'includes/orders/class-idea89-guest-rate-limit.php';
require_once IDEA89_PLUGIN_DIR . 'includes/orders/class-idea89-tracking-url-resolver.php';
require_once IDEA89_PLUGIN_DIR . 'includes/orders/class-idea89-order-sanitizer.php';
require_once IDEA89_PLUGIN_DIR . 'includes/orders/class-idea89-order-tracking-config.php';
require_once IDEA89_PLUGIN_DIR . 'includes/personalization/class-idea89-personalization-config.php';
require_once IDEA89_PLUGIN_DIR . 'includes/class-idea89-config.php';
require_once IDEA89_PLUGIN_DIR . 'includes/orders/class-idea89-staff-order.php';
require_once IDEA89_PLUGIN_DIR . 'includes/orders/class-idea89-order-endpoints.php';

/**
 * Staff order endpoint: pass verification, uniform failures, rate limit,
 * and the shape and privacy of a good response.
 */
class StaffOrderTest extends TestCase {

	const SECRET  = 'test-signing-secret';
	const API_KEY = 'idea89_live_key_123';
	const ORIGIN  = 'https://app.idea89.com';
	const NOW     = 1766400000;

	/**
	 * Fake transient store.
	 *
	 * @var array<string,array{0:mixed,1:int}>
	 */
	private $transients = array();

	/**
	 * Options the config classes read.
	 *
	 * @var array<string,mixed>
	 */
	private $options = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		if ( ! defined( 'AUTH_SALT' ) ) {
			define( 'AUTH_SALT', 'test-salt-do-not-use-in-production' );
		}

		$this->transients = array();
		$this->options    = array(
			'idea89_order_tracking_enabled' => true,
			'idea89_personalization_secret' => self::SECRET,
			'idea89_api_key'                => self::API_KEY,
		);

		$transients = &$this->transients;
		$options    = &$this->options;

		Functions\when( 'get_option' )->alias(
			function ( $name, $default = false ) use ( &$options, &$transients ) {
				if ( 0 === strpos( $name, '_transient_timeout_' ) ) {
					$key = substr( $name, strlen( '_transient_timeout_' ) );
					return isset( $transients[ $key ] ) ? $transients[ $key ][1] : $default;
				}
				return array_key_exists( $name, $options ) ? $options[ $name ] : $default;
			}
		);
		Functions\when( 'get_transient' )->alias(
			function ( $key ) use ( &$transients ) {
				return isset( $transients[ $key ] ) ? $transients[ $key ][0] : false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			function ( $key, $value, $ttl ) use ( &$transients ) {
				$transients[ $key ] = array( $value, time() + $ttl );
				return true;
			}
		);
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_get_environment_type' )->justReturn( 'production' );
		Functions\when( 'do_action' )->justReturn( null );
		Functions\when( 'wc_price' )->alias(
			function ( $amount, $args = array() ) {
				return '<span>&pound;' . number_format( (float) $amount, 2 ) . '</span>';
			}
		);
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
		Functions\when( 'wc_get_order_statuses' )->justReturn( array( 'wc-processing' => 'Processing', 'wc-completed' => 'Completed' ) );
		Functions\when( '__' )->returnArg( 1 );
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'wp_get_attachment_image_url' )->justReturn( 'https://store.example/img/lav.jpg' );
		Functions\when( 'esc_url_raw' )->returnArg( 1 );
		Functions\when( 'wc_get_order_notes' )->justReturn( array() );
		// No status name by default, so tests that only look at notes see only notes.
		Functions\when( 'wc_get_order_status_name' )->justReturn( '' );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/* ---------------- helpers ---------------- */

	private function b64( $raw ) {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' );
	}

	private function pass( array $override = array(), $secret = self::SECRET ) {
		$payload = array_merge(
			array(
				'v'          => 1,
				'aud'        => 'staff_order',
				'store_ref'  => self::API_KEY,
				'order_ref'  => '100000023',
				'email_hash' => null,
				'ship_hash'  => null,
				'member'     => 'tm_1',
				'iat'        => self::NOW,
				'exp'        => self::NOW + 120,
			),
			$override
		);
		$b64 = $this->b64( json_encode( $payload ) );

		return $b64 . '.' . $this->b64( hash_hmac( 'sha256', $b64, $secret, true ) );
	}

	private function order( array $data = array() ) {
		$item = new class() {
			public function get_quantity() { return 2; }
			public function get_name() { return 'Lavender candle'; }
			public function get_subtotal() { return '30.00'; }
			public function get_product_id() { return 123; }
			public function get_product() {
				return new class() {
					public function get_status() { return 'publish'; }
					public function get_sku() { return 'CAN-LAV'; }
					public function get_image_id() { return 11; }
					public function get_permalink() { return 'https://store.example/lavender-candle'; }
				};
			}
		};

		return new WC_Order(
			45,
			'processing',
			array_merge(
				array(
					'order_number' => '100000023',
					'items'        => array( $item ),
					'date_created' => new DateTime( '2026-12-01T10:20:30+00:00' ),
				),
				$data
			)
		);
	}

	private function staff( $order = null, $limit = 30 ) {
		$order     = null === $order ? $this->order() : $order;
		$finder    = function ( $number ) use ( $order ) {
			return '100000023' === $number ? $order : null;
		};
		$sanitizer = new Idea89_Order_Sanitizer( new Idea89_Tracking_Url_Resolver() );

		return new Idea89_Staff_Order(
			new Idea89_Order_Tracking_Config(),
			new Idea89_Personalization_Config(),
			new Idea89_Config(),
			$sanitizer,
			new Idea89_Guest_Rate_Limit( $limit, HOUR_IN_SECONDS, Idea89_Staff_Order::RATE_PREFIX ),
			$finder
		);
	}

	private function run_good( array $override = array(), $order = null ) {
		return $this->staff( $order )->evaluate( self::ORIGIN, $this->pass( $override ), self::NOW + 10 );
	}

	/* ---------------- uniform 404 ---------------- */

	public function test_every_rejection_returns_the_identical_404_body() {
		$staff = $this->staff();
		$now   = self::NOW + 10;

		$cases = array(
			'bad mac'         => array( self::ORIGIN, $this->pass( array(), 'wrong-secret' ) ),
			'expired'         => array( self::ORIGIN, $this->pass( array( 'iat' => self::NOW - 500, 'exp' => self::NOW - 380 ) ) ),
			'wrong aud'       => array( self::ORIGIN, $this->pass( array( 'aud' => 'something_else' ) ) ),
			'wrong store_ref' => array( self::ORIGIN, $this->pass( array( 'store_ref' => 'someone_elses_key' ) ) ),
			'missing origin'  => array( '', $this->pass() ),
			'wrong origin'    => array( 'https://evil.example', $this->pass() ),
			'dev origin live' => array( 'http://localhost:3001', $this->pass() ),
			'not found'       => array( self::ORIGIN, $this->pass( array( 'order_ref' => '999' ) ) ),
			'garbage pass'    => array( self::ORIGIN, 'nonsense' ),
			'ttl too long'    => array( self::ORIGIN, $this->pass( array( 'exp' => self::NOW + 400 ) ) ),
			'order_ref empty' => array( self::ORIGIN, $this->pass( array( 'order_ref' => '' ) ) ),
			'order_ref long'  => array( self::ORIGIN, $this->pass( array( 'order_ref' => str_repeat( '1', 33 ) ) ) ),
		);

		foreach ( $cases as $name => $case ) {
			$result = $staff->evaluate( $case[0], $case[1], $now );

			$this->assertSame( 404, $result['status'], $name );
			$this->assertSame( '{"error":"order_not_found"}', json_encode( $result['body'] ), $name );
		}
	}

	public function test_disabled_feature_or_missing_secret_or_key_is_the_same_404() {
		foreach ( array( 'idea89_order_tracking_enabled', 'idea89_personalization_secret', 'idea89_api_key' ) as $name ) {
			$saved               = $this->options[ $name ];
			$this->options[ $name ] = false === $saved || true === $saved ? false : '';

			$result = $this->staff()->evaluate( self::ORIGIN, $this->pass(), self::NOW + 10 );

			$this->assertSame( 404, $result['status'], $name );
			$this->assertSame( array( 'error' => 'order_not_found' ), $result['body'], $name );

			$this->options[ $name ] = $saved;
		}
	}

	public function test_dev_origins_only_in_developer_mode() {
		Functions\when( 'wp_get_environment_type' )->justReturn( 'local' );

		foreach ( array( 'https://app.idea89.test', 'http://localhost:3001' ) as $origin ) {
			$result = $this->staff()->evaluate( $origin, $this->pass(), self::NOW + 10 );
			$this->assertSame( 200, $result['status'], $origin );
			$this->assertSame( $origin, $result['headers']['Access-Control-Allow-Origin'] );
		}
	}

	/* ---------------- headers ---------------- */

	public function test_headers_on_success_and_cors_only_when_origin_passed() {
		$ok = $this->run_good();

		$this->assertSame( 'no-store', $ok['headers']['Cache-Control'] );
		$this->assertSame( 'Origin', $ok['headers']['Vary'] );
		$this->assertSame( self::ORIGIN, $ok['headers']['Access-Control-Allow-Origin'] );
		$this->assertArrayNotHasKey( 'Access-Control-Allow-Credentials', $ok['headers'] );

		$bad = $this->staff()->evaluate( 'https://evil.example', $this->pass(), self::NOW + 10 );
		$this->assertArrayNotHasKey( 'Access-Control-Allow-Origin', $bad['headers'] );
		$this->assertSame( 'no-store', $bad['headers']['Cache-Control'] );
		$this->assertSame( 'Origin', $bad['headers']['Vary'] );

		$none = $this->staff()->evaluate( '', $this->pass(), self::NOW + 10 );
		$this->assertArrayNotHasKey( 'Access-Control-Allow-Origin', $none['headers'] );
	}

	/* ---------------- rate limit ---------------- */

	public function test_rate_limit_returns_429_after_30_and_counts_not_found_too() {
		$staff = $this->staff();

		for ( $i = 0; $i < 30; $i++ ) {
			$ref    = 0 === $i % 2 ? '100000023' : '999';
			$result = $staff->evaluate( self::ORIGIN, $this->pass( array( 'order_ref' => $ref ) ), self::NOW + 10 );
			$this->assertContains( $result['status'], array( 200, 404 ), "request $i" );
		}

		$result = $staff->evaluate( self::ORIGIN, $this->pass(), self::NOW + 10 );

		$this->assertSame( 429, $result['status'] );
		$this->assertSame( 'rate_limited', $result['body']['error'] );
		$this->assertGreaterThan( 0, $result['body']['retry_after'] );
		$this->assertSame( (string) $result['body']['retry_after'], $result['headers']['Retry-After'] );
		$this->assertSame( self::ORIGIN, $result['headers']['Access-Control-Allow-Origin'] );
	}

	public function test_rejected_requests_do_not_spend_the_rate_limit() {
		$staff = $this->staff();

		for ( $i = 0; $i < 40; $i++ ) {
			$staff->evaluate( self::ORIGIN, $this->pass( array(), 'wrong' ), self::NOW + 10 );
		}

		$this->assertSame( 200, $staff->evaluate( self::ORIGIN, $this->pass(), self::NOW + 10 )['status'] );
	}

	public function test_the_limit_is_per_store_not_per_ip() {
		$_SERVER['REMOTE_ADDR'] = '203.0.113.1';
		$staff                  = $this->staff();
		for ( $i = 0; $i < 30; $i++ ) {
			$staff->evaluate( self::ORIGIN, $this->pass(), self::NOW + 10 );
		}
		$_SERVER['REMOTE_ADDR'] = '203.0.113.99';

		$this->assertSame( 429, $staff->evaluate( self::ORIGIN, $this->pass(), self::NOW + 10 )['status'] );
		unset( $_SERVER['REMOTE_ADDR'] );
	}

	/* ---------------- good response ---------------- */

	public function test_a_good_pass_returns_the_contract_shape() {
		$result = $this->run_good();
		$o      = $result['body']['order'];

		$this->assertSame( 200, $result['status'] );
		$this->assertSame( '100000023', $o['increment_id'] );
		$this->assertSame( 'processing', $o['status'] );
		$this->assertSame( 'Processing', $o['status_label'] );
		$this->assertSame( '2026-12-01T10:20:30+00:00', $o['placed_at'] );
		$this->assertSame( 'GBP', $o['currency'] );
		$this->assertSame( '£30.00', $o['subtotal_formatted'] );
		$this->assertSame( '£4.50', $o['shipping_formatted'] );
		$this->assertSame( '-£3.00', $o['discount_formatted'] );
		$this->assertSame( '£31.50', $o['total_formatted'] );
		$this->assertSame( 'Royal Mail Tracked 48', $o['shipping_method'] );
		$this->assertSame(
			array(
				'name'                => 'Lavender candle',
				'sku'                 => 'CAN-LAV',
				'qty'                 => 2,
				'price_formatted'     => '£15.00',
				'row_total_formatted' => '£30.00',
				'product_id'          => '123',
				'url'                 => 'https://store.example/lavender-candle',
				'image'               => 'https://store.example/img/lav.jpg',
			),
			$o['items'][0]
		);
		$this->assertSame( array(), $o['tracking'] );
		$this->assertSame( array(), $o['history'] );
		$this->assertSame( 'https://store.example/wp-admin/post.php?post=45&action=edit', $o['admin_url'] );
	}

	public function test_no_discount_gives_null() {
		$o = $this->run_good( array(), $this->order( array( 'discount_total' => '0.00' ) ) )['body']['order'];

		$this->assertNull( $o['discount_formatted'] );
	}

	public function test_email_match_yes_no_not_given() {
		$yes = hash( 'sha256', 'jane@example.com' );
		$no  = hash( 'sha256', 'other@example.com' );

		$this->assertSame( 'yes', $this->run_good( array( 'email_hash' => $yes ) )['body']['order']['email_match'] );
		$this->assertSame( 'no', $this->run_good( array( 'email_hash' => $no ) )['body']['order']['email_match'] );
		$this->assertSame( 'not_given', $this->run_good( array( 'email_hash' => null ) )['body']['order']['email_match'] );
	}

	public function test_email_match_ignores_case_and_whitespace_on_the_order_side() {
		$order = $this->order( array( 'billing_email' => '  Jane@Example.COM ' ) );

		$this->assertSame( 'yes', $this->run_good( array( 'email_hash' => hash( 'sha256', 'jane@example.com' ) ), $order )['body']['order']['email_match'] );
	}

	public function test_ship_match_yes_no_not_given() {
		$yes = hash( 'sha256', 'SW1A1AA' );
		$no  = hash( 'sha256', 'M11AA' );

		$this->assertSame( 'yes', $this->run_good( array( 'ship_hash' => $yes ) )['body']['order']['ship_match'] );
		$this->assertSame( 'no', $this->run_good( array( 'ship_hash' => $no ) )['body']['order']['ship_match'] );
		$this->assertSame( 'not_given', $this->run_good( array( 'ship_hash' => null ) )['body']['order']['ship_match'] );
		$this->assertSame(
			'not_given',
			$this->run_good( array( 'ship_hash' => $yes ), $this->order( array( 'has_shipping' => false ) ) )['body']['order']['ship_match']
		);
	}

	public function test_history_keeps_status_changes_only_and_never_note_text() {
		Functions\when( 'wc_get_order_notes' )->justReturn(
			array(
				(object) array( 'content' => 'Order status changed from Pending payment to Processing.', 'added_by' => 'system', 'customer_note' => false, 'date_created' => new DateTime( '2026-12-01T10:20:30+00:00' ) ),
				(object) array( 'content' => 'Customer rang: SECRET-PRIVATE-NOTE', 'added_by' => 'jo', 'customer_note' => false, 'date_created' => new DateTime( '2026-12-01T11:00:00+00:00' ) ),
				(object) array( 'content' => 'Order status changed from Processing to Completed. SECRET-TAIL', 'added_by' => 'system', 'customer_note' => false, 'date_created' => new DateTime( '2026-12-02T09:00:00+00:00' ) ),
				(object) array( 'content' => 'Order status changed from Processing to Completed.', 'added_by' => 'jo', 'customer_note' => false, 'date_created' => new DateTime( '2026-12-02T09:30:00+00:00' ) ),
			)
		);

		$result = $this->run_good();

		$this->assertSame(
			array( array( 'status_label' => 'Processing', 'at' => '2026-12-01T10:20:30+00:00' ) ),
			$result['body']['order']['history']
		);
		$this->assertStringNotContainsString( 'SECRET', json_encode( $result['body'] ) );
	}

	public function test_history_ends_at_the_current_status_when_no_note_was_left_for_it() {
		Functions\when( 'wc_get_order_status_name' )->alias(
			function ( $status ) {
				return 'completed' === $status ? 'Completed' : ucfirst( $status );
			}
		);
		Functions\when( 'wc_get_order_notes' )->justReturn(
			array(
				(object) array( 'content' => 'Order status changed from Pending payment to Processing.', 'added_by' => 'system', 'customer_note' => false, 'date_created' => new DateTime( '2026-12-01T10:20:30+00:00' ) ),
			)
		);
		$order = $this->order( array( 'status' => 'completed', 'date_modified' => new DateTime( '2026-12-04T08:00:00+00:00' ) ) );

		$history = $this->run_good( array(), $order )['body']['order']['history'];

		$this->assertSame(
			array(
				array( 'status_label' => 'Processing', 'at' => '2026-12-01T10:20:30+00:00' ),
				array( 'status_label' => 'Completed', 'at' => '2026-12-04T08:00:00+00:00' ),
			),
			$history
		);
	}

	public function test_history_does_not_repeat_the_current_status() {
		Functions\when( 'wc_get_order_status_name' )->justReturn( 'Processing' );
		Functions\when( 'wc_get_order_notes' )->justReturn(
			array(
				(object) array( 'content' => 'Order status changed from Pending payment to Processing.', 'added_by' => 'system', 'customer_note' => false, 'date_created' => new DateTime( '2026-12-01T10:20:30+00:00' ) ),
			)
		);

		$this->assertCount( 1, $this->run_good()['body']['order']['history'] );
	}

	public function test_history_is_capped_at_20() {
		$notes = array();
		for ( $i = 0; $i < 30; $i++ ) {
			$notes[] = (object) array( 'content' => 'Order status changed from A to S' . $i . '.', 'added_by' => 'system', 'customer_note' => false, 'date_created' => new DateTime( '2026-12-01T10:00:00+00:00' ) );
		}
		Functions\when( 'wc_get_order_notes' )->justReturn( $notes );

		$history = $this->run_good()['body']['order']['history'];

		$this->assertCount( 20, $history );
		$this->assertSame( 'S29', $history[19]['status_label'] );
	}

	public function test_response_contains_no_personal_or_payment_keys_or_values() {
		$order = $this->order(
			array(
				'billing_email'     => 'jane@example.com',
				'shipping_postcode' => 'SW1A 1AA',
			)
		);
		$order->data['billing_phone']     = '07700900123';
		$order->data['billing_first_name'] = 'Jane';
		$order->data['payment_method']    = 'stripe';

		$json = json_encode( $this->run_good( array( 'email_hash' => hash( 'sha256', 'jane@example.com' ) ), $order )['body'] );

		foreach ( array( 'jane@example.com', 'SW1A', 'sw1a', '07700900123', 'Jane', 'stripe' ) as $needle ) {
			$this->assertStringNotContainsString( $needle, $json, $needle );
		}

		foreach ( array( 'email"', 'phone', 'address', 'first_name', 'last_name', 'billing', 'payment', 'postcode', 'note' ) as $key ) {
			$this->assertStringNotContainsString( '"' . $key, $json, $key );
		}
	}

	public function test_the_router_knows_the_staff_route() {
		$this->assertSame( 'staff/order', Idea89_Order_Endpoints::route_from_request( 'idea89/staff/order' ) );
		$this->assertSame( 'staff/order', Idea89_Order_Endpoints::route_from_request( '/idea89/staff/order/' ) );
	}

	public function test_nothing_is_logged_with_the_pass_hashes_or_order_fields() {
		$logged = array();
		Functions\when( 'do_action' )->alias(
			function () use ( &$logged ) {
				$logged[] = func_get_args();
			}
		);

		$hash = hash( 'sha256', 'jane@example.com' );
		$pass = $this->pass( array( 'email_hash' => $hash ) );
		$this->staff()->evaluate( self::ORIGIN, $pass, self::NOW + 10 );

		$this->assertCount( 1, $logged );
		$this->assertSame( array( 'idea89_staff_order_outcome', 'match', '100000023', 'tm_1' ), $logged[0] );
		$this->assertStringNotContainsString( $pass, json_encode( $logged ) );
		$this->assertStringNotContainsString( $hash, json_encode( $logged ) );
	}
}
