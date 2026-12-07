<?php
/**
 * EN 16931 / XRechnung 3.0.2 CII (Cross Industry Invoice) XML builder.
 *
 * Designed as a pure, framework-independent builder accepting either a normalized
 * invoice data array or a WooCommerce WC_Order + Settings array, so every tax
 * scenario can be unit-tested and verified against the official KoSIT validator.
 *
 * @package ERechnungsAmpel\WooCommerce
 */

namespace ERechnungsAmpel\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Generates XRechnung 3.0.2 CII XML documents compliant with EN 16931.
 */
class XRechnung_Builder {

	private const NS_RSM = 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100';
	private const NS_RAM = 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100';
	private const NS_UDT = 'urn:un:unece:uncefact:data:standard:UnqualifiedDataType:100';
	private const NS_QDT = 'urn:un:unece:uncefact:data:standard:QualifiedDataType:100';

	/**
	 * Extracts normalized invoice data from a WooCommerce order and plugin settings.
	 *
	 * @param \WC_Order            $order    WooCommerce order object (HPOS-compatible).
	 * @param array<string, mixed> $settings Plugin settings array.
	 * @return array<string, mixed>
	 */
	public static function from_wc_order( \WC_Order $order, array $settings ): array {
		$prefix         = isset( $settings['invoice_prefix'] ) ? (string) $settings['invoice_prefix'] : 'RE-';
		$order_number   = (string) $order->get_order_number();
		$stored_inv_num = (string) $order->get_meta( '_erechnungsampel_wc_invoice_number', true );
		$invoice_number = '' !== $stored_inv_num ? $stored_inv_num : ( $prefix . $order_number );

		$created       = $order->get_date_created();
		$issue_ts      = $created ? $created->getTimestamp() : time();
		$issue_date    = gmdate( 'Ymd', $issue_ts );
		$delivery_date = $issue_date;

		$paid_date = $order->get_date_paid();
		$is_paid   = ( null !== $paid_date ) || $order->is_paid();

		$terms_days = isset( $settings['payment_terms_days'] ) ? max( 0, (int) $settings['payment_terms_days'] ) : 14;
		$due_ts     = $issue_ts + ( $terms_days * 86400 );
		$due_date   = gmdate( 'Ymd', $due_ts );

		$kleinunternehmer      = ! empty( $settings['kleinunternehmer'] );
		$kleinunternehmer_note = ! empty( $settings['kleinunternehmer_note'] )
			? (string) $settings['kleinunternehmer_note']
			: 'Gemäß § 19 UStG wird keine Umsatzsteuer berechnet.';

		// Buyer reference (BT-10, mandatory in XRechnung BR-DE-15).
		// Reads plugin meta first, then WooCommerce Block Checkout Additional Field meta.
		$buyer_ref = trim( (string) $order->get_meta( '_erechnungsampel_wc_buyer_reference', true ) );
		if ( '' === $buyer_ref ) {
			$buyer_ref = trim( (string) $order->get_meta( '_wc_other/erechnungsampel/buyer-reference', true ) );
		}
		if ( '' === $buyer_ref ) {
			$buyer_ref = 'WC-' . $order_number;
		}

		// Buyer VAT ID (BT-48, optional). Reads plugin meta, Block Checkout field, and common EU VAT plugins.
		$buyer_vat_id = trim( (string) $order->get_meta( '_erechnungsampel_wc_buyer_vat_id', true ) );
		if ( '' === $buyer_vat_id ) {
			foreach ( array( '_wc_other/erechnungsampel/buyer-vat-id', '_billing_vat_id', '_vat_number', 'vat_number', '_billing_eu_vat_number' ) as $compat_key ) {
				$candidate = trim( (string) $order->get_meta( $compat_key, true ) );
				if ( '' !== $candidate ) {
					$buyer_vat_id = $candidate;
					break;
				}
			}
		}
		$buyer_vat_id = strtoupper( preg_replace( '/\s+/', '', $buyer_vat_id ) ?? '' );

		$buyer_company = trim( (string) $order->get_billing_company() );
		$buyer_person  = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		$buyer_name    = '' !== $buyer_company ? $buyer_company : ( '' !== $buyer_person ? $buyer_person : 'Kunde #' . $order_number );

		$buyer_country = strtoupper( trim( (string) $order->get_billing_country() ) );
		if ( 2 !== strlen( $buyer_country ) ) {
			$buyer_country = 'DE';
		}

		$buyer_email = trim( (string) $order->get_billing_email() );
		if ( '' === $buyer_email ) {
			$buyer_email = (string) ( $settings['seller_electronic_address'] ?? $settings['seller_contact_email'] ?? '' );
		}

		// Map line items from WooCommerce order products.
		$lines = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! ( $item instanceof \WC_Order_Item_Product ) ) {
				continue;
			}
			$qty        = max( 0.0001, (float) $item->get_quantity() );
			$line_total = round( (float) $item->get_total(), 2 );
			$line_tax   = round( (float) $item->get_total_tax(), 2 );
			$tax_info   = self::resolve_tax_info( $line_total, $line_tax, $kleinunternehmer, $kleinunternehmer_note );

