<?php
/**
 * QR matrix of the invoice URL.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Pdf;

use Factova\Vendor\chillerlan\QRCode\QRCode;
use Factova\Vendor\chillerlan\QRCode\QROptions;

defined( 'ABSPATH' ) || exit;

/**
 * ISO/IEC 18004 matrix with error correction level M (art. 21 Orden HAC/1177/2024) [V], built with
 * chillerlan/php-qrcode 4.4 (MIT, prefixed). The quiet zone is not part of the matrix: the PDF keeps
 * its own white margin in millimetres.
 *
 * @since 0.4.0
 */
final class QrMatrix {

	/**
	 * Dark modules of the URL, row by row.
	 *
	 * @param string $url URL of the QR.
	 * @return list<list<bool>>
	 */
	public static function for_url( string $url ): array {
		$options = new QROptions(
			array(
				'eccLevel'     => QRCode::ECC_M,
				'version'      => QRCode::VERSION_AUTO,
				'addQuietzone' => false,
			)
		);
		$matrix  = ( new QRCode( $options ) )->getMatrix( $url )->matrix( true );
		return array_values( array_map( static fn( array $row ): array => array_values( array_map( 'boolval', $row ) ), $matrix ) );
	}
}
