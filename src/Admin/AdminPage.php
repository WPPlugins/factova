<?php
/**
 * Admin screens: WooCommerce > Facturas and the setup wizard.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Admin;

use Factova\Alerts\Monitor;
use Factova\Core\Settings;
use Factova\Integrity\CloneGuard;
use Factova\Setup\SetupService;
use Factova\Tools\Exporter;

defined( 'ABSPATH' ) || exit;

/**
 * ARCHITECTURE § 7.1. One React app (build/admin.js) mounted in `admin.php?page=factova` and in the
 * full-screen wizard `admin.php?page=factova-setup`. Its CSS and JS are enqueued only there.
 *
 * Notices (WordPress.org guideline 11, 0.2.10): everything that needs attention is listed in the
 * Overview of Factova's own page. Outside it, only the notices that stop the issuing of legal invoices
 * appear, and only on the WooCommerce order screens, where the merchant sees the consequence: they say
 * what happened and link to the screen that solves it, can be hidden for a week, and disappear when the
 * cause is solved. Never advertising. Factova Pro is only mentioned in the «Pro» tab inside
 * page=factova (ARCHITECTURE § 15.1, A10). Factova never checks whether an extension is active.
 *
 * @since 0.5.0
 */
final class AdminPage {

	public const SLUG       = 'factova';
	public const SETUP_SLUG = 'factova-setup';

	public const DISMISS_META = 'factova_dismissed_notices';

	/**
	 * Screens outside Factova where a critical notice may appear: the WooCommerce order list and the
	 * order edit screen (HPOS and posts storage).
	 */
	public const ORDER_SCREENS = array( 'woocommerce_page_wc-orders', 'edit-shop_order', 'shop_order' );

	/**
	 * Keys of the notices that can be hidden.
	 */
	public const NOTICE_KEYS = array( 'key', 'clone', 'integrity', 'consent', 'setup' );

	/**
	 * Page of the web that explains Factova Pro. Only a link: Factova never calls it.
	 */
	public const PRO_INFO_URL = 'https://factova.es/pro/';

	/**
	 * Screen hooks of our pages.
	 *
	 * @var string[]
	 */
	private array $hooks = array();

