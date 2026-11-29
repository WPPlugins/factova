<?php
/**
 * HTTPS POST with a client certificate.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Transport;

use Factova\Credentials\Credential;

defined( 'ABSPATH' ) || exit;

/**
 * Mutual TLS POST. Certificate verification is never disabled.
 *
 * @since 0.2.0
 */
interface MtlsHttp {

	/**
	 * Posts a body.
	 *
	 * @param string                $url        URL.
	 * @param string                $body       Body.
	 * @param array<string, string> $headers    Headers.
	 * @param Credential            $credential Client certificate.
	 * @param int                   $timeout    Seconds.
	 */
	public function post( string $url, string $body, array $headers, Credential $credential, int $timeout = 60 ): HttpResponse;
}
