<?php
/**
 * Invoiced orders that become cancelled, failed or pending payment.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Orders;

use Factova\Core\Settings;
use Factova\Fiscal\Codes\Exemption;
use Factova\Fiscal\Codes\InvoiceType;
use Factova\Fiscal\Codes\Qualification;
use Factova\Fiscal\Codes\RectificationType;
use Factova\Fiscal\Codes\RegimeKey;
use Factova\Fiscal\Codes\Tax;
use Factova\Fiscal\FiscalException;
use Factova\Fiscal\Money;
use Factova\Fiscal\Rate;
use Factova\Fiscal\RecordRejectedException;
use Factova\Fiscal\Records\BreakdownLine;
use Factova\Fiscal\Rules\RefundRules;
use Factova\Issuing\DraftFactory;
use Factova\Issuing\IssuerProfile;
use Factova\Issuing\IssuingException;
use Factova\Issuing\IssuingService;
use Factova\Persistence\Connection;
use Factova\Persistence\IssuerRepository;
use Factova\Persistence\RectificationQuery;

defined( 'ABSPATH' ) || exit;

/**
 * DECISIONES «Cancelaciones y otros plugins de facturas» [ASESOR]:
 *
 * - An invoiced order that becomes cancelled, failed or pending payment is **never** cancelled at the
 *   AEAT (anulación is only for invoices issued by mistake). It goes to Pending with
 *   `cancelled_invoiced` («cancelado con factura»).
 * - From Pending, one click issues a corrective invoice by differences (R1 on F1/F3, R5 on F2) for
 *   what is still outstanding: the current invoice of the order after every corrective invoice that
 *   already corrects it (WooCommerce refunds and the Facturas forms), tax line by tax line, so nothing
 *   is corrected twice.
 * - A WooCommerce refund made meanwhile follows its normal flow; once nothing is outstanding, or the
 *   order goes back to another status, the hold is removed.
 * - An order cancelled before it was invoiced generates nothing.
 *
 * @since 0.2.0
 */
final class CancelledInvoices {

	public const STATUSES = array( 'cancelled', 'failed', 'pending' );

