<?php
/**
 * Product-page offer: plan radios inside the add-to-cart form, and the
 * server-side companion add that records the selection with FlexProtect.
 *
 * No JavaScript interception (the hard-won lesson from the Shopify embed):
 * the radios POST with the native add-to-cart form, and the
 * woocommerce_add_to_cart hook adds the protection line in the same request.
 *
 * @package FlexProtect
 */

defined( 'ABSPATH' ) || exit;

class FlexProtect_Offer {

	/** Re-entrancy guard: adding the warranty item re-fires the add hook. */
	private static $adding = false;

	public static function init() {
		add_action( 'woocommerce_before_add_to_cart_button', array( __CLASS__, 'render' ) );
		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'maybe_add_protection' ), 20, 6 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'styles' ) );
	}

	public static function styles() {
		if ( function_exists( 'is_product' ) && is_product() ) {
			wp_enqueue_style( 'flexprotect-offer',
				FLEXPROTECT_PLUGIN_URL . 'assets/offer.css', array(), FLEXPROTECT_VERSION );
		}
	}

	/**
	 * Quote the current product; returns [category_id, price, options[]] or
	 * null when no offer should render. Simple products only in v0.1 —
	 * variable products need per-variation pricing (roadmap).
	 */
	private static function offer_context( $product ) {
		if ( ! FlexProtect_API::configured() || ! $product || ! $product->is_type( 'simple' ) ) {
			return null;
		}
		$wid = (int) get_option( 'flexprotect_warranty_product_id', 0 );
		if ( $product->get_id() === $wid ) {
			return null;
		}
		$category = FlexProtect_Settings::category_for( $product->get_id() );
		$price    = (float) wc_get_price_to_display( $product );
		if ( $category <= 0 || $price <= 0 ) {
			return null;
		}
		$quote = FlexProtect_API::quote( $category, $price, flexprotect_product_ref( $product ) );
		if ( is_wp_error( $quote ) || empty( $quote['options'] ) || empty( $quote['activated'] ) ) {
			return null;
		}
		return array( 'category' => $category, 'price' => $price, 'options' => $quote['options'] );
	}

	public static function render() {
		global $product;
		$ctx = self::offer_context( $product );
		if ( ! $ctx ) {
			return;
		}
		wp_nonce_field( 'flexprotect_plan', 'flexprotect_nonce' );
		echo '<fieldset class="flexprotect-offer">';
		echo '<legend>' . esc_html__( 'Add product protection', 'flexprotect' ) . '</legend>';
		echo '<label class="flexprotect-option"><input type="radio" name="flexprotect_plan" value="" checked />';
		echo '<span class="fp-label">' . esc_html__( 'No protection', 'flexprotect' ) . '</span></label>';
		foreach ( $ctx['options'] as $opt ) {
			$term  = (int) ( $opt['term'] ?? 0 );
			$price = (float) ( $opt['price'] ?? 0 );
			if ( $term <= 0 || $price <= 0 ) {
				continue;
			}
			$label = ! empty( $opt['display_name'] )
				? $opt['display_name']
				/* translators: %d: number of years. */
				: sprintf( _n( '%d Year', '%d Years', $term, 'flexprotect' ), $term );
			$sub = $opt['display_label'] ?? '';
			echo '<label class="flexprotect-option">';
			echo '<input type="radio" name="flexprotect_plan" value="' . esc_attr( $term ) . '" />';
			echo '<span class="fp-label">' . esc_html( $label ) . ' — ' . wp_kses_post( wc_price( $price ) ) . '</span>';
			if ( $sub ) {
				echo '<span class="fp-sub">' . esc_html( $sub ) . '</span>';
			}
			echo '</label>';
		}
		echo '<p class="fp-fineprint">' . esc_html__( 'Coverage details and terms are emailed with your protection plan.', 'flexprotect' ) . '</p>';
		echo '</fieldset>';
	}

	/**
	 * woocommerce_add_to_cart: when the just-added product's form carried a
	 * plan selection, record the selection with FlexProtect (mints the offer
	 * token) and add the protection line referencing the covered cart item.
	 *
	 * The plan PRICE is never taken from the request — it is re-read from the
	 * server-side quote for the selected term, so a tampered form can change
	 * which plan, never what it costs.
	 */
	public static function maybe_add_protection( $cart_item_key, $product_id, $quantity, $variation_id, $variation, $cart_item_data ) {
		if ( self::$adding || ! FlexProtect_API::configured() ) {
			return;
		}
		if ( empty( $_POST['flexprotect_plan'] ) || empty( $_POST['flexprotect_nonce'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified below.
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['flexprotect_nonce'] ) ), 'flexprotect_plan' ) ) {
			return;
		}
		$term = absint( wp_unslash( $_POST['flexprotect_plan'] ) );
		$wid  = flexprotect_warranty_product_id();
		if ( ! $term || ! $wid || (int) $product_id === $wid ) {
			return;
		}
		$product = wc_get_product( $variation_id ? $variation_id : $product_id );
		$ctx     = self::offer_context( $product );
		if ( ! $ctx ) {
			return;
		}
		$chosen = null;
		foreach ( $ctx['options'] as $opt ) {
			if ( (int) ( $opt['term'] ?? 0 ) === $term ) {
				$chosen = $opt;
				break;
			}
		}
		if ( ! $chosen ) {
			return;
		}
		$ref = flexprotect_product_ref( $product );
		$sel = FlexProtect_API::select(
			$ctx['category'], $term, (float) $chosen['price'], $ctx['price'], $ref, $ref
		);
		if ( is_wp_error( $sel ) || empty( $sel['offer_token'] ) ) {
			wc_add_notice(
				__( 'The protection plan could not be added right now — your product is in the cart without it.', 'flexprotect' ),
				'notice'
			);
			return;
		}
		self::$adding = true;
		try {
			WC()->cart->add_to_cart( $wid, 1, 0, array(), array(
				'flexprotect' => array(
					'offer_token' => sanitize_text_field( $sel['offer_token'] ),
					'term'        => $term,
					'price'       => (float) $sel['price'],
					'covers_key'  => $cart_item_key,
					'covers_sku'  => $ref,
					'covers_name' => $product->get_name(),
				),
			) );
		} finally {
			self::$adding = false;
		}
	}
}
