<?php
/**
 * HTTP client for the eRechnungsAmpel public API.
 *
 * Uses WordPress HTTP API (wp_remote_get / wp_remote_post) exclusively.
 * Never logs API keys or invoice file contents.
 *
 * @package ERechnungsAmpel\WooCommerce
 */

namespace ERechnungsAmpel\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Communicates with api.erechnungsampel.de (/v1/account, /v1/validate, /v1/visualize).
 */
class Api_Client {

	/**
	 * Maximum allowed upload size for /v1/validate and /v1/visualize (10 MiB).
	 */
	public const MAX_INVOICE_BYTES = 10485760;

	/**
	 * API base URL without trailing slash.
	 *
	 * @var string
	 */
	private string $base_url;

	/**
	 * Bearer API key.
	 *
	 * @var string
	 */
	private string $api_key;

	/**
	 * Accept-Language preference ('de' or 'en').
	 *
	 * @var string
	 */
	private string $language;

	/**
	 * Constructor.
	 *
	 * @param string|null $api_key  Optional override API key.
	 * @param string|null $base_url Optional override base URL.
	 * @param string|null $language Optional override language ('de'|'en').
	 */
	public function __construct( ?string $api_key = null, ?string $base_url = null, ?string $language = null ) {
		$this->api_key  = null !== $api_key ? trim( $api_key ) : Settings::get_api_key();
		$raw_url        = null !== $base_url ? $base_url : (string) Settings::get( 'base_url', Settings::DEFAULT_BASE_URL );
		$this->base_url = rtrim( trim( $raw_url ), '/' );
		if ( '' === $this->base_url ) {
			$this->base_url = Settings::DEFAULT_BASE_URL;
		}
		$raw_lang       = null !== $language ? $language : (string) Settings::get( 'language', 'de' );
		$this->language = in_array( $raw_lang, array( 'de', 'en' ), true ) ? $raw_lang : 'de';
	}

	/**
	 * Detects the invoice Content-Type from raw bytes and optional filename.
	 *
	 * @param string $bytes    Raw file bytes.
	 * @param string $filename Optional filename.
	 * @return string|\WP_Error 'application/pdf', 'application/xml', or WP_Error.
	 */
	public static function detect_content_type( string $bytes, string $filename = '' ) {
		$len = strlen( $bytes );
		if ( 0 === $len ) {
			return new \WP_Error(
				'erechnungsampel_empty_file',
				__( 'The file is empty.', 'erechnungsampel-for-woocommerce' )
			);
		}
		if ( $len > self::MAX_INVOICE_BYTES ) {
			return new \WP_Error(
				'erechnungsampel_file_too_large',
				__( 'The file exceeds the 10 MiB API limit.', 'erechnungsampel-for-woocommerce' )
			);
		}

		// Check PDF magic bytes.
		if ( 0 === strpos( $bytes, '%PDF-' ) ) {
			return 'application/pdf';
		}

		// Strip UTF-8 BOM and leading whitespace to detect XML.
		$trimmed = ltrim( preg_replace( '/^\xEF\xBB\xBF/', '', substr( $bytes, 0, 256 ) ) ?? '' );
		if ( 0 === strpos( $trimmed, '<' ) ) {
			return 'application/xml';
		}

		$ext = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
		if ( 'pdf' === $ext ) {
			return 'application/pdf';
		}
		if ( 'xml' === $ext ) {
			return 'application/xml';
		}

		return new \WP_Error(
			'erechnungsampel_unsupported_type',
			__( 'Unsupported file format. Please upload an XRechnung XML or ZUGFeRD/Factur-X PDF file.', 'erechnungsampel-for-woocommerce' )
		);
	}

