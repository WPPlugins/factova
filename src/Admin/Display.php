<?php
/**
 * Formats for the screens: amounts, dates and environments as a Spanish merchant reads them.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * One format everywhere (UX-REVISION M8): «72,60 €», «14-11-2026 13:20» in the site time zone,
 * «Pruebas» instead of «test». Only for the screens, notes and emails: the records, the XML and the
 * PDF have their own formats and are not touched.
 *
 * @since 0.2.5
 */
final class Display {

	/**
	 * «1.234,50 €» from cents.
	 *
	 * @param int $cents Cents.
	 */
	public static function money( int $cents ): string {
		return ( $cents < 0 ? '-' : '' ) . number_format( abs( $cents ) / 100, 2, ',', '.' ) . ' €';
	}

	/**
	 * «14-11-2026 13:20» in the site time zone from a UTC «Y-m-d H:i:s».
	 *
	 * @param string $gmt UTC date and time.
	 */
	public static function local_datetime( string $gmt ): string {
		if ( '' === $gmt ) {
			return '';
		}
		try {
			$date = new \DateTimeImmutable( $gmt, new \DateTimeZone( 'UTC' ) );
		} catch ( \Exception $e ) {
			return $gmt;
		}
		return $date->setTimezone( wp_timezone() )->format( 'd-m-Y H:i' );
	}

	/**
	 * «14-11-2026» from «2026-11-14» (dates already in the issuer's time zone).
	 *
	 * @param string $ymd Date.
	 */
	public static function date( string $ymd ): string {
		return preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $ymd, $m ) ? $m[3] . '-' . $m[2] . '-' . $m[1] : $ymd;
	}

	/**
	 * «Pruebas» or «Producción».
	 *
	 * @param string $environment test|production.
	 */
	public static function environment( string $environment ): string {
		return 'production' === $environment ? __( 'Production', 'factova' ) : __( 'Test', 'factova' );
	}
}
