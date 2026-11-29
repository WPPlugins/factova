<?php
/**
 * Alternative identifier (IDOtro).
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Records;

use Factova\Fiscal\Codes\IdType;
use Factova\Fiscal\FiscalException;

defined( 'ABSPATH' ) || exit;

/**
 * Identifier other than a Spanish NIF (XSD `IDOtroType`) [V].
 *
 * @since 0.1.0
 */
final class OtherId {

	/**
	 * Constructor.
	 *
	 * @param IdType      $id_type Type (list L7).
	 * @param string      $id      Identifier (max. 20 characters).
	 * @param string|null $country ISO 3166-1 alpha-2 code; optional only for IDType 02 (validations 3.1.3.13) [V].
	 * @throws FiscalException When a value breaks the schema or the validations.
	 */
	public function __construct(
		public readonly IdType $id_type,
		public readonly string $id,
		public readonly ?string $country = null
	) {
		if ( '' === $id || strlen( $id ) > 20 || trim( $id ) !== $id ) {
			throw new FiscalException( 'other_id_length', 'IDOtro/ID must have between 1 and 20 characters.' );
		}
		if ( null !== $country && ! preg_match( '/^[A-Z]{2}$/', $country ) ) {
			throw new FiscalException( 'other_id_country', 'CodigoPais must be an ISO 3166-1 alpha-2 code.' );
		}
		if ( null === $country && IdType::VAT_NUMBER !== $id_type ) {
			throw new FiscalException( 'other_id_country', 'CodigoPais is required unless IDType is 02.' );
		}
		if ( 'ES' === $country && ! in_array( $id_type, array( IdType::PASSPORT, IdType::NOT_REGISTERED_IN_ES ), true ) ) {
			throw new FiscalException( 'other_id_es', 'With CodigoPais ES, IDType must be 03 or 07; Spanish NIFs go in the NIF element.' );
		}
		if ( IdType::NOT_REGISTERED_IN_ES === $id_type && 'ES' !== $country ) {
			throw new FiscalException( 'other_id_07', 'IDType 07 requires CodigoPais ES.' );
		}
	}
}
