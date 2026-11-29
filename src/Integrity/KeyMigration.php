<?php
/**
 * Planned migration from the key of the salts to FACTOVA_SECRET.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Integrity;

use Factova\Credentials\CredentialVault;
use Factova\Credentials\KeyProvider;
use Factova\Persistence\ChainRepository;
use Factova\Persistence\Connection;

defined( 'ABSPATH' ) || exit;

/**
 * 0.2.10 (DECISIONES 26-11-2026, point 4; INVESTIGACION-FACTOVA-SECRET § 3). When FACTOVA_SECRET
 * appears and the WordPress salts did not change, the old key is still available: the stored key id is
 * the one of the salts. That is not an unknown key change (AUDITORIA B1) but a planned migration:
 *
 * 1. Every chain is verified **with the old key**, internal MACs included, and so is the event log
 *    (whose newest events may already carry the new key: once the new key appears, it must go on to the
 *    end). That is stronger than the recovery of `RekeyService`, which only checks the AEAT chain.
 * 2. Every certificate encrypted with the salts is **encrypted again** with the new key, in its own
 *    row, **before** anything else changes (AUDITORIA-0.2.10 M-1). Until the key is accepted nothing
 *    reads the certificates (issuing is paused), and a write error stops the run here, with nothing
 *    accepted and nothing deleted: the next attempt repeats it. Only a row that no key reads is deleted,
 *    after the key is accepted.
 * 3. The high-water marks are sealed again with the new key.
 * 4. A bridge event `key_changed` (`reason: secret_added`), MAC'd with the new key, opens the new MAC
 *    epoch, exactly as `RekeyService` does: same type, same payload keys, same verifier. Then the key
 *    is accepted.
 * 5. `factova_key_migrated` lets an extension encrypt its own secrets again, and `factova_key_accepted`
 *    issues the orders held with `key_changed`.
 *
 * Retry after a cut (M-2): a high-water mark already sealed with the new key by an earlier attempt is
 * accepted (it is valid and not ahead of its chain), so the retry is still a migration and never falls
 * back to the recovery that cannot use the old key.
 *
 * Accepted risk (L-3): the chain locks are not taken. A request that started before FACTOVA_SECRET
 * appeared (so it still uses the salts) and commits a record between the verification and the bridge
 * event would leave that record in the old epoch; the daily verification would then report it. The
 * window is the duration of one issuing and, with invoices, the migration needs a manual confirmation
 * while issuing is already paused. Taking the chain locks here would mean a transaction around the
 * event log, which writes its own transactions, so it is left documented instead.
 *
 * Without any fiscal data (no record, no invoice, no chain with records and no high-water mark), it runs
 * on its own on the first request with the new key (`maybe_auto()`): there is nothing fiscal to protect,
 * and whoever can write wp-config.php already controls the key. With fiscal data, issuing stays paused
 * (policy B1) until an administrator confirms it in Tools with the WordPress password. If the old key
 * does not verify everything, nothing changes and the caller falls back to `RekeyService`.
 *
 * One run at a time (`GET_LOCK`), so two requests never write two bridge events. Sealed.
 *
 * @since 0.2.10
 */
final class KeyMigration {

	/**
	 * Name of the database lock (KeyLock::NAME, shared with RekeyService).
	 */
	public const LOCK = KeyLock::NAME;

	/**
	 * Result of the last run.
	 *
	 * @var array{first_seq: array<int, int>, certificates: int, certificate_lost: bool}|null
	 */
	private ?array $result = null;

	/**
	 * Constructor.
	 *
	 * @param Connection       $db       Connection.
	 * @param KeyProvider      $current  Current key (FACTOVA_SECRET).
	 * @param KeyProvider|null $previous Key of the salts behind FACTOVA_SECRET (null: not available).
	 * @param KeyGuard         $keys     Key guard with the current key.
	 * @param HighWaterMark    $mark     High-water mark with the current key.
	 * @param EventLog         $log      Event log with the current key.
	 * @param string           $dir      Private directory of the high-water marks.
	 * @param int              $wait     Seconds to wait for the lock held by another request.
	 */
	public function __construct(
		private Connection $db,
		private KeyProvider $current,
		private ?KeyProvider $previous,
		private KeyGuard $keys,
		private HighWaterMark $mark,
		private EventLog $log,
		private string $dir,
		private int $wait = 10
	) {
	}

	/**
	 * The key the data were sealed with, when this is a migration to FACTOVA_SECRET; null otherwise
	 * (no change, or the old key is gone: the salts changed too, or another FACTOVA_SECRET).
	 */
	public function source(): ?KeyProvider {
		if ( null === $this->previous || $this->previous->ref() === $this->current->ref() || ! $this->keys->changed() ) {
			return null;
		}
		return KeyGuard::sealed_with( new IntegrityMac( $this->previous ) ) ? $this->previous : null;
	}

