<?php
/**
 * Common drawing of the fiscal content.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Pdf\Templates;

use Factova\Fiscal\Records\InvoiceId;
use Factova\Fiscal\Records\Party;
use Factova\Pdf\Document;
use Factova\Pdf\InvoiceData;
use Factova\Pdf\PdfTemplateInterface;
use Factova\Pdf\QrMatrix;

defined( 'ABSPATH' ) || exit;

/**
 * Content required by arts. 6 and 7 RD 1619/2012 and the QR block of the Orden HAC/1177/2024 and the
 * AEAT QR specification v0.5.0 § 3 [V]:
 *
 * - the QR goes first, at the top of the first page only, centred, 35 × 35 mm (30-40 mm), level M,
 *   with 6 mm of white around it (2 mm minimum, 6 mm recommended);
 * - "QR tributario:" right above it and "VERI*FACTU" right below it, both centred, in a font not
 *   smaller than the rest of the data;
 * - then issuer, recipient, lines, tax breakdown, totals and the legal mentions [ASESOR: wording].
 *
 * Subclasses only change colours and the header layout.
 *
 * @since 0.4.0
 */
abstract class AbstractTemplate implements PdfTemplateInterface {

	public const QR_SIZE  = 35.0;
	public const QR_QUIET = 6.0;
	// Where the QR block ends: 13 mm of label + quiet + QR + quiet + legend (5) + 3 mm.
	public const QR_BOTTOM = 68.0;
	public const BODY_PT   = 9.0;
	public const QR_PT     = 10.0;
	// Logo limits (AUDITORIA BB-1): file size, and pixels of a PNG without and with an alpha channel.
	// 25 Mpx without alpha (a 7000 × 3500 logo still fits; tFPDF embeds it with ~4 MB); 4 Mpx with
	// alpha (tFPDF needs ~31 MB and 1.5 s for 2000 × 2000). A logo of 30 mm needs about 1000 px.
	// 2 MB of file (AUDITORIA CC-1): the PNG is read whole and the logo goes inside every PDF.
	public const LOGO_MAX_BYTES        = 2097152;
	public const LOGO_MAX_PIXELS       = 25000000;
	public const LOGO_MAX_PIXELS_ALPHA = 4000000;

	/**
	 * Header of the template (after the QR block).
	 *
	 * @param Document             $pdf          Document.
	 * @param InvoiceData          $data         Data.
	 * @param array<string, mixed> $presentation Presentation.
	 */
	abstract protected function header( Document $pdf, InvoiceData $data, array $presentation ): void;

	/**
	 * {@inheritDoc}
	 *
	 * @param Document             $pdf          Document.
	 * @param InvoiceData          $data         Data.
	 * @param array<string, mixed> $presentation Presentation.
	 */
	final public function render( Document $pdf, InvoiceData $data, array $presentation ): void {
		$pdf->footer_text = (string) ( $presentation['footer'] ?? '' );
		$pdf->AddPage();
		// AUDITORIA B-3: the template header is drawn first, below the QR area, and the QR block
		// after it and on top, so no template can cover the QR, its quiet zone or the legend.
		$pdf->SetXY( $pdf->left(), self::QR_BOTTOM );
		$this->header( $pdf, $data, $presentation );
		$after_header = $pdf->GetY();
		$this->qr_block( $pdf, $data );
		$pdf->SetY( max( $after_header, self::QR_BOTTOM ) );
		$this->parties( $pdf, $data );
		$this->references( $pdf, $data );
		$this->lines( $pdf, $data, $presentation );
		$this->breakdown( $pdf, $data, $presentation );
		$this->mentions( $pdf, $data );
	}

