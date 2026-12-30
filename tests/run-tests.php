<?php
/**
 * Standalone unit test suite (runs on PHP 8.1+ with zero external dependencies).
 *
 * @package ERechnungsAmpel\WooCommerce
 */

require_once __DIR__ . '/bootstrap.php';

use ERechnungsAmpel\WooCommerce\Api_Client;
use ERechnungsAmpel\WooCommerce\Settings;
use ERechnungsAmpel\WooCommerce\Validator_Page;
use ERechnungsAmpel\WooCommerce\XRechnung_Builder;

$passed = 0;
$failed = 0;

function era_assert( bool $cond, string $label ): void {
	global $passed, $failed;
	if ( $cond ) {
		++$passed;
		echo "[PASS] {$label}\n";
	} else {
		++$failed;
		echo "[FAIL] {$label}\n";
	}
}

// 1. Api_Client::detect_content_type
era_assert( 'application/pdf' === Api_Client::detect_content_type( "%PDF-1.7\n..." ), 'Detects PDF by magic bytes' );
era_assert( 'application/xml' === Api_Client::detect_content_type( "<?xml version=\"1.0\"?><rsm:CrossIndustryInvoice/>" ), 'Detects XML with declaration' );
era_assert( 'application/xml' === Api_Client::detect_content_type( "\xEF\xBB\xBF  <Invoice/>" ), 'Detects XML with UTF-8 BOM' );
era_assert( is_wp_error( Api_Client::detect_content_type( '' ) ), 'Rejects empty file' );
era_assert( is_wp_error( Api_Client::detect_content_type( 'plain text', 'notes.txt' ) ), 'Rejects unsupported media type' );

// 2. Api_Client::build_problem_error
$err = Api_Client::build_problem_error( 403, '{"code":"plan_without_api","title":"API not included","detail":"Upgrade your plan"}', 'req-123' );
era_assert( 'erechnungsampel_plan_without_api' === $err->get_error_code(), 'Parses RFC 9457 error code' );
era_assert( str_contains( $err->get_error_message(), 'Upgrade your plan' ), 'Parses RFC 9457 detail' );

$err402 = Api_Client::build_problem_error( 402, '{"code":"insufficient_credits","title":"Insufficient credits","detail":"0 credits left"}', 'req-402' );
era_assert( 'erechnungsampel_insufficient_credits' === $err402->get_error_code(), 'Parses 402 insufficient_credits code' );
era_assert( str_contains( $err402->get_error_message(), 'dashboard/billing' ), 'Adds helpful billing hint on 402 insufficient_credits' );

// 3. Settings::sanitize & missing_seller_fields
$san = Settings::sanitize(
	array(
		'base_url'                  => 'http://obsolete.example.test/',
		'language'                  => 'de',
		'seller_country'            => 'de',
		'seller_vat_id'             => 'de 123 456 789',
		'seller_iban'               => 'de02 1203 0000 0000 2020 51',
		'seller_bic'                => 'byladem1001',
		'payment_terms_days'        => '30',
		'enable_checkout_fields'    => '1',
		'auto_generate_completed'   => '',
	)
);
era_assert( ! array_key_exists( 'base_url', $san ), 'Discards API URL submitted with settings' );
era_assert( 'DE' === $san['seller_country'], 'Normalizes country code to uppercase' );
era_assert( 'DE123456789' === $san['seller_vat_id'], 'Normalizes seller VAT ID whitespace and case (BR-CO-9)' );
era_assert( 'DE02120300000000202051' === $san['seller_iban'], 'Normalizes IBAN whitespace and case' );
era_assert( true === $san['enable_checkout_fields'] && false === $san['auto_generate_completed'], 'Normalizes opt-in booleans' );
era_assert( count( Settings::missing_seller_fields( $san ) ) > 0, 'Detects missing mandatory seller fields' );

