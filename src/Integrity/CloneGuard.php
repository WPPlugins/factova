<?php
/**
 * Detection and resolution of copies of the shop (staging, clones).
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Integrity;

use Factova\Core\Settings;
use Factova\Persistence\ChainRepository;
use Factova\Persistence\Connection;
use Factova\Persistence\CredentialRepository;
use Factova\Persistence\DispatchStateRepository;
use Factova\Persistence\Installer;

defined( 'ABSPATH' ) || exit;

/**
 * ARCHITECTURE § 2.8. The fingerprint (HMAC with the site secret of the URL, database name, table
 * prefix and blog id) is stored in `factova_installation`. While a possible clone is flagged,
 * sending is paused (`paused_reason = clone`) **and issuing too** (the IssuingService guard): a copy
 * that issued would duplicate the numbers of the real series and fork the chain.
 *
 * @since 0.5.0
 */
final class CloneGuard {

	public const REASON_FINGERPRINT = 'fingerprint';
	public const REASON_ENVIRONMENT = 'environment_type';

	/**
	 * Constructor.
	 *
	 * @param Connection $db  Connection.
	 * @param EventLog   $log Event log.
	 */
	public function __construct( private Connection $db, private EventLog $log ) {
	}

	/**
	 * Fingerprint of this site.
	 */
	public function fingerprint(): string {
		global $table_prefix;
		$home = strtolower( untrailingslashit( (string) preg_replace( '#^https?://#i', '', (string) home_url() ) ) );
		// No ABSPATH: atomic deployments change it on every release (AUDITORIA M8). No integrity key:
		// rotating the salts is not a copy (AUDITORIA B1).
		$data = implode(
			'|',
			array(
				$home,
				defined( 'DB_NAME' ) ? (string) DB_NAME : '',
				(string) $table_prefix,
				(string) get_current_blog_id(),
			)
		);
		return 'v2:' . SiteSecret::token( 'site|' . $data );
	}

	/**
	 * The part of the fingerprint that is not the address (database, table prefix and blog id). Two
	 * sites that share it share the tables: they are the same installation (AUDITORIA-FINAL W-1).
	 */
	public function site_key(): string {
		global $table_prefix;
		return 'v1:' . SiteSecret::token( 'tables|' . implode( '|', array( defined( 'DB_NAME' ) ? (string) DB_NAME : '', (string) $table_prefix, (string) get_current_blog_id() ) ) );
	}

	/**
	 * Stores the fingerprint when the installation has none (first activation, or after a
	 * resolution).
	 */
	public function ensure_fingerprint(): void {
		$identity = self::identity();
		if ( '' === (string) ( $identity['fingerprint'] ?? '' ) && '' !== (string) ( $identity['installation_number'] ?? '' ) ) {
			$identity['fingerprint'] = $this->fingerprint();
			$identity['site_key']    = $this->site_key();
			update_option( Installer::INSTALLATION_OPTION, $identity, false );
		}
	}

	/**
	 * Reason why this site looks like a copy, without side effects.
	 */
	public function detect(): ?string {
		$identity = self::identity();
		$stored   = (string) ( $identity['fingerprint'] ?? '' );
		if ( '' !== $stored && ! str_starts_with( $stored, 'v2:' ) ) {
			// Fingerprint of 0.5 (integrity key and ABSPATH): replaced once, without flagging a copy.
			$identity['fingerprint'] = $this->fingerprint();
			update_option( Installer::INSTALLATION_OPTION, $identity, false );
			$stored = $identity['fingerprint'];
		}
		if ( '' !== $stored && ! hash_equals( $stored, $this->fingerprint() ) ) {
			return self::REASON_FINGERPRINT;
		}
		// W-1: the tables part is recorded while the site is still the same (installations of 0.2.5
		// and older stored only the whole fingerprint).
		if ( '' !== $stored && '' === (string) ( $identity['site_key'] ?? '' ) ) {
			$identity['site_key'] = $this->site_key();
			update_option( Installer::INSTALLATION_OPTION, $identity, false );
		}
		$trust = ! defined( 'FACTOVA_TRUST_ENVIRONMENT_TYPE' ) || false !== constant( 'FACTOVA_TRUST_ENVIRONMENT_TYPE' );
		/**
		 * Environment type used by the clone check (default: wp_get_environment_type()).
		 *
		 * @since 0.5.0
		 *
		 * @param string $type Environment type.
		 */
		$type = (string) apply_filters( 'factova_environment_type', wp_get_environment_type() );
		if ( $trust && 'production' === Settings::get( 'environment' ) && 'production' !== $type ) {
			return self::REASON_ENVIRONMENT;
		}
		return null;
	}

