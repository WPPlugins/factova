<?php
/**
 * Sending queue (mutable: only sending state).
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Persistence;

defined( 'ABSPATH' ) || exit;

/**
 * `factova_queue`: one row per record with its sending state (ARCHITECTURE § 2.1, § 3.6). The fiscal
 * data never changes here; only status, attempts, timing and flags.
 *
 * @since 0.2.0
 */
final class QueueRepository {

	public const PENDING              = 'pending';
	public const IN_FLIGHT            = 'in_flight';
	public const ACCEPTED             = 'accepted';
	public const ACCEPTED_WITH_ERRORS = 'accepted_with_errors';
	public const REJECTED             = 'rejected';
	public const SUPERSEDED           = 'superseded';

	/**
	 * Constructor.
	 *
	 * @param Connection $db Connection.
	 */
	public function __construct( private Connection $db ) {
	}

	/**
	 * Adds a new record as pending (inside the issuing transaction).
	 *
	 * @param int    $record_id Record.
	 * @param int    $chain_id  Chain.
	 * @param string $now_gmt   Now (UTC).
	 */
	public function enqueue( int $record_id, int $chain_id, string $now_gmt ): void {
		Rows::insert(
			$this->db,
			$this->db->prefix() . 'factova_queue',
			array(
				'record_id'           => $record_id,
				'chain_id'            => $chain_id,
				'status'              => self::PENDING,
				'attempts'            => 0,
				'next_attempt_at_gmt' => $now_gmt,
			)
		);
	}

	/**
	 * Records in flight are stale when we hold the chain's dispatch lock: back to pending.
	 *
	 * @param int $chain_id Chain.
	 */
	public function reset_in_flight( int $chain_id ): int {
		$p = $this->db->prefix();
		return $this->db->execute( "UPDATE {$p}factova_queue SET status = %s WHERE chain_id = %d AND status = %s", array( self::PENDING, $chain_id, self::IN_FLIGHT ) );
	}

	/**
	 * Pending records due now, in chain order, with their XML.
	 *
	 * @param int    $chain_id Chain.
	 * @param string $now_gmt  Now (UTC).
	 * @param int    $limit    Max.
	 * @return list<array<string, string|null>>
	 */
	public function due( int $chain_id, string $now_gmt, int $limit ): array {
		$p = $this->db->prefix();
		return $this->db->rows(
			"SELECT q.record_id, q.attempts, q.incident, q.last_submission_id, r.seq, r.kind, r.record_xml, r.invoice_id FROM {$p}factova_queue q INNER JOIN {$p}factova_records r ON r.id = q.record_id WHERE q.chain_id = %d AND q.status = %s AND q.next_attempt_at_gmt <= %s ORDER BY r.seq ASC LIMIT %d",
			array( $chain_id, self::PENDING, $now_gmt, $limit )
		);
	}

	/**
	 * Number of pending records (due or not) and the oldest pending creation time.
	 *
	 * @param int $chain_id Chain.
	 * @return array{count: int, oldest: string|null, next: string|null}
	 */
	public function pending_summary( int $chain_id ): array {
		$p   = $this->db->prefix();
		$row = $this->db->row(
			"SELECT COUNT(*) AS c, MIN(r.created_at_gmt) AS oldest, MIN(q.next_attempt_at_gmt) AS next FROM {$p}factova_queue q INNER JOIN {$p}factova_records r ON r.id = q.record_id WHERE q.chain_id = %d AND q.status IN (%s, %s)",
			array( $chain_id, self::PENDING, self::IN_FLIGHT )
		);
		return array(
			'count'  => (int) ( $row['c'] ?? 0 ),
			'oldest' => $row['oldest'] ?? null,
			'next'   => $row['next'] ?? null,
		);
	}

	/**
	 * Marks records as in flight.
	 *
	 * @param int[] $record_ids Records.
	 */
	public function mark_in_flight( array $record_ids ): void {
		$this->set_many( $record_ids, "status = '" . self::IN_FLIGHT . "'" );
	}

