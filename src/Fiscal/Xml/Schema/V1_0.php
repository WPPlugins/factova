<?php
/**
 * Version 1.0 of the AEAT VERI*FACTU schema.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Xml\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Namespaces and constants of schema 1.0 [V: SuministroLR.xsd, SuministroInformacion.xsd,
 * RespuestaSuministro.xsd and SistemaFacturacion.wsdl downloaded on 14-11-2026; see
 * tests/fixtures/aeat/README.md].
 *
 * The namespace URIs contain `tike/cont/ws` (without `V1.0`), although the files are served from
 * `tikeV1.0/cont/ws`. One class per schema version: each record stores its `xsd_version`.
 *
 * @since 0.1.0
 */
final class V1_0 {

	/**
	 * Value of `IDVersion` (list L15).
	 */
	public const VERSION = '1.0';

	/**
	 * SOAP 1.1 envelope.
	 */
	public const NS_SOAP = 'http://schemas.xmlsoap.org/soap/envelope/';

	/**
	 * SuministroLR.xsd (prefix `sum` in the AEAT examples): RegFactuSistemaFacturacion, Cabecera, RegistroFactura.
	 */
	public const NS_LR = 'https://www2.agenciatributaria.gob.es/static_files/common/internet/dep/aplicaciones/es/aeat/tike/cont/ws/SuministroLR.xsd';

	/**
	 * SuministroInformacion.xsd (prefix `sum1` in the AEAT examples): RegistroAlta, RegistroAnulacion and every inner element.
	 */
	public const NS_INFO = 'https://www2.agenciatributaria.gob.es/static_files/common/internet/dep/aplicaciones/es/aeat/tike/cont/ws/SuministroInformacion.xsd';

	/**
	 * RespuestaSuministro.xsd: RespuestaRegFactuSistemaFacturacion and its own elements.
	 */
	public const NS_RESPONSE = 'https://www2.agenciatributaria.gob.es/static_files/common/internet/dep/aplicaciones/es/aeat/tike/cont/ws/RespuestaSuministro.xsd';

	/**
	 * Prefixes used when writing (same as the AEAT examples).
	 */
	public const PREFIX_SOAP = 'soapenv';
	public const PREFIX_LR   = 'sum';
	public const PREFIX_INFO = 'sum1';

	/**
	 * Maximum `RegistroFactura` per submission (SuministroLR.xsd maxOccurs and web services spec § 3).
	 */
	public const MAX_RECORDS_PER_SUBMISSION = 1000;

	/**
	 * Hash type `01` = SHA-256 (list L12).
	 */
	public const HASH_TYPE_SHA256 = '01';

	/**
	 * SOAPAction of RegFactuSistemaFacturacion: empty string in the WSDL binding.
	 */
	public const SOAP_ACTION = '';
}
