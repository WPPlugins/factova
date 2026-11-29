<?php
/**
 * Tax-free scenarios of the tax mapping: which codes each one admits and what is recommended.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Tax;

use Factova\Fiscal\Codes\Exemption;
use Factova\Fiscal\Codes\Qualification;
use Factova\Fiscal\Codes\RegimeKey;
use Factova\Fiscal\Codes\Tax;

defined( 'ABSPATH' ) || exit;

/**
 * Lite 0.2.8 (AUDITORIA-0.2.8-B B-A1, B-M1 and B-B4). One place for the rules of the mapping, used by
 * the server when it saves (`SetupService::save_fiscal()`), when it issues (`DraftBuilder`) and by the
 * screen (REST `mapping()` / `codes()`), so the screen never offers what the server rejects:
 *
 * - every row is IVA: regime keys of list L8A and exemptions E1-E6 (E7/E8 are IGIC only);
 * - a WooCommerce tax rate never admits E2 nor E5 (RB-M1): export and intra-Community supply are
 *   decided per order by the scenarios;
 * - `intra_eu_b2b` (goods shipped to a business of another EU country): the only one that admits E5
 *   (art. 25 LIVA, supplies of goods);
 * - `intra_eu_b2b_services` (services and products without shipping to that business): not subject
 *   by place-of-supply rules, N2 (art. 69.Uno.1º LIVA) recommended; never E5;
 * - `eu_consumer_oss` (sale without VAT to a consumer of another EU country declared in the OSS):
 *   optional, only 17 + N2; without it those orders are held;
 * - `export` (outside the EU, and goods to the Canary Islands, Ceuta and Melilla): 02 + E2
 *   recommended; never E5;
 * - `no_tax` (other sales without tax, customers in Spain): never E5 and never regime 17 (OSS), so a
 *   Spanish sale at 0 % is never declared as an OSS sale.
 *
 * The recommendation is shown, never applied for the merchant [ASESOR].
 *
 * @since 0.2.8
 */
final class Scenarios {

	/**
	 * Scenarios in the order of the screen.
	 */
	public const ALL = array(
		MappingRepository::SCENARIO_INTRA_EU_B2B,
		MappingRepository::SCENARIO_INTRA_EU_B2B_SERVICES,
		MappingRepository::SCENARIO_EU_CONSUMER_OSS,
		MappingRepository::SCENARIO_EXPORT,
		MappingRepository::SCENARIO_NO_TAX,
	);

	/**
	 * Scenarios the merchant may leave without a mapping (their orders are held).
	 */
	public const OPTIONAL = array( MappingRepository::SCENARIO_EU_CONSUMER_OSS );

	/**
	 * Codes a row admits (strings, as the screen shows them).
	 *
	 * @param string|null $scenario Scenario, or null for a WooCommerce tax rate.
	 * @return array{regimes: list<string>, qualifications: list<string>, exemptions: list<string>}
	 */
	public static function allowed( ?string $scenario ): array {
		$regimes        = array_map( static fn( RegimeKey $c ): string => $c->value, RegimeKey::for_iva() );
		$exemptions     = array_map( static fn( Exemption $c ): string => $c->value, Exemption::for_iva() );
		$qualifications = null === $scenario
			? array_map( static fn( Qualification $c ): string => $c->value, Qualification::cases() )
			: array( Qualification::N1->value, Qualification::N2->value );
		if ( null === $scenario ) {
			// AUDITORIA-0.2.8-B RB-M1: E2 (export) and E5 (intra-Community supply) depend on the customer
			// and on what is sold (VIES, goods or services, destination): only the scenarios decide them,
			// never a WooCommerce tax rate (for example an «EU zero rate»).
			return array(
				'regimes'        => $regimes,
				'qualifications' => $qualifications,
				'exemptions'     => array_values( array_diff( $exemptions, array( Exemption::E2->value, Exemption::E5->value ) ) ),
			);
		}
		$not_e5 = array_values( array_diff( $exemptions, array( Exemption::E5->value ) ) );
		switch ( $scenario ) {
			case MappingRepository::SCENARIO_INTRA_EU_B2B:
				break;
			case MappingRepository::SCENARIO_EU_CONSUMER_OSS:
				$regimes        = array( RegimeKey::OSS_IOSS->value );
				$qualifications = array( Qualification::N2->value );
				$exemptions     = array();
				break;
			case MappingRepository::SCENARIO_NO_TAX:
				$regimes    = array_values( array_diff( $regimes, array( RegimeKey::OSS_IOSS->value ) ) );
				$exemptions = $not_e5;
				break;
			default:
				$exemptions = $not_e5;
		}
		return array(
			'regimes'        => array_values( $regimes ),
			'qualifications' => array_values( $qualifications ),
			'exemptions'     => array_values( $exemptions ),
		);
	}

