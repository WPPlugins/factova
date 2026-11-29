<?php
/**
 * Billing record of type anulación (RegistroAnulacion).
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Records;

use Factova\Fiscal\Format;

defined( 'ABSPATH' ) || exit;

/**
 * Everything needed to generate one `RegistroAnulacion` (XSD `RegistroFacturacionAnulacionType`) [V].
 *
 * `GeneradoPor` and `Generador` go together (validations 3.1.4.2-3) [V]: when the issuer itself
 * cancels, both are omitted, as in the AEAT example 9.2.1.1.
 *
 * @since 0.1.0
 */
final class AnulacionRecord {

	/**
	 * RefExterna, sanitised (max. 60) or null.
	 *
	 * @var string|null
	 */
	public readonly ?string $external_ref;

	/**
	 * Constructor.
	 *
	 * @param InvoiceId          $cancelled           IDFactura of the cancelled invoice.
	 * @param ChainLink          $chain               Encadenamiento.
	 * @param SoftwareIdentity   $software            SistemaInformatico.
	 * @param \DateTimeImmutable $generated_at        FechaHoraHusoGenRegistro.
	 * @param string|null        $external_ref        RefExterna.
	 * @param bool               $without_prior       SinRegistroPrevio = S.
	 * @param bool               $previous_rejection  RechazoPrevio = S.
	 */
	public function __construct(
		public readonly InvoiceId $cancelled,
		public readonly ChainLink $chain,
		public readonly SoftwareIdentity $software,
		public readonly \DateTimeImmutable $generated_at,
		?string $external_ref = null,
		public readonly bool $without_prior = false,
		public readonly bool $previous_rejection = false
	) {
		$this->external_ref = null === $external_ref ? null : Format::text( $external_ref, 60 );
	}
}
