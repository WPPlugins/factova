<?php
/**
 * Series reference and number format.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Issuing;

use Factova\Fiscal\Environment;
use Factova\Fiscal\FiscalException;
use Factova\Fiscal\Records\InvoiceId;

defined( 'ABSPATH' ) || exit;

/**
 * A series (code, kind) and its number format with `{YYYY}`, `{YY}` and `{NUM:n}`
 * (ARCHITECTURE § 4.3). Test series always carry the `TEST-` prefix.
 *
 * @since 0.2.0
 */
final class SeriesRef {

	public const KIND_ORDINARY                 = 'ordinary';
	public const KIND_SIMPLIFIED               = 'simplified';
	public const KIND_RECTIFICATIVE            = 'rectificative';
	public const KIND_RECTIFICATIVE_SIMPLIFIED = 'rectificative_simplified';
	public const KIND_MANUAL                   = 'manual';

	/**
	 * Constructor.
	 *
	 * @param string $code   Code (A, S, R, RS, M…), up to 20 characters.
	 * @param string $kind   One of the KIND_* constants.
	 * @param string $format Format, e.g. `A{YYYY}-{NUM:6}`.
	 * @throws FiscalException When the format cannot produce a valid NumSerieFactura.
	 */
	public function __construct(
		public readonly string $code,
		public readonly string $kind,
		public readonly string $format
	) {
		if ( ! preg_match( '/^[A-Za-z0-9-]{1,20}$/', $code ) ) {
			throw new FiscalException( 'series_code', 'The series code admits 1-20 letters, digits or hyphens.' );
		}
		if ( 1 !== preg_match_all( '/\{NUM(?::(\d{1,2}))?\}/', $format ) ) {
			throw new FiscalException( 'series_format', 'The series format needs exactly one {NUM} or {NUM:n}.' );
		}
		// The longest number a series can reach must still fit (XSD 60 characters, validations 3.1.3.1).
		self::render_format( $format, Environment::TEST, 9999, 999999999999 );
	}

	/**
	 * NumSerieFactura for a year and a number.
	 *
	 * @param Environment $environment Environment.
	 * @param int         $year        Year of the issue date in the issuer's time zone.
	 * @param int         $number      Number.
	 */
	public function render( Environment $environment, int $year, int $number ): string {
		return self::render_format( $this->format, $environment, $year, $number );
	}

	/**
	 * Renders a format.
	 *
	 * @param string      $format      Format.
	 * @param Environment $environment Environment.
	 * @param int         $year        Year.
	 * @param int         $number      Number.
	 * @throws FiscalException When the result is not a valid NumSerieFactura.
	 */
	public static function render_format( string $format, Environment $environment, int $year, int $number ): string {
		$out = str_replace( array( '{YYYY}', '{YY}' ), array( sprintf( '%04d', $year ), substr( sprintf( '%04d', $year ), -2 ) ), $format );
		$out = (string) preg_replace_callback(
			'/\{NUM(?::(\d{1,2}))?\}/',
			static fn( array $m ): string => str_pad( (string) $number, (int) ( $m[1] ?? 1 ), '0', STR_PAD_LEFT ),
			$out
		);
		if ( Environment::TEST === $environment ) {
			$out = 'TEST-' . $out;
		}
		InvoiceId::assert_num_serie( $out );
		return $out;
	}
}
