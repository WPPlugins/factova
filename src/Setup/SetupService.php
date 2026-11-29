<?php
/**
 * Setup wizard: state and steps.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Setup;

use Factova\Core\Settings;
use Factova\Credentials\Credential;
use Factova\Credentials\CredentialProviderInterface;
use Factova\Credentials\CredentialVault;
use Factova\Credentials\P12Importer;
use Factova\Fiscal\Environment;
use Factova\Fiscal\TaxId\Validator;
use Factova\Integrity\CloneGuard;
use Factova\Integrity\EventLog;
use Factova\Persistence\ChainRepository;
use Factova\Persistence\Connection;
use Factova\Persistence\CredentialRepository;
use Factova\Persistence\Installer;
use Factova\Persistence\IssuerRepository;
use Factova\Tax\MappingRepository;
use Factova\Tax\TaxMapping;
use Factova\Transport\ConnectionTest;
use Factova\Transport\CurlCertInjector;

defined( 'ABSPATH' ) || exit;

/**
 * ARCHITECTURE § 7.2. Until the wizard is complete the plugin makes **no** external call and issues no
 * invoice (criterion 8.1.1): orders are held as "setup incomplete". Steps: requirements, scope
 * (blocking), certificate, issuer (0.2.8: after the certificate, which gives NIF and name),
 * environment, tax configuration, consent, connection test.
 *
 * @since 0.5.0
 */
final class SetupService {

	public const STATE_OPTION = 'factova_setup';

	/**
	 * Types of certificate (0.2.8). Own, entity and seal identify the issuer; a third party does not.
	 */
	public const MODE_OWN         = 'own';
	public const MODE_ENTITY      = 'entity';
	public const MODE_SEAL        = 'seal';
	public const MODE_THIRD_PARTY = 'third_party';

	/**
	 * Nonce action of «Delete the certificate».
	 */
	public const DELETE_NONCE = 'factova_delete_certificate';

	/**
	 * Origin of the NIF and name of each issuer (AUDITORIA-0.2.8 A-2), kept when it is created.
	 */
	public const SOURCES_OPTION = 'factova_issuer_sources';

	/**
	 * Persistent mark of the first switch to production (AUDITORIA-FINAL U-1). Written once when the
	 * merchant confirms production and never deleted: not when the consent is withdrawn, not by any
	 * tool. Only the full uninstall removes it (and then the production chains and invoices, which
	 * the uninstall never deletes, keep the switch irreversible).
	 */
	public const PRODUCTION_SINCE_OPTION = ProductionLock::OPTION;

	/**
	 * Suggested FACTOVA_SECRET while it is not defined; deleted as soon as it is (AUDITORIA B-1).
	 */
	public const SECRET_TRANSIENT = 'factova_secret_suggestion';

	/**
	 * Constructor.
	 *
	 * @param Connection                  $db          Connection.
	 * @param EventLog                    $log         Event log.
	 * @param CredentialVault             $vault       Vault.
	 * @param P12Importer                 $importer    Importer.
	 * @param CredentialProviderInterface $credentials Credential provider.
	 * @param ConnectionTest              $tester      Connection test.
	 * @param Consent                     $consent     Consent.
	 */
	public function __construct(
		private Connection $db,
		private EventLog $log,
		private CredentialVault $vault,
		private P12Importer $importer,
		private CredentialProviderInterface $credentials,
		private ConnectionTest $tester,
		private Consent $consent
	) {
	}

	/**
	 * Requirements (step 1). `blocking` ones stop the wizard.
	 *
	 * @return list<array{id: string, label: string, ok: bool, blocking: bool, detail: string}>
	 */
	public static function requirements(): array {
		global $wpdb;
		$engine = (string) $wpdb->get_var( 'SELECT @@default_storage_engine' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Server variable.
		$tz     = wp_timezone_string();
		$hpos   = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$items  = array(
			array( 'php', __( 'PHP 8.2 or later', 'factova' ), version_compare( PHP_VERSION, '8.2', '>=' ), true, PHP_VERSION ),
			array( 'woocommerce', __( 'WooCommerce 10.0 or later', 'factova' ), defined( 'WC_VERSION' ) && version_compare( (string) WC_VERSION, '10.0', '>=' ), true, defined( 'WC_VERSION' ) ? (string) WC_VERSION : '' ),
			array( 'innodb', __( 'InnoDB tables (transactions)', 'factova' ), 'innodb' === strtolower( $engine ), true, $engine ),
			array( 'extensions', __( 'PHP extensions: openssl, curl, dom, mbstring', 'factova' ), extension_loaded( 'openssl' ) && extension_loaded( 'curl' ) && extension_loaded( 'dom' ) && extension_loaded( 'mbstring' ), true, '' ),
			array( 'curl_blobs', __( 'cURL can use the certificate from memory (otherwise a temporary 0600 file is used)', 'factova' ), CurlCertInjector::blobs_supported(), false, function_exists( 'curl_version' ) ? (string) ( curl_version()['version'] ?? '' ) : '' ),
			array( 'timezone', __( 'Site time zone set to a city (e.g. Europe/Madrid)', 'factova' ), str_contains( $tz, '/' ), false, $tz ),
			array( 'action_scheduler', __( 'Action Scheduler available (sending queue)', 'factova' ), function_exists( 'as_enqueue_async_action' ), true, '' ),
			array( 'cron', __( 'WP-Cron enabled or a real cron calling it', 'factova' ), ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ), false, '' ),
			array( 'hpos', __( 'High-performance order storage (information only)', 'factova' ), true, false, $hpos ? __( 'Enabled', 'factova' ) : __( 'Disabled', 'factova' ) ),
		);
		// 0.2.10 (DECISIONES 26-11-2026, point 1): FACTOVA_SECRET is optional and advanced, so the wizard
		// no longer asks for it. It only appears, as a blocking requirement, when there is no usable key:
		// the security keys of wp-config.php are missing or are the sample ones (AUDITORIA M6), or
		// FACTOVA_SECRET is malformed. Without it, the only cost of a change of the salts is uploading
		// the certificate again; no invoice is lost.
		$problem = \Factova\Credentials\KeyProvider::problem();
		if ( null !== $problem ) {
			$items[] = array(
				'secret',
				'secret_format' === $problem
					? __( 'FACTOVA_SECRET in wp-config.php is not valid', 'factova' )
					: __( 'Security keys of wp-config.php (missing or the sample ones)', 'factova' ),
				false,
				true,
				'secret_format' === $problem ? '' : self::secret_line(),
			);
		}
		return array_map(
			static fn( array $i ): array => array(
				'id'       => $i[0],
				'label'    => $i[1],
				'ok'       => (bool) $i[2],
				'blocking' => (bool) $i[3],
				'detail'   => (string) $i[4],
			),
			$items
		);
	}

