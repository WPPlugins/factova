<?php
/**
 * Dispatcher.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Queue;

use Factova\Credentials\Credential;
use Factova\Credentials\CredentialProviderInterface;
use Factova\Credentials\CredentialUnavailableException;
use Factova\Fiscal\Environment;
use Factova\Fiscal\Xml\EnvelopeBuilder;
use Factova\Fiscal\Xml\EnvelopeHeader;
use Factova\Persistence\ChainRepository;
use Factova\Persistence\Connection;
use Factova\Persistence\DispatchStateRepository;
use Factova\Persistence\IssuerRepository;
use Factova\Persistence\QueueRepository;
use Factova\Responses\Processor;
use Factova\Transport\AeatClient;
use Factova\Transport\Endpoints;

defined( 'ABSPATH' ) || exit;

/**
 * One run for one chain (ARCHITECTURE § 3.6): pause check → atomic claim of the chain lock → stale
 * in-flight rows back to pending → due records (≤ 1,000, by seq) → flow control → certificate →
 * envelope (with `Incidencia = S` if any record was delayed by an incident) → send → process the
 * response → release. Issuing never waits for this. Sealed.
 *
 * @since 0.2.0
 */
final class Dispatcher {

	/**
	 * Lock duration.
	 */
	public const LOCK_SECONDS = 180;

	/**
	 * Constructor.
	 *
	 * @param Connection                  $db          Connection.
	 * @param CredentialProviderInterface $credentials Certificates.
	 * @param AeatClient                  $client      SOAP client.
	 * @param EnvelopeBuilder             $envelopes   Envelope builder.
	 * @param Processor                   $processor   Response processor.
	 * @param ConsentGate                 $consent     Consent.
	 * @param (callable(): int)|null      $time        Time source (tests).
	 * @param callable|null               $endpoints   Endpoint selector fn( Environment, bool $seal ): Endpoint;
	 *                                                 null = Transport\Endpoints::for(). Only tests pass one
	 *                                                 (local mTLS server); there is no filter.
	 * @param \Closure|null               $guard       Returns a reason not to send (possible copy), or null.
	 */
	public function __construct(
		private Connection $db,
		private CredentialProviderInterface $credentials,
		private AeatClient $client,
		private EnvelopeBuilder $envelopes,
		private Processor $processor,
		private ConsentGate $consent,
		private $time = null,
		private $endpoints = null,
		private ?\Closure $guard = null
	) {
	}

