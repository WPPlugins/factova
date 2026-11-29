<?php
/**
 * Corrective invoices from WooCommerce refunds.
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
use Factova\Issuing\IssuingException;
use Factova\Issuing\IssuingService;
use Factova\Persistence\Connection;
use Factova\Persistence\InvoiceRepository;
use Factova\Tax\EquivalenceSurcharge;

defined( 'ABSPATH' ) || exit;

/**
 * ARCHITECTURE § 4.4: each WooCommerce refund of an invoiced order is a corrective invoice **by
 * differences**: R1 if the current invoice of the order is F1 or F3, R5 if it is F2. A full refund is
 * also a corrective invoice, never an anulación. The breakdown comes from the refund lines (products,
 * shipping and fees) with the same fiscal mapping as the original invoice. An amount-only refund is
 * split automatically only when the original has a single tax line; otherwise the refund waits for
 * the merchant to confirm the split. Before an invoice exists, a refund generates nothing [ASESOR].
 *
 * @since 0.4.0
 */
final class RefundMapper {

	public const RETRY_HOOK = 'factova_issue_refund';

	/**
	 * Refund meta with the allocation the merchant confirmed: tax line id => gross cents (negative).
	 */
	public const ALLOCATION_META = '_factova_refund_allocation';

	/**
	 * Refund meta: the invoice was already fully corrected when the refund arrived (for example by the
	 * corrective invoice of a cancellation), so the refund needs no corrective invoice of its own.
	 */
	public const COVERED_META = '_factova_refund_covered';

