<?php
/**
 * Core plugin orchestrator.
 *
 * @package ERechnungsAmpel\WooCommerce
 */

namespace ERechnungsAmpel\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Bootstraps admin pages, assets, AJAX endpoints, and WooCommerce integration.
 */
class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Admin validator & settings screen controller.
	 *
	 * @var Validator_Page
	 */
	private Validator_Page $validator_page;

	/**
	 * WooCommerce integration controller.
	 *
	 * @var WooCommerce_Integration
	 */
	private WooCommerce_Integration $woocommerce_integration;

	/**
	 * Returns singleton instance.
	 *
	 * @return self
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		$this->validator_page          = new Validator_Page();
		$this->woocommerce_integration = new WooCommerce_Integration();
	}

	/**
	 * Hooks plugin services into WordPress and WooCommerce.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( ERECHNUNGSAMPEL_WC_FILE ), array( $this, 'add_action_links' ) );

		$this->validator_page->init();

		if ( class_exists( '\WooCommerce' ) ) {
			$this->woocommerce_integration->init();
		}
	}

	/**
	 * Enqueues admin CSS/JS only on eRechnungsAmpel and WooCommerce order screens.
	 *
	 * @param string $hook_suffix Current WP admin screen hook.
	 * @return void
	 */
	public function enqueue_admin_assets( string $hook_suffix ): void {
		$allowed_hooks = array(
			'woocommerce_page_erechnungsampel-wc',
			'tools_page_erechnungsampel-wc',
			'woocommerce_page_wc-orders',
			'post.php',
			'post-new.php',
			'edit.php',
		);

		$is_allowed = in_array( $hook_suffix, $allowed_hooks, true );
		if ( ! $is_allowed ) {
			return;
		}

		// Restrict generic post/edit screens strictly to shop_order.
		if ( in_array( $hook_suffix, array( 'post.php', 'post-new.php', 'edit.php' ), true ) ) {
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( ! $screen || 'shop_order' !== $screen->post_type ) {
				return;
			}
		}

		wp_enqueue_style(
			'erechnungsampel-wc-admin',
			ERECHNUNGSAMPEL_WC_URL . 'assets/css/admin.css',
			array(),
			ERECHNUNGSAMPEL_WC_VERSION
		);

		wp_enqueue_script(
			'erechnungsampel-wc-admin',
			ERECHNUNGSAMPEL_WC_URL . 'assets/js/admin.js',
			array(),
			ERECHNUNGSAMPEL_WC_VERSION,
			true
		);

		wp_localize_script(
			'erechnungsampel-wc-admin',
			'erechnungsampelWcAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'erechnungsampel_wc_ajax' ),
				'i18n'    => array(
					'testing'         => __( 'Testing connection…', 'erechnungsampel-for-woocommerce' ),
					'generating'      => __( 'Generating XRechnung and validating with KoSIT…', 'erechnungsampel-for-woocommerce' ),
					'networkError'    => __( 'Network error while contacting WordPress. Please try again.', 'erechnungsampel-for-woocommerce' ),
					'greenLabel'      => __( 'Green (Valid)', 'erechnungsampel-for-woocommerce' ),
					'yellowLabel'     => __( 'Yellow (Warnings)', 'erechnungsampel-for-woocommerce' ),
					'redLabel'        => __( 'Red (Errors)', 'erechnungsampel-for-woocommerce' ),
					/* translators: 1: plan name, 2: credit balance, 3: validate cost, 4: pdf visualize cost. */
					'creditsTemplate' => __( 'Connected — Plan: %1$s · Balance: %2$s credits (Validate: %3$s, PDF: %4$s)', 'erechnungsampel-for-woocommerce' ),
					/* translators: 1: plan name, 2: credit balance. */
					'pillTemplate'    => __( '%1$s · %2$s credits', 'erechnungsampel-for-woocommerce' ),
					/* translators: 1: selected file name, 2: formatted file size in KB. */
					'selectedFile'    => __( 'Selected: %1$s (%2$s KB)', 'erechnungsampel-for-woocommerce' ),
				),
			)
		);
	}

	/**
	 * Adds Settings and Validate links on the Plugins screen.
	 *
	 * @param array<int, string> $links Existing action links.
	 * @return array<int, string>
	 */
	public function add_action_links( array $links ): array {
		$parent = class_exists( '\WooCommerce' ) ? 'admin.php' : 'tools.php';
		$base   = admin_url( $parent . '?page=erechnungsampel-wc' );

		$custom = array(
			'<a href="' . esc_url( $base . '&tab=settings' ) . '">' . esc_html__( 'Settings', 'erechnungsampel-for-woocommerce' ) . '</a>',
			'<a href="' . esc_url( $base . '&tab=validate' ) . '">' . esc_html__( 'Validate E-Invoice', 'erechnungsampel-for-woocommerce' ) . '</a>',
		);

		return array_merge( $custom, $links );
	}
}
