<?php
/**
 * Uninstall handler for eRechnungsAmpel for WooCommerce.
 *
 * Removes plugin settings stored in wp_options. Order metadata and previously
 * exported invoice files on the merchant's server are intentionally preserved
 * so accounting records are never silently deleted.
 *
 * @package ERechnungsAmpel\WooCommerce
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'erechnungsampel_wc_settings' );
delete_option( 'erechnungsampel_wc_api_key' );
