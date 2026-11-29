<?php
/**
 * AEAT list L9: CalificacionOperacion.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Codes;

defined( 'ABSPATH' ) || exit;

/**
 * Operation qualification (list L9, `CalificacionOperacionType`) [V].
 *
 * @since 0.1.0
 */
enum Qualification: string {

	/** Sujeta y no exenta, sin inversión del sujeto pasivo. */
	case S1 = 'S1';

	/** Sujeta y no exenta, con inversión del sujeto pasivo. */
	case S2 = 'S2';

	/** No sujeta (arts. 7, 14 y otros). */
	case N1 = 'N1';

	/** No sujeta por reglas de localización. */
	case N2 = 'N2';

	/**
	 * Whether it is a "no sujeta" qualification.
	 */
	public function is_not_subject(): bool {
		return self::N1 === $this || self::N2 === $this;
	}
}
