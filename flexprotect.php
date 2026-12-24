<?php
/**
 * Plugin Name: FlexProtect
 * Plugin URI:  https://flexprotect.ai
 * Description: Offer product protection plans on your WooCommerce store. Quotes, contracts, and billing run on the FlexProtect platform, so this plugin stays thin.
 * Version:     0.1.0
 * Author:      Flex Embedded
 * License:     GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: flexprotect
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 8.0
 *
 * Architecture (see flex-protect-api/docs/CONNECT-API.md): this plugin is a
 * thin client of the FlexProtect Connect REST API. It fetches plan options,
 * records the customer's selection (which mints a server-side offer token),
 * carries that token on a cart item, and posts paid orders / refunds /
 * cancellations back. No pricing or issuance logic lives in PHP.
 */

defined( 'ABSPATH' ) || exit;

define( 'FLEXPROTECT_VERSION', '0.1.0' );
define( 'FLEXPROTECT_PLUGIN_FILE', __FILE__ );
define( 'FLEXPROTECT_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'FLEXPROTECT_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

require_once FLEXPROTECT_PLUGIN_DIR . 'includes/class-flexprotect-api.php';
require_once FLEXPROTECT_PLUGIN_DIR . 'includes/class-flexprotect-settings.php';
require_once FLEXPROTECT_PLUGIN_DIR . 'includes/class-flexprotect-offer.php';
require_once FLEXPROTECT_PLUGIN_DIR . 'includes/class-flexprotect-cart.php';
require_once FLEXPROTECT_PLUGIN_DIR . 'includes/class-flexprotect-orders.php';

/**
 * The stable reference for "what was purchased on this line" — MUST produce
 * the same value at quote time (covered_sku) and in the order payload (sku),
 * because the FlexProtect backend joins the plan to the product it covers by
 * this string. SKU when set, deterministic fallback otherwise. Never contains
 * '/' (a backend reserved character).
 *
 * @param WC_Product $product Product (or variation) object.
 * @return string
 */
function flexprotect_product_ref( $product ) {
	$sku = $product ? $product->get_sku() : '';
	if ( $sku ) {
		return str_replace( '/', '-', $sku );
	}
	return $product ? 'wc-' . $product->get_id() : '';
}

/**
 * Lazily create (and self-heal) the hidden virtual product every protection
 * plan line rides on. Woo cart lines need a backing product; the real price
 * and name are set per-line from the recorded selection.
 *
 * @return int product id, 0 on failure.
 */
function flexprotect_warranty_product_id() {
	$pid  = (int) get_option( 'flexprotect_warranty_product_id', 0 );
	$prod = $pid ? wc_get_product( $pid ) : false;
	if ( $prod && 'publish' === $prod->get_status() ) {
		return $pid;
	}
	$product = new WC_Product_Simple();
	$product->set_name( __( 'Product Protection Plan', 'flexprotect' ) );
	$product->set_status( 'publish' );
	$product->set_catalog_visibility( 'hidden' );
	$product->set_virtual( true );
	$product->set_regular_price( '0' );
	$product->set_sold_individually( false );
	$product->set_reviews_allowed( false );
	$pid = $product->save();
	if ( $pid ) {
		update_option( 'flexprotect_warranty_product_id', $pid );
	}
	return (int) $pid;
}

register_activation_hook( __FILE__, function () {
	if ( class_exists( 'WC_Product_Simple' ) ) {
		flexprotect_warranty_product_id();
	}
} );

// Declare HPOS (custom order tables) compatibility — we only use CRUD APIs.
add_action( 'before_woocommerce_init', function () {
	if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
			'custom_order_tables', __FILE__, true
		);
	}
} );

add_action( 'plugins_loaded', function () {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', function () {
			echo '<div class="notice notice-error"><p>' .
				esc_html__( 'FlexProtect requires WooCommerce to be installed and active.', 'flexprotect' ) .
				'</p></div>';
		} );
		return;
	}
	FlexProtect_Settings::init();
	FlexProtect_Offer::init();
	FlexProtect_Cart::init();
	FlexProtect_Orders::init();
} );