// 4. XRechnung_Builder::resolve_tax_info
$t19 = XRechnung_Builder::resolve_tax_info( 100.00, 19.00, false, '' );
era_assert( 'S' === $t19['category'] && 19.0 === $t19['rate'], 'Resolves 19% standard VAT' );
$t7 = XRechnung_Builder::resolve_tax_info( 100.00, 7.00, false, '' );
era_assert( 'S' === $t7['category'] && 7.0 === $t7['rate'], 'Resolves 7% reduced VAT' );
$tku = XRechnung_Builder::resolve_tax_info( 100.00, 0.00, true, 'Gemäß § 19 UStG' );
era_assert( 'E' === $tku['category'] && 0.0 === $tku['rate'], 'Resolves Kleinunternehmer category E' );

// 5. XRechnung_Builder::build_xml
$xml = XRechnung_Builder::build_xml(
	array(
		'invoice_number'  => 'RE-2026-1001',
		'order_number'    => '1001',
		'issue_date'      => '20261206',
		'delivery_date'   => '20261206',
		'due_date'        => '20261220',
		'currency'        => 'EUR',
		'buyer_reference' => '04011000-1234512345-06',
		'is_paid'         => false,
		'seller'          => array(
			'name'               => 'Muster & Söhne GmbH',
			'street'             => 'Friedrichstraße 10',
			'postcode'           => '10117',
			'city'               => 'Berlin',
			'country'            => 'DE',
			'vat_id'             => 'DE123456789',
			'contact_name'       => 'Erika Mustermann',
			'contact_phone'      => '+49 30 1234567',
			'contact_email'      => 'buchhaltung@muster.example',
			'electronic_address' => 'rechnung@muster.example',
		),
		'buyer'           => array(
			'name'     => 'Käufer <Test> AG',
			'street'   => 'Marktplatz 3',
			'postcode' => '20095',
			'city'     => 'Hamburg',
			'country'  => 'DE',
			'email'    => 'einkauf@kaeufer.example',
		),
		'payment'         => array(
			'type_code'      => '58',
			'iban'           => 'DE02120300000000202051',
			'bic'            => 'BYLADEM1001',
			'account_holder' => 'Muster & Söhne GmbH',
			'reference'      => 'RE-2026-1001',
			'description'    => 'Zahlbar innerhalb von 14 Tagen ohne Abzug.',
		),
		'lines'           => array(
			array(
				'name'         => 'Wartungsvertrag (1000 Einheiten mit Rabatt)',
				'quantity'     => 1000,
				'unit_code'    => 'C62',
				'line_total'   => 10.01,
				'tax_category' => 'S',
				'tax_rate'     => 19.0,
			),
		),
		'charges'         => array(
			array(
				'reason'       => 'Versandkosten',
				'reason_code'  => 'FC',
				'amount'       => 5.00,
				'tax_category' => 'S',
				'tax_rate'     => 19.0,
			),
		),
	)
);
era_assert( is_string( $xml ) && str_contains( $xml, 'urn:xeinkauf.de:kosit:xrechnung_3.0' ), 'Builds XRechnung 3.0 CII XML' );
era_assert( is_string( $xml ) && str_contains( $xml, 'Muster &amp; Söhne GmbH' ), 'Safely XML-escapes special characters' );
era_assert( is_string( $xml ) && str_contains( $xml, '<ram:BasisQuantity unitCode="C62">1000</ram:BasisQuantity>' ), 'Uses BasisQuantity when 4-decimal unit price would lose cents (10.01 / 1000)' );
era_assert( is_string( $xml ) && str_contains( $xml, '<ram:TaxBasisTotalAmount>15.01</ram:TaxBasisTotalAmount>' ), 'Sums line total + shipping into TaxBasisTotalAmount' );
era_assert( is_string( $xml ) && str_contains( $xml, '<ram:GrandTotalAmount>17.86</ram:GrandTotalAmount>' ), 'Computes exact 19% VAT GrandTotalAmount (15.01 + 2.85)' );

