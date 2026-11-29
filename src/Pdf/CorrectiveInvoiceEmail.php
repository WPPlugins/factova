<?php
/**
 * Customer email with a corrective invoice that has no WooCommerce refund.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Pdf;

defined( 'ABSPATH' ) || exit;

/**
 * «Corrective invoice» in WooCommerce > Settings > Emails. Sent when a corrective invoice is issued
 * without a WooCommerce refund (an order cancelled with invoice, or a corrective invoice from
 * Facturas), production only; its PDF goes attached (Pdf\CustomerScreens::attachments()). With a
 * refund, the PDF goes in the refund email of WooCommerce instead.
 *
 * Loaded only through `woocommerce_email_classes`, when \WC_Email exists.
 *
 * @since 0.2.0
 */
class CorrectiveInvoiceEmail extends \WC_Email {

	public const ID = 'factova_corrective_invoice';

	/**
	 * Corrective invoice being sent.
	 *
	 * @var int
	 */
	public $invoice_id = 0;

	/**
	 * Its number.
	 *
	 * @var string
	 */
	public $invoice_number = '';

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id             = self::ID;
		$this->customer_email = true;
		$this->title          = __( 'Corrective invoice (Factova)', 'factova' );
		$this->description    = __( 'Sends the customer the PDF of a corrective invoice issued without a WooCommerce refund, for example when an invoiced order is cancelled. With a refund, the PDF goes in the refund email.', 'factova' );
		$this->placeholders   = array(
			'{order_number}'   => '',
			'{invoice_number}' => '',
		);
		parent::__construct();
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( 'Corrective invoice {invoice_number} for your order {order_number}', 'factova' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Corrective invoice', 'factova' );
	}

	/**
	 * Sends it.
	 *
	 * @param int $order_id   Order.
	 * @param int $invoice_id Corrective invoice.
	 */
	public function trigger( $order_id, $invoice_id = 0 ): void {
		$this->setup_locale();
		$order = wc_get_order( (int) $order_id );
		if ( $order instanceof \WC_Order ) {
			$this->object                           = $order;
			$this->recipient                        = $order->get_billing_email();
			$this->invoice_id                       = (int) $invoice_id;
			$this->invoice_number                   = $this->number( (int) $invoice_id );
			$this->placeholders['{order_number}']   = $order->get_order_number();
			$this->placeholders['{invoice_number}'] = $this->invoice_number;
			if ( $this->is_enabled() && $this->get_recipient() ) {
				$this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
			}
		}
		$this->restore_locale();
	}

	/**
	 * HTML body.
	 *
	 * @return string
	 */
	public function get_content_html() {
		ob_start();
		do_action( 'woocommerce_email_header', $this->get_heading(), $this ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce email layout.
		echo '<p>' . esc_html( $this->text() ) . '</p>';
		$extra = $this->get_additional_content();
		if ( $extra ) {
			echo wp_kses_post( wpautop( wptexturize( $extra ) ) );
		}
		do_action( 'woocommerce_email_footer', $this ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce email layout.
		return (string) ob_get_clean();
	}

	/**
	 * Plain body.
	 *
	 * @return string
	 */
	public function get_content_plain() {
		$extra = $this->get_additional_content();
		return $this->get_heading() . "\n\n" . $this->text() . ( $extra ? "\n\n" . wp_strip_all_tags( $extra ) : '' ) . "\n";
	}

	/**
	 * Main text.
	 */
	private function text(): string {
		$order = $this->object instanceof \WC_Order ? $this->object->get_order_number() : '';
		/* translators: 1: corrective invoice number, 2: order number. */
		return sprintf( __( 'We attach corrective invoice %1$s for your order %2$s. It corrects the invoice of the order; you do not need to do anything.', 'factova' ), $this->invoice_number, $order );
	}

	/**
	 * Number of an invoice.
	 *
	 * @param int $invoice_id Invoice.
	 */
	private function number( int $invoice_id ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT num_serie_factura FROM {$wpdb->prefix}factova_invoices WHERE id = %d", $invoice_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table, one row.
	}
}
