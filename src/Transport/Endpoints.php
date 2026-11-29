<?php
/**
 * AEAT endpoints.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Transport;

use Factova\Fiscal\Environment;

defined( 'ABSPATH' ) || exit;

/**
 * The four VERI*FACTU sending URLs, from service `sfVerifactu` of SistemaFacturacion.wsdl
 * (downloaded on 14-11-2026) [V]. Versioned in code and **without a filter**, so nobody can
 * redirect the records to another server (ARCHITECTURE § 3.2).
 *
 * @since 0.2.0
 */
final class Endpoints {

	public const TEST            = 'https://prewww1.aeat.es/wlpl/TIKE-CONT/ws/SistemaFacturacion/VerifactuSOAP';
	public const TEST_SEAL       = 'https://prewww10.aeat.es/wlpl/TIKE-CONT/ws/SistemaFacturacion/VerifactuSOAP';
	public const PRODUCTION      = 'https://www1.agenciatributaria.gob.es/wlpl/TIKE-CONT/ws/SistemaFacturacion/VerifactuSOAP';
	public const PRODUCTION_SEAL = 'https://www10.agenciatributaria.gob.es/wlpl/TIKE-CONT/ws/SistemaFacturacion/VerifactuSOAP';

	/**
	 * Endpoint for an environment and a certificate type.
	 *
	 * @param Environment $environment Environment.
	 * @param bool        $seal        Electronic seal certificate.
	 */
	public static function for( Environment $environment, bool $seal ): Endpoint {
		$url = Environment::PRODUCTION === $environment
			? ( $seal ? self::PRODUCTION_SEAL : self::PRODUCTION )
			: ( $seal ? self::TEST_SEAL : self::TEST );
		return new Endpoint( $url, $environment, $seal );
	}
}
