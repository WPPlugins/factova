<?php
/**
 * Scope questions of the setup wizard.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Setup;

defined( 'ABSPATH' ) || exit;

/**
 * ARCHITECTURE § 7.2 step 2 (criterion 8.1.2): any "yes" stops the wizard. The RRSIF does not apply
 * to taxpayers of the SII (art. 3.3), to entities fully exempt from Corporate Income Tax (art. 3.1) nor
 * to taxpayers with a foral tax domicile (art. 1.3), and this version only computes IVA: IGIC and IPSI (Canary Islands, Ceuta
 * and Melilla) arrive in version 1.1 (DECISIONES 14-11-2026).
 *
 * @since 0.5.0
 */
final class Scope {

	public const SII       = 'sii';
	public const FORAL     = 'foral';
	public const IGIC_IPSI = 'igic_ipsi';
	public const IS_EXEMPT = 'is_exempt';

	/**
	 * Questions, in order.
	 *
	 * @return array<string, array{question: string, blocked: string}>
	 */
	public static function questions(): array {
		return array(
			self::SII       => array(
				'question' => __( 'Do you keep your VAT books through the Immediate Supply of Information (SII)?', 'factova' ),
				'blocked'  => __( 'Taxpayers of the SII are outside the scope of VERI*FACTU (art. 3.3 of the regulation approved by Royal Decree 1007/2023). Factova must not be used to issue your invoices.', 'factova' ),
			),
			self::FORAL     => array(
				'question' => __( 'Is your tax domicile in the Basque Country or Navarre (foral tax administrations)?', 'factova' ),
				'blocked'  => __( 'The regulation only applies to taxpayers with their tax domicile in the common territory (art. 1.3 of the regulation approved by Royal Decree 1007/2023); the foral territories have their own systems. Factova must not be used.', 'factova' ),
			),
			self::IGIC_IPSI => array(
				'question' => __( 'Do you sell from the Canary Islands, Ceuta or Melilla (IGIC or IPSI instead of VAT)?', 'factova' ),
				'blocked'  => __( 'IGIC and IPSI are not supported yet: they will be included in Factova 1.1. Until then, Factova cannot issue your invoices.', 'factova' ),
			),
			self::IS_EXEMPT => array(
				'question' => __( 'Are you an entity fully exempt from Corporate Income Tax (art. 9.1 of Law 27/2014)?', 'factova' ),
				'blocked'  => __( 'Entities fully exempt from Corporate Income Tax are outside the scope of the regulation (art. 3.1 of the regulation approved by Royal Decree 1007/2023). Check with your adviser before using a billing system.', 'factova' ),
			),
		);
	}

	/**
	 * Messages of the answers that block. An unanswered question also blocks.
	 *
	 * @param array<string, mixed> $answers Question => bool.
	 * @return array<string, string> Question => message.
	 */
	public static function blocks( array $answers ): array {
		$out = array();
		foreach ( self::questions() as $key => $question ) {
			$value = $answers[ $key ] ?? null;
			if ( true === $value || 'yes' === $value ) {
				$out[ $key ] = $question['blocked'];
			} elseif ( false !== $value && 'no' !== $value ) {
				$out[ $key ] = __( 'Answer this question to continue.', 'factova' );
			}
		}
		return $out;
	}

	/**
	 * Normalised answers.
	 *
	 * @param array<string, mixed> $answers Raw answers.
	 * @return array<string, bool|null>
	 */
	public static function normalize( array $answers ): array {
		$out = array();
		foreach ( array_keys( self::questions() ) as $key ) {
			$value       = $answers[ $key ] ?? null;
			$out[ $key ] = match ( true ) {
				true === $value, 'yes' === $value => true,
				false === $value, 'no' === $value => false,
				default => null,
			};
		}
		return $out;
	}
}
