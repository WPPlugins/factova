<?php
/**
 * Secret keys of the plugin.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Credentials;

use Factova\Fiscal\FiscalException;

defined( 'ABSPATH' ) || exit;

/**
 * Derives purpose-specific 32-byte keys with HKDF-SHA256 from a master secret that lives outside the
 * database (ARCHITECTURE § 3.1): the `FACTOVA_SECRET` constant or environment variable (32 bytes in
 * base64) or, as a fallback, `AUTH_KEY` + `SECURE_AUTH_SALT` from wp-config.php. Someone with access
 * to the database only cannot rebuild the keys.
 *
 * @since 0.2.0
 */
final class KeyProvider {

	public const REF_SECRET = 'secret';
	public const REF_SALTS  = 'salts';

	public const PURPOSE_INTEGRITY = 'factova-integrity-v1';
	public const PURPOSE_VAULT     = 'factova-vault-v1';

	/**
	 * Constructor.
	 *
	 * @param string $master Master secret (binary).
	 * @param string $ref    Where it comes from (REF_SECRET or REF_SALTS).
	 * @throws FiscalException When the master secret is too short.
	 */
	public function __construct( private string $master, private string $ref ) {
		if ( strlen( $master ) < 32 ) {
			throw new FiscalException( 'key_short', 'The master secret must have at least 32 bytes.' );
		}
	}

	/**
	 * From the WordPress configuration.
	 *
	 * @throws FiscalException When no usable secret exists.
	 */
	public static function from_wordpress(): self {
		$secret = defined( 'FACTOVA_SECRET' ) ? (string) constant( 'FACTOVA_SECRET' ) : (string) getenv( 'FACTOVA_SECRET' );
		if ( '' !== $secret ) {
			$raw = base64_decode( $secret, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decoding a key, not obfuscation.
			if ( false === $raw || strlen( $raw ) < 32 ) {
				throw new FiscalException( 'key_secret_format', 'FACTOVA_SECRET must be 32 bytes encoded in base64.' );
			}
			return new self( $raw, self::REF_SECRET );
		}
		return self::from_salts();
	}

	/**
	 * From the WordPress salts only, even if FACTOVA_SECRET exists (0.2.10): the key the data were sealed
	 * with before the site added FACTOVA_SECRET, used once to migrate them to the new key.
	 *
	 * @since 0.2.10
	 *
	 * @throws FiscalException When the salts are missing or the sample ones.
	 */
	public static function from_salts(): self {
		if ( self::weak_salts() ) {
			// AUDITORIA M6: with missing or sample salts the key would be public.
			throw new FiscalException( 'key_weak', 'AUTH_KEY/SECURE_AUTH_SALT are missing or the sample ones: define FACTOVA_SECRET.' );
		}
		$salts = (string) constant( 'AUTH_KEY' ) . (string) constant( 'SECURE_AUTH_SALT' );
		return new self( hash( 'sha256', $salts, true ) . $salts, self::REF_SALTS );
	}

	/**
	 * The key of the salts when FACTOVA_SECRET is in use, or null (no secret, or unusable salts).
	 *
	 * @since 0.2.10
	 */
	public static function salts_behind_secret(): ?self {
		if ( ! self::has_secret() || self::weak_salts() ) {
			return null;
		}
		try {
			return self::from_salts();
		} catch ( FiscalException $e ) {
			return null;
		}
	}

	/**
	 * Whether FACTOVA_SECRET is defined (constant or environment).
	 */
	public static function has_secret(): bool {
		return ( defined( 'FACTOVA_SECRET' ) && '' !== (string) constant( 'FACTOVA_SECRET' ) ) || '' !== (string) getenv( 'FACTOVA_SECRET' );
	}

	/**
	 * Whether the WordPress salts cannot be used as key material: missing, short or the sample value.
	 */
	public static function weak_salts(): bool {
		foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_SALT' ) as $name ) {
			$value = defined( $name ) ? (string) constant( $name ) : '';
			if ( strlen( $value ) < 32 || str_contains( $value, 'put your unique phrase here' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Problem that prevents deriving a safe key, or null (checked without throwing).
	 */
	public static function problem(): ?string {
		if ( self::has_secret() ) {
			try {
				self::from_wordpress();
				return null;
			} catch ( FiscalException $e ) {
				return 'secret_format';
			}
		}
		return self::weak_salts() ? 'secret_required' : null;
	}

	/**
	 * Origin of the master secret.
	 */
	public function ref(): string {
		return $this->ref;
	}

	/**
	 * 32-byte key for a purpose.
	 *
	 * @param string $purpose One of the PURPOSE_* constants.
	 */
	public function key( string $purpose ): string {
		return hash_hkdf( 'sha256', $this->master, 32, $purpose, 'factova' );
	}

	/**
	 * Generates a value for FACTOVA_SECRET (the wizard shows it; the plugin never writes wp-config.php).
	 */
	public static function generate_secret(): string {
		return base64_encode( random_bytes( 32 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encoding a key.
	}
}
