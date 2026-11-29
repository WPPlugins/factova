<?php
/**
 * Private storage of the generated PDFs.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Pdf;

use Factova\Persistence\Connection;
use Factova\Persistence\InvoiceRepository;

defined( 'ABSPATH' ) || exit;

/**
 * `factova-private/<suffix>/pdf/<year>/<uuid>-<token>.pdf` (ARCHITECTURE § 6.2): generated the first
 * time it is needed and served from disk afterwards, so the customer's copy never changes even if the
 * template does. The token is an HMAC with the integrity key, so the name cannot be guessed and does
 * not need a mutable table. Never served by direct URL; never deleted on uninstall.
 *
 * @since 0.4.0
 */
final class Storage {

	/**
	 * Constructor.
	 *
	 * @param Connection $db       Connection.
	 * @param string     $dir      Private directory.
	 * @param Renderer   $renderer Renderer.
	 */
	public function __construct( private Connection $db, private string $dir, private Renderer $renderer ) {
	}

	/**
	 * Path of an invoice PDF, generated if missing.
	 *
	 * @param int $invoice_id Invoice.
	 * @throws \RuntimeException When the invoice does not exist or the file cannot be written.
	 */
	public function get( int $invoice_id ): string {
		$invoice = ( new InvoiceRepository( $this->db ) )->find( $invoice_id );
		if ( null === $invoice ) {
			throw new \RuntimeException( 'Invoice not found.' );
		}
		$path = $this->path( $invoice );
		if ( is_readable( $path ) ) {
			return $path;
		}
		if ( ! is_dir( dirname( $path ) ) && ! wp_mkdir_p( dirname( $path ) ) ) {
			throw new \RuntimeException( 'Cannot create the PDF folder.' );
		}
		$tmp = $path . '.' . bin2hex( random_bytes( 4 ) ) . '.tmp';
		// Private file written atomically (temporary name + rename); WP_Filesystem may need credentials and cannot rename atomically.
		if ( false === file_put_contents( $tmp, $this->renderer->render( $invoice_id ) ) || ! rename( $tmp, $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.rename_rename -- See the comment above (atomic write from cron, without credentials).
			throw new \RuntimeException( 'Cannot write the PDF.' );
		}
		chmod( $path, 0640 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Invoice PDF in the private folder: not readable by other users of the server.
		return $path;
	}

	/**
	 * Path for an invoice row.
	 *
	 * @param array<string, string|null> $invoice Invoice row.
	 */
	public function path( array $invoice ): string {
		$year  = substr( (string) $invoice['issue_date'], -4 );
		$token = substr( \Factova\Integrity\SiteSecret::token( 'pdf|' . $invoice['uuid'] ), 0, 20 ); // Not the integrity key (AUDITORIA B1).
		return rtrim( $this->dir, '/' ) . '/pdf/' . $year . '/' . $invoice['uuid'] . '-' . $token . '.pdf';
	}
}
