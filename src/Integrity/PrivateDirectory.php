<?php
/**
 * Private directory in uploads.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Integrity;

defined( 'ABSPATH' ) || exit;

/**
 * `wp-content/uploads/factova-private/<random>/`, with index.php and a deny-all .htaccess; the random
 * suffix protects nginx hosts that ignore .htaccess (ARCHITECTURE § 2.7). Holds the high-water
 * marks, the certificate fallback files (seconds) and, later, the PDFs.
 *
 * @since 0.2.0
 */
final class PrivateDirectory {

	public const OPTION = 'factova_private_dir';

	/**
	 * Path (created on first use).
	 */
	public static function path(): string {
		$suffix = (string) get_option( self::OPTION, '' );
		if ( '' === $suffix ) {
			$suffix = bin2hex( random_bytes( 12 ) );
			add_option( self::OPTION, $suffix, '', false );
		}
		$uploads = wp_upload_dir( null, false );
		$base    = trailingslashit( (string) $uploads['basedir'] ) . 'factova-private';
		$dir     = $base . '/' . $suffix;
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
			foreach ( array( $base, $dir ) as $folder ) {
				// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Protection files of our own private folder.
				if ( ! file_exists( $folder . '/index.php' ) ) {
					file_put_contents( $folder . '/index.php', "<?php\n// Silence is golden.\n" );
				}
				if ( ! file_exists( $folder . '/.htaccess' ) ) {
					file_put_contents( $folder . '/.htaccess', "Require all denied\nDeny from all\n" );
				}
				// phpcs:enable
			}
		}
		return $dir;
	}
}
