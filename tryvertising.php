<?php
/**
 * Plugin Name:       Tryvertising
 * Description:       Let customers order product samples before buying the full version, with tiered free-then-paid samples, automatic sample credit on completed sample orders, a sample-to-full conversion report, and swatch packs. Classic cart and checkout only.
 * Version:           1.0.3
 * Author:            Pieter Lombard
 * Author URI:        https://profiles.wordpress.org/zentraglow/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       tryvertising
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 8.8
 * WC tested up to:   11.2.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'TRYV_VERSION', '1.0.3' );

/**
 * WC tested up to: 11.2.1 is the WooCommerce version v1.0.2 was
 * tested against (classic cart/checkout, Storefront theme).
 * It is NOT a claim of block-theme or block-checkout support:
 * this plugin is classic-forms only, and declares cart/checkout
 * blocks incompatible.
 */
define( 'TRYV_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'TRYV_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

/** Sample credit expiry, in days. Fixed in v1, per the selection brief. */
define( 'TRYV_CREDIT_EXPIRY_DAYS', 30 );

/**
 * Declare WooCommerce HPOS compatibility.
 *
 * The plugin reads and writes order data through wc_get_orders(),
 * WC_Order and WC_Coupon objects, never through direct order-table SQL,
 * so it does not depend on the legacy posts table for orders.
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			// Classic add-to-cart forms only; no cart/checkout block support in v1.
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, false );
		}
	}
);

require_once TRYV_PLUGIN_DIR . 'includes/settings.php';
require_once TRYV_PLUGIN_DIR . 'includes/product.php';
require_once TRYV_PLUGIN_DIR . 'includes/cart.php';
require_once TRYV_PLUGIN_DIR . 'includes/credit-report.php';

/**
 * Register hooks only when WooCommerce is actually active.
 *
 * If WooCommerce is missing, show one admin notice and register nothing
 * else, so the plugin can never half-run on a non-WooCommerce site.
 */
add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				function () {
					echo '<div class="notice notice-error"><p>' . esc_html__( 'Tryvertising requires WooCommerce to be installed and active.', 'tryvertising' ) . '</p></div>';
				}
			);
			return;
		}

		tryv_settings_init();
		tryv_product_init();
		tryv_cart_init();
		tryv_credit_report_init();
	}
);
