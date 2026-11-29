<?php
/**
 * Explicit consent of the setup wizard.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Setup;

use Factova\Fiscal\Environment;
use Factova\Integrity\EventLog;
use Factova\Persistence\ChainRepository;
use Factova\Persistence\Connection;
use Factova\Persistence\DispatchStateRepository;
use Factova\Queue\OptionConsentGate;
use Factova\Transport\Endpoints;

defined( 'ABSPATH' ) || exit;

/**
 * ARCHITECTURE § 7.2 step 7: three separate boxes, unticked by default. Stored in `factova_events`
 * (user, date, plugin version, environment and SHA-256 of the exact text shown) and in the
 * `factova_consent` option read by the dispatcher. If the texts change in a later version, the
 * stored hash no longer matches and the wizard asks again before sending.
 *
 * @since 0.5.0
 */
final class Consent {

	public const SENDING  = 'sending';
	public const MODALITY = 'modality';
	public const ADVISER  = 'adviser';

	/**
	 * Constructor.
	 *
	 * @param Connection $db  Connection.
	 * @param EventLog   $log Event log.
	 */
	public function __construct( private Connection $db, private EventLog $log ) {
	}

	/**
	 * Texts of the three boxes for an environment.
	 *
	 * @param Environment $environment Environment.
	 * @return array<string, string>
	 */
	public static function texts( Environment $environment ): array {
		$endpoint = Environment::PRODUCTION === $environment ? Endpoints::PRODUCTION : Endpoints::TEST;
		return array(
			/* translators: %s: URL of the AEAT web service. */
			self::SENDING  => sprintf( __( 'I authorise Factova to send to the AEAT (%s) the billing records of every invoice this shop issues: issuer and customer data, amounts, taxes and fingerprint. Sending is automatic and continuous.', 'factova' ), $endpoint ),
			self::MODALITY => __( 'I understand that Factova only works in the VERI*FACTU mode and that this mode is kept at least until the end of the calendar year of the first submission.', 'factova' ),
			self::ADVISER  => __( 'I have reviewed my tax configuration with my adviser; the tax configuration is my responsibility.', 'factova' ),
		);
	}

	/**
	 * Version of the consent texts. Raise it when their meaning changes: every shop is then asked to
	 * accept again (motive `consent_outdated`, notice and email alert). A new translation or a typo fix
	 * does not change it (AUDITORIA R3).
	 */
	public const TEXT_VERSION = 1;

	/**
	 * The original (msgid) texts, never translated: the consent is bound to these and to the version.
	 * Must be the same strings passed to __() in texts() (checked by a test).
	 */
	public const SOURCE = array(
		self::SENDING  => 'I authorise Factova to send to the AEAT (%s) the billing records of every invoice this shop issues: issuer and customer data, amounts, taxes and fingerprint. Sending is automatic and continuous.',
		self::MODALITY => 'I understand that Factova only works in the VERI*FACTU mode and that this mode is kept at least until the end of the calendar year of the first submission.',
		self::ADVISER  => 'I have reviewed my tax configuration with my adviser; the tax configuration is my responsibility.',
	);

