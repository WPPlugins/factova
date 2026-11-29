<?php
/**
 * Deactivation: window, events and the warning dialog.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Admin;

use Factova\Credentials\KeyProvider;
use Factova\Integrity\EventLog;
use Factova\Integrity\IntegrityMac;
use Factova\Persistence\WpdbConnection;

defined( 'ABSPATH' ) || exit;

/**
 * ARCHITECTURE § 2.9. Deactivating deletes nothing: it logs `deactivated` and remembers when. On
 * reactivation it logs `reactivated`, closes the window (the Pending screen lists the orders that
 * reached an issuing status meanwhile, to issue them one by one) and queues a full integrity check.
 *
 * On the Plugins screen, a small accessible dialog (native `<dialog>`) explains the consequences
 * before deactivating. No advertising.
 *
 * @since 0.5.0
 */
final class DeactivationWindow {

	public const OPTION = 'factova_deactivation_window';

	/**
	 * Called from the deactivation hook.
	 */
	public static function on_deactivate(): void {
		update_option(
			self::OPTION,
			array(
				'from' => time(),
				'to'   => 0,
			),
			false
		);
		self::event( 'deactivated' );
	}

	/**
	 * Called from the activation hook.
	 */
	public static function on_activate(): void {
		$window = get_option( self::OPTION, array() );
		if ( is_array( $window ) && ! empty( $window['from'] ) && empty( $window['to'] ) ) {
			$window['to'] = time();
			update_option( self::OPTION, $window, false );
			self::event( 'reactivated', array( 'deactivated_at' => gmdate( 'Y-m-d H:i:s', (int) $window['from'] ) ) );
			if ( function_exists( 'as_enqueue_async_action' ) ) {
				as_enqueue_async_action( \Factova\Alerts\Monitor::HOOK, array(), 'factova' );
			}
		}
	}

	/**
	 * Hooks of the dialog.
	 */
	public function register(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Enqueues the dialog on the Plugins screen only.
	 *
	 * @param string $hook Screen hook.
	 */
	public function enqueue( $hook ): void {
		if ( 'plugins.php' !== $hook || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		$asset = FACTOVA_PATH . 'build/deactivation.asset.php';
		$deps  = is_readable( $asset ) ? (array) include $asset : array(
			'dependencies' => array( 'wp-i18n' ),
			'version'      => FACTOVA_VERSION,
		);
		wp_enqueue_script( 'factova-deactivation', FACTOVA_URL . 'build/deactivation.js', (array) $deps['dependencies'], (string) $deps['version'], true );
		wp_set_script_translations( 'factova-deactivation', 'factova' );
		wp_localize_script(
			'factova-deactivation',
			'factovaDeactivation',
			array(
				'basename'  => FACTOVA_BASENAME,
				'exportUrl' => admin_url( 'admin.php?page=factova#/tools' ),
			)
		);
	}

	/**
	 * Logs an event (never blocks the (de)activation).
	 *
	 * @param string               $type    Type.
	 * @param array<string, mixed> $payload Payload.
	 */
	private static function event( string $type, array $payload = array() ): void {
		try {
			global $wpdb;
			( new EventLog( new WpdbConnection( $wpdb ), new IntegrityMac( KeyProvider::from_wordpress() ) ) )->append( $type, array_merge( array( 'version' => FACTOVA_VERSION ), $payload ), get_current_user_id() ? get_current_user_id() : null );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}
}