	/**
	 * Detects and, the first time, flags the clone: pauses every chain, logs and alerts.
	 *
	 * @return string|null Reason when flagged.
	 */
	public function check(): ?string {
		$flag = self::flag();
		if ( null !== $flag ) {
			return (string) $flag['reason'];
		}
		$reason = $this->detect();
		if ( null === $reason ) {
			return null;
		}
		$identity          = self::identity();
		$identity['clone'] = array(
			'reason'          => $reason,
			'detected_at_gmt' => gmdate( 'Y-m-d H:i:s' ),
		);
		update_option( Installer::INSTALLATION_OPTION, $identity, false );
		$state = new DispatchStateRepository( $this->db );
		foreach ( ( new ChainRepository( $this->db ) )->ids() as $chain_id ) {
			$state->pause( $chain_id, DispatchStateRepository::PAUSE_CLONE );
		}
		$this->log->append( 'possible_clone', array( 'reason' => $reason ) );
		/**
		 * Fires when Factova raises an alert for the administrator.
		 *
		 * @since 0.5.0
		 *
		 * @param string               $type Alert type.
		 * @param array<string, mixed> $data Data.
		 */
		do_action( 'factova_alert', 'possible_clone', array( 'reason' => $reason ) );
		return $reason;
	}

	/**
	 * Flag of a possible clone, if any.
	 *
	 * @return array{reason: string, detected_at_gmt: string}|null
	 */
	public static function flag(): ?array {
		$identity = self::identity();
		$flag     = $identity['clone'] ?? null;
		return is_array( $flag ) && isset( $flag['reason'] ) ? array(
			'reason'          => (string) $flag['reason'],
			'detected_at_gmt' => (string) ( $flag['detected_at_gmt'] ?? '' ),
		) : null;
	}

	/**
	 * Whether nothing shows that this is another site: the stored fingerprint (address, database,
	 * prefix and blog id) is the one of this site, or none was stored yet.
	 */
	public function same_site(): bool {
		$stored = (string) ( self::identity()['fingerprint'] ?? '' );
		return '' === $stored || hash_equals( $stored, $this->fingerprint() );
	}

	/**
	 * Whether «It is a copy» may be offered (AUDITORIA-FINAL V-1, W-1): never when the only reason is
	 * the environment type and the fingerprint is intact, nor when the site uses the same database,
	 * prefix and blog id as the installation (only the address changed). That site is the shop
	 * itself; the ways out are «The real shop» or fixing WP_ENVIRONMENT_TYPE.
	 */
	public function copy_allowed(): bool {
		$flag = self::flag();
		if ( null !== $flag && self::REASON_ENVIRONMENT === $flag['reason'] && $this->same_site() ) {
			return false;
		}
		return ! $this->same_installation();
	}

	/**
	 * Whether this site uses the very tables of the installation (same database, prefix and blog
	 * id), even if its address changed: a change of address is a migration, never a copy (W-1).
	 */
	public function same_installation(): bool {
		$stored = (string) ( self::identity()['site_key'] ?? '' );
		return '' !== $stored && hash_equals( $stored, $this->site_key() );
	}

	/**
	 * Production records of this installation still waiting to be sent (they would never be sent
	 * from here once it is resolved as a copy).
	 */
	public function production_pending(): int {
		$p = $this->db->prefix();
		return (int) $this->db->value( "SELECT COUNT(*) FROM {$p}factova_queue q JOIN {$p}factova_chains c ON c.id = q.chain_id WHERE c.environment = %s AND q.status IN ('pending', 'in_flight')", array( 'production' ) );
	}

	/**
	 * For the Tools screen: the flag, whether «copy» is allowed and the production records pending.
	 *
	 * @return array<string, mixed>|null
	 */
	public function for_screen(): ?array {
		$flag = self::flag();
		return null === $flag ? null : $flag + array(
			'copy_allowed'       => $this->copy_allowed(),
			'production_pending' => $this->production_pending(),
		);
	}