	/**
	 * Line to add to wp-config.php, stable for an hour; deleted from the database once the secret
	 * exists (AdminProvider).
	 */
	public static function secret_line(): string {
		$secret = get_transient( self::SECRET_TRANSIENT );
		if ( ! is_string( $secret ) || '' === $secret ) {
			$secret = \Factova\Credentials\KeyProvider::generate_secret();
			set_transient( self::SECRET_TRANSIENT, $secret, HOUR_IN_SECONDS );
		}
		return "define( 'FACTOVA_SECRET', '" . $secret . "' );";
	}

	/**
	 * State of every step.
	 *
	 * @return array<string, mixed>
	 */
	public function status(): array {
		$state       = self::state();
		$issuer      = ( new IssuerRepository( $this->db ) )->first_active();
		$credential  = null;
		$cred_error  = '';
		$environment = Environment::from( (string) Settings::get( 'environment' ) );
		if ( null !== $issuer ) {
			try {
				$credential = $this->credentials->for_issuer( (int) $issuer['id'] );
			} catch ( \Throwable $e ) {
				$cred_error = __( 'The security keys of your site changed, so the stored certificate can no longer be read. Upload your certificate again; your invoices are safe.', 'factova' );
			}
		}
		$requirements = self::requirements();
		$scope        = Scope::normalize( (array) ( $state['scope'] ?? array() ) );
		return array(
			'requirements'        => $requirements,
			'requirements_ok'     => ! array_filter( $requirements, static fn( array $r ): bool => $r['blocking'] && ! $r['ok'] ),
			'invoice_plugins'     => \Factova\Compat\InvoicePlugins::active(),
			'questions'           => array_map( static fn( array $q ): string => $q['question'], Scope::questions() ),
			'scope'               => $scope,
			'scope_blocks'        => Scope::blocks( $scope ),
			'issuer'              => null === $issuer ? null : $this->issuer_for_screen( $issuer, $credential ),
			'store_address'       => IssuerAddress::store_default(),
			'delete_nonce'        => wp_create_nonce( self::DELETE_NONCE ),
			// AUDITORIA-0.2.8 B-5: a certificate shared by an extension (gestoría) is not deleted here.
			'certificate_owned'   => null !== $issuer && array() !== ( new CredentialRepository( $this->db ) )->for_issuer( (int) $issuer['id'] ),
			'certificate'         => null === $credential ? null : self::describe( $credential, null === $issuer ? '' : (string) $issuer['nif'] ),
			'certificate_error'   => $cred_error,
			'environment'         => $environment->value,
			'production_disabled' => CloneGuard::production_disabled(),
			// 0.2.8 (punto 17): the shared NIF question has an answer (yes or no), never a default.
			'numbering_answered'  => self::numbering_answered(),
			'environment_saved'   => true === ( $state['environment_saved'] ?? false ),
			'fiscal_reviewed'     => true === ( $state['fiscal_reviewed'] ?? false ),
			'consent_texts'       => Consent::texts( $environment ),
			'consent_hash'        => Consent::current_hash( $environment ),
			'consent'             => Consent::is_current( $environment ),
			// 0.2.8: the wizard shows the boxes ticked (read only) with the date and version of the
			// texts accepted, or empty with «accept them again» when the texts changed.
			'consent_state'       => Consent::state( $environment ),
			'consent_given'       => Consent::given(),
			'connection'          => $state['connection'] ?? null,
			'completed'           => self::completed(),
		);
	}

	/**
	 * Step 2.
	 *
	 * @param array<string, mixed> $answers Answers.
	 * @param int                  $user_id User.
	 * @return array<string, string> Blocking messages.
	 */
	public function save_scope( array $answers, int $user_id ): array {
		$scope  = Scope::normalize( $answers );
		$blocks = Scope::blocks( $scope );
		self::update_state( array( 'scope' => $scope ) );
		$this->log->append(
			'setup_scope',
			array(
				'answers' => $scope,
				'blocked' => array_keys( $blocks ),
			),
			$user_id
		);
		return $blocks;
	}

