<?php
/**
 * AEAT list L3: TipoRectificativa.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Codes;

defined( 'ABSPATH' ) || exit;

/**
 * Corrective invoice kind (list L3, `ClaveTipoRectificativaType`) [V].
 *
 * @since 0.1.0
 */
enum RectificationType: string {

	/** Por sustitución. */
	case SUBSTITUTION = 'S';

	/** Por diferencias. */
	case DIFFERENCES = 'I';
}
