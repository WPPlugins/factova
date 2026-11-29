<?php
/**
 * Differences between an order and its frozen invoice.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Orders;

use Factova\Checkout\TaxIdReader;
use Factova\Core\Settings;
use Factova\Fiscal\TaxId\Validator;
use Factova\Persistence\Connection;

defined( 'ABSPATH' ) || exit;

/**
 * ARCHITECTURE § 4.1: once issued, the invoice does not follow the order. If the order is edited
 * afterwards (total or customer tax id), the Factova box of the order screen says so and suggests a
 * corrective invoice (OrderScreens::box()). Refunds are not differences: they have their own corrective
 * invoices. 0.2.10 (guideline 11): no admin notice any more; the box already says it, in its place.
 *
 * @since 0.4.0
 */
final class InvoiceDifferences {

	/**
	 * Constructor.
	 *
	 * @param Connection $db Connection.
	 */
	public function __construct( private Connection $db ) {
	}

	/**
	 * Differences of an order with its original invoice.
	 *
	 * @param \WC_Order $order Order.
	 * @return array{number: string, differences: string[]}|null Null when there is no invoice or no difference.
	 */
	public function for_order( \WC_Order $order ): ?array {
		$p       = $this->db->prefix();
		$invoice = $this->db->row(
			"SELECT * FROM {$p}factova_invoices WHERE order_original_key = %d AND environment = %s",
			array( $order->get_id(), (string) Settings::get( 'environment' ) )
		);
		if ( null === $invoice ) {
			return null;
		}
		$diff  = array();
		$total = DraftBuilder::cents( $order->get_total() );
		if ( $total !== (int) $invoice['importe_total'] ) {
			/* translators: 1: order total, 2: invoice total. */
			$diff[] = sprintf( __( 'total %1$s in the order, %2$s in the invoice', 'factova' ), wc_format_decimal( $total / 100, 2 ), wc_format_decimal( (int) $invoice['importe_total'] / 100, 2 ) );
		}
		$tax_id = Validator::normalize( ( new TaxIdReader() )->read( $order )['tax_id'] );
		// AUDITORIA-0.2.8 M-1: the recipient in force (a subsanación may have corrected it).
		$invoiced = \Factova\Persistence\CurrentRecipient::first_id( \Factova\Persistence\CurrentRecipient::apply( $this->db, array( $invoice ) )[0]['recipient'] ?? null );
		if ( $tax_id !== $invoiced ) {
			$diff[] = __( 'customer tax ID', 'factova' );
		}
		// 0.2.8 (PRUEBAS-PREPORTAL B-3): company name and address of a complete invoice.
		$current = \Factova\Persistence\CurrentRecipient::apply( $this->db, array( $invoice ) )[0]['recipient'] ?? null;
		$parties = json_decode( (string) $current, true );
		if ( is_array( $parties ) && isset( $parties[0]['name'] ) ) {
			$name = trim( (string) $order->get_billing_company() );
			if ( '' === $name ) {
				$name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
			}
			$norm = static fn( string $v ): string => mb_strtoupper( trim( (string) preg_replace( '/\s+/u', ' ', $v ) ) );
			if ( '' !== $name && $norm( $name ) !== $norm( (string) $parties[0]['name'] ) ) {
				$diff[] = __( 'customer name or company name', 'factova' );
			}
			$frozen = \Factova\Persistence\CurrentRecipient::address( $this->db, $invoice );
			$now    = DraftBuilder::billing_address( $order );
			if ( $frozen ) {
				$fields = array( 'line1', 'line2', 'postcode', 'city' );
				foreach ( $fields as $field ) {
					if ( $norm( (string) ( $frozen[ $field ] ?? '' ) ) !== $norm( (string) ( $now[ $field ] ?? '' ) ) ) {
						$diff[] = __( 'customer address', 'factova' );
						break;
					}
				}
			}
		}
		return $diff ? array(
			'number'      => (string) $invoice['num_serie_factura'],
			'differences' => $diff,
		) : null;
	}

	/**
	 * Text of the warning.
	 *
	 * @param array{number: string, differences: string[]} $diff Differences.
	 */
	public static function message( array $diff ): string {
		/* translators: 1: invoice number, 2: list of differences. */
		return sprintf( __( 'The order differs from invoice %1$s (%2$s). The invoice does not change: issue a corrective invoice if needed.', 'factova' ), $diff['number'], implode( '; ', $diff['differences'] ) );
	}
}
