<?php
/**
 * Order lifecycle sync: paid orders, refunds, cancellations → Connect API.
 *
 * Paid = status processing/completed (covers gateways that skip
 * payment_complete, e.g. COD). Sync is guarded by order meta but the backend
 * ingest is idempotent per line, so re-sends are always safe — which is also
 * the retry story: the next status transition (or the manual order action)
 * simply posts again.
 *
 * @package FlexProtect
 */

defined( 'ABSPATH' ) || exit;

class FlexProtect_Orders {

	public static function init() {
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'sync_order' ) );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'sync_order' ) );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'sync_refund' ), 10, 2 );
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'sync_cancel' ) );
		add_filter( 'woocommerce_order_actions', array( __CLASS__, 'order_action' ) );
		add_action( 'woocommerce_order_action_flexprotect_resync', array( __CLASS__, 'force_sync' ) );
	}

	public static function order_action( $actions ) {
		$actions['flexprotect_resync'] = __( 'Resync with FlexProtect', 'flexprotect' );
		return $actions;
	}

	public static function force_sync( $order ) {
		$order->delete_meta_data( '_flexprotect_synced' );
		$order->save();
		self::sync_order( $order->get_id() );
	}

	/** True when any line on the order is a protection plan. */
	private static function has_protection( $order ) {
		foreach ( $order->get_items() as $item ) {
			if ( $item->get_meta( '_flexprotect' ) ) {
				return true;
			}
		}
		return false;
	}

	private static function address( $order, $type ) {
		$get = function ( $field ) use ( $order, $type ) {
			$method = "get_{$type}_{$field}";
			return is_callable( array( $order, $method ) ) ? $order->$method() : '';
		};
		$line1 = $get( 'address_1' );
		if ( ! $line1 && ! $get( 'city' ) ) {
			return null;
		}
		return array(
			'name'        => trim( $get( 'first_name' ) . ' ' . $get( 'last_name' ) ),
			'line1'       => $line1,
			'line2'       => $get( 'address_2' ),
			'city'        => $get( 'city' ),
			'state'       => $get( 'state' ),
			'postal_code' => $get( 'postcode' ),
			'country'     => $get( 'country' ),
		);
	}

	/** Build the Connect order payload from a WC_Order. */
	public static function build_payload( $order ) {
		$lines = array();
		$cart_key_to_item_id = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			$ck = $item->get_meta( '_fp_cart_key' );
			if ( $ck ) {
				$cart_key_to_item_id[ $ck ] = (string) $item_id;
			}
		}
		foreach ( $order->get_items() as $item_id => $item ) {
			$qty     = max( 1, (int) $item->get_quantity() );
			$product = $item->get_product();
			$line    = array(
				'line_id'    => (string) $item_id,
				'sku'        => $product ? flexprotect_product_ref( $product ) : '',
				'product_id' => $product ? (string) $product->get_id() : '',
				'title'      => $item->get_name(),
				'brand'      => '',
				// What the customer actually paid per unit (post-discount) —
				// the basis FlexProtect bands/percent-prices coverage on.
				'unit_price' => wc_format_decimal( (float) $item->get_total() / $qty, 2 ),
				'quantity'   => $qty,
			);
			$fp_raw = $item->get_meta( '_flexprotect' );
			if ( $fp_raw ) {
				$fp = json_decode( $fp_raw, true ) ?: array();
				$line['warranty'] = array(
					'offer_token'    => (string) ( $fp['offer_token'] ?? '' ),
					'term_years'     => (int) ( $fp['term'] ?? 0 ),
					'covers_line_id' => $cart_key_to_item_id[ $fp['covers_key'] ?? '' ] ?? '',
					'covers_sku'     => (string) ( $fp['covers_sku'] ?? '' ),
				);
			}
			$lines[] = $line;
		}
		$created = $order->get_date_created();
		return array(
			'order_id'         => (string) $order->get_id(),
			'order_number'     => '#' . $order->get_order_number(),
			'currency'         => $order->get_currency(),
			'placed_at'        => $created ? $created->date( 'Y-m-d\TH:i:s\Z' ) : '',
			'customer'         => array(
				'first_name' => $order->get_billing_first_name(),
				'last_name'  => $order->get_billing_last_name(),
				'email'      => $order->get_billing_email(),
				'phone'      => $order->get_billing_phone(),
			),
			'shipping_address' => self::address( $order, 'shipping' ) ?: self::address( $order, 'billing' ),
			'billing_address'  => self::address( $order, 'billing' ),
			'lines'            => $lines,
		);
	}

	public static function sync_order( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! FlexProtect_API::configured() ) {
			return;
		}
		if ( $order->get_meta( '_flexprotect_synced' ) || ! self::has_protection( $order ) ) {
			return;
		}
		$res = FlexProtect_API::post_order( self::build_payload( $order ) );
		if ( is_wp_error( $res ) ) {
			$order->add_order_note( sprintf(
				/* translators: %s: error message. */
				__( 'FlexProtect: order sync failed (%s). It will retry on the next status change, or use Order actions → Resync with FlexProtect.', 'flexprotect' ),
				$res->get_error_message()
			) );
			return;
		}
		$order->update_meta_data( '_flexprotect_synced', time() );
		$order->save();
		$order->add_order_note( sprintf(
			/* translators: %d: number of protection plans. */
			__( 'FlexProtect: %d protection plan(s) registered.', 'flexprotect' ),
			(int) ( $res['warranty_lines_processed'] ?? 0 )
		) );
	}

	public static function sync_refund( $order_id, $refund_id ) {
		$order  = wc_get_order( $order_id );
		$refund = wc_get_order( $refund_id );
		if ( ! $order || ! $refund || ! FlexProtect_API::configured() || ! self::has_protection( $order ) ) {
			return;
		}
		$lines = array();
		foreach ( $refund->get_items() as $ritem ) {
			$orig_id = (int) $ritem->get_meta( '_refunded_item_id' );
			if ( ! $orig_id ) {
				continue;
			}
			$product = $ritem->get_product();
			$lines[] = array(
				'line_id' => (string) $orig_id,
				'sku'     => $product ? flexprotect_product_ref( $product ) : '',
				'amount'  => wc_format_decimal( abs( (float) $ritem->get_total() ), 2 ),
			);
		}
		if ( ! $lines ) {
			return;
		}
		$res = FlexProtect_API::post_refund( array(
			'order_id' => (string) $order->get_id(),
			'lines'    => $lines,
		) );
		$order->add_order_note( is_wp_error( $res )
			/* translators: %s: error message. */
			? sprintf( __( 'FlexProtect: refund sync failed (%s).', 'flexprotect' ), $res->get_error_message() )
			/* translators: %d: matched contracts. */
			: sprintf( __( 'FlexProtect: refund processed (%d plan(s) affected).', 'flexprotect' ), (int) ( $res['contracts_matched'] ?? 0 ) )
		);
	}

	public static function sync_cancel( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! FlexProtect_API::configured() || ! self::has_protection( $order ) ) {
			return;
		}
		if ( ! $order->get_meta( '_flexprotect_synced' ) ) {
			return; // never reached FlexProtect — nothing to cancel.
		}
		$res = FlexProtect_API::cancel_order( (string) $order->get_id() );
		$order->add_order_note( is_wp_error( $res )
			/* translators: %s: error message. */
			? sprintf( __( 'FlexProtect: cancellation sync failed (%s).', 'flexprotect' ), $res->get_error_message() )
			/* translators: %d: matched contracts. */
			: sprintf( __( 'FlexProtect: cancellation processed (%d plan(s) affected).', 'flexprotect' ), (int) ( $res['contracts_matched'] ?? 0 ) )
		);
	}
}
