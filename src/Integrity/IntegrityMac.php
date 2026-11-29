<?php
/**
 * Internal integrity chain.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Integrity;

use Factova\Credentials\KeyProvider;

defined( 'ABSPATH' ) || exit;

/**
 * HMAC-SHA256 chain over what the AEAT hash does not cover (lines, recipient, stored XML, events),
 * with a key derived from a secret outside the database (ARCHITECTURE § 2.6, art. 8.2.a RRSIF).
 *
 * @since 0.2.0
 */
final class IntegrityMac {

	/**
	 * Key.
	 *
	 * @var string
	 */
	private string $key;

	/**
	 * Constructor.
	 *
	 * @param KeyProvider $keys Keys.
	 */
	public function __construct( KeyProvider $keys ) {
		$this->key = $keys->key( KeyProvider::PURPOSE_INTEGRITY );
	}

	/**
	 * MAC of a billing record.
	 *
	 * @param string $previous_mac  MAC of the previous record of the chain ('' for the first).
	 * @param string $snapshot_hash Snapshot hash of the invoice.
	 * @param string $hash_input    Exact hash input.
	 * @param string $record_xml    Stored XML fragment.
	 */
	public function record( string $previous_mac, string $snapshot_hash, string $hash_input, string $record_xml ): string {
		return hash_hmac( 'sha256', implode( "\n", array( 'record', $previous_mac, $snapshot_hash, $hash_input, hash( 'sha256', $record_xml ) ) ), $this->key );
	}

	/**
	 * MAC of an event.
	 *
	 * @param string   $previous_mac MAC of the previous event ('' for the first).
	 * @param string   $type         Type.
	 * @param int|null $actor        User id.
	 * @param string   $payload      JSON payload.
	 * @param string   $created_at   Creation time (UTC).
	 */
	public function event( string $previous_mac, string $type, ?int $actor, string $payload, string $created_at ): string {
		return hash_hmac( 'sha256', implode( "\n", array( 'event', $previous_mac, $type, (string) $actor, $payload, $created_at ) ), $this->key );
	}

	/**
	 * Unguessable token for a private file name (PDF storage).
	 *
	 * @param string $data Data.
	 */
	public function token( string $data ): string {
		return hash_hmac( 'sha256', "file\n" . $data, $this->key );
	}

	/**
	 * MAC of a high-water mark.
	 *
	 * @param string $data Canonical data.
	 */
	public function mark( string $data ): string {
		return hash_hmac( 'sha256', "mark\n" . $data, $this->key );
	}
}
