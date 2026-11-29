<?php
/**
 * Client certificate for cURL.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Transport;

use Factova\Credentials\Credential;

defined( 'ABSPATH' ) || exit;

/**
 * Applies the client certificate to a cURL handle: in memory with CURLOPT_SSLCERT_BLOB /
 * CURLOPT_SSLKEY_BLOB (PHP 8.1+, libcurl 7.71+), or, when that is not available, through a PEM
 * file with 0600 permissions and a random name in the private directory, deleted right after the
 * request (ARCHITECTURE § 3.5). Shared by the WordPress and the plain cURL transports.
 *
 * @since 0.2.0
 */
final class CurlCertInjector {

	/**
	 * Temporary files to delete.
	 *
	 * @var string[]
	 */
	private array $files = array();

	/**
	 * Constructor.
	 *
	 * @param string $temp_dir   Private directory for the fallback.
	 * @param bool   $force_file Use the file fallback even if blobs are available (tests).
	 */
	public function __construct( private string $temp_dir, private bool $force_file = false ) {
	}

	/**
	 * Whether in-memory certificates are available.
	 */
	public static function blobs_supported(): bool {
		if ( ! defined( 'CURLOPT_SSLCERT_BLOB' ) || ! function_exists( 'curl_version' ) ) {
			return false;
		}
		$version = curl_version();
		return is_array( $version ) && version_compare( (string) $version['version'], '7.71.0', '>=' );
	}

	/**
	 * Mode that will be used.
	 */
	public function mode(): string {
		return ( ! $this->force_file && self::blobs_supported() ) ? 'blob' : 'file';
	}

	/**
	 * Configures the handle.
	 *
	 * @param \CurlHandle $handle     Handle.
	 * @param Credential  $credential Credential.
	 * @throws \RuntimeException When the fallback file cannot be written.
	 */
	public function apply( \CurlHandle $handle, Credential $credential ): void {
		curl_setopt( $handle, CURLOPT_SSLCERTTYPE, 'PEM' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- mTLS with the certificate in memory: WordPress's HTTP API (http_api_curl) has no option for a client certificate.
		curl_setopt( $handle, CURLOPT_SSLKEYTYPE, 'PEM' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- mTLS with the certificate in memory: WordPress's HTTP API (http_api_curl) has no option for a client certificate.
		if ( 'blob' === $this->mode() ) {
			curl_setopt( $handle, CURLOPT_SSLCERT_BLOB, $credential->cert_chain_pem() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- mTLS with the certificate in memory: WordPress's HTTP API (http_api_curl) has no option for a client certificate.
			curl_setopt( $handle, CURLOPT_SSLKEY_BLOB, $credential->key_pem() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- mTLS with the certificate in memory: WordPress's HTTP API (http_api_curl) has no option for a client certificate.
			return;
		}
		if ( ! is_dir( $this->temp_dir ) && ! mkdir( $this->temp_dir, 0700, true ) && ! is_dir( $this->temp_dir ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Private 0700 directory; shared core that also runs without WordPress (no wp_mkdir_p()).
			throw new \RuntimeException( 'Private directory not writable.' );
		}
		$path  = rtrim( $this->temp_dir, '/' ) . '/' . bin2hex( random_bytes( 16 ) ) . '.pem';
		$umask = umask( 0077 );
		$ok    = file_put_contents( $path, $credential->cert_chain_pem() . $credential->key_pem() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- 0600 temporary file, deleted in cleanup().
		umask( $umask );
		if ( false === $ok ) {
			throw new \RuntimeException( 'Cannot write the temporary certificate file.' );
		}
		chmod( $path, 0600 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- The private key file must be readable only by the PHP user.
		$this->files[] = $path;
		curl_setopt( $handle, CURLOPT_SSLCERT, $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- mTLS with the certificate in memory: WordPress's HTTP API (http_api_curl) has no option for a client certificate.
		curl_setopt( $handle, CURLOPT_SSLKEY, $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- mTLS with the certificate in memory: WordPress's HTTP API (http_api_curl) has no option for a client certificate.
	}

	/**
	 * Deletes the temporary files (call in a finally block).
	 */
	public function cleanup(): void {
		foreach ( $this->files as $file ) {
			if ( is_file( $file ) ) {
				file_put_contents( $file, str_repeat( "\0", (int) filesize( $file ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Overwrite before unlink.
				if ( function_exists( 'wp_delete_file' ) ) {
					wp_delete_file( $file );
				} else {
					unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Shared core without WordPress (workers, PrestaShop); in WordPress wp_delete_file() above.
				}
			}
		}
		$this->files = array();
	}
}
