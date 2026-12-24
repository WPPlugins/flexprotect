=== FlexProtect ===
Contributors: scottdadams
Tags: warranty, product protection, extended warranty, woocommerce
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Offer product protection plans on your WooCommerce store. Quotes, contracts, and billing run on the FlexProtect platform, so the plugin stays thin.

== Description ==

FlexProtect lets WooCommerce merchants offer product protection plans on
eligible products. The plugin renders plan options on the product page, adds
the selected plan to the cart as its own line, and reports paid orders,
refunds, and cancellations to FlexProtect, which issues the service contract
and emails the customer.

All pricing and contract logic runs on the FlexProtect platform; the plugin
contains no rate tables and makes no pricing decisions.

Requires a FlexProtect merchant account. Credentials (API key and secret) are
issued during onboarding at https://flexprotect.ai.

= What the plugin does =

* Shows protection options on simple product pages (variable products: roadmap)
* Adds the selected plan to the cart, priced from your live FlexProtect quote
* Removes a plan automatically if the product it covers leaves the cart
* Reports paid orders so contracts issue, and refunds/cancellations so plans cancel
* Adds order notes for every sync, plus a manual "Resync with FlexProtect" order action

== External services ==

This plugin communicates with the FlexProtect API (api.flexprotect.ai) to
fetch plan pricing and to register orders, refunds, and cancellations for
orders that contain a protection plan. Order data sent includes line items
and the purchaser's name, email, phone, and addresses (required to issue the
service contract). See https://flexprotect.ai/privacy for the privacy policy
and https://flexprotect.ai/terms for terms.

== Installation ==

1. Install and activate the plugin.
2. Go to WooCommerce → FlexProtect and enter the API key and secret issued
   during onboarding.
3. Set your default FlexProtect category ID (from onboarding), or set one per
   product under Product data → Advanced.
4. Enable offers. Plans appear on eligible product pages.

== Frequently Asked Questions ==

= Do I need a FlexProtect account? =

Yes. The plugin is a client of the FlexProtect platform; without credentials
it does nothing.

= Which products get offers? =

Simple products with a FlexProtect category (default or per-product) and a
price inside the category's coverable range. Set the per-product category to
-1 to exclude a product.

== Changelog ==

= 0.1.0 =
* Initial release: product-page offers, cart integration, order/refund/cancel sync.
