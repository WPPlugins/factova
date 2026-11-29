<?php
/**
 * Certificate not available.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Credentials;

defined( 'ABSPATH' ) || exit;

/**
 * The stored certificate cannot be used: sending pauses (`paused_reason = cert`), issuing goes on.
 *
 * @since 0.2.0
 */
final class CredentialUnavailableException extends \RuntimeException {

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
