<?php
/**
 * Credentials, transport and queue.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Providers;

use Factova\Container;
use Factova\Credentials\CredentialProviderInterface;
use Factova\Credentials\CredentialVault;
use Factova\Credentials\KeyProvider;
use Factova\Credentials\P12Importer;
use Factova\Credentials\StoredCredentialProvider;
use Factova\Fiscal\Xml\EnvelopeBuilder;
use Factova\Fiscal\Xml\ResponseParser;
use Factova\Integrity\PrivateDirectory;
use Factova\Persistence\ChainRepository;
use Factova\Persistence\Connection;
use Factova\Persistence\DispatchStateRepository;
use Factova\Persistence\QueueRepository;
use Factova\Queue\ConsentGate;
use Factova\Queue\Dispatcher;
use Factova\Queue\OptionConsentGate;
use Factova\Responses\Processor;
use Factova\ServiceProviderInterface;
use Factova\Transport\AeatClient;
use Factova\Transport\CurlCertInjector;
use Factova\Transport\WpMtlsHttp;

defined( 'ABSPATH' ) || exit;

/**
 * Wires L3 and the Action Scheduler hooks (ARCHITECTURE § 3.6): `factova_dispatch` per chain
 * (unique, enqueued after each COMMIT and rescheduled at the time flow control or the retry policy
 * says), and `factova_dispatch_all` every 5 minutes as a safety net.
 *
 * @since 0.2.0
 */
final class TransportProvider implements ServiceProviderInterface {

	public const HOOK_CHAIN = 'factova_dispatch';

	/**
	 * Transient: the recurring safety net was checked recently.
	 */
	public const RECURRING_CHECKED = 'factova_dispatch_all_checked';
	public const HOOK_ALL          = 'factova_dispatch_all';
	public const GROUP             = 'factova';

	/**
	 * Sealed ids (the credential provider and the consent gate stay open).
	 *
	 * @var string[]
	 */
	public const SEALED = array(
		CredentialVault::class,
		P12Importer::class,
		ConsentGate::class,
		AeatClient::class,
		Processor::class,
		Dispatcher::class,
	);