	/**
	 * Constructor.
	 *
	 * @param Exporter $exporter Exporter.
	 */
	public function __construct( private Exporter $exporter ) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ), 60 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'notice_script' ) );
		add_action( 'admin_notices', array( $this, 'notices' ) );
		add_action( 'admin_init', array( $this, 'dismiss' ) );
		add_action( 'admin_post_factova_export', array( $this, 'export' ) );
		add_filter( 'plugin_action_links_' . FACTOVA_BASENAME, array( $this, 'action_links' ) );
	}

	/**
	 * Menu entries.
	 */
	public function menu(): void {
		$this->hooks[] = (string) add_submenu_page(
			'woocommerce',
			__( 'Invoices', 'factova' ),
			__( 'Invoices', 'factova' ),
			Capabilities::VIEW_INVOICES,
			self::SLUG,
			array( $this, 'render' )
		);
		$this->hooks[] = (string) add_submenu_page(
			'',
			__( 'Factova setup', 'factova' ),
			__( 'Factova setup', 'factova' ),
			Capabilities::MANAGE_SETTINGS,
			self::SETUP_SLUG,
			array( $this, 'render_setup' )
		);
		// Pages without a parent menu get no title from WordPress (strip_tags( null ) notice).
		add_action(
			'load-' . end( $this->hooks ),
			static function (): void {
				$GLOBALS['title'] = __( 'Factova setup', 'factova' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Admin page title of a hidden page.
			}
		);
	}

	/**
	 * App root.
	 */
	public function render(): void {
		echo '<div class="wrap factova-wrap"><h1 class="screen-reader-text">' . esc_html__( 'Invoices', 'factova' ) . '</h1><div id="factova-admin-root" data-view="app"><p>' . esc_html__( 'Loading…', 'factova' ) . '</p></div></div>';
	}

	/**
	 * Wizard root.
	 */
	public function render_setup(): void {
		echo '<div class="wrap factova-wrap factova-setup"><h1 class="screen-reader-text">' . esc_html__( 'Factova setup', 'factova' ) . '</h1><div id="factova-admin-root" data-view="setup"><p>' . esc_html__( 'Loading…', 'factova' ) . '</p></div></div>';
	}

	/**
	 * Scripts and styles, only on our two pages.
	 *
	 * @param string $hook Screen hook.
	 */
	public function enqueue( $hook ): void {
		if ( ! in_array( (string) $hook, $this->hooks, true ) ) {
			return;
		}
		$asset = FACTOVA_PATH . 'build/admin.asset.php';
		$deps  = is_readable( $asset ) ? (array) include $asset : array(
			'dependencies' => array(),
			'version'      => FACTOVA_VERSION,
		);
		wp_enqueue_script( 'factova-admin', FACTOVA_URL . 'build/admin.js', (array) $deps['dependencies'], (string) $deps['version'], true );
		wp_set_script_translations( 'factova-admin', 'factova' );
		wp_enqueue_style( 'wp-components' );
		if ( is_readable( FACTOVA_PATH . 'build/style-admin.css' ) ) {
			wp_enqueue_style( 'factova-admin', FACTOVA_URL . 'build/style-admin.css', array( 'wp-components' ), (string) $deps['version'] );
		}
		wp_localize_script(
			'factova-admin',
			'factovaAdmin',
			array(
				'appUrl'         => admin_url( 'admin.php?page=' . self::SLUG ),
				'setupUrl'       => admin_url( 'admin.php?page=' . self::SETUP_SLUG ),
				'ordersUrl'      => admin_url( 'admin.php?page=wc-orders' ),
				// 0.2.8: WooCommerce > Settings > Tax, for the «Calculate tax based on» recommendation.
				'taxSettingsUrl' => current_user_can( 'manage_woocommerce' ) ? admin_url( 'admin.php?page=wc-settings&tab=tax' ) : '',
				'version'        => FACTOVA_VERSION,
				'caps'           => array(
					'issue'       => current_user_can( Capabilities::ISSUE_INVOICES ),
					'settings'    => current_user_can( Capabilities::MANAGE_SETTINGS ),
					'certificate' => current_user_can( Capabilities::MANAGE_CERTIFICATE ),
				),
				// ARCHITECTURE § 15.1.1: links of the «Pro» tab (never fetched by Factova).
				'upgradeUrls'    => array(
					'plans' => self::upgrade_url( 'plans' ),
				),
				'currency'       => 'EUR',
				'locale'         => str_replace( '_', '-', determine_locale() ),
				'privacyText'    => wp_kses_post( \Factova\Legal\Privacy::policy_text() ),
				'exportNonce'    => wp_create_nonce( 'factova_export' ),
				'exportAction'   => admin_url( 'admin-post.php' ),
				// UX M8/M13: local times, country names, default description and the F2 limit.
				'timezone'       => wp_timezone_string(),
				'countries'      => function_exists( 'WC' ) && WC()->countries ? WC()->countries->get_countries() : array(),
				'description'    => (string) \Factova\Core\Settings::get( 'description' ),
				'f2Limit'        => \Factova\Core\Settings::f2_limit_cents(),
			)
		);
		if ( current_user_can( Capabilities::MANAGE_SETTINGS ) && function_exists( 'wp_enqueue_media' ) ) {
			wp_enqueue_media(); // UX A9: the logo is chosen from the media library.
		}
		/**
		 * Fires after the admin app of Factova is enqueued (an extension adds its own scripts, which use the
		 * `wp.hooks` filters factova.admin.tabs, factova.admin.settingsSections,
		 * factova.admin.invoiceActions and factova.admin.exporters, and the slots
		 * FactovaInvoiceDetailAfter and FactovaSettingsAfter).
		 *
		 * @since 0.2.0
		 *
		 * @param string $hook Screen hook suffix.
		 */
		do_action( 'factova_admin_enqueue', (string) $hook );
	}

	/**
	 * Critical notices only (guideline 11, 0.2.10): issuing of legal invoices is stopped. On the order
	 * screens only, for whoever can act on it, hideable for a week per user, and gone when solved. The
	 * rest (another invoice plugin, corrective invoices waiting or rejected, recommendations) is in the
	 * Overview of Factova. No notice about FACTOVA_SECRET (DECISIONES 26-11-2026, point 2).
	 */
	public function notices(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen || ! in_array( (string) $screen->id, self::ORDER_SCREENS, true ) || ! current_user_can( Capabilities::VIEW_INVOICES ) ) {
			return;
		}
		$tools    = admin_url( 'admin.php?page=' . self::SLUG . '#/tools' );
		$messages = array();
		$reason   = Monitor::block_reason( factova()->container()->get( \Factova\Integrity\KeyGuard::class ) );
		if ( \Factova\Orders\HoldReason::KEY_CHANGED === $reason ) {
			$messages['key'] = array( __( 'Factova paused issuing invoices: the encryption key of the site changed and an administrator has to confirm it. Your invoices are safe.', 'factova' ), $tools, __( 'Confirm in Tools', 'factova' ) );
		} elseif ( null !== CloneGuard::flag() ) {
			$messages['clone'] = array( __( 'Factova paused issuing invoices: this site looks like a copy of the shop.', 'factova' ), $tools, __( 'Resolve', 'factova' ) );
		} elseif ( \Factova\Orders\HoldReason::CHAIN_INTEGRITY === $reason ) {
			$messages['integrity'] = array( __( 'Factova blocked issuing invoices: the check that the invoices have not been altered failed.', 'factova' ), $tools, __( 'See Tools', 'factova' ) );
		}
		$environment = \Factova\Fiscal\Environment::tryFrom( (string) \Factova\Core\Settings::get( 'environment' ) );
		if ( null !== $environment && 'outdated' === \Factova\Setup\Consent::state( $environment ) && current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			$messages['consent'] = array( __( 'Factova paused issuing invoices: the consent texts changed in this version and you have to accept them again.', 'factova' ), admin_url( 'admin.php?page=' . self::SETUP_SLUG ), __( 'Accept the new texts', 'factova' ) );
		} elseif ( ! SetupService::completed() && current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			$messages['setup'] = array( __( 'Factova is not set up yet: paid orders wait without an invoice until you finish the setup.', 'factova' ), admin_url( 'admin.php?page=' . self::SETUP_SLUG ), __( 'Finish the setup', 'factova' ) );
		}
		$dismissed = (array) get_user_meta( get_current_user_id(), self::DISMISS_META, true );
		foreach ( $messages as $key => $message ) {
			if ( (int) ( $dismissed[ $key ] ?? 0 ) > time() ) {
				continue;
			}
			$dismiss = wp_nonce_url( add_query_arg( 'factova-dismiss', $key ), 'factova-dismiss-' . $key );
			printf(
				'<div class="notice notice-error is-dismissible factova-notice" data-factova-dismiss="%4$s"><p>%1$s <a href="%2$s">%3$s</a> · <a href="%4$s">%5$s</a></p></div>',
				esc_html( $message[0] ),
				esc_url( $message[1] ),
				esc_html( $message[2] ),
				esc_url( $dismiss ),
				esc_html__( 'Hide for a week', 'factova' )
			);
		}
	}

	/**
	 * AUDITORIA-0.2.10 L-4: the «X» of a notice hides it for a week too, like the link. On the order
	 * screens only; it calls the same address with its nonce (dismiss()), in the background.
	 *
	 * @param string $hook Screen hook.
	 */
	public function notice_script( $hook ): void {
		unset( $hook );
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen || ! in_array( (string) $screen->id, self::ORDER_SCREENS, true ) || ! current_user_can( Capabilities::VIEW_INVOICES ) ) {
			return;
		}
		wp_register_script( 'factova-notices', false, array(), FACTOVA_VERSION, true );
		wp_enqueue_script( 'factova-notices' );
		wp_add_inline_script(
			'factova-notices',
			"document.addEventListener('click',function(e){var b=e.target.closest&&e.target.closest('.factova-notice .notice-dismiss');if(!b){return;}var n=b.closest('.factova-notice');if(n&&n.dataset.factovaDismiss&&window.fetch){window.fetch(n.dataset.factovaDismiss,{credentials:'same-origin'});}});"
		);
	}

	/**
	 * Hides a notice for seven days for the current user (`?factova-dismiss=<key>` with its nonce). The
	 * nonce is checked before anything else is read, and only someone who sees the notices can hide them.
	 */
	public function dismiss(): void {
		if ( ! isset( $_GET['factova-dismiss'], $_GET['_wpnonce'] ) ) {
			return;
		}
		$key = sanitize_key( wp_unslash( $_GET['factova-dismiss'] ) );
		if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET['_wpnonce'] ) ), 'factova-dismiss-' . $key ) ) {
			wp_die( esc_html__( 'The link has expired. Reload the page and try again.', 'factova' ), '', array( 'response' => 403 ) );
		}
		if ( ! is_user_logged_in() || ! current_user_can( Capabilities::VIEW_INVOICES ) || ! in_array( $key, self::NOTICE_KEYS, true ) ) {
			wp_die( esc_html__( 'You do not have permission to do this. Ask an administrator of the shop.', 'factova' ), '', array( 'response' => 403 ) );
		}
		$dismissed         = (array) get_user_meta( get_current_user_id(), self::DISMISS_META, true );
		$dismissed[ $key ] = time() + WEEK_IN_SECONDS;
		update_user_meta( get_current_user_id(), self::DISMISS_META, $dismissed );
		wp_safe_redirect( remove_query_arg( array( 'factova-dismiss', '_wpnonce' ) ) );
		exit;
	}

	/**
	 * Link of the plugin row: «Settings» only (guideline 11, 0.2.10: nothing about the Pro outside
	 * Factova's own page).
	 *
	 * @param array<int|string, string> $links Links.
	 * @return array<int|string, string>
	 */
	public function action_links( $links ): array {
		$own = array(
			'settings' => '<a href="' . esc_url( admin_url( 'admin.php?page=' . ( SetupService::completed() ? self::SLUG : self::SETUP_SLUG ) ) ) . '">' . esc_html__( 'Settings', 'factova' ) . '</a>',
		);
		return array_merge( $own, (array) $links );
	}

	/**
	 * Address of a link of the «Pro» tab. Only a link: Factova never requests it.
	 *
	 * @param string $placement «plans» or «start».
	 */
	public static function upgrade_url( string $placement ): string {
		$url = 'start' === $placement ? self::PRO_INFO_URL . '#prueba' : self::PRO_INFO_URL;
		/**
		 * Filters the address of a link of the «Pro» tab (for example, to add campaign parameters).
		 *
		 * @since 0.2.8
		 *
		 * @param string $url       Address.
		 * @param string $placement «plans» or «start».
		 */
		$url = (string) apply_filters( 'factova_upgrade_url', $url, $placement );
		return 'https' === wp_parse_url( $url, PHP_URL_SCHEME ) ? esc_url_raw( $url ) : self::PRO_INFO_URL;
	}

	/**
	 * Export download (`admin-post.php?action=factova_export`).
	 */
	public function export(): void {
		check_admin_referer( 'factova_export' );
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You cannot export the invoices.', 'factova' ), '', array( 'response' => 403 ) );
		}
		$kind = isset( $_POST['kind'] ) ? sanitize_key( wp_unslash( $_POST['kind'] ) ) : '';
		$from = isset( $_POST['from'] ) ? sanitize_text_field( wp_unslash( $_POST['from'] ) ) : '';
		$to   = isset( $_POST['to'] ) ? sanitize_text_field( wp_unslash( $_POST['to'] ) ) : '';
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) || $from > $to ) {
			wp_die( esc_html__( 'Choose a valid date range.', 'factova' ), '', array( 'response' => 400 ) );
		}
		$environment = (string) Settings::get( 'environment' );
		$user        = get_current_user_id();
		nocache_headers();
		if ( 'pdf' === $kind ) {
			$path = $this->exporter->pdf_zip( $environment, $from, $to, $user );
			header( 'Content-Type: application/zip' );
			header( 'Content-Disposition: attachment; filename="facturas-' . $from . '-' . $to . '.zip"' );
			header( 'Content-Length: ' . (string) filesize( $path ) );
			readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streamed private file.
			wp_delete_file( $path );
			exit;
		}
		$out = fopen( 'php://output', 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streamed download.
		if ( false === $out ) {
			wp_die( esc_html__( 'The export could not start.', 'factova' ) );
		}
		if ( 'xml' === $kind ) {
			header( 'Content-Type: application/xml; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="registros-' . $from . '-' . $to . '.xml"' );
			$this->exporter->records_xml( $out, $environment, $from, $to, $user );
		} else {
			header( 'Content-Type: text/csv; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="facturas-' . $from . '-' . $to . '.csv"' );
			$this->exporter->invoices_csv( $out, $environment, $from, $to, $user );
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Streamed download.
		exit;
	}
}
