<?php
/**
 * Runtime requirements.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Compat;

use Factova\Persistence\Migrations;

defined( 'ABSPATH' ) || exit;

/**
 * Checks PHP, WordPress, WooCommerce, PHP extensions and the storage engine of the tables
 * (ARCHITECTURE D14 and § 1.2).
 *
 * Blocking failures stop the issuing engine from loading. Informational checks (sodium, libcurl
 * with in-memory certificates) are reported to the setup wizard but never block: both have a
 * documented fallback.
 *
 * @since 0.1.0
 */
final class Requirements {

	/**
	 * PHP extensions without which the plugin cannot work.
	 *
	 * @var string[]
	 */
	public const REQUIRED_EXTENSIONS = array( 'openssl', 'curl', 'dom', 'libxml', 'xmlwriter', 'mbstring' );

	/**
	 * Minimum libcurl version that accepts certificates from memory (CURLOPT_SSLCERT_BLOB).
	 */
	public const MIN_LIBCURL_FOR_BLOBS = '7.71.0';

	/**
	 * Blocking failures: code => detail.
	 *
	 * @var array<string, string>
	 */
	private array $failures = array();

	/**
	 * Whether every blocking requirement is met.
	 */
	public function met(): bool {
		$this->failures = array();

		if ( version_compare( PHP_VERSION, FACTOVA_MIN_PHP, '<' ) ) {
			$this->failures['php'] = PHP_VERSION;
		}

		$wp_version = (string) get_bloginfo( 'version' );
		if ( version_compare( $wp_version, FACTOVA_MIN_WP, '<' ) ) {
			$this->failures['wordpress'] = $wp_version;
		}

		if ( ! class_exists( 'WooCommerce' ) || ! defined( 'WC_VERSION' ) ) {
			$this->failures['woocommerce_missing'] = '';
		} elseif ( version_compare( (string) WC_VERSION, FACTOVA_MIN_WC, '<' ) ) {
			$this->failures['woocommerce_version'] = (string) WC_VERSION;
		}

		$missing = array_values( array_filter( self::REQUIRED_EXTENSIONS, static fn( string $ext ): bool => ! extension_loaded( $ext ) ) );
		if ( $missing ) {
			$this->failures['extensions'] = implode( ', ', $missing );
		}

		$schema_error = Migrations::schema_error();
		if ( '' !== $schema_error ) {
			$this->failures['schema'] = $schema_error;
		}

		return array() === $this->failures;
	}

	/**
	 * Blocking failures found by the last call to met().
	 *
	 * @return array<string, string> Code => detail.
	 */
	public function failures(): array {
		return $this->failures;
	}

	/**
	 * Informational checks for the setup wizard (never blocking).
	 *
	 * @return array{sodium: bool, curl_blobs: bool, libcurl: string}
	 */
	public static function informational(): array {
		$libcurl = '';
		if ( function_exists( 'curl_version' ) ) {
			$info    = curl_version();
			$libcurl = is_array( $info ) ? (string) ( $info['version'] ?? '' ) : '';
		}
		return array(
			'sodium'     => function_exists( 'sodium_crypto_secretbox' ),
			'curl_blobs' => '' !== $libcurl && version_compare( $libcurl, self::MIN_LIBCURL_FOR_BLOBS, '>=' ) && defined( 'CURLOPT_SSLCERT_BLOB' ),
			'libcurl'    => $libcurl,
		);
	}

	/**
	 * Hooks the notice. Critical (guideline 11, 0.2.10): with an unmet requirement Factova issues no
	 * invoice and loads none of its screens, so the notice appears where the administrator can fix it,
	 * the Plugins screen (as WordPress does with «Requires Plugins»), and on the WooCommerce order
	 * screens. Only for whoever can manage plugins.
	 */
	public function register_notice(): void {
		add_action( 'admin_notices', array( $this, 'render_notice' ) );
	}

	/**
	 * Renders the notice.
	 */
	public function render_notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( (string) $screen->id, array( 'plugins', 'woocommerce_page_wc-orders', 'edit-shop_order', 'shop_order' ), true ) ) {
			return;
		}
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		$messages = array();
		foreach ( $this->failures as $code => $detail ) {
			$messages[] = $this->message( $code, $detail );
		}
		if ( ! $messages ) {
			return;
		}

		echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Factova is not issuing invoices.', 'factova' ) . '</strong> '
			. esc_html__( 'Orders are not affected, but no invoice will be issued until this is fixed:', 'factova' ) . '</p><ul>';
		foreach ( $messages as $message ) {
			echo '<li>' . esc_html( $message ) . '</li>';
		}
		echo '</ul></div>';
	}

	/**
	 * Human message for a failure code.
	 *
	 * @param string $code   Failure code.
	 * @param string $detail Detail.
	 */
	private function message( string $code, string $detail ): string {
		switch ( $code ) {
			case 'php':
				/* translators: 1: required PHP version, 2: current PHP version. */
				return sprintf( __( 'PHP %1$s or later is required (this server runs %2$s).', 'factova' ), FACTOVA_MIN_PHP, $detail );
			case 'WordPress':
				/* translators: 1: required WordPress version, 2: current WordPress version. */
				return sprintf( __( 'WordPress %1$s or later is required (this site runs %2$s).', 'factova' ), FACTOVA_MIN_WP, $detail );
			case 'woocommerce_missing':
				return __( 'WooCommerce must be installed and active.', 'factova' );
			case 'woocommerce_version':
				/* translators: 1: required WooCommerce version, 2: current WooCommerce version. */
				return sprintf( __( 'WooCommerce %1$s or later is required (this site runs %2$s).', 'factova' ), FACTOVA_MIN_WC, $detail );
			case 'extensions':
				/* translators: %s: comma-separated list of PHP extensions. */
				return sprintf( __( 'These PHP extensions are missing: %s. Ask your hosting provider to enable them.', 'factova' ), $detail );
			case 'schema':
				/* translators: %s: technical detail. */
				return sprintf( __( 'The database tables could not be created with the InnoDB engine, which is needed for transactions (%s). Ask your hosting provider to enable InnoDB and deactivate and activate Factova again.', 'factova' ), $detail );
			default:
				return $code;
		}
	}
}
