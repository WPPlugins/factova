<?php
/**
 * Safe mode: no usable key (AUDITORIA R1).
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Providers;

use Factova\Admin\Capabilities;
use Factova\Container;
use Factova\Core\Settings;
use Factova\Orders\HoldReason;
use Factova\ServiceProviderInterface;
use Factova\Setup\SetupService;

defined( 'ABSPATH' ) || exit;

/**
 * When `KeyProvider::problem()` reports a missing or unusable key (no FACTOVA_SECRET and missing,
 * short or sample WordPress salts), none of the services that need the key are registered: no
 * issuing, no sending, no event log, no certificate. Only this provider runs:
 *
 * - a notice on Plugins, the order screens and WooCommerce > Invoices with the line to add to
 *   wp-config.php;
 * - the Invoices page explaining it;
 * - orders that reach an issuing status are held with `secret_required` (order meta only, nothing
 *   fiscal), so the reconciliation and the Pending list see them once the key exists.
 *
 * The shop keeps working: Factova never takes the site down.
 *
 * @since 0.6.0
 */
final class SafeModeProvider implements ServiceProviderInterface {

	/**
	 * {@inheritDoc}
	 *
	 * @param Container $container Container.
	 */
	public function register( Container $container ): void {
		// Only the database connection: the PDF downloads of invoices already sent keep working (B-5).
		$container->set(
			\Factova\Persistence\Connection::class,
			static function (): \Factova\Persistence\Connection {
				global $wpdb;
				return new \Factova\Persistence\WpdbConnection( $wpdb );
			}
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Container $container Container.
	 */
	public function boot( Container $container ): void {
		add_action( 'woocommerce_order_status_changed', array( $this, 'hold' ), 10, 4 );
		add_action( 'woocommerce_order_refunded', array( $this, 'hold_refund' ), 10, 2 );
		add_action( 'admin_notices', array( $this, 'notice' ) );
		add_action( 'admin_menu', array( $this, 'menu' ), 60 );
	}

	/**
	 * Holds an order that reached an issuing status.
	 *
	 * @param mixed $order_id Order id.
	 * @param mixed $from     Old status.
	 * @param mixed $to       New status.
	 * @param mixed $order    Order.
	 */
	public function hold( $order_id, $from, $to, $order = null ): void {
		try {
			if ( ! in_array( (string) $to, (array) Settings::get( 'issue_statuses' ), true ) ) {
				return;
			}
			$order = $order instanceof \WC_Order ? $order : wc_get_order( (int) $order_id );
			if ( ! $order instanceof \WC_Order ) {
				return;
			}
			$order->update_meta_data( HoldReason::META, ( new HoldReason( HoldReason::SECRET_REQUIRED ) )->to_array() );
			$order->save();
		} catch ( \Throwable $e ) {
			unset( $e ); // Never break the payment.
		}
	}

	/**
	 * Holds a refund made in safe mode (AUDITORIA M-9): its corrective invoice is issued from Pending
	 * once the key exists.
	 *
	 * @param mixed $order_id  Order id.
	 * @param mixed $refund_id Refund id.
	 */
	public function hold_refund( $order_id, $refund_id ): void {
		try {
			$refund = wc_get_order( (int) $refund_id );
			if ( $refund instanceof \WC_Order_Refund ) {
				$refund->update_meta_data( HoldReason::META, ( new HoldReason( HoldReason::SECRET_REQUIRED ) )->to_array() );
				$refund->save();
			}
		} catch ( \Throwable $e ) {
			unset( $e ); // Never break the refund; the reconciliation sweep finds it later.
		}
	}

	/**
	 * Critical notice (guideline 11, 0.2.10): without a usable key nothing is issued. On the order
	 * screens, one sentence and a link to WooCommerce > Invoices; there, the whole explanation with the
	 * line to add. Never on other screens.
	 */
	public function notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		$id = (string) $screen->id;
		if ( in_array( $id, \Factova\Admin\AdminPage::ORDER_SCREENS, true ) ) {
			printf(
				'<div class="notice notice-error"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
				esc_html__( 'Factova cannot issue invoices: this site has no usable encryption key. Paid orders wait without an invoice.', 'factova' ),
				esc_url( admin_url( 'admin.php?page=factova' ) ),
				esc_html__( 'See what to do', 'factova' )
			);
			return;
		}
		if ( 'woocommerce_page_factova' !== $id ) {
			return;
		}
		// AUDITORIA B-4: a malformed FACTOVA_SECRET has its own message.
		$message = 'secret_format' === \Factova\Credentials\KeyProvider::problem()
			? __( 'Factova cannot issue invoices: FACTOVA_SECRET in wp-config.php is not valid (it must be 32 random bytes encoded in base64). Replace it with the line below only if no invoice was issued with it; otherwise restore the original value. Orders are kept pending until then.', 'factova' )
			: __( 'Factova cannot issue invoices: the security keys of wp-config.php are missing or are the sample ones. Add this line to wp-config.php, above "That\'s all, stop editing!", and keep a copy. Orders are kept pending until then.', 'factova' );
		printf(
			'<div class="notice notice-error"><p>%1$s</p><pre>%2$s</pre></div>',
			esc_html( $message ),
			esc_html( SetupService::secret_line() )
		);
	}

	/**
	 * WooCommerce > Invoices, explanation only.
	 */
	public function menu(): void {
		add_submenu_page(
			'woocommerce',
			__( 'Invoices', 'factova' ),
			__( 'Invoices', 'factova' ),
			Capabilities::VIEW_INVOICES,
			'factova',
			static function (): void {
				echo '<div class="wrap"><h1>' . esc_html__( 'Invoices', 'factova' ) . '</h1><p>' . esc_html__( 'Factova is waiting for FACTOVA_SECRET in wp-config.php (see the notice above). Nothing has been issued or sent since then; the orders are listed as pending.', 'factova' ) . '</p></div>';
			}
		);
	}
}
