<?php
/**
 * Protected local storage for generated XRechnung XML files on the merchant's WordPress server.
 *
 * Files are saved under wp-content/uploads/erechnungsampel/ with .htaccess, web.config,
 * and index.php guards blocking direct HTTP access. Downloads are served only through
 * authenticated WordPress endpoints verifying nonces and order ownership/capabilities.
 *
 * @package ERechnungsAmpel\WooCommerce
 */

namespace ERechnungsAmpel\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages protected invoice XML storage via WP_Filesystem.
 */
class File_Storage {

	/**
	 * Subdirectory name under wp-content/uploads/.
	 */
	private const SUBDIR = 'erechnungsampel';

	/**
	 * Returns the absolute path to the protected storage directory.
	 *
	 * @return string
	 */
	public static function get_base_dir(): string {
		$upload_dir = wp_upload_dir();
		return trailingslashit( $upload_dir['basedir'] ) . self::SUBDIR;
	}

	/**
	 * Initializes WP_Filesystem and ensures the protected directory and guard files exist.
	 *
	 * @return \WP_Filesystem_Base|\WP_Error
	 */
	public static function ensure_protected_directory() {
		$fs = self::get_filesystem();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}

		$dir = self::get_base_dir();
		if ( ! $fs->is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		if ( ! $fs->is_dir( $dir ) ) {
			return new \WP_Error(
				'erechnungsampel_mkdir_failed',
				__( 'Could not create the protected eRechnungsAmpel uploads directory.', 'erechnungsampel-for-woocommerce' )
			);
		}

		$htaccess = trailingslashit( $dir ) . '.htaccess';
		if ( ! $fs->exists( $htaccess ) ) {
			$rules = "# Block direct HTTP access to e-invoice XML files.\n"
				. "<IfModule mod_authz_core.c>\n"
				. "Require all denied\n"
				. "</IfModule>\n"
				. "<IfModule !mod_authz_core.c>\n"
				. "Order deny,allow\n"
				. "Deny from all\n"
				. "</IfModule>\n";
			$fs->put_contents( $htaccess, $rules, FS_CHMOD_FILE );
		}

		$web_config = trailingslashit( $dir ) . 'web.config';
		if ( ! $fs->exists( $web_config ) ) {
			$iis = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
				. "<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n";
			$fs->put_contents( $web_config, $iis, FS_CHMOD_FILE );
		}

		$index_php = trailingslashit( $dir ) . 'index.php';
		if ( ! $fs->exists( $index_php ) ) {
			$fs->put_contents( $index_php, "<?php\n// Silence is golden.\n", FS_CHMOD_FILE );
		}

		return $fs;
	}

	/**
	 * Stores a validated XRechnung XML file for a WooCommerce order.
	 *
	 * @param int    $order_id       WooCommerce order ID.
	 * @param string $invoice_number Invoice number for readable filename.
	 * @param string $xml            XML content.
	 * @return string|\WP_Error Stored filename (relative to base dir) or WP_Error.
	 */
	public static function save_order_xml( int $order_id, string $invoice_number, string $xml ) {
		$fs = self::ensure_protected_directory();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}

		$safe_num = preg_replace( '/[^A-Za-z0-9._-]/', '-', $invoice_number ) ?? (string) $order_id;
		$safe_num = trim( $safe_num, '-.' );
		if ( '' === $safe_num ) {
			$safe_num = (string) $order_id;
		}

		$hash     = substr( wp_hash( $order_id . '|' . $safe_num . '|xrechnung' ), 0, 12 );
		$filename = sanitize_file_name( sprintf( 'xrechnung-%s-%d-%s.xml', $safe_num, $order_id, $hash ) );
		$path     = trailingslashit( self::get_base_dir() ) . $filename;

		$written = $fs->put_contents( $path, $xml, FS_CHMOD_FILE );
		if ( ! $written ) {
			return new \WP_Error(
				'erechnungsampel_write_failed',
				__( 'Could not save the XRechnung XML file to the uploads directory.', 'erechnungsampel-for-woocommerce' )
			);
		}

		return $filename;
	}

	/**
	 * Resolves a stored filename safely within the protected directory.
	 *
	 * @param string $filename Stored basename.
	 * @return string Empty string if invalid or missing.
	 */
	public static function resolve_path( string $filename ): string {
		$clean = basename( sanitize_file_name( $filename ) );
		if ( '' === $clean || 0 !== strpos( $clean, 'xrechnung-' ) || '.xml' !== substr( $clean, -4 ) ) {
			return '';
		}
		$full = trailingslashit( self::get_base_dir() ) . $clean;
		return file_exists( $full ) ? $full : '';
	}

	/**
	 * Reads a stored order XML file via WP_Filesystem.
	 *
	 * @param string $filename Stored basename.
	 * @return string|\WP_Error
	 */
	public static function read_order_xml( string $filename ) {
		$path = self::resolve_path( $filename );
		if ( '' === $path ) {
			return new \WP_Error(
				'erechnungsampel_file_missing',
				__( 'The stored XRechnung XML file could not be found.', 'erechnungsampel-for-woocommerce' )
			);
		}

		$fs = self::get_filesystem();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}

		$contents = $fs->get_contents( $path );
		if ( false === $contents ) {
			return new \WP_Error(
				'erechnungsampel_read_failed',
				__( 'Could not read the stored XRechnung XML file.', 'erechnungsampel-for-woocommerce' )
			);
		}

		return (string) $contents;
	}

	/**
	 * Initializes and returns the WP_Filesystem instance.
	 *
	 * @return \WP_Filesystem_Base|\WP_Error
	 */
	public static function get_filesystem() {
		global $wp_filesystem;

		if ( $wp_filesystem instanceof \WP_Filesystem_Base ) {
			return $wp_filesystem;
		}

		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		WP_Filesystem();

		if ( ! ( $wp_filesystem instanceof \WP_Filesystem_Base ) ) {
			return new \WP_Error(
				'erechnungsampel_fs_unavailable',
				__( 'WordPress filesystem API is unavailable.', 'erechnungsampel-for-woocommerce' )
			);
		}

		return $wp_filesystem;
	}
}
