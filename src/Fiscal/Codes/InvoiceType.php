<?php
/**
 * AEAT list L2: TipoFactura.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Codes;

defined( 'ABSPATH' ) || exit;

/**
 * Invoice type (list L2, `ClaveTipoFacturaType` in SuministroInformacion.xsd) [V].
 *
 * @since 0.1.0
 */
enum InvoiceType: string {

	case F1 = 'F1';
	case F2 = 'F2';
	case F3 = 'F3';
	case R1 = 'R1';
	case R2 = 'R2';
	case R3 = 'R3';
	case R4 = 'R4';
	case R5 = 'R5';

	/**
	 * Whether it is a corrective invoice (R1-R5).
	 */
	public function is_rectificative(): bool {
		return str_starts_with( $this->value, 'R' );
	}

	/**
	 * Whether `Destinatarios` is mandatory (validations 3.1.3.13: F1, F3, R1-R4) [V].
	 */
	public function requires_recipient(): bool {
		return in_array( $this, array( self::F1, self::F3, self::R1, self::R2, self::R3, self::R4 ), true );
	}

	/**
	 * Whether `Destinatarios` is forbidden (validations 3.1.3.13: F2 and R5) [V].
	 */
	public function forbids_recipient(): bool {
		return self::F2 === $this || self::R5 === $this;
	}

	/**
	 * Whether it is a simplified invoice or its corrective (F2, R5).
	 */
	public function is_simplified(): bool {
		return self::F2 === $this || self::R5 === $this;
	}
}