	/**
	 * Constructor.
	 *
	 * @param Connection              $db      Connection.
	 * @param IssuerResolverInterface $issuers Issuer resolver.
	 * @param SeriesResolverInterface $series  Series resolver.
	 * @param callable                $service Lazy IssuingService factory.
	 */
	public function __construct( private Connection $db, private IssuerResolverInterface $issuers, private SeriesResolverInterface $series, private $service ) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		// Before the refund email of WooCommerce (WC_Emails, priority 10), so it carries the PDF of the
		// corrective invoice; `woocommerce_order_refunded` (after) is the safety net, idempotent.
		add_action( 'woocommerce_order_partially_refunded', array( $this, 'on_refunded' ), 5, 2 );
		add_action( 'woocommerce_order_fully_refunded', array( $this, 'on_refunded' ), 5, 2 );
		add_action( 'woocommerce_order_refunded', array( $this, 'on_refunded' ), 20, 2 );
		add_action( self::RETRY_HOOK, array( $this, 'retry' ), 10, 2 );
	}

	/**
	 * Refund created.
	 *
	 * @param int $order_id  Order.
	 * @param int $refund_id Refund.
	 */
	public function on_refunded( $order_id, $refund_id ): void {
		$order  = wc_get_order( (int) $order_id );
		$refund = wc_get_order( (int) $refund_id );
		if ( $order instanceof \WC_Order && $refund instanceof \WC_Order_Refund ) {
			$this->handle( $order, $refund );
		}
	}

	/**
	 * Scheduled retry.
	 *
	 * @param int $order_id  Order.
	 * @param int $refund_id Refund.
	 */
	public function retry( $order_id, $refund_id = 0 ): void {
		$this->on_refunded( $order_id, $refund_id );
	}

	/**
	 * Issues the corrective invoice of a refund.
	 *
	 * @param \WC_Order        $order  Order.
	 * @param \WC_Order_Refund $refund Refund.
	 * @return int|HoldReason|null Invoice id, hold reason, or null when nothing has to be issued.
	 */
	public function handle( \WC_Order $order, \WC_Order_Refund $refund ): int|HoldReason|null {
		try {
			return $this->attempt( $order, $refund );
		} catch ( \Throwable $e ) {
			// AUDITORIA B3: an unexpected error holds the refund with its reason and retries.
			if ( function_exists( 'as_schedule_single_action' ) ) {
				as_schedule_single_action( time() + 300, self::RETRY_HOOK, array( $order->get_id(), $refund->get_id() ), 'factova', true );
			}
			try {
				return $this->hold( $refund, new HoldReason( HoldReason::ISSUING, get_class( $e ) . ': ' . mb_substr( $e->getMessage(), 0, 300 ) ) );
			} catch ( \Throwable $inner ) {
				unset( $inner );
				return new HoldReason( HoldReason::ISSUING );
			}
		}
	}

	/**
	 * The corrective invoice attempt.
	 *
	 * @param \WC_Order        $order  Order.
	 * @param \WC_Order_Refund $refund Refund.
	 * @return int|HoldReason|null
	 */
	private function attempt( \WC_Order $order, \WC_Order_Refund $refund ): int|HoldReason|null {
		$p           = $this->db->prefix();
		$environment = (string) Settings::get( 'environment' );
		if ( null !== $this->db->value( "SELECT id FROM {$p}factova_invoices WHERE refund_id = %d AND environment = %s", array( $refund->get_id(), $environment ) ) ) {
			return null;
		}
		if ( '' !== (string) $refund->get_meta( self::COVERED_META ) ) {
			return null;
		}
		$current = $this->db->row(
			"SELECT * FROM {$p}factova_invoices WHERE order_id = %d AND environment = %s AND invoice_type IN ('F1', 'F2', 'F3') ORDER BY id DESC LIMIT 1",
			array( $order->get_id(), $environment )
		);
		if ( null === $current ) {
			// Refunded before invoicing: nothing to correct. A full refund takes the order off the pending list.
			if ( (float) $order->get_remaining_refund_amount() <= 0 && null !== HoldReason::from_meta( $order->get_meta( HoldReason::META ) ) ) {
				$order->delete_meta_data( HoldReason::META );
				$order->save();
			}
			return null;
		}

		// AUDITORIA L3: same gate as orders.
		if ( true !== Settings::get( 'issuing_enabled' ) || ! ( new \Factova\Queue\OptionConsentGate() )->allows_sending() ) {
			return $this->hold( $refund, new HoldReason( HoldReason::SETUP_INCOMPLETE ) );
		}
		// The corrective invoice is always issued by the obligado of the invoice it corrects, even if
		// that obligado is no longer routed by any resolver (DECISIONES «P0-P2»: it is mandatory).
		$row    = ( new \Factova\Persistence\IssuerRepository( $this->db ) )->find( (int) $current['issuer_id'] );
		$issuer = null === $row ? $this->issuers->for_order( $order ) : \Factova\Issuing\IssuerProfile::from_row( $row );
		if ( $issuer instanceof HoldReason ) {
			return $this->hold( $refund, $issuer );
		}
		if ( null === $issuer ) {
			return $this->hold( $refund, new HoldReason( HoldReason::NO_ISSUER ) );
		}
		$type      = ( new RefundRules() )->rectificative_type_for( InvoiceType::from( (string) $current['invoice_type'] ) );
		$breakdown = $this->breakdown( $refund, ( new InvoiceRepository( $this->db ) )->taxes( (int) $current['id'] ) );
		if ( $breakdown instanceof HoldReason ) {
			return $this->hold( $refund, $breakdown );
		}
		$balance = $this->within_balance( $order, $refund, $current, $breakdown );
		if ( true !== $balance ) {
			return $balance;
		}

		try {
			$draft   = ( new DraftFactory( $this->db ) )->rectification(
				$issuer,
				(int) $current['id'],
				$type,
				RectificationType::DIFFERENCES,
				$breakdown,
				sprintf( 'Rectificación por devolución del pedido %s (factura %s)', $order->get_order_number(), $current['num_serie_factura'] ),
				$this->series->for_type( $type, $issuer, $order ),
				( new \DateTimeImmutable( 'now' ) )->setTimezone( $issuer->tz() ),
				null,
				$refund->get_id(),
				$this->line_items( $refund )
			);
			$service = ( $this->service )();
			if ( ! $service instanceof IssuingService ) {
				return $this->hold( $refund, new HoldReason( HoldReason::ISSUING, 'issuing service unavailable' ) );
			}
			$result = $service->issue( $draft );
		} catch ( IssuingException $e ) {
			if ( IssuingException::EXCEEDS_BALANCE === $e->reason() ) {
				// Another corrective invoice of the same invoice won the chain lock: check again.
				$again = $this->within_balance( $order, $refund, $current, $breakdown );
				return true === $again ? $this->hold( $refund, new HoldReason( HoldReason::REFUND_OVER_BALANCE, $e->getMessage() ) ) : $again;
			}
			if ( IssuingException::RETRY_LATER === $e->reason() && function_exists( 'as_schedule_single_action' ) ) {
				as_schedule_single_action( time() + 60, self::RETRY_HOOK, array( $order->get_id(), $refund->get_id() ), 'factova', true );
			}
			return $this->hold( $refund, new HoldReason( IssuingException::TOO_OLD === $e->reason() ? HoldReason::TOO_OLD : $e->reason(), $e->getMessage() ) );
		} catch ( RecordRejectedException $e ) {
			return $this->hold( $refund, new HoldReason( HoldReason::RECORD_RULES, implode( ', ', array_map( static fn( $v ): string => $v->code, $e->violations() ) ) ) );
		} catch ( FiscalException $e ) {
			return $this->hold( $refund, new HoldReason( HoldReason::RECORD_RULES, $e->reason() ) );
		}
		return $result->invoice_id;
	}

	/**
	 * AUDITORIA-FINAL F-1: a refund is corrected only up to what is left of the invoice, tax line by
	 * tax line (`RectificationQuery::remaining_lines`). Nothing left: no corrective invoice, a note in
	 * the order and the refund marked as covered. More than what is left: held with a reason. The
	 * Issuer checks the total again with the chain locked (F-5).
	 *
	 * @param \WC_Order                  $order     Order.
	 * @param \WC_Order_Refund           $refund    Refund.
	 * @param array<string, string|null> $current   Invoice being corrected.
	 * @param BreakdownLine[]            $breakdown Refund breakdown (negative).
	 * @return true|HoldReason|null True when it fits; null when the invoice is already fully corrected.
	 */
	private function within_balance( \WC_Order $order, \WC_Order_Refund $refund, array $current, array $breakdown ): bool|HoldReason|null {
		$query     = new \Factova\Persistence\RectificationQuery( $this->db );
		$remaining = array();
		foreach ( $query->remaining_lines( (int) $current['id'], $query->of( array( $current ) )[ (int) $current['id'] ] ?? array() ) as $line ) {
			$row               = $line['row'];
			$key               = implode( '|', array( $row['impuesto'], $row['clave_regimen'], $row['calificacion'], $row['exencion'], (string) (float) $row['tipo'], (string) (float) $row['tipo_re'] ) );
			$remaining[ $key ] = ( $remaining[ $key ] ?? 0 ) + $line['base'] + $line['quota'] + $line['re'];
		}
		if ( array_sum( $remaining ) <= 0 ) {
			if ( '' === (string) $refund->get_meta( self::COVERED_META ) ) {
				$order->add_order_note(
					sprintf(
						/* translators: 1: refund id, 2: invoice number. */
						__( 'Factova: refund #%1$d needs no corrective invoice: invoice %2$s is already fully corrected (for example by the corrective invoice of the cancellation).', 'factova' ),
						$refund->get_id(),
						(string) $current['num_serie_factura']
					)
				);
				$refund->update_meta_data( self::COVERED_META, (string) $current['num_serie_factura'] );
				$refund->delete_meta_data( HoldReason::META );
				$refund->save();
			}
			return null;
		}
		foreach ( $breakdown as $line ) {
			$key   = implode( '|', array( $line->tax->value, $line->regime?->value, $line->qualification?->value, $line->exemption?->value, (string) ( null === $line->rate ? 0.0 : $line->rate->hundredths() / 100 ), (string) ( null === $line->re_rate ? 0.0 : $line->re_rate->hundredths() / 100 ) ) );
			$gross = -$line->base->plus( $line->total_quota() )->cents();
			if ( $gross > ( $remaining[ $key ] ?? 0 ) ) {
				return $this->hold( $refund, new HoldReason( HoldReason::REFUND_OVER_BALANCE, sprintf( '%s: refund %d, left %d', $key, $gross, $remaining[ $key ] ?? 0 ) ) );
			}
		}
		return true;
	}

	/**
	 * Breakdown of a refund (negative amounts).
	 *
	 * @param \WC_Order_Refund                 $refund Refund.
	 * @param list<array<string, string|null>> $taxes  Tax lines of the original invoice.
	 * @return BreakdownLine[]|HoldReason
	 */
	public function breakdown( \WC_Order_Refund $refund, array $taxes ): array|HoldReason {
		$by_rate = array();
		$untaxed = array();
		foreach ( $taxes as $row ) {
			if ( null === $row['wc_rate_id'] ) {
				$untaxed[] = $row;
			} else {
				$by_rate[ (int) $row['wc_rate_id'] ] = $row;
			}
		}
		$re_pairs = EquivalenceSurcharge::rate_pairs();
		$groups   = array();
		foreach ( $refund->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product && ! $item instanceof \WC_Order_Item_Shipping && ! $item instanceof \WC_Order_Item_Fee ) {
				continue;
			}
			$iva = null;
			$re  = 0;
			$tax = 0;
			foreach ( (array) ( $item->get_taxes()['total'] ?? array() ) as $rate_id => $amount ) {
				if ( '' === (string) $amount ) {
					continue;
				}
				if ( isset( $re_pairs[ (int) $rate_id ] ) ) {
					$re += DraftBuilder::cents( $amount );
				} else {
					$iva  = (int) $rate_id;
					$tax += DraftBuilder::cents( $amount );
				}
			}
			$key = null === $iva ? 'untaxed' : (string) $iva;
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array(
					'rate'  => $iva,
					'base'  => 0,
					'quota' => 0,
					're'    => 0,
				);
			}
			$groups[ $key ]['base']  += DraftBuilder::cents( $item->get_total() );
			$groups[ $key ]['quota'] += $tax;
			$groups[ $key ]['re']    += $re;
		}
		$groups = array_filter( $groups, static fn( array $g ): bool => 0 !== $g['base'] || 0 !== $g['quota'] );

		if ( ! $groups ) {
			return $this->amount_only( $refund, $taxes );
		}

		$lines = array();
		foreach ( $groups as $group ) {
			$row = null === $group['rate'] ? ( 1 === count( $untaxed ) ? $untaxed[0] : null ) : ( $by_rate[ $group['rate'] ] ?? null );
			if ( null === $row ) {
				return new HoldReason( HoldReason::TAX_MAPPING_MISSING, 'refund line without a matching tax line in the original invoice' );
			}
			$lines[] = self::line( $row, $group['base'], $group['quota'], $group['re'] );
		}
		return $lines;
	}

	/**
	 * Refund without lines: split only with a single tax line in the original.
	 *
	 * @param \WC_Order_Refund                 $refund Refund.
	 * @param list<array<string, string|null>> $taxes  Original tax lines.
	 * @return BreakdownLine[]|HoldReason
	 */
	private function amount_only( \WC_Order_Refund $refund, array $taxes ): array|HoldReason {
		$allocation = $refund->get_meta( self::ALLOCATION_META );
		if ( 1 !== count( $taxes ) && is_array( $allocation ) && $allocation ) {
			return $this->allocated( $refund, $taxes, $allocation );
		}
		if ( 1 !== count( $taxes ) ) {
			return new HoldReason( HoldReason::REFUND_ALLOCATION, sprintf( '%d tax lines', count( $taxes ) ) );
		}
		return array( self::split( $taxes[0], -abs( DraftBuilder::cents( $refund->get_amount() ) ) ) );
	}

	/**
	 * Proposal for an amount-only refund over several tax lines (ARCHITECTURE § 4.4): proportional to
	 * what is **left to correct** of each line (0.2.8, PRUEBAS-PREPORTAL G-3: earlier corrective
	 * invoices count; before, the proportion of the original gave a split that was then refused), or
	 * to the gross of the original when $remaining is not given. The rounding difference goes on the
	 * largest line, so the parts add up exactly to the refund.
	 *
	 * @param \WC_Order_Refund                 $refund    Refund.
	 * @param list<array<string, string|null>> $taxes     Original tax lines (amounts in cents).
	 * @param array<int, int>|null             $remaining Tax line id => gross left to correct (positive).
	 * @return array<int, int> Tax line id => gross cents (negative).
	 */
	public static function propose( \WC_Order_Refund $refund, array $taxes, ?array $remaining = null ): array {
		$amount = -abs( DraftBuilder::cents( $refund->get_amount() ) );
		$gross  = array();
		foreach ( $taxes as $row ) {
			$gross[ (int) $row['id'] ] = null === $remaining ? abs( (int) $row['base'] + (int) $row['cuota'] + (int) $row['cuota_re'] ) : max( 0, (int) ( $remaining[ (int) $row['id'] ] ?? 0 ) );
		}
		$total = array_sum( $gross );
		$out   = array();
		foreach ( $gross as $id => $value ) {
			$out[ $id ] = 0 === $total ? 0 : (int) round( $amount * $value / $total );
		}
		if ( $out ) {
			$largest          = (int) array_search( max( $gross ), $gross, true );
			$out[ $largest ] += $amount - array_sum( $out );
		}
		return $out;
	}

	/**
	 * Breakdown from a confirmed allocation.
	 *
	 * @param \WC_Order_Refund                 $refund     Refund.
	 * @param list<array<string, string|null>> $taxes      Original tax lines.
	 * @param array<mixed>                     $allocation Tax line id => gross cents.
	 * @return BreakdownLine[]|HoldReason
	 */
	private function allocated( \WC_Order_Refund $refund, array $taxes, array $allocation ): array|HoldReason {
		$amount = -abs( DraftBuilder::cents( $refund->get_amount() ) );
		$lines  = array();
		$sum    = 0;
		foreach ( $taxes as $row ) {
			$part = (int) ( $allocation[ (int) $row['id'] ] ?? 0 );
			if ( $part > 0 ) {
				return new HoldReason( HoldReason::REFUND_ALLOCATION, 'positive part in a refund allocation' );
			}
			$sum += $part;
			if ( 0 !== $part ) {
				$lines[] = self::split( $row, $part );
			}
		}
		if ( $sum !== $amount || ! $lines ) {
			return new HoldReason( HoldReason::REFUND_ALLOCATION, 'the allocation does not add up to the refund' );
		}
		return $lines;
	}

	/**
	 * Gross left to correct of each tax line of the current invoice of an order (0.2.8, G-3), keyed by
	 * the id of its tax line: the original minus the corrective invoices, by fiscal line.
	 *
	 * @param Connection $db       Connection.
	 * @param int        $order_id Order.
	 * @return array<int, int> Tax line id => gross cents left (positive).
	 */
	public static function remaining_by_line( Connection $db, int $order_id ): array {
		$query = new \Factova\Persistence\RectificationQuery( $db );
		$state = $query->order_state( $order_id, (string) Settings::get( 'environment' ) );
		if ( null === $state ) {
			return array();
		}
		$key  = static fn( array $row ): string => implode( '|', array( $row['impuesto'], $row['clave_regimen'], $row['calificacion'], $row['exencion'], (string) (float) $row['tipo'], (string) (float) $row['tipo_re'] ) );
		$left = array();
		foreach ( $query->remaining_lines( (int) $state['invoice']['id'], $state['rectifications'] ) as $line ) {
			$left[ $key( $line['row'] ) ] = $line['base'] + $line['quota'] + $line['re'];
		}
		$out = array();
		foreach ( ( new \Factova\Persistence\InvoiceRepository( $db ) )->taxes( (int) $state['invoice']['id'] ) as $row ) {
			$k                       = $key( $row );
			$out[ (int) $row['id'] ] = max( 0, (int) ( $left[ $k ] ?? 0 ) );
			$left[ $k ]              = 0; // A fiscal line counted once (on its first tax row).
		}
		return $out;
	}

	/**
	 * Splits a gross amount into base, quota and surcharge with the rates of an original tax line.
	 *
	 * @param array<string, string|null> $row    Original tax line.
	 * @param int                        $amount Gross cents (negative).
	 */
	private static function split( array $row, int $amount ): BreakdownLine {
		$rate  = null === $row['tipo'] ? 0 : (int) round( (float) $row['tipo'] * 100 );
		$re    = null === $row['tipo_re'] ? 0 : (int) round( (float) $row['tipo_re'] * 100 );
		$base  = (int) round( $amount * 10000 / ( 10000 + $rate + $re ) );
		$quota = null === $row['cuota'] ? 0 : Money::of_cents( $base )->apply_rate( Rate::of_hundredths( $rate ) )->cents();
		$re_q  = 0 === $re ? 0 : Money::of_cents( $base )->apply_rate( Rate::of_hundredths( $re ) )->cents();
		// The rounding difference goes to the base, so the corrective total is exactly the refund.
		$base = $amount - $quota - $re_q;
		return self::line( $row, $base, $quota, $re_q );
	}

	/**
	 * DetalleDesglose with the mapping of an original tax line.
	 *
	 * @param array<string, string|null> $row   Original tax line.
	 * @param int                        $base  Base (cents).
	 * @param int                        $quota Quota (cents).
	 * @param int                        $re    Surcharge quota (cents).
	 */
	private static function line( array $row, int $base, int $quota, int $re ): BreakdownLine {
		$rate = static fn( ?string $v ): ?Rate => null === $v ? null : Rate::from_decimal( number_format( (float) $v, 2, '.', '' ) );
		return new BreakdownLine(
			Tax::from( (string) $row['impuesto'] ),
			null === $row['clave_regimen'] ? null : RegimeKey::from( (string) $row['clave_regimen'] ),
			null === $row['calificacion'] ? null : Qualification::from( (string) $row['calificacion'] ),
			null === $row['exencion'] ? null : Exemption::from( (string) $row['exencion'] ),
			$rate( $row['tipo'] ),
			Money::of_cents( $base ),
			null === $row['cuota'] ? null : Money::of_cents( $quota ),
			$rate( $row['tipo_re'] ),
			null === $row['tipo_re'] ? null : Money::of_cents( $re )
		);
	}

	/**
	 * Lines for the PDF.
	 *
	 * @param \WC_Order_Refund $refund Refund.
	 * @return list<array<string, mixed>>
	 */
	private function line_items( \WC_Order_Refund $refund ): array {
		$out = array();
		foreach ( $refund->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $item ) {
			if ( $item instanceof \WC_Order_Item_Product || $item instanceof \WC_Order_Item_Shipping || $item instanceof \WC_Order_Item_Fee ) {
				$out[] = array(
					'type'     => $item->get_type(),
					'name'     => $item->get_name(),
					'quantity' => $item instanceof \WC_Order_Item_Product ? $item->get_quantity() : 1,
					'total'    => DraftBuilder::cents( $item->get_total() ),
					'tax'      => DraftBuilder::cents( $item->get_total_tax() ),
				);
			}
		}
		if ( ! $out ) {
			$out[] = array(
				'type'     => 'refund',
				'name'     => (string) $refund->get_reason(),
				'quantity' => 1,
				'total'    => -abs( DraftBuilder::cents( $refund->get_amount() ) ),
				'tax'      => 0,
			);
		}
		return $out;
	}

	/**
	 * Records a hold reason on the refund.
	 *
	 * @param \WC_Order_Refund $refund Refund.
	 * @param HoldReason       $reason Reason.
	 */
	private function hold( \WC_Order_Refund $refund, HoldReason $reason ): HoldReason {
		$refund->update_meta_data( HoldReason::META, $reason->to_array() );
		$refund->save();
		/** This action is documented in src/Orders/CancelledInvoices.php */
		do_action( 'factova_rectification_pending', $refund->get_parent_id(), $refund->get_id(), $reason, abs( DraftBuilder::cents( $refund->get_amount() ) ) );
		/** This action is documented in src/Orders/Triggers.php */
		do_action( 'factova_order_held', $refund->get_parent_id(), $reason );
		return $reason;
	}
}