	/**
	 * Runs the dispatcher for a chain.
	 *
	 * @param int $chain_id Chain.
	 */
	public function run( int $chain_id ): DispatchOutcome {
		$now      = $this->now();
		$gmt      = static fn( int $ts ): string => gmdate( 'Y-m-d H:i:s', $ts );
		$state    = new DispatchStateRepository( $this->db );
		$queue    = new QueueRepository( $this->db );
		$row      = $state->get( $chain_id );
		$paused   = (string) ( $row['paused_reason'] ?? '' );
		$retry_at = null === $row['next_allowed_at_gmt'] ? 0 : (int) strtotime( $row['next_allowed_at_gmt'] . ' UTC' );

		if ( ! $this->consent->allows_sending() ) {
			return new DispatchOutcome( DispatchOutcome::PAUSED, null, 0, array(), DispatchStateRepository::PAUSE_CONSENT );
		}
		// U-1: the consent in force must cover the environment of this chain.
		if ( $this->consent instanceof EnvironmentConsentGate ) {
			$own = ( new ChainRepository( $this->db ) )->find( $chain_id );
			$env = null === $own ? null : Environment::tryFrom( (string) $own['environment'] );
			if ( null === $env || ! $this->consent->allows_sending_for( $env ) ) {
				return new DispatchOutcome( DispatchOutcome::PAUSED, null, 0, array(), DispatchStateRepository::PAUSE_CONSENT );
			}
		}
		// AUDITORIA A1: a copy of the shop never sends, even when its first request is WP-Cron.
		$blocked = null === $this->guard ? null : ( $this->guard )();
		if ( is_string( $blocked ) && '' !== $blocked ) {
			return new DispatchOutcome( DispatchOutcome::PAUSED, null, 0, array(), $blocked );
		}
		if ( '' !== $paused ) {
			// Only an envelope error resumes by itself, every 6 hours; clones and certificates need the merchant.
			if ( DispatchStateRepository::PAUSE_ENVELOPE !== $paused || $now < $retry_at ) {
				return new DispatchOutcome( DispatchOutcome::PAUSED, DispatchStateRepository::PAUSE_ENVELOPE === $paused ? $retry_at : null, 0, array(), $paused );
			}
			$state->resume( $chain_id );
		}

		if ( ! $state->claim( $chain_id, $gmt( $now ), $gmt( $now + self::LOCK_SECONDS ) ) ) {
			return new DispatchOutcome( DispatchOutcome::LOCKED, $now + 30 );
		}

		$credential = null;
		try {
			$queue->reset_in_flight( $chain_id );
			$due = $queue->due( $chain_id, $gmt( $now ), FlowControl::MAX_RECORDS );
			if ( ! $due ) {
				$summary = $queue->pending_summary( $chain_id );
				$next    = null === $summary['next'] ? null : (int) strtotime( $summary['next'] . ' UTC' );
				return new DispatchOutcome( DispatchOutcome::NOTHING, $next );
			}
			$fresh = $state->get( $chain_id );
			if ( ! FlowControl::may_send( $now, $fresh['next_allowed_at_gmt'], count( $due ) ) ) {
				return new DispatchOutcome( DispatchOutcome::THROTTLED, (int) strtotime( $fresh['next_allowed_at_gmt'] . ' UTC' ) );
			}

			$chain  = ( new ChainRepository( $this->db ) )->find( $chain_id );
			$issuer = null === $chain ? null : ( new IssuerRepository( $this->db ) )->find( (int) $chain['issuer_id'] );
			if ( null === $chain || null === $issuer ) {
				return new DispatchOutcome( DispatchOutcome::NOTHING, null, 0, array(), 'unknown chain' );
			}

			try {
				$credential = $this->credentials->for_issuer( (int) $issuer['id'] );
			} catch ( CredentialUnavailableException $e ) {
				$credential = null;
			}
			if ( null === $credential || $credential->not_after()->getTimestamp() < $now ) {
				$state->pause( $chain_id, DispatchStateRepository::PAUSE_CERT );
				return new DispatchOutcome( DispatchOutcome::PAUSED, null, 0, array( 'certificate' ), DispatchStateRepository::PAUSE_CERT );
			}

			$incident = (bool) array_filter( $due, static fn( array $r ): bool => '1' === (string) $r['incident'] );
			// 0.2.8: clean name (no « - NIF» or «(R: B…)» of the CN) and the right NIF (Credential::representative_for()).
			$representative = Credential::KIND_REPRESENTATIVE === $credential->kind ? $credential->representative_for( (string) $issuer['nif'] ) : null;
			if ( null !== $representative && ( '' === $representative['name'] || '' === $representative['nif'] ) ) {
				$representative = null;
			}
			$header      = new EnvelopeHeader(
				(string) $issuer['name'],
				(string) $issuer['nif'],
				$incident,
				null === $representative ? null : mb_substr( $representative['name'], 0, 120 ),
				null === $representative ? null : $representative['nif']
			);
			$envelope    = $this->envelopes->build( $header, array_map( static fn( array $r ): string => (string) $r['record_xml'], $due ) );
			$environment = Environment::from( (string) $chain['environment'] );
			$seal        = Credential::KIND_SEAL === $credential->kind;
			$endpoint    = null === $this->endpoints ? Endpoints::for( $environment, $seal ) : ( $this->endpoints )( $environment, $seal );

			$queue->mark_in_flight( array_map( static fn( array $r ): int => (int) $r['record_id'], $due ) );
			$started = $this->now();
			$result  = $this->client->send( $endpoint, $envelope, $credential );

			return $this->processor->process( $chain_id, $endpoint, $due, $envelope, $incident, $result, $started, $this->now() );
		} finally {
			$credential?->wipe();
			$state->release( $chain_id );
		}
	}

	/**
	 * Now.
	 */
	private function now(): int {
		return null === $this->time ? time() : (int) ( $this->time )();
	}
}
