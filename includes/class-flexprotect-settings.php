<?php
/**
 * Settings page (WooCommerce → FlexProtect) + per-product category field.
 *
 * @package FlexProtect
 */

defined( 'ABSPATH' ) || exit;

class FlexProtect_Settings {

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		// Per-product FlexProtect category override (advanced tab).
		add_action( 'woocommerce_product_options_advanced', array( __CLASS__, 'product_field' ) );
		add_action( 'woocommerce_process_product_meta', array( __CLASS__, 'save_product_field' ) );
	}

	public static function menu() {
		add_submenu_page(
			'woocommerce',
			__( 'FlexProtect', 'flexprotect' ),
			__( 'FlexProtect', 'flexprotect' ),
			'manage_woocommerce',
			'flexprotect',
			array( __CLASS__, 'render' )
		);
	}

	public static function register() {
		register_setting( 'flexprotect', 'flexprotect_settings', array(
			'type'              => 'array',
			'sanitize_callback' => array( __CLASS__, 'sanitize' ),
		) );
	}

	public static function sanitize( $in ) {
		$in = is_array( $in ) ? $in : array();
		return array(
			'enabled'          => empty( $in['enabled'] ) ? 0 : 1,
			'api_base'         => esc_url_raw( $in['api_base'] ?? 'https://api.flexprotect.ai' ),
			'api_key'          => sanitize_text_field( $in['api_key'] ?? '' ),
			'api_secret'       => sanitize_text_field( $in['api_secret'] ?? '' ),
			'default_category' => absint( $in['default_category'] ?? 0 ),
		);
	}

	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$o = wp_parse_args( get_option( 'flexprotect_settings', array() ), array(
			'enabled'          => 0,
			'api_base'         => 'https://api.flexprotect.ai',
			'api_key'          => '',
			'api_secret'       => '',
			'default_category' => 0,
		) );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'FlexProtect Product Protection', 'flexprotect' ); ?></h1>
			<p><?php esc_html_e( 'Credentials are issued by FlexProtect during onboarding. Quotes, contracts, and billing run on the FlexProtect platform.', 'flexprotect' ); ?></p>
			<p>
				<?php
				printf(
					/* translators: 1: partner info URL, 2: merchant portal URL */
					wp_kses(
						__( 'New to FlexProtect? See <a href="%1$s" target="_blank" rel="noopener noreferrer">flexprotect.ai/platform</a> and email <a href="mailto:support@flexprotect.ai">support@flexprotect.ai</a> to get set up. Already onboarded? Your offers go live once you have accepted the reseller agreement and connected a settlement bank in the <a href="%2$s" target="_blank" rel="noopener noreferrer">FlexProtect merchant portal</a>.', 'flexprotect' ),
						array(
							'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ),
						)
					),
					'https://flexprotect.ai/platform',
					'https://flexprotect.ai/merchant/login-page'
				);
				?>
			</p>
			<form method="post" action="options.php">
				<?php settings_fields( 'flexprotect' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Enable offers', 'flexprotect' ); ?></th>
						<td><label><input type="checkbox" name="flexprotect_settings[enabled]" value="1" <?php checked( $o['enabled'], 1 ); ?> />
							<?php esc_html_e( 'Show protection plans on product pages', 'flexprotect' ); ?></label></td>
					</tr>
					<tr>
						<th scope="row"><label for="fp-base"><?php esc_html_e( 'API base URL', 'flexprotect' ); ?></label></th>
						<td><input id="fp-base" type="url" class="regular-text" name="flexprotect_settings[api_base]" value="<?php echo esc_attr( $o['api_base'] ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="fp-key"><?php esc_html_e( 'API key', 'flexprotect' ); ?></label></th>
						<td><input id="fp-key" type="text" class="regular-text" name="flexprotect_settings[api_key]" value="<?php echo esc_attr( $o['api_key'] ); ?>" autocomplete="off" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="fp-secret"><?php esc_html_e( 'API secret', 'flexprotect' ); ?></label></th>
						<td><input id="fp-secret" type="password" class="regular-text" name="flexprotect_settings[api_secret]" value="<?php echo esc_attr( $o['api_secret'] ); ?>" autocomplete="new-password" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="fp-cat"><?php esc_html_e( 'Default category ID', 'flexprotect' ); ?></label></th>
						<td>
							<input id="fp-cat" type="number" min="0" name="flexprotect_settings[default_category]" value="<?php echo esc_attr( $o['default_category'] ); ?>" />
							<p class="description"><?php esc_html_e( 'FlexProtect category id applied to products without a per-product override (set one under Product data → Advanced). 0 disables offers for unmapped products.', 'flexprotect' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	public static function product_field() {
		woocommerce_wp_text_input( array(
			'id'                => '_flexprotect_category_id',
			'label'             => __( 'FlexProtect category ID', 'flexprotect' ),
			'description'       => __( 'Overrides the default FlexProtect category for this product. 0 or empty uses the default; -1 disables the offer on this product.', 'flexprotect' ),
			'desc_tip'          => true,
			'type'              => 'number',
			'custom_attributes' => array( 'min' => '-1', 'step' => '1' ),
		) );
	}

	public static function save_product_field( $post_id ) {
		if ( isset( $_POST['_flexprotect_category_id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Woo verifies its own nonce before this hook.
			update_post_meta( $post_id, '_flexprotect_category_id',
				intval( wp_unslash( $_POST['_flexprotect_category_id'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		}
	}

	/**
	 * Effective FlexProtect category for a product: per-product override,
	 * else the default. -1 (explicit opt-out) and 0/unmapped both return 0.
	 */
	public static function category_for( $product_id ) {
		$meta = (int) get_post_meta( $product_id, '_flexprotect_category_id', true );
		if ( -1 === $meta ) {
			return 0;
		}
		if ( $meta > 0 ) {
			return $meta;
		}
		$s = FlexProtect_API::settings();
		return max( 0, $s['category'] );
	}
}
