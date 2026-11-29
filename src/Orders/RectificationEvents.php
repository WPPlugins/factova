<?php
/**
 * Corrective invoices made visible: order notes, alerts and the customer email.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Orders;

use Factova\Fiscal\Environment;
use Factova\Issuing\RecordView;
use Factova\Persistence\Connection;
use Factova\Persistence\QueueRepository;

defined( 'ABSPATH' ) || exit;

/**
 * DECISIONES «Las rectificativas tienen que verse en el plugin»:
 *
 * - a private order note for every corrective invoice issued, and another one when a corrective
 *   invoice is proposed and waits in Pending (cancelled with invoice, refunds on hold);
 * - an alert (Overview and email) when a corrective invoice waits or the AEAT rejects it;
 * - the customer gets the PDF of a corrective invoice that has no WooCommerce refund (a cancellation,
 *   or one issued from Facturas) in a Factova email; with a refund it goes in the refund email.
 *
 * Everything here is read-only for the fiscal data: it runs after the COMMIT.
 *
 * @since 0.2.0
 */
final class RectificationEvents {

	public const NOTE_META     = '_factova_rectification_note';
	public const REJECT_OPTION = 'factova_rectification_rejections';
	public const EMAIL_ACTION  = 'factova_corrective_invoice_email';

	/**
	 * Constructor.
	 *
	 * @param Connection        $db        Connection.
	 * @param CancelledInvoices $cancelled Cancelled with invoice.
	 */
	public function __construct( private Connection $db, private CancelledInvoices $cancelled ) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'factova_record_created', array( $this, 'on_record' ) );
		add_action( 'factova_rectification_pending', array( $this, 'on_pending' ), 10, 4 );
		add_action( 'factova_dispatch_finished', array( $this, 'on_dispatch' ), 20, 2 );
	}

	/**
	 * A record was committed: note, cancelled hold and customer email for new corrective invoices.
	 *
	 * @param mixed $record RecordView.
	 */
	public function on_record( $record ): void {
		if ( ! $record instanceof RecordView || 'alta' !== $record->kind ) {
			return;
		}
		$p   = $this->db->prefix();
		$row = $this->db->row(
			"SELECT i.*, r.subsanacion FROM {$p}factova_invoices i INNER JOIN {$p}factova_records r ON r.id = %d WHERE i.id = %d",
			array( $record->record_id, $record->invoice_id )
		);
		if ( null === $row || 'S' === $row['subsanacion'] || ! str_starts_with( (string) $row['invoice_type'], 'R' ) || null === $row['order_id'] ) {
			return;
		}
		$order = wc_get_order( (int) $row['order_id'] );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$original = ( new \Factova\Persistence\RectificationQuery( $this->db ) )->originals( array( $row ) )[ (int) $row['id'] ]['number'] ?? '';
		$order->add_order_note(
			sprintf(
				/* translators: 1: corrective invoice number, 2: type (R1-R5), 3: amount, 4: corrected invoice number. */
				__( 'Factova: corrective invoice %1$s (%2$s) issued for %3$s. It corrects invoice %4$s.', 'factova' ),
				(string) $row['num_serie_factura'],
				(string) $row['invoice_type'],
				self::money( (int) $row['importe_total'] ),
				'' === $original ? '–' : $original
			)
		);
		$order->delete_meta_data( self::NOTE_META );
		$order->save();
		$this->cancelled->sync( $order );

		if ( null === $row['refund_id'] && Environment::PRODUCTION->value === $row['environment'] ) {
			/**
			 * Sends the customer the PDF of a corrective invoice without WooCommerce refund (the
			 * «Corrective invoice» email of WooCommerce > Settings > Emails).
			 *
			 * @since 0.2.0
			 *
			 * @param int $order_id   Order.
			 * @param int $invoice_id Corrective invoice.
			 */
			do_action( 'factova_corrective_invoice_email', (int) $row['order_id'], (int) $row['id'] ); // Same as self::EMAIL_ACTION; Pdf\CustomerScreens sends it.
		}
	}

	/**
	 * A corrective invoice waits in Pending: one note per proposal, and an alert.
	 *
	 * @param mixed $order_id  Order.
	 * @param mixed $refund_id Refund (0 for a cancellation).
	 * @param mixed $reason    HoldReason.
	 * @param mixed $amount    Gross cents.
	 */
	public function on_pending( $order_id, $refund_id = 0, $reason = null, $amount = 0 ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order || ! $reason instanceof HoldReason ) {
			return;
		}
		$key = md5( (int) $refund_id . '|' . $reason->code . '|' . $reason->detail );
		if ( $order->get_meta( self::NOTE_META ) !== $key ) {
			$order->add_order_note(
				HoldReason::CANCELLED_INVOICED === $reason->code
					? sprintf(
						/* translators: %s: amount. */
						__( 'Factova: the order has an invoice and is no longer paid. A corrective invoice for %s is proposed in Facturas > Pending. The invoice is never cancelled at the AEAT.', 'factova' ),
						self::money( abs( (int) $amount ) )
					)
					: sprintf(
						/* translators: 1: refund id, 2: reason. */
						__( 'Factova: the corrective invoice of refund #%1$d is waiting in Facturas > Pending. %2$s', 'factova' ),
						(int) $refund_id,
						$reason->message()
					)
			);
			$order->update_meta_data( self::NOTE_META, $key );
			$order->save();
		}
		do_action(
			'factova_alert',
			'rectification_pending',
			array(
				'order'  => (int) $order_id,
				'refund' => (int) $refund_id,
				'reason' => $reason->code,
			)
		);
	}

	/**
	 * After a dispatch: corrective invoices the AEAT rejected (once each).
	 *
	 * @param mixed $chain_id Chain.
	 * @param mixed $outcome  DispatchOutcome (unused: the queue is the source of truth).
	 */
	public function on_dispatch( $chain_id, $outcome = null ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Hook signature.
		$p    = $this->db->prefix();
		$rows = $this->db->rows(
			"SELECT r.id AS record_id, i.id, i.num_serie_factura, i.order_id FROM {$p}factova_queue q
			INNER JOIN {$p}factova_records r ON r.id = q.record_id
			INNER JOIN {$p}factova_invoices i ON i.id = r.invoice_id
			WHERE q.chain_id = %d AND q.status = %s AND r.kind = 'alta' AND i.invoice_type LIKE %s
			ORDER BY r.id DESC LIMIT 50",
			array( (int) $chain_id, QueueRepository::REJECTED, 'R%' )
		);
		if ( ! $rows ) {
			return;
		}
		$seen = get_option( self::REJECT_OPTION, array() );
		$seen = is_array( $seen ) ? array_map( 'intval', $seen ) : array();
		$new  = array();
		foreach ( $rows as $row ) {
			if ( in_array( (int) $row['record_id'], $seen, true ) ) {
				continue;
			}
			$seen[] = (int) $row['record_id'];
			$new[]  = (string) $row['num_serie_factura'];
			$order  = null === $row['order_id'] ? null : wc_get_order( (int) $row['order_id'] );
			if ( $order instanceof \WC_Order ) {
				$order->add_order_note(
					/* translators: %s: corrective invoice number. */
					sprintf( __( 'Factova: the AEAT rejected corrective invoice %s. Correct it (subsanación) from Facturas.', 'factova' ), (string) $row['num_serie_factura'] )
				);
			}
		}
		if ( $new ) {
			$seen = array_slice( $seen, -500 );
			if ( false === get_option( self::REJECT_OPTION, false ) ) {
				add_option( self::REJECT_OPTION, $seen, '', false );
			} else {
				update_option( self::REJECT_OPTION, $seen, false );
			}
			do_action( 'factova_alert', 'rectification_rejected', array( 'invoices' => implode( ', ', $new ) ) );
		}
	}

	/**
	 * Corrective invoices whose last record the AEAT rejected (the alert ends when there are none).
	 *
	 * @param Connection $db Connection.
	 */
	public static function rejected_count( Connection $db ): int {
		$p = $db->prefix();
		return (int) $db->value(
			"SELECT COUNT(*) FROM {$p}factova_invoices i
			INNER JOIN {$p}factova_records r ON r.id = (SELECT MAX(r2.id) FROM {$p}factova_records r2 WHERE r2.invoice_id = i.id)
			INNER JOIN {$p}factova_queue q ON q.record_id = r.id
			WHERE i.invoice_type LIKE %s AND q.status = %s",
			array( 'R%', QueueRepository::REJECTED )
		);
	}

	/**
	 * Amount for notes.
	 *
	 * @param int $cents Cents.
	 */
	private static function money( int $cents ): string {
		return \Factova\Admin\Display::money( $cents ); // UX M8: «48,40 €» whatever the WooCommerce format.
	}
}
