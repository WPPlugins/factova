<?php
/**
 * State of a duplicated record (SuministroInformacion.xsd).
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Codes;

defined( 'ABSPATH' ) || exit;

/**
 * State of the record already stored at the AEAT when a submission is rejected as duplicate
 * (`EstadoRegistroSFType`, list L21) [V]. Note the feminine forms, unlike `RecordState`.
 *
 * @since 0.1.0
 */
enum DuplicateState: string {

	case CORRECT              = 'Correcta';
	case ACCEPTED_WITH_ERRORS = 'AceptadaConErrores';
	case CANCELLED            = 'Anulada';
}
