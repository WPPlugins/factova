<?php
/**
 * A decrypted client certificate.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Credentials;

use Factova\Fiscal\FiscalException;

defined( 'ABSPATH' ) || exit;

/**
 * Certificate, chain and private key in PEM, plus the data shown to the merchant. The key is never
 * shown, exported or logged; call wipe() after each use (ARCHITECTURE § 3.1).
 *
 * @since 0.2.0
 */
final class Credential {

	public const KIND_OWN            = 'own';
	public const KIND_REPRESENTATIVE = 'representative';
	public const KIND_SEAL           = 'seal';

	/**
	 * Private key PEM (wiped by wipe()).
	 *
	 * @var string|null
	 */
	private ?string $key_pem;

	/**
	 * Parsed certificate data.
	 *
	 * @var array<string, mixed>
	 */
	public readonly array $info;

	/**
	 * Constructor.
	 *
	 * @param string   $cert_pem  Leaf certificate.
	 * @param string   $key_pem   Private key (PKCS#8 PEM).
	 * @param string[] $chain_pem Intermediate certificates.
	 * @param string   $kind      KIND_* constant.
	 * @throws FiscalException When the key does not match the certificate.
	 */
	public function __construct(
		public readonly string $cert_pem,
		string $key_pem,
		public readonly array $chain_pem = array(),
		public readonly string $kind = self::KIND_OWN
	) {
		$this->key_pem = $key_pem;
		$parsed        = openssl_x509_parse( $cert_pem );
		if ( ! is_array( $parsed ) ) {
			throw new FiscalException( 'cert_parse', 'The certificate cannot be read.' );
		}
		if ( ! openssl_x509_check_private_key( $cert_pem, $key_pem ) ) {
			throw new FiscalException( 'cert_key_mismatch', 'The private key does not belong to the certificate.' );
		}
		$this->info = $parsed;
	}

	/**
	 * Same certificate with another kind.
	 *
	 * @param string $kind Kind.
	 */
	public function with_kind( string $kind ): self {
		return new self( $this->cert_pem, $this->key_pem(), $this->chain_pem, $kind );
	}

	/**
	 * Private key PEM.
	 */
	public function key_pem(): string {
		return (string) $this->key_pem;
	}

	/**
	 * Certificate followed by the chain (what TLS sends).
	 */
	public function cert_chain_pem(): string {
		return rtrim( $this->cert_pem ) . "\n" . implode( "\n", array_map( 'rtrim', $this->chain_pem ) ) . "\n";
	}

	/**
	 * Subject common name.
	 */
	public function subject_cn(): string {
		return $this->subject_field( 'CN' );
	}

	/**
	 * NIF stored in the `subject_nif` column and used by older callers: the holder's NIF or, when the
	 * certificate carries none (some seals), the entity's.
	 *
	 * Since 0.2.8 prefer holder_nif() or entity_nif(): on a certificate of a representative of a
	 * company the first is the administrator and the second the company (the issuer).
	 */
	public function subject_nif(): string {
		$holder = $this->holder_nif();
		return '' !== $holder ? $holder : $this->entity_nif();
	}

	/**
	 * NIF of the **holder** (the natural person): `serialNumber` (OID 2.5.4.5, `IDCES-12345678Z` in
	 * the FNMT certificates of a person and of a representative) or, failing that, the « - 12345678Z»
	 * suffix of the CN [E: profiles of the Spanish qualified certificates, not in the AEAT documents].
	 *
	 * @since 0.2.8
	 */
	public function holder_nif(): string {
		$nif = self::nif_in( $this->subject_field( 'serialNumber' ) );
		if ( '' === $nif && preg_match( '/\s-\s([0-9A-Z]{9})\s*$/u', strtoupper( $this->subject_cn() ), $m ) ) {
			$nif = $m[1];
		}
		return $nif;
	}

	/**
	 * NIF of the **represented entity** (certificates of a representative of a company, and seals):
	 * `organizationIdentifier` (OID 2.5.4.97, `VATES-B12345674`). Empty in the certificate of a
	 * natural person.
	 *
	 * @since 0.2.8
	 */
	public function entity_nif(): string {
		$value = $this->subject_field( 'organizationIdentifier' );
		if ( '' === $value ) {
			$value = $this->subject_field( '2.5.4.97' );
		}
		return self::nif_in( $value );
	}

	/**
	 * Company name of the represented entity (`O`), or ''. Up to 120 characters (`NombreRazon`).
	 *
	 * @since 0.2.8
	 */
	public function entity_name(): string {
		return mb_substr( self::clean( $this->subject_field( 'O' ) ), 0, 120 );
	}

	/**
	 * Clean name of the natural person who holds the certificate, in the order of the census of the
	 * AEAT (surnames, then given name): `SN` + `GN` or, failing that, the CN without the « - NIF»
	 * suffix, the leading NIF and the «(R: B…)» of the representatives. Up to 120 characters
	 * (`NombreRazon`).
	 *
	 * @since 0.2.8
	 */
	public function holder_name(): string {
		$given   = self::clean( $this->subject_field( 'GN' ) );
		$surname = self::clean( $this->subject_field( 'SN' ) );
		$name    = trim( $surname . ' ' . $given );
		if ( '' === $name ) {
			$name = self::clean_cn( $this->subject_cn() );
		}
		return mb_substr( $name, 0, 120 );
	}

