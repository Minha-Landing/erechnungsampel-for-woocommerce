<?php
/**
 * Plugin settings management (API credentials, seller EN 16931 profile, WooCommerce options).
 *
 * @package ERechnungsAmpel\WooCommerce
 */

namespace ERechnungsAmpel\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages WordPress options, sanitization, and defaults for eRechnungsAmpel.
 */
class Settings {

	/**
	 * Option name for general and seller settings.
	 */
	public const OPTION_SETTINGS = 'erechnungsampel_wc_settings';

	/**
	 * Option name for the API key (stored separately with autoload=false).
	 */
	public const OPTION_API_KEY = 'erechnungsampel_wc_api_key';

	/**
	 * Default API base URL.
	 */
	public const DEFAULT_BASE_URL = 'https://api.erechnungsampel.de';

	/**
	 * Returns default setting values.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		$admin_email = function_exists( 'get_option' ) ? (string) get_option( 'admin_email', '' ) : '';
		$blog_name   = function_exists( 'get_option' ) ? (string) get_option( 'blogname', '' ) : '';
		$store_city  = function_exists( 'get_option' ) ? (string) get_option( 'woocommerce_store_city', '' ) : '';
		$store_addr  = function_exists( 'get_option' ) ? (string) get_option( 'woocommerce_store_address', '' ) : '';
		$store_zip   = function_exists( 'get_option' ) ? (string) get_option( 'woocommerce_store_postcode', '' ) : '';

		return array(
			'base_url'                  => self::DEFAULT_BASE_URL,
			'language'                  => 'de',
			'seller_name'               => $blog_name,
			'seller_street'             => $store_addr,
			'seller_postcode'           => $store_zip,
			'seller_city'               => $store_city,
			'seller_country'            => 'DE',
			'seller_vat_id'             => '',
			'seller_tax_number'         => '',
			'seller_contact_name'       => '',
			'seller_contact_phone'      => '',
			'seller_contact_email'      => $admin_email,
			'seller_electronic_address' => $admin_email,
			'seller_iban'               => '',
			'seller_bic'                => '',
			'seller_account_holder'     => $blog_name,
			'seller_legal_note'         => '',
			'invoice_prefix'            => 'RE-',
			'payment_terms_days'        => 14,
			'kleinunternehmer'          => false,
			'kleinunternehmer_note'     => 'Gemäß § 19 UStG wird keine Umsatzsteuer berechnet.',
			'enable_checkout_fields'    => false,
			'auto_generate_completed'   => false,
			'attach_to_email'           => false,
			'allow_my_account_download' => false,
		);
	}

	/**
	 * Retrieves merged settings.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_all(): array {
		$saved = get_option( self::OPTION_SETTINGS, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}

		return array_merge( self::defaults(), $saved );
	}

	/**
	 * Retrieves a single setting value.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Optional fallback value.
	 * @return mixed
	 */
	public static function get( string $key, $default = null ) {
		$all = self::get_all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	/**
	 * Returns the stored API key without logging or exposing it.
	 *
	 * @return string
	 */
	public static function get_api_key(): string {
		$key = get_option( self::OPTION_API_KEY, '' );
		return is_string( $key ) ? trim( $key ) : '';
	}

	/**
	 * Checks whether an API key is configured.
	 *
	 * @return bool
	 */
	public static function has_api_key(): bool {
		return '' !== self::get_api_key();
	}

	/**
	 * Returns a safe masked preview (e.g. "era_••••1234") for display in settings.
	 *
	 * @return string
	 */
	public static function get_masked_api_key(): string {
		$key = self::get_api_key();
		if ( '' === $key ) {
			return '';
		}
		$len = strlen( $key );
		if ( $len <= 8 ) {
			return str_repeat( '•', $len );
		}
		return substr( $key, 0, 4 ) . str_repeat( '•', 8 ) . substr( $key, -4 );
	}

	/**
	 * Saves a new API key (non-autoloaded) or clears it when requested.
	 *
	 * @param string $api_key New API key.
	 * @param bool   $clear   Whether to explicitly clear the existing key.
	 * @return void
	 */
	public static function save_api_key( string $api_key, bool $clear = false ): void {
		if ( $clear ) {
			delete_option( self::OPTION_API_KEY );
			return;
		}
		$clean = trim( preg_replace( '/[\r\n\t ]+/', '', $api_key ) ?? '' );
		if ( '' === $clean ) {
			return;
		}
		if ( false === get_option( self::OPTION_API_KEY, false ) ) {
			add_option( self::OPTION_API_KEY, $clean, '', false );
		} else {
			update_option( self::OPTION_API_KEY, $clean, false );
		}
	}

	/**
	 * Sanitizes settings input from the admin settings form.
	 *
	 * @param array<string, mixed> $input Raw settings array.
	 * @return array<string, mixed>
	 */
	public static function sanitize( array $input ): array {
		$defaults = self::defaults();
		$out      = array();

		$base_url = isset( $input['base_url'] ) ? esc_url_raw( trim( (string) $input['base_url'] ), array( 'https', 'http' ) ) : self::DEFAULT_BASE_URL;
		$base_url = untrailingslashit( $base_url );
		if ( '' === $base_url || ! wp_http_validate_url( $base_url ) ) {
			$base_url = self::DEFAULT_BASE_URL;
		}
		$out['base_url'] = $base_url;

		$lang            = isset( $input['language'] ) ? sanitize_key( (string) $input['language'] ) : 'de';
		$out['language'] = in_array( $lang, array( 'de', 'en' ), true ) ? $lang : 'de';

		$text_fields = array(
			'seller_name',
			'seller_street',
			'seller_postcode',
			'seller_city',
			'seller_vat_id',
			'seller_tax_number',
			'seller_contact_name',
			'seller_contact_phone',
			'seller_iban',
			'seller_bic',
			'seller_account_holder',
			'seller_legal_note',
			'invoice_prefix',
			'kleinunternehmer_note',
		);
		foreach ( $text_fields as $field ) {
			$raw = isset( $input[ $field ] ) ? sanitize_text_field( (string) $input[ $field ] ) : (string) $defaults[ $field ];
			$out[ $field ] = trim( $raw );
		}

		// Normalize uppercase ISO-3166-1 alpha-2 country code.
		$country = isset( $input['seller_country'] ) ? strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) $input['seller_country'] ) ?? 'DE' ) : 'DE';
		$out['seller_country'] = ( 2 === strlen( $country ) ) ? $country : 'DE';

		// Normalize VAT ID, IBAN, and BIC whitespace/case (EN 16931 BR-CO-9 requires no internal spaces).
		$out['seller_vat_id'] = strtoupper( preg_replace( '/\s+/', '', $out['seller_vat_id'] ) ?? '' );
		$out['seller_iban']   = strtoupper( preg_replace( '/\s+/', '', $out['seller_iban'] ) ?? '' );
		$out['seller_bic']    = strtoupper( preg_replace( '/\s+/', '', $out['seller_bic'] ) ?? '' );

		// Emails.
		$out['seller_contact_email']      = isset( $input['seller_contact_email'] ) ? sanitize_email( (string) $input['seller_contact_email'] ) : '';
		$out['seller_electronic_address'] = isset( $input['seller_electronic_address'] ) ? sanitize_email( (string) $input['seller_electronic_address'] ) : '';
		if ( '' === $out['seller_electronic_address'] && '' !== $out['seller_contact_email'] ) {
			$out['seller_electronic_address'] = $out['seller_contact_email'];
		}

		$days = isset( $input['payment_terms_days'] ) ? absint( $input['payment_terms_days'] ) : 14;
		$out['payment_terms_days'] = min( 365, $days );

		$bool_fields = array(
			'kleinunternehmer',
			'enable_checkout_fields',
			'auto_generate_completed',
			'attach_to_email',
			'allow_my_account_download',
		);
		foreach ( $bool_fields as $field ) {
			$out[ $field ] = ! empty( $input[ $field ] );
		}

		return $out;
	}

	/**
	 * Checks which mandatory XRechnung 3.0 seller fields are still missing.
	 *
	 * @param array<string, mixed>|null $settings Optional settings array.
	 * @return array<int, string> List of human-readable missing field labels.
	 */
	public static function missing_seller_fields( ?array $settings = null ): array {
		$s       = $settings ?? self::get_all();
		$missing = array();

		$required = array(
			'seller_name'               => __( 'Company / Seller Name (BT-27)', 'erechnungsampel-for-woocommerce' ),
			'seller_street'             => __( 'Street Address (BT-35)', 'erechnungsampel-for-woocommerce' ),
			'seller_postcode'           => __( 'Postcode (BT-38)', 'erechnungsampel-for-woocommerce' ),
			'seller_city'               => __( 'City (BT-37)', 'erechnungsampel-for-woocommerce' ),
			'seller_country'            => __( 'Country Code (BT-40)', 'erechnungsampel-for-woocommerce' ),
			'seller_contact_name'       => __( 'Contact Person Name (BG-6 / BR-DE-5)', 'erechnungsampel-for-woocommerce' ),
			'seller_contact_phone'      => __( 'Contact Phone (BT-42 / BR-DE-6)', 'erechnungsampel-for-woocommerce' ),
			'seller_contact_email'      => __( 'Contact Email (BT-43 / BR-DE-7)', 'erechnungsampel-for-woocommerce' ),
			'seller_electronic_address' => __( 'Electronic Address / Email (BT-34)', 'erechnungsampel-for-woocommerce' ),
		);

		foreach ( $required as $key => $label ) {
			if ( empty( $s[ $key ] ) ) {
				$missing[] = $label;
			}
		}

		if ( empty( $s['seller_vat_id'] ) && empty( $s['seller_tax_number'] ) ) {
			$missing[] = __( 'VAT ID (USt-IdNr., BT-31) or Tax Number (Steuernummer, BT-32)', 'erechnungsampel-for-woocommerce' );
		}

		return $missing;
	}
}