	/**
	 * QR block at the top of the first page.
	 *
	 * @param Document    $pdf  Document.
	 * @param InvoiceData $data Data.
	 */
	final protected function qr_block( Document $pdf, InvoiceData $data ): void {
		$x = ( $pdf->page_width() - self::QR_SIZE ) / 2;
		$pdf->SetXY( $pdf->left(), 8 );
		$pdf->SetFont( 'Noto', 'B', self::QR_PT );
		// AUDITORIA B-6: the labels get their own white background, like the QR.
		$pdf->SetFillColor( 255, 255, 255 );
		$pdf->SetTextColor( 0, 0, 0 );
		$label = $pdf->GetStringWidth( 'QR tributario:' ) + 4;
		$pdf->SetX( ( $pdf->page_width() - $label ) / 2 );
		$pdf->Cell( $label, 5, 'QR tributario:', 0, 1, 'C', true );
		$y = 13 + self::QR_QUIET;
		$pdf->qr( QrMatrix::for_url( $data->qr_url ), $x, $y, self::QR_SIZE, self::QR_QUIET );
		$pdf->SetXY( $pdf->left(), $y + self::QR_SIZE + self::QR_QUIET );
		// The legend is black on white whatever the template drew before.
		$pdf->SetFillColor( 255, 255, 255 );
		$pdf->SetTextColor( 0, 0, 0 );
		$legend = $pdf->GetStringWidth( 'VERI*FACTU' ) + 4;
		$pdf->SetX( ( $pdf->page_width() - $legend ) / 2 );
		$pdf->Cell( $legend, 5, 'VERI*FACTU', 0, 1, 'C', true );
		$pdf->Ln( 3 );
	}

	/**
	 * Title of the document.
	 *
	 * @param InvoiceData $data Data.
	 */
	protected function title( InvoiceData $data ): string {
		return match ( (string) $data->invoice['invoice_type'] ) {
			'F2'                     => __( 'Simplified invoice', 'factova' ),
			'F3'                     => __( 'Invoice (replacing simplified invoices)', 'factova' ),
			'R1', 'R2', 'R3', 'R4'   => __( 'Corrective invoice', 'factova' ),
			'R5'                     => __( 'Corrective simplified invoice', 'factova' ),
			default                  => __( 'Invoice', 'factova' ),
		};
	}

	/**
	 * Number and dates.
	 *
	 * With the default arguments each line takes the whole width from the current X and the next one
	 * starts at the left margin. With a width, the lines form a column of that width that starts at the
	 * current X (used to keep them beside a logo, never on top of it).
	 *
	 * @param Document    $pdf   Document.
	 * @param InvoiceData $data  Data.
	 * @param float       $width Width of the column (0: up to the right margin).
	 * @param string      $align Alignment inside the column ('', 'L', 'C' or 'R').
	 */
	final protected function identification( Document $pdf, InvoiceData $data, float $width = 0.0, string $align = '' ): void {
		$pdf->SetFont( 'Noto', '', self::BODY_PT );
		$ln = $width > 0 ? 2 : 1;
		foreach ( $this->identification_lines( $data ) as $line ) {
			$pdf->Cell( $width, 5, $line, 0, $ln, $align );
		}
	}

	/**
	 * Texts of the identification block (number and dates), one per line.
	 *
	 * @param InvoiceData $data Data.
	 * @return list<string>
	 */
	final protected function identification_lines( InvoiceData $data ): array {
		$lines = array(
			/* translators: %s: invoice number. */
			sprintf( __( 'Number: %s', 'factova' ), (string) $data->invoice['num_serie_factura'] ),
			/* translators: %s: date DD-MM-YYYY. */
			sprintf( __( 'Issue date: %s', 'factova' ), (string) $data->invoice['issue_date'] ),
		);
		if ( ! empty( $data->invoice['operation_date'] ) ) {
			/* translators: %s: date DD-MM-YYYY. */
			$lines[] = sprintf( __( 'Operation date: %s', 'factova' ), (string) $data->invoice['operation_date'] );
		}
		return $lines;
	}

