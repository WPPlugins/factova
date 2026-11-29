<?php
/**
 * AEAT environment.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal;

defined( 'ABSPATH' ) || exit;

/**
 * Test (preportal) or production. Chains, series and invoices are separated by environment.
 *
 * @since 0.1.0
 */
enum Environment: string {

	case TEST       = 'test';
	case PRODUCTION = 'production';

	/**
	 * Base URL of the QR verification service for systems that issue verifiable invoices
	 * (DetalleEspecificacTecnCodigoQRfactura.pdf v0.5.0, § 5.1) [V].
	 */
	public function qr_base_url(): string {
		return self::PRODUCTION === $this
			? 'https://www2.agenciatributaria.gob.es/wlpl/TIKE-CONT/ValidarQR'
			: 'https://prewww2.aeat.es/wlpl/TIKE-CONT/ValidarQR';
	}
}