	/**
	 * Final state of a record after a response.
	 *
	 * @param int    $record_id     Record.
	 * @param string $status        Status.
	 * @param bool   $needs_action  Whether the merchant must act.
	 * @param int    $submission_id Submission.
	 */
	public function resolve( int $record_id, string $status, bool $needs_action, int $submission_id ): void {
		$p = $this->db->prefix();
		$this->db->execute(
			"UPDATE {$p}factova_queue SET status = %s, needs_action = %d, last_submission_id = %d, attempts = attempts + 1 WHERE record_id = %d",
			array( $status, $needs_action ? 1 : 0, $submission_id, $record_id )
		);
	}

	/**
	 * Back to pending for a retry, flagged as incident.
	 *
	 * @param int[]    $record_ids    Records.
	 * @param string   $next_gmt      Next attempt (UTC).
	 * @param bool     $incident      Whether the delay is a technical incident (Incidencia = S on resend).
	 * @param int|null $submission_id Submission.
	 */
	public function retry( array $record_ids, string $next_gmt, bool $incident, ?int $submission_id ): void {
		$p = $this->db->prefix();
		foreach ( array_map( 'intval', $record_ids ) as $id ) {
			$this->db->execute(
				"UPDATE {$p}factova_queue SET status = %s, attempts = attempts + 1, next_attempt_at_gmt = %s, incident = GREATEST(incident, %d), last_submission_id = COALESCE(%d, last_submission_id) WHERE record_id = %d",
				array( self::PENDING, $next_gmt, $incident ? 1 : 0, $submission_id, $id )
			);
		}
	}

	/**
	 * A later record replaces this one (subsanación).
	 *
	 * @param int $record_id Record.
	 */
	public function supersede( int $record_id ): void {
		$p = $this->db->prefix();
		$this->db->execute( "UPDATE {$p}factova_queue SET status = %s, needs_action = 0 WHERE record_id = %d", array( self::SUPERSEDED, $record_id ) );
	}

	/**
	 * Records whose latest answer is a rejection still to be corrected (0.2.8, N-1): rejected and
	 * not superseded by a later record (a subsanación supersedes it).
	 *
	 * @since 0.2.8
	 */
	public function rejected_open(): int {
		$p = $this->db->prefix();
		return (int) $this->db->value( "SELECT COUNT(*) FROM {$p}factova_queue WHERE status = %s", array( self::REJECTED ) );
	}

	/**
	 * «Reviewed, no changes needed» on a record the AEAT accepted with a warning (0.2.8): it stops
	 * asking for action. Only an open `accepted_with_errors` row changes; the status stays.
	 *
	 * @since 0.2.8
	 *
	 * @param int $record_id Record.
	 * @return bool Whether it was open.
	 */
	public function acknowledge( int $record_id ): bool {
		$p = $this->db->prefix();
		return $this->db->execute(
			"UPDATE {$p}factova_queue SET needs_action = 0 WHERE record_id = %d AND status = %s AND needs_action = 1",
			array( $record_id, self::ACCEPTED_WITH_ERRORS )
		) > 0;
	}

	/**
	 * Queue row of a record.
	 *
	 * @param int $record_id Record.
	 * @return array<string, string|null>|null
	 */
	public function find( int $record_id ): ?array {
		$p = $this->db->prefix();
		return $this->db->row( "SELECT * FROM {$p}factova_queue WHERE record_id = %d", array( $record_id ) );
	}

	/**
	 * Chains with due records.
	 *
	 * @param string $now_gmt Now.
	 * @return int[]
	 */
	public function chains_with_due( string $now_gmt ): array {
		$p = $this->db->prefix();
		return array_map( static fn( array $r ): int => (int) $r['chain_id'], $this->db->rows( "SELECT DISTINCT chain_id FROM {$p}factova_queue WHERE status = %s AND next_attempt_at_gmt <= %s", array( self::PENDING, $now_gmt ) ) );
	}

	/**
	 * Sets a fixed assignment on many rows.
	 *
	 * @param int[]  $record_ids Records.
	 * @param string $assignment Constant SQL assignment.
	 */
	private function set_many( array $record_ids, string $assignment ): void {
		if ( ! $record_ids ) {
			return;
		}
		$p   = $this->db->prefix();
		$ids = implode( ',', array_map( 'intval', $record_ids ) );
		$this->db->execute( "UPDATE {$p}factova_queue SET {$assignment} WHERE record_id IN ({$ids})" );
	}
}
