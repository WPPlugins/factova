<?php
/**
 * Rules that keep invoice numbers of different series from colliding.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Issuing;

defined( 'ABSPATH' ) || exit;

/**
 * AUDITORIA B2. A number is `format` with the year and the counter filled in. Two series can only
 * produce the same number if their formats render the same text, so:
 *
 * - the code is letters only (A-Z, 1-10) and different for every kind;
 * - the format starts with its own code followed by `{`, `-` or `/`;
 * - the format contains `{YYYY}` or `{YY}`: counters restart every year (AUDITORIA R4).
 *
 * Then the letters before the first non-letter of any number are exactly its code, and two different
 * codes never give the same number. It also forbids a leading `-` or `=` (spreadsheet formulas, L6).
 *
 * @since 0.6.0
 */
final class SeriesPolicy {

	/**
	 * Whether a code and format are valid on their own.
	 *
	 * @param string $code   Code.
	 * @param string $format Format.
	 */
	public static function valid( string $code, string $format ): bool {
		// AUDITORIA R4: the counter restarts every year, so the year must be part of the number.
		if ( ! preg_match( '/^[A-Z]{1,10}$/', $code ) || ! preg_match( '/^[A-Za-z0-9\-\/{}:]{1,40}$/', $format ) || ! str_contains( $format, '{NUM' ) || ( ! str_contains( $format, '{YYYY}' ) && ! str_contains( $format, '{YY}' ) ) ) {
			return false;
		}
		$next = substr( $format, strlen( $code ), 1 );
		return str_starts_with( $format, $code ) && in_array( $next, array( '{', '-', '/' ), true );
	}

	/**
	 * Default codes of the series (the ones another program with the same NIF is likely to use).
	 */
	public const DEFAULT_CODES = array( 'A', 'S', 'R', 'RS', 'M' );

	/**
	 * Whether no series uses a default code (0.2.8, punto 17: a NIF that also invoices from another
	 * shop or program).
	 *
	 * @param array<string, mixed> $series Series by kind (code, format).
	 */
	public static function own_prefixes( array $series ): bool {
		foreach ( $series as $pair ) {
			$code = strtoupper( (string) ( array_values( (array) $pair )[0] ?? '' ) );
			if ( in_array( $code, self::DEFAULT_CODES, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Problems of a complete configuration (kind => [code, format]).
	 *
	 * @param array<string, mixed> $series Series by kind.
	 * @return list<string> Kinds with problems.
	 */
	public static function problems( array $series ): array {
		$out   = array();
		$codes = array();
		foreach ( $series as $kind => $pair ) {
			$pair = array_values( (array) $pair );
			if ( 2 !== count( $pair ) || ! self::valid( (string) $pair[0], (string) $pair[1] ) ) {
				$out[] = (string) $kind;
				continue;
			}
			if ( isset( $codes[ $pair[0] ] ) || in_array( (string) $pair[0], self::reserved(), true ) ) {
				$out[] = (string) $kind;
			}
			$codes[ (string) $pair[0] ] = true;
		}
		return $out;
	}

	/**
	 * Series codes reserved by extensions (for example series by channel or by issuer): the
	 * settings of the Lite cannot use them.
	 *
	 * @return list<string>
	 */
	public static function reserved(): array {
		/**
		 * Filters the reserved series codes.
		 *
		 * @since 0.2.0
		 *
		 * @param string[] $codes Codes (letters only).
		 */
		$codes = apply_filters( 'factova_reserved_series_codes', array() );
		return array_values( array_filter( array_map( 'strval', (array) $codes ) ) );
	}

	/**
	 * Whether a series chosen by a filter may be used: valid, and its code is not the code of another
	 * kind in the configuration.
	 *
	 * @param SeriesRef            $ref    Series.
	 * @param array<string, mixed> $series Configured series by kind.
	 */
	public static function allowed( SeriesRef $ref, array $series ): bool {
		if ( ! self::valid( $ref->code, $ref->format ) ) {
			return false;
		}
		foreach ( $series as $kind => $pair ) {
			$pair = array_values( (array) $pair );
			if ( (string) $kind !== $ref->kind && (string) ( $pair[0] ?? '' ) === $ref->code ) {
				return false;
			}
		}
		return true;
	}
}
