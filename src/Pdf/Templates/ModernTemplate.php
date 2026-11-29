<?php
/**
 * "Modern" template.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Pdf\Templates;

use Factova\Pdf\Document;
use Factova\Pdf\InvoiceData;

defined( 'ABSPATH' ) || exit;

/**
 * Accent colour band with the title in white, logo on the right.
 *
 * The logo is fitted inside a box at the right end of the band (any proportions) and the title only
 * uses the space to its left; number and dates go below the band. Without a logo the layout is the
 * one of 0.2.6, byte for byte.
 *
 * @since 0.4.0
 */
final class ModernTemplate extends AbstractTemplate {

	// Logo box at the right end of the band (mm), its padding and the gap before the title.
	public const LOGO_MAX_W = 40.0;
	public const LOGO_MAX_H = 9.0;
	public const LOGO_PAD   = 3.0;
	public const LOGO_GAP   = 4.0;

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'modern';
	}

	/**
	 * {@inheritDoc}
	 */
	public function name(): string {
		return __( 'Modern', 'factova' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Document             $pdf          Document.
	 * @param InvoiceData          $data         Data.
	 * @param array<string, mixed> $presentation Presentation.
	 */
	protected function header( Document $pdf, InvoiceData $data, array $presentation ): void {
		list( $r, $g, $b ) = self::rgb( (string) ( $presentation['accent'] ?? '#2271b1' ) );
		$top               = $pdf->GetY();
		$pdf->SetFillColor( $r, $g, $b );
		$pdf->Rect( $pdf->left(), $top, $pdf->inner_width(), 12, 'F' );
		$pdf->SetXY( $pdf->left() + 3, $top + 2.5 );
		$pdf->SetTextColor( 255, 255, 255 );
		$logo = self::logo_size( (string) ( $presentation['logo_path'] ?? '' ), self::LOGO_MAX_W, self::LOGO_MAX_H );
		if ( null === $logo ) {
			$pdf->SetFont( 'Noto', 'B', 14 );
			$pdf->Cell( $pdf->inner_width() - 30, 7, $this->title( $data ) );
			$pdf->SetTextColor( 0, 0, 0 );
		} else {
			$logo_x = $pdf->left() + $pdf->inner_width() - self::LOGO_PAD - $logo[0];
			$this->fitted_title( $pdf, $this->title( $data ), $logo_x - self::LOGO_GAP - ( $pdf->left() + 3 ), 7, 14, 0, '' );
			$pdf->SetTextColor( 0, 0, 0 );
			$pdf->Image( (string) $presentation['logo_path'], $logo_x, $top + 1.5 + ( self::LOGO_MAX_H - $logo[1] ) / 2, $logo[0], $logo[1] );
		}
		$pdf->SetXY( $pdf->left(), $top + 15 );
		$this->identification( $pdf, $data );
		$pdf->Ln( 2 );
	}
}
