<?php
/**
 * Daily checks.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Alerts;

use Factova\Credentials\CredentialProviderInterface;
use Factova\Integrity\ChainVerifier;
use Factova\Integrity\CloneGuard;
use Factova\Integrity\EventLog;
use Factova\Integrity\KeyGuard;
use Factova\Integrity\RestoreGuard;
use Factova\Persistence\ChainRepository;
use Factova\Persistence\Connection;
use Factova\Persistence\Installer;
use Factova\Persistence\IssuerRepository;
use Factova\Persistence\QueueRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Once a day (Action Scheduler, group `factova`) and on demand from Tools: full verification of the
 * chains of this installation (ARCHITECTURE § 2.6), clone check (§ 2.8), restored backup (§ 2.7),
 * certificate expiry at 30/15/7/1 days and records waiting for more than 24 hours (§ 7.3).
 *
 * A failed verification blocks issuing (guard of the IssuingService) until an administrator runs it
 * again and it passes. Nothing is ever "repaired".
 *
 * @since 0.5.0
 */
final class Monitor {

	public const HOOK             = 'factova_daily';
	public const INTEGRITY_OPTION = 'factova_integrity';

	/**
	 * Constructor.
	 *
	 * @param Connection                  $db          Connection.
	 * @param ChainVerifier               $verifier    Verifier.
	 * @param CloneGuard                  $clones      Clone guard.
	 * @param RestoreGuard                $restores    Restore guard.
	 * @param CredentialProviderInterface $credentials Credentials.
	 * @param EventLog                    $log         Event log.
	 * @param KeyGuard|null               $keys        Key guard.
	 */
	public function __construct(
		private Connection $db,
		private ChainVerifier $verifier,
		private CloneGuard $clones,
		private RestoreGuard $restores,
		private CredentialProviderInterface $credentials,
		private EventLog $log,
		private ?KeyGuard $keys = null
	) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action(
			self::HOOK,
			function (): void {
				$this->run();
			}
		);
		add_action(
			'action_scheduler_init',
			static function (): void {
				if ( function_exists( 'as_has_scheduled_action' ) && function_exists( 'as_schedule_recurring_action' ) && ! as_has_scheduled_action( self::HOOK, array(), 'factova' ) ) {
					as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::HOOK, array(), 'factova', true );
				}
			}
		);
	}

	/**
	 * Every check.
	 *
	 * @return array<string, mixed> Summary.
	 */
	public function run(): array {
		$summary = array(
			'chains'  => $this->verify(),
			'clone'   => $this->clones->check(),
			'restore' => $this->restores->behind(),
		);
		if ( $summary['restore'] ) {
			do_action( 'factova_alert', 'possible_restore', array( 'chains' => count( $summary['restore'] ) ) );
		}
		$this->certificate();
		$this->queue();
		// 0.2.8: the «accepted with errors» alert follows the invoices still open.
		AlertService::sync_with_errors();
		// AUDITORIA R3: consent for an older version of the texts.
		$environment = \Factova\Fiscal\Environment::tryFrom( (string) \Factova\Core\Settings::get( 'environment' ) );
		if ( null !== $environment && 'outdated' === \Factova\Setup\Consent::state( $environment ) ) {
			do_action( 'factova_alert', 'consent_outdated', array() );
		}
		// AUDITORIA L5: temporary certificate files left by a process that died.
		foreach ( (array) glob( \Factova\Integrity\PrivateDirectory::path() . '/*.pem' ) as $pem ) {
			if ( is_file( (string) $pem ) && filemtime( (string) $pem ) < time() - 300 ) {
				wp_delete_file( (string) $pem );
			}
		}
		// AUDITORIA B3: paid orders without invoice nor hold.
		do_action( 'factova_reconcile' ); // Orders\Reconciler::HOOK.
		return $summary;
	}

	/**
	 * Full verification of the chains of this installation.
	 *
	 * @return list<array{chain_id: int, checked: int, ok: bool, issues: list<string>}>
	 */
	public function verify(): array {
		if ( null !== $this->keys && $this->keys->changed() ) {
			// AUDITORIA B1: a key change is not tampering; it has its own recovery in Tools.
			update_option(
				self::INTEGRITY_OPTION,
				array(
					'checked_at_gmt' => gmdate( 'Y-m-d H:i:s' ),
					'failed'         => array(),
					'key_changed'    => true,
				),
				false
			);
			do_action( 'factova_alert', 'key_changed', array() );
			return array();
		}
		$out    = array();
		$failed = array();
		$chains = new ChainRepository( $this->db );
		foreach ( $chains->ids() as $id ) {
			$head = $chains->find( $id );
			if ( null === $head ) {
				continue;
			}
			$result = $this->verifier->verify( $id );
			$out[]  = array(
				'chain_id'    => $id,
				'environment' => (string) $head['environment'],
				'current'     => Installer::installation_number_for( (int) $head['issuer_id'] ) === (string) $head['installation_number'], // 0.2.8: per obligado (decision C), not only the primary one.
				'checked'     => $result->checked,
				'ok'          => $result->ok(),
				'issues'      => array_slice( $result->codes(), 0, 20 ),
			);
			if ( ! $result->ok() ) {
				$failed[] = $id;
			}
		}
		$events = $this->verifier->verify_events();
		if ( ! $events->ok() ) {
			$failed[] = 0;
		}
		$state = array(
			'checked_at_gmt' => gmdate( 'Y-m-d H:i:s' ),
			'failed'         => $failed,
			'events_ok'      => $events->ok(),
		);
		update_option( self::INTEGRITY_OPTION, $state, false );
		if ( $failed ) {
			$this->log->append( 'integrity_failed', array( 'chains' => $failed ) );
			do_action( 'factova_alert', 'chain_integrity', array( 'chains' => implode( ',', $failed ) ) );
		} else {
			AlertService::resolve( 'chain_integrity' );
		}
		return $out;
	}

	/**
	 * Reason to block issuing, or null (used by the IssuingService guard).
	 *
	 * @param KeyGuard|null $keys Key guard.
	 */
	public static function block_reason( ?KeyGuard $keys = null ): ?string {
		$problem = \Factova\Credentials\KeyProvider::problem();
		if ( null !== $problem ) {
			return \Factova\Orders\HoldReason::SECRET_REQUIRED;
		}
		if ( null !== $keys && $keys->changed() ) {
			return \Factova\Orders\HoldReason::KEY_CHANGED;
		}
		if ( null !== CloneGuard::flag() ) {
			return \Factova\Orders\HoldReason::CLONE;
		}
		// Y-1: a copy flag without a valid signature: nothing is issued until it is confirmed in Tools.
		if ( CloneGuard::copy_pending() ) {
			return \Factova\Orders\HoldReason::COPY_UNCONFIRMED;
		}
		$state = get_option( self::INTEGRITY_OPTION, array() );
		if ( is_array( $state ) && ! empty( $state['failed'] ) ) {
			return \Factova\Orders\HoldReason::CHAIN_INTEGRITY;
		}
		return null;
	}

	/**
	 * Last verification.
	 *
	 * @return array<string, mixed>
	 */
	public static function last_verification(): array {
		$state = get_option( self::INTEGRITY_OPTION, array() );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * Certificate expiry at 30, 15, 7 and 1 days (and after).
	 */
	private function certificate(): void {
		// Every obligado with its own certificate (DECISIONES «P0-P2»: several NIF).
		foreach ( ( new IssuerRepository( $this->db ) )->active() as $issuer ) {
			try {
				$credential = $this->credentials->for_issuer( (int) $issuer['id'] );
			} catch ( \Throwable $e ) {
				do_action(
					'factova_alert',
					'certificate',
					array(
						'detail' => 'unreadable',
						'nif'    => (string) $issuer['nif'],
					)
				);
				continue;
			}
			if ( null === $credential ) {
				continue;
			}
			$days = (int) floor( ( $credential->not_after()->getTimestamp() - time() ) / DAY_IN_SECONDS );
			$credential->wipe();
			if ( in_array( $days, array( 30, 15, 7, 1 ), true ) || $days < 1 ) {
				do_action(
					'factova_alert',
					'certificate_expiry',
					array(
						'days_left' => $days,
						'nif'       => (string) $issuer['nif'],
					)
				);
			}
		}
	}

	/**
	 * Records waiting for more than 24 hours, only in chains of the current environment (V-3: test
	 * records left after going to production are never sent and do not count).
	 */
	private function queue(): void {
		$p   = $this->db->prefix();
		$old = (int) $this->db->value(
			"SELECT COUNT(*) FROM {$p}factova_queue q INNER JOIN {$p}factova_records r ON r.id = q.record_id INNER JOIN {$p}factova_chains c ON c.id = q.chain_id WHERE q.status IN (%s, %s) AND r.created_at_gmt < %s AND c.environment = %s",
			array( QueueRepository::PENDING, QueueRepository::IN_FLIGHT, gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ), (string) \Factova\Core\Settings::get( 'environment' ) )
		);
		if ( $old > 0 ) {
			do_action( 'factova_alert', 'queue_stuck', array( 'records' => $old ) );
		}
	}
}
