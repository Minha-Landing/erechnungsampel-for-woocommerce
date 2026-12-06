<?php
/**
 * Standalone unit test suite (runs on PHP 8.1+ with zero external dependencies).
 *
 * @package ERechnungsAmpel\WooCommerce
 */

require_once __DIR__ . '/bootstrap.php';

use ERechnungsAmpel\WooCommerce\Api_Client;
use ERechnungsAmpel\WooCommerce\Settings;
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
$err = Api_Client::build_problem_error( 403, '{"code":"plan_without_api","title":"API not included","detail":"Upgrade to Pro"}', 'req-123' );
era_assert( 'erechnungsampel_plan_without_api' === $err->get_error_code(), 'Parses RFC 9457 error code' );
era_assert( str_contains( $err->get_error_message(), 'Upgrade to Pro' ), 'Parses RFC 9457 detail' );

// 3. Settings::sanitize & missing_seller_fields
$san = Settings::sanitize(
	array(
		'base_url'                  => 'https://api.erechnungsampel.de/',
		'language'                  => 'de',
		'seller_country'            => 'de',
		'seller_iban'               => 'de02 1203 0000 0000 2020 51',
		'seller_bic'                => 'byladem1001',
		'payment_terms_days'        => '30',
		'enable_checkout_fields'    => '1',
		'auto_generate_completed'   => '',
	)
);
era_assert( 'https://api.erechnungsampel.de' === $san['base_url'], 'Strips trailing slash from base_url' );
era_assert( 'DE' === $san['seller_country'], 'Normalizes country code to uppercase' );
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

echo "\nResults: {$passed} passed, {$failed} failed.\n";
exit( $failed > 0 ? 1 : 0 );