	/**
	 * Hash the consent is bound to: version, environment, endpoint and original texts.
	 *
	 * @param Environment $environment Environment.
	 */
	public static function current_hash( Environment $environment ): string {
		$endpoint = Environment::PRODUCTION === $environment ? Endpoints::PRODUCTION : Endpoints::TEST;
		return hash( 'sha256', (string) wp_json_encode( array( self::TEXT_VERSION, $environment->value, $endpoint, self::SOURCE ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
	}

	/**
	 * State of the stored consent for an environment: `none` (never given, withdrawn or for another
	 * environment), `outdated` (given for an older version of the texts) or `current`.
	 *
	 * @param Environment $environment Environment.
	 */
	public static function state( Environment $environment ): string {
		$consent = self::current();
		if ( null === $consent || ( $consent['environment'] ?? '' ) !== $environment->value ) {
			return 'none';
		}
		return hash_equals( self::current_hash( $environment ), (string) ( $consent['text_hash'] ?? '' ) ) ? 'current' : 'outdated';
	}

	/**
	 * Records the consent. Every box must be ticked.
	 *
	 * @param int                 $user_id     User.
	 * @param Environment         $environment Environment.
	 * @param array<string, bool> $boxes       Box => ticked.
	 * @param string              $shown_hash  Hash of the texts the browser showed.
	 * @throws \InvalidArgumentException When a box is missing or the texts changed.
	 */
	public function give( int $user_id, Environment $environment, array $boxes, string $shown_hash ): void {
		$texts = self::texts( $environment );
		foreach ( array_keys( $texts ) as $box ) {
			if ( true !== ( $boxes[ $box ] ?? false ) ) {
				throw new \InvalidArgumentException( 'missing_box' );
			}
		}
		if ( ! hash_equals( self::current_hash( $environment ), $shown_hash ) ) {
			throw new \InvalidArgumentException( 'texts_changed' );
		}
		$record = array(
			self::SENDING  => true,
			'text_hash'    => self::current_hash( $environment ),
			'text_version' => self::TEXT_VERSION,
			'version'      => FACTOVA_VERSION,
			'environment'  => $environment->value,
			'user_id'      => $user_id,
			'given_at_gmt' => gmdate( 'Y-m-d H:i:s' ),
			'boxes'        => array_keys( $texts ),
			'locale'       => determine_locale(),
		);
		update_option( OptionConsentGate::OPTION, $record, false );
		$this->log->append(
			'consent_given',
			array(
				'text_hash'   => $record['text_hash'],
				'version'     => FACTOVA_VERSION,
				'environment' => $environment->value,
				'locale'      => $record['locale'],
				'texts'       => $texts,
			),
			$user_id
		);
		$state = new DispatchStateRepository( $this->db );
		foreach ( ( new ChainRepository( $this->db ) )->ids() as $chain_id ) {
			if ( DispatchStateRepository::PAUSE_CONSENT === ( $state->get( $chain_id )['paused_reason'] ?? null ) ) {
				$state->resume( $chain_id );
			}
		}
	}

	/**
	 * Current consent, or null.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function current(): ?array {
		$consent = get_option( OptionConsentGate::OPTION, array() );
		return is_array( $consent ) && true === ( $consent[ self::SENDING ] ?? false ) ? $consent : null;
	}

	/**
	 * What the screens show of the stored consent (0.2.8): when, for which environment and which
	 * version of the texts. Null without consent.
	 *
	 * @return array{given_at_gmt: string, environment: string, text_version: int, version: string}|null
	 */
	public static function given(): ?array {
		$consent = self::current();
		if ( null === $consent ) {
			return null;
		}
		return array(
			'given_at_gmt' => (string) ( $consent['given_at_gmt'] ?? '' ),
			'environment'  => (string) ( $consent['environment'] ?? '' ),
			'text_version' => (int) ( $consent['text_version'] ?? 0 ),
			'version'      => (string) ( $consent['version'] ?? '' ),
		);
	}

	/**
	 * Whether the stored consent covers the current texts for an environment.
	 *
	 * @param Environment $environment Environment.
	 */
	public static function is_current( Environment $environment ): bool {
		return 'current' === self::state( $environment );
	}


	/**
	 * Withdraws the consent: pauses sending **and issuing** (in VERI*FACTU a system that issues without
	 * sending is not compliant).
	 *
	 * @param int $user_id User.
	 */
	public function withdraw( int $user_id ): void {
		update_option(
			OptionConsentGate::OPTION,
			array(
				self::SENDING       => false,
				'withdrawn_at_gmt'  => gmdate( 'Y-m-d H:i:s' ),
				'withdrawn_by_user' => $user_id,
			),
			false
		);
		\Factova\Core\Settings::update( array( 'issuing_enabled' => false ) );
		$state = new DispatchStateRepository( $this->db );
		foreach ( ( new ChainRepository( $this->db ) )->ids() as $chain_id ) {
			$state->pause( $chain_id, DispatchStateRepository::PAUSE_CONSENT );
		}
		$this->log->append( 'consent_withdrawn', array( 'version' => FACTOVA_VERSION ), $user_id );
	}
}
