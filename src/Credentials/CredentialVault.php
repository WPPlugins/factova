<?php
/**
 * Encrypted storage of certificates.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Credentials;

use Factova\Persistence\Connection;
use Factova\Persistence\CredentialRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Stores certificate + key encrypted at rest (ARCHITECTURE § 3.1): sodium_crypto_secretbox
 * (XSalsa20-Poly1305) or, without sodium, AES-256-GCM. The key comes from KeyProvider (outside the
 * database). `key_ref` records the key source and algorithm, e.g. `secret/sodium`. A failed MAC (the
 * salts changed, or the row was altered) makes the certificate unavailable. Sealed.
 *
 * @since 0.2.0
 */
final class CredentialVault {

	/**
	 * Constructor.
	 *
	 * @param Connection  $db   Connection.
	 * @param KeyProvider $keys Keys.
	 * @param bool        $use_sodium Use sodium when available (false only in tests of the fallback).
	 */
	public function __construct( private Connection $db, private KeyProvider $keys, private bool $use_sodium = true ) {
	}

	/**
	 * Stores a credential.
	 *
	 * @param Credential $credential Credential.
	 * @param int|null   $issuer_id  Issuer (null: representative valid for several issuers).
	 * @param int        $created_by User id.
	 * @return int Credential id.
	 */
	public function store( Credential $credential, ?int $issuer_id, int $created_by = 0 ): int {
		$plain = (string) json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Also used without WordPress.
			array(
				'cert'  => $credential->cert_pem,
				'key'   => $credential->key_pem(),
				'chain' => $credential->chain_pem,
			)
		);

		list( $ciphertext, $nonce, $alg ) = $this->seal( $plain );

