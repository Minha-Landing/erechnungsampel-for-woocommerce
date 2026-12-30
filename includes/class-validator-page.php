<?php
/**
 * Admin page for eRechnungsAmpel: Validate/Visualize E-Invoices and Plugin Settings.
 *
 * Disponível em WooCommerce → eRechnungsAmpel.
 *
 * @package ERechnungsAmpel\WooCommerce
 */

namespace ERechnungsAmpel\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders and handles the eRechnungsAmpel WP Admin screen.
 */
class Validator_Page {

	/**
	 * Page slug.
	 */
	public const PAGE_SLUG = 'erechnungsampel-wc';

	/**
	 * Last validation result during the current POST request.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $validation_report = null;

	/**
	 * Uploaded filename from the current POST request.
	 *
	 * @var string
	 */
	private string $uploaded_filename = '';

	/**
	 * Admin notices to display on the page.
	 *
	 * @var array<int, array{type: string, message: string}>
	 */
	private array $notices = array();

	/**
	 * Registers admin menu, POST handlers, and AJAX endpoints.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 60 );
		add_action( 'admin_init', array( $this, 'handle_post_actions' ) );
		add_action( 'wp_ajax_erechnungsampel_wc_test_connection', array( $this, 'ajax_test_connection' ) );
	}

	/**
	 * Required capability to access eRechnungsAmpel admin tools.
	 *
	 * @return string
	 */
	public static function required_capability(): string {
		return 'manage_woocommerce';
	}

