<?php
/**
 * PKCS#12 error.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Credentials\Pkcs12;

defined( 'ABSPATH' ) || exit;

/**
 * Error reading a certificate file. `reason()` tells the admin which guidance to show.
 *
 * @since 0.2.0
 */
final class Pkcs12Exception extends \RuntimeException {

	public const BAD_PASSWORD = 'bad_password';
	public const UNSUPPORTED  = 'unsupported_algorithm';
	public const NO_KEY       = 'no_key';
	public const MALFORMED    = 'asn1';

	/**
	 * Constructor.
	 *
	 * @param string $reason  Reason.
	 * @param string $message Technical message.
	 */
	public function __construct( private string $reason, string $message ) {
		parent::__construct( $message );
	}

	/**
	 * Reason.
	 */
	public function reason(): string {
		return $this->reason;
	}
}
