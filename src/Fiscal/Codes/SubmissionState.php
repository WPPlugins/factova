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
 * Global state of a submission (`EstadoEnvioType`, list L18) [V].
 *
 * @since 0.1.0
 */
enum SubmissionState: string {

	case CORRECT           = 'Correcto';
	case PARTIALLY_CORRECT = 'ParcialmenteCorrecto';
	case INCORRECT         = 'Incorrecto';
}