		return ( new CredentialRepository( $this->db ) )->insert(
			array(
				'issuer_id'          => $issuer_id,
				'kind'               => $credential->kind,
				'subject_cn'         => mb_substr( $credential->subject_cn(), 0, 255 ),
				'subject_nif'        => $credential->subject_nif(),
				'issuer_dn'          => $credential->issuer_dn(),
				'serial'             => mb_substr( $credential->serial(), 0, 128 ),
				'not_before'         => $credential->not_before()->format( 'Y-m-d H:i:s' ),
				'not_after'          => $credential->not_after()->format( 'Y-m-d H:i:s' ),
				'sha256_fingerprint' => $credential->fingerprint(),
				'ciphertext'         => $ciphertext,
				'nonce'              => $nonce,
				'key_ref'            => $this->keys->ref() . '/' . $alg,
				'created_at_gmt'     => gmdate( 'Y-m-d H:i:s' ),
				'created_by'         => $created_by,
			)
		);
	}

	/**
	 * Decrypts a stored credential.
	 *
	 * @param int $id Credential id.
	 * @throws CredentialUnavailableException When missing or undecryptable.
	 */
	public function load( int $id ): Credential {
		$row = ( new CredentialRepository( $this->db ) )->find( $id );
		if ( null === $row ) {
			throw new CredentialUnavailableException( 'missing', 'No certificate stored.' );
		}
		return $this->decrypt_row( $row );
	}

	/**
	 * Decrypts a credential row.
	 *
	 * @param array<string, string|null> $row Row.
	 * @throws CredentialUnavailableException When it cannot be decrypted.
	 */
	public function decrypt_row( array $row ): Credential {
		list( $ref, $alg ) = array_pad( explode( '/', (string) $row['key_ref'], 2 ), 2, '' );
		if ( $ref !== $this->keys->ref() ) {
			throw new CredentialUnavailableException( 'key_source', 'The certificate was encrypted with another key source.' );
		}
		$key   = $this->keys->key( KeyProvider::PURPOSE_VAULT );
		$data  = (string) $row['ciphertext'];
		$nonce = (string) $row['nonce'];

		if ( 'sodium' === $alg ) {
			$plain = function_exists( 'sodium_crypto_secretbox_open' ) ? sodium_crypto_secretbox_open( $data, $nonce, $key ) : false;
		} elseif ( 'gcm' === $alg && strlen( $data ) > 16 ) {
			$plain = openssl_decrypt( substr( $data, 0, -16 ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, substr( $data, -16 ) );
		} else {
			$plain = false;
		}
		self::zero( $key );

		if ( false === $plain ) {
			throw new CredentialUnavailableException( 'decrypt', 'The certificate cannot be decrypted (the keys or salts changed, or the data was altered).' );
		}
		$data = json_decode( $plain, true );
		self::zero( $plain );
		if ( ! is_array( $data ) ) {
			throw new CredentialUnavailableException( 'decrypt', 'Corrupted certificate data.' );
		}
		return new Credential( (string) $data['cert'], (string) $data['key'], (array) ( $data['chain'] ?? array() ), (string) $row['kind'] );
	}

	/**
	 * Encrypts again a stored credential, encrypted with another key, with the key of this vault, in the
	 * same row (0.2.10, migration to FACTOVA_SECRET): the id, the issuer and the dates do not change, so
	 * nothing that points to the certificate is lost. One UPDATE: it either happens or not.
	 *
	 * @since 0.2.10
	 *
	 * @param array<string, string|null> $row  Row (as read from the table).
	 * @param CredentialVault            $from Vault with the key the row was encrypted with.
	 * @throws CredentialUnavailableException When the row cannot be decrypted with that key.
	 */
	public function rewrap( array $row, CredentialVault $from ): void {
		$credential = $from->decrypt_row( $row );
		$plain      = (string) json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Also used without WordPress.
			array(
				'cert'  => $credential->cert_pem,
				'key'   => $credential->key_pem(),
				'chain' => $credential->chain_pem,
			)
		);
		$credential->wipe();
		list( $ciphertext, $nonce, $alg ) = $this->seal( $plain );
		( new CredentialRepository( $this->db ) )->replace_secret( (int) $row['id'], $ciphertext, $nonce, $this->keys->ref() . '/' . $alg );
	}

	/**
	 * Makes every stored certificate readable with the key of this vault, using the other keys that are
	 * still available (0.2.10, AUDITORIA-0.2.10 M-1 and M-2): a row this vault reads is kept as it is; a
	 * row another vault reads is encrypted again in place (`rewrap()`); only a row that **no** available
	 * key can read is reported as unreadable. Nothing is deleted here. A write error of the database is
	 * not swallowed: it stops the caller before the new key is accepted, so the step can be repeated.
	 *
	 * @since 0.2.10
	 *
	 * @param CredentialVault[] $others Vaults with the other keys still available (may be empty).
	 * @return array{kept: int, unreadable: list<int>} Rows readable now, and ids that no key reads.
	 */
	public function adopt_all( array $others ): array {
		$kept       = 0;
		$unreadable = array();
		$p          = $this->db->prefix();
		foreach ( $this->db->rows( "SELECT * FROM {$p}factova_credentials ORDER BY id ASC" ) as $row ) {
			if ( $this->readable( $row ) ) {
				++$kept;
				continue;
			}
			$from = null;
			foreach ( $others as $other ) {
				if ( $other->readable( $row ) ) {
					$from = $other;
					break;
				}
			}
			if ( null === $from ) {
				$unreadable[] = (int) $row['id'];
				continue;
			}
			$this->rewrap( $row, $from ); // A DbException propagates on purpose.
			++$kept;
		}
		return array(
			'kept'       => $kept,
			'unreadable' => $unreadable,
		);
	}

	/**
	 * Whether this vault decrypts a row (never throws).
	 *
	 * @since 0.2.10
	 *
	 * @param array<string, string|null> $row Row.
	 */
	public function readable( array $row ): bool {
		try {
			$this->decrypt_row( $row )->wipe();
			return true;
		} catch ( \Throwable $e ) {
			unset( $e );
			return false;
		}
	}

	/**
	 * Encrypts and wipes the plain text.
	 *
	 * @param string $plain Plain text (wiped).
	 * @return array{0: string, 1: string, 2: string} Ciphertext, nonce and algorithm.
	 */
	private function seal( string &$plain ): array {
		$key = $this->keys->key( KeyProvider::PURPOSE_VAULT );
		if ( $this->sodium() ) {
			$nonce      = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$ciphertext = sodium_crypto_secretbox( $plain, $nonce, $key );
			$alg        = 'sodium';
		} else {
			$nonce      = random_bytes( 12 );
			$tag        = '';
			$ciphertext = openssl_encrypt( $plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag ) . $tag;
			$alg        = 'gcm';
		}
		self::zero( $plain );
		self::zero( $key );
		return array( (string) $ciphertext, $nonce, $alg );
	}

	/**
	 * Whether sodium is used.
	 */
	private function sodium(): bool {
		return $this->use_sodium && function_exists( 'sodium_crypto_secretbox' );
	}

	/**
	 * Wipes a string from memory.
	 *
	 * @param string $value Value.
	 */
	private static function zero( string &$value ): void {
		if ( function_exists( 'sodium_memzero' ) ) {
			sodium_memzero( $value );
		}
		$value = '';
	}
}
