<?php
/**
 * AEAT lists L8A/L8B: ClaveRegimen.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Codes;

defined( 'ABSPATH' ) || exit;

/**
 * Regime key (lists L8A for IVA and L8B for IGIC; XSD `IdOperacionesTrascendenciaTributariaType`,
 * which is the union of both) [V].
 *
 * The meaning of a value depends on the tax: e.g. 17 is OSS/IOSS for IVA but "comerciante
 * minorista" for IGIC; 18 is "recargo de equivalencia" for IVA. See DsRegistroVeriFactu.xlsx.
 *
 * @since 0.1.0
 */
enum RegimeKey: string {

	case GENERAL               = '01';
	case EXPORT                = '02';
	case REBU                  = '03';
	case INVESTMENT_GOLD       = '04';
	case TRAVEL_AGENCIES       = '05';
	case VAT_GROUP_ADVANCED    = '06';
	case CASH_ACCOUNTING       = '07';
	case IPSI_IGIC_OPERATIONS  = '08';
	case TRAVEL_AGENCIES_AGENT = '09';
	case THIRD_PARTY_FEES      = '10';
	case BUSINESS_PREMISES     = '11';
	case PUBLIC_WORKS_PENDING  = '14';
	case SUCCESSIVE_PENDING    = '15';
	case OSS_IOSS              = '17';
	case EQUIVALENCE_SURCHARGE = '18';
	case AGRICULTURE_REAGYP    = '19';
	case SIMPLIFIED            = '20';
	case IGIC_SIMPLIFIED       = '21';

	/**
	 * Values admitted for IVA (list L8A) [V].
	 *
	 * @return self[]
	 */
	public static function for_iva(): array {
		return array_values( array_filter( self::cases(), static fn( self $key ): bool => self::IGIC_SIMPLIFIED !== $key ) );
	}
}
