<?php
/**
 * AEAT list L7: IDType.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Codes;

defined( 'ABSPATH' ) || exit;

/**
 * Type of foreign or alternative identifier (list L7, `PersonaFisicaJuridicaIDTypeType`) [V].
 * `01` (NIF) does not exist: Spanish NIFs go in the `NIF` element.
 *
 * @since 0.1.0
 */
enum IdType: string {

	case VAT_NUMBER           = '02';
	case PASSPORT             = '03';
	case RESIDENCE_COUNTRY    = '04';
	case RESIDENCE_CERT       = '05';
	case OTHER_DOCUMENT       = '06';
	case NOT_REGISTERED_IN_ES = '07';
}
