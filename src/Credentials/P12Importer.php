<?php
/**
 * Imports a .p12/.pfx certificate.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Credentials;

use Factova\Credentials\Pkcs12\Pkcs12Exception;
use Factova\Credentials\Pkcs12\Pkcs12Reader;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the file in memory (never written to disk): first openssl_pkcs12_read(); if the server's
 * OpenSSL refuses it (RC2-40/3DES files under OpenSSL 3 without the legacy provider), the pure-PHP
 * reader. The .p12 password is never stored.
 *
 * @since 0.2.0
 */
final class P12Importer {

	/**
	 * Maximum file size (ARCHITECTURE § 3.1).
	 */
	public const MAX_BYTES = 51200;

	/**
	 * Imports.
	 *
	 * @param string $p12      File content.
	 * @param string $password Password.
	 * @param string $kind     Credential::KIND_*.
	 * @throws Pkcs12Exception When the file cannot be read.
	 */
	public function import( string $p12, string $password, string $kind = Credential::KIND_OWN ): Credential {
		if ( '' === $p12 || strlen( $p12 ) > self::MAX_BYTES ) {
			throw new Pkcs12Exception( Pkcs12Exception::MALFORMED, 'Empty or too large certificate file.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}

		Pkcs12\Pkcs12Reader::check_iterations( $p12 ); // AUDITORIA M4, before OpenSSL.
		$certs = array();
		if ( openssl_pkcs12_read( $p12, $certs, $password ) && isset( $certs['cert'], $certs['pkey'] ) ) {
			return new Credential( (string) $certs['cert'], (string) $certs['pkey'], array_values( (array) ( $certs['extracerts'] ?? array() ) ), $kind );
		}

		return $this->import_pure( $p12, $password, $kind );
	}

	/**
	 * Pure-PHP path (also used directly in tests).
	 *
	 * @param string $p12      File content.
	 * @param string $password Password.
	 * @param string $kind     Kind.
	 * @throws Pkcs12Exception When the file cannot be read.
	 */
	public function import_pure( string $p12, string $password, string $kind = Credential::KIND_OWN ): Credential {
		$read = ( new Pkcs12Reader() )->read( $p12, $password );
		$key  = self::pem( 'PRIVATE KEY', $read['key_der'] );

		$leaf  = null;
		$chain = array();
		foreach ( $read['certs_der'] as $der ) {
			$pem = self::pem( 'CERTIFICATE', $der );
			if ( null === $leaf && openssl_x509_check_private_key( $pem, $key ) ) {
				$leaf = $pem;
			} else {
				$chain[] = $pem;
			}
		}
		if ( null === $leaf ) {
			throw new Pkcs12Exception( Pkcs12Exception::NO_KEY, 'No certificate matches the private key.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}
		return new Credential( $leaf, $key, $chain, $kind );
	}

	/**
	 * DER to PEM.
	 *
	 * @param string $label Label.
	 * @param string $der   DER.
	 */
	private static function pem( string $label, string $der ): string {
		return "-----BEGIN {$label}-----\n" . chunk_split( base64_encode( $der ), 64, "\n" ) . "-----END {$label}-----\n"; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PEM encoding.
	}
}
