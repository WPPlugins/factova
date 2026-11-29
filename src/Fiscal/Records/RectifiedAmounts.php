<?php
/**
 * Amounts of the invoice being replaced (ImporteRectificacion).
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Records;

use Factova\Fiscal\Money;

defined( 'ABSPATH' ) || exit;

/**
 * `ImporteRectificacion` of a corrective invoice by substitution (XSD `DesgloseRectificacionType`) [V].
 *
 * @since 0.1.0
 */
final class RectifiedAmounts {

	/**
	 * Constructor.
	 *
	 * @param Money      $base     BaseRectificada.
	 * @param Money      $quota    CuotaRectificada.
	 * @param Money|null $re_quota CuotaRecargoRectificado.
	 */
	public function __construct(
		public readonly Money $base,
		public readonly Money $quota,
		public readonly ?Money $re_quota = null
	) {
	}
}
