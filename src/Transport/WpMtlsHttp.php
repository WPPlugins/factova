<?php
/**
 * Mutual TLS over the WordPress HTTP API.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Transport;

use Factova\Credentials\Credential;

defined( 'ABSPATH' ) || exit;

/**
 * Uses wp_remote_post() with `sslverify = true` and the WordPress CA bundle; the client certificate is
 * added to the cURL handle in `http_api_curl`, only for this request (matched by URL and a one-time
 * token in the request arguments, never sent over the wire), and the callback is removed right
 * after (ARCHITECTURE § 3.5).
 *
 * @since 0.2.0
 */
final class WpMtlsHttp implements MtlsHttp {

	/**
	 * Constructor.
	 *
	 * @param CurlCertInjector $injector Certificate injector.
	 * @param string|null      $ca_file  CA bundle (null: the one of WordPress).
	 */
	public function __construct( private CurlCertInjector $injector, private ?string $ca_file = null ) {
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string                $url        URL.
	 * @param string                $body       Body.
	 * @param array<string, string> $headers    Headers.
	 * @param Credential            $credential Credential.
	 * @param int                   $timeout    Seconds.
	 */
	public function post( string $url, string $body, array $headers, Credential $credential, int $timeout = 60 ): HttpResponse {
		return $this->request( 'POST', $url, $body, $headers, $credential, $timeout );
	}

	/**
	 * GET with the client certificate and without any body: used by the connection test of the setup
	 * wizard (ARCHITECTURE § 7.2 step 8), which only proves the mutual TLS handshake.
	 *
	 * @param string     $url        URL.
	 * @param Credential $credential Credential.
	 * @param int        $timeout    Seconds.
	 */
	public function get( string $url, Credential $credential, int $timeout = 20 ): HttpResponse {
		return $this->request( 'GET', $url, '', array(), $credential, $timeout );
	}

	/**
	 * Request with the certificate attached to the cURL handle of this request only.
	 *
	 * @param string                $method     Method.
	 * @param string                $url        URL.
	 * @param string                $body       Body.
	 * @param array<string, string> $headers    Headers.
	 * @param Credential            $credential Credential.
	 * @param int                   $timeout    Seconds.
	 */
	private function request( string $method, string $url, string $body, array $headers, Credential $credential, int $timeout ): HttpResponse {
		$token    = bin2hex( random_bytes( 16 ) );
		$injector = $this->injector;
		$applied  = false;
		$error    = null;

		$callback = static function ( $handle, $args, $request_url ) use ( $url, $token, $credential, $injector, &$applied, &$error ): void {
			if ( $request_url !== $url || ! is_array( $args ) || ( $args['factova_token'] ?? '' ) !== $token || ! $handle instanceof \CurlHandle ) {
				return;
			}
			try {
				$injector->apply( $handle, $credential );
				$applied = true;
			} catch ( \RuntimeException $e ) {
				$error = $e->getMessage();
			}
		};

		add_action( 'http_api_curl', $callback, 10, 3 );
		try {
			$args = array(
				'method'          => $method,
				'headers'         => $headers,
				'timeout'         => $timeout,
				'redirection'     => 0,
				'sslverify'       => true,
				'sslcertificates' => $this->ca_file ?? ABSPATH . WPINC . '/certificates/ca-bundle.crt',
				'factova_token'   => $token,
			);
			if ( 'POST' === $method ) {
				$args['body'] = $body;
			}
			$response = wp_remote_request( $url, $args );
		} finally {
			remove_action( 'http_api_curl', $callback, 10 );
			$injector->cleanup();
		}

		if ( null !== $error ) {
			return new HttpResponse( 0, '', HttpResponse::mask_paths( $error ) );
		}
		if ( is_wp_error( $response ) ) {
			return new HttpResponse( 0, '', HttpResponse::mask_paths( $response->get_error_message() ) );
		}
		if ( ! $applied ) {
			return new HttpResponse( 0, '', 'The client certificate could not be attached (cURL transport not used).' );
		}
		$date = wp_remote_retrieve_header( $response, 'date' );
		return new HttpResponse( (int) wp_remote_retrieve_response_code( $response ), (string) wp_remote_retrieve_body( $response ), null, is_string( $date ) && '' !== $date ? $date : null );
	}
}