	/**
	 * Derived key of the copy flag and its non-secret identifier, cached for the request (X-2).
	 * An empty array means that no key is available.
	 *
	 * @var array{0: string, 1: string}|array{}|null
	 */
	private static ?array $copy_key = null;

	/**
	 * Whether production sending was disabled for ever on this installation (it was a copy): the copy
	 * flag is signed (confirmed), or it is pending confirmation (see copy_pending()).
	 */
	public static function production_disabled(): bool {
		return in_array( self::copy_state(), array( 'confirmed', 'pending' ), true );
	}

	/**
	 * State of the copy flag (AUDITORIA-FINAL W-2, X-1, Y-1):
	 *
	 * - `none`: no flag, or a flag on an installation whose number has production chains (the real
	 *   shop keeps its number: a flag set on it by hand is ignored and production is enforced);
	 * - `confirmed`: written by resolve_as_copy() or confirmed in Tools, signed with the current key;
	 * - `pending`: the signature does not verify (the key changed, or the flag was set by hand) and no
	 *   production chain uses the current number. It never frees the test environment silently: it
	 *   cannot go to production and **nothing is issued** until an administrator confirms in Tools,
	 *   with the WordPress password, that this site is a copy (confirm_copy()).
	 */
	public static function copy_state(): string {
		$identity = self::identity();
		$number   = (string) ( $identity['installation_number'] ?? '' );
		if ( true !== ( $identity['production_disabled'] ?? false ) || '' === $number ) {
			return 'none';
		}
		$expected = self::copy_signature( $number );
		if ( null !== $expected && hash_equals( $expected, (string) ( $identity['production_disabled_sig'] ?? '' ) ) ) {
			return 'confirmed';
		}
		return \Factova\Setup\ProductionLock::own_production_chain() ? 'none' : 'pending';
	}

	/**
	 * Whether the copy flag waits for the confirmation of an administrator (Y-1): nothing is issued.
	 */
	public static function copy_pending(): bool {
		return 'pending' === self::copy_state();
	}

	/**
	 * Whether the copy flag was signed with another key (Tools explains it).
	 */
	public static function copy_key_changed(): bool {
		return self::copy_pending() && self::key_changed_since( self::identity() );
	}

	/**
	 * «Yes, this site is a copy» (Tools, WordPress password checked by the caller): signs the flag
	 * with the current key and leaves `copy_confirmed` in the event log.
	 *
	 * @param int $user_id User.
	 */
	public function confirm_copy( int $user_id ): void {
		if ( ! self::copy_pending() ) {
			return;
		}
		$identity                            = self::identity();
		$previous                            = (string) ( $identity['production_disabled_key'] ?? '' );
		$identity['production_disabled_sig'] = (string) self::copy_signature( (string) ( $identity['installation_number'] ?? '' ) );
		$identity['production_disabled_key'] = self::copy_key_id();
		update_option( Installer::INSTALLATION_OPTION, $identity, false );
		\Factova\Setup\ProductionLock::flush();
		$this->log->append(
			'copy_confirmed',
			array(
				'installation_number' => (string) ( $identity['installation_number'] ?? '' ),
				'previous_key_id'     => $previous,
				'key_id'              => self::copy_key_id(),
			),
			$user_id
		);
	}

	/**
	 * Signs the copy flag again with the current key (after the key recovery, RekeyService). Only a
	 * flag that is valid now (signed, or signed with an older key) is signed again.
	 */
	public static function resign_copy(): void {
		$identity = self::identity();
		// Y-1: only a confirmed flag is signed again (a pending one needs confirm_copy() with the password).
		if ( 'confirmed' !== self::copy_state() ) {
			return;
		}
		$signature = self::copy_signature( (string) ( $identity['installation_number'] ?? '' ) );
		if ( null === $signature ) {
			return;
		}
		$identity['production_disabled_sig'] = $signature;
		$identity['production_disabled_key'] = self::copy_key_id();
		update_option( Installer::INSTALLATION_OPTION, $identity, false );
	}

	/**
	 * Identifier of the current key (short, not secret; '' when no key is available).
	 */
	public static function copy_key_id(): string {
		$key = self::copy_key();
		return array() === $key ? '' : $key[0];
	}