	/**
	 * Whether the pending key change is a migration to FACTOVA_SECRET.
	 */
	public function available(): bool {
		return null !== $this->source();
	}

	/**
	 * Whether anything fiscal exists: a record, an invoice, a chain with records or a high-water mark.
	 * Any of them means the change needs the confirmation of an administrator (policy B1).
	 */
	public function has_fiscal_data(): bool {
		$p = $this->db->prefix();
		if ( null !== $this->db->value( "SELECT id FROM {$p}factova_records LIMIT 1" ) ) {
			return true;
		}
		if ( null !== $this->db->value( "SELECT id FROM {$p}factova_invoices LIMIT 1" ) ) {
			return true;
		}
		if ( null !== $this->db->value( "SELECT id FROM {$p}factova_chains WHERE last_seq > 0 LIMIT 1" ) ) {
			return true;
		}
		return array() !== (array) glob( rtrim( $this->dir, '/' ) . '/chainmark-*.json' );
	}

	/**
	 * Runs the migration on its own when there is nothing fiscal yet (cases c and d of the
	 * investigation: FACTOVA_SECRET added before the first invoice). Never throws.
	 *
	 * @return bool Whether it ran.
	 */
	public function maybe_auto(): bool {
		try {
			if ( ! $this->available() || $this->has_fiscal_data() ) {
				return false;
			}
			$this->migrate( null, true );
			return true;
		} catch ( \Throwable $e ) {
			unset( $e ); // Issuing stays paused and Tools explains it.
			return false;
		}
	}

	/**
	 * Runs the migration.
	 *
	 * @param int|null $user_id   User who confirmed it (already re-authenticated), or null when automatic.
	 * @param bool     $automatic Automatic run: refused if fiscal data appeared meanwhile.
	 * @return array{first_seq: array<int, int>, certificates: int, certificate_lost: bool}
	 * @throws \InvalidArgumentException With a code: key_not_changed, no_previous_key, key_busy,
	 *                                   fiscal_data, old_key_failed or mark_ahead. Only `old_key_failed`
	 *                                   lets the caller fall back to RekeyService. A write error of the
	 *                                   database (DbException) propagates: nothing was accepted; retry later.
	 */
	public function migrate( ?int $user_id, bool $automatic = false ): array {
		KeyLock::acquire( $this->db, $this->wait );
		try {
			KeyGuard::stored( true ); // Another request may have finished it while this one waited.
			if ( ! $this->keys->changed() ) {
				throw new \InvalidArgumentException( 'key_not_changed' );
			}
			$old = $this->source();
			if ( null === $old ) {
				throw new \InvalidArgumentException( 'no_previous_key' );
			}
			if ( $automatic && $this->has_fiscal_data() ) {
				throw new \InvalidArgumentException( 'fiscal_data' );
			}
			$this->result = $this->run( $old, $user_id, $automatic );
			return $this->result;
		} finally {
			KeyLock::release( $this->db );
		}
	}

	/**
	 * Result of the last run in this request, or null.
	 *
	 * @return array{first_seq: array<int, int>, certificates: int, certificate_lost: bool}|null
	 */
	public function result(): ?array {
		return $this->result;
	}