	/**
	 * Registers submenu page.
	 *
	 * @return void
	 */
	public function register_menu(): void {
		add_submenu_page(
			'woocommerce',
			__( 'eRechnungsAmpel', 'erechnungsampel-for-woocommerce' ),
			__( 'eRechnungsAmpel', 'erechnungsampel-for-woocommerce' ),
			self::required_capability(),
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Handles settings save, manual file validation, and readable PDF download POST requests.
	 *
	 * @return void
	 */
	public function handle_post_actions(): void {
		if ( ! isset( $_POST['erechnungsampel_wc_action'] ) ) {
			return;
		}
		if ( ! current_user_can( self::required_capability() ) ) {
			return;
		}

		$action = sanitize_key( wp_unslash( $_POST['erechnungsampel_wc_action'] ) );

		if ( 'save_settings' === $action ) {
			check_admin_referer( 'erechnungsampel_wc_save_settings', 'erechnungsampel_wc_nonce' );
			$this->process_save_settings();
		} elseif ( 'validate_file' === $action || 'visualize_file' === $action ) {
			check_admin_referer( 'erechnungsampel_wc_validate_file', 'erechnungsampel_wc_nonce' );
			$this->process_uploaded_file( 'visualize_file' === $action );
		}
	}

	/**
	 * AJAX handler: tests the configured (or unsaved form) API key against GET /v1/account.
	 *
	 * @return void
	 */
	public function ajax_test_connection(): void {
		check_ajax_referer( 'erechnungsampel_wc_ajax', 'nonce' );

		if ( ! current_user_can( self::required_capability() ) ) {
			wp_send_json_error(
				array( 'message' => __( 'You do not have permission to perform this action.', 'erechnungsampel-for-woocommerce' ) ),
				403
			);
		}

		$candidate_key = isset( $_POST['api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) : '';
		$candidate_key = trim( $candidate_key );
		$client        = new Api_Client( '' !== $candidate_key ? $candidate_key : null );
		$result        = $client->get_account();

		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				array(
					'code'    => $result->get_error_code(),
					'message' => $result->get_error_message(),
				)
			);
		}

		wp_send_json_success(
			array(
				'plan'    => sanitize_text_field( (string) ( $result['plan'] ?? '' ) ),
				'credits' => absint( $result['credits'] ?? 0 ),
				'tariffs' => array(
					'validate'  => absint( $result['tariffs']['validate'] ?? 1 ),
					'visualize' => absint( $result['tariffs']['visualize'] ?? 1 ),
					'convert'   => absint( $result['tariffs']['convert'] ?? 10 ),
				),
			)
		);
	}

	/**
	 * Processes saving plugin settings.
	 *
	 * @return void
	 */
	private function process_save_settings(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in handle_post_actions().
		$raw_settings = isset( $_POST['settings'] ) && is_array( $_POST['settings'] )
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized field-by-field in Settings::sanitize().
			? wp_unslash( $_POST['settings'] )
			: array();

		$sanitized = Settings::sanitize( $raw_settings );
		update_option( Settings::OPTION_SETTINGS, $sanitized, false );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in handle_post_actions().
		$clear_key = ! empty( $_POST['clear_api_key'] );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in handle_post_actions().
		$new_key = isset( $_POST['api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) : '';

		if ( $clear_key ) {
			Settings::save_api_key( '', true );
		} elseif ( '' !== trim( $new_key ) ) {
			Settings::save_api_key( $new_key, false );
		}

		$this->notices[] = array(
			'type'    => 'success',
			'message' => __( 'Settings saved.', 'erechnungsampel-for-woocommerce' ),
		);
	}

	/**
	 * Processes an uploaded XRechnung XML or ZUGFeRD PDF for validation or PDF visualization.
	 *
	 * @param bool $as_pdf True to download readable PDF via /v1/visualize; false to run /v1/validate.
	 * @return void
	 */
	private function process_uploaded_file( bool $as_pdf ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in handle_post_actions().
		if ( empty( $_FILES['invoice_file']['tmp_name'] ) || ! isset( $_FILES['invoice_file']['error'] ) ) {
			$this->notices[] = array(
				'type'    => 'error',
				'message' => __( 'Please choose an XRechnung XML or ZUGFeRD/Factur-X PDF file.', 'erechnungsampel-for-woocommerce' ),
			);
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in handle_post_actions().
		$upload_error = absint( $_FILES['invoice_file']['error'] );
		if ( UPLOAD_ERR_OK !== $upload_error ) {
			$this->notices[] = array(
				'type'    => 'error',
				'message' => __( 'The file upload failed. Please check the file size (max. 10 MiB) and try again.', 'erechnungsampel-for-woocommerce' ),
			);
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated with is_uploaded_file().
		$tmp_path = (string) $_FILES['invoice_file']['tmp_name'];
		if ( ! is_uploaded_file( $tmp_path ) ) {
			$this->notices[] = array(
				'type'    => 'error',
				'message' => __( 'Invalid uploaded file.', 'erechnungsampel-for-woocommerce' ),
			);
			return;
		}

		$filename = 'invoice.xml';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in handle_post_actions().
		if ( isset( $_FILES['invoice_file']['name'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in handle_post_actions().
			$filename = sanitize_file_name( wp_unslash( (string) $_FILES['invoice_file']['name'] ) );
		}

		$fs = File_Storage::get_filesystem();
		if ( is_wp_error( $fs ) ) {
			$this->notices[] = array(
				'type'    => 'error',
				'message' => $fs->get_error_message(),
			);
			return;
		}

		$bytes = $fs->get_contents( $tmp_path );
		if ( false === $bytes || '' === $bytes ) {
			$this->notices[] = array(
				'type'    => 'error',
				'message' => __( 'Could not read the uploaded file.', 'erechnungsampel-for-woocommerce' ),
			);
			return;
		}

		$client = new Api_Client();

		if ( $as_pdf ) {
			$pdf_result = $client->visualize( (string) $bytes, $filename );
			if ( is_wp_error( $pdf_result ) ) {
				$this->notices[] = array(
					'type'    => 'error',
					'message' => $pdf_result->get_error_message(),
				);
				return;
			}

			nocache_headers();
			header( 'Content-Type: application/pdf' );
			header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( (string) $pdf_result['filename'] ) . '"' );
			header( 'Content-Length: ' . strlen( (string) $pdf_result['pdf_bytes'] ) );
			header( 'X-Content-Type-Options: nosniff' );
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Verified %PDF- binary stream from API.
			echo $pdf_result['pdf_bytes'];
			exit;
		}

		$report = $client->validate( (string) $bytes, $filename );
		if ( is_wp_error( $report ) ) {
			$this->notices[] = array(
				'type'    => 'error',
				'message' => $report->get_error_message(),
			);
			return;
		}

		$this->uploaded_filename = $filename;
		$this->validation_report = $report;
	}

	/**
	 * Renders the full tabbed WP Admin screen.
	 *
	 * @return void
	 */
	public function render_page(): void {
		if ( ! current_user_can( self::required_capability() ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'erechnungsampel-for-woocommerce' ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab switcher.
		$active_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		if ( ! in_array( $active_tab, array( 'validate', 'settings' ), true ) ) {
			$active_tab = Settings::has_api_key() ? 'validate' : 'settings';
		}

		$base_url = admin_url( 'admin.php?page=' . self::PAGE_SLUG );
		$has_key  = Settings::has_api_key();
		$missing  = Settings::missing_seller_fields();
		$show_bar = ! $has_key || ! empty( $missing );
		?>
		<div class="wrap era-wrap">
			<h1 class="screen-reader-text"><?php esc_html_e( 'eRechnungsAmpel for WooCommerce', 'erechnungsampel-for-woocommerce' ); ?></h1>
			<hr class="wp-header-end" />

			<header class="era-hero">
				<div class="era-hero-brand">
					<div class="era-hero-lockup">
						<img
							src="<?php echo esc_url( ERECHNUNGSAMPEL_WC_URL . 'assets/images/logo-horizontal-dark.svg' ); ?>"
							alt="eRechnungsAmpel"
							class="era-hero-logo"
							width="220"
							height="22"
						/>
						<span class="era-hero-tag"><?php esc_html_e( 'for WooCommerce', 'erechnungsampel-for-woocommerce' ); ?></span>
					</div>
					<p class="era-hero-subtitle">
						<?php esc_html_e( 'Official KoSIT validation (EN 16931 / XRechnung 3.0 / ZUGFeRD) and readable PDF rendering.', 'erechnungsampel-for-woocommerce' ); ?>
					</p>
				</div>
				<div class="era-hero-status">
					<?php if ( $has_key ) : ?>
						<span id="era-header-pill" class="era-hero-pill era-hero-pill-connected">
							<span class="era-dot" aria-hidden="true"></span>
							<?php esc_html_e( 'API key configured', 'erechnungsampel-for-woocommerce' ); ?>
						</span>
					<?php else : ?>
						<a
							id="era-header-pill"
							class="era-hero-pill era-hero-pill-cta"
							href="https://erechnungsampel.de/dashboard/keys"
							target="_blank"
							rel="noopener noreferrer"
						>
							<?php esc_html_e( 'Get a free API key ↗', 'erechnungsampel-for-woocommerce' ); ?>
						</a>
					<?php endif; ?>
				</div>
			</header>

			<?php foreach ( $this->notices as $notice ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notice['type'] ); ?> is-dismissible inline era-notice">
					<p><?php echo esc_html( $notice['message'] ); ?></p>
				</div>
			<?php endforeach; ?>

			<?php if ( $show_bar ) : ?>
				<button type="button" class="button-link era-steps-toggle" aria-expanded="false" aria-controls="era-steps" hidden>
					<?php esc_html_e( 'Setup progress', 'erechnungsampel-for-woocommerce' ); ?>
				</button>
				<ol class="era-steps" id="era-steps" aria-label="<?php esc_attr_e( 'Setup progress', 'erechnungsampel-for-woocommerce' ); ?>">
					<li class="era-step <?php echo $has_key ? 'is-done' : 'is-current'; ?>">
						<span class="era-step-num" aria-hidden="true"><?php echo $has_key ? '✓' : '1'; ?></span>
						<div class="era-step-body">
							<strong><?php esc_html_e( 'Connect API key', 'erechnungsampel-for-woocommerce' ); ?></strong>
							<span>
								<?php if ( $has_key ) : ?>
									<?php esc_html_e( 'API key saved.', 'erechnungsampel-for-woocommerce' ); ?>
								<?php else : ?>
									<?php
									printf(
										/* translators: 1: opening link to dashboard keys, 2: closing link. */
										esc_html__( 'No credit card required for Free. %1$sCreate an API key%2$s.', 'erechnungsampel-for-woocommerce' ),
										'<a href="https://erechnungsampel.de/dashboard/keys" target="_blank" rel="noopener noreferrer">',
										'</a>'
									);
									?>
								<?php endif; ?>
							</span>
						</div>
					</li>
					<li class="era-step <?php echo empty( $missing ) ? 'is-done' : ( $has_key ? 'is-current' : '' ); ?>">
						<span class="era-step-num" aria-hidden="true"><?php echo empty( $missing ) ? '✓' : '2'; ?></span>
						<div class="era-step-body">
							<strong><?php esc_html_e( 'EN 16931 Seller Details', 'erechnungsampel-for-woocommerce' ); ?></strong>
							<span>
								<?php if ( empty( $missing ) ) : ?>
									<?php esc_html_e( 'Mandatory XRechnung seller fields complete.', 'erechnungsampel-for-woocommerce' ); ?>
								<?php else : ?>
									<a href="<?php echo esc_url( $base_url . '&tab=settings#era-seller-section' ); ?>">
										<?php
										echo esc_html(
											sprintf(
												/* translators: %d: number of missing mandatory seller fields. */
												__( '%d mandatory field(s) missing for order XML', 'erechnungsampel-for-woocommerce' ),
												count( $missing )
											)
										);
										?>
									</a>
								<?php endif; ?>
							</span>
						</div>
					</li>
					<li class="era-step">
						<span class="era-step-num" aria-hidden="true">3</span>
						<div class="era-step-body">
							<strong><?php esc_html_e( 'Validate or generate', 'erechnungsampel-for-woocommerce' ); ?></strong>
							<span>
								<?php esc_html_e( 'Upload an invoice in Validate & PDF or generate XRechnung inside any WooCommerce order.', 'erechnungsampel-for-woocommerce' ); ?>
							</span>
						</div>
					</li>
				</ol>
			<?php endif; ?>

			<nav class="nav-tab-wrapper era-tabs" aria-label="<?php esc_attr_e( 'eRechnungsAmpel navigation', 'erechnungsampel-for-woocommerce' ); ?>">
				<a
					href="<?php echo esc_url( $base_url . '&tab=validate' ); ?>"
					class="nav-tab <?php echo 'validate' === $active_tab ? 'nav-tab-active' : ''; ?>"
				>
					<?php esc_html_e( 'Validate & PDF', 'erechnungsampel-for-woocommerce' ); ?>
				</a>
				<a
					href="<?php echo esc_url( $base_url . '&tab=settings' ); ?>"
					class="nav-tab <?php echo 'settings' === $active_tab ? 'nav-tab-active' : ''; ?>"
				>
					<?php esc_html_e( 'Settings', 'erechnungsampel-for-woocommerce' ); ?>
				</a>
			</nav>

			<div class="era-panel">
				<?php
				if ( 'validate' === $active_tab ) {
					$this->render_validate_tab( $base_url );
				} else {
					$this->render_settings_tab();
				}
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Renders the Validate & Readable PDF tab.
	 *
	 * @param string $base_url Admin page base URL.
	 * @return void
	 */
	private function render_validate_tab( string $base_url ): void {
		$has_key = Settings::has_api_key();
		?>
		<?php if ( ! $has_key ) : ?>
			<div class="era-callout era-callout-warning">
				<p>
					<strong><?php esc_html_e( 'API key required:', 'erechnungsampel-for-woocommerce' ); ?></strong>
					<?php esc_html_e( 'Enter your eRechnungsAmpel API key in Settings to check invoices with the official KoSIT validator. The Free plan includes API access.', 'erechnungsampel-for-woocommerce' ); ?>
				</p>
				<p>
					<a class="button button-primary" href="<?php echo esc_url( $base_url . '&tab=settings' ); ?>">
						<?php esc_html_e( 'Open Settings', 'erechnungsampel-for-woocommerce' ); ?>
					</a>
				</p>
			</div>
		<?php endif; ?>

		<div class="era-card">
			<h2><?php esc_html_e( 'Validate XRechnung or ZUGFeRD / Factur-X', 'erechnungsampel-for-woocommerce' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'Upload any incoming or outgoing XRechnung XML or ZUGFeRD/Factur-X PDF (up to 10 MiB). The file is sent to api.erechnungsampel.de in Frankfurt, checked with the official KoSIT validator, and deleted within 30 minutes.', 'erechnungsampel-for-woocommerce' ); ?>
			</p>

			<form method="post" enctype="multipart/form-data" class="era-upload-form">
				<?php wp_nonce_field( 'erechnungsampel_wc_validate_file', 'erechnungsampel_wc_nonce' ); ?>
				<div class="era-file-row era-dropzone" id="era-dropzone">
					<label for="era-invoice-file" class="era-dropzone-label">
						<span class="era-dropzone-title"><?php esc_html_e( 'Choose an XRechnung XML or ZUGFeRD / Factur-X PDF, or drop it here', 'erechnungsampel-for-woocommerce' ); ?></span>
						<span class="era-dropzone-hint"><?php esc_html_e( 'XML (UBL/CII) or PDF with embedded XML · max. 10 MiB', 'erechnungsampel-for-woocommerce' ); ?></span>
					</label>
					<input
						type="file"
						id="era-invoice-file"
						name="invoice_file"
						accept=".xml,.pdf,application/xml,text/xml,application/pdf"
						required
						<?php disabled( ! $has_key ); ?>
					/>
					<p id="era-file-selected" class="era-file-selected" aria-live="polite"></p>
				</div>
				<div class="era-button-row">
					<button
						type="submit"
						name="erechnungsampel_wc_action"
						value="validate_file"
						class="button button-primary"
						<?php disabled( ! $has_key ); ?>
					>
						<?php esc_html_e( 'Validate with KoSIT', 'erechnungsampel-for-woocommerce' ); ?>
					</button>
					<button
						type="submit"
						name="erechnungsampel_wc_action"
						value="visualize_file"
						class="button button-secondary"
						<?php disabled( ! $has_key ); ?>
					>
						<?php esc_html_e( 'Download Readable PDF', 'erechnungsampel-for-woocommerce' ); ?>
					</button>
				</div>
			</form>

			<p class="era-footnote">
				<?php esc_html_e( 'Format validation only — no tax advice. Tax rates and exemptions remain the responsibility of your business and tax advisor.', 'erechnungsampel-for-woocommerce' ); ?>
			</p>
		</div>

		<?php
		if ( null !== $this->validation_report ) {
			$this->render_validation_report( $this->validation_report, $this->uploaded_filename );
		}
	}

	/**
	 * Renders a KoSIT validation report card.
	 *
	 * @param array<string, mixed> $report   API validation report JSON.
	 * @param string               $filename Uploaded filename.
	 * @return void
	 */
	private function render_validation_report( array $report, string $filename ): void {
		$light      = sanitize_key( (string) ( $report['traffic_light'] ?? 'red' ) );
		$format     = (string) ( $report['format'] ?? '' );
		$profile    = (string) ( $report['profile'] ?? '' );
		$rules_ver  = (string) ( $report['rules_version'] ?? '' );
		$duration   = absint( $report['duration_ms'] ?? 0 );
		$violations = is_array( $report['violations'] ?? null ) ? $report['violations'] : array();
		$invoice    = is_array( $report['invoice'] ?? null ) ? $report['invoice'] : null;

		$light_labels = array(
			'green'  => __( 'Green — Passed official KoSIT validation', 'erechnungsampel-for-woocommerce' ),
			'yellow' => __( 'Yellow — Valid with warnings', 'erechnungsampel-for-woocommerce' ),
			'red'    => __( 'Red — Failed official KoSIT validation', 'erechnungsampel-for-woocommerce' ),
		);
		$badge_label = $light_labels[ $light ] ?? $light_labels['red'];
		?>
		<div class="era-card era-report">
			<div class="era-report-head">
				<span class="era-badge era-badge-<?php echo esc_attr( $light ); ?>">
					<span class="era-dot" aria-hidden="true"></span>
					<?php echo esc_html( $badge_label ); ?>
				</span>
				<?php if ( '' !== $filename ) : ?>
					<span class="era-report-filename"><?php echo esc_html( $filename ); ?></span>
				<?php endif; ?>
			</div>

			<dl class="era-meta-grid">
				<div>
					<dt><?php esc_html_e( 'Format', 'erechnungsampel-for-woocommerce' ); ?></dt>
					<dd><?php echo esc_html( '' !== $format ? $format : '—' ); ?></dd>
				</div>
				<div>
					<dt><?php esc_html_e( 'Profile', 'erechnungsampel-for-woocommerce' ); ?></dt>
					<dd><?php echo esc_html( '' !== $profile ? $profile : '—' ); ?></dd>
				</div>
				<div>
					<dt><?php esc_html_e( 'KoSIT Rules', 'erechnungsampel-for-woocommerce' ); ?></dt>
					<dd><?php echo esc_html( '' !== $rules_ver ? $rules_ver : '—' ); ?></dd>
				</div>
				<div>
					<dt><?php esc_html_e( 'Duration', 'erechnungsampel-for-woocommerce' ); ?></dt>
					<dd>
						<?php
						echo esc_html(
							sprintf(
								/* translators: %d: validation duration in milliseconds. */
								__( '%d ms', 'erechnungsampel-for-woocommerce' ),
								$duration
							)
						);
						?>
					</dd>
				</div>
			</dl>

			<?php if ( null !== $invoice ) : ?>
				<h3><?php esc_html_e( 'Invoice Summary', 'erechnungsampel-for-woocommerce' ); ?></h3>
				<dl class="era-meta-grid">
					<div>
						<dt><?php esc_html_e( 'Invoice Number', 'erechnungsampel-for-woocommerce' ); ?></dt>
						<dd><?php echo esc_html( (string) ( $invoice['number'] ?? '—' ) ); ?></dd>
					</div>
					<div>
						<dt><?php esc_html_e( 'Issue Date', 'erechnungsampel-for-woocommerce' ); ?></dt>
						<dd><?php echo esc_html( (string) ( $invoice['issue_date'] ?? '—' ) ); ?></dd>
					</div>
					<div>
						<dt><?php esc_html_e( 'Seller', 'erechnungsampel-for-woocommerce' ); ?></dt>
						<dd><?php echo esc_html( (string) ( $invoice['seller']['name'] ?? '—' ) ); ?></dd>
					</div>
					<div>
						<dt><?php esc_html_e( 'Buyer', 'erechnungsampel-for-woocommerce' ); ?></dt>
						<dd><?php echo esc_html( (string) ( $invoice['buyer']['name'] ?? '—' ) ); ?></dd>
					</div>
					<?php if ( ! empty( $invoice['totals']['gross'] ) ) : ?>
						<div>
							<dt><?php esc_html_e( 'Gross Total', 'erechnungsampel-for-woocommerce' ); ?></dt>
							<dd>
								<?php
								echo esc_html(
									trim( (string) $invoice['totals']['gross'] . ' ' . (string) ( $invoice['currency'] ?? '' ) )
								);
								?>
							</dd>
						</div>
					<?php endif; ?>
				</dl>
			<?php endif; ?>

			<h3>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %d: number of rule findings reported by KoSIT. */
						__( 'Findings (%d)', 'erechnungsampel-for-woocommerce' ),
						count( $violations )
					)
				);
				?>
			</h3>

			<?php if ( empty( $violations ) ) : ?>
				<p class="era-clean-pass">
					<?php esc_html_e( 'No errors or warnings. The invoice meets all checked EN 16931 / XRechnung rules.', 'erechnungsampel-for-woocommerce' ); ?>
				</p>
			<?php else : ?>
				<div class="era-table-scroll">
				<table class="widefat striped era-violations-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Rule', 'erechnungsampel-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Severity', 'erechnungsampel-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Field', 'erechnungsampel-for-woocommerce' ); ?></th>
							<th><?php esc_html_e( 'Details', 'erechnungsampel-for-woocommerce' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $violations as $v ) : ?>
							<?php
							$rule      = (string) ( $v['rule'] ?? '' );
							$severity  = sanitize_key( (string) ( $v['severity'] ?? 'error' ) );
							$field     = (string) ( $v['field'] ?? '' );
							$msg       = (string) ( ! empty( $v['message'] ) ? $v['message'] : ( $v['original_message'] ?? '' ) );
							$expl_url  = (string) ( $v['explanation'] ?? '' );
							?>
							<tr>
								<td><code><?php echo esc_html( '' !== $rule ? $rule : '—' ); ?></code></td>
								<td>
									<span class="era-sev era-sev-<?php echo esc_attr( $severity ); ?>">
										<?php echo esc_html( ucfirst( $severity ) ); ?>
									</span>
								</td>
								<td><code><?php echo esc_html( '' !== $field ? $field : '—' ); ?></code></td>
								<td>
									<?php echo esc_html( $msg ); ?>
									<?php if ( '' !== $expl_url && wp_http_validate_url( $expl_url ) ) : ?>
										<br />
										<a href="<?php echo esc_url( $expl_url ); ?>" target="_blank" rel="noopener noreferrer">
											<?php esc_html_e( 'Rule guide on erechnungsampel.de', 'erechnungsampel-for-woocommerce' ); ?>
										</a>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * A API informa o saldo real. As datas aqui se referem ao cadastro da conta, não à instalação do plugin.
	 *
	 * @param int $timestamp Instante atual em segundos Unix.
	 * @return string
	 */
	public static function free_plan_description( int $timestamp ): string {
		if ( $timestamp < strtotime( '2027-02-01 00:00:00 UTC' ) ) {
			return __( 'Free includes 15 credits per month and 1 active API key for accounts created on or after 1 January 2027 at 00:00 UTC. For earlier accounts these limits apply from 1 February 2027 at 00:00 UTC.', 'erechnungsampel-for-woocommerce' );
		}

		return __( 'Free includes 15 credits per month and 1 active API key.', 'erechnungsampel-for-woocommerce' );
	}

	/**
	 * Renders the Settings tab (API credentials, Seller EN 16931 profile, WooCommerce opt-in toggles).
	 *
	 * @return void
	 */
	private function render_settings_tab(): void {
		$s       = Settings::get_all();
		$has_key = Settings::has_api_key();
		$masked  = Settings::get_masked_api_key();
		$missing = Settings::missing_seller_fields( $s );
		?>
		<form method="post" class="era-settings-form">
			<?php wp_nonce_field( 'erechnungsampel_wc_save_settings', 'erechnungsampel_wc_nonce' ); ?>
			<input type="hidden" name="erechnungsampel_wc_action" value="save_settings" />

			<div class="era-card era-connection">
				<h2><?php esc_html_e( 'API Connection (eRechnungsAmpel)', 'erechnungsampel-for-woocommerce' ); ?></h2>
				<p class="description">
					<?php
					printf(
						/* translators: 1: opening link to dashboard, 2: closing link. */
						esc_html__( 'Create an API key in your %1$seRechnungsAmpel dashboard%2$s. Invoice data is processed in Frankfurt and deleted within 30 minutes.', 'erechnungsampel-for-woocommerce' ),
						'<a href="https://erechnungsampel.de/dashboard/keys" target="_blank" rel="noopener noreferrer">',
						'</a>'
					);
					?>
				</p>
				<p class="description era-plan">
					<?php echo esc_html( self::free_plan_description( time() ) ); ?>
					<?php esc_html_e( 'Starter includes 500 credits per month and Pro includes 3,000.', 'erechnungsampel-for-woocommerce' ); ?>
				</p>

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">
							<label for="era-api-key"><?php esc_html_e( 'API Key', 'erechnungsampel-for-woocommerce' ); ?></label>
						</th>
						<td>
							<input
								type="password"
								id="era-api-key"
								name="api_key"
								value=""
								class="regular-text"
								autocomplete="new-password"
								placeholder="<?php echo esc_attr( $has_key ? $masked : 'era_live_...' ); ?>"
							/>
							<?php if ( $has_key ) : ?>
								<p class="description">
									<?php
									printf(
										/* translators: %s: masked preview of saved API key. */
										esc_html__( 'Saved key: %s. Leave blank to keep the existing key.', 'erechnungsampel-for-woocommerce' ),
										'<code>' . esc_html( $masked ) . '</code>'
									);
									?>
								</p>
								<label class="era-inline-check">
									<input type="checkbox" name="clear_api_key" value="1" />
									<?php esc_html_e( 'Remove stored API key', 'erechnungsampel-for-woocommerce' ); ?>
								</label>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="era-language"><?php esc_html_e( 'Report & PDF Language', 'erechnungsampel-for-woocommerce' ); ?></label>
						</th>
						<td>
							<select id="era-language" name="settings[language]">
								<option value="de" <?php selected( $s['language'], 'de' ); ?>>
									<?php esc_html_e( 'German (Deutsch)', 'erechnungsampel-for-woocommerce' ); ?>
								</option>
								<option value="en" <?php selected( $s['language'], 'en' ); ?>>
									<?php esc_html_e( 'English', 'erechnungsampel-for-woocommerce' ); ?>
								</option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Connection Check', 'erechnungsampel-for-woocommerce' ); ?></th>
						<td>
							<button type="button" id="era-test-connection" class="button button-secondary">
								<?php esc_html_e( 'Test Connection', 'erechnungsampel-for-woocommerce' ); ?>
							</button>
							<span id="era-test-result" class="era-test-result" role="status" aria-live="polite"></span>
						</td>
					</tr>
				</table>
			</div>

			<div class="era-card" id="era-seller-section">
				<h2><?php esc_html_e( 'Seller Details for XRechnung 3.0 (EN 16931)', 'erechnungsampel-for-woocommerce' ); ?></h2>
				<p class="description">
					<?php esc_html_e( 'Required by German XRechnung 3.0 rules (BR-DE-2, BR-DE-5, BR-DE-6, BR-DE-7, BR-DE-16, BT-34) when generating XRechnung XML from WooCommerce orders.', 'erechnungsampel-for-woocommerce' ); ?>
				</p>

				<?php if ( ! empty( $missing ) ) : ?>
					<div class="era-callout era-callout-info">
						<p>
							<strong><?php esc_html_e( 'Incomplete seller profile for XRechnung generation:', 'erechnungsampel-for-woocommerce' ); ?></strong>
							<?php echo esc_html( implode( ', ', $missing ) ); ?>
						</p>
					</div>
				<?php endif; ?>

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="era-seller-name"><?php esc_html_e( 'Company / Seller Name (BT-27)', 'erechnungsampel-for-woocommerce' ); ?></label></th>
						<td><input type="text" id="era-seller-name" name="settings[seller_name]" value="<?php echo esc_attr( (string) $s['seller_name'] ); ?>" class="regular-text" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="era-seller-street"><?php esc_html_e( 'Street Address (BT-35)', 'erechnungsampel-for-woocommerce' ); ?></label></th>
						<td><input type="text" id="era-seller-street" name="settings[seller_street]" value="<?php echo esc_attr( (string) $s['seller_street'] ); ?>" class="regular-text" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="era-seller-postcode"><?php esc_html_e( 'Postcode & City (BT-38 / BT-37)', 'erechnungsampel-for-woocommerce' ); ?></label></th>
						<td class="era-split-inputs">
							<input type="text" id="era-seller-postcode" name="settings[seller_postcode]" value="<?php echo esc_attr( (string) $s['seller_postcode'] ); ?>" class="small-text" placeholder="10115" aria-label="<?php esc_attr_e( 'Postcode', 'erechnungsampel-for-woocommerce' ); ?>" />
							<input type="text" id="era-seller-city" name="settings[seller_city]" value="<?php echo esc_attr( (string) $s['seller_city'] ); ?>" class="regular-text" placeholder="Berlin" aria-label="<?php esc_attr_e( 'City', 'erechnungsampel-for-woocommerce' ); ?>" />
							<input type="text" id="era-seller-country" name="settings[seller_country]" value="<?php echo esc_attr( (string) $s['seller_country'] ); ?>" class="small-text" maxlength="2" placeholder="DE" aria-label="<?php esc_attr_e( 'Country Code', 'erechnungsampel-for-woocommerce' ); ?>" />
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="era-seller-vat"><?php esc_html_e( 'VAT ID / USt-IdNr. (BT-31)', 'erechnungsampel-for-woocommerce' ); ?></label></th>
						<td><input type="text" id="era-seller-vat" name="settings[seller_vat_id]" value="<?php echo esc_attr( (string) $s['seller_vat_id'] ); ?>" class="regular-text" placeholder="DE123456789" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="era-seller-tax"><?php esc_html_e( 'Tax Number / Steuernummer (BT-32)', 'erechnungsampel-for-woocommerce' ); ?></label></th>
						<td><input type="text" id="era-seller-tax" name="settings[seller_tax_number]" value="<?php echo esc_attr( (string) $s['seller_tax_number'] ); ?>" class="regular-text" placeholder="201/123/45678" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="era-contact-name"><?php esc_html_e( 'Contact Person (BG-6 / BR-DE-5)', 'erechnungsampel-for-woocommerce' ); ?></label></th>
						<td><input type="text" id="era-contact-name" name="settings[seller_contact_name]" value="<?php echo esc_attr( (string) $s['seller_contact_name'] ); ?>" class="regular-text" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="era-contact-phone"><?php esc_html_e( 'Contact Phone (BT-42 / BR-DE-6)', 'erechnungsampel-for-woocommerce' ); ?></label></th>
						<td><input type="text" id="era-contact-phone" name="settings[seller_contact_phone]" value="<?php echo esc_attr( (string) $s['seller_contact_phone'] ); ?>" class="regular-text" placeholder="+49 30 1234567" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="era-contact-email"><?php esc_html_e( 'Contact Email (BT-43 / BR-DE-7)', 'erechnungsampel-for-woocommerce' ); ?></label></th>
						<td><input type="email" id="era-contact-email" name="settings[seller_contact_email]" value="<?php echo esc_attr( (string) $s['seller_contact_email'] ); ?>" class="regular-text" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="era-electronic-addr"><?php esc_html_e( 'Electronic Address (BT-34)', 'erechnungsampel-for-woocommerce' ); ?></label></th>
						<td>
							<input type="email" id="era-electronic-addr" name="settings[seller_electronic_address]" value="<?php echo esc_attr( (string) $s['seller_electronic_address'] ); ?>" class="regular-text" />
							<p class="description"><?php esc_html_e( 'Email address used for the mandatory XRechnung 3.0 seller electronic address (scheme EM).', 'erechnungsampel-for-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="era-iban"><?php esc_html_e( 'Bank IBAN & BIC (SEPA)', 'erechnungsampel-for-woocommerce' ); ?></label></th>
						<td class="era-split-inputs">
							<input type="text" id="era-iban" name="settings[seller_iban]" value="<?php echo esc_attr( (string) $s['seller_iban'] ); ?>" class="regular-text" placeholder="DE02120300000000202051" aria-label="<?php esc_attr_e( 'IBAN', 'erechnungsampel-for-woocommerce' ); ?>" />
							<input type="text" id="era-bic" name="settings[seller_bic]" value="<?php echo esc_attr( (string) $s['seller_bic'] ); ?>" class="small-text" placeholder="BYLADEM1001" aria-label="<?php esc_attr_e( 'BIC', 'erechnungsampel-for-woocommerce' ); ?>" />
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="era-account-holder"><?php esc_html_e( 'Account Holder Name', 'erechnungsampel-for-woocommerce' ); ?></label></th>
						<td><input type="text" id="era-account-holder" name="settings[seller_account_holder]" value="<?php echo esc_attr( (string) $s['seller_account_holder'] ); ?>" class="regular-text" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="era-legal-note"><?php esc_html_e( 'Commercial Register Note (REG)', 'erechnungsampel-for-woocommerce' ); ?></label></th>
						<td><input type="text" id="era-legal-note" name="settings[seller_legal_note]" value="<?php echo esc_attr( (string) $s['seller_legal_note'] ); ?>" class="large-text" placeholder="Amtsgericht Berlin-Charlottenburg, HRB 123456" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="era-invoice-prefix"><?php esc_html_e( 'Invoice Number Prefix & Payment Terms', 'erechnungsampel-for-woocommerce' ); ?></label></th>
						<td class="era-split-inputs">
							<input type="text" id="era-invoice-prefix" name="settings[invoice_prefix]" value="<?php echo esc_attr( (string) $s['invoice_prefix'] ); ?>" class="small-text" placeholder="RE-" aria-label="<?php esc_attr_e( 'Invoice prefix', 'erechnungsampel-for-woocommerce' ); ?>" />
							<input type="number" id="era-payment-days" name="settings[payment_terms_days]" value="<?php echo esc_attr( (string) $s['payment_terms_days'] ); ?>" class="small-text" min="0" max="365" aria-label="<?php esc_attr_e( 'Payment terms in days', 'erechnungsampel-for-woocommerce' ); ?>" />
							<span class="description"><?php esc_html_e( 'days', 'erechnungsampel-for-woocommerce' ); ?></span>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Small Business Exemption (§ 19 UStG)', 'erechnungsampel-for-woocommerce' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="settings[kleinunternehmer]" value="1" <?php checked( ! empty( $s['kleinunternehmer'] ) ); ?> />
								<?php esc_html_e( 'Apply VAT category E (Exempt) per § 19 UStG (Kleinunternehmerregelung)', 'erechnungsampel-for-woocommerce' ); ?>
							</label>
							<br />
							<input type="text" name="settings[kleinunternehmer_note]" value="<?php echo esc_attr( (string) $s['kleinunternehmer_note'] ); ?>" class="large-text era-mt-6" />
							<p class="description"><?php esc_html_e( 'Your tax advisor determines whether § 19 UStG applies to your business.', 'erechnungsampel-for-woocommerce' ); ?></p>
						</td>
					</tr>
				</table>
			</div>

			<?php if ( class_exists( '\WooCommerce' ) ) : ?>
				<div class="era-card">
					<h2><?php esc_html_e( 'WooCommerce Automation (Opt-in)', 'erechnungsampel-for-woocommerce' ); ?></h2>
					<p class="description">
						<?php esc_html_e( 'All external API transmissions are strictly opt-in. An XRechnung XML is only attached to emails or offered for customer download after passing official KoSIT validation with zero errors.', 'erechnungsampel-for-woocommerce' ); ?>
					</p>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'Checkout B2B / B2G Fields', 'erechnungsampel-for-woocommerce' ); ?></th>
							<td>
								<label>
									<input type="checkbox" name="settings[enable_checkout_fields]" value="1" <?php checked( ! empty( $s['enable_checkout_fields'] ) ); ?> />
									<?php esc_html_e( 'Show optional Buyer Reference / Leitweg-ID (BT-10) and VAT ID fields on WooCommerce Checkout (Block & Classic Checkout)', 'erechnungsampel-for-woocommerce' ); ?>
								</label>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Automatic Generation', 'erechnungsampel-for-woocommerce' ); ?></th>
							<td>
								<label>
									<input type="checkbox" name="settings[auto_generate_completed]" value="1" <?php checked( ! empty( $s['auto_generate_completed'] ) ); ?> />
									<?php esc_html_e( 'Generate and validate XRechnung automatically when an order is marked Completed (consumes 1 validation credit per order)', 'erechnungsampel-for-woocommerce' ); ?>
								</label>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Customer Email Attachment', 'erechnungsampel-for-woocommerce' ); ?></th>
							<td>
								<label>
									<input type="checkbox" name="settings[attach_to_email]" value="1" <?php checked( ! empty( $s['attach_to_email'] ) ); ?> />
									<?php esc_html_e( 'Attach KoSIT-verified XRechnung XML to Customer Completed Order and Customer Invoice emails', 'erechnungsampel-for-woocommerce' ); ?>
								</label>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'My Account Download', 'erechnungsampel-for-woocommerce' ); ?></th>
							<td>
								<label>
									<input type="checkbox" name="settings[allow_my_account_download]" value="1" <?php checked( ! empty( $s['allow_my_account_download'] ) ); ?> />
									<?php esc_html_e( 'Allow logged-in customers to download their KoSIT-verified XRechnung XML from My Account → Orders', 'erechnungsampel-for-woocommerce' ); ?>
								</label>
							</td>
						</tr>
					</table>
				</div>
			<?php endif; ?>

			<?php submit_button( __( 'Save Settings', 'erechnungsampel-for-woocommerce' ) ); ?>
		</form>
		<?php
	}
}
