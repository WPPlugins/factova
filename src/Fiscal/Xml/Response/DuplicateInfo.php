<?php
/**
 * RegistroDuplicado block of a response line.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Xml\Response;

use Factova\Fiscal\Codes\DuplicateState;

defined( 'ABSPATH' ) || exit;

/**
 * Information about the record already stored when a record is rejected as duplicate
 * (XSD `RegistroDuplicadoType`; error code 3000 in errores.properties) [V].
 *
 * @since 0.1.0
 */
final class DuplicateInfo {

	/**
	 * Constructor.
	 *
	 * @param string         $request_id IdPeticionRegistroDuplicado.
	 * @param DuplicateState $state      EstadoRegistroDuplicado.
	 * @param int|null       $error_code CodigoErrorRegistro of the stored record.
	 * @param string|null    $error_text DescripcionErrorRegistro of the stored record.
	 */
	public function __construct(
		public readonly string $request_id,
		public readonly DuplicateState $state,
		public readonly ?int $error_code,
		public readonly ?string $error_text
	) {
	}
}
