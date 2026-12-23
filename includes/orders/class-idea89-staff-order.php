<?php
/**
 * Staff order view: GET /idea89/staff/order?pass=...
 *
 * A team member in the IDEA89 dashboard opens an order a customer named in
 * chat. The dashboard fetches a two-minute signed pass from the IDEA89 API,
 * then calls this endpoint from the team member's own browser, so order data
 * travels store -> browser and never through IDEA89's servers.
 *
 * Every failure before the order lookup, and "no such order", answers with the
 * same 404 body so the endpoint cannot be used to probe. Only the rate limit
 * differs (429). The response is an allow-list: no email, names, addresses,
 * phone, payment data or order notes are ever read into it.
 *
 * Contract: docs/live-chat/staff-order-endpoint.md.
 *
 * @package Idea89
 */

defined( 'ABSPATH' ) || exit;

/**
 * Verifies the pass and builds the staff-shaped order.
 */
class Idea89_Staff_Order {

	const RATE_MAX    = 30;
	const RATE_PREFIX = 'idea89_so_';
	const AUDIENCE    = 'staff_order';
	const MAX_TTL     = 300;
	const MAX_HISTORY = 20;

	/**
	 * Order tracking toggle.
	 *
	 * @var Idea89_Order_Tracking_Config
	 */
	private $config;

	/**
	 * Holds the signing secret.
	 *
	 * @var Idea89_Personalization_Config
	 */
	private $personalization;

	/**
	 * Holds the API key.
	 *
	 * @var Idea89_Config
	 */
	private $plugin_config;

	/**
	 * Money, status and tracking formatting shared with the shopper payload.
	 *
	 * @var Idea89_Order_Sanitizer
	 */
	private $sanitizer;

	/**
	 * Store-wide throttle.
	 *
	 * @var Idea89_Guest_Rate_Limit
	 */
	private $rate_limit;

	/**
	 * Resolves an order number to a WC_Order or null.
	 *
	 * @var callable
	 */
	private $finder;

	/**
	 * Constructor.
	 *
	 * @param Idea89_Order_Tracking_Config  $config          Order tracking settings.
	 * @param Idea89_Personalization_Config $personalization Signing secret.
	 * @param Idea89_Config                 $plugin_config   API key.
	 * @param Idea89_Order_Sanitizer        $sanitizer       Formatting helpers.
	 * @param Idea89_Guest_Rate_Limit       $rate_limit      30/hour limiter, store-keyed.
	 * @param callable                      $finder          Order-number resolver.
	 */
	public function __construct(
		Idea89_Order_Tracking_Config $config,
		Idea89_Personalization_Config $personalization,
		Idea89_Config $plugin_config,
		Idea89_Order_Sanitizer $sanitizer,
		Idea89_Guest_Rate_Limit $rate_limit,
		$finder
	) {
		$this->config          = $config;
		$this->personalization = $personalization;
		$this->plugin_config   = $plugin_config;
		$this->sanitizer       = $sanitizer;
		$this->rate_limit      = $rate_limit;
		$this->finder          = $finder;
	}

	/**
	 * Answers the current request and stops.
	 *
	 * @return void
	 */
	public function handle() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		$origin = isset( $_SERVER['HTTP_ORIGIN'] ) ? trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_ORIGIN'] ) ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Authenticated by the signed pass itself, not a session.
		$pass = isset( $_GET['pass'] ) ? trim( sanitize_text_field( wp_unslash( $_GET['pass'] ) ) ) : '';

		$result = 'GET' === $method
			? $this->evaluate( $origin, $pass )
			: $this->not_found( null );

		foreach ( $result['headers'] as $name => $value ) {
			header( $name . ': ' . $value, true );
		}

