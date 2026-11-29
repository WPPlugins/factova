<?php
/**
 * Parsed AEAT response.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Xml\Response;

use Factova\Fiscal\Codes\SubmissionState;

defined( 'ABSPATH' ) || exit;

/**
 * Either a business response (`RespuestaRegFactuSistemaFacturacion`) or a SOAP Fault.
 *
 * @since 0.1.0
 */
final class ParsedResponse {

	/**
	 * Wait time applied when the response does not bring one (art. 16.2 Orden HAC/1177/2024) [V].
	 */
	public const DEFAULT_WAIT_SECONDS = 60;

	/**
	 * Constructor.
	 *
	 * @param SoapFault|null       $fault            Fault, or null for a business response.
	 * @param SubmissionState|null $state            EstadoEnvio.
	 * @param int                  $wait_seconds     TiempoEsperaEnvio (seconds).
	 * @param string|null          $csv              CSV (absent when every record is rejected).
	 * @param string|null          $presenter_nif    DatosPresentacion/NIFPresentador.
	 * @param string|null          $presented_at     DatosPresentacion/TimestampPresentacion (as received).
	 * @param ResponseLine[]       $lines            RespuestaLinea.
	 */
	public function __construct(
		public readonly ?SoapFault $fault,
		public readonly ?SubmissionState $state = null,
		public readonly int $wait_seconds = self::DEFAULT_WAIT_SECONDS,
		public readonly ?string $csv = null,
		public readonly ?string $presenter_nif = null,
		public readonly ?string $presented_at = null,
		public readonly array $lines = array()
	) {
	}

	/**
	 * Whether it is a SOAP Fault.
	 */
	public function is_fault(): bool {
		return null !== $this->fault;
	}

	/**
	 * Lines indexed by matching key (see ResponseLine::key()).
	 *
	 * @return array<string, ResponseLine>
	 */
	public function lines_by_key(): array {
		$indexed = array();
		foreach ( $this->lines as $line ) {
			$indexed[ $line->key() ] = $line;
		}
		return $indexed;
	}
}
