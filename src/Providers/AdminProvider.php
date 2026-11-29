<?php
/**
 * Admin, setup, alerts, tools, CLI and legal services.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Providers;

use Factova\Admin\AdminPage;
use Factova\Admin\DeactivationWindow;
use Factova\Admin\PendingService;
use Factova\Alerts\AlertService;
use Factova\Alerts\Monitor;
use Factova\Cli\Command;
use Factova\Container;
use Factova\Credentials\CredentialProviderInterface;
use Factova\Credentials\CredentialVault;
use Factova\Credentials\P12Importer;
use Factova\Integrity\ChainVerifier;
use Factova\Integrity\CloneGuard;
use Factova\Integrity\EventLog;
use Factova\Integrity\HighWaterMark;
use Factova\Integrity\IntegrityMac;
use Factova\Integrity\PrivateDirectory;
use Factova\Integrity\RestoreGuard;
use Factova\Legal\Declaration;
use Factova\Legal\Privacy;
use Factova\Orders\RefundMapper;
use Factova\Orders\Triggers;
use Factova\Pdf\Storage;
use Factova\Persistence\ChainRepository;
use Factova\Persistence\Connection;
use Factova\Rest\AdminController;
use Factova\ServiceProviderInterface;
use Factova\Setup\Consent;
use Factova\Setup\SetupService;
use Factova\Tools\Doctor;
use Factova\Tools\Exporter;
use Factova\Tools\InvoiceQuery;
use Factova\Transport\ConnectionTest;
use Factova\Transport\CurlCertInjector;
use Factova\Transport\WpMtlsHttp;

defined( 'ABSPATH' ) || exit;

/**
 * Milestones L8-L9. The guards, the setup and the consent are sealed: an extension cannot replace
 * them to skip the consent or the clone check.
 *
 * @since 0.5.0
 */
final class AdminProvider implements ServiceProviderInterface {

	public const SEALED = array(
		CloneGuard::class,
		RestoreGuard::class,
		Consent::class,
		SetupService::class,
		Monitor::class,
		Exporter::class,
		Declaration::class,
		\Factova\Integrity\RekeyService::class,
		\Factova\Integrity\KeyMigration::class,
	);