	/**
	 * Forgets the cached key (tests, and after a key recovery).
	 */
	public static function flush_key(): void {
		self::$copy_key = null;
	}

	/**
	 * Whether the identifier stored with the flag is not the one of the current key.
	 *
	 * @param array<string, mixed> $identity Installation option.
	 */
	private static function key_changed_since( array $identity ): bool {
		$stored = (string) ( $identity['production_disabled_key'] ?? '' );
		return '' !== $stored && ! hash_equals( $stored, self::copy_key_id() );
	}

	/**
	 * The derived key of the copy flag and its identifier.
	 *
	 * @return array{0: string, 1: string}|array{}
	 */
	private static function copy_key(): array {
		if ( null === self::$copy_key ) {
			try {
				$key            = \Factova\Credentials\KeyProvider::from_wordpress()->key( 'production_disabled' );
				self::$copy_key = array( substr( hash( 'sha256', 'key-id|' . $key ), 0, 16 ), $key );
			} catch ( \Throwable $e ) {
				unset( $e );
				self::$copy_key = array();
			}
		}
		return self::$copy_key;
	}

	/**
	 * Signature of «production disabled» for an installation number, with the key of the plugin.
	 *
	 * @param string $installation_number Installation number.
	 */
	private static function copy_signature( string $installation_number ): ?string {
		$key = self::copy_key();
		return array() === $key || '' === $installation_number ? null : hash_hmac( 'sha256', "production_disabled\n" . $installation_number, $key[1] );
	}

	/**
	 * "This site is the real shop (migration)": the administrator confirmed the old site is out of
	 * service and proved control of the credential (re-uploaded certificate, checked by the caller).
	 *
	 * @param int $user_id User.
	 */
	public function resolve_as_shop( int $user_id ): void {
		$identity                = self::identity();
		$previous                = $identity['clone'] ?? null;
		$identity['fingerprint'] = $this->fingerprint();
		$identity['site_key']    = $this->site_key();
		unset( $identity['clone'] );
		update_option( Installer::INSTALLATION_OPTION, $identity, false );
		$this->resume_clone_pauses();
		$this->log->append( 'clone_resolved_shop', array( 'previous' => $previous ), $user_id );
	}

	/**
	 * "It is a copy (staging or development)": new installation number and chain, test environment,
	 * production certificate deleted, production sending disabled for ever on this installation.
	 *
	 * @param int $user_id User.
	 */
	public function resolve_as_copy( int $user_id ): void {
		$old = Installer::installation_number();
		Installer::mark_uninstalled();
		Installer::ensure_installation_identity();
		$identity                            = self::identity();
		$identity['fingerprint']             = $this->fingerprint();
		$identity['site_key']                = $this->site_key();
		$identity['production_disabled']     = true;
		$identity['production_disabled_sig'] = (string) self::copy_signature( (string) ( $identity['installation_number'] ?? '' ) );
		$identity['production_disabled_key'] = self::copy_key_id();
		update_option( Installer::INSTALLATION_OPTION, $identity, false );

		\Factova\Setup\ProductionLock::flush();
		Settings::update( array( 'environment' => 'test' ) );
		$credentials = new CredentialRepository( $this->db );
		$p           = $this->db->prefix();
		foreach ( $this->db->rows( "SELECT id FROM {$p}factova_credentials" ) as $row ) {
			$credentials->delete( (int) $row['id'] );
		}
		// The chains of the copied installation stay paused for ever: their queue belongs to the real shop.
		$this->log->append(
			'clone_resolved_copy',
			array(
				'previous_installation_number' => $old,
				'installation_number'          => Installer::installation_number(),
			),
			$user_id
		);
	}

	/**
	 * Resumes the chains paused because of the clone.
	 */
	private function resume_clone_pauses(): void {
		$state = new DispatchStateRepository( $this->db );
		foreach ( ( new ChainRepository( $this->db ) )->ids() as $chain_id ) {
			if ( DispatchStateRepository::PAUSE_CLONE === ( $state->get( $chain_id )['paused_reason'] ?? null ) ) {
				$state->resume( $chain_id );
			}
		}
	}

	/**
	 * The installation option.
	 *
	 * @return array<string, mixed>
	 */
	private static function identity(): array {
		$identity = get_option( Installer::INSTALLATION_OPTION, array() );
		return is_array( $identity ) ? $identity : array();
	}
}
