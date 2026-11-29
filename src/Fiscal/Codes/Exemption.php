<?php
/**
 * AEAT list L10: OperacionExenta.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Codes;

defined( 'ABSPATH' ) || exit;

/**
 * Exemption cause (list L10 and the XSD `OperacionExentaType`) [V].
 *
 * E1-E6 for IVA (arts. 20, 21, 22, 23-24, 25 and others of Ley 37/1992). E7 and E8 exist in the
 * XSD for IGIC only (validations 15.5).
 *
 * @since 0.1.0
 */
enum Exemption: string {

	case E1 = 'E1';
	case E2 = 'E2';
	case E3 = 'E3';
	case E4 = 'E4';
	case E5 = 'E5';
	case E6 = 'E6';
	case E7 = 'E7';
	case E8 = 'E8';

	/**
	 * Values admitted for IVA (E1-E6; E7 and E8 are IGIC only, validations 15.5) [V]. Lite 0.2.8
	 * (AUDITORIA-0.2.8-B B-B4): the tax mapping screen and the server use this same list.
	 *
	 * @return self[]
	 */
	public static function for_iva(): array {
		return array_values( array_filter( self::cases(), static fn( self $e ): bool => self::E7 !== $e && self::E8 !== $e ) );
	}
}
