<?php
/**
 * AEAT list L1: Impuesto.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Codes;

defined( 'ABSPATH' ) || exit;

/**
 * Tax (list L1, `ImpuestoType`) [V]. When the element is absent the AEAT assumes 01 (IVA).
 *
 * @since 0.1.0
 */
enum Tax: string {

	case IVA   = '01';
	case IPSI  = '02';
	case IGIC  = '03';
	case OTHER = '05';

	/**
	 * Whether the regime key is mandatory and must be validated against L8A/L8B (validations 15.6).
	 */
	public function has_regime_key(): bool {
		return self::OTHER !== $this;
	}
}
