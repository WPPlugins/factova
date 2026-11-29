<?php
/**
 * Offline validator of tax identifiers.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\TaxId;

defined( 'ABSPATH' ) || exit;

/**
 * Validates DNI, NIE, CIF, K/L/M NIFs, EU VAT numbers and foreign identifiers without network
 * (ARCHITECTURE § 5.2). Pure PHP; a JavaScript mirror gives immediate feedback in the checkout, but
 * the server always decides.
 *
 * - DNI and NIE control letter: mod 23. CIF: the official control digit/letter.
 * - K, L and M: same letter as a DNI over the 7 digits [E: not in the AEAT documents downloaded].
 * - EU VAT numbers: structure per country from the AEAT validations document, note (1) [V].
 *   No check digits: a wrong rejection would block a real customer and VIES (optional) or the AEAT
 *   catch the rest.
 *
 * @since 0.1.0
 */
final class Validator {

	/**
	 * DNI/NIE control letters.
	 */
	private const LETTERS = 'TRWAGMYFPDXBNJZSQVHLCKE';

	/**
	 * Structure of the EU VAT numbers (prefix => regex of the number), validations note (1) [V].
	 */
	private const EU_VAT = array(
		'DE' => '\d{9}',
		'AT' => '[A-Z0-9]{9}',
		'BE' => '\d{10}',
		'CY' => '[A-Z0-9]{9}',
		'CZ' => '\d{8,10}',
		'HR' => '\d{11}',
		'DK' => '\d{8}',
		'SK' => '\d{10}',
		'SI' => '\d{8}',
		'EE' => '\d{9}',
		'FI' => '\d{8}',
		'FR' => '[A-Z0-9]{11}',
		'EL' => '\d{9}',
		'XI' => '([A-Z0-9]{5}|[A-Z0-9]{9}|[A-Z0-9]{12})',
		'NL' => '[A-Z0-9]{12}',
		'HU' => '\d{8}',
		'IT' => '\d{11}',
		'IE' => '[A-Z0-9]{8,9}',
		'LV' => '\d{11}',
		'LT' => '(\d{9}|\d{12})',
		'LU' => '\d{8}',
		'MT' => '\d{8}',
		'PL' => '\d{10}',
		'PT' => '\d{9}',
		'SE' => '\d{12}',
		'BG' => '\d{9,10}',
		'RO' => '[1-9]\d{1,9}',
	);

	/**
	 * Uppercase, without spaces, dots, hyphens or slashes.
	 *
	 * @param string $raw Value as typed.
	 */
	public static function normalize( string $raw ): string {
		return strtoupper( (string) preg_replace( '/[\s.\-\/]+/', '', $raw ) );
	}

	/**
	 * Validates an identifier.
	 *
	 * @param string $raw             Value as typed.
	 * @param string $billing_country ISO code of the billing country ('' if unknown).
	 */
	public function validate( string $raw, string $billing_country = 'ES' ): TaxIdResult {
		$value   = self::normalize( $raw );
		$country = strtoupper( trim( $billing_country ) );

		if ( '' === $value ) {
			return new TaxIdResult( TaxIdResult::KIND_INVALID, $value, null, 'empty' );
		}

		// A Spanish NIF, optionally with the ES prefix of the VAT number.
		$spanish = str_starts_with( $value, 'ES' ) && 11 === strlen( $value ) ? substr( $value, 2 ) : $value;
		$kind    = self::spanish_kind( $spanish );
		if ( null !== $kind ) {
			return new TaxIdResult( $kind, $spanish );
		}
		if ( 'ES' === $country || '' === $country ) {
			return new TaxIdResult( TaxIdResult::KIND_INVALID, $value, null, 'spanish_nif' );
		}

		// EU VAT number with its prefix (accept the number without prefix when the country is known).
		$prefix = 'GR' === $country ? 'EL' : $country;
		if ( isset( self::EU_VAT[ $prefix ] ) && ! str_starts_with( $value, $prefix ) && ! preg_match( '/^[A-Z]{2}/', $value ) ) {
			$value = $prefix . $value;
		}
		$value_prefix = substr( $value, 0, 2 );
		if ( isset( self::EU_VAT[ $value_prefix ] ) ) {
			if ( preg_match( '/^' . self::EU_VAT[ $value_prefix ] . '$/', substr( $value, 2 ) ) ) {
				return new TaxIdResult( TaxIdResult::KIND_EU_VAT, $value );
			}
			return new TaxIdResult( TaxIdResult::KIND_INVALID, $value, null, 'eu_vat_structure' );
		}

		// Outside the EU: accepted as a foreign identifier (max. 20 characters, XSD TextMax20).
		if ( preg_match( '/^[A-Z]{2}$/', $country ) && preg_match( '/^[A-Z0-9]{1,20}$/', $value ) ) {
			return new TaxIdResult( TaxIdResult::KIND_FOREIGN, $value, $country );
		}
		return new TaxIdResult( TaxIdResult::KIND_INVALID, $value, null, 'foreign_format' );
	}

	/**
	 * Kind of a Spanish NIF, or null when it is not a valid one.
	 *
	 * @param string $nif Normalised value.
	 */
	public static function spanish_kind( string $nif ): ?string {
		if ( preg_match( '/^(\d{8})([A-Z])$/', $nif, $m ) ) {
			return self::LETTERS[ (int) $m[1] % 23 ] === $m[2] ? TaxIdResult::KIND_DNI : null;
		}
		if ( preg_match( '/^([XYZ])(\d{7})([A-Z])$/', $nif, $m ) ) {
			$number = (int) ( strpos( 'XYZ', $m[1] ) . $m[2] );
			return self::LETTERS[ $number % 23 ] === $m[3] ? TaxIdResult::KIND_NIE : null;
		}
		if ( preg_match( '/^([KLM])(\d{7})([A-Z])$/', $nif, $m ) ) {
			return self::LETTERS[ (int) $m[2] % 23 ] === $m[3] ? TaxIdResult::KIND_KLM : null;
		}
		if ( preg_match( '/^([ABCDEFGHJNPQRSUVW])(\d{7})([0-9A-J])$/', $nif, $m ) ) {
			return self::cif_control_ok( $m[1], $m[2], $m[3] ) ? TaxIdResult::KIND_CIF : null;
		}
		return null;
	}

	/**
	 * CIF control character.
	 *
	 * @param string $letter  Entity letter.
	 * @param string $digits  Seven digits.
	 * @param string $control Control character.
	 */
	private static function cif_control_ok( string $letter, string $digits, string $control ): bool {
		$sum = 0;
		for ( $i = 0; $i < 7; $i++ ) {
			$n = (int) $digits[ $i ];
			if ( 0 === $i % 2 ) {
				$n   *= 2;
				$sum += intdiv( $n, 10 ) + $n % 10;
			} else {
				$sum += $n;
			}
		}
		$check        = ( 10 - $sum % 10 ) % 10;
		$check_letter = 'JABCDEFGHI'[ $check ];

		if ( str_contains( 'ABEH', $letter ) ) {
			return (string) $check === $control;
		}
		if ( str_contains( 'NPQRSW', $letter ) ) {
			return $check_letter === $control;
		}
		return (string) $check === $control || $check_letter === $control;
	}
}