// 6. Bruttopreise (19.99 EUR incl. 19% VAT x 3 = 59.97 gross -> net 50.39 + tax 9.58) + spaced VAT ID normalization
$brutto_xml = XRechnung_Builder::build_xml(
	array(
		'invoice_number'  => 'RE-2026-1002',
		'order_number'    => '1002',
		'issue_date'      => '20261206',
		'delivery_date'   => '20261206',
		'due_date'        => '20261220',
		'currency'        => 'EUR',
		'buyer_reference' => 'WC-1002',
		'is_paid'         => true,
		'order_total'     => 59.97,
		'seller'          => array(
			'name'               => 'Brutto Shop GmbH',
			'street'             => 'Hauptstraße 1',
			'postcode'           => '80331',
			'city'               => 'München',
			'country'            => 'DE',
			'vat_id'             => 'de 123 456 789',
			'contact_name'       => 'Max Mustermann',
			'contact_phone'      => '+49 89 123456',
			'contact_email'      => 'shop@brutto.example',
			'electronic_address' => 'rechnung@brutto.example',
		),
		'buyer'           => array(
			'name'     => 'Kunde GmbH',
			'street'   => 'Ring 5',
			'postcode' => '50667',
			'city'     => 'Köln',
			'country'  => 'DE',
			'email'    => 'kunde@example.de',
			'vat_id'   => 'de 987 654 321',
		),
		'payment'         => array(
			'type_code'   => '97',
			'reference'   => 'RE-2026-1002',
			'description' => 'Bereits bezahlt am 06.12.2026 (Stripe).',
		),
		'lines'           => array(
			array(
				'name'         => 'Brutto-Artikel (19,99 € inkl. 19 % MwSt.)',
				'quantity'     => 3,
				'unit_code'    => 'C62',
				'line_total'   => 50.39,
				'tax_category' => 'S',
				'tax_rate'     => 19.0,
			),
			array(
				'name'         => 'Gratis-Beilage (0,00 €)',
				'quantity'     => 1,
				'unit_code'    => 'C62',
				'line_total'   => 0.00,
				'tax_category' => 'Z',
				'tax_rate'     => 0.0,
			),
		),
	)
);
era_assert( is_string( $brutto_xml ) && str_contains( $brutto_xml, '<ram:ID schemeID="VA">DE123456789</ram:ID>' ), 'Strips spaces from Seller VAT ID in build_xml' );
era_assert( is_string( $brutto_xml ) && str_contains( $brutto_xml, '<ram:ID schemeID="VA">DE987654321</ram:ID>' ), 'Strips spaces from Buyer VAT ID in build_xml' );
era_assert( is_string( $brutto_xml ) && str_contains( $brutto_xml, '<ram:GrandTotalAmount>59.97</ram:GrandTotalAmount>' ), 'Matches exact Bruttopreise GrandTotalAmount (59.97)' );
era_assert( is_string( $brutto_xml ) && str_contains( $brutto_xml, '<ram:DuePayableAmount>0.00</ram:DuePayableAmount>' ), 'Marks paid order DuePayableAmount as 0.00' );

// 7. O saldo vem da API. A mensagem de transição deve desaparecer na virada UTC.
$before  = Validator_Page::free_plan_description( strtotime( '2026-12-31 23:59:59 UTC' ) );
$january = Validator_Page::free_plan_description( strtotime( '2027-01-01 00:00:00 UTC' ) );
$last    = Validator_Page::free_plan_description( strtotime( '2027-01-31 23:59:59 UTC' ) );
$after   = Validator_Page::free_plan_description( strtotime( '2027-02-01 00:00:00 UTC' ) );
era_assert( $before === $january && $last === $january, 'Shows the transition throughout January' );
era_assert( str_contains( $january, '15 credits per month and 1 active API key' ) && str_contains( $january, '1 January 2027 at 00:00 UTC' ) && str_contains( $january, '1 February 2027 at 00:00 UTC' ), 'Distinguishes both Free cohorts in UTC' );
era_assert( 'Free includes 15 credits per month and 1 active API key.' === $after, 'Shows the standard Free plan at the February boundary' );

