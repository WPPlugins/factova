<?php
/**
 * Pure-PHP PKCS#12 reader.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Credentials\Pkcs12;

defined( 'ABSPATH' ) || exit;

/**
 * Reads .p12/.pfx files without depending on the OpenSSL providers of the server
 * (ARCHITECTURE § 3.1, problem with RC2-40/3DES files under OpenSSL 3):
 *
 * - integrity: HMAC with SHA-1/SHA-256 and the PKCS#12 KDF (RFC 7292, appendix B);
 * - encryption: pbeWithSHA1And40BitRC2-CBC, …128BitRC2-CBC, …3-KeyTripleDES-CBC, …2-KeyTripleDES-CBC
 *   (RFC 7292 § C) and PBES2 with PBKDF2 + AES-CBC (RFC 8018).
 *
 * RC2 is implemented in PHP (Rc2); 3DES and AES use openssl_decrypt(), which the default provider
 * of OpenSSL 3 still offers. RC4-based files are not supported.
 *
 * @since 0.2.0
 */
final class Pkcs12Reader {

	public const MAX_ITERATIONS = 10000000;

	private const OID_DATA           = '1.2.840.113549.1.7.1';
	private const OID_ENCRYPTED_DATA = '1.2.840.113549.1.7.6';
	private const OID_KEY_BAG        = '1.2.840.113549.1.12.10.1.1';
	private const OID_SHROUDED_BAG   = '1.2.840.113549.1.12.10.1.2';
	private const OID_CERT_BAG       = '1.2.840.113549.1.12.10.1.3';
	private const OID_X509_CERT      = '1.2.840.113549.1.9.22.1';
	private const OID_PBES2          = '1.2.840.113549.1.5.13';
	private const OID_PBKDF2         = '1.2.840.113549.1.5.12';

	/**
	 * PKCS#12 PBE algorithms: OID => [cipher, key bytes, effective bits].
	 */
	private const PBE = array(
		'1.2.840.113549.1.12.1.3' => array( '3des', 24, 0 ),
		'1.2.840.113549.1.12.1.4' => array( '2des', 16, 0 ),
		'1.2.840.113549.1.12.1.5' => array( 'rc2', 16, 128 ),
		'1.2.840.113549.1.12.1.6' => array( 'rc2', 5, 40 ),
	);

	/**
	 * Digest algorithms: OID => [name, output bytes, block bytes].
	 */
	private const DIGESTS = array(
		'1.3.14.3.2.26'          => array( 'sha1', 20, 64 ),
		'2.16.840.1.101.3.4.2.1' => array( 'sha256', 32, 64 ),
		'2.16.840.1.101.3.4.2.2' => array( 'sha384', 48, 128 ),
		'2.16.840.1.101.3.4.2.3' => array( 'sha512', 64, 128 ),
	);

	/**
	 * PBKDF2 PRF: OID => hash.
	 */
	private const PRF = array(
		'1.2.840.113549.2.7'  => 'sha1',
		'1.2.840.113549.2.9'  => 'sha256',
		'1.2.840.113549.2.10' => 'sha384',
		'1.2.840.113549.2.11' => 'sha512',
	);

	/**
	 * AES-CBC: OID => cipher.
	 */
	private const AES = array(
		'2.16.840.1.101.3.4.1.2'  => 'aes-128-cbc',
		'2.16.840.1.101.3.4.1.22' => 'aes-192-cbc',
		'2.16.840.1.101.3.4.1.42' => 'aes-256-cbc',
	);