	/**
	 * Width of the widest identification line in the body font.
	 *
	 * @param Document    $pdf  Document.
	 * @param InvoiceData $data Data.
	 */
	final protected function identification_width( Document $pdf, InvoiceData $data ): float {
		$pdf->SetFont( 'Noto', '', self::BODY_PT );
		$widest = 0.0;
		foreach ( $this->identification_lines( $data ) as $line ) {
			$widest = max( $widest, (float) $pdf->GetStringWidth( $line ) );
		}
		return $widest;
	}

	/**
	 * Size of the logo fitted inside a box, keeping its proportions: as tall as the box unless that
	 * makes it wider than the box, in which case as wide as the box. Null when there is no logo or the
	 * file is not an image the PDF engine can draw (then no logo is drawn):
	 *
	 * - only PNG and JPEG, and the extension must match the real content (the engine picks the
	 *   format by the extension: a JPEG named .png, or a file without extension, would make it fail);
	 * - PNG only with up to 8 bits per channel, not interlaced, and readable image data (what tFPDF
	 *   supports; a 16-bit or interlaced PNG made it throw, damaged data drew garbage).
	 *
	 * See logo_problem(), which says why.
	 *
	 * @param string $path  Logo file.
	 * @param float  $max_w Width of the box (mm).
	 * @param float  $max_h Height of the box (mm).
	 * @return array{0: float, 1: float}|null Width and height in mm.
	 */
	final protected static function logo_size( string $path, float $max_w, float $max_h ): ?array {
		if ( '' !== self::logo_problem( $path ) ) {
			return null;
		}
		$info  = (array) getimagesize( $path );
		$ratio = $info[0] / $info[1];
		$h     = $max_h;
		$w     = $h * $ratio;
		if ( $w > $max_w ) {
			$w = $max_w;
			$h = $w / $ratio;
		}
		return array( $w, $h );
	}

