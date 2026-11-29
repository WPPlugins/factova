<?php
/**
 * Invoice downloads through PHP.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Pdf;

use Factova\Admin\Capabilities;
use Factova\Fiscal\Environment;
use Factova\Persistence\Connection;

defined( 'ABSPATH' ) || exit;

/**
 * Customers: `?factova-invoice=<uuid>&key=<order key>`; only the owner of the order (logged in) or
 * whoever has the order key (guests), only production invoices and never cancelled ones.
 * Admin: `admin-post.php?action=factova_invoice_pdf&invoice=<id>` with a nonce and
 * `factova_view_invoices`; cancelled invoices get the "ANULADA" mark and are not stored.
 * (ARCHITECTURE § 6.2.)
 *
 * @since 0.4.0
 */
final class Download {

	public const QUERY_VAR    = 'factova-invoice';
	public const ADMIN_ACTION = 'factova_invoice_pdf';

	/**
	 * Constructor.
	 *
	 * @param Connection $db       Connection.
	 * @param Storage    $storage  Storage.
	 * @param Renderer   $renderer Renderer.
	 */
	public function __construct( private Connection $db, private Storage $storage, private Renderer $renderer ) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'template_redirect', array( $this, 'handle_customer' ) );
		add_action( 'admin_post_' . self::ADMIN_ACTION, array( $this, 'handle_admin' ) );
	}

	/**
	 * Customer download URL.
	 *
	 * @param array<string, string|null> $invoice Invoice row.
	 * @param \WC_Order                  $order   Order.
	 */
	public static function customer_url( array $invoice, \WC_Order $order ): string {
		return add_query_arg(
			array(
				self::QUERY_VAR => rawurlencode( (string) $invoice['uuid'] ),
				'key'           => rawurlencode( $order->get_order_key() ),
			),
			home_url( '/' )
		);
	}

	/**
	 * Admin download URL.
	 *
	 * @param int $invoice_id Invoice.
	 */
	public static function admin_url( int $invoice_id ): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ADMIN_ACTION . '&invoice=' . $invoice_id ), self::ADMIN_ACTION . '_' . $invoice_id );
	}

	/**
	 * Invoices a customer may download for an order (production, not cancelled).
	 *
	 * @param \WC_Order $order Order.
	 * @return list<array<string, string|null>>
	 */
	public function customer_invoices( \WC_Order $order ): array {
		$p    = $this->db->prefix();
		$rows = $this->db->rows( "SELECT * FROM {$p}factova_invoices WHERE order_id = %d AND environment = %s ORDER BY id ASC", array( $order->get_id(), Environment::PRODUCTION->value ) );
		return array_values( array_filter( $rows, fn( array $row ): bool => ! $this->is_cancelled( (int) $row['id'] ) ) );
	}

	/**
	 * Whether a customer may download an invoice.
	 *
	 * @param array<string, string|null> $invoice Invoice row.
	 * @param \WC_Order|null             $order   Its order.
	 * @param int                        $user_id Current user.
	 * @param string                     $key     Order key from the URL.
	 */
	public function customer_can_download( array $invoice, ?\WC_Order $order, int $user_id, string $key ): bool {
		if ( null === $order || (int) $invoice['order_id'] !== $order->get_id() || Environment::PRODUCTION->value !== $invoice['environment'] || $this->is_cancelled( (int) $invoice['id'] ) ) {
			return false;
		}
		$owner = $user_id > 0 && $order->get_customer_id() === $user_id;
		return $owner || ( '' !== $key && hash_equals( $order->get_order_key(), $key ) );
	}

	/**
	 * Front-end request.
	 */
	public function handle_customer(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Authorised by order ownership or the secret order key, like WooCommerce's own order pages.
		if ( ! isset( $_GET[ self::QUERY_VAR ] ) ) {
			return;
		}
		$uuid = sanitize_text_field( wp_unslash( (string) $_GET[ self::QUERY_VAR ] ) );
		$key  = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['key'] ) ) : '';
		// phpcs:enable
		$p       = $this->db->prefix();
		$invoice = preg_match( '/^[0-9a-f-]{36}$/', $uuid ) ? $this->db->row( "SELECT * FROM {$p}factova_invoices WHERE uuid = %s", array( $uuid ) ) : null;
		$order   = null === $invoice || null === $invoice['order_id'] ? null : wc_get_order( (int) $invoice['order_id'] );
		if ( null === $invoice || ! $this->customer_can_download( $invoice, $order instanceof \WC_Order ? $order : null, get_current_user_id(), $key ) ) {
			wp_die( esc_html__( 'You cannot download this invoice.', 'factova' ), '', array( 'response' => 403 ) );
		}
		try {
			$file = $this->storage->get( (int) $invoice['id'] );
		} catch ( \RuntimeException $e ) {
			// AUDITORIA L7: a clear message instead of a fatal error.
			wp_die( esc_html__( 'The invoice could not be prepared right now. Please try again in a few minutes.', 'factova' ), '', array( 'response' => 503 ) );
		}
		$this->send( $file, (string) $invoice['num_serie_factura'] );
	}

	/**
	 * Admin request.
	 */
	public function handle_admin(): void {
		// The nonce is bound to the invoice, so it is checked first, with the id it was made for.
		check_admin_referer( self::ADMIN_ACTION . '_' . absint( wp_unslash( $_GET['invoice'] ?? 0 ) ) );
		$id = isset( $_GET['invoice'] ) ? absint( wp_unslash( $_GET['invoice'] ) ) : 0;
		if ( ! current_user_can( Capabilities::VIEW_INVOICES ) ) {
			wp_die( esc_html__( 'You cannot download this invoice.', 'factova' ), '', array( 'response' => 403 ) );
		}
		$invoice = ( new \Factova\Persistence\InvoiceRepository( $this->db ) )->find( $id );
		if ( null === $invoice ) {
			wp_die( esc_html__( 'Invoice not found.', 'factova' ), '', array( 'response' => 404 ) );
		}
		if ( $this->is_cancelled( $id ) ) {
			$this->send_bytes( $this->renderer->render( $id, true ), (string) $invoice['num_serie_factura'] );
		}
		$this->send( $this->storage->get( $id ), (string) $invoice['num_serie_factura'] );
	}

	/**
	 * Whether the invoice has a non-rejected anulación.
	 *
	 * @param int $invoice_id Invoice.
	 */
	public function is_cancelled( int $invoice_id ): bool {
		$p = $this->db->prefix();
		return null !== $this->db->value(
			"SELECT r.id FROM {$p}factova_records r LEFT JOIN {$p}factova_queue q ON q.record_id = r.id WHERE r.invoice_id = %d AND r.kind = 'anulacion' AND ( q.status IS NULL OR q.status <> 'rejected' ) LIMIT 1",
			array( $invoice_id )
		);
	}

	/**
	 * Streams a file.
	 *
	 * @param string $path   File.
	 * @param string $number Invoice number (file name).
	 */
	private function send( string $path, string $number ): void {
		$this->send_bytes( (string) file_get_contents( $path ), $number ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local private file.
	}

	/**
	 * Streams bytes and stops.
	 *
	 * @param string $bytes  PDF.
	 * @param string $number Invoice number.
	 */
	private function send_bytes( string $bytes, string $number ): void {
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $number ) . '.pdf"' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Length: ' . strlen( $bytes ) );
		echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary PDF.
		exit;
	}
}
