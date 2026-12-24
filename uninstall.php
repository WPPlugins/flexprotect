<?php
/**
 * Uninstall: remove plugin options. The hidden warranty product is left in
 * place deliberately — existing orders reference it, and deleting a product
 * that order lines point at breaks order screens.
 *
 * @package FlexProtect
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'flexprotect_settings' );
delete_option( 'flexprotect_warranty_product_id' );
