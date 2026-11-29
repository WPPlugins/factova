<?php
/**
 * Secret of the site for tokens that must survive a change of the integrity key.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Integrity;

defined( 'ABSPATH' ) || exit;

/**
 * AUDITORIA B1 point 4: the copy fingerprint (CloneGuard) and the names of the stored PDFs must not
 * depend on the integrity key, or rotating the WordPress salts would flag a false copy and regenerate
 * the customers' PDFs. They use this random secret, stored once in a non-autoloaded option. It
 * protects nothing fiscal: it only makes names unguessable and fingerprints stable.
 *
 * @since 0.6.0
 */
final class SiteSecret {

	public const OPTION = 'factova_site_secret';

	/**
	 * HMAC-SHA256 of some data with the secret of the site.
	 *
	 * @param string $data Data.
	 */
	public static function token( string $data ): string {
		$secret = (string) get_option( self::OPTION, '' );
		if ( '' === $secret ) {
			$secret = bin2hex( random_bytes( 32 ) );
			add_option( self::OPTION, $secret, '', false );
			$secret = (string) get_option( self::OPTION, $secret );
		}
		return hash_hmac( 'sha256', $data, $secret );
	}
}