	/**
	 * Step 4: the issuer. NIF and name only change here in the case of a third party (apoderado,
	 * gestoría): when the certificate identifies the issuer (own, representative of the company,
	 * seal) they come from the certificate and changing them means uploading the certificate of
	 * another holder (save_certificate()). The postal address can always change (JSON by fields,
	 * IssuerAddress); the invoices already issued keep the address they were issued with
	 * (`factova_invoices.issuer_data`).
	 *
	 * @param string                      $nif     NIF.
	 * @param string                      $name    Name.
	 * @param array<string, mixed>|string $address Address by fields (line1, line2, postcode, city, province); a string is read as free text (line1).
	 * @param int                         $user_id User.
	 * @return int Issuer id.
	 * @throws \InvalidArgumentException When the NIF or the name are not valid, come from the certificate or can no longer change.
	 */
	public function save_issuer( string $nif, string $name, array|string $address, int $user_id ): int {
		$issuers  = new IssuerRepository( $this->db );
		$existing = $issuers->first_active();
		$same     = null !== $existing && Validator::normalize( $nif ) === (string) $existing['nif'] && self::clean_name( $name ) === (string) $existing['name'];
		if ( $same ) {
			$id = (int) $existing['id'];
		} else {
			$check = ( new Validator() )->validate( Validator::normalize( $nif ), 'ES' );
			if ( ! $check->is_valid() || ! $check->is_spanish() ) {
				throw new \InvalidArgumentException( 'invalid_nif' );
			}
			// AUDITORIA-0.2.8 A-2: NIF and name are typed by hand only for a certificate of a third party
			// (apoderado, gestoría) already stored for this issuer. Without a certificate, or with the
			// issuer's own one (even if it was deleted later), the issuer changes only by uploading the
			// certificate of its holder.
			if ( null === $existing ) {
				throw new \InvalidArgumentException( 'no_issuer' );
			}
			if ( $this->issuer_from_certificate( $existing ) ) {
				throw new \InvalidArgumentException( 'issuer_from_certificate' );
			}
			if ( ! $this->has_third_party_certificate( $existing ) ) {
				throw new \InvalidArgumentException( 'issuer_needs_certificate' );
			}
			$id = $this->put_issuer( $nif, $name, false, $user_id );
		}
		$this->save_address( $id, $address, $user_id );
		return $id;
	}

	/**
	 * Saves the postal address of an issuer (any time; it only affects the invoices issued after).
	 *
	 * @param int                         $issuer_id Issuer.
	 * @param array<string, mixed>|string $address   Address by fields (or free text, read as line1).
	 * @param int                         $user_id   User.
	 * @throws \InvalidArgumentException When the issuer does not exist.
	 */
	public function save_address( int $issuer_id, array|string $address, int $user_id ): void {
		$issuers = new IssuerRepository( $this->db );
		$row     = $issuers->find( $issuer_id );
		if ( null === $row ) {
			throw new \InvalidArgumentException( 'no_issuer' );
		}
		$json = IssuerAddress::encode( IssuerAddress::normalize( $address ) );
		if ( (string) ( $row['address'] ?? '' ) === $json ) {
			return;
		}
		$issuers->set_address( $issuer_id, $json );
		$this->log->append( 'issuer_address_changed', array( 'issuer_id' => $issuer_id ), $user_id );
	}

