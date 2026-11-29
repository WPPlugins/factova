<?php
/**
 * "Classic" template.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Pdf\Templates;

use Factova\Pdf\Document;
use Factova\Pdf\InvoiceData;

defined( 'ABSPATH' ) || exit;

/**
 * Sober layout: logo on the left, title and number on the right, thin accent rule.
 *
 * With a logo, the logo is fitted inside a box of the left side (any proportions) and the title, the
 * number and the dates go in the column to its right; if the number is too long for that column, the
 * number and the dates go below the logo. They never overlap. Without a logo the layout is the one of
 * 0.2.6, byte for byte.
 *
 * @since 0.4.0
 */
final class ClassicTemplate extends AbstractTemplate {

	// Logo box: at most this share of the usable width and this height (mm); gap before the texts.
	public const LOGO_MAX_SHARE = 0.45;
	public const LOGO_MAX_H     = 16.0;
	public const LOGO_GAP       = 6.0;

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'classic';
	}

	/**
	 * {@inheritDoc}
	 */
	public function name(): string {
		return __( 'Classic', 'factova' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Document             $pdf          Document.
	 * @param InvoiceData          $data         Data.
	 * @param array<string, mixed> $presentation Presentation.
	 */
	protected function header( Document $pdf, InvoiceData $data, array $presentation ): void {
		$top  = $pdf->GetY();
		$logo = self::logo_size( (string) ( $presentation['logo_path'] ?? '' ), $pdf->inner_width() * self::LOGO_MAX_SHARE, self::LOGO_MAX_H );
		if ( null === $logo ) {
			$pdf->SetXY( $pdf->left() + $pdf->inner_width() / 2, $top );
			$pdf->SetFont( 'Noto', 'B', 15 );
			$pdf->Cell( $pdf->inner_width() / 2, 7, $this->title( $data ), 0, 2, 'R' );
			$pdf->SetX( $pdf->left() );
			$this->identification( $pdf, $data );
		} else {
			$this->header_with_logo( $pdf, $data, (string) $presentation['logo_path'], $logo[0], $logo[1], $top );
		}
		list( $r, $g, $b ) = self::rgb( (string) ( $presentation['accent'] ?? '#1d2327' ) );
		$pdf->SetDrawColor( $r, $g, $b );
		$pdf->Line( $pdf->left(), $pdf->GetY() + 1, $pdf->left() + $pdf->inner_width(), $pdf->GetY() + 1 );
		$pdf->SetDrawColor( 0, 0, 0 );
		$pdf->Ln( 3 );
	}

	/**
	 * Header when there is a logo: logo box on the left, texts in the column to its right.
	 *
	 * @param Document    $pdf  Document.
	 * @param InvoiceData $data Data.
	 * @param string      $logo Logo file.
	 * @param float       $w    Logo width (mm).
	 * @param float       $h    Logo height (mm).
	 * @param float       $top  Top of the header.
	 */
	private function header_with_logo( Document $pdf, InvoiceData $data, string $logo, float $w, float $h, float $top ): void {
		$pdf->Image( $logo, $pdf->left(), $top, $w, $h );
		$column_x = $pdf->left() + $w + self::LOGO_GAP;
		$column_w = $pdf->inner_width() - $w - self::LOGO_GAP;
		$pdf->SetXY( $column_x, $top );
		$this->fitted_title( $pdf, $this->title( $data ), $column_w, 7, 15, 2, 'R' );
		if ( $this->identification_width( $pdf, $data ) <= $column_w ) {
			$pdf->SetX( $column_x );
			$this->identification( $pdf, $data, $column_w, 'R' );
		} else {
			// A very long number: below the logo, with the whole width.
			$pdf->SetXY( $pdf->left(), $top + max( 7.0, $h + 2 ) );
			$this->identification( $pdf, $data );
		}
		$pdf->SetXY( $pdf->left(), max( $pdf->GetY(), $top + $h + 1 ) );
	}
}
