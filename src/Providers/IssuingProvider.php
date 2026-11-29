<?php
/**
 * Persistence, integrity and issuing services.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Providers;

use Factova\Container;
use Factova\Credentials\KeyProvider;
use Factova\Fiscal\RecordFactory;
use Factova\Integrity\ChainVerifier;
use Factova\Integrity\EventLog;
use Factova\Integrity\HighWaterMark;
use Factova\Integrity\IntegrityMac;
use Factova\Integrity\PrivateDirectory;
use Factova\Issuing\CorrectionService;
use Factova\Issuing\DraftFactory;
use Factova\Issuing\Issuer;
use Factova\Issuing\IssuingService;
use Factova\Issuing\SoftwareIdentityFactory;
use Factova\Issuing\SystemClock;
use Factova\Legal\ProducerSoftwareIdentity;
use Factova\Persistence\Connection;
use Factova\Persistence\Installer;
use Factova\Persistence\WpdbConnection;
use Factova\ServiceProviderInterface;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the L2 services. Everything that generates, chains, verifies or stores records is sealed.
 *
 * @since 0.2.0
 */
final class IssuingProvider implements ServiceProviderInterface {

	/**
	 * Sealed ids.
	 *
	 * @var string[]
	 */
	public const SEALED = array(
		Connection::class,
		KeyProvider::class,
		IntegrityMac::class,
		HighWaterMark::class,
		EventLog::class,
		ChainVerifier::class,
		\Factova\Integrity\KeyGuard::class,
		Issuer::class,
		CorrectionService::class,
		DraftFactory::class,
		IssuingService::class,
	);

	/**
	 * {@inheritDoc}
	 *
	 * @param Container $c Container.
	 */
	public function register( Container $c ): void {
		$c->set(
			Connection::class,
			static function (): Connection {
				global $wpdb;
				return new WpdbConnection( $wpdb );
			}
		);
		$c->set( KeyProvider::class, static fn(): KeyProvider => KeyProvider::from_wordpress() );
		$c->set( IntegrityMac::class, static fn( Container $c ): IntegrityMac => new IntegrityMac( $c->get( KeyProvider::class ) ) );
		$c->set( HighWaterMark::class, static fn( Container $c ): HighWaterMark => new HighWaterMark( PrivateDirectory::path(), $c->get( IntegrityMac::class ) ) );
		$c->set( EventLog::class, static fn( Container $c ): EventLog => new EventLog( $c->get( Connection::class ), $c->get( IntegrityMac::class ) ) );
		$c->set( \Factova\Integrity\KeyGuard::class, static fn( Container $c ): \Factova\Integrity\KeyGuard => new \Factova\Integrity\KeyGuard( $c->get( Connection::class ), $c->get( IntegrityMac::class ) ) );
		$c->set( ChainVerifier::class, static fn( Container $c ): ChainVerifier => new ChainVerifier( $c->get( Connection::class ), $c->get( IntegrityMac::class ), $c->get( \Factova\Integrity\KeyGuard::class ) ) );
		// Open: an extension registers its own identity with its own declaration (P0).
		$c->set( SoftwareIdentityFactory::class, static fn(): SoftwareIdentityFactory => ProducerSoftwareIdentity::from_resources() );
		$c->set(
			Issuer::class,
			static fn( Container $c ): Issuer => new Issuer(
				$c->get( Connection::class ),
				$c->get( RecordFactory::class ),
				$c->get( IntegrityMac::class ),
				$c->get( HighWaterMark::class ),
				new SystemClock(),
				$c->get( SoftwareIdentityFactory::class ),
				static fn( int $issuer_id ): string => Installer::installation_number_for( $issuer_id )
			)
		);
		$c->set( CorrectionService::class, static fn( Container $c ): CorrectionService => new CorrectionService( $c->get( Connection::class ), $c->get( Issuer::class ) ) );
		$c->set( DraftFactory::class, static fn( Container $c ): DraftFactory => new DraftFactory( $c->get( Connection::class ) ) );
		$c->set(
			IssuingService::class,
			static fn( Container $c ): IssuingService => new IssuingService(
				$c->get( Issuer::class ),
				$c->get( CorrectionService::class ),
				$c->get( DraftFactory::class ),
				static function () use ( $c ): ?string {
					if ( null !== \Factova\Credentials\KeyProvider::problem() ) {
						return \Factova\Orders\HoldReason::SECRET_REQUIRED;
					}
					// A copy that never opens the admin (payment webhooks) is caught here too.
					if ( $c->has( \Factova\Integrity\CloneGuard::class ) ) {
						$c->get( \Factova\Integrity\CloneGuard::class )->check();
					}
					return \Factova\Alerts\Monitor::block_reason( $c->get( \Factova\Integrity\KeyGuard::class ) );
				},
				// V-2: a test invoice is refused once the installation went to production.
				static fn( \Factova\Fiscal\Environment $environment ): bool => \Factova\Fiscal\Environment::TEST !== $environment || ! \Factova\Setup\ProductionLock::forced()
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
	}
}
