<?php
/**
 * Renders invoice PDFs.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Pdf;

use Factova\Core\Settings;
use Factova\Pdf\Templates\ClassicTemplate;
use Factova\Pdf\Templates\ModernTemplate;
use Factova\Persistence\Connection;

defined( 'ABSPATH' ) || exit;

/**
 * Picks the template and the presentation and draws the frozen data. Watermarks: "PRUEBAS - SIN
 * VALIDEZ FISCAL" for the test environment (ARCHITECTURE § 3.2) and "ANULADA" on admin copies of a
 * cancelled invoice (§ 3.7). No advertising in the PDF, ever (PRODUCT-SPEC § 6).
 *
 * @since 0.4.0
 */
final class Renderer {

	public const WATERMARK_TEST      = 'PRUEBAS - SIN VALIDEZ FISCAL';
	public const WATERMARK_CANCELLED = 'ANULADA';

	/**
	 * Constructor.
	 *
	 * @param Connection $db        Connection.
	 * @param string     $fonts_dir Fonts folder.
	 */
	public function __construct( private Connection $db, private string $fonts_dir ) {
	}

	/**
	 * Registered templates.
	 *
	 * @return array<string, PdfTemplateInterface>
	 */
	public function templates(): array {
		$templates = array();
		/**
		 * Filters the PDF templates (extensions add their own).
		 *
		 * @since 0.4.0
		 *
		 * @param PdfTemplateInterface[] $templates Templates.
		 */
		$lite = array(
			'classic' => new ClassicTemplate(),
			'modern'  => new ModernTemplate(),
		);
		foreach ( (array) apply_filters( 'factova_pdf_templates', array_values( $lite ) ) as $template ) {
			// AUDITORIA M2: only subclasses of AbstractTemplate, whose fiscal content (QR, legend,
			// identification, parties, breakdown, mentions) is final; the Lite ids cannot be replaced.
			if ( $template instanceof \Factova\Pdf\Templates\AbstractTemplate && ! isset( $lite[ $template->id() ] ) ) {
				$templates[ $template->id() ] = $template;
			}
		}
		return $lite + $templates;
	}

