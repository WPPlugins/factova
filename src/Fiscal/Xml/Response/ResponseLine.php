<?php
/**
 * One RespuestaLinea.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Xml\Response;

use Factova\Fiscal\Codes\OperationType;
use Factova\Fiscal\Codes\RecordState;

defined( 'ABSPATH' ) || exit;

/**
 * Result for one record (XSD `RespuestaExpedidaType`) [V]. Records are matched by IDFactura **and**
 * operation type (alta or anulación), because both can share the same IDFactura.
 *
 * @since 0.1.0
 */
final class ResponseLine {

	/**
	 * AEAT code for "Registro de facturación duplicado" (errores.properties) [V].
	 */
	public const ERROR_DUPLICATE = 3000;

	/**
	 * Constructor.
	 *
	 * @param string             $issuer_nif           IDFactura/IDEmisorFactura.
	 * @param string             $num_serie            IDFactura/NumSerieFactura.
	 * @param string             $issue_date           IDFactura/FechaExpedicionFactura (DD-MM-AAAA).
	 * @param OperationType      $operation            Operacion/TipoOperacion.
	 * @param string|null        $correction           Operacion/Subsanacion.
	 * @param string|null        $previous_rejection   Operacion/RechazoPrevio.
	 * @param string|null        $without_prior        Operacion/SinRegistroPrevio.
	 * @param string|null        $external_ref         RefExterna.
	 * @param RecordState        $state                EstadoRegistro.
	 * @param int|null           $error_code           CodigoErrorRegistro.
	 * @param string|null        $error_text           DescripcionErrorRegistro.
	 * @param DuplicateInfo|null $duplicate            RegistroDuplicado.
	 */
	public function __construct(
		public readonly string $issuer_nif,
		public readonly string $num_serie,
		public readonly string $issue_date,
		public readonly OperationType $operation,
		public readonly ?string $correction,
		public readonly ?string $previous_rejection,
		public readonly ?string $without_prior,
		public readonly ?string $external_ref,
		public readonly RecordState $state,
		public readonly ?int $error_code,
		public readonly ?string $error_text,
		public readonly ?DuplicateInfo $duplicate
	) {
	}

	/**
	 * Matching key: NIF | number | date | operation.
	 */
	public function key(): string {
		return self::make_key( $this->issuer_nif, $this->num_serie, $this->issue_date, $this->operation );
	}

	/**
	 * Builds a matching key for a local record.
	 *
	 * @param string        $issuer_nif NIF.
	 * @param string        $num_serie  Series and number.
	 * @param string        $issue_date DD-MM-AAAA.
	 * @param OperationType $operation  Operation.
	 */
	public static function make_key( string $issuer_nif, string $num_serie, string $issue_date, OperationType $operation ): string {
		return implode( '|', array( $issuer_nif, trim( $num_serie ), $issue_date, $operation->value ) );
	}

	/**
	 * Whether the record was rejected because it already exists at the AEAT.
	 */
	public function is_duplicate(): bool {
		return null !== $this->duplicate || self::ERROR_DUPLICATE === $this->error_code;
	}
}
