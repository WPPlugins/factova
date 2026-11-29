<?php
/**
 * SOAP Fault returned by the AEAT.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Xml\Response;

defined( 'ABSPATH' ) || exit;

/**
 * Whole submission rejected (schema or header error). Web services spec § 5.1 [V]: a `Server`
 * fault means "send again"; a `Client` fault means "fix the message before sending again".
 *
 * @since 0.1.0
 */
final class SoapFault {

	/**
	 * Constructor.
	 *
	 * @param string   $code      faultcode without prefix: `Client`, `Server` or other.
	 * @param string   $message   faultstring.
	 * @param int|null $aeat_code AEAT error code found in the faultstring (`Codigo[4104]`), if any.
	 */
	public function __construct(
		public readonly string $code,
		public readonly string $message,
		public readonly ?int $aeat_code
	) {
	}

	/**
	 * Whether it is a server-side fault (retry as an incident).
	 */
	public function is_server(): bool {
		return 'Server' === $this->code;
	}

	/**
	 * Whether it is a client-side fault (the message must be fixed).
	 */
	public function is_client(): bool {
		return 'Client' === $this->code;
	}
}
