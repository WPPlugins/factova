<?php
/**
 * One change of the integrity key at a time.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Integrity;

use Factova\Persistence\Connection;

defined( 'ABSPATH' ) || exit;

/**
 * 0.2.10 (AUDITORIA-0.2.10 L-2): the migration to FACTOVA_SECRET and the recovery after an unknown key
 * change take the same database lock (`GET_LOCK`, with the table prefix so each site of a network has
 * its own), so two requests never write two bridge events.
 *
 * @since 0.2.10
 */
final class KeyLock {

	public const NAME = 'factova_key_migration';

	/**
	 * Takes the lock.
	 *
	 * @param Connection $db   Connection.
	 * @param int        $wait Seconds to wait for another request.
	 * @throws \InvalidArgumentException `key_busy` when another request holds it.
	 */
	public static function acquire( Connection $db, int $wait ): void {
		if ( '1' !== (string) $db->value( 'SELECT GET_LOCK(%s, %d)', array( $db->prefix() . self::NAME, max( 0, $wait ) ) ) ) {
			throw new \InvalidArgumentException( 'key_busy' );
		}
	}

	/**
	 * Releases the lock.
	 *
	 * @param Connection $db Connection.
	 */
	public static function release( Connection $db ): void {
		$db->value( 'SELECT RELEASE_LOCK(%s)', array( $db->prefix() . self::NAME ) );
	}
}
