<?php
/**
 * WooCommerce integration (100% HPOS compatible):
 * - Order Meta Box for generating XRechnung 3.0.2 XML + mandatory official KoSIT validation
 * - Orders table Traffic Light column (both HPOS wc-orders & legacy shop_order)
 * - Optional B2B / B2G Checkout fields (Buyer Reference / Leitweg-ID + VAT ID)
 * - Optional email attachment & authenticated My Account download (only when KoSIT-verified)
 *
 * @package ERechnungsAmpel\WooCommerce
 */

namespace ERechnungsAmpel\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Integrates eRechnungsAmpel into WooCommerce orders, emails, checkout, and My Account.
 */
class WooCommerce_Integration {

	/**
	 * Order meta keys (always accessed via WC_Order CRUD methods for full HPOS compatibility).
	 */
	public const META_TRAFFIC_LIGHT   = '_erechnungsampel_wc_traffic_light';
	public const META_XML_FILE        = '_erechnungsampel_wc_xml_file';
	public const META_INVOICE_NUMBER  = '_erechnungsampel_wc_invoice_number';
	public const META_RULES_VERSION   = '_erechnungsampel_wc_rules_version';
	public const META_VALIDATED_AT    = '_erechnungsampel_wc_validated_at';
	public const META_REQUEST_ID      = '_erechnungsampel_wc_request_id';
	public const META_VIOLATIONS      = '_erechnungsampel_wc_violations';
	public const META_BUYER_REFERENCE = '_erechnungsampel_wc_buyer_reference';
	public const META_BUYER_VAT_ID    = '_erechnungsampel_wc_buyer_vat_id';

	/**
	 * Registers all WooCommerce hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		// Meta box on both HPOS and legacy order edit screens.
		add_action( 'add_meta_boxes', array( $this, 'register_order_meta_box' ) );
		add_action( 'woocommerce_process_shop_order_meta', array( $this, 'save_order_b2b_fields' ), 20, 2 );

		// Traffic Light column on HPOS orders list AND legacy shop_order list.
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( $this, 'add_orders_column' ) );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( $this, 'render_hpos_orders_column' ), 10, 2 );
		add_filter( 'manage_edit-shop_order_columns', array( $this, 'add_orders_column' ) );
		add_action( 'manage_shop_order_posts_custom_column', array( $this, 'render_legacy_orders_column' ), 10, 2 );

		// Admin AJAX + authenticated download handlers.
		add_action( 'wp_ajax_erechnungsampel_wc_generate_order', array( $this, 'ajax_generate_and_validate_order' ) );
		add_action( 'admin_post_erechnungsampel_wc_download_xml', array( $this, 'handle_download_xml' ) );
		add_action( 'admin_post_erechnungsampel_wc_download_pdf', array( $this, 'handle_download_pdf' ) );

		// Opt-in Classic Checkout B2B/B2G fields.
		if ( Settings::get( 'enable_checkout_fields', false ) ) {
			add_filter( 'woocommerce_checkout_fields', array( $this, 'add_checkout_fields' ) );
			add_action( 'woocommerce_checkout_create_order', array( $this, 'save_checkout_fields' ), 20, 2 );
		}

		// Opt-in auto-generate on completed order.
		if ( Settings::get( 'auto_generate_completed', false ) ) {
			add_action( 'woocommerce_order_status_completed', array( $this, 'maybe_auto_generate_on_completed' ), 10, 1 );
		}

		// Opt-in email attachment (only KoSIT-verified non-red XML!).
		if ( Settings::get( 'attach_to_email', false ) ) {
			add_filter( 'woocommerce_email_attachments', array( $this, 'attach_verified_xml_to_email' ), 10, 3 );
		}

		// Opt-in My Account download button (strict order-ownership + nonce check).
		if ( Settings::get( 'allow_my_account_download', false ) ) {
			add_filter( 'woocommerce_my_account_my_orders_actions', array( $this, 'add_my_account_download_action' ), 10, 2 );
		}
	}

	/**
	 * Registers the order edit screen meta box (HPOS & legacy compatible).
	 *
	 * @return void
	 */
	public function register_order_meta_box(): void {
		$screens = array( 'shop_order' );
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$hpos_screen = wc_get_page_screen_id( 'shop-order' );
			if ( is_string( $hpos_screen ) && '' !== $hpos_screen && ! in_array( $hpos_screen, $screens, true ) ) {
				$screens[] = $hpos_screen;
			}
		}

