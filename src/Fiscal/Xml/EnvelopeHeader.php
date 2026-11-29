<?php
/**
 * Header (Cabecera) of a submission.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Xml;

use Factova\Fiscal\FiscalException;
use Factova\Fiscal\Format;
use Factova\Fiscal\Records\InvoiceId;

defined( 'ABSPATH' ) || exit;

/**
 * `Cabecera` (XSD `CabeceraType`) [V]: ObligadoEmision, optional Representante and, in voluntary
 * VERI*FACTU submissions, `RemisionVoluntaria/Incidencia = S` when the sending was affected by a
 * technical incident (DsRegistroVeriFactu.xlsx, Cabecera) [V].
 *
 * `FechaFinVeriFactu` (giving up VERI*FACTU) and `RemisionRequerimiento` (NO VERI*FACTU) are not
 * supported: Factova only works as VERI*FACTU (D2).
 *
 * @since 0.1.0
 */
final class EnvelopeHeader {

	/**
	 * ObligadoEmision/NombreRazon (max. 120).
	 *
	 * @var string
	 */
	public readonly string $issuer_name;

	/**
	 * Representante/NombreRazon (max. 120) or null.
	 *
	 * @var string|null
	 */
	public readonly ?string $representative_name;

	/**
	 * Constructor.
	 *
	 * @param string      $issuer_name         Name of the obligado.
	 * @param string      $issuer_nif          NIF of the obligado.
	 * @param bool        $incident            Whether to send Incidencia = S.
	 * @param string|null $representative_name Name of the representative (certificate of a representative).
	 * @param string|null $representative_nif  NIF of the representative.
	 * @throws FiscalException When a value is invalid.
	 */
	public function __construct(
		string $issuer_name,
		public readonly string $issuer_nif,
		public readonly bool $incident = false,
		?string $representative_name = null,
		public readonly ?string $representative_nif = null
	) {
		$this->issuer_name = Format::text( $issuer_name, 120 );
		if ( '' === $this->issuer_name ) {
			throw new FiscalException( 'header_name', 'ObligadoEmision/NombreRazon cannot be empty.' );
		}
		InvoiceId::assert_nif( $issuer_nif );

		$this->representative_name = null === $representative_name ? null : Format::text( $representative_name, 120 );
		if ( ( null === $this->representative_name || '' === $this->representative_name ) !== ( null === $representative_nif ) ) {
			throw new FiscalException( 'header_representative', 'Representante needs both NombreRazon and NIF.' );
		}
		if ( null !== $representative_nif ) {
			InvoiceId::assert_nif( $representative_nif );
		}
	}
}