	/**
	 * Tests API key validity and retrieves active plan, credits, and tariffs (0 credits consumed).
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function get_account() {
		$guard = $this->ensure_configured();
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}

		$response = wp_remote_get(
			$this->base_url . '/v1/account',
			array(
				'timeout' => 15,
				'headers' => $this->base_headers(
					array(
						'Accept' => 'application/json',
					)
				),
			)
		);

		return $this->parse_json_response( $response );
	}

	/**
	 * Validates an XRechnung XML or ZUGFeRD/Factur-X PDF using the official KoSIT validator.
	 *
	 * @param string $bytes    Raw XML or PDF content.
	 * @param string $filename Optional filename for media type detection.
	 * @return array<string, mixed>|\WP_Error Decoded ValidationReport JSON with request_id.
	 */
	public function validate( string $bytes, string $filename = '' ) {
		$guard = $this->ensure_configured();
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}

		$content_type = self::detect_content_type( $bytes, $filename );
		if ( is_wp_error( $content_type ) ) {
			return $content_type;
		}

		$response = wp_remote_post(
			$this->base_url . '/v1/validate',
			array(
				'timeout' => 45,
				'headers' => $this->base_headers(
					array(
						'Content-Type' => $content_type,
						'Accept'       => 'application/json',
					)
				),
				'body'    => $bytes,
			)
		);

