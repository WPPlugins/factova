<?php
/**
 * URL of the invoice QR code.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Qr;

use Factova\Fiscal\Environment;
use Factova\Fiscal\Format;
use Factova\Fiscal\Money;
use Factova\Fiscal\Records\InvoiceId;

defined( 'ABSPATH' ) || exit;

/**
 * Builds `…/ValidarQR?nif=…&numserie=…&fecha=DD-MM-AAAA&importe=…` for systems that issue
 * verifiable invoices (DetalleEspecificacTecnCodigoQRfactura.pdf v0.5.0, §§ 4-6 and 8) [V].
 *
 * Each value is URL-encoded in UTF-8 like Java's `URLEncoder.encode()` used in the AEAT example
 * (§ 4.1): space → `+`, unreserved `A-Z a-z 0-9 . - * _`. The amount is the same string as
 * ImporteTotal in the record.
 *
 * Only the four mandatory parameters are written (the optional `formato` and `idioma` are for the
 * verification service, not for the printed QR).
 *
 * @since 0.1.0
 */
final class QrUrl {

	/**
	 * Builds the URL.
	 *
	 * @param Environment $environment Environment (selects the host).
	 * @param InvoiceId   $id          Invoice identifier.
	 * @param Money       $total       ImporteTotal.
	 */
	public function build( Environment $environment, InvoiceId $id, Money $total ): string {
		$params = array(
			'nif'      => $id->issuer_nif,
			'numserie' => $id->num_serie,
			'fecha'    => $id->issue_date_string(),
			'importe'  => Format::amount( $total ),
		);

		$pairs = array();
		foreach ( $params as $name => $value ) {
			$pairs[] = $name . '=' . self::encode( $value );
		}
		return $environment->qr_base_url() . '?' . implode( '&', $pairs );
	}

	/**
	 * `java.net.URLEncoder.encode( value, "UTF-8" )`: PHP's urlencode() also encodes `*`, which
	 * Java leaves as is.
	 *
	 * @param string $value Value.
	 */
	public static function encode( string $value ): string {
		return str_replace( '%2A', '*', urlencode( $value ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.urlencode_urlencode -- The AEAT spec uses Java URLEncoder (space as +), not RFC 3986.
	}
}
