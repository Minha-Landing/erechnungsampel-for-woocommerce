<?php
/**
 * Plugin Name:       eRechnungsAmpel for WooCommerce
 * Plugin URI:        https://erechnungsampel.de/entwickler
 * Description:       Create EN 16931 XRechnung 3.0 XML invoices from WooCommerce orders, validate XRechnung and ZUGFeRD files with the official KoSIT validator, and render readable PDFs.
 * Version:           1.0.2
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Requires Plugins:  woocommerce
 * Author:            eRechnungsAmpel
 * Author URI:        https://erechnungsampel.de
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       erechnungsampel-for-woocommerce
 * Domain Path:       /languages
 * WC requires at least: 8.5
 * WC tested up to:   11.4
 *
 * @package ERechnungsAmpel\WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ERECHNUNGSAMPEL_WC_VERSION', '1.0.2' );
define( 'ERECHNUNGSAMPEL_WC_FILE', __FILE__ );
define( 'ERECHNUNGSAMPEL_WC_DIR', plugin_dir_path( __FILE__ ) );
define( 'ERECHNUNGSAMPEL_WC_URL', plugin_dir_url( __FILE__ ) );

require_once ERECHNUNGSAMPEL_WC_DIR . 'includes/class-settings.php';
require_once ERECHNUNGSAMPEL_WC_DIR . 'includes/class-api-client.php';
require_once ERECHNUNGSAMPEL_WC_DIR . 'includes/class-file-storage.php';
require_once ERECHNUNGSAMPEL_WC_DIR . 'includes/class-xrechnung-builder.php';
require_once ERECHNUNGSAMPEL_WC_DIR . 'includes/class-validator-page.php';
require_once ERECHNUNGSAMPEL_WC_DIR . 'includes/class-woocommerce-integration.php';
require_once ERECHNUNGSAMPEL_WC_DIR . 'includes/class-plugin.php';

// Declare WooCommerce High-Performance Order Storage (HPOS) and Cart/Checkout Blocks compatibility.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
				'custom_order_tables',
				ERECHNUNGSAMPEL_WC_FILE,
				true
			);
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
				'cart_checkout_blocks',
				ERECHNUNGSAMPEL_WC_FILE,
				true
			);
		}
	}
);

/**
 * Plugin activation callback: initializes protected upload directory.
 *
 * @return void
 */
function erechnungsampel_wc_activate() {
	\ERechnungsAmpel\WooCommerce\File_Storage::ensure_protected_directory();
}
register_activation_hook( ERECHNUNGSAMPEL_WC_FILE, 'erechnungsampel_wc_activate' );

/**
 * Bootstrap the plugin once WordPress plugins are loaded.
 *
 * @return void
 */
function erechnungsampel_wc_boot() {
	add_action( 'admin_init', array( \ERechnungsAmpel\WooCommerce\Settings::class, 'remove_legacy_api_url' ) );

	// O WordPress anterior a 6.5 e instalações já ativas podem não aplicar a dependência.
	if ( ! class_exists( '\WooCommerce' ) || ! defined( 'WC_VERSION' ) || version_compare( WC_VERSION, '8.5', '<' ) ) {
		add_action(
			'admin_notices',
			static function () {
				if ( current_user_can( 'activate_plugins' ) ) {
					echo '<div class="notice notice-warning"><p>';
					esc_html_e( 'To use eRechnungsAmpel, install and activate WooCommerce 8.5 or later.', 'erechnungsampel-for-woocommerce' );
					echo '</p></div>';
				}
			}
		);
		return;
	}

	\ERechnungsAmpel\WooCommerce\Plugin::instance()->init();
}
add_action( 'plugins_loaded', 'erechnungsampel_wc_boot' );
