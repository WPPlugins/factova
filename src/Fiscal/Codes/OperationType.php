<?php
/**
 * Operation of a response line (SuministroInformacion.xsd).
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Codes;

defined( 'ABSPATH' ) || exit;

/**
 * Operation reported in each response line (`TipoOperacionType`, list L22) [V].
 *
 * @since 0.1.0
 */
enum OperationType: string {

	case ALTA      = 'Alta';
	case ANULACION = 'Anulacion';
}
