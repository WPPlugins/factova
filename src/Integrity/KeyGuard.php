<?php
/**
 * Detection of a change of the integrity key and its MAC epochs.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Integrity;

use Factova\Persistence\Connection;

defined( 'ABSPATH' ) || exit;

/**
 * AUDITORIA B1. The integrity key comes from FACTOVA_SECRET or, failing that, from the WordPress
 * salts. If it changes, every internal MAC made with the old key stops verifying: that is a key
 * change, not tampering, and it must be told apart explicitly:
 *
 * - `factova_key_id` stores HMAC(key, "factova-key-id") the first time; a different value now means
 *   the key changed. Issuing stops with `key_changed` (not "restored backup" nor "integrity").
 * - The recovery (`RekeyService`) writes a **bridge event** `key_changed`, MAC'd with the new key,
 *   with the first record of each chain under the new key. The verifier checks MACs from that epoch
 *   on and, before it, only the AEAT fingerprint chain (SHA-256), which does not depend on any key.
 *   The epoch is read from the bridge event itself, never from an option that could be edited.
 *
 * @since 0.6.0
 */
final class KeyGuard {

	public const OPTION = 'factova_key_id';

	/**
	 * Epoch cache for this request.
	 *
	 * @var array{event_id: int, records: array<int, int>}|false|null
	 */
	private array|false|null $epoch = null;

	/**
	 * Constructor.
	 *
	 * @param Connection   $db  Connection.
	 * @param IntegrityMac $mac Integrity MAC (current key).
	 */
	public function __construct( private Connection $db, private IntegrityMac $mac ) {
	}

	/**
	 * Identifier of the current key (not secret).
	 */
	public function key_id(): string {
		return self::id_of( $this->mac );
	}

	/**
	 * Identifier of any key (0.2.10: also the key of the salts behind FACTOVA_SECRET).
	 *
	 * @since 0.2.10
	 *
	 * @param IntegrityMac $mac MAC with that key.
	 */
	public static function id_of( IntegrityMac $mac ): string {
		return substr( $mac->token( 'factova-key-id' ), 0, 32 );
	}

	/**
	 * Stored identifier ('' before the first use).
	 *
	 * @since 0.2.10
	 *
	 * @param bool $fresh Read it again from the database (another request may have accepted a key).
	 */
	public static function stored( bool $fresh = false ): string {
		if ( $fresh && function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( self::OPTION, 'options' );
		}
		return (string) get_option( self::OPTION, '' );
	}

	/**
	 * Whether the data were sealed with the key of this MAC (0.2.10: FACTOVA_SECRET added while the
	 * salts did not change, so the old key is still available).
	 *
	 * @since 0.2.10
	 *
	 * @param IntegrityMac $mac MAC with a candidate key.
	 */
	public static function sealed_with( IntegrityMac $mac ): bool {
		$stored = self::stored();
		return '' !== $stored && hash_equals( $stored, self::id_of( $mac ) );
	}

	/**
	 * Stores the identifier the first time.
	 */
	public function ensure(): void {
		if ( '' === (string) get_option( self::OPTION, '' ) ) {
			add_option( self::OPTION, $this->key_id(), '', false );
		}
	}

	/**
	 * Whether the key differs from the one the data were sealed with.
	 */
	public function changed(): bool {
		$stored = self::stored();
		return '' !== $stored && ! hash_equals( $stored, $this->key_id() );
	}

	/**
	 * Accepts the current key (after the recovery).
	 */
	public function accept(): void {
		update_option( self::OPTION, $this->key_id(), false );
		$this->epoch = null;
	}

	/**
	 * The current MAC epoch: the last bridge event whose MAC verifies with the current key and whose
	 * payload names the current key. Null when the key never changed.
	 *
	 * @return array{event_id: int, records: array<int, int>}|null
	 */
	public function epoch(): ?array {
		if ( null !== $this->epoch ) {
			return false === $this->epoch ? null : $this->epoch;
		}
		$this->epoch = false;
		$p           = $this->db->prefix();
		foreach ( $this->db->rows( "SELECT * FROM {$p}factova_events WHERE type = %s ORDER BY id DESC LIMIT 20", array( 'key_changed' ) ) as $row ) {
			$actor    = null === $row['actor_user_id'] ? null : (int) $row['actor_user_id'];
			$expected = $this->mac->event( (string) ( $row['prev_mac'] ?? '' ), 'key_changed', $actor, (string) $row['payload'], (string) $row['created_at_gmt'] );
			$payload  = json_decode( (string) $row['payload'], true );
			if ( hash_equals( $expected, (string) $row['mac'] ) && is_array( $payload ) && ( $payload['new_key_id'] ?? '' ) === $this->key_id() ) {
				$records = array();
				foreach ( (array) ( $payload['first_seq'] ?? array() ) as $chain => $seq ) {
					$records[ (int) $chain ] = (int) $seq;
				}
				$this->epoch = array(
					'event_id' => (int) $row['id'],
					'records'  => $records,
				);
				break;
			}
		}
		return false === $this->epoch ? null : $this->epoch;
	}
}
