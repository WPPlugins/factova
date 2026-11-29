<?php
/**
 * Subsanacion / RechazoPrevio / SinRegistroPrevio combinations.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Rules;

use Factova\Fiscal\Codes\PreviousRejection;

defined( 'ABSPATH' ) || exit;

/**
 * The admissible operations of the validations annex 6 and web services spec 9.1-9.2 [V]:
 *
 * | Case                                                        | Subsanacion | RechazoPrevio | SinRegistroPrevio |
 * |-------------------------------------------------------------|-------------|---------------|-------------------|
 * | Alta inicial                                                | (absent)    | (absent)      | —                 |
 * | Subsanación of a record stored at the AEAT                  | S           | (absent)      | —                 |
 * | Alta after the initial alta was rejected (not at the AEAT)  | S           | X             | —                 |
 * | Subsanación after a rejected subsanación (stored at AEAT)   | S           | S             | —                 |
 * | Anulación                                                   | —           | (absent)      | (absent)          |
 * | Anulación after a rejected anulación                        | —           | S             | (absent)          |
 * | Anulación of a record not at the AEAT                       | —           | (absent)      | S                 |
 * | Same, after that anulación was rejected                     | —           | S             | S                 |
 *
 * @since 0.1.0
 */
final class CorrectionFlags {

	/**
	 * Flags for a new alta that corrects a previous one.
	 *
	 * @param bool $stored_at_aeat                 Whether some alta of this invoice was accepted (with or without errors).
	 * @param bool $last_correction_was_rejected   Whether the last correction of an accepted record was rejected.
	 * @return array{correction: bool, previous_rejection: ?PreviousRejection}
	 */
	public static function for_alta_correction( bool $stored_at_aeat, bool $last_correction_was_rejected ): array {
		if ( ! $stored_at_aeat ) {
			return array(
				'correction'         => true,
				'previous_rejection' => PreviousRejection::NOT_IN_AEAT,
			);
		}
		return array(
			'correction'         => true,
			'previous_rejection' => $last_correction_was_rejected ? PreviousRejection::YES : null,
		);
	}

	/**
	 * Flags for an anulación.
	 *
	 * @param bool $alta_stored_at_aeat       Whether the AEAT has the invoice (an alta was accepted).
	 * @param bool $previous_anulacion_failed Whether a previous anulación of this invoice was rejected.
	 * @return array{without_prior: bool, previous_rejection: bool}
	 */
	public static function for_anulacion( bool $alta_stored_at_aeat, bool $previous_anulacion_failed ): array {
		return array(
			'without_prior'      => ! $alta_stored_at_aeat,
			'previous_rejection' => $previous_anulacion_failed,
		);
	}
}