		return $this->parse_json_response( $response );
	}

	/**
	 * Renders an XRechnung XML or ZUGFeRD/Factur-X PDF as a human-readable PDF.
	 *
	 * @param string $bytes    Raw XML or PDF content.
	 * @param string $filename Optional filename for media type detection.
	 * @return array<string, mixed>|\WP_Error Keys: pdf_bytes, filename, traffic_light, format, profile, errors, warnings, request_id.
	 */
	public function visualize( string $bytes, string $filename = '' ) {
		$guard = $this->ensure_configured();
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}

		$content_type = self::detect_content_type( $bytes, $filename );
		if ( is_wp_error( $content_type ) ) {
			return $content_type;
		}

		$response = wp_remote_post(
			$this->base_url . '/v1/visualize',
			array(
				'timeout' => 45,
				'headers' => $this->base_headers(
					array(
						'Content-Type' => $content_type,
						'Accept'       => 'application/pdf, application/problem+json',
					)
				),
				'body'    => $bytes,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = (string) wp_remote_retrieve_body( $response );

		if ( $status < 200 || $status >= 300 ) {
			return self::build_problem_error( $status, $body, (string) wp_remote_retrieve_header( $response, 'x-request-id' ) );
		}

		if ( 0 !== strpos( $body, '%PDF-' ) ) {
			return new \WP_Error(
				'erechnungsampel_invalid_pdf',
				__( 'The API did not return a valid PDF document.', 'erechnungsampel-for-woocommerce' )
			);
		}

		$disposition = (string) wp_remote_retrieve_header( $response, 'content-disposition' );
		$out_name    = 'rechnung.pdf';
		if ( preg_match( '/filename="?([A-Za-z0-9._-]+)"?/i', $disposition, $matches ) ) {
			$out_name = sanitize_file_name( $matches[1] );
		}

		return array(
			'pdf_bytes'     => $body,
			'filename'      => $out_name,
			'traffic_light' => sanitize_key( (string) wp_remote_retrieve_header( $response, 'x-erechnung-traffic-light' ) ),
			'format'        => sanitize_text_field( (string) wp_remote_retrieve_header( $response, 'x-erechnung-format' ) ),
			'profile'       => sanitize_text_field( (string) wp_remote_retrieve_header( $response, 'x-erechnung-profile' ) ),
			'errors'        => absint( wp_remote_retrieve_header( $response, 'x-erechnung-errors' ) ),
			'warnings'      => absint( wp_remote_retrieve_header( $response, 'x-erechnung-warnings' ) ),
			'request_id'    => sanitize_text_field( (string) wp_remote_retrieve_header( $response, 'x-request-id' ) ),
		);
	}

	/**
	 * Parses an RFC 9457 application/problem+json error body into a WP_Error.
	 *
	 * @param int    $status     HTTP status code.
	 * @param string $body       Raw response body.
	 * @param string $request_id Optional X-Request-Id header.
	 * @return \WP_Error
	 */
	public static function build_problem_error( int $status, string $body, string $request_id = '' ): \WP_Error {
		$decoded = json_decode( $body, true );
		$code    = 'erechnungsampel_api_error';
		$message = '';

		if ( is_array( $decoded ) ) {
			if ( ! empty( $decoded['code'] ) && is_string( $decoded['code'] ) ) {
				$code = 'erechnungsampel_' . sanitize_key( $decoded['code'] );
			}
			$title  = isset( $decoded['title'] ) && is_string( $decoded['title'] ) ? trim( $decoded['title'] ) : '';
			$detail = isset( $decoded['detail'] ) && is_string( $decoded['detail'] ) ? trim( $decoded['detail'] ) : '';
			if ( '' !== $title && '' !== $detail && $detail !== $title ) {
				$message = $title . ': ' . $detail;
			} elseif ( '' !== $detail ) {
				$message = $detail;
			} elseif ( '' !== $title ) {
				$message = $title;
			}
		}

		if ( '' === $message ) {
			$message = sprintf(
				/* translators: %d: HTTP status code returned by the eRechnungsAmpel API. */
				__( 'eRechnungsAmpel API returned HTTP %d.', 'erechnungsampel-for-woocommerce' ),
				$status
			);
		}

		if ( 'erechnungsampel_insufficient_credits' === $code ) {
			$message .= ' ' . __( 'Your monthly credit balance is exhausted. You can switch plans or add credits at erechnungsampel.de/dashboard/billing.', 'erechnungsampel-for-woocommerce' );
		}

		return new \WP_Error(
			$code,
			$message,
			array(
				'status'     => $status,
				'request_id' => sanitize_text_field( $request_id ),
			)
		);
	}

	/**
	 * Validates that an API key is available.
	 *
	 * @return true|\WP_Error
	 */
	private function ensure_configured() {
		if ( '' === $this->api_key ) {
			return new \WP_Error(
				'erechnungsampel_missing_key',
				__( 'No eRechnungsAmpel API key configured. Enter your API key in the plugin settings (included from the Free plan with 50 checks/month).', 'erechnungsampel-for-woocommerce' )
			);
		}
		return true;
	}

	/**
	 * Builds standard request headers.
	 *
	 * @param array<string, string> $extra Additional headers.
	 * @return array<string, string>
	 */
	private function base_headers( array $extra = array() ): array {
		return array_merge(
			array(
				'Authorization'   => 'Bearer ' . $this->api_key,
				'Accept-Language' => $this->language,
				'User-Agent'      => 'eRechnungsAmpel-WooCommerce/' . ( defined( 'ERECHNUNGSAMPEL_WC_VERSION' ) ? ERECHNUNGSAMPEL_WC_VERSION : '1.0.0' ),
			),
			$extra
		);
	}

	/**
	 * Parses a JSON response or returns a normalized WP_Error.
	 *
	 * @param array<string, mixed>|\WP_Error $response WP HTTP response.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function parse_json_response( $response ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status     = (int) wp_remote_retrieve_response_code( $response );
		$body       = (string) wp_remote_retrieve_body( $response );
		$request_id = sanitize_text_field( (string) wp_remote_retrieve_header( $response, 'x-request-id' ) );

		if ( $status < 200 || $status >= 300 ) {
			return self::build_problem_error( $status, $body, $request_id );
		}

		$decoded = json_decode( $body, true );
		if ( ! is_array( $decoded ) ) {
			return new \WP_Error(
				'erechnungsampel_invalid_json',
				__( 'Unexpected response format from the eRechnungsAmpel API.', 'erechnungsampel-for-woocommerce' ),
				array(
					'status'     => $status,
					'request_id' => $request_id,
				)
			);
		}

		if ( '' !== $request_id && empty( $decoded['request_id'] ) ) {
			$decoded['request_id'] = $request_id;
		}

		return $decoded;
	}
}