	/**
	 * {@inheritDoc}
	 *
	 * @param Container $c Container.
	 */
	public function register( Container $c ): void {
		$c->set( CredentialVault::class, static fn( Container $c ): CredentialVault => new CredentialVault( $c->get( Connection::class ), $c->get( KeyProvider::class ) ) );
		$c->set( P12Importer::class, static fn(): P12Importer => new P12Importer() );
		$c->set( CredentialProviderInterface::class, static fn( Container $c ): CredentialProviderInterface => new StoredCredentialProvider( $c->get( Connection::class ), $c->get( CredentialVault::class ) ) );
		$c->set( ConsentGate::class, static fn(): ConsentGate => new OptionConsentGate() );
		$c->set( AeatClient::class, static fn( Container $c ): AeatClient => new AeatClient( new WpMtlsHttp( new CurlCertInjector( PrivateDirectory::path() ) ), $c->get( ResponseParser::class ) ) );
		$c->set( Processor::class, static fn( Container $c ): Processor => new Processor( $c->get( Connection::class ) ) );
		$c->set(
			Dispatcher::class,
			static fn( Container $c ): Dispatcher => new Dispatcher(
				$c->get( Connection::class ),
				$c->get( CredentialProviderInterface::class ),
				$c->get( AeatClient::class ),
				$c->get( EnvelopeBuilder::class ),
				$c->get( Processor::class ),
				$c->get( ConsentGate::class ),
				null,
				null,
				static function () use ( $c ): ?string {
					if ( null !== \Factova\Credentials\KeyProvider::problem() ) {
						return 'secret_required';
					}
					if ( $c->has( \Factova\Integrity\CloneGuard::class ) && null !== $c->get( \Factova\Integrity\CloneGuard::class )->check() ) {
						return DispatchStateRepository::PAUSE_CLONE;
					}
					return null;
				}
			)
		);
		$c->seal( ...self::SEALED );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Container $c Container.
	 */
	public function boot( Container $c ): void {
		add_action(
			self::HOOK_CHAIN,
			static function ( $chain_id ) use ( $c ): void {
				$outcome = $c->get( Dispatcher::class )->run( (int) $chain_id );
				if ( null !== $outcome->next_run ) {
					self::schedule_chain( (int) $chain_id, $outcome->next_run );
				}
				/**
				 * Fires after a dispatch run, with its alert codes (the email channel listens, L8).
				 *
				 * @since 0.2.0
				 *
				 * @param int                           $chain_id Chain.
				 * @param \Factova\Queue\DispatchOutcome $outcome  Outcome (read-only).
				 */
				do_action( 'factova_dispatch_finished', (int) $chain_id, $outcome );
			}
		);
		add_action(
			self::HOOK_ALL,
			static function () use ( $c ): void {
				if ( ! function_exists( 'as_enqueue_async_action' ) ) {
					return;
				}
				$queue = new QueueRepository( $c->get( Connection::class ) );
				foreach ( $queue->chains_with_due( gmdate( 'Y-m-d H:i:s' ) ) as $chain_id ) {
					as_enqueue_async_action( self::HOOK_CHAIN, array( $chain_id ), self::GROUP, true );
				}
			}
		);
		// 0.2.8 (PRUEBAS-PREPORTAL F-1): WooCommerce fires action_scheduler_init on init:1, before
		// Factova boots (init:5), so a callback added now would never run. Register the safety net
		// now if it already fired, otherwise on the event.
		$recurring = static function () use ( $c ): void {
			self::ensure_recurring( $c );
		};
		if ( did_action( 'action_scheduler_init' ) ) {
			$recurring();
		} else {
			add_action( 'action_scheduler_init', $recurring );
		}
	}

	/**
	 * Schedules the recurring safety net (`factova_dispatch_all`, every 5 minutes) once there is a
	 * chain. Checked at most every 10 minutes per site (a transient), not on every request.
	 *
	 * @since 0.2.8
	 *
	 * @param Container $c Container.
	 */
	public static function ensure_recurring( Container $c ): void {
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}
		if ( get_transient( self::RECURRING_CHECKED ) ) {
			return;
		}
		$has_chains = array() !== ( new ChainRepository( $c->get( Connection::class ) ) )->ids();
		if ( $has_chains && ! as_has_scheduled_action( self::HOOK_ALL, array(), self::GROUP ) ) {
			as_schedule_recurring_action( time() + 300, 300, self::HOOK_ALL, array(), self::GROUP, true );
		}
		// AUDITORIA-0.2.8 B-2: also without chains (a shop that has not invoiced yet), so no request
		// repeats the query; the first chain is picked up within 2 minutes.
		set_transient( self::RECURRING_CHECKED, 1, $has_chains ? 10 * MINUTE_IN_SECONDS : 2 * MINUTE_IN_SECONDS );
	}

	/**
	 * Schedules the next run of a chain (retry after an incident, the wait of the AEAT, a backoff).
	 *
	 * Action Scheduler's own «unique» check counts the action that is running now, so a run that
	 * schedules its own retry was silently dropped (PRUEBAS-PREPORTAL F-1). Here only another
	 * **pending** run of the same chain counts: if there is one, it is kept.
	 *
	 * @since 0.2.8
	 *
	 * @param int $chain_id Chain.
	 * @param int $when     Unix time.
	 */
	public static function schedule_chain( int $chain_id, int $when ): void {
		if ( ! function_exists( 'as_schedule_single_action' ) || ! function_exists( 'as_get_scheduled_actions' ) ) {
			return;
		}
		$when    = max( time() + 1, $when );
		$pending = as_get_scheduled_actions(
			array(
				'hook'     => self::HOOK_CHAIN,
				'args'     => array( $chain_id ),
				'group'    => self::GROUP,
				'status'   => 'pending',
				'per_page' => 5,
			),
			'ids'
		);
		if ( array() !== (array) $pending ) {
			return; // Another run of this chain is already waiting (the 5-minute safety net catches the rest).
		}
		as_schedule_single_action( $when, self::HOOK_CHAIN, array( $chain_id ), self::GROUP );
	}
}
