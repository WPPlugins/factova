<?php
/**
 * Response states (RespuestaSuministro.xsd).
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Codes;

defined( 'ABSPATH' ) || exit;

/**
 * State of one record in a response (`EstadoRegistroType`, list L19) [V].
 *
 * @since 0.1.0
 */
enum RecordState: string {

	case CORRECT              = 'Correcto';
	case ACCEPTED_WITH_ERRORS = 'AceptadoConErrores';
	case INCORRECT            = 'Incorrecto';

	/**
	 * Whether the AEAT stored the record.
	 */
	public function is_accepted(): bool {
		return self::INCORRECT !== $this;
	}
}
