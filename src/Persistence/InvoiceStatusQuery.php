<?php
/**
 * Invoice status of orders (read-only).
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Persistence;

defined( 'ABSPATH' ) || exit;

/**
 * One query for all the orders of a list page (ARCHITECTURE § 2.4): invoices of the orders and the
 * sending state of their latest record.
 *
 * @since 0.3.0
 */
final class InvoiceStatusQuery {

	/**
	 * Constructor.
	 *
	 * @param Connection $db Connection.
	 */
	public function __construct( private Connection $db ) {
	}

	/**
	 * Invoices by order.
	 *
	 * @param int[] $order_ids Orders.
	 * @return array<int, list<array{invoice_id: int, number: string, type: string, record_kind: string|null, status: string|null}>>
	 */
	public function for_orders( array $order_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $order_ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		$p    = $this->db->prefix();
		$in   = implode( ',', $ids );
		$rows = $this->db->rows(
			"SELECT i.id AS invoice_id, i.order_id, i.num_serie_factura, i.invoice_type, r.kind, q.status
			FROM {$p}factova_invoices i
			LEFT JOIN {$p}factova_records r ON r.id = (SELECT MAX(r2.id) FROM {$p}factova_records r2 WHERE r2.invoice_id = i.id)
			LEFT JOIN {$p}factova_queue q ON q.record_id = r.id
			WHERE i.order_id IN ({$in})
			ORDER BY i.id ASC"
		);
		$out  = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['order_id'] ][] = array(
				'invoice_id'  => (int) $row['invoice_id'],
				'number'      => (string) $row['num_serie_factura'],
				'type'        => (string) $row['invoice_type'],
				'record_kind' => $row['kind'],
				'status'      => $row['status'],
			);
		}
		return $out;
	}
}
