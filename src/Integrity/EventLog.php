<?php
/**
 * Operational audit log with its own MAC chain.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Integrity;

use Factova\Persistence\Connection;
use Factova\Persistence\DbException;
use Factova\Persistence\Rows;

defined( 'ABSPATH' ) || exit;

/**
 * `factova_events`: insert-only, each row chained to the previous one with a MAC (ARCHITECTURE
 * § 2.1 and § 2.6). Not the NO VERI*FACTU event register. Writers are serialised by locking the
 * last row; deadlocks are retried.
 *
 * @since 0.2.0
 */
final class EventLog {

	/**
	 * Constructor.
	 *
	 * @param Connection   $db  Connection.
	 * @param IntegrityMac $mac MAC.
	 */
	public function __construct( private Connection $db, private IntegrityMac $mac ) {
	}

	/**
	 * Appends an event in its own transaction. Never call it inside the issuing transaction.
	 *
	 * @param string               $type    Type, e.g. `installation_renewed`.
	 * @param array<string, mixed> $payload Data (no secrets).
	 * @param int|null             $actor   User id.
	 * @return int Event id.
	 * @throws DbException When it cannot be written after retries.
	 */
	public function append( string $type, array $payload, ?int $actor = null ): int {
		$p    = $this->db->prefix();
		$json = (string) json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Also used without WordPress.

		for ( $attempt = 1; ; $attempt++ ) {
			try {
				$this->db->begin();
				$last    = $this->db->row( "SELECT id, mac FROM {$p}factova_events ORDER BY id DESC LIMIT 1 FOR UPDATE" );
				$prev    = null === $last ? '' : (string) $last['mac'];
				$created = gmdate( 'Y-m-d H:i:s' );
				$id      = Rows::insert(
					$this->db,
					$p . 'factova_events',
					array(
						'type'           => $type,
						'actor_user_id'  => $actor,
						'payload'        => $json,
						'created_at_gmt' => $created,
						'prev_mac'       => '' === $prev ? null : $prev,
						'mac'            => $this->mac->event( $prev, $type, $actor, $json, $created ),
					)
				);
				$this->db->commit();
				return $id;
			} catch ( DbException $e ) {
				$this->db->rollback();
				if ( ! $e->is_retryable() || $attempt >= 5 ) {
					throw $e;
				}
				usleep( random_int( 20000, 120000 ) );
			}
		}
	}
}