			$lines[] = array(
				'name'             => trim( (string) $item->get_name() ) ?: 'Position',
				'quantity'         => $qty,
				'unit_code'        => 'C62',
				'line_total'       => $line_total,
				'tax_category'     => $tax_info['category'],
				'tax_rate'         => $tax_info['rate'],
				'exemption_reason' => $tax_info['exemption_reason'],
			);
		}

		// Document-level charges (shipping + positive fees) and allowances (negative fees).
		$charges    = array();
		$allowances = array();

		foreach ( $order->get_shipping_methods() as $shipping_item ) {
			$amount = round( (float) $shipping_item->get_total(), 2 );
			if ( $amount <= 0.0 ) {
				continue;
			}
			$tax      = round( (float) $shipping_item->get_total_tax(), 2 );
			$tax_info = self::resolve_tax_info( $amount, $tax, $kleinunternehmer, $kleinunternehmer_note );
			$charges[] = array(
				'reason'           => trim( (string) $shipping_item->get_name() ) ?: 'Versandkosten',
				'reason_code'      => 'FC',
				'amount'           => $amount,
				'tax_category'     => $tax_info['category'],
				'tax_rate'         => $tax_info['rate'],
				'exemption_reason' => $tax_info['exemption_reason'],
			);
		}

		foreach ( $order->get_fees() as $fee_item ) {
			$amount = round( (float) $fee_item->get_total(), 2 );
			if ( 0.0 === $amount ) {
				continue;
			}
			$tax      = round( abs( (float) $fee_item->get_total_tax() ), 2 );
			$tax_info = self::resolve_tax_info( abs( $amount ), $tax, $kleinunternehmer, $kleinunternehmer_note );
			if ( $amount > 0.0 ) {
				$charges[] = array(
					'reason'           => trim( (string) $fee_item->get_name() ) ?: 'Gebühr',
					'reason_code'      => 'SAA',
					'amount'           => $amount,
					'tax_category'     => $tax_info['category'],
					'tax_rate'         => $tax_info['rate'],
					'exemption_reason' => $tax_info['exemption_reason'],
				);
			} else {
				$allowances[] = array(
					'reason'           => trim( (string) $fee_item->get_name() ) ?: 'Rabatt',
					'reason_code'      => '95',
					'amount'           => abs( $amount ),
					'tax_category'     => $tax_info['category'],
					'tax_rate'         => $tax_info['rate'],
					'exemption_reason' => $tax_info['exemption_reason'],
				);
			}
		}

		// Payment means mapping (BR-DE-17, BR-DE-23, BR-DE-24).
		// Code 58 (SEPA Credit Transfer) is used whenever IBAN is configured.
		// Code 97 (Clearing / settled online payment) avoids BR-DE-23-a (IBAN) and BR-DE-24-a (card PAN).
		$iban              = strtoupper( preg_replace( '/\s+/', '', (string) ( $settings['seller_iban'] ?? '' ) ) ?? '' );
		$bic               = strtoupper( preg_replace( '/\s+/', '', (string) ( $settings['seller_bic'] ?? '' ) ) ?? '' );
		$payment_type_code = '' !== $iban ? '58' : '97';

		$payment_description = $is_paid
			? sprintf(
				'Bereits bezahlt am %s (%s).',
				gmdate( 'd.m.Y', $paid_date ? $paid_date->getTimestamp() : $issue_ts ),
				trim( (string) $order->get_payment_method_title() ) ?: 'Online-Zahlung'
			)
			: sprintf(
				'Zahlbar innerhalb von %d Tagen ohne Abzug.',
				$terms_days
			);

		$order_grand_total = round( (float) $order->get_total(), 2 );

		return array(
			'invoice_number' => $invoice_number,
			'order_number'   => $order_number,
			'type_code'      => '380',
			'issue_date'     => $issue_date,
			'delivery_date'  => $delivery_date,
			'due_date'       => $due_date,
			'currency'       => strtoupper( (string) $order->get_currency() ) ?: 'EUR',
			'buyer_reference'=> $buyer_ref,
			'is_paid'        => $is_paid,
			'order_total'    => $order_grand_total,
			'legal_note'     => (string) ( $settings['seller_legal_note'] ?? '' ),
			'seller'         => array(
				'name'               => (string) ( $settings['seller_name'] ?? '' ),
				'street'             => (string) ( $settings['seller_street'] ?? '' ),
				'postcode'           => (string) ( $settings['seller_postcode'] ?? '' ),
				'city'               => (string) ( $settings['seller_city'] ?? '' ),
				'country'            => strtoupper( (string) ( $settings['seller_country'] ?? 'DE' ) ) ?: 'DE',
				'vat_id'             => (string) ( $settings['seller_vat_id'] ?? '' ),
				'tax_number'         => (string) ( $settings['seller_tax_number'] ?? '' ),
				'contact_name'       => (string) ( $settings['seller_contact_name'] ?? '' ),
				'contact_phone'      => (string) ( $settings['seller_contact_phone'] ?? '' ),
				'contact_email'      => (string) ( $settings['seller_contact_email'] ?? '' ),
				'electronic_address' => (string) ( $settings['seller_electronic_address'] ?? $settings['seller_contact_email'] ?? '' ),
			),
			'buyer'          => array(
				'name'               => $buyer_name,
				'contact_name'       => ( '' !== $buyer_company && '' !== $buyer_person ) ? $buyer_person : '',
				'street'             => trim( (string) $order->get_billing_address_1() ),
				'street_2'           => trim( (string) $order->get_billing_address_2() ),
				'postcode'           => trim( (string) $order->get_billing_postcode() ),
				'city'               => trim( (string) $order->get_billing_city() ),
				'country'            => $buyer_country,
				'email'              => $buyer_email,
				'vat_id'             => $buyer_vat_id,
			),
			'payment'        => array(
				'type_code'      => $payment_type_code,
				'iban'           => $iban,
				'bic'            => $bic,
				'account_holder' => (string) ( $settings['seller_account_holder'] ?? $settings['seller_name'] ?? '' ),
				'reference'      => $invoice_number,
				'description'    => $payment_description,
			),
			'lines'          => $lines,
			'charges'        => $charges,
			'allowances'     => $allowances,
		);
	}

	/**
	 * Checks which mandatory EN 16931 / XRechnung buyer billing fields are missing on a WooCommerce order.
	 *
	 * Prevents wasting a KoSIT validation credit on digital/virtual orders missing postcode or city (BR-DE-8 / BR-DE-9 / BR-11).
	 *
	 * @param \WC_Order $order WooCommerce order.
	 * @return array<int, string> List of human-readable missing buyer field labels.
	 */
	public static function missing_buyer_fields( \WC_Order $order ): array {
		$missing = array();

		$company = trim( (string) $order->get_billing_company() );
		$person  = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		if ( '' === $company && '' === $person ) {
			$missing[] = __( 'Buyer Name or Company (BT-44)', 'erechnungsampel-for-woocommerce' );
		}
		if ( '' === trim( (string) $order->get_billing_postcode() ) ) {
			$missing[] = __( 'Buyer Postcode (BT-53)', 'erechnungsampel-for-woocommerce' );
		}
		if ( '' === trim( (string) $order->get_billing_city() ) ) {
			$missing[] = __( 'Buyer City (BT-52)', 'erechnungsampel-for-woocommerce' );
		}
		$country = strtoupper( trim( (string) $order->get_billing_country() ) );
		if ( 2 !== strlen( $country ) ) {
			$missing[] = __( 'Buyer Country Code (BT-55)', 'erechnungsampel-for-woocommerce' );
		}

		return $missing;
	}

	/**
	 * Builds a complete XRechnung 3.0.2 CII XML string from a normalized invoice payload.
	 *
	 * @param array<string, mixed> $data Normalized invoice data.
	 * @return string|\WP_Error UTF-8 XML string or WP_Error when required structure is empty.
	 */
	public static function build_xml( array $data ) {
		if ( empty( $data['lines'] ) || ! is_array( $data['lines'] ) ) {
			return new \WP_Error(
				'erechnungsampel_no_lines',
				__( 'Cannot create an XRechnung XML because the order contains no line items.', 'erechnungsampel-for-woocommerce' )
			);
		}

		$dom                     = new \DOMDocument( '1.0', 'UTF-8' );
		$dom->formatOutput       = true;
		$dom->preserveWhiteSpace = false;

		$root = $dom->createElementNS( self::NS_RSM, 'rsm:CrossIndustryInvoice' );
		$root->setAttributeNS( 'http://www.w3.org/2000/xmlns/', 'xmlns:ram', self::NS_RAM );
		$root->setAttributeNS( 'http://www.w3.org/2000/xmlns/', 'xmlns:udt', self::NS_UDT );
		$root->setAttributeNS( 'http://www.w3.org/2000/xmlns/', 'xmlns:qdt', self::NS_QDT );
		$dom->appendChild( $root );

		// 1. ExchangedDocumentContext (XRechnung 3.0.2 profile + Peppol business process).
		$ctx = self::append_el( $dom, $root, self::NS_RSM, 'rsm:ExchangedDocumentContext' );
		$bp  = self::append_el( $dom, $ctx, self::NS_RAM, 'ram:BusinessProcessSpecifiedDocumentContextParameter' );
		self::append_text( $dom, $bp, self::NS_RAM, 'ram:ID', 'urn:fdc:peppol.eu:2017:poacc:billing:01:1.0' );
		$gl = self::append_el( $dom, $ctx, self::NS_RAM, 'ram:GuidelineSpecifiedDocumentContextParameter' );
		self::append_text( $dom, $gl, self::NS_RAM, 'ram:ID', 'urn:cen.eu:en16931:2017#compliant#urn:xeinkauf.de:kosit:xrechnung_3.0' );

		// 2. ExchangedDocument.
		$doc = self::append_el( $dom, $root, self::NS_RSM, 'rsm:ExchangedDocument' );
		self::append_text( $dom, $doc, self::NS_RAM, 'ram:ID', (string) ( $data['invoice_number'] ?? '' ) );
		self::append_text( $dom, $doc, self::NS_RAM, 'ram:TypeCode', (string) ( $data['type_code'] ?? '380' ) );
		$issue_el = self::append_el( $dom, $doc, self::NS_RAM, 'ram:IssueDateTime' );
		$issue_dt = self::append_text( $dom, $issue_el, self::NS_UDT, 'udt:DateTimeString', (string) ( $data['issue_date'] ?? gmdate( 'Ymd' ) ) );
		$issue_dt->setAttribute( 'format', '102' );

		if ( ! empty( $data['legal_note'] ) ) {
			$note = self::append_el( $dom, $doc, self::NS_RAM, 'ram:IncludedNote' );
			self::append_text( $dom, $note, self::NS_RAM, 'ram:Content', (string) $data['legal_note'] );
			self::append_text( $dom, $note, self::NS_RAM, 'ram:SubjectCode', 'REG' );
		}

		// 3. SupplyChainTradeTransaction.
		$tx = self::append_el( $dom, $root, self::NS_RSM, 'rsm:SupplyChainTradeTransaction' );

		// Aggregate tax buckets & line sums with strict cent-accurate EN 16931 math.
		$line_total_sum = 0.0;
		$tax_buckets    = array();

		$line_idx = 0;
		foreach ( $data['lines'] as $line ) {
			++$line_idx;
			$qty        = max( 0.0001, (float) ( $line['quantity'] ?? 1 ) );
			$line_total = round( (float) ( $line['line_total'] ?? 0.0 ), 2 );
			$unit_code  = (string) ( $line['unit_code'] ?? 'C62' );
			$tax_cat    = (string) ( $line['tax_category'] ?? 'S' );
			$tax_rate   = round( (float) ( $line['tax_rate'] ?? 0.0 ), 2 );
			$exempt_rsn = (string) ( $line['exemption_reason'] ?? '' );

			$line_total_sum = round( $line_total_sum + $line_total, 2 );
			self::accumulate_tax_bucket( $tax_buckets, $tax_cat, $tax_rate, $line_total, $exempt_rsn );

			// Compute exact unit price & optional BasisQuantity so BR-27 & BR-CO-10 always match.
			$net_price       = round( $line_total / $qty, 4 );
			$basis_quantity  = null;
			if ( round( $net_price * $qty, 2 ) !== $line_total ) {
				// Use BasisQuantity = qty with ChargeAmount = line_total for exact division.
				$net_price      = $line_total;
				$basis_quantity = $qty;
			}

			$item_el = self::append_el( $dom, $tx, self::NS_RAM, 'ram:IncludedSupplyChainTradeLineItem' );

			$assoc = self::append_el( $dom, $item_el, self::NS_RAM, 'ram:AssociatedDocumentLineDocument' );
			self::append_text( $dom, $assoc, self::NS_RAM, 'ram:LineID', (string) $line_idx );

			$prod = self::append_el( $dom, $item_el, self::NS_RAM, 'ram:SpecifiedTradeProduct' );
			self::append_text( $dom, $prod, self::NS_RAM, 'ram:Name', (string) ( $line['name'] ?? 'Position' ) );

			$agree = self::append_el( $dom, $item_el, self::NS_RAM, 'ram:SpecifiedLineTradeAgreement' );
			$price = self::append_el( $dom, $agree, self::NS_RAM, 'ram:NetPriceProductTradePrice' );
			self::append_text( $dom, $price, self::NS_RAM, 'ram:ChargeAmount', self::format_price( $net_price ) );
			if ( null !== $basis_quantity ) {
				$bq = self::append_text( $dom, $price, self::NS_RAM, 'ram:BasisQuantity', self::format_qty( $basis_quantity ) );
				$bq->setAttribute( 'unitCode', $unit_code );
			}

			$deliv = self::append_el( $dom, $item_el, self::NS_RAM, 'ram:SpecifiedLineTradeDelivery' );
			$qty_el = self::append_text( $dom, $deliv, self::NS_RAM, 'ram:BilledQuantity', self::format_qty( $qty ) );
			$qty_el->setAttribute( 'unitCode', $unit_code );

			$lset = self::append_el( $dom, $item_el, self::NS_RAM, 'ram:SpecifiedLineTradeSettlement' );
			$ltax = self::append_el( $dom, $lset, self::NS_RAM, 'ram:ApplicableTradeTax' );
			self::append_text( $dom, $ltax, self::NS_RAM, 'ram:TypeCode', 'VAT' );
			self::append_text( $dom, $ltax, self::NS_RAM, 'ram:CategoryCode', $tax_cat );
			if ( 'O' !== $tax_cat ) {
				self::append_text( $dom, $ltax, self::NS_RAM, 'ram:RateApplicablePercent', self::format_rate( $tax_rate ) );
			}

			$lsum = self::append_el( $dom, $lset, self::NS_RAM, 'ram:SpecifiedTradeSettlementLineMonetarySummation' );
			self::append_text( $dom, $lsum, self::NS_RAM, 'ram:LineTotalAmount', self::format_amount( $line_total ) );
		}

		// Accumulate document-level charges & allowances into tax buckets.
		$charges          = is_array( $data['charges'] ?? null ) ? $data['charges'] : array();
		$allowances       = is_array( $data['allowances'] ?? null ) ? $data['allowances'] : array();
		$charge_total     = 0.0;
		$allowance_total  = 0.0;

		foreach ( $charges as $chg ) {
			$amt          = round( (float) ( $chg['amount'] ?? 0.0 ), 2 );
			$charge_total = round( $charge_total + $amt, 2 );
			self::accumulate_tax_bucket(
				$tax_buckets,
				(string) ( $chg['tax_category'] ?? 'S' ),
				round( (float) ( $chg['tax_rate'] ?? 0.0 ), 2 ),
				$amt,
				(string) ( $chg['exemption_reason'] ?? '' )
			);
		}
		foreach ( $allowances as $alw ) {
			$amt             = round( (float) ( $alw['amount'] ?? 0.0 ), 2 );
			$allowance_total = round( $allowance_total + $amt, 2 );
			self::accumulate_tax_bucket(
				$tax_buckets,
				(string) ( $alw['tax_category'] ?? 'S' ),
				round( (float) ( $alw['tax_rate'] ?? 0.0 ), 2 ),
				-$amt,
				(string) ( $alw['exemption_reason'] ?? '' )
			);
		}

		// 3a. ApplicableHeaderTradeAgreement.
		$hdr_agree = self::append_el( $dom, $tx, self::NS_RAM, 'ram:ApplicableHeaderTradeAgreement' );
		self::append_text( $dom, $hdr_agree, self::NS_RAM, 'ram:BuyerReference', (string) ( $data['buyer_reference'] ?? '' ) );

		// SellerTradeParty.
		$seller    = is_array( $data['seller'] ?? null ) ? $data['seller'] : array();
		$seller_el = self::append_el( $dom, $hdr_agree, self::NS_RAM, 'ram:SellerTradeParty' );
		// BR-CO-26: if Seller VAT ID (BT-31) is omitted (e.g. Kleinunternehmer), BT-29 Seller ID must be present.
		if ( empty( $seller['vat_id'] ) ) {
			$seller_id = ! empty( $seller['seller_id'] )
				? (string) $seller['seller_id']
				: ( ! empty( $seller['tax_number'] ) ? (string) $seller['tax_number'] : 'SELLER-1' );
			self::append_text( $dom, $seller_el, self::NS_RAM, 'ram:ID', $seller_id );
		}
		self::append_text( $dom, $seller_el, self::NS_RAM, 'ram:Name', (string) ( $seller['name'] ?? '' ) );

		$s_contact = self::append_el( $dom, $seller_el, self::NS_RAM, 'ram:DefinedTradeContact' );
		self::append_text( $dom, $s_contact, self::NS_RAM, 'ram:PersonName', (string) ( $seller['contact_name'] ?? '' ) );
		$s_tel = self::append_el( $dom, $s_contact, self::NS_RAM, 'ram:TelephoneUniversalCommunication' );
		self::append_text( $dom, $s_tel, self::NS_RAM, 'ram:CompleteNumber', (string) ( $seller['contact_phone'] ?? '' ) );
		$s_email = self::append_el( $dom, $s_contact, self::NS_RAM, 'ram:EmailURIUniversalCommunication' );
		self::append_text( $dom, $s_email, self::NS_RAM, 'ram:URIID', (string) ( $seller['contact_email'] ?? '' ) );

		$s_addr = self::append_el( $dom, $seller_el, self::NS_RAM, 'ram:PostalTradeAddress' );
		if ( ! empty( $seller['postcode'] ) ) {
			self::append_text( $dom, $s_addr, self::NS_RAM, 'ram:PostcodeCode', (string) $seller['postcode'] );
		}
		if ( ! empty( $seller['street'] ) ) {
			self::append_text( $dom, $s_addr, self::NS_RAM, 'ram:LineOne', (string) $seller['street'] );
		}
		if ( ! empty( $seller['city'] ) ) {
			self::append_text( $dom, $s_addr, self::NS_RAM, 'ram:CityName', (string) $seller['city'] );
		}
		self::append_text( $dom, $s_addr, self::NS_RAM, 'ram:CountryID', (string) ( $seller['country'] ?? 'DE' ) );

		if ( ! empty( $seller['electronic_address'] ) ) {
			$s_uri   = self::append_el( $dom, $seller_el, self::NS_RAM, 'ram:URIUniversalCommunication' );
			$s_uriid = self::append_text( $dom, $s_uri, self::NS_RAM, 'ram:URIID', (string) $seller['electronic_address'] );
			$s_uriid->setAttribute( 'schemeID', 'EM' );
		}

		$seller_vat_id = strtoupper( preg_replace( '/\s+/', '', (string) ( $seller['vat_id'] ?? '' ) ) ?? '' );
		if ( '' !== $seller_vat_id ) {
			$s_va   = self::append_el( $dom, $seller_el, self::NS_RAM, 'ram:SpecifiedTaxRegistration' );
			$s_vaid = self::append_text( $dom, $s_va, self::NS_RAM, 'ram:ID', $seller_vat_id );
			$s_vaid->setAttribute( 'schemeID', 'VA' );
		}
		if ( ! empty( $seller['tax_number'] ) ) {
			$s_fc   = self::append_el( $dom, $seller_el, self::NS_RAM, 'ram:SpecifiedTaxRegistration' );
			$s_fcid = self::append_text( $dom, $s_fc, self::NS_RAM, 'ram:ID', (string) $seller['tax_number'] );
			$s_fcid->setAttribute( 'schemeID', 'FC' );
		}

		// BuyerTradeParty.
		$buyer    = is_array( $data['buyer'] ?? null ) ? $data['buyer'] : array();
		$buyer_el = self::append_el( $dom, $hdr_agree, self::NS_RAM, 'ram:BuyerTradeParty' );
		self::append_text( $dom, $buyer_el, self::NS_RAM, 'ram:Name', (string) ( $buyer['name'] ?? '' ) );

		if ( ! empty( $buyer['contact_name'] ) ) {
			$b_contact = self::append_el( $dom, $buyer_el, self::NS_RAM, 'ram:DefinedTradeContact' );
			self::append_text( $dom, $b_contact, self::NS_RAM, 'ram:PersonName', (string) $buyer['contact_name'] );
		}

		$b_addr = self::append_el( $dom, $buyer_el, self::NS_RAM, 'ram:PostalTradeAddress' );
		if ( ! empty( $buyer['postcode'] ) ) {
			self::append_text( $dom, $b_addr, self::NS_RAM, 'ram:PostcodeCode', (string) $buyer['postcode'] );
		}
		if ( ! empty( $buyer['street'] ) ) {
			self::append_text( $dom, $b_addr, self::NS_RAM, 'ram:LineOne', (string) $buyer['street'] );
		}
		if ( ! empty( $buyer['street_2'] ) ) {
			self::append_text( $dom, $b_addr, self::NS_RAM, 'ram:LineTwo', (string) $buyer['street_2'] );
		}
		if ( ! empty( $buyer['city'] ) ) {
			self::append_text( $dom, $b_addr, self::NS_RAM, 'ram:CityName', (string) $buyer['city'] );
		}
		self::append_text( $dom, $b_addr, self::NS_RAM, 'ram:CountryID', (string) ( $buyer['country'] ?? 'DE' ) );

		if ( ! empty( $buyer['email'] ) ) {
			$b_uri   = self::append_el( $dom, $buyer_el, self::NS_RAM, 'ram:URIUniversalCommunication' );
			$b_uriid = self::append_text( $dom, $b_uri, self::NS_RAM, 'ram:URIID', (string) $buyer['email'] );
			$b_uriid->setAttribute( 'schemeID', 'EM' );
		}

		$buyer_vat_clean = strtoupper( preg_replace( '/\s+/', '', (string) ( $buyer['vat_id'] ?? '' ) ) ?? '' );
		if ( '' !== $buyer_vat_clean ) {
			$b_va   = self::append_el( $dom, $buyer_el, self::NS_RAM, 'ram:SpecifiedTaxRegistration' );
			$b_vaid = self::append_text( $dom, $b_va, self::NS_RAM, 'ram:ID', $buyer_vat_clean );
			$b_vaid->setAttribute( 'schemeID', 'VA' );
		}

		if ( ! empty( $data['order_number'] ) ) {
			$order_ref = self::append_el( $dom, $hdr_agree, self::NS_RAM, 'ram:BuyerOrderReferencedDocument' );
			self::append_text( $dom, $order_ref, self::NS_RAM, 'ram:IssuerAssignedID', (string) $data['order_number'] );
		}

		// 3b. ApplicableHeaderTradeDelivery.
		$hdr_deliv = self::append_el( $dom, $tx, self::NS_RAM, 'ram:ApplicableHeaderTradeDelivery' );
		if ( ! empty( $data['delivery_date'] ) ) {
			$ev = self::append_el( $dom, $hdr_deliv, self::NS_RAM, 'ram:ActualDeliverySupplyChainEvent' );
			$oc = self::append_el( $dom, $ev, self::NS_RAM, 'ram:OccurrenceDateTime' );
			$dt = self::append_text( $dom, $oc, self::NS_UDT, 'udt:DateTimeString', (string) $data['delivery_date'] );
			$dt->setAttribute( 'format', '102' );
		}

		// 3c. ApplicableHeaderTradeSettlement.
		$currency = (string) ( $data['currency'] ?? 'EUR' );
		$payment  = is_array( $data['payment'] ?? null ) ? $data['payment'] : array();
		$hdr_set  = self::append_el( $dom, $tx, self::NS_RAM, 'ram:ApplicableHeaderTradeSettlement' );

		if ( ! empty( $payment['reference'] ) ) {
			self::append_text( $dom, $hdr_set, self::NS_RAM, 'ram:PaymentReference', (string) $payment['reference'] );
		}
		self::append_text( $dom, $hdr_set, self::NS_RAM, 'ram:InvoiceCurrencyCode', $currency );

		// Payment means (BR-DE-17, BR-DE-23, BR-DE-24).
		$pm      = self::append_el( $dom, $hdr_set, self::NS_RAM, 'ram:SpecifiedTradeSettlementPaymentMeans' );
		$pm_code = (string) ( $payment['type_code'] ?? '58' );
		$pm_iban = (string) ( $payment['iban'] ?? '' );
		if ( in_array( $pm_code, array( '30', '58' ), true ) && '' === $pm_iban ) {
			$pm_code = '97';
		} elseif ( in_array( $pm_code, array( '48', '54', '55' ), true ) ) {
			// Card codes require BG-18 payment card details (BR-DE-24-a); use 97 when card details are not stored.
			$pm_code = '97';
		}
		self::append_text( $dom, $pm, self::NS_RAM, 'ram:TypeCode', $pm_code );
		if ( '' !== $pm_iban ) {
			$acct = self::append_el( $dom, $pm, self::NS_RAM, 'ram:PayeePartyCreditorFinancialAccount' );
			self::append_text( $dom, $acct, self::NS_RAM, 'ram:IBANID', $pm_iban );
			if ( ! empty( $payment['account_holder'] ) ) {
				self::append_text( $dom, $acct, self::NS_RAM, 'ram:AccountName', (string) $payment['account_holder'] );
			}
			if ( ! empty( $payment['bic'] ) ) {
				$inst = self::append_el( $dom, $pm, self::NS_RAM, 'ram:PayeeSpecifiedCreditorFinancialInstitution' );
				self::append_text( $dom, $inst, self::NS_RAM, 'ram:BICID', (string) $payment['bic'] );
			}
		}

		// ApplicableTradeTax breakdown (ordered deterministically).
		ksort( $tax_buckets );
		$tax_total = 0.0;
		foreach ( $tax_buckets as $bucket ) {
			$basis = round( (float) $bucket['basis'], 2 );
			$rate  = round( (float) $bucket['rate'], 2 );
			$cat   = (string) $bucket['category'];
			$calc  = ( 'S' === $cat ) ? round( $basis * $rate / 100.0, 2 ) : 0.0;

			$tax_total = round( $tax_total + $calc, 2 );

			$tt = self::append_el( $dom, $hdr_set, self::NS_RAM, 'ram:ApplicableTradeTax' );
			self::append_text( $dom, $tt, self::NS_RAM, 'ram:CalculatedAmount', self::format_amount( $calc ) );
			self::append_text( $dom, $tt, self::NS_RAM, 'ram:TypeCode', 'VAT' );
			if ( in_array( $cat, array( 'E', 'AE', 'K', 'G', 'O' ), true ) && ! empty( $bucket['exemption_reason'] ) ) {
				self::append_text( $dom, $tt, self::NS_RAM, 'ram:ExemptionReason', (string) $bucket['exemption_reason'] );
			}
			self::append_text( $dom, $tt, self::NS_RAM, 'ram:BasisAmount', self::format_amount( $basis ) );
			self::append_text( $dom, $tt, self::NS_RAM, 'ram:CategoryCode', $cat );
			if ( 'O' !== $cat ) {
				self::append_text( $dom, $tt, self::NS_RAM, 'ram:RateApplicablePercent', self::format_rate( $rate ) );
			}
		}

		// Document-level allowances & charges (AFTER ApplicableTradeTax, BEFORE SpecifiedTradePaymentTerms per CII D16B XSD).
		foreach ( $allowances as $alw ) {
			self::append_allowance_charge( $dom, $hdr_set, false, $alw );
		}
		foreach ( $charges as $chg ) {
			self::append_allowance_charge( $dom, $hdr_set, true, $chg );
		}

		// Monetary summation (strictly satisfies BR-CO-10, BR-CO-13, BR-CO-14, BR-CO-15, BR-CO-16).
		$tax_basis_total = round( $line_total_sum - $allowance_total + $charge_total, 2 );
		$grand_total     = round( $tax_basis_total + $tax_total, 2 );

		// Handle optional 1-cent WooCommerce rounding difference via BT-114 (RoundingAmount).
		$rounding_amount = 0.0;
		if ( isset( $data['order_total'] ) && is_numeric( $data['order_total'] ) ) {
			$diff = round( (float) $data['order_total'] - $grand_total, 2 );
			if ( abs( $diff ) > 0.0 && abs( $diff ) <= 0.05 ) {
				$rounding_amount = $diff;
				$grand_total     = round( $grand_total + $rounding_amount, 2 );
			}
		}

		$is_paid     = ! empty( $data['is_paid'] );
		$prepaid     = $is_paid ? $grand_total : 0.0;
		$due_payable = round( $grand_total - $prepaid, 2 );

		// SpecifiedTradePaymentTerms (BR-DE-1 / BR-CO-25).
		$terms_el = self::append_el( $dom, $hdr_set, self::NS_RAM, 'ram:SpecifiedTradePaymentTerms' );
		if ( ! empty( $payment['description'] ) ) {
			self::append_text( $dom, $terms_el, self::NS_RAM, 'ram:Description', (string) $payment['description'] );
		}
		if ( $due_payable > 0.0 && ! empty( $data['due_date'] ) ) {
			$due_el = self::append_el( $dom, $terms_el, self::NS_RAM, 'ram:DueDateDateTime' );
			$due_dt = self::append_text( $dom, $due_el, self::NS_UDT, 'udt:DateTimeString', (string) $data['due_date'] );
			$due_dt->setAttribute( 'format', '102' );
		}

		$sum = self::append_el( $dom, $hdr_set, self::NS_RAM, 'ram:SpecifiedTradeSettlementHeaderMonetarySummation' );
		self::append_text( $dom, $sum, self::NS_RAM, 'ram:LineTotalAmount', self::format_amount( $line_total_sum ) );
		if ( $charge_total > 0.0 ) {
			self::append_text( $dom, $sum, self::NS_RAM, 'ram:ChargeTotalAmount', self::format_amount( $charge_total ) );
		}
		if ( $allowance_total > 0.0 ) {
			self::append_text( $dom, $sum, self::NS_RAM, 'ram:AllowanceTotalAmount', self::format_amount( $allowance_total ) );
		}
		self::append_text( $dom, $sum, self::NS_RAM, 'ram:TaxBasisTotalAmount', self::format_amount( $tax_basis_total ) );
		$tt_el = self::append_text( $dom, $sum, self::NS_RAM, 'ram:TaxTotalAmount', self::format_amount( $tax_total ) );
		$tt_el->setAttribute( 'currencyID', $currency );
		if ( 0.0 !== $rounding_amount ) {
			self::append_text( $dom, $sum, self::NS_RAM, 'ram:RoundingAmount', self::format_amount( $rounding_amount ) );
		}
		self::append_text( $dom, $sum, self::NS_RAM, 'ram:GrandTotalAmount', self::format_amount( $grand_total ) );
		if ( $prepaid > 0.0 ) {
			self::append_text( $dom, $sum, self::NS_RAM, 'ram:TotalPrepaidAmount', self::format_amount( $prepaid ) );
		}
		self::append_text( $dom, $sum, self::NS_RAM, 'ram:DuePayableAmount', self::format_amount( $due_payable ) );

		$xml = $dom->saveXML();
		if ( false === $xml ) {
			return new \WP_Error(
				'erechnungsampel_xml_failed',
				__( 'Failed to serialize XRechnung XML document.', 'erechnungsampel-for-woocommerce' )
			);
		}

		return $xml;
	}

	/**
	 * Resolves EN 16931 VAT category and rate from net amount, tax amount, and Kleinunternehmer flag.
	 *
	 * @param float  $net                   Net amount.
	 * @param float  $tax                   Tax amount.
	 * @param bool   $kleinunternehmer      Whether § 19 UStG exempt applies.
	 * @param string $kleinunternehmer_note Exemption reason text.
	 * @return array{category: string, rate: float, exemption_reason: string}
	 */
	public static function resolve_tax_info( float $net, float $tax, bool $kleinunternehmer, string $kleinunternehmer_note ): array {
		if ( $kleinunternehmer ) {
			return array(
				'category'         => 'E',
				'rate'             => 0.0,
				'exemption_reason' => $kleinunternehmer_note,
			);
		}

		if ( abs( $tax ) < 0.005 || abs( $net ) < 0.005 ) {
			return array(
				'category'         => 'Z',
				'rate'             => 0.0,
				'exemption_reason' => '',
			);
		}

		$raw_rate = ( abs( $tax ) / abs( $net ) ) * 100.0;
		// Snap standard German / EU VAT rates when within 0.25 percentage points of an integer rate.
		$nearest_int = round( $raw_rate );
		$rate        = ( abs( $raw_rate - $nearest_int ) <= 0.25 ) ? (float) $nearest_int : round( $raw_rate, 2 );

		return array(
			'category'         => 'S',
			'rate'             => $rate,
			'exemption_reason' => '',
		);
	}

	/**
	 * Appends a document-level SpecifiedTradeAllowanceCharge element.
	 *
	 * @param \DOMDocument         $dom       DOM document.
	 * @param \DOMElement          $parent    Parent element.
	 * @param bool                 $is_charge True for charge, false for allowance.
	 * @param array<string, mixed> $entry     Entry data.
	 * @return void
	 */
	private static function append_allowance_charge( \DOMDocument $dom, \DOMElement $parent, bool $is_charge, array $entry ): void {
		$ac  = self::append_el( $dom, $parent, self::NS_RAM, 'ram:SpecifiedTradeAllowanceCharge' );
		$ind = self::append_el( $dom, $ac, self::NS_RAM, 'ram:ChargeIndicator' );
		self::append_text( $dom, $ind, self::NS_UDT, 'udt:Indicator', $is_charge ? 'true' : 'false' );
		self::append_text( $dom, $ac, self::NS_RAM, 'ram:ActualAmount', self::format_amount( (float) ( $entry['amount'] ?? 0.0 ) ) );
		if ( ! empty( $entry['reason_code'] ) ) {
			self::append_text( $dom, $ac, self::NS_RAM, 'ram:ReasonCode', (string) $entry['reason_code'] );
		}
		if ( ! empty( $entry['reason'] ) ) {
			self::append_text( $dom, $ac, self::NS_RAM, 'ram:Reason', (string) $entry['reason'] );
		}
		$cat = (string) ( $entry['tax_category'] ?? 'S' );
		$ct  = self::append_el( $dom, $ac, self::NS_RAM, 'ram:CategoryTradeTax' );
		self::append_text( $dom, $ct, self::NS_RAM, 'ram:TypeCode', 'VAT' );
		self::append_text( $dom, $ct, self::NS_RAM, 'ram:CategoryCode', $cat );
		if ( 'O' !== $cat ) {
			self::append_text( $dom, $ct, self::NS_RAM, 'ram:RateApplicablePercent', self::format_rate( (float) ( $entry['tax_rate'] ?? 0.0 ) ) );
		}
	}

	/**
	 * Accumulates net basis amount into a (category, rate) tax bucket.
	 *
	 * @param array<string, array<string, mixed>> $buckets          Buckets map by ref.
	 * @param string                              $category         Tax category code.
	 * @param float                               $rate             Tax rate percent.
	 * @param float                               $basis            Signed net amount.
	 * @param string                              $exemption_reason Optional exemption text.
	 * @return void
	 */
	private static function accumulate_tax_bucket( array &$buckets, string $category, float $rate, float $basis, string $exemption_reason ): void {
		$key = $category . '|' . self::format_rate( $rate );
		if ( ! isset( $buckets[ $key ] ) ) {
			$buckets[ $key ] = array(
				'category'         => $category,
				'rate'             => $rate,
				'basis'            => 0.0,
				'exemption_reason' => $exemption_reason,
			);
		}
		$buckets[ $key ]['basis'] = round( (float) $buckets[ $key ]['basis'] + $basis, 2 );
		if ( '' === $buckets[ $key ]['exemption_reason'] && '' !== $exemption_reason ) {
			$buckets[ $key ]['exemption_reason'] = $exemption_reason;
		}
	}

	/**
	 * Formats monetary amounts to 2 decimal places.
	 *
	 * @param float $value Amount.
	 * @return string
	 */
	private static function format_amount( float $value ): string {
		if ( abs( $value ) < 0.0005 ) {
			$value = 0.0;
		}
		return number_format( $value, 2, '.', '' );
	}

	/**
	 * Formats unit net prices with 2 to 4 decimal places.
	 *
	 * @param float $value Price.
	 * @return string
	 */
	private static function format_price( float $value ): string {
		if ( abs( $value ) < 0.00005 ) {
			return '0.00';
		}
		$formatted = number_format( $value, 4, '.', '' );
		$trimmed   = rtrim( $formatted, '0' );
		$parts     = explode( '.', $trimmed );
		$dec_len   = isset( $parts[1] ) ? strlen( $parts[1] ) : 0;
		if ( $dec_len < 2 ) {
			return number_format( $value, 2, '.', '' );
		}
		return $trimmed;
	}

	/**
	 * Formats tax rates cleanly (e.g. "19", "7", "0", "7.7").
	 *
	 * @param float $rate Rate percent.
	 * @return string
	 */
	private static function format_rate( float $rate ): string {
		if ( abs( $rate - round( $rate ) ) < 0.001 ) {
			return (string) (int) round( $rate );
		}
		return rtrim( rtrim( number_format( $rate, 2, '.', '' ), '0' ), '.' );
	}

	/**
	 * Formats quantities cleanly.
	 *
	 * @param float $qty Quantity.
	 * @return string
	 */
	private static function format_qty( float $qty ): string {
		if ( abs( $qty - round( $qty ) ) < 0.0001 ) {
			return (string) (int) round( $qty );
		}
		return rtrim( rtrim( number_format( $qty, 4, '.', '' ), '0' ), '.' );
	}

	/**
	 * Helper: appends an element in namespace.
	 *
	 * @param \DOMDocument $dom    Document.
	 * @param \DOMElement  $parent Parent.
	 * @param string       $ns     Namespace URI.
	 * @param string       $qname  Qualified tag name.
	 * @return \DOMElement
	 */
	private static function append_el( \DOMDocument $dom, \DOMElement $parent, string $ns, string $qname ): \DOMElement {
		$el = $dom->createElementNS( $ns, $qname );
		$parent->appendChild( $el );
		return $el;
	}

	/**
	 * Helper: appends a text node element safely (XML-escaped by DOMDocument).
	 *
	 * @param \DOMDocument $dom    Document.
	 * @param \DOMElement  $parent Parent.
	 * @param string       $ns     Namespace URI.
	 * @param string       $qname  Qualified tag name.
	 * @param string       $value  Raw UTF-8 string value.
	 * @return \DOMElement
	 */
	private static function append_text( \DOMDocument $dom, \DOMElement $parent, string $ns, string $qname, string $value ): \DOMElement {
		$el = $dom->createElementNS( $ns, $qname );
		$el->appendChild( $dom->createTextNode( $value ) );
		$parent->appendChild( $el );
		return $el;
	}
}
