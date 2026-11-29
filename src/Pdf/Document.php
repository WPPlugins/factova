<?php
/**
 * PDF document on top of tFPDF.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Pdf;

use Factova\Vendor\tFPDF;
use Factova\Vendor\TTFontFile;

defined( 'ABSPATH' ) || exit;

/**
 * The tFPDF document (prefixed) with:
 * - TrueType fonts loaded from an absolute path **without** the metrics cache that tFPDF writes as
 *   PHP files next to the font: the cache path points to a folder that does not exist, so tFPDF never
 *   writes inside the plugin or anywhere else;
 * - a log of every text and QR drawn, used by the tests to check the legal content (tFPDF writes
 *   Unicode text as glyph ids, so the PDF itself cannot be searched);
 * - an optional watermark ("PRUEBAS - SIN VALIDEZ FISCAL", "ANULADA") on every page.
 *
 * @since 0.4.0
 */
final class Document extends tFPDF {

	/**
	 * Texts drawn, with their page.
	 *
	 * @var list<array{page: int, text: string, y: float, fill: string, text_color: string}>
	 */
	public array $texts = array();

	/**
	 * QR codes drawn (page, x, y, size in mm and quiet zone in mm).
	 *
	 * @var list<array{page: int, x: float, y: float, size: float, quiet: float}>
	 */
	public array $qrs = array();

	/**
	 * Watermark text, or ''.
	 *
	 * @var string
	 */
	public string $watermark = '';

	/**
	 * Footer text.
	 *
	 * @var string
	 */
	public string $footer_text = '';

	/**
	 * Constructor: A4 portrait in millimetres, Noto Sans regular and bold.
	 *
	 * @param string $fonts_dir Folder with NotoSans-Regular.ttf and NotoSans-Bold.ttf.
	 */
	public function __construct( string $fonts_dir ) {
		parent::__construct( 'P', 'mm', 'A4' );
		// A folder that never exists: tFPDF checks is_writable() before caching, so it never writes.
		$this->fontpath = rtrim( $fonts_dir, '/' ) . '/.no-cache-' . bin2hex( random_bytes( 6 ) ) . '/';
		$this->add_ttf( 'Noto', '', rtrim( $fonts_dir, '/' ) . '/NotoSans-Regular.ttf' );
		$this->add_ttf( 'Noto', 'B', rtrim( $fonts_dir, '/' ) . '/NotoSans-Bold.ttf' );
		$this->SetMargins( 15, 12, 15 );
		$this->SetAutoPageBreak( true, 18 );
		$this->AliasNbPages();
		$this->SetCreator( 'Factova' );
	}

	/**
	 * Registers a Unicode TrueType font from an absolute path (same data tFPDF::AddFont() builds).
	 *
	 * @param string $family Family.
	 * @param string $style  '' or 'B'.
	 * @param string $file   Absolute path to the .ttf.
	 */
	public function add_ttf( string $family, string $style, string $file ): void {
		$family  = strtolower( $family );
		$fontkey = $family . $style;
		if ( isset( $this->fonts[ $fontkey ] ) ) {
			return;
		}
		$ttf = new TTFontFile();
		$ttf->getMetrics( $file );
		$desc = array(
			'Ascent'       => round( $ttf->ascent ),
			'Descent'      => round( $ttf->descent ),
			'CapHeight'    => round( $ttf->capHeight ),
			'Flags'        => $ttf->flags,
			'FontBBox'     => '[' . round( $ttf->bbox[0] ) . ' ' . round( $ttf->bbox[1] ) . ' ' . round( $ttf->bbox[2] ) . ' ' . round( $ttf->bbox[3] ) . ']',
			'ItalicAngle'  => $ttf->italicAngle,
			'StemV'        => round( $ttf->stemV ),
			'MissingWidth' => round( $ttf->defaultWidth ),
		);
		$size = (int) filesize( $file );

		$this->fonts[ $fontkey ] = array(
			'i'           => count( $this->fonts ) + 1,
			'type'        => 'TTF',
			'name'        => (string) preg_replace( '/[ ()]/', '', $ttf->fullName ),
			'desc'        => $desc,
			'up'          => round( $ttf->underlinePosition ),
			'ut'          => round( $ttf->underlineThickness ),
			'cw'          => $ttf->charWidths,
			'ttffile'     => $file,
			'fontkey'     => $fontkey,
			'subset'      => range( 0, 57 ),
			'unifilename' => $this->fontpath . 'unifont/' . $fontkey,
		);

		$this->FontFiles[ $fontkey ]          = array(
			'length1' => $size,
			'type'    => 'TTF',
			'ttffile' => $file,
		);
		$this->FontFiles[ basename( $file ) ] = array( 'type' => 'TTF' );
	}

