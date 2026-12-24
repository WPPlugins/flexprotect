<?php
/**
 * Cart behavior for protection lines: dynamic price/name from the recorded
 * selection, orphan removal when the covered item leaves the cart, visible
 * item meta, and carrying the selection onto the order line.
 *
 * @package FlexProtect
 */

defined( 'ABSPATH' ) || exit;

class FlexProtect_Cart {

	public static function init() {
		add_action( 'woocommerce_before_calculate_totals', array( __CLASS__, 'price_and_prune' ), 20 );
		add_filter( 'woocommerce_get_item_data', array( __CLASS__, 'display_meta' ), 10, 2 );
		add_filter( 'woocommerce_cart_item_quantity', array( __CLASS__, 'lock_quantity' ), 10, 3 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'order_line_meta' ), 10, 4 );
	}

	/**
	 * Set each protection line's price and name from its recorded selection,
	 * and remove plans whose covered item is no longer in the cart (coverage
	 * for a product that won't be purchased must not survive to checkout —
	 * the backend would record it as an orphan and never issue it).
	 */
	public static function price_and_prune( $cart ) {
		if ( is_admin() && ! defined( 'DOING_AJAX' ) ) {
			return;
		}
		$orphans = array();
		foreach ( $cart->get_cart() as $key => $item ) {
			if ( empty( $item['flexprotect'] ) ) {
				continue;
			}
			$fp = $item['flexprotect'];
			$covered = $cart->get_cart_item( $fp['covers_key'] );
			if ( ! $covered || $covered['quantity'] < 1 ) {
				$orphans[] = $key;
				continue;
			}
			$item['data']->set_price( (float) $fp['price'] );
			$item['data']->set_name( sprintf(
				/* translators: %d: term in years. */
				__( '%d-Year Protection Plan', 'flexprotect' ),
				(int) $fp['term']
			) );
		}
		foreach ( $orphans as $key ) {
			$cart->remove_cart_item( $key );
			wc_add_notice( __( 'A protection plan was removed because the product it covers left the cart.', 'flexprotect' ), 'notice' );
		}
	}

	public static function display_meta( $data, $item ) {
		if ( ! empty( $item['flexprotect']['covers_name'] ) ) {
			$data[] = array(
				'key'   => __( 'Covers', 'flexprotect' ),
				'value' => wp_kses_post( $item['flexprotect']['covers_name'] ),
			);
		}
		return $data;
	}

	/** Protection lines are 1 per covered unit; quantity is not editable. */
	public static function lock_quantity( $qty_html, $key, $item ) {
		if ( ! empty( $item['flexprotect'] ) ) {
			return sprintf( '<span class="quantity">%d</span>', (int) $item['quantity'] );
		}
		return $qty_html;
	}

	/**
	 * Stamp order line items at checkout:
	 * - EVERY line gets its originating cart key (hidden `_fp_cart_key`), so
	 *   the order sync can resolve a plan's covered ORDER item from the cart
	 *   relationship recorded at add time.
	 * - Protection lines additionally carry the full selection (hidden
	 *   `_flexprotect`) and a shopper-visible "Covers" row.
	 */
	public static function order_line_meta( $item, $cart_item_key, $values, $order ) {
		$item->add_meta_data( '_fp_cart_key', $cart_item_key, true );
		if ( empty( $values['flexprotect'] ) ) {
			return;
		}
		$item->add_meta_data( '_flexprotect', wp_json_encode( $values['flexprotect'] ), true );
		$item->add_meta_data( __( 'Covers', 'flexprotect' ), $values['flexprotect']['covers_name'], true );
	}
}