	/**
	 * Why a logo file cannot be drawn in the PDF, or '' when it can (AUDITORIA Z-1, AA-5 and AA-6; the
	 * settings screen shows the same answer when the logo is chosen):
	 *
	 * - `missing`: no file, or not readable;
	 * - `format`: not a PNG or JPEG image (WebP, GIF, AVIF…);
	 * - `extension`: the extension does not match the content, or there is none (the PDF engine picks
	 *   the format by the extension);
	 * - `png_16bit`: PNG with more than 8 bits per channel;
	 * - `png_interlaced`: interlaced PNG;
	 * - `damaged`: a PNG the engine cannot read (unknown colour type, compression or filter, missing
	 *   palette, or image data that do not decompress to the expected size);
	 * - `too_large`: more than LOGO_MAX_BYTES on disk, or a PNG with more pixels than LOGO_MAX_PIXELS
	 *   (LOGO_MAX_PIXELS_ALPHA with transparency), which could exhaust the memory of PHP.
	 *
	 * @param string $path Logo file.
	 */
	final public static function logo_problem( string $path ): string {
		if ( '' === $path || ! is_file( $path ) || ! is_readable( $path ) ) {
			return 'missing';
		}
		if ( (int) filesize( $path ) < 8 ) {
			return 'damaged';
		}
		if ( (int) filesize( $path ) > self::LOGO_MAX_BYTES ) {
			return 'too_large';
		}
		$info = self::quietly( static fn() => getimagesize( $path ) );
		if ( ! is_array( $info ) || ! in_array( $info[2], array( IMAGETYPE_PNG, IMAGETYPE_JPEG ), true ) ) {
			return 'format';
		}
		if ( $info[0] < 1 || $info[1] < 1 ) {
			return 'damaged';
		}
		$extension = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );
		if ( IMAGETYPE_JPEG === $info[2] ) {
			return in_array( $extension, array( 'jpg', 'jpeg' ), true ) ? '' : 'extension';
		}
		return 'png' === $extension ? self::png_problem( $path ) : 'extension';
	}

	/**
	 * Reads a PNG as the PDF engine does and checks that it can draw it: header (bit depth up to 8,
	 * colour type 0, 2, 3, 4 or 6, compression 0, filter 0, no interlacing), palette when indexed, and
	 * image data that decompress to exactly the expected size (a damaged image would be drawn as
	 * garbage, with PHP warnings).
	 *
	 * @param string $path PNG file.
	 */
	private static function png_problem( string $path ): string {
		$png = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
		if ( strlen( $png ) < 33 || "\x89PNG\r\n\x1a\n" !== substr( $png, 0, 8 ) || 'IHDR' !== substr( $png, 12, 4 ) ) {
			return 'damaged';
		}
		$header = unpack( 'Nwidth/Nheight/Cdepth/Ctype/Ccompression/Cfilter/Cinterlace', substr( $png, 16, 13 ) );
		if ( ! is_array( $header ) ) {
			return 'damaged';
		}
		if ( $header['depth'] > 8 ) {
			return 'png_16bit';
		}
		if ( 0 !== $header['interlace'] ) {
			return 'png_interlaced';
		}
		$channels = array(
			0 => 1,
			2 => 3,
			3 => 1,
			4 => 2,
			6 => 4,
		);
		if ( ! isset( $channels[ $header['type'] ] ) || 0 !== $header['compression'] || 0 !== $header['filter'] || ! in_array( $header['depth'], array( 1, 2, 4, 8 ), true ) || $header['width'] < 1 || $header['height'] < 1 ) {
			return 'damaged';
		}
		// AUDITORIA BB-1: size limit before reading any image data. With an alpha channel (types 4 and
		// 6) tFPDF decompresses the whole image and splits it pixel by pixel in PHP (about 8 bytes and
		// 0.4 s per megapixel); without it, it embeds the data as they are.
		$pixels = $header['width'] * $header['height'];
		if ( $pixels > ( $header['type'] >= 4 ? self::LOGO_MAX_PIXELS_ALPHA : self::LOGO_MAX_PIXELS ) ) {
			return 'too_large';
		}
		$data    = '';
		$palette = false;
		$offset  = 8;
		$size    = strlen( $png );
		while ( $offset + 8 <= $size ) {
			$length = (int) unpack( 'N', substr( $png, $offset, 4 ) )[1];
			$type   = substr( $png, $offset + 4, 4 );
			if ( $offset + 12 + $length > $size ) {
				return 'damaged';
			}
			if ( 'IDAT' === $type ) {
				$data .= substr( $png, $offset + 8, $length );
			} elseif ( 'PLTE' === $type ) {
				$palette = true;
			} elseif ( 'IEND' === $type ) {
				break;
			}
			$offset += 12 + $length;
		}
		if ( '' === $data || ( 3 === $header['type'] && ! $palette ) ) {
			return 'damaged';
		}
		$expected = $header['height'] * ( 1 + (int) ceil( $header['width'] * $channels[ $header['type'] ] * $header['depth'] / 8 ) );
		return true === self::quietly( static fn(): bool => self::inflates_to( $data, $expected ) ) ? '' : 'damaged';
	}

	/**
	 * Whether zlib data decompress to exactly $expected bytes, in constant memory (AUDITORIA BB-1): the
	 * input goes in small slices (at most about 4 MB of output each, even for a zlib bomb), the output
	 * is only counted, never kept, and it stops as soon as it passes $expected.
	 *
	 * @param string $data     zlib data (the IDAT chunks).
	 * @param int    $expected Expected size.
	 */
	private static function inflates_to( string $data, int $expected ): bool {
		$stream = inflate_init( ZLIB_ENCODING_DEFLATE );
		if ( false === $stream ) {
			return false;
		}
		$total  = 0;
		$length = strlen( $data );
		for ( $at = 0; $at < $length; $at += 4096 ) {
			$out = inflate_add( $stream, substr( $data, $at, 4096 ), ZLIB_SYNC_FLUSH );
			if ( false === $out ) {
				return false;
			}
			$total += strlen( $out );
			if ( $total > $expected ) {
				return false;
			}
		}
		if ( ZLIB_STREAM_END !== inflate_get_status( $stream ) ) {
			$out = inflate_add( $stream, '', ZLIB_FINISH );
			// A truncated stream makes inflate_add() fail (false or a warning, see quietly()).
			if ( false === $out ) {
				return false;
			}
			$total += strlen( $out );
		}
		return $total === $expected;
	}

	/**
	 * Runs a check on a file that may be damaged without letting PHP warnings out (AUDITORIA AA-5): not
	 * even to an error handler of the site, which would be called despite the @ operator.
	 *
	 * @param callable $check Check.
	 * @return mixed What the check returns, or false if it raised a warning.
	 */
	private static function quietly( callable $check ): mixed {
		$warned = false;
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Only around this call, restored right after.
		set_error_handler(
			static function () use ( &$warned ): bool {
				$warned = true;
				return true;
			}
		);
		try {
			$result = $check();
		} finally {
			restore_error_handler();
		}
		return $warned ? false : $result;
	}
	/**
	 * Draws a single-line title inside a width, reducing the font size if it does not fit.
	 *
	 * @param Document $pdf   Document (X and Y already set).
	 * @param string   $title Title.
	 * @param float    $w     Width available (mm).
	 * @param float    $h     Line height (mm).
	 * @param float    $size  Preferred font size (pt, bold).
	 * @param int      $ln    Where to go after the cell (FPDF).
	 * @param string   $align Alignment.
	 */
	final protected function fitted_title( Document $pdf, string $title, float $w, float $h, float $size, int $ln, string $align ): void {
		$pdf->SetFont( 'Noto', 'B', $size );
		$wide = (float) $pdf->GetStringWidth( $title );
		if ( $wide > $w && $wide > 0 ) {
			$pdf->SetFontSize( max( 7.0, floor( $size * $w / $wide * 10 ) / 10 ) );
		}
		$pdf->Cell( $w, $h, $title, 0, $ln, $align );
	}

	/**
	 * Issuer and recipient.
	 *
	 * @param Document    $pdf  Document.
	 * @param InvoiceData $data Data.
	 */
	final protected function parties( Document $pdf, InvoiceData $data ): void {
		$pdf->Ln( 2 );
		$half = $pdf->inner_width() / 2;
		$top  = $pdf->GetY();
		// 0.2.8: the address by fields (IssuerAddress); free text of older versions is read as line 1.
		$lines = array_merge(
			array( (string) $data->issuer['name'], 'NIF: ' . (string) $data->issuer['nif'] ),
			\Factova\Setup\IssuerAddress::lines( \Factova\Setup\IssuerAddress::decode( (string) ( $data->issuer['address'] ?? '' ) ) )
		);
		$this->block( $pdf, __( 'Issuer', 'factova' ), $lines, $pdf->left(), $top, $half - 4 );
		$left_end = $pdf->GetY();

		/**
		 * Recipients of the record.
		 *
		 * @var Party[] $recipients
		 */
		$recipients = (array) $data->record['recipients'];
		if ( $recipients ) {
			$lines = array();
			foreach ( $recipients as $party ) {
				$lines[] = $party->name;
				if ( null !== $party->nif ) {
					$lines[] = 'NIF: ' . $party->nif;
				} elseif ( null !== $party->other_id && \Factova\Fiscal\Codes\IdType::VAT_NUMBER === $party->other_id->id_type ) {
					// 0.2.8: an EU VAT number is labelled as such.
					$lines[] = 'NIF-IVA: ' . $party->other_id->id;
				} elseif ( null !== $party->other_id ) {
					/* translators: 1: identifier, 2: country code. */
					$lines[] = sprintf( __( 'Tax ID: %1$s (%2$s)', 'factova' ), $party->other_id->id, (string) ( $party->other_id->country ?? substr( $party->other_id->id, 0, 2 ) ) );
				}
			}
			// 0.2.8 (RD 1619/2012 art. 6.1.e): the address of the recipient, frozen with the invoice.
			// AUDITORIA-0.2.8 M-2: only the address of the recipient in force (CurrentRecipient::address()).
			$address = $data->recipient_address;
			if ( $address ) {
				$lines   = array_merge( $lines, \Factova\Setup\IssuerAddress::lines( array_map( 'strval', $address ) ) );
				$country = (string) ( $address['country'] ?? '' );
				if ( '' !== $country && 'ES' !== $country ) {
					$lines[] = function_exists( 'WC' ) ? html_entity_decode( (string) ( WC()->countries->get_countries()[ $country ] ?? $country ), ENT_QUOTES, 'UTF-8' ) : $country;
				}
			}
			$this->block( $pdf, __( 'Customer', 'factova' ), $lines, $pdf->left() + $half + 4, $top, $half - 4 );
		}
		$pdf->SetY( max( $left_end, $pdf->GetY() ) + 3 );
	}

	/**
	 * A titled block of lines.
	 *
	 * @param Document $pdf   Document.
	 * @param string   $title Title.
	 * @param string[] $lines Lines.
	 * @param float    $x     Left.
	 * @param float    $y     Top.
	 * @param float    $w     Width.
	 */
	protected function block( Document $pdf, string $title, array $lines, float $x, float $y, float $w ): void {
		$pdf->SetXY( $x, $y );
		$pdf->SetFont( 'Noto', 'B', self::BODY_PT );
		$pdf->Cell( $w, 5, $title, 0, 2 );
		$pdf->SetFont( 'Noto', '', self::BODY_PT );
		foreach ( $lines as $line ) {
			$pdf->Cell( $w, 4.5, $line, 0, 2 );
		}
	}

	/**
	 * Corrected or replaced invoices and the reason.
	 *
	 * @param Document    $pdf  Document.
	 * @param InvoiceData $data Data.
	 */
	final protected function references( Document $pdf, InvoiceData $data ): void {
		$pdf->SetFont( 'Noto', '', self::BODY_PT );
		/**
		 * Rectified invoice.
		 *
		 * @var InvoiceId $id
		 */
		foreach ( (array) $data->record['rectified'] as $id ) {
			/* translators: 1: invoice number, 2: date. */
			$pdf->MultiCell( 0, 4.5, sprintf( __( 'Corrects invoice %1$s of %2$s.', 'factova' ), $id->num_serie, $id->issue_date_string() ) );
		}
		if ( (array) $data->record['substituted'] ) {
			$numbers = array_map( static fn( InvoiceId $id ): string => $id->num_serie . ' (' . $id->issue_date_string() . ')', (array) $data->record['substituted'] );
			/* translators: %s: list of invoice numbers. */
			$pdf->MultiCell( 0, 4.5, sprintf( __( 'Replaces the simplified invoices %s.', 'factova' ), implode( ', ', $numbers ) ) );
		}
		if ( null !== $data->record['rectification_type'] ) {
			$pdf->MultiCell( 0, 4.5, 'S' === $data->record['rectification_type']->value ? __( 'Correction by substitution.', 'factova' ) : __( 'Correction by differences.', 'factova' ) );
		}
		/* translators: %s: description of the operation. */
		$pdf->MultiCell( 0, 4.5, sprintf( __( 'Description: %s', 'factova' ), (string) $data->record['description'] ) );
		$pdf->Ln( 2 );
	}

	/**
	 * Lines of the invoice.
	 *
	 * @param Document             $pdf          Document.
	 * @param InvoiceData          $data         Data.
	 * @param array<string, mixed> $presentation Presentation.
	 */
	final protected function lines( Document $pdf, InvoiceData $data, array $presentation ): void {
		$w = $pdf->inner_width();
		$this->table_header( $pdf, array( array( $w * 0.62, __( 'Concept', 'factova' ), 'L' ), array( $w * 0.13, __( 'Qty.', 'factova' ), 'R' ), array( $w * 0.25, __( 'Amount (excl. tax)', 'factova' ), 'R' ) ), $presentation );
		$pdf->SetFont( 'Noto', '', self::BODY_PT );
		foreach ( $data->json( 'line_items' ) as $line ) {
			$pdf->Cell( $w * 0.62, 5, mb_substr( (string) ( $line['name'] ?? '' ), 0, 80 ), 'B' );
			$pdf->Cell( $w * 0.13, 5, (string) ( $line['quantity'] ?? 1 ), 'B', 0, 'R' );
			$pdf->Cell( $w * 0.25, 5, self::money( (int) ( $line['total'] ?? 0 ) ), 'B', 1, 'R' );
		}
		$pdf->Ln( 3 );
	}

	/**
	 * Tax breakdown and totals.
	 *
	 * @param Document             $pdf          Document.
	 * @param InvoiceData          $data         Data.
	 * @param array<string, mixed> $presentation Presentation.
	 */
	final protected function breakdown( Document $pdf, InvoiceData $data, array $presentation ): void {
		$w    = $pdf->inner_width();
		$cols = array( array( $w * 0.3, __( 'Tax base', 'factova' ), 'R' ), array( $w * 0.15, __( 'Rate', 'factova' ), 'R' ), array( $w * 0.2, __( 'Tax', 'factova' ), 'R' ), array( $w * 0.35, __( 'Equivalence surcharge', 'factova' ), 'R' ) );
		$this->table_header( $pdf, $cols, $presentation );
		$pdf->SetFont( 'Noto', '', self::BODY_PT );
		$base_total = 0;
		$re_total   = 0;
		foreach ( $data->taxes as $tax ) {
			$base_total += (int) $tax['base'];
			$re_total   += (int) ( $tax['cuota_re'] ?? 0 );
			$pdf->Cell( $cols[0][0], 5, self::money( (int) $tax['base'] ), 'B', 0, 'R' );
			$pdf->Cell( $cols[1][0], 5, null === $tax['tipo'] ? (string) ( $tax['exencion'] ?? $tax['calificacion'] ) : self::percent( (string) $tax['tipo'] ), 'B', 0, 'R' );
			$pdf->Cell( $cols[2][0], 5, null === $tax['cuota'] ? '—' : self::money( (int) $tax['cuota'] ), 'B', 0, 'R' );
			$pdf->Cell( $cols[3][0], 5, null === $tax['tipo_re'] ? '—' : self::percent( (string) $tax['tipo_re'] ) . ' · ' . self::money( (int) $tax['cuota_re'] ), 'B', 1, 'R' );
		}
		$pdf->Ln( 2 );
		$label = $w * 0.65;
		$value = $w * 0.35;
		$pdf->Cell( $label, 5, __( 'Total tax base', 'factova' ), 0, 0, 'R' );
		$pdf->Cell( $value, 5, self::money( $base_total ), 0, 1, 'R' );
		$pdf->Cell( $label, 5, __( 'Total tax', 'factova' ), 0, 0, 'R' );
		$pdf->Cell( $value, 5, self::money( (int) $data->invoice['cuota_total'] - $re_total ), 0, 1, 'R' );
		if ( 0 !== $re_total ) {
			$pdf->Cell( $label, 5, __( 'Total equivalence surcharge', 'factova' ), 0, 0, 'R' );
			$pdf->Cell( $value, 5, self::money( $re_total ), 0, 1, 'R' );
		}
		$pdf->SetFont( 'Noto', 'B', 11 );
		$pdf->Cell( $label, 7, __( 'Total', 'factova' ), 0, 0, 'R' );
		$pdf->Cell( $value, 7, self::money( (int) $data->invoice['importe_total'] ), 0, 1, 'R' );
		$pdf->Ln( 2 );
	}

	/**
	 * Legal mentions by exemption, qualification and regime [ASESOR: final wording].
	 *
	 * @param Document    $pdf  Document.
	 * @param InvoiceData $data Data.
	 */
	final protected function mentions( Document $pdf, InvoiceData $data ): void {
		$texts = array();
		foreach ( $data->taxes as $tax ) {
			$texts[] = match ( (string) $tax['exencion'] ) {
				'E1'    => __( 'VAT exempt operation (art. 20 Ley 37/1992).', 'factova' ),
				'E2'    => __( 'VAT exempt operation: export (art. 21 Ley 37/1992).', 'factova' ),
				'E3'    => __( 'VAT exempt operation (art. 22 Ley 37/1992).', 'factova' ),
				'E4'    => __( 'VAT exempt operation (arts. 23 and 24 Ley 37/1992).', 'factova' ),
				'E5'    => __( 'VAT exempt intra-Community supply (art. 25 Ley 37/1992).', 'factova' ),
				'E6'    => __( 'VAT exempt operation (Ley 37/1992).', 'factova' ),
				default => '',
			};
			$texts[] = match ( (string) $tax['calificacion'] ) {
				'S2'    => __( 'Reverse charge: the customer is liable for the VAT.', 'factova' ),
				'N1'    => __( 'Operation not subject to VAT (arts. 7, 14 Ley 37/1992 and others).', 'factova' ),
				'N2'    => __( 'Operation not subject to Spanish VAT under the place-of-supply rules.', 'factova' ),
				default => '',
			};
			if ( null !== $tax['tipo_re'] ) {
				$texts[] = __( 'Operation under the equivalence surcharge scheme.', 'factova' );
			}
			if ( '17' === $tax['clave_regimen'] ) {
				$texts[] = __( 'Operation under the One-Stop Shop (OSS) scheme.', 'factova' );
			}
		}
		$texts = array_values( array_unique( array_filter( $texts ) ) );
		$pdf->SetFont( 'Noto', '', self::BODY_PT );
		foreach ( $texts as $text ) {
			$pdf->MultiCell( 0, 4.5, $text );
		}
	}

	/**
	 * Header row of a table.
	 *
	 * @param Document                                    $pdf          Document.
	 * @param list<array{0: float, 1: string, 2: string}> $cols     Width, label, alignment.
	 * @param array<string, mixed>                        $presentation Presentation.
	 */
	protected function table_header( Document $pdf, array $cols, array $presentation ): void {
		list( $r, $g, $b ) = self::rgb( (string) ( $presentation['accent'] ?? '#1d2327' ) );
		$pdf->SetFont( 'Noto', 'B', self::BODY_PT );
		$pdf->SetFillColor( $r, $g, $b );
		$pdf->SetTextColor( 255, 255, 255 );
		$last = count( $cols ) - 1;
		foreach ( $cols as $i => $col ) {
			$pdf->Cell( $col[0], 6, $col[1], 0, $i === $last ? 1 : 0, $col[2], true );
		}
		$pdf->SetTextColor( 0, 0, 0 );
	}

	/**
	 * 1234.5 € style amount (cents in, Spanish format out).
	 *
	 * @param int $cents Cents.
	 */
	public static function money( int $cents ): string {
		return ( $cents < 0 ? '-' : '' ) . number_format( abs( $cents ) / 100, 2, ',', '.' ) . ' €';
	}

	/**
	 * "21 %" from a DECIMAL(5,2) string.
	 *
	 * @param string $value Value.
	 */
	public static function percent( string $value ): string {
		return rtrim( rtrim( number_format( (float) $value, 2, ',', '' ), '0' ), ',' ) . ' %';
	}

	/**
	 * Hex colour to RGB.
	 *
	 * @param string $hex Colour.
	 * @return array{0: int, 1: int, 2: int}
	 */
	public static function rgb( string $hex ): array {
		$hex = ltrim( $hex, '#' );
		if ( ! preg_match( '/^[0-9a-fA-F]{6}$/', $hex ) ) {
			$hex = '1d2327';
		}
		return array( (int) hexdec( substr( $hex, 0, 2 ) ), (int) hexdec( substr( $hex, 2, 2 ) ), (int) hexdec( substr( $hex, 4, 2 ) ) );
	}
}