	/**
	 * The steps, under the lock.
	 *
	 * @param KeyProvider $old       Old key.
	 * @param int|null    $user_id   User.
	 * @param bool        $automatic Automatic run.
	 * @return array{first_seq: array<int, int>, certificates: int, certificate_lost: bool}
	 * @throws \InvalidArgumentException When the old key does not verify everything.
	 */
	private function run( KeyProvider $old, ?int $user_id, bool $automatic ): array {
		$old_mac  = new IntegrityMac( $old );
		$verifier = new ChainVerifier( $this->db, $old_mac, new KeyGuard( $this->db, $old_mac ) );
		$old_mark = new HighWaterMark( $this->dir, $old_mac );
		$chains   = new ChainRepository( $this->db );
		$first    = array();
		$heads    = array();

		// 1. Everything verifies with the old key, MACs included.
		foreach ( $chains->ids() as $id ) {
			$result = $verifier->verify( $id );
			if ( ! $result->ok() ) {
				$this->refused( $user_id, $id, $result->codes() );
				throw new \InvalidArgumentException( 'old_key_failed' );
			}
			$head = (array) $chains->find( $id );
			$mark = $old_mark->read( $id );
			if ( null !== $mark && ! $mark['valid'] ) {
				// M-2: an earlier attempt that was cut after sealing the marks again left them on the new key.
				$mark = $this->mark->read( $id );
			}
			if ( null !== $mark && ( ! $mark['valid'] || $mark['seq'] > (int) $head['last_seq'] ) ) {
				$this->refused( $user_id, $id, array( $mark['valid'] ? 'mark_ahead' : 'mark_mac' ) );
				throw new \InvalidArgumentException( $mark['valid'] ? 'mark_ahead' : 'old_key_failed' );
			}
			$heads[ $id ] = $head;
			$first[ $id ] = (int) $head['last_seq'] + 1;
		}
		if ( ! $this->events_ok( $old_mac, new IntegrityMac( $this->current ), new KeyGuard( $this->db, $old_mac ) ) ) {
			$this->refused( $user_id, 0, array( 'event_mac' ) );
			throw new \InvalidArgumentException( 'old_key_failed' );
		}

		// 2. The certificates, readable with the new key before anything is accepted (M-1).
		$new_vault    = new CredentialVault( $this->db, $this->current );
		$certificates = $new_vault->adopt_all( array( new CredentialVault( $this->db, $old ) ) );

		// 3. The marks, sealed with the new key.
		foreach ( $heads as $id => $head ) {
			$this->mark->reseal( $id, (int) $head['last_seq'], (string) $head['last_hash'] );
		}

		// 4. The bridge event (same format as RekeyService) and the new key.
		$this->log->append(
			'key_changed',
			array(
				'old_key_id'   => KeyGuard::stored(),
				'new_key_id'   => $this->keys->key_id(),
				'first_seq'    => $first,
				'reason'       => 'secret_added',
				'automatic'    => $automatic,
				'certificates' => $certificates['kept'],
			),
			$user_id
		);
		$this->keys->accept();
		CloneGuard::flush_key(); // X-1, Y-1: a copy flag still needs its confirmation in Tools.

		// Only what no key can read (altered data) is deleted: it has to be uploaded again.
		$repository = new \Factova\Persistence\CredentialRepository( $this->db );
		foreach ( $certificates['unreadable'] as $id ) {
			$repository->delete( $id );
		}
		$kept = $certificates['kept'];
		$lost = array() !== $certificates['unreadable'];

		if ( function_exists( 'do_action' ) ) {
			/**
			 * Fires after the data were migrated to a new key with the old one still available (FACTOVA_SECRET
			 * added while the salts did not change). An extension that encrypts its own secrets with the
			 * KeyProvider of Factova decrypts them with the old key and encrypts them with the new one.
			 *
			 * @since 0.2.10
			 *
			 * @param KeyProvider $old Old key (the salts).
			 * @param KeyProvider $new New key (FACTOVA_SECRET).
			 */
			do_action( 'factova_key_migrated', $old, $this->current );
			do_action( 'factova_key_accepted', 'migration' ); // Documented in RekeyService::rekey().
		}

		return array(
			'first_seq'        => $first,
			'certificates'     => $kept,
			'certificate_lost' => $lost,
		);
	}

	/**
	 * The event log verifies: links always; MACs with the old key from its epoch on and, once an event
	 * carries the new key (written after FACTOVA_SECRET appeared), with the new key to the end.
	 *
	 * @param IntegrityMac $old      Old key.
	 * @param IntegrityMac $next     New key.
	 * @param KeyGuard     $old_keys Epochs seen with the old key.
	 */
	private function events_ok( IntegrityMac $old, IntegrityMac $next, KeyGuard $old_keys ): bool {
		$p        = $this->db->prefix();
		$epoch    = $old_keys->epoch();
		$mac_from = null === $epoch ? 0 : $epoch['event_id'];
		$prev     = '';
		$after    = 0;
		$on_new   = false;
		do {
			$rows = $this->db->rows( "SELECT * FROM {$p}factova_events WHERE id > %d ORDER BY id ASC LIMIT %d", array( $after, ChainVerifier::BATCH ) );
			foreach ( $rows as $row ) {
				$after = (int) $row['id'];
				if ( (string) ( $row['prev_mac'] ?? '' ) !== $prev ) {
					return false;
				}
				$prev = (string) $row['mac'];
				if ( $after < $mac_from ) {
					continue;
				}
				$actor = null === $row['actor_user_id'] ? null : (int) $row['actor_user_id'];
				$args  = array( (string) ( $row['prev_mac'] ?? '' ), (string) $row['type'], $actor, (string) $row['payload'], (string) $row['created_at_gmt'] );
				if ( ! $on_new && hash_equals( $old->event( ...$args ), $prev ) ) {
					continue;
				}
				if ( ! hash_equals( $next->event( ...$args ), $prev ) ) {
					return false;
				}
				$on_new = true;
			}
			$full = ChainVerifier::BATCH === count( $rows );
		} while ( $full );
		return true;
	}

	/**
	 * Logs a refused migration (the caller falls back to the recovery of RekeyService).
	 *
	 * @param int|null $user_id User.
	 * @param int      $chain   Chain (0: event log).
	 * @param string[] $codes   Problems.
	 */
	private function refused( ?int $user_id, int $chain, array $codes ): void {
		try {
			$this->log->append(
				'key_migration_refused',
				array(
					'chain'  => $chain,
					'issues' => array_slice( $codes, 0, 10 ),
				),
				$user_id
			);
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}
}
