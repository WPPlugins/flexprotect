<?php
/**
 * FlexProtect Connect API client — key + HMAC v1 request signing.
 *
 * Signature scheme (CONNECT-API.md): hex HMAC-SHA256 over
 * "v1:{unix_ts}:{raw_body}" with the partner secret; empty body for GET.
 * Credentials live in wp_options and never reach the browser — every call
 * here is server-to-server.
 *
 * @package FlexProtect
 */

defined( 'ABSPATH' ) || exit;

class FlexProtect_API {

	/**
	 * @return array{base:string,key:string,secret:string,category:int,enabled:bool}
	 */
	public static function settings() {
		$o = get_option( 'flexprotect_settings', array() );
		return array(
			'base'     => untrailingslashit( $o['api_base'] ?? 'https://api.flexprotect.ai' ),
			'key'      => trim( $o['api_key'] ?? '' ),
			'secret'   => trim( $o['api_secret'] ?? '' ),
			'category' => (int) ( $o['default_category'] ?? 0 ),
			'enabled'  => ! empty( $o['enabled'] ),
		);
	}

	public static function configured() {
		$s = self::settings();
		return $s['enabled'] && $s['key'] && $s['secret'];
	}

	private static function headers( $body ) {
		$s  = self::settings();
		$ts = (string) time();
		$sig = hash_hmac( 'sha256', 'v1:' . $ts . ':' . $body, $s['secret'] );
		return array(
			'X-FlexProtect-Key'       => $s['key'],
			'X-FlexProtect-Timestamp' => $ts,
			'X-FlexProtect-Signature' => $sig,
			'Content-Type'            => 'application/json',
		);
	}

	/**
	 * Signed request. Returns decoded JSON array on 2xx, WP_Error otherwise.
	 *
	 * @param string     $method  GET|POST.
	 * @param string     $path    e.g. '/quotes'.
	 * @param array|null $payload JSON body for POST ({} when null).
	 */
	public static function request( $method, $path, $payload = null ) {
		$s = self::settings();
		if ( ! $s['key'] || ! $s['secret'] ) {
			return new WP_Error( 'flexprotect_unconfigured', 'FlexProtect API credentials are not configured.' );
		}
		$body = 'GET' === $method ? '' : wp_json_encode( null === $payload ? (object) array() : $payload );
		$args = array(
			'method'  => $method,
			'headers' => self::headers( $body ),
			'timeout' => 20,
		);
		if ( 'GET' !== $method ) {
			$args['body'] = $body;
		}
		$url = $s['base'] . '/api/connect/v1' . $path;
		$res = wp_remote_request( $url, $args );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = wp_remote_retrieve_response_code( $res );
		$json = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( $code < 200 || $code >= 300 ) {
			$msg = is_array( $json ) && ! empty( $json['error'] ) ? $json['error'] : 'HTTP ' . $code;
			return new WP_Error( 'flexprotect_http_' . $code, $msg, array( 'status' => $code ) );
		}
		return is_array( $json ) ? $json : array();
	}

	/**
	 * Plan options for (category, product price). Cached briefly so product
	 * page views don't call home every time; the recorded selection (not the
	 * cached quote) is always what settlement uses.
	 *
	 * @return array|WP_Error quote response.
	 */
	public static function quote( $category_id, $product_price, $product_ref = '' ) {
		$key    = 'flexprotect_q_' . md5( $category_id . '|' . $product_price );
		$cached = get_transient( $key );
		if ( false !== $cached ) {
			return $cached;
		}
		$res = self::request( 'POST', '/quotes', array(
			'product_price' => (float) $product_price,
			'category_id'   => (int) $category_id,
			'product_id'    => (string) $product_ref,
		) );
		if ( ! is_wp_error( $res ) ) {
			set_transient( $key, $res, 10 * MINUTE_IN_SECONDS );
		}
		return $res;
	}

	public static function select( $category_id, $term, $price, $product_price, $covered_sku, $product_ref ) {
		return self::request( 'POST', '/selections', array(
			'category_id'   => (int) $category_id,
			'term'          => (int) $term,
			'price'         => (float) $price,
			'product_price' => (float) $product_price,
			'covered_sku'   => (string) $covered_sku,
			'product_id'    => (string) $product_ref,
		) );
	}

	public static function post_order( $payload ) {
		return self::request( 'POST', '/orders', $payload );
	}

	public static function post_refund( $payload ) {
		return self::request( 'POST', '/refunds', $payload );
	}

	public static function cancel_order( $order_id ) {
		return self::request( 'POST', '/orders/' . rawurlencode( (string) $order_id ) . '/cancel', array() );
	}
}
