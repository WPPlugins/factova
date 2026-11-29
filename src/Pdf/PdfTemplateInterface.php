<?php
/**
 * PDF template.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Pdf;

defined( 'ABSPATH' ) || exit;

/**
 * Registry interface (ARCHITECTURE § 1.4): the Lite ships "Classic" and "Modern"; extensions add
 * templates through `factova_pdf_templates`. A template only decides the presentation: the fiscal data
 * and the QR block are drawn by AbstractTemplate and cannot be changed.
 *
 * @since 0.4.0
 */
interface PdfTemplateInterface {

	/**
	 * Template id.
	 */
	public function id(): string;

	/**
	 * Human name.
	 */
	public function name(): string;

	/**
	 * Draws the invoice.
	 *
	 * @param Document             $pdf          Document.
	 * @param InvoiceData          $data         Frozen data.
	 * @param array<string, mixed> $presentation Accent colour, logo path, footer text.
	 */
	public function render( Document $pdf, InvoiceData $data, array $presentation ): void;
}
