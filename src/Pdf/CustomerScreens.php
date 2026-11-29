<?php
/**
 * Invoices in emails, My Account and the order confirmation.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Pdf;

defined( 'ABSPATH' ) || exit;

/**
 * ARCHITECTURE § 6.2:
 * - attached to `customer_processing_order` and `customer_completed_order` (the original invoice) and
 *   to `customer_refunded_order` (the latest corrective invoice), production only;
 * - "Invoice" action in My Account > Orders and links in the order details.
 * Test invoices never reach customers (§ 3.2). No advertising (PRODUCT-SPEC § 6).
 *
 * @since 0.4.0
 */
final class CustomerScreens {

	/**
	 * Constructor.
	 *
	 * @param Download $download Download.
	 * @param Storage  $storage  Storage.
	 */
	public function __construct( private Download $download, private Storage $storage ) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_filter( 'woocommerce_email_attachments', array( $this, 'attachments' ), 10, 4 );
		add_filter( 'woocommerce_email_classes', array( $this, 'email_classes' ) );
		add_action( \Factova\Orders\RectificationEvents::EMAIL_ACTION, array( $this, 'send_corrective' ), 10, 2 );
		add_filter( 'woocommerce_my_account_my_orders_actions', array( $this, 'account_action' ), 10, 2 );
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'order_details' ) );
	}

	/**
	 * Email attachments.
	 *
	 * @param mixed  $attachments  Attachments.
	 * @param string $email_id     Email id.
	 * @param mixed  $email_object Object of the email (the order).
	 * @param mixed  $email        The WC_Email (refund email: its refund; Factova email: its invoice).
	 * @return array<int, string>
	 */
	public function attachments( $attachments, $email_id, $email_object = null, $email = null ): array {
		$attachments = (array) $attachments;
		if ( ! $email_object instanceof \WC_Order ) {
			return $attachments;
		}
		$invoices = $this->download->customer_invoices( $email_object );
		$pick     = null;
		if ( in_array( $email_id, array( 'customer_processing_order', 'customer_completed_order' ), true ) ) {
			foreach ( $invoices as $invoice ) {
				if ( in_array( $invoice['invoice_type'], array( 'F1', 'F2', 'F3' ), true ) ) {
					$pick = $invoice;
				}
			}
		} elseif ( in_array( $email_id, array( 'customer_refunded_order', 'customer_partially_refunded_order' ), true ) ) {
			// The corrective invoice of this refund (issued before the email, RefundMapper priority 5);
			// without it, the latest corrective invoice of the order.
			$refund_id = is_object( $email ) && isset( $email->refund ) && $email->refund instanceof \WC_Order_Refund ? $email->refund->get_id() : 0;
			$latest    = null;
			foreach ( $invoices as $invoice ) {
				if ( str_starts_with( (string) $invoice['invoice_type'], 'R' ) ) {
					$latest = $invoice;
					if ( $refund_id > 0 && (int) $invoice['refund_id'] === $refund_id ) {
						$pick = $invoice;
					}
				}
			}
			$pick = $pick ?? $latest;
		} elseif ( CorrectiveInvoiceEmail::ID === $email_id && is_object( $email ) && isset( $email->invoice_id ) ) {
			foreach ( $invoices as $invoice ) {
				if ( (int) $invoice['id'] === (int) $email->invoice_id ) {
					$pick = $invoice;
				}
			}
		}
		if ( null !== $pick ) {
			try {
				$attachments[] = $this->storage->get( (int) $pick['id'] );
			} catch ( \RuntimeException $e ) {
				unset( $e ); // The email still goes out; the invoice can be downloaded later.
			}
		}
		return $attachments;
	}

	/**
	 * Sends the «Corrective invoice» email (a corrective invoice without WooCommerce refund).
	 *
	 * @param int $order_id   Order.
	 * @param int $invoice_id Corrective invoice.
	 */
	public function send_corrective( $order_id, $invoice_id ): void {
		if ( ! function_exists( 'WC' ) || ! class_exists( '\WC_Email' ) ) {
			return;
		}
		// The mailer may have been built before Factova booted: then the email is not in its list.
		$emails = WC()->mailer()->get_emails();
		$email  = $emails['Factova_Corrective_Invoice_Email'] ?? new CorrectiveInvoiceEmail();
		if ( $email instanceof CorrectiveInvoiceEmail ) {
			$email->trigger( (int) $order_id, (int) $invoice_id );
		}
	}

	/**
	 * Registers the «Corrective invoice» email.
	 *
	 * @param array<string, mixed> $emails Email classes.
	 * @return array<string, mixed>
	 */
	public function email_classes( $emails ): array {
		$emails = (array) $emails;
		if ( class_exists( '\WC_Email' ) ) {
			$emails['Factova_Corrective_Invoice_Email'] = new CorrectiveInvoiceEmail();
		}
		return $emails;
	}

	/**
	 * "Invoice" action in My Account > Orders.
	 *
	 * @param array<string, mixed> $actions Actions.
	 * @param \WC_Order            $order   Order.
	 * @return array<string, mixed>
	 */
	public function account_action( $actions, $order ): array {
		$actions = (array) $actions;
		if ( ! $order instanceof \WC_Order ) {
			return $actions;
		}
		foreach ( $this->download->customer_invoices( $order ) as $invoice ) {
			if ( in_array( $invoice['invoice_type'], array( 'F1', 'F2', 'F3' ), true ) ) {
				$actions['factova-invoice'] = array(
					'url'  => Download::customer_url( $invoice, $order ),
					'name' => __( 'Invoice', 'factova' ),
				);
			} elseif ( str_starts_with( (string) $invoice['invoice_type'], 'R' ) ) {
				// The latest corrective invoice; every one is listed in the order details.
				$actions['factova-corrective-invoice'] = array(
					'url'  => Download::customer_url( $invoice, $order ),
					'name' => __( 'Corrective invoice', 'factova' ),
				);
			}
		}
		return $actions;
	}

	/**
	 * Links in the order details (My Account and the classic thank-you page).
	 *
	 * @param \WC_Order $order Order.
	 */
	public function order_details( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$invoices = $this->download->customer_invoices( $order );
		if ( ! $invoices ) {
			return;
		}
		echo '<section class="factova-order-invoices"><h2>' . esc_html__( 'Invoices', 'factova' ) . '</h2><ul>';
		$numbers = array();
		foreach ( $invoices as $invoice ) {
			$numbers[ (string) $invoice['num_serie_factura'] ] = true;
		}
		foreach ( $invoices as $invoice ) {
			$label = (string) $invoice['num_serie_factura'];
			if ( str_starts_with( (string) $invoice['invoice_type'], 'R' ) ) {
				$refs     = json_decode( (string) ( $invoice['refs'] ?? '' ), true );
				$original = is_array( $refs ) ? (string) ( $refs['rectified'][0]['num'] ?? '' ) : '';
				$label    = '' !== $original && isset( $numbers[ $original ] )
					/* translators: 1: corrective invoice number, 2: invoice it corrects. */
					? sprintf( __( 'Corrective invoice %1$s (corrects %2$s)', 'factova' ), $label, $original )
					/* translators: %s: corrective invoice number. */
					: sprintf( __( 'Corrective invoice %s', 'factova' ), $label );
			} else {
				/* translators: %s: invoice number. */
				$label = sprintf( __( 'Invoice %s', 'factova' ), $label );
			}
			echo '<li><a href="' . esc_url( Download::customer_url( $invoice, $order ) ) . '">' . esc_html( $label ) . '</a></li>';
		}
		echo '</ul></section>';
	}
}