	/**
	 * Constructor.
	 *
	 * @param Connection              $db      Connection.
	 * @param IssuerResolverInterface $issuers Issuer resolver (fallback when the obligado row is gone).
	 * @param SeriesResolverInterface $series  Series resolver.
	 * @param callable                $service Lazy IssuingService factory.
	 */
	public function __construct( private Connection $db, private IssuerResolverInterface $issuers, private SeriesResolverInterface $series, private $service ) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'woocommerce_order_status_changed', array( $this, 'on_status_changed' ), 25, 4 );
	}

	/**
	 * Status change: hold when it becomes cancelled, failed or pending; release otherwise.
	 *
	 * @param int       $order_id Order id.
	 * @param string    $from     Old status (unused).
	 * @param string    $to       New status (unused: the order is read again).
	 * @param \WC_Order $order    Order.
	 */
	public function on_status_changed( $order_id, $from = '', $to = '', $order = null ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed,Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Hook signature.
		unset( $from, $to, $order );
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		try {
			$this->sync( $order );
		} catch ( \Throwable $e ) {
			unset( $e ); // The reconciliation sweep checks these orders again.
		}
	}

	/**
	 * What is still outstanding of the current invoice of an order.
	 *
	 * @param int $order_id Order.
	 * @return array{invoice: array<string, string|null>, rectifications: list<array<string, mixed>>, total: int, lines: list<array{row: array<string, string|null>, base: int, quota: int, re: int}>}|null Null without invoice.
	 */
	public function outstanding( int $order_id ): ?array {
		$p       = $this->db->prefix();
		$invoice = $this->db->row(
			"SELECT * FROM {$p}factova_invoices WHERE order_id = %d AND environment = %s AND invoice_type IN ('F1','F2','F3') ORDER BY id DESC LIMIT 1",
			array( $order_id, (string) Settings::get( 'environment' ) )
		);
		if ( null === $invoice ) {
			return null;
		}
		$query          = new RectificationQuery( $this->db );
		$rectifications = $query->of( array( $invoice ) )[ (int) $invoice['id'] ] ?? array();
		$lines          = $query->remaining_lines( (int) $invoice['id'], $rectifications );
		return array(
			'invoice'        => $invoice,
			'rectifications' => $rectifications,
			'total'          => array_sum( array_map( static fn( array $l ): int => $l['base'] + $l['quota'] + $l['re'], $lines ) ),
			'lines'          => $lines,
		);
	}

	/**
	 * Holds an invoiced order with something outstanding; clears the hold when nothing is.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool Whether the order is now held as cancelled with invoice.
	 */
	public function sync( \WC_Order $order ): bool {
		$current = HoldReason::from_meta( $order->get_meta( HoldReason::META ) );
		$held    = null !== $current && HoldReason::CANCELLED_INVOICED === $current->code;
		if ( ! $held && ! in_array( $order->get_status(), self::STATUSES, true ) ) {
			return false; // Nothing to hold and nothing to release: no query.
		}
		$state = in_array( $order->get_status(), self::STATUSES, true ) ? $this->outstanding( $order->get_id() ) : null;
		$open  = null !== $state && $state['total'] > 0;
		if ( null === $state && null !== $current && ! $held && in_array( $order->get_status(), self::STATUSES, true ) ) {
			// Cancelled (or unpaid) before it was invoiced: nothing is issued, so it leaves Pending.
			$order->delete_meta_data( HoldReason::META );
			$order->save();
			return false;
		}
		if ( $open && ! $held ) {
			if ( null !== $current ) {
				return false; // Another reason is more urgent; the sweep comes back later.
			}
			$reason = new HoldReason( HoldReason::CANCELLED_INVOICED, (string) $state['invoice']['num_serie_factura'] );
			$order->update_meta_data( HoldReason::META, $reason->to_array() );
			$order->save();
			/**
			 * Fires when a corrective invoice is proposed and waits in Pending. Read-only.
			 *
			 * @since 0.2.0
			 *
			 * @param int        $order_id  Order.
			 * @param int        $refund_id Refund (0 when the proposal comes from the order status).
			 * @param HoldReason $reason    Reason.
			 * @param int        $amount    Gross amount to correct, in cents (positive).
			 */
			do_action( 'factova_rectification_pending', $order->get_id(), 0, $reason, (int) $state['total'] );
			/** This action is documented in src/Orders/Triggers.php */
			do_action( 'factova_order_held', $order->get_id(), $reason );
		} elseif ( ! $open && $held ) {
			$order->delete_meta_data( HoldReason::META );
			$order->save();
		}
		return $open;
	}

	/**
	 * Issues the proposed corrective invoice for what is outstanding (one click in Pending).
	 *
	 * @param int $order_id Order.
	 * @return int|HoldReason|null Invoice id, the reason it could not be issued, or null when nothing is outstanding.
	 */
	public function rectify( int $order_id ): int|HoldReason|null {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return null;
		}
		// AUDITORIA-FINAL F-2: only while the order is still cancelled, failed or pending payment (a
		// stale Pending screen must not correct the invoice of an order that was paid meanwhile).
		if ( ! in_array( $order->get_status(), self::STATUSES, true ) ) {
			$this->sync( $order );
			return new HoldReason( HoldReason::NOT_CANCELLED, $order->get_status() );
		}
		$state = $this->outstanding( $order_id );
		if ( null === $state || $state['total'] <= 0 ) {
			$this->sync( $order );
			return null;
		}
		if ( true !== Settings::get( 'issuing_enabled' ) || ! ( new \Factova\Queue\OptionConsentGate() )->allows_sending() ) {
			return new HoldReason( HoldReason::SETUP_INCOMPLETE );
		}
		if ( null !== \Factova\Credentials\KeyProvider::problem() ) {
			return new HoldReason( HoldReason::SECRET_REQUIRED );
		}
		$invoice = $state['invoice'];
		// Always the obligado of the invoice it corrects (DECISIONES «P0-P2»).
		$row    = ( new IssuerRepository( $this->db ) )->find( (int) $invoice['issuer_id'] );
		$issuer = null === $row ? $this->issuers->for_order( $order ) : IssuerProfile::from_row( $row );
		if ( $issuer instanceof HoldReason ) {
			return $issuer;
		}
		if ( null === $issuer ) {
			return new HoldReason( HoldReason::NO_ISSUER );
		}
		$type = ( new RefundRules() )->rectificative_type_for( InvoiceType::from( (string) $invoice['invoice_type'] ) );
		try {
			$draft   = ( new DraftFactory( $this->db ) )->rectification(
				$issuer,
				(int) $invoice['id'],
				$type,
				RectificationType::DIFFERENCES,
				self::breakdown( $state['lines'] ),
				sprintf( 'Rectificación por cancelación del pedido %s (factura %s)', $order->get_order_number(), $invoice['num_serie_factura'] ),
				$this->series->for_type( $type, $issuer, $order ),
				( new \DateTimeImmutable( 'now' ) )->setTimezone( $issuer->tz() ),
				null,
				null,
				array(
					array(
						'type'     => 'cancellation',
						/* translators: %s: order number. */
						'name'     => sprintf( __( 'Cancellation of order %s', 'factova' ), $order->get_order_number() ),
						'quantity' => 1,
						'total'    => -array_sum( array_map( static fn( array $l ): int => $l['base'], $state['lines'] ) ),
						'tax'      => -array_sum( array_map( static fn( array $l ): int => $l['quota'] + $l['re'], $state['lines'] ) ),
					),
				)
			);
			$service = ( $this->service )();
			if ( ! $service instanceof IssuingService ) {
				return new HoldReason( HoldReason::ISSUING, 'issuing service unavailable' );
			}
			$result = $service->issue( $draft );
		} catch ( IssuingException $e ) {
			// EXCEEDS_BALANCE: another corrective invoice of the same invoice won the chain lock
			// (AUDITORIA-FINAL F-5); the order is synced again and nothing is issued twice.
			$fresh = wc_get_order( $order_id );
			if ( IssuingException::EXCEEDS_BALANCE === $e->reason() && $fresh instanceof \WC_Order ) {
				$this->sync( $fresh );
			}
			return new HoldReason( IssuingException::TOO_OLD === $e->reason() ? HoldReason::TOO_OLD : $e->reason(), $e->getMessage() );
		} catch ( RecordRejectedException $e ) {
			return new HoldReason( HoldReason::RECORD_RULES, implode( ', ', array_map( static fn( $v ): string => $v->code, $e->violations() ) ) );
		} catch ( FiscalException $e ) {
			return new HoldReason( HoldReason::RECORD_RULES, $e->reason() );
		}
		$order = wc_get_order( $order_id );
		if ( $order instanceof \WC_Order ) {
			$this->sync( $order );
		}
		return $result->invoice_id;
	}

	/**
	 * Breakdown that cancels what is outstanding (negative amounts, by differences).
	 *
	 * @param list<array{row: array<string, string|null>, base: int, quota: int, re: int}> $lines Outstanding lines.
	 * @return BreakdownLine[]
	 */
	public static function breakdown( array $lines ): array {
		$rate = static fn( ?string $v ): ?Rate => null === $v ? null : Rate::from_decimal( number_format( (float) $v, 2, '.', '' ) );
		$out  = array();
		foreach ( $lines as $line ) {
			$row   = $line['row'];
			$out[] = new BreakdownLine(
				Tax::from( (string) $row['impuesto'] ),
				null === $row['clave_regimen'] ? null : RegimeKey::from( (string) $row['clave_regimen'] ),
				null === $row['calificacion'] ? null : Qualification::from( (string) $row['calificacion'] ),
				null === $row['exencion'] ? null : Exemption::from( (string) $row['exencion'] ),
				$rate( $row['tipo'] ),
				Money::of_cents( -$line['base'] ),
				null === $row['cuota'] ? null : Money::of_cents( -$line['quota'] ),
				$rate( $row['tipo_re'] ),
				null === $row['tipo_re'] ? null : Money::of_cents( -$line['re'] )
			);
		}
		return $out;
	}
}
