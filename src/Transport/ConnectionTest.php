<?php
/**
 * Connection test of the setup wizard.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Transport;

use Factova\Credentials\Credential;
use Factova\Fiscal\Environment;

defined( 'ABSPATH' ) || exit;

/**
 * ARCHITECTURE § 7.2 step 8, decision taken in L8 (discrepancy § 13.6): **handshake only**. The test is
 * a GET of the service description (`?wsdl`) with the client certificate, without a body:
 *
 * - it proves what can fail on a server (cURL and OpenSSL, the CA bundle, the firewall, the
 *   certificate and its key, and that the AEAT accepts the certificate in the mutual TLS handshake);
 * - it sends **no** fiscal data and creates **no** record: an empty RegFactuSistemaFacturacion does not
 *   validate against the XSD (RegistroFactura is required), so "an empty submission" would be a
 *   deliberately wrong message, and a ConsultaFactuSistemaFacturacion would read the taxpayer's
 *   invoices, which is a reconciliation service, not a connection test;
 * - what it cannot prove (that the certificate may submit for the issuer's NIF) is checked offline
 *   (subject NIF = issuer NIF, or a representative certificate) and confirmed by the first answer of
 *   the AEAT, which the Overview shows.
 *
 * Any HTTP status means the TLS handshake with the client certificate succeeded; status 0 is a
 * failure before or during the handshake.
 *
 * @since 0.5.0
 */
final class ConnectionTest {

	/**
	 * Constructor.
	 *
	 * @param WpMtlsHttp $http HTTP client.
	 */
	public function __construct( private WpMtlsHttp $http ) {
	}

	/**
	 * Runs the test.
	 *
	 * @param Environment $environment Environment.
	 * @param Credential  $credential  Certificate.
	 * @param string|null $url         URL (tests only; null: the endpoint of the environment).
	 * @return array{ok: bool, url: string, status: int, error: string, code: string, tested_at_gmt: string}
	 */
	public function run( Environment $environment, Credential $credential, ?string $url = null ): array {
		$url      = $url ?? Endpoints::for( $environment, Credential::KIND_SEAL === $credential->kind )->url . '?wsdl';
		$response = $this->http->get( $url, $credential );
		return array(
			'ok'            => $response->status > 0,
			'url'           => $url,
			'status'        => $response->status,
			'error'         => HttpResponse::mask_paths( (string) $response->error ),
			'code'          => $response->status > 0 ? 'ok' : self::classify( (string) $response->error ),
			'tested_at_gmt' => gmdate( 'Y-m-d H:i:s' ),
		);
	}

	/**
	 * Kind of failure, so the screen can explain it in plain words and say what to do (UX A2). The
	 * raw text stays available as technical detail.
	 *
	 * @param string $error Raw error of the transport (WordPress HTTP API, cURL or the injector).
	 * @return string blocked|timeout|dns|connect|tls|certificate|unknown.
	 */
	public static function classify( string $error ): string {
		$text = strtolower( $error );
		$map  = array(
			'blocked'     => array( 'blocked requests through http', 'wp_http_block_external' ),
			'timeout'     => array( 'curl error 28', 'timed out', 'timeout' ),
			'dns'         => array( 'curl error 6:', 'could not resolve', 'resolve host' ),
			'connect'     => array( 'curl error 7:', 'failed to connect', 'connection refused', "couldn't connect" ),
			'certificate' => array( 'curl error 58', 'unable to set private key', 'could not load pem', 'pkcs12', 'certificate unavailable', 'bad decrypt' ),
			'tls'         => array( 'curl error 35', 'curl error 56', 'curl error 60', 'ssl', 'tls', 'handshake', 'certificate' ),
		);
		foreach ( $map as $code => $needles ) {
			foreach ( $needles as $needle ) {
				if ( str_contains( $text, $needle ) ) {
					return $code;
				}
			}
		}
		return 'unknown';
	}
}
