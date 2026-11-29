<?php
/**
 * Exception of the fiscal core.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown when a value object, a record or a message breaks an AEAT rule. Messages are technical
 * (English, not translated, never printed raw): the admin layer maps the code to a translated text.
 *
 * @since 0.1.0
 */
class FiscalException extends \InvalidArgumentException {

	/**
	 * Machine-readable reason.
	 *
	 * @var string
	 */
	private string $reason;

	/**
	 * Constructor.
	 *
	 * @param string $reason  Machine-readable reason, e.g. `num_serie_chars`.
	 * @param string $message Technical message.
	 */
	public function __construct( string $reason, string $message ) {
		parent::__construct( $message );
		$this->reason = $reason;
	}

	/**
	 * Machine-readable reason.
	 */
	public function reason(): string {
		return $this->reason;
	}
}
