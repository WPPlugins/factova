<?php
/**
 * RC2 block cipher (decryption only).
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Credentials\Pkcs12;

defined( 'ABSPATH' ) || exit;

/**
 * RFC 2268 RC2, used by old PKCS#12 files (pbeWithSHA1And40BitRC2-CBC). OpenSSL 3 only offers it
 * in the legacy provider, which PHP cannot load at runtime, so it is implemented here. Only
 * decryption: Factova never creates RC2 data.
 *
 * @since 0.2.0
 */
final class Rc2 {

	/**
	 * PITABLE of RFC 2268, § 2 (copied from the RFC text).
	 */
	private const PI = 'd978f9c419ddb5ed28e9fd794aa0d89dc67e37832b76538e624c6488448bfba2'
		. '179a59f587b34f1361456d8d09817d32bd8f40eb86b77b0bf09521225c6b4e82'
		. '54d66593ce60b21c7356c014a78cf1dc1275ca1f3bbee4d1423dd430a33cb626'
		. '6fbf0eda4669075727f21d9bbc944303f811c7f690ef3ee706c3d52fc8661ed7'
		. '08e8eade8052eef784aa72ac354d6a2a961ad2715a1549744b9fd05e0418a4ec'
		. 'c2e0416e0f51cbcc2491af50a1f47039997c3a8523b8b47afc02365b25559731'
		. '2d5dfa98e38a92ae05df2910676cbac9d300e6cfe19ea82c6316013f58e289a9'
		. '0d38341bab33ffb0bb480c5fb9b1cd2ec5f3db47e5a59c770aa62068fe7fc1ad';

	/**
	 * Expanded key.
	 *
	 * @var int[]
	 */
	private array $k = array();

	/**
	 * Constructor.
	 *
	 * @param string $key            Key bytes (1-128).
	 * @param int    $effective_bits Effective key bits (40 for RC2-40, 128 for RC2-128).
	 */
	public function __construct( string $key, int $effective_bits ) {
		$pi = self::pitable();
		$t  = strlen( $key );
		$l  = array_values( (array) unpack( 'C*', $key ) );
		for ( $i = $t; $i < 128; $i++ ) {
			$l[ $i ] = $pi[ ( $l[ $i - 1 ] + $l[ $i - $t ] ) & 0xff ];
		}
		$t8             = intdiv( $effective_bits + 7, 8 );
		$tm             = 0xff >> ( 8 * $t8 - $effective_bits );
		$l[ 128 - $t8 ] = $pi[ $l[ 128 - $t8 ] & $tm ];
		for ( $i = 127 - $t8; $i >= 0; $i-- ) {
			$l[ $i ] = $pi[ $l[ $i + 1 ] ^ $l[ $i + $t8 ] ];
		}
		for ( $i = 0; $i < 64; $i++ ) {
			$this->k[ $i ] = $l[ 2 * $i ] | ( $l[ 2 * $i + 1 ] << 8 );
		}
	}

	/**
	 * Decrypts one 8-byte block.
	 *
	 * @param string $block Block.
	 */
	public function decrypt_block( string $block ): string {
		$r = array_values( (array) unpack( 'v4', $block ) );
		$j = 63;
		$s = array( 1, 2, 3, 5 );

		$mix  = function () use ( &$r, &$j, $s ): void {
			for ( $i = 3; $i >= 0; $i-- ) {
				$r[ $i ] = ( ( $r[ $i ] >> $s[ $i ] ) | ( $r[ $i ] << ( 16 - $s[ $i ] ) ) ) & 0xffff;
				$r[ $i ] = ( $r[ $i ] - $this->k[ $j ] - ( $r[ ( $i + 3 ) % 4 ] & $r[ ( $i + 2 ) % 4 ] ) - ( ( ~ (int) $r[ ( $i + 3 ) % 4 ] ) & $r[ ( $i + 1 ) % 4 ] ) ) & 0xffff;
				--$j;
			}
		};
		$mash = function () use ( &$r ): void {
			for ( $i = 3; $i >= 0; $i-- ) {
				$r[ $i ] = ( $r[ $i ] - $this->k[ $r[ ( $i + 3 ) % 4 ] & 63 ] ) & 0xffff;
			}
		};

		for ( $n = 0; $n < 5; $n++ ) {
			$mix();
		}
		$mash();
		for ( $n = 0; $n < 6; $n++ ) {
			$mix();
		}
		$mash();
		for ( $n = 0; $n < 5; $n++ ) {
			$mix();
		}
		return pack( 'v4', $r[0], $r[1], $r[2], $r[3] );
	}

	/**
	 * CBC decryption without padding removal.
	 *
	 * @param string $data Ciphertext (multiple of 8).
	 * @param string $iv   IV (8 bytes).
	 * @throws Pkcs12Exception When the length is not a multiple of 8.
	 */
	public function decrypt_cbc( string $data, string $iv ): string {
		if ( 0 !== strlen( $data ) % 8 || 8 !== strlen( $iv ) ) {
			throw new Pkcs12Exception( Pkcs12Exception::MALFORMED, 'Invalid RC2-CBC input.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}
		$out  = '';
		$prev = $iv;
		foreach ( str_split( $data, 8 ) as $block ) {
			$out .= $this->decrypt_block( $block ) ^ $prev;
			$prev = $block;
		}
		return $out;
	}

	/**
	 * PITABLE as integers.
	 *
	 * @return int[]
	 */
	private static function pitable(): array {
		return array_values( (array) unpack( 'C*', (string) hex2bin( (string) preg_replace( '/\s+/', '', self::PI ) ) ) );
	}
}
