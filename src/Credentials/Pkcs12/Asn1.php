<?php
/**
 * Minimal DER/BER reader.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Credentials\Pkcs12;

defined( 'ABSPATH' ) || exit;

/**
 * Parses DER and the BER forms found in PKCS#12 files (indefinite lengths, constructed OCTET
 * STRINGs). Each node keeps its raw encoding.
 *
 * @since 0.2.0
 */
final class Asn1 {

	public const SEQUENCE     = 0x30;
	public const SET          = 0x31;
	public const INTEGER      = 0x02;
	public const OCTET_STRING = 0x04;
	public const OID          = 0x06;

	/**
	 * Parses every top-level element of a buffer.
	 *
	 * @param string $data Bytes.
	 * @return list<array{tag: int, constructed: bool, value: string, raw: string, children: list<array<string, mixed>>}>
	 * @throws Pkcs12Exception On malformed input.
	 */
	public static function parse( string $data ): array {
		$offset = 0;
		$nodes  = array();
		$length = strlen( $data );
		while ( $offset < $length ) {
			$node = self::node( $data, $offset, 0 );
			if ( null === $node ) {
				break; // End-of-contents.
			}
			$nodes[] = $node;
		}
		return $nodes;
	}

	/**
	 * Reads one node at $offset.
	 *
	 * @param string $data   Bytes.
	 * @param int    $offset Offset (advanced).
	 * @param int    $depth  Nesting depth.
	 * @return array{tag: int, constructed: bool, value: string, raw: string, children: list<array<string, mixed>>}|null Null at an end-of-contents marker.
	 * @throws Pkcs12Exception On malformed input.
	 */
	private static function node( string $data, int &$offset, int $depth ): ?array {
		if ( $depth > 32 ) {
			throw new Pkcs12Exception( 'asn1', 'ASN.1 nesting too deep.' );
		}
		$start = $offset;
		$size  = strlen( $data );
		if ( $offset + 2 > $size ) {
			throw new Pkcs12Exception( 'asn1', 'Truncated ASN.1.' );
		}
		$tag = ord( $data[ $offset++ ] );
		if ( 0x1f === ( $tag & 0x1f ) ) {
			throw new Pkcs12Exception( 'asn1', 'High tag numbers are not supported.' );
		}
		$len_byte = ord( $data[ $offset++ ] );
		if ( 0 === $tag && 0 === $len_byte ) {
			return null;
		}
		$constructed = (bool) ( $tag & 0x20 );

		if ( 0x80 === $len_byte ) {
			if ( ! $constructed ) {
				throw new Pkcs12Exception( 'asn1', 'Indefinite length on a primitive.' );
			}
			$children = array();
			while ( true ) {
				$child = self::node( $data, $offset, $depth + 1 );
				if ( null === $child ) {
					break;
				}
				$children[] = $child;
			}
			return array(
				'tag'         => $tag,
				'constructed' => true,
				'value'       => '',
				'raw'         => substr( $data, $start, $offset - $start ),
				'children'    => $children,
			);
		}

		$length = $len_byte;
		if ( $len_byte & 0x80 ) {
			$count = $len_byte & 0x7f;
			if ( $count > 4 || $offset + $count > $size ) {
				throw new Pkcs12Exception( 'asn1', 'Invalid ASN.1 length.' );
			}
			$length = 0;
			for ( $i = 0; $i < $count; $i++ ) {
				$length = ( $length << 8 ) | ord( $data[ $offset++ ] );
			}
		}
		if ( $offset + $length > $size ) {
			throw new Pkcs12Exception( 'asn1', 'ASN.1 length beyond the buffer.' );
		}
		$value   = substr( $data, $offset, $length );
		$offset += $length;

		$children = array();
		if ( $constructed ) {
			$inner = 0;
			while ( $inner < $length ) {
				$child = self::node( $value, $inner, $depth + 1 );
				if ( null === $child ) {
					break;
				}
				$children[] = $child;
			}
		}
		return array(
			'tag'         => $tag,
			'constructed' => $constructed,
			'value'       => $value,
			'raw'         => substr( $data, $start, $offset - $start ),
			'children'    => $children,
		);
	}

	/**
	 * Content of an OCTET STRING (primitive or constructed, also as an implicit [0]).
	 *
	 * @param array<string, mixed> $node Node.
	 */
	public static function octets( array $node ): string {
		if ( ! $node['constructed'] ) {
			return (string) $node['value'];
		}
		$out = '';
		foreach ( $node['children'] as $child ) {
			$out .= self::octets( $child );
		}
		return $out;
	}

	/**
	 * Dotted OID.
	 *
	 * @param array<string, mixed> $node OID node.
	 * @throws Pkcs12Exception When it is not an OID.
	 */
	public static function oid( array $node ): string {
		if ( self::OID !== $node['tag'] || '' === $node['value'] ) {
			throw new Pkcs12Exception( 'asn1', 'Expected an OBJECT IDENTIFIER.' );
		}
		$bytes = (string) $node['value'];
		$first = ord( $bytes[0] );
		$parts = array( intdiv( $first, 40 ), $first % 40 );
		$value = 0;
		for ( $i = 1, $n = strlen( $bytes ); $i < $n; $i++ ) {
			$byte  = ord( $bytes[ $i ] );
			$value = ( $value << 7 ) | ( $byte & 0x7f );
			if ( ! ( $byte & 0x80 ) ) {
				$parts[] = $value;
				$value   = 0;
			}
		}
		return implode( '.', $parts );
	}

	/**
	 * Non-negative INTEGER.
	 *
	 * @param array<string, mixed> $node Node.
	 * @throws Pkcs12Exception When it is not a small non-negative integer.
	 */
	public static function int( array $node ): int {
		if ( self::INTEGER !== $node['tag'] || strlen( (string) $node['value'] ) > 4 ) {
			throw new Pkcs12Exception( 'asn1', 'Expected a small INTEGER.' );
		}
		$value = 0;
		foreach ( str_split( (string) $node['value'] ) as $byte ) {
			$value = ( $value << 8 ) | ord( $byte );
		}
		return $value;
	}

	/**
	 * Child node, checked.
	 *
	 * @param array<string, mixed> $node  Parent.
	 * @param int                  $index Index.
	 * @return array<string, mixed>
	 * @throws Pkcs12Exception When missing.
	 */
	public static function child( array $node, int $index ): array {
		if ( ! isset( $node['children'][ $index ] ) ) {
			throw new Pkcs12Exception( 'asn1', 'Unexpected PKCS#12 structure.' );
		}
		return $node['children'][ $index ];
	}
}