	/**
	 * {@inheritDoc}
	 *
	 * @param Container $c Container.
	 */
	public function register( Container $c ): void {
		$c->set( CloneGuard::class, static fn( Container $c ): CloneGuard => new CloneGuard( $c->get( Connection::class ), $c->get( EventLog::class ) ) );
		$c->set( RestoreGuard::class, static fn( Container $c ): RestoreGuard => new RestoreGuard( $c->get( Connection::class ), $c->get( HighWaterMark::class ), $c->get( EventLog::class ) ) );
		$c->set( Consent::class, static fn( Container $c ): Consent => new Consent( $c->get( Connection::class ), $c->get( EventLog::class ) ) );
		$c->set( ConnectionTest::class, static fn(): ConnectionTest => new ConnectionTest( new WpMtlsHttp( new CurlCertInjector( PrivateDirectory::path() ) ) ) );
		$c->set(
			SetupService::class,
			static fn( Container $c ): SetupService => new SetupService(
				$c->get( Connection::class ),
				$c->get( EventLog::class ),
				$c->get( CredentialVault::class ),
				$c->get( P12Importer::class ),
				$c->get( CredentialProviderInterface::class ),
				$c->get( ConnectionTest::class ),
				$c->get( Consent::class )
			)
		);
		$c->set(
			Monitor::class,
			static fn( Container $c ): Monitor => new Monitor(
				$c->get( Connection::class ),
				$c->get( ChainVerifier::class ),
				$c->get( CloneGuard::class ),
				$c->get( RestoreGuard::class ),
				$c->get( CredentialProviderInterface::class ),
				$c->get( EventLog::class ),
				$c->get( \Factova\Integrity\KeyGuard::class )
			)
		);
		$c->set(
			\Factova\Integrity\RekeyService::class,
			static fn( Container $c ): \Factova\Integrity\RekeyService => new \Factova\Integrity\RekeyService(
				$c->get( Connection::class ),
				$c->get( ChainVerifier::class ),
				$c->get( HighWaterMark::class ),
				$c->get( EventLog::class ),
				$c->get( \Factova\Integrity\KeyGuard::class ),
				$c->get( CredentialVault::class ),
				// AUDITORIA-0.2.10 M-2: a certificate the salts still read is encrypted again, never deleted.
				null === \Factova\Credentials\KeyProvider::salts_behind_secret() ? null : new CredentialVault( $c->get( Connection::class ), \Factova\Credentials\KeyProvider::salts_behind_secret() )
			)
		);
		// 0.2.10: FACTOVA_SECRET added while the salts did not change (DECISIONES 26-11-2026, point 4).
		$c->set(
			\Factova\Integrity\KeyMigration::class,
			static fn( Container $c ): \Factova\Integrity\KeyMigration => new \Factova\Integrity\KeyMigration(
				$c->get( Connection::class ),
				$c->get( \Factova\Credentials\KeyProvider::class ),
				\Factova\Credentials\KeyProvider::salts_behind_secret(),
				$c->get( \Factova\Integrity\KeyGuard::class ),
				$c->get( HighWaterMark::class ),
				$c->get( EventLog::class ),
				PrivateDirectory::path()
			)
		);
		$c->set( AlertService::class, static fn(): AlertService => new AlertService() );
		$c->set( Exporter::class, static fn( Container $c ): Exporter => new Exporter( $c->get( Connection::class ), $c->get( Storage::class ), $c->get( EventLog::class ), PrivateDirectory::path() ) );
		$c->set( Doctor::class, static fn( Container $c ): Doctor => new Doctor( $c->get( Connection::class ) ) );
		$c->set( PendingService::class, static fn( Container $c ): PendingService => new PendingService( $c->get( Connection::class ), $c->get( Triggers::class ), $c->get( RefundMapper::class ), $c->get( EventLog::class ), $c->get( \Factova\Orders\CancelledInvoices::class ) ) );
		$c->set(
			\Factova\Admin\InvoiceForms::class,
			static fn( Container $c ): \Factova\Admin\InvoiceForms => new \Factova\Admin\InvoiceForms(
				$c->get( Connection::class ),
				$c->get( \Factova\Issuing\IssuingService::class ),
				$c->get( \Factova\Orders\ManualInvoiceBuilder::class ),
				$c->get( \Factova\Orders\SeriesResolverInterface::class ),
				$c->get( EventLog::class )
			)
		);
		$c->set( AdminPage::class, static fn( Container $c ): AdminPage => new AdminPage( $c->get( Exporter::class ) ) );
		$c->set( AdminController::class, static fn( Container $c ): AdminController => new AdminController( $c ) );
		$c->set( Declaration::class, static fn(): Declaration => Declaration::from_resources() );
		$c->set( Privacy::class, static fn( Container $c ): Privacy => new Privacy( $c->get( Connection::class ) ) );
		$c->set( \Factova\Admin\SurchargeAdmin::class, static fn( Container $c ): \Factova\Admin\SurchargeAdmin => new \Factova\Admin\SurchargeAdmin( $c->get( EventLog::class ) ) );
		$c->seal( ...self::SEALED );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Container $c Container.
	 */
	public function boot( Container $c ): void {
		$c->get( AlertService::class )->register();
		$c->get( Monitor::class )->register();
		$c->get( AdminController::class )->register();
		$c->get( Privacy::class )->register();
		$c->get( \Factova\Admin\SurchargeAdmin::class )->register();
		add_action( Exporter::CLEANUP_HOOK, array( $c->get( Exporter::class ), 'delete_export' ) );

		// First use of the integrity key: remember its id to tell a key change from tampering (B1).
		try {
			if ( null === \Factova\Credentials\KeyProvider::problem() ) {
				$guard = $c->get( \Factova\Integrity\KeyGuard::class );
				$guard->ensure();
				// 0.2.10: FACTOVA_SECRET added before the first invoice is a planned migration: accepted on
				// its own, without pausing and without losing the certificate. With invoices, Tools asks.
				if ( $guard->changed() ) {
					$c->get( \Factova\Integrity\KeyMigration::class )->maybe_auto();
				}
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		// The fingerprint is taken once; afterwards a change means a copy (checked daily and in admin).
		$c->get( CloneGuard::class )->ensure_fingerprint();
		// AUDITORIA B-1: the suggested secret must not stay in the database once wp-config.php has it.
		add_action( 'admin_init', array( self::class, 'forget_secret_suggestion' ) );
		add_action(
			'admin_init',
			static function () use ( $c ): void {
				if ( wp_doing_ajax() ) {
					return;
				}
				try {
					$c->get( CloneGuard::class )->check();
				} catch ( \Throwable $e ) {
					unset( $e ); // Without a safe key (M6) the notices explain what to do.
				}
			}
		);

		if ( is_admin() ) {
			$c->get( AdminPage::class )->register();
			( new DeactivationWindow() )->register();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			\WP_CLI::add_command(
				'factova',
				new Command(
					new InvoiceQuery( $c->get( Connection::class ) ),
					$c->get( ChainVerifier::class ),
					new ChainRepository( $c->get( Connection::class ) ),
					$c->get( Doctor::class )
				)
			);
		}
	}

	/**
	 * Deletes the suggested FACTOVA_SECRET once wp-config.php defines one (AUDITORIA B-1).
	 */
	public static function forget_secret_suggestion(): void {
		if ( \Factova\Credentials\KeyProvider::has_secret() && false !== get_transient( SetupService::SECRET_TRANSIENT ) ) {
			delete_transient( SetupService::SECRET_TRANSIENT );
		}
	}
}
