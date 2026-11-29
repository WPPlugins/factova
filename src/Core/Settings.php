<?php
/**
 * Plugin settings.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Core;

defined( 'ABSPATH' ) || exit;

/**
 * `factova_settings` (not autoloaded). The setup wizard and the Settings screen (L8) write it; until
 * then issuing stays off (`issuing_enabled` = false) and orders are held as "setup incomplete".
 *
 * @since 0.3.0
 */
final class Settings {

	public const OPTION = 'factova_settings';

	/**
	 * Defaults.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'issuing_enabled' => false,
			'environment'     => 'test',
			'issue_statuses'  => array( 'processing', 'completed' ),
			'retail'          => false,
			// 0.2.8 (punto 17): whether this NIF also invoices from another shop or program (null: not answered).
			'other_systems'   => null,
			// 0.2.8: «Start invoicing from» (Y-m-d, site time zone); null: the day the setup ends.
			'issue_from'      => null,
			'description'     => 'Venta de bienes y servicios en tienda online',
			'series'          => array(
				'ordinary'                 => array( 'A', 'A{YYYY}-{NUM:6}' ),
				'simplified'               => array( 'S', 'S{YYYY}-{NUM:6}' ),
				'rectificative'            => array( 'R', 'R{YYYY}-{NUM:6}' ),
				'rectificative_simplified' => array( 'RS', 'RS{YYYY}-{NUM:6}' ),
				'manual'                   => array( 'M', 'M{YYYY}-{NUM:6}' ),
			),
			'pdf'             => array(
				'template' => 'classic',
				'accent'   => '#1d2327',
				'logo_id'  => 0,
				'footer'   => '',
			),
			'alerts'          => array(
				'enabled' => true,
				'emails'  => '',
			),
			'vies_enabled'    => false,
			'vies_exemption'  => false,
			'vies_requester'  => false,
			// IVA rate => surcharge rate, in hundredths of a percent (ARCHITECTURE § 4.5, configurable) [ASESOR].
			're_pairs'        => array(
				2100 => 520,
				1000 => 140,
				400  => 50,
			),
		);
	}

	/**
	 * All settings merged with the defaults.
	 *
	 * @return array<string, mixed>
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );
		$all    = array_replace( self::defaults(), is_array( $stored ) ? $stored : array() );
		// V-2: once in production, the effective environment is production even if the option was
		// edited or deleted by hand (Setup\ProductionLock; not on a copy resolved as such).
		if ( 'production' !== $all['environment'] && \Factova\Setup\ProductionLock::forced() ) {
			$all['environment'] = 'production';
		}
		return $all;
	}

	/**
	 * One setting.
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	public static function get( string $key ): mixed {
		return self::all()[ $key ] ?? null;
	}

	/**
	 * Updates some settings.
	 *
	 * @param array<string, mixed> $values Values.
	 */
	public static function update( array $values ): void {
		$stored = get_option( self::OPTION, array() );
		$merged = array_replace( is_array( $stored ) ? $stored : array(), $values );
		if ( false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, $merged, '', false );
			return;
		}
		update_option( self::OPTION, $merged, false );
	}

	/**
	 * F2 ceiling in cents, VAT included: 400 € or 3,000 € for retail sales (art. 4 RD 1619/2012).
	 */
	public static function f2_limit_cents(): int {
		return self::get( 'retail' ) ? \Factova\Fiscal\Rules\InvoiceTypeResolver::F2_RETAIL_LIMIT_CENTS : \Factova\Fiscal\Rules\InvoiceTypeResolver::F2_LIMIT_CENTS;
	}
}