	/**
	 * Whether a mapping is admitted for a row (IVA rules of B-B4 and the scenario rules).
	 *
	 * @param string|null $scenario Scenario, or null for a WooCommerce tax rate.
	 * @param TaxMapping  $mapping  Mapping.
	 */
	public static function admits( ?string $scenario, TaxMapping $mapping ): bool {
		if ( null !== $scenario && ! in_array( $scenario, self::ALL, true ) ) {
			return false;
		}
		if ( Tax::IVA !== $mapping->tax ) {
			// Only scenarios are always IVA; a rate keeps the free choice it had (only the IVA lists are checked).
			return null === $scenario;
		}
		$allowed = self::allowed( $scenario );
		if ( ! in_array( $mapping->regime->value, $allowed['regimes'], true ) ) {
			return false;
		}
		if ( null !== $mapping->exemption ) {
			return in_array( $mapping->exemption->value, $allowed['exemptions'], true );
		}
		return null !== $mapping->qualification && in_array( $mapping->qualification->value, $allowed['qualifications'], true );
	}

	/**
	 * Why a saved mapping is not admitted any more for its row, in plain words (AUDITORIA-0.2.8-B RB-B1),
	 * or '' when it is admitted. Shown in the tax mapping next to the saved value.
	 *
	 * @param string|null $scenario Scenario, or null for a WooCommerce tax rate.
	 * @param TaxMapping  $mapping  Saved mapping.
	 */
	public static function problem( ?string $scenario, TaxMapping $mapping ): string {
		if ( self::admits( $scenario, $mapping ) ) {
			return '';
		}
		$exemption = $mapping->exemption?->value;
		if ( null === $scenario && in_array( $exemption, array( Exemption::E2->value, Exemption::E5->value ), true ) ) {
			return __( 'E2 (export) and E5 (intra-Community supply) are not chosen in a tax rate: Factova decides them for each order in the rows of sales without tax (it checks the VIES number, goods or services and the destination). Map this rate to what applies to sales in Spain, or delete the rate in WooCommerce if it is only an «EU zero rate».', 'factova' );
		}
		if ( Exemption::E5->value === $exemption ) {
			return __( 'E5 is only for goods shipped to a business of another EU country (first row). Choose another code for this row.', 'factova' );
		}
		if ( RegimeKey::OSS_IOSS === $mapping->regime && MappingRepository::SCENARIO_NO_TAX === $scenario ) {
			return __( 'Regime key 17 (OSS) is not for sales in Spain: sales to consumers of other EU countries declared in the OSS have their own row. Choose the regime and the reason without tax of your sales in Spain.', 'factova' );
		}
		if ( MappingRepository::SCENARIO_EU_CONSUMER_OSS === $scenario ) {
			return __( 'This row only admits 17 + N2, or «Not used».', 'factova' );
		}
		if ( null !== $exemption && ! in_array( $exemption, array_map( static fn( Exemption $c ): string => $c->value, Exemption::for_iva() ), true ) ) {
			return __( 'E7 and E8 are only for the IGIC of the Canary Islands, not for VAT.', 'factova' );
		}
		return __( 'The saved code is not valid for this row. Choose one of the list.', 'factova' );
	}

	/**
	 * Recommended mapping of a row for a usual shop (shown, never imposed).
	 *
	 * @param string|null $scenario      Scenario, or null for a WooCommerce tax rate.
	 * @param int         $rate_hundreds Rate of a tax rate row in hundredths of a percent.
	 * @return array{clave_regimen: string, choice: string}|null `choice` is `Q:<qualification>` or `E:<exemption>`.
	 */
	public static function recommended( ?string $scenario, int $rate_hundreds = 0 ): ?array {
		if ( null === $scenario ) {
			return $rate_hundreds > 0 ? self::pair( RegimeKey::GENERAL, 'Q:' . Qualification::S1->value ) : null;
		}
		return match ( $scenario ) {
			MappingRepository::SCENARIO_EXPORT                => self::pair( RegimeKey::EXPORT, 'E:' . Exemption::E2->value ),
			MappingRepository::SCENARIO_INTRA_EU_B2B          => self::pair( RegimeKey::GENERAL, 'E:' . Exemption::E5->value ),
			MappingRepository::SCENARIO_INTRA_EU_B2B_SERVICES => self::pair( RegimeKey::GENERAL, 'Q:' . Qualification::N2->value ),
			MappingRepository::SCENARIO_EU_CONSUMER_OSS       => self::pair( RegimeKey::OSS_IOSS, 'Q:' . Qualification::N2->value ),
			default                                           => null,
		};
	}

	/**
	 * Recommendation as served.
	 *
	 * @param RegimeKey $regime Regime key.
	 * @param string    $choice Choice.
	 * @return array{clave_regimen: string, choice: string}
	 */
	private static function pair( RegimeKey $regime, string $choice ): array {
		return array(
			'clave_regimen' => $regime->value,
			'choice'        => $choice,
		);
	}
}