	/**
	 * Reads a PKCS#12 file.
	 *
	 * @param string $p12      File content (DER).
	 * @param string $password Password.
	 * @return array{key_der: string, certs_der: list<string>} PKCS#8 private key and certificates.
	 * @throws Pkcs12Exception When the file cannot be read.
	 */
	public function read( string $p12, string $password ): array {
		$pfx = Asn1::parse( $p12 )[0] ?? null;
		if ( null === $pfx || Asn1::SEQUENCE !== $pfx['tag'] || 3 !== Asn1::int( Asn1::child( $pfx, 0 ) ) ) {
			throw new Pkcs12Exception( Pkcs12Exception::MALFORMED, 'Not a PKCS#12 v3 file.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}
		$auth_safe = Asn1::child( $pfx, 1 );
		if ( self::OID_DATA !== Asn1::oid( Asn1::child( $auth_safe, 0 ) ) ) {
			throw new Pkcs12Exception( Pkcs12Exception::UNSUPPORTED, 'Public-key integrity mode is not supported.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}
		$content = Asn1::octets( Asn1::child( Asn1::child( $auth_safe, 1 ), 0 ) );

		if ( isset( $pfx['children'][2] ) ) {
			$this->verify_mac( $pfx['children'][2], $content, $password );
		}

		$key   = null;
		$certs = array();
		foreach ( ( Asn1::parse( $content )[0]['children'] ?? array() ) as $info ) {
			$type = Asn1::oid( Asn1::child( $info, 0 ) );
			if ( self::OID_DATA === $type ) {
				$safe = Asn1::octets( Asn1::child( Asn1::child( $info, 1 ), 0 ) );
			} elseif ( self::OID_ENCRYPTED_DATA === $type ) {
				$enc  = Asn1::child( Asn1::child( Asn1::child( $info, 1 ), 0 ), 1 );
				$safe = $this->decrypt( Asn1::child( $enc, 1 ), Asn1::octets( Asn1::child( $enc, 2 ) ), $password );
			} else {
				continue;
			}
			foreach ( ( Asn1::parse( $safe )[0]['children'] ?? array() ) as $bag ) {
				$bag_type = Asn1::oid( Asn1::child( $bag, 0 ) );
				$value    = Asn1::child( Asn1::child( $bag, 1 ), 0 );
				if ( self::OID_CERT_BAG === $bag_type && self::OID_X509_CERT === Asn1::oid( Asn1::child( $value, 0 ) ) ) {
					$certs[] = Asn1::octets( Asn1::child( Asn1::child( $value, 1 ), 0 ) );
				} elseif ( self::OID_SHROUDED_BAG === $bag_type ) {
					$key = $this->decrypt( Asn1::child( $value, 0 ), Asn1::octets( Asn1::child( $value, 1 ) ), $password );
				} elseif ( self::OID_KEY_BAG === $bag_type ) {
					$key = (string) $value['raw'];
				}
			}
		}

		if ( null === $key ) {
			throw new Pkcs12Exception( Pkcs12Exception::NO_KEY, 'The file has no private key.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}
		return array(
			'key_der'   => $key,
			'certs_der' => $certs,
		);
	}

	/**
	 * Checks the MAC: a wrong password fails here.
	 *
	 * @param array<string, mixed> $mac_data MacData.
	 * @param string               $content  Authenticated content.
	 * @param string               $password Password.
	 * @throws Pkcs12Exception On a wrong password or unknown digest.
	 */
	private function verify_mac( array $mac_data, string $content, string $password ): void {
		$digest_info = Asn1::child( $mac_data, 0 );
		$oid         = Asn1::oid( Asn1::child( Asn1::child( $digest_info, 0 ), 0 ) );
		if ( ! isset( self::DIGESTS[ $oid ] ) ) {
			throw new Pkcs12Exception( Pkcs12Exception::UNSUPPORTED, 'Unsupported MAC digest ' . $oid . '.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}
		list( $hash, $u, $v ) = self::DIGESTS[ $oid ];
		$expected             = Asn1::octets( Asn1::child( $digest_info, 1 ) );
		$salt                 = Asn1::octets( Asn1::child( $mac_data, 1 ) );
		$iterations           = self::iterations( isset( $mac_data['children'][2] ) ? Asn1::int( $mac_data['children'][2] ) : 1 );

		$key = self::kdf( $password, $salt, 3, $iterations, $u, $hash, $u, $v );
		if ( ! hash_equals( $expected, hash_hmac( $hash, $content, $key, true ) ) ) {
			throw new Pkcs12Exception( Pkcs12Exception::BAD_PASSWORD, 'Wrong password (MAC check failed).' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}
	}

	/**
	 * Decrypts with the algorithm of an AlgorithmIdentifier.
	 *
	 * @param array<string, mixed> $alg      AlgorithmIdentifier.
	 * @param string               $data     Ciphertext.
	 * @param string               $password Password.
	 * @throws Pkcs12Exception When the algorithm is not supported or the password is wrong.
	 */
	private function decrypt( array $alg, string $data, string $password ): string {
		$oid    = Asn1::oid( Asn1::child( $alg, 0 ) );
		$params = Asn1::child( $alg, 1 );

		if ( self::OID_PBES2 === $oid ) {
			return $this->decrypt_pbes2( $params, $data, $password );
		}
		if ( ! isset( self::PBE[ $oid ] ) ) {
			throw new Pkcs12Exception( Pkcs12Exception::UNSUPPORTED, 'Unsupported encryption ' . $oid . '.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}
		list( $cipher, $key_len, $bits ) = self::PBE[ $oid ];
		$salt                            = Asn1::octets( Asn1::child( $params, 0 ) );
		$iterations                      = self::iterations( Asn1::int( Asn1::child( $params, 1 ) ) );
		$key                             = self::kdf( $password, $salt, 1, $iterations, $key_len, 'sha1', 20, 64 );
		$iv                              = self::kdf( $password, $salt, 2, $iterations, 8, 'sha1', 20, 64 );

		if ( 'rc2' === $cipher ) {
			$plain = self::unpad( ( new Rc2( $key, $bits ) )->decrypt_cbc( $data, $iv ), 8 );
		} else {
			$key   = '2des' === $cipher ? $key . substr( $key, 0, 8 ) : $key;
			$plain = openssl_decrypt( $data, 'des-ede3-cbc', $key, OPENSSL_RAW_DATA, $iv );
		}
		if ( false === $plain ) {
			throw new Pkcs12Exception( Pkcs12Exception::BAD_PASSWORD, 'Decryption failed (wrong password?).' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}
		return $plain;
	}

	/**
	 * PBES2 (PBKDF2 + AES-CBC). The password is UTF-8, not BMPString (RFC 8018).
	 *
	 * @param array<string, mixed> $params   PBES2-params.
	 * @param string               $data     Ciphertext.
	 * @param string               $password Password.
	 * @throws Pkcs12Exception When unsupported or wrong.
	 */
	private function decrypt_pbes2( array $params, string $data, string $password ): string {
		$kdf    = Asn1::child( $params, 0 );
		$scheme = Asn1::child( $params, 1 );
		if ( self::OID_PBKDF2 !== Asn1::oid( Asn1::child( $kdf, 0 ) ) ) {
			throw new Pkcs12Exception( Pkcs12Exception::UNSUPPORTED, 'Only PBKDF2 is supported in PBES2.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}
		$kdf_params = Asn1::child( $kdf, 1 );
		$salt       = Asn1::octets( Asn1::child( $kdf_params, 0 ) );
		$iterations = self::iterations( Asn1::int( Asn1::child( $kdf_params, 1 ) ) );
		$prf        = 'sha1';
		foreach ( array_slice( $kdf_params['children'], 2 ) as $extra ) {
			if ( Asn1::SEQUENCE === $extra['tag'] ) {
				$prf = self::PRF[ Asn1::oid( Asn1::child( $extra, 0 ) ) ] ?? '';
			}
		}
		$cipher = self::AES[ Asn1::oid( Asn1::child( $scheme, 0 ) ) ] ?? '';
		if ( '' === $prf || '' === $cipher ) {
			throw new Pkcs12Exception( Pkcs12Exception::UNSUPPORTED, 'Unsupported PBES2 parameters.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}
		$key   = (string) openssl_pbkdf2( $password, $salt, (int) openssl_cipher_key_length( $cipher ), $iterations, $prf );
		$plain = openssl_decrypt( $data, $cipher, $key, OPENSSL_RAW_DATA, Asn1::octets( Asn1::child( $scheme, 1 ) ) );
		if ( false === $plain ) {
			throw new Pkcs12Exception( Pkcs12Exception::BAD_PASSWORD, 'Decryption failed (wrong password?).' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}
		return $plain;
	}

	/**
	 * PKCS#12 key derivation (RFC 7292, appendix B.2).
	 *
	 * @param string $password   Password (UTF-8; converted to BMPString with a 0x0000 terminator).
	 * @param string $salt       Salt.
	 * @param int    $id         1 key, 2 IV, 3 MAC key.
	 * @param int    $iterations Iterations.
	 * @param int    $n          Output bytes.
	 * @param string $hash       Hash.
	 * @param int    $u          Hash output bytes.
	 * @param int    $v          Hash block bytes.
	 */
	public static function kdf( string $password, string $salt, int $id, int $iterations, int $n, string $hash, int $u, int $v ): string {
		$pass = (string) mb_convert_encoding( $password, 'UTF-16BE', 'UTF-8' ) . "\0\0";
		$d    = str_repeat( chr( $id ), $v );
		$fill = static function ( string $x ) use ( $v ): string {
			if ( '' === $x ) {
				return '';
			}
			$length = $v * (int) ceil( strlen( $x ) / $v );
			return substr( str_repeat( $x, (int) ceil( $length / strlen( $x ) ) ), 0, $length );
		};
		$i    = $fill( $salt ) . $fill( $pass );
		$out  = '';
		$c    = (int) ceil( $n / $u );
		for ( $round = 1; $round <= $c; $round++ ) {
			$a = hash( $hash, $d . $i, true );
			for ( $r = 1; $r < $iterations; $r++ ) {
				$a = hash( $hash, $a, true );
			}
			$out .= $a;
			if ( $round === $c ) {
				break;
			}
			$b     = substr( str_repeat( $a, intdiv( $v, $u ) + 1 ), 0, $v );
			$new_i = '';
			foreach ( str_split( $i, $v ) as $block ) {
				$carry = 1;
				$sum   = '';
				for ( $k = $v - 1; $k >= 0; $k-- ) {
					$value = ord( $block[ $k ] ) + ord( $b[ $k ] ) + $carry;
					$sum   = chr( $value & 0xff ) . $sum;
					$carry = $value >> 8;
				}
				$new_i .= $sum;
			}
			$i = $new_i;
		}
		return substr( $out, 0, $n );
	}

	/**
	 * Checks every iteration count of a .p12 (MAC, PBE and PBKDF2 parameters: an INTEGER right after
	 * an OCTET STRING salt), also inside unencrypted OCTET STRING contents, before OpenSSL or this
	 * reader runs any KDF (AUDITORIA M4).
	 *
	 * @param string $p12 File content.
	 * @throws Pkcs12Exception When a count is out of range or the file is malformed.
	 */
	public static function check_iterations( string $p12 ): void {
		self::scan( Asn1::parse( $p12 ), 0 );
	}

	/**
	 * Recursive scan.
	 *
	 * @param list<array<string, mixed>> $nodes Nodes.
	 * @param int                        $depth Depth.
	 * @throws Pkcs12Exception When a count is out of range.
	 */
	private static function scan( array $nodes, int $depth ): void {
		if ( $depth > 12 ) {
			return;
		}
		$previous = null;
		foreach ( $nodes as $node ) {
			if ( Asn1::INTEGER === $node['tag'] && null !== $previous && Asn1::OCTET_STRING === $previous['tag'] ) {
				self::iterations( Asn1::int( $node ) );
			}
			if ( ! empty( $node['children'] ) ) {
				self::scan( $node['children'], $depth + 1 );
			} elseif ( Asn1::OCTET_STRING === $node['tag'] && '' !== $node['value'] && "\x30" === $node['value'][0] ) {
				try {
					$inner = Asn1::parse( (string) $node['value'] );
				} catch ( Pkcs12Exception $e ) {
					$inner = array(); // Encrypted or opaque data: nothing to scan.
				}
				self::scan( $inner, $depth + 1 );
			}
			$previous = $node;
		}
	}

	/**
	 * AUDITORIA M4: an iteration count taken from the file is capped, or a crafted .p12 would block a
	 * worker for hours (openssl_pbkdf2 ignores max_execution_time).
	 *
	 * @param int $iterations Iterations read from the file.
	 * @throws Pkcs12Exception When out of range.
	 */
	private static function iterations( int $iterations ): int {
		if ( $iterations < 1 || $iterations > self::MAX_ITERATIONS ) {
			throw new Pkcs12Exception( Pkcs12Exception::MALFORMED, 'Iteration count out of range: ' . $iterations ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}
		return $iterations;
	}

	/**
	 * Removes and checks PKCS#5 padding.
	 *
	 * @param string $data  Data.
	 * @param int    $block Block size.
	 * @throws Pkcs12Exception When the padding is wrong (usually a wrong password).
	 */
	private static function unpad( string $data, int $block ): string {
		$pad = ord( substr( $data, -1 ) );
		if ( $pad < 1 || $pad > $block || substr( $data, -$pad ) !== str_repeat( chr( $pad ), $pad ) ) {
			throw new Pkcs12Exception( Pkcs12Exception::BAD_PASSWORD, 'Bad padding (wrong password?).' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}
		return substr( $data, 0, -$pad );
	}
}
