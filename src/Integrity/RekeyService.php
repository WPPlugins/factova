<?php
/**
 * Recovery after a change of the integrity key.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Integrity;

use Factova\Credentials\CredentialVault;
use Factova\Persistence\ChainRepository;
use Factova\Persistence\Connection;
use Factova\Persistence\CredentialRepository;

defined( 'ABSPATH' ) || exit;

/**
 * AUDITORIA B1. "The key changed" is a different path from "the data were altered":
 *
 * 1. The administrator re-authenticates with the WordPress password (checked by the caller).
 * 2. Every chain is verified with the AEAT fingerprint chain only (SHA-256, sequence, stored XML,
 *    head), which does not depend on any key. Any problem there keeps the block: it is not a key
 *    change.
 * 3. The high-water marks are sealed again with the new key, only if no mark is ahead of its chain.
 * 4. A bridge event `key_changed`, MAC'd with the new key, opens a new MAC epoch: from it on, records
 *    and events are checked with the new key; nothing inalterable is touched.
 * 5. No certificate that an available key can read is deleted (0.2.10, AUDITORIA-0.2.10 M-2): one
 *    readable with the current key is kept; one that the salts behind FACTOVA_SECRET still read is
 *    encrypted again with the current key, before the key is accepted (M-1). Only a certificate that
 *    no available key reads is deleted and has to be uploaded again; the invoices are not affected.
 * 6. The orders held with `key_changed` are issued again (`factova_key_accepted`, 0.2.10).
 *
 * The whole run holds `KeyLock`, the lock of the migration (L-2).
 *
 * When FACTOVA_SECRET was added and the salts did not change, `KeyMigration` runs instead: it keeps
 * every certificate and verifies the old MACs too. This class is the fallback when the old key is gone.
 *
 * @since 0.6.0
 */
final class RekeyService {

	/**
	 * Certificates deleted by the last run (they could not be decrypted with the current key).
	 *
	 * @var int
	 */
	private int $deleted = 0;

	/**
	 * Certificates kept by the last run (readable with the current key).
	 *
	 * @var int
	 */
	private int $kept = 0;

	/**
	 * Constructor.
	 *
	 * @param Connection           $db       Connection.
	 * @param ChainVerifier        $verifier Verifier.
	 * @param HighWaterMark        $mark     High-water mark.
	 * @param EventLog             $log      Event log.
	 * @param KeyGuard             $keys     Key guard.
	 * @param CredentialVault      $vault    Vault with the current key (0.2.10: tells readable certificates apart).
	 * @param CredentialVault|null $previous Vault with the salts behind FACTOVA_SECRET, when they are usable.
	 * @param int                  $wait     Seconds to wait for the lock held by another request.
	 */
	public function __construct(
		private Connection $db,
		private ChainVerifier $verifier,
		private HighWaterMark $mark,
		private EventLog $log,
		private KeyGuard $keys,
		private CredentialVault $vault,
		private ?CredentialVault $previous = null,
		private int $wait = 10
	) {
	}

	/**
	 * Whether the last run deleted a certificate, so it has to be uploaded again (0.2.10).
	 *
	 * @since 0.2.10
	 */
	public function certificate_lost(): bool {
		return $this->deleted > 0;
	}

	/**
	 * Certificates kept by the last run (0.2.10).
	 *
	 * @since 0.2.10
	 */
	public function certificates_kept(): int {
		return $this->kept;
	}

	/**
	 * Runs the recovery.
	 *
	 * @param int $user_id User (already re-authenticated).
	 * @return array<int, int> Chain => first seq under the new key.
	 * @throws \InvalidArgumentException With a code when it cannot proceed.
	 */
	public function rekey( int $user_id ): array {
		KeyLock::acquire( $this->db, $this->wait );
		try {
			KeyGuard::stored( true ); // Another request may have accepted a key while this one waited.
			return $this->run( $user_id );
		} finally {
			KeyLock::release( $this->db );
		}
	}

	/**
	 * The steps, under the lock.
	 *
	 * @param int $user_id User.
	 * @return array<int, int> Chain => first seq under the new key.
	 * @throws \InvalidArgumentException With a code when it cannot proceed.
	 */
	private function run( int $user_id ): array {
		$this->deleted = 0;
		$this->kept    = 0;
		if ( ! $this->keys->changed() ) {
			throw new \InvalidArgumentException( 'key_not_changed' );
		}
		$chains = new ChainRepository( $this->db );
		$first  = array();
		$heads  = array();
		foreach ( $chains->ids() as $id ) {
			$result = $this->verifier->verify( $id, true );
			if ( ! $result->ok() ) {
				$this->log->append(
					'key_change_refused',
					array(
						'chain'  => $id,
						'issues' => array_slice( $result->codes(), 0, 10 ),
					),
					$user_id
				);
				throw new \InvalidArgumentException( 'aeat_chain_failed' );
			}
			$head = (array) $chains->find( $id );
			$mark = $this->mark->read( $id );
			if ( null !== $mark && $mark['seq'] > (int) $head['last_seq'] ) {
				throw new \InvalidArgumentException( 'mark_ahead' );
			}
			$heads[ $id ] = $head;
			$first[ $id ] = (int) $head['last_seq'] + 1;
		}
		// M-1, M-2: the certificates first, while nothing is accepted. A write error stops here.
		$others       = null === $this->previous ? array() : array( $this->previous );
		$certificates = $this->vault->adopt_all( $others );
		$this->kept   = $certificates['kept'];
		$unreadable   = $certificates['unreadable'];
		foreach ( $heads as $id => $head ) {
			$this->mark->reseal( $id, (int) $head['last_seq'], (string) $head['last_hash'] );
		}
		$this->log->append(
			'key_changed',
			array(
				'old_key_id'           => KeyGuard::stored(),
				'new_key_id'           => $this->keys->key_id(),
				'first_seq'            => $first,
				'certificates_deleted' => count( $unreadable ),
			),
			$user_id
		);
		$this->keys->accept();
		// X-1, Y-1: a copy stays a copy after a new key; its flag is pending until an administrator
		// confirms it in Tools (CloneGuard::confirm_copy()), so nothing is freed silently.
		CloneGuard::flush_key();
		$credentials = new CredentialRepository( $this->db );
		foreach ( $unreadable as $id ) {
			$credentials->delete( $id );
		}
		$this->deleted = count( $unreadable );
		if ( function_exists( 'do_action' ) ) {
			/**
			 * Fires after a new integrity key was accepted (recovery in Tools or migration to
			 * FACTOVA_SECRET). Factova issues again the orders held with `key_changed`.
			 *
			 * @since 0.2.10
			 *
			 * @param string $mode `rekey` (the old key is gone) or `migration`.
			 */
			do_action( 'factova_key_accepted', 'rekey' );
		}
		return $first;
	}
}
