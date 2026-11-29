<?php
/**
 * HTTP response.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Transport;

defined( 'ABSPATH' ) || exit;

/**
 * Raw result of an HTTPS exchange.
 *
 * @since 0.2.0
 */
final class HttpResponse {

	/**
	 * Constructor.
	 *
	 * @param int         $status      HTTP status (0 on transport error).
	 * @param string      $body        Body.
	 * @param string|null $error       Transport error (DNS, TLS, timeout…), or null.
	 * @param string|null $server_date `Date` header, to detect clock drift.
	 */
	public function __construct(
		public readonly int $status,
		public readonly string $body,
		public readonly ?string $error = null,
		public readonly ?string $server_date = null
	) {
	}

	/**
	 * A transport error without file paths (AUDITORIA-FINAL U-4): cURL may name the temporary PEM
	 * file of the certificate. Absolute paths (Unix or Windows) become «[ruta]»; URLs stay.
	 *
	 * @param string $error Raw error.
	 */
	public static function mask_paths( string $error ): string {
		// Windows: C:\dir\file. Unix: /dir/file (two segments or more), not preceded by «:/» or a word
		// character, so https://host/path is kept.
		$error = (string) preg_replace( '#\b[A-Za-z]:\\\\[^\s\'",;)]+#', '[ruta]', $error );
		return (string) preg_replace( '#(?<![:/\w.])/(?:[^\s/\'"]+/)+[^\s/\'",;)]*#', '[ruta]', $error );
	}
}
