<?php
/**
 * Plugin Name:       Pinpi – Catalog & Conversion Tracking for Pinterest
 * Description:       Pinterest tag, Conversions API and product catalog feed for WooCommerce. Light, reliable, no background-job flood.
 * Version:           0.1.1
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            rubenvill
 * License:           GPL-2.0-or-later
 * Text Domain:       pinpi
 * WC requires at least: 8.0
 *
 */

defined( 'ABSPATH' ) || exit;

define( 'PINPI_VERSION', '0.1.1' );
define( 'PINPI_FILE', __FILE__ );
define( 'PINPI_DIR', plugin_dir_path( __FILE__ ) );
define( 'PINPI_URL', plugin_dir_url( __FILE__ ) );

require_once PINPI_DIR . 'includes/class-pinpi-settings.php';
require_once PINPI_DIR . 'includes/class-pinpi-events.php';
require_once PINPI_DIR . 'includes/class-pinpi-capi.php';
require_once PINPI_DIR . 'includes/class-pinpi-tag.php';
require_once PINPI_DIR . 'includes/class-pinpi-feed.php';
require_once PINPI_DIR . 'includes/class-pinpi-review.php';

// Declare HPOS (custom order tables) compatibility: we only use the WC_Order API.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', PINPI_FILE, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				static function () {
					echo '<div class="notice notice-error"><p>' . esc_html__( 'Pinpi needs WooCommerce to be installed and active.', 'pinpi' ) . '</p></div>';
				}
			);
			return;
		}
		Pinpi_Settings::init();
		Pinpi_Capi::init();
		Pinpi_Tag::init();
		Pinpi_Feed::init();
		Pinpi_Review::init();
	}
);

register_activation_hook( __FILE__, array( 'Pinpi_Feed', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Pinpi_Feed', 'deactivate' ) );
