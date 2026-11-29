<?php
/**
 * Versioned fiscal mapping.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Tax;

use Factova\Fiscal\Codes\Exemption;
use Factova\Fiscal\Codes\Qualification;
use Factova\Fiscal\Codes\RegimeKey;
use Factova\Fiscal\Codes\Tax;
use Factova\Integrity\EventLog;

defined( 'ABSPATH' ) || exit;

/**
 * `factova_tax_map` (not autoloaded): one row per WooCommerce tax rate and per tax-free scenario.
 * Every change raises the version and is written to `factova_events` (ARCHITECTURE § 4.6).
 *
 * @since 0.3.0
 */
final class MappingRepository {

	public const OPTION = 'factova_tax_map';

	public const SCENARIO_EXPORT       = 'export';
	public const SCENARIO_INTRA_EU_B2B = 'intra_eu_b2b';
	public const SCENARIO_NO_TAX       = 'no_tax';

	/**
	 * Services and products without shipping sold without VAT to a business of another EU country with
	 * a confirmed EU VAT number (0.2.8, AUDITORIA-0.2.8-B B-A1): not an intra-Community supply of goods.
	 */
	public const SCENARIO_INTRA_EU_B2B_SERVICES = 'intra_eu_b2b_services';

	/**
	 * Sales without VAT to a consumer of another EU country declared in the OSS (0.2.8, B-M1).
	 */
	public const SCENARIO_EU_CONSUMER_OSS = 'eu_consumer_oss';

	/**
	 * Constructor.
	 *
	 * @param EventLog|null $events Event log (null in contexts without it).
	 */
	public function __construct( private ?EventLog $events = null ) {
	}

	/**
	 * Mapping of a WooCommerce tax rate.
	 *
	 * @param int $rate_id Rate id.
	 */
	public function for_rate( int $rate_id ): ?TaxMapping {
		$data = $this->load()['rates'][ $rate_id ] ?? null;
		return is_array( $data ) ? TaxMapping::from_array( $data ) : null;
	}

	/**
	 * Mapping of a tax-free scenario.
	 *
	 * @param string $scenario SCENARIO_* constant.
	 */
	public function for_scenario( string $scenario ): ?TaxMapping {
		$data = $this->load()['scenarios'][ $scenario ] ?? null;
		return is_array( $data ) ? TaxMapping::from_array( $data ) : null;
	}

	/**
	 * Saves the mapping of a rate.
	 *
	 * @param int        $rate_id Rate id.
	 * @param TaxMapping $mapping Mapping.
	 * @param int        $user_id Who.
	 */
	public function save_rate( int $rate_id, TaxMapping $mapping, int $user_id ): void {
		$this->save( 'rates', (string) $rate_id, $mapping, $user_id );
	}

	/**
	 * Saves the mapping of a scenario.
	 *
	 * @param string     $scenario Scenario.
	 * @param TaxMapping $mapping  Mapping.
	 * @param int        $user_id  Who.
	 */
	public function save_scenario( string $scenario, TaxMapping $mapping, int $user_id ): void {
		$this->save( 'scenarios', $scenario, $mapping, $user_id );
	}

	/**
	 * Removes the mapping of an optional scenario (0.2.8: «I do not use the OSS»), logged like a change.
	 * Nothing happens when it has none.
	 *
	 * @param string $scenario Scenario.
	 * @param int    $user_id  Who.
	 */
	public function clear_scenario( string $scenario, int $user_id ): void {
		$map = $this->load();
		if ( ! isset( $map['scenarios'][ $scenario ] ) ) {
			return;
		}
		unset( $map['scenarios'][ $scenario ] );
		$map['version'] = (int) $map['version'] + 1;
		update_option( self::OPTION, $map, false );
		$this->events?->append(
			'tax_mapping_changed',
			array(
				'version' => $map['version'],
				'group'   => 'scenarios',
				'key'     => $scenario,
				'mapping' => null,
			),
			$user_id > 0 ? $user_id : null
		);
	}

	/**
	 * Proposed (not reviewed) defaults: Spanish IVA rates at 21/10/4 % → 01 general, S1; scenarios:
	 * export → 02 + E2; intra-EU B2B goods → 01 + E5; intra-EU B2B services → 01 + N2 (0.2.8, B-A1).
	 * Nothing for «other sales without tax» nor for the OSS consumer (optional). The merchant must
	 * review each one [ASESOR].
	 *
	 * @param array<int, int> $rates Rate id => hundredths of a percent.
	 * @return array{rates: array<int, TaxMapping>, scenarios: array<string, TaxMapping>}
	 */
	public static function proposals( array $rates ): array {
		$out = array(
			'rates'     => array(),
			'scenarios' => array(
				self::SCENARIO_EXPORT                => new TaxMapping( Tax::IVA, RegimeKey::EXPORT, null, Exemption::E2 ),
				self::SCENARIO_INTRA_EU_B2B          => new TaxMapping( Tax::IVA, RegimeKey::GENERAL, null, Exemption::E5 ),
				self::SCENARIO_INTRA_EU_B2B_SERVICES => new TaxMapping( Tax::IVA, RegimeKey::GENERAL, Qualification::N2, null ),
			),
		);
		foreach ( $rates as $id => $hundredths ) {
			if ( in_array( $hundredths, array( 2100, 1000, 400 ), true ) ) {
				$out['rates'][ $id ] = new TaxMapping( Tax::IVA, RegimeKey::GENERAL, Qualification::S1, null );
			}
		}
		return $out;
	}

	/**
	 * Current version.
	 */
	public function version(): int {
		return (int) $this->load()['version'];
	}

	/**
	 * Stores one entry.
	 *
	 * @param string     $group   `rates` or `scenarios`.
	 * @param string     $key     Key.
	 * @param TaxMapping $mapping Mapping.
	 * @param int        $user_id Who.
	 */
	private function save( string $group, string $key, TaxMapping $mapping, int $user_id ): void {
		$map                   = $this->load();
		$map[ $group ][ $key ] = $mapping->to_array();
		$map['version']        = (int) $map['version'] + 1;
		if ( false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, $map, '', false );
		} else {
			update_option( self::OPTION, $map, false );
		}
		$this->events?->append(
			'tax_mapping_changed',
			array(
				'version' => $map['version'],
				'group'   => $group,
				'key'     => $key,
				'mapping' => $mapping->to_array(),
			),
			$user_id > 0 ? $user_id : null
		);
	}

	/**
	 * Stored map.
	 *
	 * @return array{version: int, rates: array<string, mixed>, scenarios: array<string, mixed>}
	 */
	private function load(): array {
		$map = get_option( self::OPTION, array() );
		$map = is_array( $map ) ? $map : array();
		return array(
			'version'   => (int) ( $map['version'] ?? 0 ),
			'rates'     => (array) ( $map['rates'] ?? array() ),
			'scenarios' => (array) ( $map['scenarios'] ?? array() ),
		);
	}
}
