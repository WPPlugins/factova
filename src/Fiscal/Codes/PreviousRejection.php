<?php
/**
 * AEAT list L17: RechazoPrevio.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Codes;

defined( 'ABSPATH' ) || exit;

/**
 * Previous rejection flag of an `alta` record (list L17, `RechazoPrevioType`) [V].
 * Anulaciones only admit S and N (`RechazoPrevioAnulacionType`).
 *
 * @since 0.1.0
 */
enum PreviousRejection: string {

	/** No previous rejection. */
	case NO = 'N';

	/** There was a previous rejection and the record exists in the AEAT. */
	case YES = 'S';

	/** The record does not exist in the AEAT (e.g. the initial alta was rejected). */
	case NOT_IN_AEAT = 'X';
}
