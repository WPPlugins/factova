<?php
/**
 * Dispatch state per chain (mutable).
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Persistence;

defined( 'ABSPATH' ) || exit;

/**
 * `factova_dispatch_state`: flow control, exclusive sending lock and pause reasons (ARCHITECTURE § 3.6).
 *
 * @since 0.2.0
 */
final class DispatchStateRepository {

	public const PAUSE_CLONE    = 'clone';
	public const PAUSE_CERT     = 'cert';
	public const PAUSE_ENVELOPE = 'envelope_error';
	public const PAUSE_CONSENT  = 'consent';

	/**
	 * Constructor.
	 *
	 * @param Connection $db Connection.
	 */
	public function __construct( private Connection $db ) {
	}

	/**
	 * State row of a chain (created on first use).
	 *
	 * @param int $chain_id Chain.
	 * @return array<string, string|null>
	 */
	public function get( int $chain_id ): array {
		$p = $this->db->prefix();
		Rows::insert( $this->db, $p . 'factova_dispatch_state', array( 'chain_id' => $chain_id ), true );
		return (array) $this->db->row( "SELECT * FROM {$p}factova_dispatch_state WHERE chain_id = %d", array( $chain_id ) );
	}

	/**
	 * Atomic claim of the sending lock (step 2 of § 3.6).
	 *
	 * @param int    $chain_id  Chain.
	 * @param string $now_gmt   Now.
	 * @param string $until_gmt Lock expiry.
	 * @return bool Whether this process got the lock.
	 */
	public function claim( int $chain_id, string $now_gmt, string $until_gmt ): bool {
		$this->get( $chain_id );
		$p = $this->db->prefix();
		return 1 === $this->db->execute(
			"UPDATE {$p}factova_dispatch_state SET locked_until_gmt = %s WHERE chain_id = %d AND (locked_until_gmt IS NULL OR locked_until_gmt < %s)",
			array( $until_gmt, $chain_id, $now_gmt )
		);
	}

	/**
	 * Releases the lock.
	 *
	 * @param int $chain_id Chain.
	 */
	public function release( int $chain_id ): void {
		$p = $this->db->prefix();
		$this->db->execute( "UPDATE {$p}factova_dispatch_state SET locked_until_gmt = NULL WHERE chain_id = %d", array( $chain_id ) );
	}

	/**
	 * Applies the wait time returned by the AEAT (TiempoEsperaEnvio).
	 *
	 * @param int         $chain_id      Chain.
	 * @param int         $wait_seconds  Seconds.
	 * @param string      $next_gmt      Next allowed sending.
	 * @param string|null $success_gmt   Time of a successful exchange, or null.
	 */
	public function after_exchange( int $chain_id, int $wait_seconds, string $next_gmt, ?string $success_gmt ): void {
		$p = $this->db->prefix();
		$this->db->execute(
			"UPDATE {$p}factova_dispatch_state SET wait_seconds = %d, next_allowed_at_gmt = %s, last_success_at_gmt = COALESCE(%s, last_success_at_gmt) WHERE chain_id = %d",
			array( $wait_seconds, $next_gmt, $success_gmt, $chain_id )
		);
	}

	/**
	 * Pauses the sending of a chain (issuing goes on, except for clones and withdrawn consent).
	 *
	 * @param int         $chain_id  Chain.
	 * @param string      $reason    One of the PAUSE_* constants.
	 * @param string|null $retry_gmt When to try again automatically, if ever.
	 */
	public function pause( int $chain_id, string $reason, ?string $retry_gmt = null ): void {
		$this->get( $chain_id );
		$p = $this->db->prefix();
		$this->db->execute(
			"UPDATE {$p}factova_dispatch_state SET paused_reason = %s, next_allowed_at_gmt = COALESCE(%s, next_allowed_at_gmt) WHERE chain_id = %d",
			array( $reason, $retry_gmt, $chain_id )
		);
	}

	/**
	 * Resumes a paused chain.
	 *
	 * @param int $chain_id Chain.
	 */
	public function resume( int $chain_id ): void {
		$p = $this->db->prefix();
		$this->db->execute( "UPDATE {$p}factova_dispatch_state SET paused_reason = NULL WHERE chain_id = %d", array( $chain_id ) );
	}
}