// 8. As respostas são sintéticas. Nenhum teste de unidade usa a rede.
function era_mock_redirect( string $method, string $url, array $args ): array {
	$GLOBALS['era_test_requests'][] = array( $method, $url, $args['redirection'] ?? null, $args['sslverify'] ?? null );
	return array(
		'response' => array( 'code' => 307 ),
		'headers'  => array( 'location' => 'https://other.example.test/' ),
		'body'     => '',
	);
}
function wp_safe_remote_get( string $url, array $args ): array {
	return era_mock_redirect( 'GET', $url, $args );
}
function wp_safe_remote_post( string $url, array $args ): array {
	return era_mock_redirect( 'POST', $url, $args );
}
function wp_remote_retrieve_response_code( array $response ): int {
	return $response['response']['code'];
}
function wp_remote_retrieve_body( array $response ): string {
	return $response['body'];
}
function wp_remote_retrieve_header( array $response, string $key ): string {
	return $response['headers'][ $key ] ?? '';
}

$era_test_requests = array();
$no_key            = ( new Api_Client() )->get_account();
era_assert( is_wp_error( $no_key ) && 'erechnungsampel_missing_key' === $no_key->get_error_code() && empty( $era_test_requests ), 'Missing key fails locally' );
$seller_settings = array(
	'seller_name'             => 'Demo',
	'auto_generate_completed' => true,
);
update_option( Settings::OPTION_SETTINGS, array_merge( $seller_settings, array( 'base_url' => 'https://obsolete.example.test/' ) ) );
update_option( Settings::OPTION_API_KEY, 'demo' );
era_assert( ! array_key_exists( 'base_url', Settings::get_all() ), 'Legacy URL ignored before the first admin request' );
$client = new Api_Client();
foreach ( array( $client->get_account(), $client->validate( '<Invoice/>' ), $client->visualize( '<Invoice/>' ) ) as $result ) {
	era_assert( is_wp_error( $result ) && 307 === $result->get_error_data()['status'], 'Rejects HTTP redirects' );
}
era_assert(
	array(
		array( 'GET', 'https://api.erechnungsampel.de/v1/account', 0, true ),
		array( 'POST', 'https://api.erechnungsampel.de/v1/validate', 0, true ),
		array( 'POST', 'https://api.erechnungsampel.de/v1/visualize', 0, true ),
	) === $era_test_requests,
	'Uses only the three official HTTPS endpoints with certificate checks and redirects disabled'
);
Settings::remove_legacy_api_url();
Settings::remove_legacy_api_url();
era_assert( get_option( Settings::OPTION_SETTINGS ) === $seller_settings && 'demo' === Settings::get_api_key(), 'Upgrade removes only the legacy API URL and is idempotent' );

// 9. Conferir os metadados da distribuição e a tradução compilada.
$root       = dirname( __DIR__ );
$plugin     = file_get_contents( $root . '/erechnungsampel-for-woocommerce.php' );
$readme     = file_get_contents( $root . '/readme.txt' );
$version    = preg_quote( ERECHNUNGSAMPEL_WC_VERSION, '/' );
$textdomain = 'erechnungsampel-for-woocommerce';
era_assert( 1 === preg_match( '/^ \* Requires Plugins:\s+woocommerce\s*$/m', $plugin ), 'Declares WooCommerce as a dependency' );
era_assert( 1 === preg_match( '/^ \* Version:\s+' . $version . '\s*$/m', $plugin ) && 1 === preg_match( '/^Stable tag: ' . $version . '\s*$/m', $readme ) && str_contains( $plugin, "define( 'ERECHNUNGSAMPEL_WC_VERSION', '" . ERECHNUNGSAMPEL_WC_VERSION . "' );" ), 'Release versions match' );
foreach ( array( 'de_DE', 'de_DE_formal' ) as $locale ) {
	$mo = file_get_contents( $root . '/languages/' . $textdomain . '-' . $locale . '.mo' );
	era_assert( str_contains( $mo, $january ) && str_contains( $mo, $after ) && str_contains( $mo, '15 Credits pro Monat und 1 aktiven API-Schlüssel' ) && ! str_contains( $mo, '50 checks/' ), 'Compiled Free translation for ' . $locale );
}

echo "\nResults: {$passed} passed, {$failed} failed.\n";
exit( $failed > 0 ? 1 : 0 );