	/**
	 * Draws an invoice and returns the document (bytes with ->Output( 'S' )).
	 *
	 * @param int  $invoice_id Invoice.
	 * @param bool $admin_copy Admin copy (shows ANULADA when cancelled).
	 * @throws \RuntimeException When the PDF cannot be drawn even without the logo.
	 */
	public function document( int $invoice_id, bool $admin_copy = false ): Document {
		// 0.2.8: the invoice is a document for the customer, in the language of the site, also when an
		// administrator with another profile language downloads it (Factova no longer forces es_ES).
		$switched = function_exists( 'switch_to_locale' ) && determine_locale() !== get_locale() && switch_to_locale( get_locale() );
		try {
			return $this->draw( $invoice_id, $admin_copy );
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}

	/**
	 * Draws the PDF (in the locale chosen by document()).
	 *
	 * @param int  $invoice_id Invoice.
	 * @param bool $admin_copy Whether it is the copy for the admin.
	 * @throws \RuntimeException When the PDF engine fails.
	 */
	private function draw( int $invoice_id, bool $admin_copy ): Document {
		$data         = InvoiceData::load( $this->db, $invoice_id );
		$presentation = $this->presentation( $data );
		$templates    = $this->templates();
		$template     = $templates[ (string) $presentation['template'] ] ?? $templates['classic'] ?? new ClassicTemplate();

		// AUDITORIA Z-1: the logo is presentation only. If the PDF engine cannot draw it (an image it
		// does not support that got past the checks of logo_size()), the invoice is drawn again without
		// logo instead of failing the download, the email or the export. Nothing fiscal depends on the
		// logo. Any other failure of the engine (tFPDF throws \Exception, with server paths in the
		// message) becomes a \RuntimeException without them, which every caller already handles.
		$attempts = '' === $presentation['logo_path'] ? array( $presentation ) : array( $presentation, array( 'logo_path' => '' ) + $presentation );
		$failure  = new \RuntimeException( 'The invoice PDF could not be drawn.' );
		foreach ( $attempts as $attempt ) {
			$pdf = $this->blank( $data, $admin_copy );
			try {
				$template->render( $pdf, $data, $attempt );
				return $pdf;
			} catch ( \RuntimeException $e ) {
				$failure = $e;
			} catch ( \Exception $e ) {
				$failure = new \RuntimeException( 'The invoice PDF could not be drawn.', 0, $e );
			}
		}
		throw $failure;
	}

	/**
	 * Empty document with the metadata and the watermark of an invoice.
	 *
	 * @param InvoiceData $data       Data.
	 * @param bool        $admin_copy Admin copy.
	 */
	private function blank( InvoiceData $data, bool $admin_copy ): Document {
		$pdf = new Document( $this->fonts_dir );
		$pdf->SetTitle( (string) $data->invoice['num_serie_factura'], true );
		$pdf->SetAuthor( (string) $data->issuer['name'], true );
		if ( $data->is_test() ) {
			$pdf->watermark = self::WATERMARK_TEST;
		} elseif ( $admin_copy && $data->cancelled ) {
			$pdf->watermark = self::WATERMARK_CANCELLED;
		}
		return $pdf;
	}

	/**
	 * PDF bytes.
	 *
	 * @param int  $invoice_id Invoice.
	 * @param bool $admin_copy Admin copy.
	 */
	public function render( int $invoice_id, bool $admin_copy = false ): string {
		return (string) $this->document( $invoice_id, $admin_copy )->Output( 'S' );
	}

	/**
	 * Presentation: only template, accent colour, logo and footer text can be filtered; the fiscal
	 * data never pass through a filter (ARCHITECTURE § 1.5).
	 *
	 * @param InvoiceData $data Data.
	 * @return array{template: string, accent: string, logo_path: string, footer: string}
	 */
	public function presentation( InvoiceData $data ): array {
		$settings = (array) Settings::get( 'pdf' );
		$logo_id  = (int) ( $settings['logo_id'] ?? 0 );
		$logo     = $logo_id > 0 ? (string) get_attached_file( $logo_id ) : '';
		$base     = array(
			'template'  => (string) ( $settings['template'] ?? 'classic' ),
			'accent'    => (string) ( $settings['accent'] ?? '#1d2327' ),
			'logo_path' => preg_match( '/\.(png|jpe?g)$/i', $logo ) ? $logo : '',
			'footer'    => (string) ( $settings['footer'] ?? '' ),
		);

		/**
		 * Filters the presentation of an invoice PDF (colours, logo, free texts). Fiscal data are not
		 * part of it and cannot be changed.
		 *
		 * @since 0.4.0
		 *
		 * @param array  $presentation Presentation.
		 * @param string $number       Invoice number (read-only context).
		 */
		$filtered = apply_filters( 'factova_pdf_presentation', $base, (string) $data->invoice['num_serie_factura'] );
		$filtered = is_array( $filtered ) ? $filtered : array();
		return array(
			'template'  => is_string( $filtered['template'] ?? null ) ? $filtered['template'] : $base['template'],
			'accent'    => is_string( $filtered['accent'] ?? null ) && preg_match( '/^#[0-9a-fA-F]{6}$/', $filtered['accent'] ) ? $filtered['accent'] : $base['accent'],
			'logo_path' => is_string( $filtered['logo_path'] ?? null ) && is_readable( $filtered['logo_path'] ) ? $filtered['logo_path'] : $base['logo_path'],
			'footer'    => is_string( $filtered['footer'] ?? null ) ? mb_substr( wp_strip_all_tags( $filtered['footer'] ), 0, 300 ) : $base['footer'],
		);
	}
}