	/**
	 * Whether the certificate identifies this issuer: the holder (natural person) or the represented
	 * entity (representative of a company, seal) has its NIF.
	 *
	 * @since 0.2.8
	 *
	 * @param string $issuer_nif Issuer NIF.
	 */
	public function identifies( string $issuer_nif ): bool {
		$issuer_nif = strtoupper( trim( $issuer_nif ) );
		return '' !== $issuer_nif && in_array( $issuer_nif, array( $this->holder_nif(), $this->entity_nif() ), true );
	}

	/**
	 * `Representante` of the Cabecera (name ≤ 120 and NIF) when this certificate submits for an
	 * issuer:
	 * - certificate of a third party (gestoría, apoderado) that is a company (it carries an
	 *   `organizationIdentifier` other than the issuer's): the company;
	 * - otherwise the natural person who holds it (a person authorised by the issuer, or the
	 *   administrator on a certificate of a representative of the issuer itself).
	 * Never the raw CN, which carries « - NIF» or «(R: B…)» (AEAT census) [E][ASESOR].
	 *
	 * @since 0.2.8
	 *
	 * @param string $issuer_nif Issuer NIF.
	 * @return array{name: string, nif: string}
	 */
	public function representative_for( string $issuer_nif ): array {
		$entity = $this->entity_nif();
		if ( '' !== $entity && strtoupper( trim( $issuer_nif ) ) !== $entity && '' !== $this->entity_name() ) {
			return array(
				'name' => $this->entity_name(),
				'nif'  => $entity,
			);
		}
		return array(
			'name' => $this->holder_name(),
			'nif'  => $this->holder_nif(),
		);
	}

	/**
	 * CN without the NIF decorations of the FNMT profiles: «ESPAÑOL JUAN - 12345678Z» → «ESPAÑOL
	 * JUAN»; «12345678Z JUAN ESPAÑOL (R: B12345674)» → «JUAN ESPAÑOL».
	 *
	 * @since 0.2.8
	 *
	 * @param string $cn Common name.
	 */
	public static function clean_cn( string $cn ): string {
		$cn = (string) preg_replace( '/\s*\(R:\s*[0-9A-Z]{9}\)\s*$/iu', '', $cn );
		$cn = (string) preg_replace( '/\s+-\s+(NIF:?\s*)?[0-9A-Z]{9}\s*$/iu', '', $cn );
		$cn = (string) preg_replace( '/^\s*[0-9XYZ][0-9]{7}[A-Z]\s+/u', '', $cn );
		return self::clean( $cn );
	}

	/**
	 * A subject field as text (the first value when it is repeated).
	 *
	 * @param string $field Short name or OID.
	 */
	private function subject_field( string $field ): string {
		$value = $this->info['subject'][ $field ] ?? '';
		if ( is_array( $value ) ) {
			$value = reset( $value );
		}
		return is_string( $value ) ? trim( $value ) : '';
	}

	/**
	 * The NIF at the end of an identifier such as `IDCES-12345678Z` or `VATES-B12345674`.
	 *
	 * @param string $value Value.
	 */
	private static function nif_in( string $value ): string {
		return preg_match( '/([0-9A-Z]{9})$/', strtoupper( trim( $value ) ), $m ) ? $m[1] : '';
	}

	/**
	 * Collapses white space.
	 *
	 * @param string $value Value.
	 */
	private static function clean( string $value ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', $value ) );
	}

	/**
	 * Issuer DN as text.
	 */
	public function issuer_dn(): string {
		$parts = array();
		foreach ( (array) ( $this->info['issuer'] ?? array() ) as $k => $v ) {
			$parts[] = $k . '=' . ( is_array( $v ) ? implode( '+', $v ) : $v );
		}
		return implode( ', ', $parts );
	}

	/**
	 * Validity end (UTC).
	 */
	public function not_after(): \DateTimeImmutable {
		return new \DateTimeImmutable( '@' . (int) ( $this->info['validTo_time_t'] ?? 0 ) );
	}

	/**
	 * Validity start (UTC).
	 */
	public function not_before(): \DateTimeImmutable {
		return new \DateTimeImmutable( '@' . (int) ( $this->info['validFrom_time_t'] ?? 0 ) );
	}

	/**
	 * SHA-256 fingerprint of the certificate.
	 */
	public function fingerprint(): string {
		return (string) openssl_x509_fingerprint( $this->cert_pem, 'sha256' );
	}

	/**
	 * Serial number (hex).
	 */
	public function serial(): string {
		return (string) ( $this->info['serialNumberHex'] ?? '' );
	}

	/**
	 * Overwrites the key in memory.
	 */
	public function wipe(): void {
		if ( function_exists( 'sodium_memzero' ) && null !== $this->key_pem ) {
			sodium_memzero( $this->key_pem );
		}
		$this->key_pem = null;
	}
}
