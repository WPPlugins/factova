<?php
/**
 * Database error.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Persistence;

defined( 'ABSPATH' ) || exit;

/**
 * Carries the MySQL error number so callers can retry deadlocks and lock timeouts.
 *
 * @since 0.2.0
 */
final class DbException extends \RuntimeException {

	public const DEADLOCK          = 1213;
	public const LOCK_WAIT_TIMEOUT = 1205;
	public const DUPLICATE_KEY     = 1062;

	/**
	 * Whether the transaction can simply be retried (deadlock, lock wait timeout, Galera
	 * certification conflict, which MariaDB reports as 1213) (ARCHITECTURE § 2.5).
	 */
	public function is_retryable(): bool {
		return in_array( $this->getCode(), array( self::DEADLOCK, self::LOCK_WAIT_TIMEOUT ), true );
	}

	/**
	 * Whether a unique index was violated.
	 */
	public function is_duplicate(): bool {
		return self::DUPLICATE_KEY === $this->getCode();
	}
}
