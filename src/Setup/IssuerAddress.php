<?php
/**
 * Postal address of an issuer, by fields.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Setup;

defined( 'ABSPATH' ) || exit;

/**
 * One format everywhere (0.2.8): `factova_issuers.address` and the snapshot frozen with each invoice
 * hold the JSON `{line1, line2, postcode, city, province}` that the PDF prints
 * (AbstractTemplate::parties()). Free text saved by Factova ≤ 0.2.7 (the wizard used a textarea) is
 * read as `line1` and migrated by Migrations.
 *
 * The methods decode() and lines() are pure PHP (the PDF and the issuer use them); normalize() sanitises with
 * WordPress when it is loaded.
 *
 * @since 0.2.8
 */
final class IssuerAddress {

	/**
	 * Fields and their maximum length.
	 */
	public const FIELDS = array(
		'line1'    => 120,
		'line2'    => 120,
		'postcode' => 10,
		'city'     => 80,
		'province' => 80,
	);

	/**
	 * Empty address.
	 *
	 * @return array<string, string>
	 */
	public static function empty(): array {
		return array_map( static fn(): string => '', self::FIELDS );
	}

	/**
	 * Address from a stored value: the JSON by fields or, from older versions, free text (→ line1).
	 *
	 * @param string|null $stored Stored value.
	 * @return array<string, string>
	 */
	public static function decode( ?string $stored ): array {
		$stored = trim( (string) $stored );
		if ( '' === $stored ) {
			return self::empty();
		}
		$data = json_decode( $stored, true );
		if ( is_array( $data ) ) {
			return self::fields( $data );
		}
		// Free text of 0.2.7 or earlier: one line in line1; what does not fit goes on to line2.
		$text = self::flatten( $stored );
		return self::fields(
			array(
				'line1' => mb_substr( $text, 0, self::FIELDS['line1'] ),
				'line2' => trim( mb_substr( $text, self::FIELDS['line1'] ) ),
			)
		);
	}

	/**
	 * Whether a stored value is free text of an older version (it must be migrated).
	 *
	 * @param string|null $stored Stored value.
	 */
	public static function is_legacy( ?string $stored ): bool {
		$stored = trim( (string) $stored );
		return '' !== $stored && ! is_array( json_decode( $stored, true ) );
	}

	/**
	 * Clean address from the admin (array of fields, a JSON string or free text).
	 *
	 * @param mixed $input Input.
	 * @return array<string, string>
	 */
	public static function normalize( mixed $input ): array {
		if ( is_string( $input ) ) {
			return self::decode( $input );
		}
		return self::fields( is_array( $input ) ? $input : array() );
	}

	/**
	 * JSON to store ('' when every field is empty).
	 *
	 * @param array<string, string> $address Address.
	 */
	public static function encode( array $address ): string {
		$address = self::fields( $address );
		if ( '' === implode( '', $address ) ) {
			return '';
		}
		return (string) json_encode( $address, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure PHP, also used without WordPress.
	}

	/**
	 * Whether the address has what a complete invoice needs (street, postcode and city).
	 *
	 * @param array<string, string> $address Address.
	 */
	public static function is_complete( array $address ): bool {
		return '' !== ( $address['line1'] ?? '' ) && '' !== ( $address['postcode'] ?? '' ) && '' !== ( $address['city'] ?? '' );
	}

	/**
	 * Printed lines: line 1, line 2 and «postcode city (province)».
	 *
	 * @param array<string, string> $address Address.
	 * @return list<string>
	 */
	public static function lines( array $address ): array {
		$address = self::fields( $address );
		$lines   = array_values( array_filter( array( $address['line1'], $address['line2'] ), static fn( string $l ): bool => '' !== $l ) );
		$city    = trim( $address['postcode'] . ' ' . $address['city'] . ( '' === $address['province'] ? '' : ' (' . $address['province'] . ')' ) );
		if ( '' !== $city ) {
			$lines[] = $city;
		}
		return $lines;
	}

	/**
	 * Address of the shop in WooCommerce > Settings > General, proposed as the issuer's (the merchant
	 * must check it is the tax address).
	 *
	 * @return array<string, string>
	 */
	public static function store_default(): array {
		$country  = (string) get_option( 'woocommerce_default_country', '' );
		$parts    = explode( ':', $country, 2 );
		$state    = (string) ( $parts[1] ?? '' );
		$province = $state;
		if ( '' !== $state && function_exists( 'WC' ) ) {
			$states   = WC()->countries->get_states( $parts[0] );
			$province = is_array( $states ) && isset( $states[ $state ] ) ? html_entity_decode( (string) $states[ $state ], ENT_QUOTES, 'UTF-8' ) : $state;
		}
		return self::fields(
			array(
				'line1'    => (string) get_option( 'woocommerce_store_address', '' ),
				'line2'    => (string) get_option( 'woocommerce_store_address_2', '' ),
				'postcode' => (string) get_option( 'woocommerce_store_postcode', '' ),
				'city'     => (string) get_option( 'woocommerce_store_city', '' ),
				'province' => $province,
			)
		);
	}

	/**
	 * Known fields only, as clean single-line text within their length.
	 *
	 * @param array<mixed> $data Data.
	 * @return array<string, string>
	 */
	private static function fields( array $data ): array {
		$out = array();
		foreach ( self::FIELDS as $field => $max ) {
			$value = $data[ $field ] ?? '';
			$value = is_scalar( $value ) ? (string) $value : '';
			if ( function_exists( 'sanitize_text_field' ) ) {
				$value = sanitize_text_field( $value );
			}
			$out[ $field ] = mb_substr( self::flatten( $value ), 0, $max );
		}
		$out['postcode'] = strtoupper( $out['postcode'] );
		return $out;
	}

	/**
	 * One line: line breaks become «, » and spaces collapse.
	 *
	 * @param string $value Value.
	 */
	private static function flatten( string $value ): string {
		$value = (string) preg_replace( '/\s*[\r\n]+\s*/u', ', ', trim( $value ) );
		return trim( (string) preg_replace( '/\s+/u', ' ', $value ), " \t," );
	}
}