		add_meta_box(
			'erechnungsampel-wc-order-box',
			__( 'eRechnungsAmpel — XRechnung 3.0', 'erechnungsampel-for-woocommerce' ),
			array( $this, 'render_order_meta_box' ),
			$screens,
			'side',
			'high'
		);
	}

	/**
	 * Renders the order meta box.
	 *
	 * @param \WP_Post|\WC_Order $post_or_order Order object (HPOS) or post object (legacy).
	 * @return void
	 */
	public function render_order_meta_box( $post_or_order ): void {
		$order = ( $post_or_order instanceof \WC_Order )
			? $post_or_order
			: wc_get_order( $post_or_order->ID );

		if ( ! ( $order instanceof \WC_Order ) ) {
			return;
		}

		$order_id   = $order->get_id();
		$light      = sanitize_key( (string) $order->get_meta( self::META_TRAFFIC_LIGHT, true ) );
		$xml_file   = (string) $order->get_meta( self::META_XML_FILE, true );
		$rules_ver  = (string) $order->get_meta( self::META_RULES_VERSION, true );
		$val_at     = (string) $order->get_meta( self::META_VALIDATED_AT, true );
		$violations = $order->get_meta( self::META_VIOLATIONS, true );
		if ( ! is_array( $violations ) ) {
			$violations = array();
		}

		$buyer_ref = (string) $order->get_meta( self::META_BUYER_REFERENCE, true );
		$buyer_vat = (string) $order->get_meta( self::META_BUYER_VAT_ID, true );
		$has_xml   = '' !== $xml_file && '' !== File_Storage::resolve_path( $xml_file );
		$has_key   = Settings::has_api_key();

		wp_nonce_field( 'erechnungsampel_wc_order_meta', 'erechnungsampel_wc_order_nonce' );
		?>
		<div class="era-order-box" data-order-id="<?php echo esc_attr( (string) $order_id ); ?>">
			<div class="era-order-status" id="era-order-status-<?php echo esc_attr( (string) $order_id ); ?>">
				<?php $this->render_traffic_light_pill( $light ); ?>
				<?php if ( '' !== $rules_ver ) : ?>
					<p class="era-meta-small">
						<?php echo esc_html( $rules_ver ); ?>
						<?php if ( '' !== $val_at ) : ?>
							<br /><?php echo esc_html( $val_at ); ?>
						<?php endif; ?>
					</p>
				<?php endif; ?>
			</div>

			<div class="era-order-fields">
				<p>
					<label for="era-buyer-reference"><?php esc_html_e( 'Buyer Reference / Leitweg-ID (BT-10)', 'erechnungsampel-for-woocommerce' ); ?></label>
					<input
						type="text"
						id="era-buyer-reference"
						name="erechnungsampel_wc_buyer_reference"
						value="<?php echo esc_attr( $buyer_ref ); ?>"
						class="widefat"
						placeholder="<?php echo esc_attr( 'WC-' . $order->get_order_number() ); ?>"
					/>
				</p>
				<p>
					<label for="era-buyer-vat-id"><?php esc_html_e( 'Buyer VAT ID / USt-IdNr. (BT-48)', 'erechnungsampel-for-woocommerce' ); ?></label>
					<input
						type="text"
						id="era-buyer-vat-id"
						name="erechnungsampel_wc_buyer_vat_id"
						value="<?php echo esc_attr( $buyer_vat ); ?>"
						class="widefat"
						placeholder="DE987654321"
					/>
				</p>
			</div>

			<?php if ( ! $has_key ) : ?>
				<p class="era-meta-warning">
					<?php
					printf(
						/* translators: 1: opening link to settings, 2: closing link. */
						esc_html__( 'Configure your API key in %1$seRechnungsAmpel Settings%2$s to validate orders with KoSIT.', 'erechnungsampel-for-woocommerce' ),
						'<a href="' . esc_url( admin_url( 'admin.php?page=' . Validator_Page::PAGE_SLUG . '&tab=settings' ) ) . '">',
						'</a>'
					);
					?>
				</p>
			<?php endif; ?>

			<div class="era-order-actions">
				<button
					type="button"
					class="button button-primary era-generate-order-btn"
					data-order-id="<?php echo esc_attr( (string) $order_id ); ?>"
					<?php disabled( ! $has_key ); ?>
				>
					<?php esc_html_e( 'Generate & Validate XRechnung', 'erechnungsampel-for-woocommerce' ); ?>
				</button>

				<?php if ( $has_xml && in_array( $light, array( 'green', 'yellow' ), true ) ) : ?>
					<?php
					$xml_url = wp_nonce_url(
						admin_url( 'admin-post.php?action=erechnungsampel_wc_download_xml&order_id=' . $order_id ),
						'erechnungsampel_wc_download_xml_' . $order_id
					);
					$pdf_url = wp_nonce_url(
						admin_url( 'admin-post.php?action=erechnungsampel_wc_download_pdf&order_id=' . $order_id ),
						'erechnungsampel_wc_download_pdf_' . $order_id
					);
					?>
					<div class="era-download-links">
						<a class="button button-secondary" href="<?php echo esc_url( $xml_url ); ?>">
							<?php esc_html_e( 'Download XRechnung XML', 'erechnungsampel-for-woocommerce' ); ?>
						</a>
						<a class="button button-secondary" href="<?php echo esc_url( $pdf_url ); ?>">
							<?php esc_html_e( 'Render Readable PDF', 'erechnungsampel-for-woocommerce' ); ?>
						</a>
					</div>
				<?php endif; ?>
			</div>

			<div class="era-order-feedback" role="status" aria-live="polite"></div>

			<?php if ( ! empty( $violations ) ) : ?>
				<ul class="era-order-violations">
					<?php foreach ( array_slice( $violations, 0, 5 ) as $v ) : ?>
						<li>
							<code><?php echo esc_html( (string) ( $v['rule'] ?? 'RULE' ) ); ?></code>:
							<?php echo esc_html( (string) ( ! empty( $v['message'] ) ? $v['message'] : ( $v['original_message'] ?? '' ) ) ); ?>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Saves editable B2B/B2G fields when the order is updated in WP Admin.
	 *
	 * @param int            $order_id Order ID.
	 * @param \WC_Order|null $order    Optional order object.
	 * @return void
	 */
	public function save_order_b2b_fields( int $order_id, $order = null ): void {
		if ( ! isset( $_POST['erechnungsampel_wc_order_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['erechnungsampel_wc_order_nonce'] ) ), 'erechnungsampel_wc_order_meta' ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}

		$wc_order = ( $order instanceof \WC_Order ) ? $order : wc_get_order( $order_id );
		if ( ! ( $wc_order instanceof \WC_Order ) ) {
			return;
		}

		if ( isset( $_POST['erechnungsampel_wc_buyer_reference'] ) ) {
			$wc_order->update_meta_data(
				self::META_BUYER_REFERENCE,
				sanitize_text_field( wp_unslash( $_POST['erechnungsampel_wc_buyer_reference'] ) )
			);
		}
		if ( isset( $_POST['erechnungsampel_wc_buyer_vat_id'] ) ) {
			$wc_order->update_meta_data(
				self::META_BUYER_VAT_ID,
				sanitize_text_field( wp_unslash( $_POST['erechnungsampel_wc_buyer_vat_id'] ) )
			);
		}
		$wc_order->save();
	}

	/**
	 * Adds the E-Invoice Traffic Light column to the WooCommerce Orders table.
	 *
	 * @param array<string, string> $columns Existing columns.
	 * @return array<string, string>
	 */
	public function add_orders_column( array $columns ): array {
		$out = array();
		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'order_status' === $key ) {
				$out['erechnungsampel_status'] = __( 'E-Invoice', 'erechnungsampel-for-woocommerce' );
			}
		}
		if ( ! isset( $out['erechnungsampel_status'] ) ) {
			$out['erechnungsampel_status'] = __( 'E-Invoice', 'erechnungsampel-for-woocommerce' );
		}
		return $out;
	}

	/**
	 * Renders the column on the HPOS orders table.
	 *
	 * @param string    $column Column key.
	 * @param \WC_Order $order  Order object.
	 * @return void
	 */
	public function render_hpos_orders_column( string $column, $order ): void {
		if ( 'erechnungsampel_status' !== $column || ! ( $order instanceof \WC_Order ) ) {
			return;
		}
		$light = sanitize_key( (string) $order->get_meta( self::META_TRAFFIC_LIGHT, true ) );
		$this->render_traffic_light_pill( $light, true );
	}

	/**
	 * Renders the column on the legacy shop_order table.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Order post ID.
	 * @return void
	 */
	public function render_legacy_orders_column( string $column, int $post_id ): void {
		if ( 'erechnungsampel_status' !== $column ) {
			return;
		}
		$order = wc_get_order( $post_id );
		if ( ! ( $order instanceof \WC_Order ) ) {
			return;
		}
		$light = sanitize_key( (string) $order->get_meta( self::META_TRAFFIC_LIGHT, true ) );
		$this->render_traffic_light_pill( $light, true );
	}

	/**
	 * AJAX endpoint: generates XRechnung 3.0.2 XML for an order and validates it live with KoSIT.
	 *
	 * @return void
	 */
	public function ajax_generate_and_validate_order(): void {
		check_ajax_referer( 'erechnungsampel_wc_ajax', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error(
				array( 'message' => __( 'Insufficient permissions.', 'erechnungsampel-for-woocommerce' ) ),
				403
			);
		}

		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$order    = wc_get_order( $order_id );
		if ( ! ( $order instanceof \WC_Order ) ) {
			wp_send_json_error(
				array( 'message' => __( 'Order not found.', 'erechnungsampel-for-woocommerce' ) ),
				404
			);
		}

		// Persist unsaved Buyer Reference / VAT ID inputs sent along with the click.
		if ( isset( $_POST['buyer_reference'] ) ) {
			$order->update_meta_data(
				self::META_BUYER_REFERENCE,
				sanitize_text_field( wp_unslash( $_POST['buyer_reference'] ) )
			);
		}
		if ( isset( $_POST['buyer_vat_id'] ) ) {
			$order->update_meta_data(
				self::META_BUYER_VAT_ID,
				sanitize_text_field( wp_unslash( $_POST['buyer_vat_id'] ) )
			);
		}
		$order->save();

		$result = $this->generate_and_validate_order( $order );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				array(
					'code'    => $result->get_error_code(),
					'message' => $result->get_error_message(),
				)
			);
		}

		$xml_url = '';
		$pdf_url = '';
		if ( in_array( $result['traffic_light'], array( 'green', 'yellow' ), true ) ) {
			$xml_url = wp_nonce_url(
				admin_url( 'admin-post.php?action=erechnungsampel_wc_download_xml&order_id=' . $order_id ),
				'erechnungsampel_wc_download_xml_' . $order_id
			);
			$pdf_url = wp_nonce_url(
				admin_url( 'admin-post.php?action=erechnungsampel_wc_download_pdf&order_id=' . $order_id ),
				'erechnungsampel_wc_download_pdf_' . $order_id
			);
		}

		wp_send_json_success(
			array(
				'traffic_light' => $result['traffic_light'],
				'rules_version' => $result['rules_version'],
				'validated_at'  => $result['validated_at'],
				'violations'    => $result['violations'],
				'xml_url'       => $xml_url,
				'pdf_url'       => $pdf_url,
			)
		);
	}

	/**
	 * Core workflow: builds XRechnung 3.0.2 XML from WC_Order and validates it via official KoSIT API.
	 *
	 * Never marks an invoice as valid unless KoSIT explicitly returns green or yellow (0 errors).
	 *
	 * @param \WC_Order $order WooCommerce order.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function generate_and_validate_order( \WC_Order $order ) {
		$settings = Settings::get_all();
		$missing  = Settings::missing_seller_fields( $settings );
		if ( ! empty( $missing ) ) {
			return new \WP_Error(
				'erechnungsampel_incomplete_seller',
				sprintf(
					/* translators: %s: comma-separated list of missing required seller settings fields. */
					__( 'Missing mandatory XRechnung seller details: %s. Please complete them in eRechnungsAmpel Settings.', 'erechnungsampel-for-woocommerce' ),
					implode( ', ', $missing )
				)
			);
		}

		$payload = XRechnung_Builder::from_wc_order( $order, $settings );
		$xml     = XRechnung_Builder::build_xml( $payload );
		if ( is_wp_error( $xml ) ) {
			return $xml;
		}

		$client = new Api_Client();
		$report = $client->validate( $xml, 'xrechnung-' . $order->get_order_number() . '.xml' );
		if ( is_wp_error( $report ) ) {
			return $report;
		}

		$light      = sanitize_key( (string) ( $report['traffic_light'] ?? 'red' ) );
		$rules_ver  = sanitize_text_field( (string) ( $report['rules_version'] ?? '' ) );
		$request_id = sanitize_text_field( (string) ( $report['request_id'] ?? '' ) );
		$violations = is_array( $report['violations'] ?? null ) ? $report['violations'] : array();
		$now_utc    = gmdate( 'Y-m-d H:i:s' ) . ' UTC';

		$order->update_meta_data( self::META_TRAFFIC_LIGHT, $light );
		$order->update_meta_data( self::META_INVOICE_NUMBER, (string) $payload['invoice_number'] );
		$order->update_meta_data( self::META_RULES_VERSION, $rules_ver );
		$order->update_meta_data( self::META_VALIDATED_AT, $now_utc );
		$order->update_meta_data( self::META_REQUEST_ID, $request_id );
		$order->update_meta_data( self::META_VIOLATIONS, $violations );

		// Fail loud: only persist & expose the XML for delivery when KoSIT did NOT reject it (green/yellow).
		if ( in_array( $light, array( 'green', 'yellow' ), true ) ) {
			$saved_file = File_Storage::save_order_xml( $order->get_id(), (string) $payload['invoice_number'], $xml );
			if ( is_wp_error( $saved_file ) ) {
				$order->save();
				return $saved_file;
			}
			$order->update_meta_data( self::META_XML_FILE, $saved_file );
			$order->add_order_note(
				sprintf(
					/* translators: 1: traffic light status, 2: KoSIT rules version. */
					__( 'eRechnungsAmpel: XRechnung 3.0 XML validated by KoSIT (%1$s · %2$s).', 'erechnungsampel-for-woocommerce' ),
					strtoupper( $light ),
					$rules_ver
				)
			);
		} else {
			$order->delete_meta_data( self::META_XML_FILE );
			$order->add_order_note(
				sprintf(
					/* translators: %d: number of KoSIT errors/findings. */
					__( 'eRechnungsAmpel: XRechnung validation FAILED (RED, %d finding(s)). XML was not attached.', 'erechnungsampel-for-woocommerce' ),
					count( $violations )
				)
			);
		}

		$order->save();

		return array(
			'traffic_light' => $light,
			'rules_version' => $rules_ver,
			'validated_at'  => $now_utc,
			'request_id'    => $request_id,
			'violations'    => $violations,
		);
	}

	/**
	 * Opt-in hook: automatically generates & validates XRechnung when an order becomes completed.
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return void
	 */
	public function maybe_auto_generate_on_completed( int $order_id ): void {
		if ( ! Settings::has_api_key() ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! ( $order instanceof \WC_Order ) ) {
			return;
		}
		// Skip if already validated green/yellow.
		$existing_light = (string) $order->get_meta( self::META_TRAFFIC_LIGHT, true );
		if ( in_array( $existing_light, array( 'green', 'yellow' ), true ) ) {
			return;
		}
		$this->generate_and_validate_order( $order );
	}

	/**
	 * Serves the stored KoSIT-verified XRechnung XML after verifying nonce and ownership/capability.
	 *
	 * @return void
	 */
	public function handle_download_xml(): void {
		$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;
		check_admin_referer( 'erechnungsampel_wc_download_xml_' . $order_id );

		$order = wc_get_order( $order_id );
		if ( ! ( $order instanceof \WC_Order ) || ! $this->can_user_access_order_xml( $order ) ) {
			wp_die( esc_html__( 'You do not have permission to download this invoice.', 'erechnungsampel-for-woocommerce' ), 403 );
		}

		$light = sanitize_key( (string) $order->get_meta( self::META_TRAFFIC_LIGHT, true ) );
		if ( ! in_array( $light, array( 'green', 'yellow' ), true ) ) {
			wp_die( esc_html__( 'This order does not have a KoSIT-verified XRechnung XML.', 'erechnungsampel-for-woocommerce' ), 404 );
		}

		$stored = (string) $order->get_meta( self::META_XML_FILE, true );
		$xml    = File_Storage::read_order_xml( $stored );
		if ( is_wp_error( $xml ) ) {
			wp_die( esc_html( $xml->get_error_message() ), 404 );
		}

		$inv_num  = (string) $order->get_meta( self::META_INVOICE_NUMBER, true );
		$dl_name  = sanitize_file_name( 'xrechnung-' . ( '' !== $inv_num ? $inv_num : $order->get_order_number() ) . '.xml' );

		nocache_headers();
		header( 'Content-Type: application/xml; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $dl_name . '"' );
		header( 'Content-Length: ' . strlen( $xml ) );
		header( 'X-Content-Type-Options: nosniff' );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Verified XRechnung XML file stream.
		echo $xml;
		exit;
	}

	/**
	 * Renders and streams a readable PDF from the order's stored XRechnung XML via /v1/visualize.
	 *
	 * @return void
	 */
	public function handle_download_pdf(): void {
		$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;
		check_admin_referer( 'erechnungsampel_wc_download_pdf_' . $order_id );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to render this PDF.', 'erechnungsampel-for-woocommerce' ), 403 );
		}

		$order = wc_get_order( $order_id );
		if ( ! ( $order instanceof \WC_Order ) ) {
			wp_die( esc_html__( 'Order not found.', 'erechnungsampel-for-woocommerce' ), 404 );
		}

		$stored = (string) $order->get_meta( self::META_XML_FILE, true );
		$xml    = File_Storage::read_order_xml( $stored );
		if ( is_wp_error( $xml ) ) {
			wp_die( esc_html( $xml->get_error_message() ), 404 );
		}

		$client = new Api_Client();
		$pdf    = $client->visualize( $xml, 'xrechnung-' . $order->get_order_number() . '.xml' );
		if ( is_wp_error( $pdf ) ) {
			wp_die( esc_html( $pdf->get_error_message() ), 502 );
		}

		$inv_num = (string) $order->get_meta( self::META_INVOICE_NUMBER, true );
		$dl_name = sanitize_file_name( 'rechnung-' . ( '' !== $inv_num ? $inv_num : $order->get_order_number() ) . '.pdf' );

		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: attachment; filename="' . $dl_name . '"' );
		header( 'Content-Length: ' . strlen( (string) $pdf['pdf_bytes'] ) );
		header( 'X-Content-Type-Options: nosniff' );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Verified %PDF- binary stream from API.
		echo $pdf['pdf_bytes'];
		exit;
	}

	/**
	 * Attaches KoSIT-verified XRechnung XML to WooCommerce Customer Completed / Invoice emails.
	 *
	 * @param array<int, string> $attachments Existing file paths.
	 * @param string             $email_id    WooCommerce email ID.
	 * @param mixed              $order       Order object.
	 * @return array<int, string>
	 */
	public function attach_verified_xml_to_email( array $attachments, string $email_id, $order ): array {
		if ( ! in_array( $email_id, array( 'customer_completed_order', 'customer_invoice' ), true ) ) {
			return $attachments;
		}
		if ( ! ( $order instanceof \WC_Order ) ) {
			return $attachments;
		}

		$light = sanitize_key( (string) $order->get_meta( self::META_TRAFFIC_LIGHT, true ) );
		if ( ! in_array( $light, array( 'green', 'yellow' ), true ) ) {
			return $attachments;
		}

		$path = File_Storage::resolve_path( (string) $order->get_meta( self::META_XML_FILE, true ) );
		if ( '' !== $path ) {
			$attachments[] = $path;
		}

		return $attachments;
	}

	/**
	 * Adds a secure XRechnung XML download button in My Account -> Orders for verified orders.
	 *
	 * @param array<string, array<string, string>> $actions Existing actions.
	 * @param \WC_Order                            $order   Order object.
	 * @return array<string, array<string, string>>
	 */
	public function add_my_account_download_action( array $actions, \WC_Order $order ): array {
		$light = sanitize_key( (string) $order->get_meta( self::META_TRAFFIC_LIGHT, true ) );
		if ( ! in_array( $light, array( 'green', 'yellow' ), true ) ) {
			return $actions;
		}

		$path = File_Storage::resolve_path( (string) $order->get_meta( self::META_XML_FILE, true ) );
		if ( '' === $path ) {
			return $actions;
		}

		$order_id = $order->get_id();
		$actions['erechnungsampel_xrechnung'] = array(
			'url'  => wp_nonce_url(
				admin_url( 'admin-post.php?action=erechnungsampel_wc_download_xml&order_id=' . $order_id ),
				'erechnungsampel_wc_download_xml_' . $order_id
			),
			'name' => __( 'XRechnung XML', 'erechnungsampel-for-woocommerce' ),
		);

		return $actions;
	}

	/**
	 * Adds optional Buyer Reference / Leitweg-ID and Buyer VAT ID fields to classic checkout.
	 *
	 * @param array<string, array<string, mixed>> $fields Checkout fields.
	 * @return array<string, array<string, mixed>>
	 */
	public function add_checkout_fields( array $fields ): array {
		$fields['billing']['erechnungsampel_wc_buyer_reference'] = array(
			'type'        => 'text',
			'label'       => __( 'Buyer Reference / Leitweg-ID (optional, for E-Invoice)', 'erechnungsampel-for-woocommerce' ),
			'placeholder' => __( 'e.g. 04011000-1234512345-06 or PO number', 'erechnungsampel-for-woocommerce' ),
			'required'    => false,
			'class'       => array( 'form-row-wide' ),
			'priority'    => 115,
		);
		$fields['billing']['erechnungsampel_wc_buyer_vat_id'] = array(
			'type'        => 'text',
			'label'       => __( 'VAT ID / USt-IdNr. (optional, for B2B E-Invoice)', 'erechnungsampel-for-woocommerce' ),
			'placeholder' => 'DE123456789',
			'required'    => false,
			'class'       => array( 'form-row-wide' ),
			'priority'    => 116,
		);
		return $fields;
	}

	/**
	 * Saves optional checkout B2B/B2G fields onto the WooCommerce order (HPOS compatible).
	 *
	 * @param \WC_Order            $order WooCommerce order.
	 * @param array<string, mixed> $data  Checkout posted data.
	 * @return void
	 */
	public function save_checkout_fields( \WC_Order $order, array $data ): void {
		if ( ! empty( $data['erechnungsampel_wc_buyer_reference'] ) ) {
			$order->update_meta_data(
				self::META_BUYER_REFERENCE,
				sanitize_text_field( (string) $data['erechnungsampel_wc_buyer_reference'] )
			);
		}
		if ( ! empty( $data['erechnungsampel_wc_buyer_vat_id'] ) ) {
			$order->update_meta_data(
				self::META_BUYER_VAT_ID,
				sanitize_text_field( (string) $data['erechnungsampel_wc_buyer_vat_id'] )
			);
		}
	}

	/**
	 * Checks whether the current user is allowed to download an order's XML file.
	 *
	 * @param \WC_Order $order Order object.
	 * @return bool
	 */
	private function can_user_access_order_xml( \WC_Order $order ): bool {
		if ( current_user_can( 'manage_woocommerce' ) ) {
			return true;
		}
		if ( ! Settings::get( 'allow_my_account_download', false ) || ! is_user_logged_in() ) {
			return false;
		}
		$customer_id = (int) $order->get_customer_id();
		return $customer_id > 0 && $customer_id === get_current_user_id();
	}

	/**
	 * Renders a compact traffic-light pill.
	 *
	 * @param string $light   'green', 'yellow', 'red', or empty.
	 * @param bool   $compact True for compact Orders table display.
	 * @return void
	 */
	private function render_traffic_light_pill( string $light, bool $compact = false ): void {
		if ( ! in_array( $light, array( 'green', 'yellow', 'red' ), true ) ) {
			echo $compact ? '<span class="era-pill-empty">—</span>' : '<span class="era-badge era-badge-none">' . esc_html__( 'Not validated yet', 'erechnungsampel-for-woocommerce' ) . '</span>';
			return;
		}

		$labels = array(
			'green'  => $compact ? __( 'Green', 'erechnungsampel-for-woocommerce' ) : __( 'Green (KoSIT Valid)', 'erechnungsampel-for-woocommerce' ),
			'yellow' => $compact ? __( 'Yellow', 'erechnungsampel-for-woocommerce' ) : __( 'Yellow (Warnings)', 'erechnungsampel-for-woocommerce' ),
			'red'    => $compact ? __( 'Red', 'erechnungsampel-for-woocommerce' ) : __( 'Red (Errors)', 'erechnungsampel-for-woocommerce' ),
		);
		?>
		<span class="era-badge era-badge-<?php echo esc_attr( $light ); ?> <?php echo $compact ? 'era-badge-compact' : ''; ?>">
			<span class="era-dot" aria-hidden="true"></span>
			<?php echo esc_html( $labels[ $light ] ); ?>
		</span>
		<?php
	}
}
