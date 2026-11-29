<?php
/**
 * Once in production, always in production.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Setup;

use Factova\Integrity\CloneGuard;
use Factova\Persistence\Connection;
use Factova\Persistence\WpdbConnection;

defined( 'ABSPATH' ) || exit;

/**
 * AUDITORIA-FINAL U-1, V-2: the state is enforced, not only the change. An installation went to
 * production when the persistent mark `factova_production_since` exists or, as a backstop, when any
 * production chain or invoice exists (they are never deleted). From then on the effective
 * environment is production, whatever `factova_settings` says (edited or deleted by hand), unless
 * the installation was resolved as a legitimate copy of the shop (CloneGuard: production disabled
 * for ever on it, new installation number and chain).
 *
 * @since 0.2.6
 */
final class ProductionLock {

	public const OPTION = 'factova_production_since';

	/**
	 * Cached answer for this request (AUDITORIA-FINAL W-3: also the «no», so an installation that
	 * never went to production does not query its tables on every setting). Dropped by mark(), by
	 * flush() and when the first production record is created (record_created()).
	 *
	 * @var bool|null
	 */
	private static ?bool $started = null;

	/**
	 * Cached answer of own_production_chain() for this request.
	 *
	 * @var bool|null
	 */
	private static ?bool $own = null;

	/**
	 * Whether this installation already went to production.
	 *
	 * @param Connection|null $db Connection (default: the WordPress one).
	 */
	public static function started( ?Connection $db = null ): bool {
		if ( null !== self::$started ) {
			return self::$started;
		}
		if ( false !== get_option( self::OPTION, false ) ) {
			self::$started = true;
			return true;
		}
		if ( null === $db ) {
			if ( ! isset( $GLOBALS['wpdb'] ) || ! $GLOBALS['wpdb'] instanceof \wpdb ) {
				return false;
			}
			$db = new WpdbConnection( $GLOBALS['wpdb'] );
		}
		$p = $db->prefix();
		try {
			self::$started = null !== $db->value( "SELECT id FROM {$p}factova_chains WHERE environment = %s LIMIT 1", array( 'production' ) )
				|| null !== $db->value( "SELECT id FROM {$p}factova_invoices WHERE environment = %s LIMIT 1", array( 'production' ) );
		} catch ( \Throwable $e ) {
			unset( $e ); // Tables not installed yet: not in production (not cached).
			self::$started = null;
			return false;
		}
		return self::$started;
	}

	/**
	 * Whether production is enforced: it started and this is not a copy resolved as such.
	 */
	public static function forced(): bool {
		if ( ! self::started() ) {
			return false;
		}
		// X-1: CloneGuard honours the copy flag only when it is signed or when no production chain
		// uses the current installation number (a copy always has a new one).
		return ! CloneGuard::production_disabled();
	}

	/**
	 * Whether a production chain uses the current installation number (cached for the request).
	 */
	public static function own_production_chain(): bool {
		if ( null !== self::$own ) {
			return self::$own;
		}
		$number = \Factova\Persistence\Installer::installation_number();
		if ( '' === $number || ! isset( $GLOBALS['wpdb'] ) || ! $GLOBALS['wpdb'] instanceof \wpdb ) {
			return false;
		}
		$db = new WpdbConnection( $GLOBALS['wpdb'] );
		$p  = $db->prefix();
		try {
			self::$own = null !== $db->value( "SELECT id FROM {$p}factova_chains WHERE environment = %s AND installation_number = %s LIMIT 1", array( 'production', $number ) );
		} catch ( \Throwable $e ) {
			unset( $e );
			return false;
		}
		return self::$own;
	}

	/**
	 * Records the first switch to production (never overwritten).
	 *
	 * @param int $user_id User who confirmed it.
	 */
	public static function mark( int $user_id ): void {
		self::flush();
		if ( false === get_option( self::OPTION, false ) ) {
			add_option(
				self::OPTION,
				array(
					'at'   => gmdate( 'Y-m-d H:i:s' ),
					'user' => $user_id,
				),
				'',
				false
			);
		}
	}

	/**
	 * Forgets the cached answer (tests, and after a copy is resolved).
	 */
	public static function flush(): void {
		self::$started = null;
		self::$own     = null;
		CloneGuard::flush_key();
	}

	/**
	 * On `factova_record_created`: the first record of a production chain changes the answer.
	 *
	 * @param mixed $record RecordView.
	 */
	public static function record_created( $record ): void {
		if ( ( true !== self::$started || true !== self::$own ) && $record instanceof \Factova\Issuing\RecordView ) {
			self::flush();
		}
	}
}