	/**
	 * Step 3: certificate (.p12/.pfx). The password is never stored.
	 *
	 * The type says who the issuer is:
	 * - `own` (natural person): the issuer is the holder (`serialNumber`, name from GN/SN or the CN);
	 * - `entity` (representative of a company) and `seal`: the issuer is the company
	 *   (`organizationIdentifier`, name from `O`);
	 * - `third_party` (apoderado, gestoría; `representative` in older versions): the issuer is not in
	 *   the certificate, it is typed by hand ($issuer_nif, $issuer_name) or is the current one.
	 * A different issuer replaces the current one only while it has no invoices (`issuer_locked`).
	 * The previous certificates of the issuer are deleted (0.2.8: only one encrypted copy is kept).
	 *
	 * @param string $p12         File contents.
	 * @param string $password    Password.
	 * @param string $mode        own|entity|seal|third_party (`representative` = third_party).
	 * @param int    $user_id     User.
	 * @param string $issuer_nif  Third party only: NIF of the shop.
	 * @param string $issuer_name Third party only: name of the shop.
	 * @return array<string, mixed> Description.
	 * @throws \InvalidArgumentException When the file cannot be read, does not identify the issuer or the issuer cannot change.
	 */
	public function save_certificate( string $p12, string $password, string $mode, int $user_id, string $issuer_nif = '', string $issuer_name = '' ): array {
		$mode = self::mode( $mode );
		$kind = match ( $mode ) {
			self::MODE_OWN  => Credential::KIND_OWN,
			self::MODE_SEAL => Credential::KIND_SEAL,
			default         => Credential::KIND_REPRESENTATIVE,
		};
		try {
			$credential = $this->importer->import( $p12, $password, $kind );
		} catch ( \Throwable $e ) {
			throw new \InvalidArgumentException( 'certificate_unreadable', 0, $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed error code; $e is the previous exception, never printed.
		}
		$description = array();
		try {
			if ( $credential->not_after()->getTimestamp() < time() ) {
				throw new \InvalidArgumentException( 'certificate_expired' );
			}
			if ( self::MODE_THIRD_PARTY === $mode ) {
				// AUDITORIA-PRESTASHOP PSL-1 (common with WordPress): a certificate that identifies the
				// issuer (typed NIF or, without one, the current issuer) is not a third party's; as such
				// it would rename an issuer that comes from its certificate and make it «manual».
				$target = '' !== trim( $issuer_nif ) ? Validator::normalize( $issuer_nif ) : (string) ( ( new IssuerRepository( $this->db ) )->first_active()['nif'] ?? '' );
				if ( '' !== $target && $credential->identifies( $target ) ) {
					throw new \InvalidArgumentException( 'certificate_identifies_issuer' );
				}
				if ( '' !== trim( $issuer_nif ) ) {
					$issuer_id = $this->put_issuer( $issuer_nif, $issuer_name, false, $user_id, true );
				} else {
					$current = ( new IssuerRepository( $this->db ) )->first_active();
					if ( null === $current ) {
						throw new \InvalidArgumentException( 'no_issuer' );
					}
					$issuer_id = (int) $current['id'];
				}
			} else {
				$identified = self::issuer_in_certificate( $credential, $mode );
				$issuer_id  = $this->put_issuer( $identified['nif'], $identified['name'], true, $user_id );
			}
			$issuer      = ( new IssuerRepository( $this->db ) )->find( $issuer_id );
			$description = self::describe( $credential, null === $issuer ? '' : (string) $issuer['nif'] );
			$stored      = $this->vault->store( $credential, $issuer_id, $user_id );
			$replaced    = ( new CredentialRepository( $this->db ) )->delete_for_issuer( $issuer_id, $stored );
			$this->log->append(
				'certificate_saved',
				array(
					'issuer_id'     => $issuer_id,
					'credential_id' => $stored,
					'kind'          => $kind,
					'mode'          => $mode,
					'holder_nif'    => $credential->holder_nif(),
					'entity_nif'    => $credential->entity_nif(),
					'fingerprint'   => $credential->fingerprint(),
					'replaced'      => $replaced,
				),
				$user_id
			);
		} finally {
			$credential->wipe();
		}
		self::update_state( array( 'connection' => null ) );
		self::resume_certificate_pauses( $this->db );
		return $description;
	}

	/**
	 * After a certificate is uploaded: chains paused for lack of a usable certificate go back to the
	 * queue at once (0.2.8). The Dispatcher pauses them again if the certificate still cannot be used.
	 * Public so that an extension calls it after its own uploads.
	 *
	 * @since 0.2.8
	 *
	 * @param Connection $db Connection.
	 */
	public static function resume_certificate_pauses( Connection $db ): void {
		$state = new \Factova\Persistence\DispatchStateRepository( $db );
		foreach ( ( new ChainRepository( $db ) )->ids() as $chain_id ) {
			if ( \Factova\Persistence\DispatchStateRepository::PAUSE_CERT === ( $state->get( $chain_id )['paused_reason'] ?? null ) ) {
				$state->resume( $chain_id );
				\Factova\Providers\TransportProvider::schedule_chain( (int) $chain_id, time() );
			}
		}
	}

	/**
	 * Deletes the certificate of the main issuer (Certificate tab). Issuing goes on; the records
	 * wait in the queue (the Dispatcher pauses with `cert`) until another certificate is uploaded.
	 *
	 * @param int $user_id User.
	 * @return list<int> Deleted credential ids.
	 * @throws \InvalidArgumentException When there is no certificate to delete.
	 */
	public function delete_certificate( int $user_id ): array {
		$issuer = ( new IssuerRepository( $this->db ) )->first_active();
		$repo   = new CredentialRepository( $this->db );
		$rows   = null === $issuer ? array() : $repo->for_issuer( (int) $issuer['id'] );
		if ( null === $issuer || ! $rows ) {
			throw new \InvalidArgumentException( 'no_certificate_to_delete' );
		}
		$deleted = $repo->delete_for_issuer( (int) $issuer['id'] );
		$this->log->append(
			'certificate_deleted',
			array(
				'issuer_id'      => (int) $issuer['id'],
				'credential_ids' => $deleted,
				'fingerprints'   => array_values( array_map( static fn( array $r ): string => (string) $r['sha256_fingerprint'], $rows ) ),
			),
			$user_id
		);
		self::update_state( array( 'connection' => null ) );
		return $deleted;
	}

	/**
	 * Issuer of a certificate of the issuer itself (not of a third party).
	 *
	 * @param Credential $credential Credential.
	 * @param string     $mode       own|entity|seal.
	 * @return array{nif: string, name: string}
	 * @throws \InvalidArgumentException When the certificate does not carry the data of that type.
	 */
	public static function issuer_in_certificate( Credential $credential, string $mode ): array {
		if ( self::MODE_OWN === $mode ) {
			// A certificate of a representative of a company chosen as «natural person» would make
			// the administrator the issuer.
			if ( '' !== $credential->entity_nif() ) {
				throw new \InvalidArgumentException( 'certificate_is_company' );
			}
			$nif  = $credential->holder_nif();
			$name = $credential->holder_name();
		} elseif ( self::MODE_ENTITY === $mode ) {
			$nif  = $credential->entity_nif();
			$name = $credential->entity_name();
			if ( '' === $nif || '' === $name ) {
				throw new \InvalidArgumentException( 'certificate_not_company' );
			}
		} else {
			$nif  = '' !== $credential->entity_nif() ? $credential->entity_nif() : $credential->holder_nif();
			$name = '' !== $credential->entity_name() ? $credential->entity_name() : Credential::clean_cn( $credential->subject_cn() );
		}
		$check = ( new Validator() )->validate( $nif, 'ES' );
		if ( '' === $nif || ! $check->is_valid() || ! $check->is_spanish() ) {
			throw new \InvalidArgumentException( 'certificate_no_nif' );
		}
		if ( '' === $name ) {
			throw new \InvalidArgumentException( 'certificate_no_name' );
		}
		return array(
			'nif'  => $nif,
			'name' => mb_substr( $name, 0, 120 ),
		);
	}

	/**
	 * Creates the issuer or keeps the current one. A different NIF retires the current issuer, only
	 * while it has no invoices, and deletes its certificates; a third-party certificate (not of the
	 * retired issuer) moves to the new one when $keep_third_party.
	 *
	 * @param string $nif              NIF.
	 * @param string $name             Name.
	 * @param bool   $from_certificate Whether NIF and name come from the certificate.
	 * @param int    $user_id          User.
	 * @param bool   $drop_old_creds   Delete every certificate of the retired issuer (a new one is uploaded now).
	 * @return int Issuer id.
	 * @throws \InvalidArgumentException When the data are not valid or the issuer can no longer change.
	 */
	private function put_issuer( string $nif, string $name, bool $from_certificate, int $user_id, bool $drop_old_creds = false ): int {
		$nif    = Validator::normalize( $nif );
		$result = ( new Validator() )->validate( $nif, 'ES' );
		if ( ! $result->is_valid() || ! $result->is_spanish() ) {
			throw new \InvalidArgumentException( 'invalid_nif' );
		}
		$name = self::clean_name( $name );
		if ( '' === $name || mb_strlen( $name ) > 120 ) {
			throw new \InvalidArgumentException( 'invalid_name' );
		}
		$issuers  = new IssuerRepository( $this->db );
		$existing = $issuers->first_active();
		$retired  = null;
		if ( null !== $existing && (string) $existing['nif'] === $nif ) {
			$id = (int) $existing['id'];
			if ( (string) $existing['name'] === $name ) {
				if ( $from_certificate ) {
					self::set_source( $id, 'certificate' );
				}
				return $id;
			}
			// A name typed by hand is fixed once there are invoices; the certificate is authoritative.
			if ( ! $from_certificate && $this->has_invoices( $id ) ) {
				throw new \InvalidArgumentException( 'issuer_locked' );
			}
			$issuers->rename( $id, $name );
		} else {
			if ( null !== $existing && $this->has_invoices( (int) $existing['id'] ) ) {
				throw new \InvalidArgumentException( 'issuer_locked' );
			}
			$id = $issuers->create( $nif, $name );
			if ( null !== $existing ) {
				$retired = (int) $existing['id'];
				$this->retire_issuer( $existing, $from_certificate || $drop_old_creds ? null : $id );
				// The address of the shop does not change with the NIF (the same shop, a mistyped NIF).
				if ( ! $from_certificate ) {
					$issuers->set_address( $id, (string) ( $existing['address'] ?? '' ) );
				}
			}
		}
		self::set_source( $id, $from_certificate ? 'certificate' : 'manual' );
		$this->log->append(
			'setup_issuer',
			array(
				'issuer_id' => $id,
				'nif'       => $nif,
				'source'    => $from_certificate ? 'certificate' : 'manual',
				'retired'   => $retired,
			),
			$user_id
		);
		return $id;
	}

	/**
	 * Retires an issuer without invoices and deletes its certificates (0.2.8). A third-party
	 * certificate (it does not identify the retired issuer) moves to $successor instead, so changing
	 * a mistyped NIF does not force uploading the certificate of the gestoría again.
	 *
	 * @param array<string, string|null> $issuer    Issuer row.
	 * @param int|null                   $successor New issuer (null: delete every certificate).
	 */
	private function retire_issuer( array $issuer, ?int $successor ): void {
		$id    = (int) $issuer['id'];
		$repo  = new CredentialRepository( $this->db );
		$third = false;
		if ( null !== $successor ) {
			try {
				$current = $this->credentials->for_issuer( $id );
				$third   = null !== $current && ! $current->identifies( (string) $issuer['nif'] );
				$current?->wipe();
			} catch ( \Throwable $e ) {
				$third = false;
			}
		}
		if ( $third && null !== $successor ) {
			$repo->reassign( $id, $successor );
		} else {
			$repo->delete_for_issuer( $id );
		}
		( new IssuerRepository( $this->db ) )->retire( $id );
	}

	/**
	 * Whether the stored certificate of an issuer identifies it (own, company, seal): then its NIF
	 * and name are read-only.
	 *
	 * @param array<string, string|null> $issuer Issuer row.
	 */
	public function issuer_from_certificate( array $issuer ): bool {
		// AUDITORIA-0.2.8 A-2: the origin is kept when the issuer is created, so deleting the
		// certificate does not make it editable. Issuers of older versions: from the certificate.
		$source = self::issuer_source( (int) $issuer['id'] );
		if ( null !== $source ) {
			return 'certificate' === $source;
		}
		try {
			$credential = $this->credentials->for_issuer( (int) $issuer['id'] );
		} catch ( \Throwable $e ) {
			return false;
		}
		if ( null === $credential ) {
			return false;
		}
		$identifies = $credential->identifies( (string) $issuer['nif'] );
		$credential->wipe();
		return $identifies;
	}

	/**
	 * Whether the issuer has a stored certificate of a third party (it does not identify it).
	 *
	 * @param array<string, string|null> $issuer Issuer row.
	 */
	private function has_third_party_certificate( array $issuer ): bool {
		try {
			$credential = $this->credentials->for_issuer( (int) $issuer['id'] );
		} catch ( \Throwable $e ) {
			return false;
		}
		if ( null === $credential ) {
			return false;
		}
		$third = ! $credential->identifies( (string) $issuer['nif'] );
		$credential->wipe();
		return $third;
	}

	/**
	 * Origin of an issuer's NIF and name (`certificate` or `manual`), or null for issuers created
	 * before 0.2.8.
	 *
	 * @since 0.2.8
	 *
	 * @param int $issuer_id Issuer.
	 */
	public static function issuer_source( int $issuer_id ): ?string {
		$map = get_option( self::SOURCES_OPTION, array() );
		$src = is_array( $map ) ? ( $map[ $issuer_id ] ?? null ) : null;
		return is_string( $src ) ? $src : null;
	}

	/**
	 * Records the origin of an issuer.
	 *
	 * @param int    $issuer_id Issuer.
	 * @param string $source    certificate|manual.
	 */
	private static function set_source( int $issuer_id, string $source ): void {
		$map               = get_option( self::SOURCES_OPTION, array() );
		$map               = is_array( $map ) ? $map : array();
		$map[ $issuer_id ] = $source;
		if ( false === get_option( self::SOURCES_OPTION, false ) ) {
			add_option( self::SOURCES_OPTION, $map, '', false );
			return;
		}
		update_option( self::SOURCES_OPTION, $map, false );
	}

	/**
	 * Type of certificate asked by the admin.
	 *
	 * @param string $mode Value.
	 */
	public static function mode( string $mode ): string {
		if ( Credential::KIND_REPRESENTATIVE === $mode ) {
			return self::MODE_THIRD_PARTY;
		}
		return in_array( $mode, array( self::MODE_OWN, self::MODE_ENTITY, self::MODE_SEAL, self::MODE_THIRD_PARTY ), true ) ? $mode : self::MODE_OWN;
	}

	/**
	 * Name with collapsed spaces.
	 *
	 * @param string $name Name.
	 */
	private static function clean_name( string $name ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', $name ) );
	}

	/**
	 * Step 5.
	 *
	 * @param string $environment test|production.
	 * @param int    $user_id     User.
	 * Going to production is irreversible (AUDITORIA-FINAL U-1, U-2): once confirmed, or when any
	 * production chain or invoice exists, going back to test is always refused, whatever the state of
	 * the wizard or of the consent. The only installation that runs in test after production is a
	 * copy of the shop resolved as such in Tools (CloneGuard::resolve_as_copy()): it gets a new
	 * installation number and chain, and production is disabled for ever on it.
	 *
	 * @throws \InvalidArgumentException When production is disabled on this installation or production cannot be left.
	 */
	public function save_environment( string $environment, int $user_id ): void {
		$env = Environment::tryFrom( $environment );
		if ( null === $env ) {
			throw new \InvalidArgumentException( 'invalid_environment' );
		}
		if ( Environment::PRODUCTION === $env && CloneGuard::production_disabled() ) {
			throw new \InvalidArgumentException( 'production_disabled' );
		}
		$current = (string) Settings::get( 'environment' );
		// V-2: refused even when the stored value already says test (edited by hand).
		if ( Environment::TEST === $env && ( $this->production_started() || ( self::completed() && 'production' === $current ) ) ) {
			throw new \InvalidArgumentException( 'production_is_final' );
		}
		// 0.2.8: the step is done once saved (also without a change), for the order of the wizard.
		self::update_state( array( 'environment_saved' => true ) );
		if ( $current === $env->value ) {
			return;
		}
		if ( Environment::PRODUCTION === $env ) {
			ProductionLock::mark( $user_id );
		}
		Settings::update(
			array(
				'environment'     => $env->value,
				'issuing_enabled' => false,
			)
		);
		self::update_state(
			array(
				'connection'   => null,
				'completed_at' => null,
			)
		);
		$this->log->append( 'setup_environment', array( 'environment' => $env->value ), $user_id );
	}

	/**
	 * Step 6: tax configuration. Each mapping marked as reviewed by this user, plus the explicit box.
	 *
	 * @param array<int, array<string, mixed>>    $rates     Rate id => mapping.
	 * @param array<string, array<string, mixed>> $scenarios Scenario => mapping.
	 * @param array<string, mixed>                $settings  issue_statuses, retail.
	 * @param bool                                $reviewed  "Reviewed with my adviser".
	 * @param int                                 $user_id   User.
	 * @throws \InvalidArgumentException When a mapping is not valid or the box is not ticked.
	 */
	public function save_fiscal( array $rates, array $scenarios, array $settings, bool $reviewed, int $user_id ): void {
		if ( ! $reviewed ) {
			throw new \InvalidArgumentException( 'not_reviewed' );
		}
		$repo = new MappingRepository( $this->log );
		$now  = gmdate( 'Y-m-d H:i:s' );
		foreach ( $rates as $rate_id => $data ) {
			$mapping = TaxMapping::from_array(
				array_merge(
					(array) $data,
					array(
						'reviewed_by' => $user_id,
						'reviewed_at' => $now,
					)
				)
			);
			if ( null === $mapping ) {
				throw new \InvalidArgumentException( 'invalid_mapping' );
			}
			// 0.2.8 (AUDITORIA-0.2.8-B B-B4): the same codes as the screen (IVA: L8A and E1-E6).
			if ( ! \Factova\Tax\Scenarios::admits( null, $mapping ) ) {
				// RB-M1: E2 and E5 are decided per order by the scenarios, never by a tax rate.
				throw new \InvalidArgumentException( in_array( $mapping->exemption, array( \Factova\Fiscal\Codes\Exemption::E2, \Factova\Fiscal\Codes\Exemption::E5 ), true ) ? 'rate_export_or_intra_eu' : 'mapping_not_for_iva' );
			}
			$repo->save_rate( (int) $rate_id, $mapping, $user_id );
		}
		foreach ( $scenarios as $scenario => $data ) {
			$scenario = (string) $scenario;
			if ( ! in_array( $scenario, \Factova\Tax\Scenarios::ALL, true ) ) {
				throw new \InvalidArgumentException( 'invalid_mapping' );
			}
			// 0.2.8 (B-M1): an optional scenario (OSS consumer) can be left without a mapping.
			if ( is_array( $data ) && true === ( $data['none'] ?? null ) ) {
				if ( ! in_array( $scenario, \Factova\Tax\Scenarios::OPTIONAL, true ) ) {
					throw new \InvalidArgumentException( 'invalid_mapping' );
				}
				$repo->clear_scenario( $scenario, $user_id );
				continue;
			}
			$mapping = TaxMapping::from_array(
				array_merge(
					(array) $data,
					array(
						'reviewed_by' => $user_id,
						'reviewed_at' => $now,
					)
				)
			);
			if ( null === $mapping ) {
				throw new \InvalidArgumentException( 'invalid_mapping' );
			}
			// 0.2.8 (PRUEBAS-PREPORTAL F-3): a sale without tax cannot be «taxed» (S1/S2).
			if ( $mapping->is_taxed() ) {
				throw new \InvalidArgumentException( 'scenario_taxed' );
			}
			// 0.2.8 (B-A1, B-M1, B-B4): E5 only for goods to EU businesses, 17 + N2 only for the OSS
			// consumer, never 17 for a sale in Spain, and only the IVA codes the screen offers.
			if ( ! \Factova\Tax\Scenarios::admits( $scenario, $mapping ) ) {
				throw new \InvalidArgumentException( 'scenario_not_allowed' );
			}
			$repo->save_scenario( $scenario, $mapping, $user_id );
		}
		$before = \Factova\Orders\IssueFrom::timestamp();
		Settings::update( SettingsSanitizer::fiscal( $settings ) );
		self::update_state( array( 'fiscal_reviewed' => true ) );
		\Factova\Orders\IssueFrom::after_save( $before, $user_id );
	}

	/**
	 * Step «Invoice numbering» (0.2.8, punto 17): does this NIF also invoice from another shop or
	 * program? The AEAT identifies each invoice by NIF + number + date, also in its test environment,
	 * so two systems with the same NIF and the same series collide (error 3000). The answer is
	 * mandatory: null (not answered) is refused, and «yes» needs own series prefixes.
	 *
	 * @param mixed                $other_systems true, false; anything else is not an answer.
	 * @param array<string, mixed> $series        Series (kind => [code, format]); empty keeps them.
	 * @param int                  $user_id       User.
	 * @throws \InvalidArgumentException When there is no answer or the series could collide.
	 */
	public function save_numbering( mixed $other_systems, array $series, int $user_id ): void {
		if ( ! is_bool( $other_systems ) ) {
			throw new \InvalidArgumentException( 'numbering_unanswered' );
		}
		$in = array( 'other_systems' => $other_systems );
		if ( array() !== $series ) {
			$in['series'] = $series;
		}
		Settings::update( SettingsSanitizer::fiscal( $in ) );
		$this->log->append(
			'numbering_answered',
			array(
				'other_systems' => $other_systems,
				'prefixes'      => array_values( array_map( static fn( $pair ): string => (string) ( (array) $pair )[0], (array) Settings::get( 'series' ) ) ),
			),
			$user_id
		);
	}

	/**
	 * Steps of the wizard in order, with whether each one is done (0.2.8, same rule as the screen and
	 * as PrestaShop's WizardFlow).
	 *
	 * @param array<string, mixed> $status status().
	 * @return array<string, bool>
	 */
	public static function steps( array $status ): array {
		return array(
			'requirements' => (bool) ( $status['requirements_ok'] ?? false ),
			'scope'        => array() === (array) ( $status['scope_blocks'] ?? array( 'x' ) ),
			'certificate'  => null !== ( $status['certificate'] ?? null ),
			'issuer'       => (bool) ( $status['issuer']['address_complete'] ?? false ),
			'numbering'    => (bool) ( $status['numbering_answered'] ?? false ),
			'environment'  => (bool) ( ( $status['environment_saved'] ?? false ) || ( $status['fiscal_reviewed'] ?? false ) || ( $status['consent'] ?? false ) ),
			'fiscal'       => (bool) ( $status['fiscal_reviewed'] ?? false ),
			'consent'      => (bool) ( $status['consent'] ?? false ),
			'connection'   => true === ( $status['connection']['ok'] ?? false ),
		);
	}

	/**
	 * Whether a step can be saved now: every previous step is done, or the shop is already set up
	 * (then the wizard is reviewed freely). `complete` checks everything itself.
	 *
	 * @param string $step Step.
	 */
	public function step_allowed( string $step ): bool {
		if ( 'complete' === $step || self::completed() ) {
			return true;
		}
		$steps   = self::steps( $this->status() );
		$allowed = false;
		foreach ( $steps as $id => $done ) {
			if ( $id === $step ) {
				$allowed = true;
				break;
			}
			if ( ! $done ) {
				break;
			}
		}
		/**
		 * Filters whether a step of the setup can be saved now (by default: every previous step is
		 * done, or the shop is already set up).
		 *
		 * @since 0.2.8
		 *
		 * @param bool                $allowed Allowed.
		 * @param string              $step    Step.
		 * @param array<string, bool> $steps   Steps in order => done.
		 */
		return (bool) apply_filters( 'factova_setup_step_allowed', $allowed, $step, $steps );
	}

	/**
	 * Whether the shared NIF question has an answer.
	 */
	public static function numbering_answered(): bool {
		return is_bool( Settings::get( 'other_systems' ) );
	}

	/**
	 * Step 7.
	 *
	 * @param array<string, bool> $boxes      Boxes.
	 * @param string              $shown_hash Hash of the texts shown.
	 * @param int                 $user_id    User.
	 */
	public function give_consent( array $boxes, string $shown_hash, int $user_id ): void {
		$this->consent->give( $user_id, Environment::from( (string) Settings::get( 'environment' ) ), $boxes, $shown_hash );
	}

	/**
	 * Step 8: connection test (only after the consent).
	 *
	 * @param int         $user_id User.
	 * @param string|null $url     URL (tests only).
	 * @return array<string, mixed>
	 * @throws \InvalidArgumentException When the consent or the certificate are missing.
	 */
	public function test_connection( int $user_id, ?string $url = null ): array {
		$environment = Environment::from( (string) Settings::get( 'environment' ) );
		if ( ! Consent::is_current( $environment ) ) {
			throw new \InvalidArgumentException( 'no_consent' );
		}
		$issuer     = ( new IssuerRepository( $this->db ) )->first_active();
		$credential = null === $issuer ? null : $this->credentials->for_issuer( (int) $issuer['id'] );
		if ( null === $credential ) {
			throw new \InvalidArgumentException( 'no_certificate' );
		}
		$result = $this->tester->run( $environment, $credential, $url );
		$credential->wipe();
		self::update_state( array( 'connection' => $result ) );
		$this->log->append(
			'connection_test',
			array(
				'ok'     => $result['ok'],
				'status' => $result['status'],
				'url'    => $result['url'],
			),
			$user_id
		);
		return $result;
	}

	/**
	 * Finishes: every step done → chain head created and issuing enabled.
	 *
	 * @param int $user_id User.
	 * @return list<string> Missing steps (empty when completed).
	 */
	public function complete( int $user_id ): array {
		$status  = $this->status();
		$missing = array();
		if ( ! $status['requirements_ok'] ) {
			$missing[] = 'requirements';
		}
		if ( $status['scope_blocks'] ) {
			$missing[] = 'scope';
		}
		if ( null === $status['issuer'] ) {
			$missing[] = 'issuer';
		}
		if ( null === $status['certificate'] ) {
			$missing[] = 'certificate';
		}
		if ( ! $status['numbering_answered'] ) {
			$missing[] = 'numbering';
		}
		if ( ! $status['fiscal_reviewed'] ) {
			$missing[] = 'fiscal';
		}
		if ( ! $status['consent'] ) {
			$missing[] = 'consent';
		}
		if ( true !== ( $status['connection']['ok'] ?? false ) ) {
			$missing[] = 'connection';
		}
		if ( $missing ) {
			return $missing;
		}
		( new ChainRepository( $this->db ) )->ensure( (int) $status['issuer']['id'], (string) $status['environment'], Installer::installation_number_for( (int) $status['issuer']['id'] ) );
		Settings::update( array( 'issuing_enabled' => true ) );
		self::update_state( array( 'completed_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		$this->log->append( 'setup_completed', array( 'environment' => $status['environment'] ), $user_id );
		/**
		 * Fires when the setup ends and issuing is on (0.2.8: the orders held meanwhile are issued).
		 *
		 * @since 0.2.8
		 */
		do_action( 'factova_setup_completed' );
		return array();
	}

	/**
	 * Whether the wizard was completed.
	 */
	public static function completed(): bool {
		return '' !== (string) ( self::state()['completed_at'] ?? '' ) && true === Settings::get( 'issuing_enabled' );
	}

	/**
	 * Issuer for the wizard and Settings > Issuer: NIF, name and where they come from, the address by
	 * fields and whether NIF and name can still be edited (third party and no invoices).
	 *
	 * @param array<string, string|null> $issuer     Issuer row.
	 * @param Credential|null            $credential Its certificate (null: none or unreadable).
	 * @return array<string, mixed>
	 */
	public function issuer_for_screen( array $issuer, ?Credential $credential ): array {
		$address   = IssuerAddress::decode( $issuer['address'] ?? '' );
		$invoices  = $this->has_invoices( (int) $issuer['id'] );
		$source    = self::issuer_source( (int) $issuer['id'] );
		$from_cert = null === $source ? ( null !== $credential && $credential->identifies( (string) $issuer['nif'] ) ) : 'certificate' === $source;
		// AUDITORIA-0.2.8 A-2: typed by hand only with a stored certificate of a third party.
		$third = null !== $credential && ! $credential->identifies( (string) $issuer['nif'] );
		return array(
			'id'               => (int) $issuer['id'],
			'nif'              => (string) $issuer['nif'],
			'name'             => (string) $issuer['name'],
			'address'          => $address,
			'address_complete' => IssuerAddress::is_complete( $address ),
			'source'           => $from_cert ? 'certificate' : 'manual',
			'has_invoices'     => $invoices,
			'editable'         => ! $from_cert && ! $invoices && $third,
		);
	}

	/**
	 * Certificate summary (never the key).
	 *
	 * @param Credential $credential Credential.
	 * @param string     $issuer_nif Issuer NIF.
	 * @return array<string, mixed>
	 */
	public static function describe( Credential $credential, string $issuer_nif ): array {
		$not_after  = $credential->not_after();
		$identifies = $credential->identifies( $issuer_nif );
		if ( Credential::KIND_OWN === $credential->kind || Credential::KIND_SEAL === $credential->kind ) {
			$mode = $credential->kind;
		} else {
			$mode = $identifies ? self::MODE_ENTITY : self::MODE_THIRD_PARTY;
		}
		return array(
			'subject'        => $credential->subject_cn(),
			'holder_name'    => $credential->holder_name(),
			'nif'            => $credential->holder_nif(),
			'entity_nif'     => $credential->entity_nif(),
			'entity_name'    => $credential->entity_name(),
			'kind'           => $credential->kind,
			'mode'           => $mode,
			'issuer'         => $credential->issuer_dn(),
			'not_after'      => $not_after->format( 'Y-m-d' ),
			'days_left'      => (int) floor( ( $not_after->getTimestamp() - time() ) / DAY_IN_SECONDS ),
			// 0.2.8: the holder (person) or the represented company has exactly the NIF of the issuer.
			'matches_issuer' => $identifies,
		);
	}

	/**
	 * Wizard state.
	 *
	 * @return array<string, mixed>
	 */
	public static function state(): array {
		$state = get_option( self::STATE_OPTION, array() );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * Updates the wizard state.
	 *
	 * @param array<string, mixed> $values Values.
	 */
	private static function update_state( array $values ): void {
		$state = array_replace( self::state(), $values );
		if ( false === get_option( self::STATE_OPTION, false ) ) {
			add_option( self::STATE_OPTION, $state, '', false );
			return;
		}
		update_option( self::STATE_OPTION, $state, false );
	}

	/**
	 * Whether this installation already went to production: the persistent mark or, as a backstop,
	 * any production chain or invoice (they are never deleted).
	 */
	public function production_started(): bool {
		return ProductionLock::forced();
	}

	/**
	 * Whether an issuer already has **production** invoices (its NIF and name can no longer change).
	 * Decision of Alvaro (DECISIONES 18-11-2026, AUDITORIA-0.2.8 M-3): invoices of the test
	 * environment never block a change of issuer; the old issuer is retired and its test chain and
	 * invoices stay as history (nothing fiscal is deleted).
	 *
	 * @param int $issuer_id Issuer.
	 */
	private function has_invoices( int $issuer_id ): bool {
		return self::has_production_invoices( $this->db, $issuer_id );
	}

	/**
	 * Whether an issuer has invoices of the production environment (shared with extensions).
	 *
	 * @since 0.2.8
	 *
	 * @param Connection $db        Connection.
	 * @param int        $issuer_id Issuer.
	 */
	public static function has_production_invoices( Connection $db, int $issuer_id ): bool {
		$p = $db->prefix();
		return null !== $db->value( "SELECT id FROM {$p}factova_invoices WHERE issuer_id = %d AND environment = %s LIMIT 1", array( $issuer_id, Environment::PRODUCTION->value ) );
	}
}