	/**
	 * Logs every cell text.
	 *
	 * @param float      $w      Width.
	 * @param float      $h      Height.
	 * @param string     $txt    Text.
	 * @param int|string $border Border.
	 * @param int        $ln     Line break.
	 * @param string     $align  Alignment.
	 * @param bool       $fill   Fill.
	 * @param string     $link   Link.
	 */
	public function Cell( $w, $h = 0, $txt = '', $border = 0, $ln = 0, $align = '', $fill = false, $link = '' ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- tFPDF API.
		if ( '' !== (string) $txt ) {
			$this->texts[] = array(
				'page'       => $this->PageNo(),
				'text'       => (string) $txt,
				'y'          => $this->GetY(),
				'fill'       => $fill ? (string) $this->FillColor : '',
				'text_color' => (string) $this->TextColor,
			);
		}
		parent::Cell( $w, $h, $txt, $border, $ln, $align, $fill, $link );
	}

	/**
	 * Draws a QR matrix as filled squares.
	 *
	 * @param array<int, array<int, bool>> $matrix Dark modules (rows).
	 * @param float                        $x      Left (mm).
	 * @param float                        $y      Top (mm).
	 * @param float                        $size   Side (mm).
	 * @param float                        $quiet  White margin kept around it (mm).
	 */
	public function qr( array $matrix, float $x, float $y, float $size, float $quiet ): void {
		// The colour state of the caller is saved and restored: the black of the modules must never
		// reach what is drawn next (the VERI*FACTU legend turned into a black box).
		$saved   = array( $this->FillColor, $this->TextColor, $this->DrawColor, $this->ColorFlag );
		$modules = count( $matrix );
		$cell    = $size / max( 1, $modules );
		$this->SetFillColor( 255, 255, 255 );
		$this->Rect( $x - $quiet, $y - $quiet, $size + 2 * $quiet, $size + 2 * $quiet, 'F' );
		$this->SetFillColor( 0, 0, 0 );
		foreach ( $matrix as $row => $cells ) {
			foreach ( $cells as $col => $dark ) {
				if ( $dark ) {
					$this->Rect( $x + $col * $cell, $y + $row * $cell, $cell, $cell, 'F' );
				}
			}
		}
		list( $this->FillColor, $this->TextColor, $this->DrawColor, $this->ColorFlag ) = $saved;
		$this->_out( $this->FillColor );
		$this->_out( $this->DrawColor );
		$this->qrs[] = array(
			'page'  => $this->PageNo(),
			'x'     => $x,
			'y'     => $y,
			'size'  => $size,
			'quiet' => $quiet,
		);
	}

	/**
	 * Watermark on every page.
	 */
	public function Header(): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- tFPDF API.
		if ( '' === $this->watermark ) {
			return;
		}
		$y    = $this->GetY();
		$size = 34.0;
		$this->SetFont( 'Noto', 'B', $size );
		$room = $this->w - $this->lMargin - $this->rMargin;
		$wide = $this->GetStringWidth( $this->watermark );
		if ( $wide > $room ) {
			$this->SetFontSize( $size * $room / $wide );
		}
		$this->SetTextColor( 225, 225, 225 );
		$this->SetXY( 0, 150 );
		$this->Cell( $this->w, 20, $this->watermark, 0, 0, 'C' );
		$this->SetTextColor( 0, 0, 0 );
		$this->SetY( $y );
	}

	/**
	 * Footer with the free text and the page number.
	 */
	public function Footer(): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- tFPDF API.
		$this->SetY( -14 );
		$this->SetFont( 'Noto', '', 7.5 );
		$this->SetTextColor( 110, 110, 110 );
		if ( '' !== $this->footer_text ) {
			$this->Cell( 0, 4, $this->footer_text, 0, 1, 'C' );
		}
		$this->Cell( 0, 4, $this->PageNo() . ' / {nb}', 0, 0, 'R' );
		$this->SetTextColor( 0, 0, 0 );
	}

	/**
	 * Page width.
	 */
	public function page_width(): float {
		return (float) $this->w;
	}

	/**
	 * Usable width between margins.
	 */
	public function inner_width(): float {
		return (float) ( $this->w - $this->lMargin - $this->rMargin );
	}

	/**
	 * Left margin.
	 */
	public function left(): float {
		return (float) $this->lMargin;
	}
}