		status_header( $result['status'] );
		echo wp_json_encode( $result['body'] );
		exit;
	}

	/**
	 * Runs every check in contract order and builds the response.
	 *
	 * Pure apart from the rate limiter and the order lookup, so tests drive it
	 * directly.
	 *
	 * @param string   $origin Request Origin header, '' when absent.
	 * @param string   $pass   The pass query parameter.
	 * @param int|null $now    Unix time, injectable for tests.
	 * @return array{status:int,body:array<string,mixed>,headers:array<string,string>}
	 */
	public function evaluate( $origin, $pass, $now = null ) {
		$now = null === $now ? time() : (int) $now;

		// 1. Feature on, secret and API key configured.
		$secret  = $this->personalization->get_signing_secret();
		$api_key = (string) $this->plugin_config->get_api_key();

		if ( ! $this->config->is_enabled() || '' === $secret || '' === $api_key ) {
			return $this->reject( null );
		}

		// 2. Exact-match Origin. A missing one fails.
		$allowed = $this->origin_allowed( $origin ) ? $origin : null;

		if ( null === $allowed ) {
			return $this->reject( null );
		}

		// 3 and 4. MAC, payload shape, claims.
		$payload = $this->verify_pass( (string) $pass, $secret, $api_key, $now );

		if ( null === $payload ) {
			return $this->reject( $allowed );
		}

		$order_ref = $payload['order_ref'];
		$member    = isset( $payload['member'] ) && is_string( $payload['member'] ) ? $payload['member'] : '';

		// 6. Counted on every request that got this far, store-wide.
		if ( ! $this->rate_limit->allow( $api_key ) ) {
			$retry = $this->rate_limit->retry_after( $api_key );
			$this->log( 'rate_limited', $order_ref, $member );

			return array(
				'status'  => 429,
				'body'    => array(
					'error'       => 'rate_limited',
					'retry_after' => $retry,
				),
				'headers' => $this->headers( $allowed, array( 'Retry-After' => (string) $retry ) ),
			);
		}

		$order = call_user_func( $this->finder, $order_ref );

		if ( ! $order instanceof WC_Order ) {
			$this->log( 'not_found', $order_ref, $member );

			return $this->not_found( $allowed );
		}

		$this->log( 'match', $order_ref, $member );

		return array(
			'status'  => 200,
			'body'    => array(
				'order' => $this->build(
					$order,
					isset( $payload['email_hash'] ) && is_string( $payload['email_hash'] ) ? $payload['email_hash'] : null,
					isset( $payload['ship_hash'] ) && is_string( $payload['ship_hash'] ) ? $payload['ship_hash'] : null
				),
			),
			'headers' => $this->headers( $allowed, array() ),
		);
	}

	/**
	 * Dashboard origins allowed to call this endpoint.
	 *
	 * @param string $origin Request Origin.
	 * @return bool
	 */
	private function origin_allowed( $origin ) {
		if ( '' === $origin ) {
			return false;
		}

		$allowed = array( 'https://app.idea89.com' );

		if ( $this->is_developer_mode() ) {
			$allowed[] = 'https://app.idea89.test';
			$allowed[] = 'http://localhost:3001';
		}

		return in_array( $origin, $allowed, true );
	}

	/**
	 * WordPress developer mode: a local/development environment or WP_DEBUG.
	 *
	 * @return bool
	 */
	private function is_developer_mode() {
		if ( function_exists( 'wp_get_environment_type' ) && in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) {
			return true;
		}

		return defined( 'WP_DEBUG' ) && WP_DEBUG;
	}

	/**
	 * Checks the MAC and the claims. Returns the payload, or null.
	 *
	 * @param string $pass    The pass.
	 * @param string $secret  Signing secret.
	 * @param string $api_key This store's API key.
	 * @param int    $now     Unix time.
	 * @return array<string,mixed>|null
	 */
	private function verify_pass( $pass, $secret, $api_key, $now ) {
		$parts = explode( '.', $pass );

		if ( 2 !== count( $parts ) || '' === $parts[0] || '' === $parts[1] ) {
			return null;
		}

		// Same format as Idea89_Identity_Token: the MAC covers the base64 text.
		$expected = rtrim( strtr( base64_encode( hash_hmac( 'sha256', $parts[0], $secret, true ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Token encoding, not obfuscation.

		if ( ! hash_equals( $expected, $parts[1] ) ) {
			return null;
		}

		$json = base64_decode( strtr( $parts[0], '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Token decoding, not obfuscation.

		if ( false === $json ) {
			return null;
		}

		$payload = json_decode( $json, true );

		if ( ! is_array( $payload ) ) {
			return null;
		}

		if ( ! isset( $payload['v'], $payload['aud'], $payload['store_ref'], $payload['exp'], $payload['iat'], $payload['order_ref'] ) ) {
			return null;
		}

		if ( 1 !== $payload['v'] || self::AUDIENCE !== $payload['aud'] ) {
			return null;
		}

		if ( ! is_string( $payload['store_ref'] ) || ! hash_equals( $api_key, $payload['store_ref'] ) ) {
			return null;
		}

		if ( ! is_int( $payload['exp'] ) || ! is_int( $payload['iat'] ) || $payload['exp'] <= $now || $payload['exp'] - $payload['iat'] > self::MAX_TTL ) {
			return null;
		}

		// 5. order_ref: a string of 1 to 32 characters.
		if ( ! is_string( $payload['order_ref'] ) || strlen( $payload['order_ref'] ) < 1 || strlen( $payload['order_ref'] ) > 32 ) {
			return null;
		}

		return $payload;
	}

	/**
	 * Builds the staff-shaped order. An allow-list: nothing personal is read.
	 *
	 * @param WC_Order    $order      The order.
	 * @param string|null $email_hash sha256 hex of the email the customer gave, or null.
	 * @param string|null $ship_hash  sha256 hex of the normalised postcode given, or null.
	 * @return array<string,mixed>
	 */
	private function build( $order, $email_hash, $ship_hash ) {
		$status   = (string) $order->get_status();
		$currency = (string) $order->get_currency();
		$discount = (float) $order->get_discount_total();
		$created  = $order->get_date_created();

		return array(
			'increment_id'       => (string) $order->get_order_number(),
			'status'             => Idea89_Order_Sanitizer::map_status( $status ),
			'status_label'       => $this->sanitizer->label_for( $status ),
			'placed_at'          => $this->iso( $created ),
			'currency'           => $currency,
			'subtotal_formatted' => $this->sanitizer->format_money( $order->get_subtotal(), $currency ),
			'shipping_formatted' => $this->sanitizer->format_money( $order->get_shipping_total(), $currency ),
			'discount_formatted' => $discount > 0 ? '-' . $this->sanitizer->format_money( $discount, $currency ) : null,
			'total_formatted'    => $this->sanitizer->format_money( $order->get_total(), $currency ),
			'shipping_method'    => (string) $order->get_shipping_method(),
			'items'              => $this->items( $order, $currency ),
			'tracking'           => $this->sanitizer->tracking_for( $order ),
			'history'            => $this->history( $order ),
			'email_match'        => $this->email_match( $order, $email_hash ),
			'ship_match'         => $this->ship_match( $order, $ship_hash ),
			'admin_url'          => $this->admin_url( $order ),
		);
	}

	/**
	 * Line items. WooCommerce stores one line per purchased product or
	 * variation, so there are no child lines to skip.
	 *
	 * @param WC_Order $order    The order.
	 * @param string   $currency Currency code.
	 * @return array<int,array<string,mixed>>
	 */
	private function items( $order, $currency ) {
		$out = array();

		foreach ( $order->get_items() as $item ) {
			$qty     = (int) $item->get_quantity();
			$product = $item->get_product();
			$visible = $product && 'publish' === $product->get_status();
			$image   = null;

			if ( $visible && $product->get_image_id() ) {
				$src   = wp_get_attachment_image_url( $product->get_image_id(), 'thumbnail' );
				$image = $src ? (string) $src : null;
			}

			$out[] = array(
				'name'                => (string) $item->get_name(),
				'sku'                 => $product ? (string) $product->get_sku() : '',
				'qty'                 => $qty,
				'price_formatted'     => $this->sanitizer->format_money( $qty > 0 ? (float) $item->get_subtotal() / $qty : 0, $currency ),
				'row_total_formatted' => $this->sanitizer->format_money( $item->get_subtotal(), $currency ),
				'product_id'          => (int) $item->get_product_id() > 0 ? (string) $item->get_product_id() : null,
				'url'                 => $visible ? (string) $product->get_permalink() : null,
				'image'               => $image,
			);
		}

		return $out;
	}

	/**
	 * Status changes only, oldest first. Order notes are read solely to pick
	 * out WooCommerce's own "status changed" lines; their text is never
	 * emitted, so private notes cannot leak.
	 *
	 * @param WC_Order $order The order.
	 * @return array<int,array<string,string>>
	 */
	private function history( $order ) {
		if ( ! function_exists( 'wc_get_order_notes' ) ) {
			return array();
		}

		$notes = wc_get_order_notes(
			array(
				'order_id' => $order->get_id(),
				'type'     => 'internal',
				'orderby'  => 'date_created',
				'order'    => 'ASC',
			)
		);

		// WooCommerce's own wording, translated the way this site shows it.
		/* translators: 1: old order status 2: new order status */
		$format  = __( 'Order status changed from %1$s to %2$s.', 'woocommerce' ); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- Matches WooCommerce's own system note.
		$pattern = '/^' . str_replace( array( preg_quote( '%1$s', '/' ), preg_quote( '%2$s', '/' ) ), array( '.+?', '(.+)' ), preg_quote( $format, '/' ) ) . '$/u';
		$out     = array();

		if ( ! is_array( $notes ) ) {
			$notes = array();
		}

		foreach ( $notes as $note ) {
			if ( ! is_object( $note ) || ! empty( $note->customer_note ) || 'system' !== ( isset( $note->added_by ) ? $note->added_by : '' ) ) {
				continue;
			}

			if ( ! preg_match( $pattern, trim( (string) $note->content ), $m ) ) {
				continue;
			}

			$out[] = array(
				'status_label' => trim( $m[1] ),
				'at'           => (string) $this->iso( isset( $note->date_created ) ? $note->date_created : null ),
			);
		}

		// Not every change leaves a note (the first status, or a change made in
		// code), so the list could stop short of where the order is now. The
		// current status closes it.
		$current = function_exists( 'wc_get_order_status_name' ) ? (string) wc_get_order_status_name( $order->get_status() ) : '';
		$latest  = empty( $out ) ? null : $out[ count( $out ) - 1 ]['status_label'];
		if ( '' !== $current && $current !== $latest ) {
			$out[] = array(
				'status_label' => $current,
				'at'           => (string) $this->iso( $order->get_date_modified() ),
			);
		}

		return array_slice( $out, -self::MAX_HISTORY );
	}

	/**
	 * Whether the order email matches the hash the customer's email produced.
	 *
	 * @param WC_Order    $order      The order.
	 * @param string|null $email_hash Expected sha256 hex.
	 * @return string yes|no|not_given
	 */
	private function email_match( $order, $email_hash ) {
		if ( null === $email_hash || '' === $email_hash ) {
			return 'not_given';
		}

		$actual = hash( 'sha256', strtolower( trim( (string) $order->get_billing_email() ) ) );

		return hash_equals( $actual, strtolower( $email_hash ) ) ? 'yes' : 'no';
	}

	/**
	 * Whether the shipping postcode matches the hash of the postcode given.
	 *
	 * @param WC_Order    $order     The order.
	 * @param string|null $ship_hash Expected sha256 hex of the normalised postcode.
	 * @return string yes|no|not_given
	 */
	private function ship_match( $order, $ship_hash ) {
		if ( null === $ship_hash || '' === $ship_hash || ! $order->has_shipping_address() ) {
			return 'not_given';
		}

		$postcode = preg_replace( '/[^A-Z0-9]/', '', strtoupper( (string) $order->get_shipping_postcode() ) );

		return hash_equals( hash( 'sha256', (string) $postcode ), strtolower( $ship_hash ) ) ? 'yes' : 'no';
	}

	/**
	 * Link to the order in the store admin, or null.
	 *
	 * @param WC_Order $order The order.
	 * @return string|null
	 */
	private function admin_url( $order ) {
		if ( ! method_exists( $order, 'get_edit_order_url' ) ) {
			return null;
		}

		$url = (string) $order->get_edit_order_url();

		return '' !== $url ? $url : null;
	}

	/**
	 * ISO 8601 UTC, or null.
	 *
	 * @param mixed $date A WC_DateTime or null.
	 * @return string|null
	 */
	private function iso( $date ) {
		if ( ! is_object( $date ) || ! method_exists( $date, 'getTimestamp' ) ) {
			return null;
		}

		return gmdate( 'c', (int) $date->getTimestamp() );
	}

	/**
	 * The one uniform failure, logged as rejected.
	 *
	 * @param string|null $allowed_origin Origin to echo in CORS, only when it passed.
	 * @return array{status:int,body:array<string,mixed>,headers:array<string,string>}
	 */
	private function reject( $allowed_origin ) {
		$this->log( 'rejected', '', '' );

		return $this->not_found( $allowed_origin );
	}

	/**
	 * The identical 404.
	 *
	 * @param string|null $allowed_origin Origin to echo in CORS, only when it passed.
	 * @return array{status:int,body:array<string,mixed>,headers:array<string,string>}
	 */
	private function not_found( $allowed_origin ) {
		return array(
			'status'  => 404,
			'body'    => array( 'error' => 'order_not_found' ),
			'headers' => $this->headers( $allowed_origin, array() ),
		);
	}

	/**
	 * Headers for every response.
	 *
	 * @param string|null          $allowed_origin Origin that passed check 2, or null.
	 * @param array<string,string> $extra          Extra headers.
	 * @return array<string,string>
	 */
	private function headers( $allowed_origin, $extra ) {
		$headers = array(
			'Cache-Control' => 'no-store',
			'Vary'          => 'Origin',
			'Content-Type'  => 'application/json; charset=utf-8',
		);

		if ( null !== $allowed_origin ) {
			$headers['Access-Control-Allow-Origin'] = $allowed_origin;
		}

		return array_merge( $headers, $extra );
	}

	/**
	 * One outcome line per request. Never the pass, hashes or order fields.
	 *
	 * @param string $outcome   match|not_found|rejected|rate_limited.
	 * @param string $order_ref Order reference from the pass.
	 * @param string $member    Team member id from the pass.
	 * @return void
	 */
	private function log( $outcome, $order_ref, $member ) {
		$order_ref = substr( preg_replace( '/[^A-Za-z0-9#_-]/', '', (string) $order_ref ), 0, 32 );
		$member    = substr( preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $member ), 0, 64 );

		/**
		 * Fires once per staff order request with its outcome.
		 *
		 * @param string $outcome   match|not_found|rejected|rate_limited.
		 * @param string $order_ref Sanitised order reference.
		 * @param string $member    Sanitised team member id.
		 */
		do_action( 'idea89_staff_order_outcome', $outcome, $order_ref, $member );

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			error_log( sprintf( 'idea89 staff order: %s order_ref=%s member=%s', $outcome, $order_ref, $member ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug-only outcome line.
		}
	}
}
