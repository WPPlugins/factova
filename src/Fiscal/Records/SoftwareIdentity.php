<?php
/**
 * Billing software identity (SistemaInformatico).
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Records;

use Factova\Fiscal\FiscalException;
use Factova\Fiscal\Format;

defined( 'ABSPATH' ) || exit;

/**
 * `SistemaInformatico` block (XSD `SistemaInformaticoType`) [V]. In the plugin it is built from
 * resources/declaration.php so that the records and the responsible declaration cannot diverge
 * (ARCHITECTURE § 7.4).
 *
 * @since 0.1.0
 */
final class SoftwareIdentity {

	/**
	 * Producer name (max. 120).
	 *
	 * @var string
	 */
	public readonly string $producer_name;

	/**
	 * Constructor.
	 *
	 * @param string $producer_name       NombreRazon of the producer.
	 * @param string $producer_nif        NIF of the producer.
	 * @param string $system_name         NombreSistemaInformatico (1-30 characters).
	 * @param string $system_id           IdSistemaInformatico: exactly two characters, each an uppercase letter except Ñ or a digit (validations 3.1.5) [V].
	 * @param string $version             Version (1-50 characters).
	 * @param string $installation_number NumeroInstalacion (1-100 characters).
	 * @param bool   $only_verifactu      TipoUsoPosibleSoloVerifactu.
	 * @param bool   $multi_ot            TipoUsoPosibleMultiOT.
	 * @param bool   $multiple_ot         IndicadorMultiplesOT.
	 * @throws FiscalException When a value breaks the schema or the validations.
	 */
	public function __construct(
		string $producer_name,
		public readonly string $producer_nif,
		public readonly string $system_name,
		public readonly string $system_id,
		public readonly string $version,
		public readonly string $installation_number,
		public readonly bool $only_verifactu,
		public readonly bool $multi_ot,
		public readonly bool $multiple_ot
	) {
		$this->producer_name = Format::text( $producer_name, 120 );
		if ( '' === $this->producer_name ) {
			throw new FiscalException( 'software_producer', 'The producer name cannot be empty.' );
		}
		InvoiceId::assert_nif( $producer_nif );
		if ( '' === $system_name || mb_strlen( $system_name, 'UTF-8' ) > 30 || Format::text( $system_name, 30 ) !== $system_name ) {
			throw new FiscalException( 'software_name', 'NombreSistemaInformatico must have between 1 and 30 characters.' );
		}
		if ( ! preg_match( '/^[A-Z0-9]{2}$/', $system_id ) ) {
			throw new FiscalException( 'software_id', 'IdSistemaInformatico must be two uppercase letters (not Ñ) or digits.' );
		}
		if ( '' === $version || strlen( $version ) > 50 || Format::text( $version, 50 ) !== $version ) {
			throw new FiscalException( 'software_version', 'Version must have between 1 and 50 characters.' );
		}
		if ( '' === $installation_number || strlen( $installation_number ) > 100 || Format::text( $installation_number, 100 ) !== $installation_number ) {
			throw new FiscalException( 'software_installation', 'NumeroInstalacion must have between 1 and 100 characters.' );
		}
	}

	/**
	 * Same identity with another IndicadorMultiplesOT.
	 *
	 * @param bool $multiple_ot IndicadorMultiplesOT.
	 */
	public function with_multiple_ot( bool $multiple_ot ): self {
		return new self( $this->producer_name, $this->producer_nif, $this->system_name, $this->system_id, $this->version, $this->installation_number, $this->only_verifactu, $this->multi_ot, $multiple_ot );
	}
}
