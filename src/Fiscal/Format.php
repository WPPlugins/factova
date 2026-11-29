<?php
/**
 * The single formatter shared by the hash, the XML and the QR.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal;

defined( 'ABSPATH' ) || exit;

/**
 * Converts value objects to the exact strings that go into the XML, the hash input and the QR URL.
 *
 * Critical rule (ARCHITECTURE § 3.4): the hash and the XML use this class and nothing else, so
 * that the string hashed is always the string sent.
 *
 * - Amounts: always two decimals with a dot ("12.30", "-0.40"). The AEAT treats "123.1" and
 *   "123.10" as the same value (hash spec v0.1.2 § 3 and web services spec § 6.8) [V]; one fixed
 *   representation avoids any doubt.
 * - Rates: minimal representation ("21", "5.2", "1.75"), like the official examples ("4", "21").
 * - Dates: DD-MM-AAAA (XSD `fecha`) [V].
 * - FechaHoraHusoGenRegistro: ISO 8601 with offset, e.g. 2024-01-01T19:20:30+01:00 [V].
 *
 * @since 0.1.0
 */
final class Format {

	/**
	 * Amount as "1234.50".
	 *
	 * @param Money $money Amount.
	 */
	public static function amount( Money $money ): string {
		$cents = $money->cents();
		$abs   = abs( $cents );
		return ( $cents < 0 ? '-' : '' ) . intdiv( $abs, 100 ) . '.' . str_pad( (string) ( $abs % 100 ), 2, '0', STR_PAD_LEFT );
	}

	/**
	 * Rate as "21", "5.2" or "1.75".
	 *
	 * @param Rate $rate Rate.
	 */
	public static function rate( Rate $rate ): string {
		$hundredths = $rate->hundredths();
		$integer    = intdiv( $hundredths, 100 );
		$decimals   = $hundredths % 100;
		if ( 0 === $decimals ) {
			return (string) $integer;
		}
		return $integer . '.' . rtrim( str_pad( (string) $decimals, 2, '0', STR_PAD_LEFT ), '0' );
	}

	/**
	 * Date as DD-MM-AAAA.
	 *
	 * @param \DateTimeImmutable $date Date (the calendar day of this object is used as is).
	 */
	public static function date( \DateTimeImmutable $date ): string {
		return $date->format( 'd-m-Y' );
	}

	/**
	 * Date and time with offset, e.g. 2024-01-01T19:20:30+01:00.
	 *
	 * @param \DateTimeImmutable $date_time Moment in the issuer's time zone.
	 */
	public static function date_time( \DateTimeImmutable $date_time ): string {
		return $date_time->format( 'Y-m-d\TH:i:sP' );
	}

	/**
	 * Free text ready for the XML: removes characters not allowed in XML 1.0, collapses line
	 * breaks and tabs into spaces, trims (the AEAT trims too, web services spec § 6.7) [V] and
	 * truncates to the schema length in characters.
	 *
	 * @param string $text       Text.
	 * @param int    $max_length Maximum length of the XSD type.
	 */
	public static function text( string $text, int $max_length ): string {
		if ( ! mb_check_encoding( $text, 'UTF-8' ) ) {
			$text = (string) mb_convert_encoding( $text, 'UTF-8', 'UTF-8' );
		}
		$text = (string) preg_replace( '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text );
		$text = (string) preg_replace( '/[\t\r\n]+/u', ' ', $text );
		$text = trim( $text );
		if ( mb_strlen( $text, 'UTF-8' ) > $max_length ) {
			$text = rtrim( mb_substr( $text, 0, $max_length, 'UTF-8' ) );
		}
		return $text;
	}

	/**
	 * S/N flag.
	 *
	 * @param bool $value Value.
	 */
	public static function yes_no( bool $value ): string {
		return $value ? 'S' : 'N';
	}
}
