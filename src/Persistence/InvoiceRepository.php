<?php
/**
 * Frozen invoices (insert-only).
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Persistence;

defined( 'ABSPATH' ) || exit;

/**
 * `factova_invoices` and `factova_invoice_taxes`: insert and read only. There is no update() or
 * delete() and there must never be (ARCHITECTURE § 2.2).
 *
 * @since 0.2.0
 */
final class InvoiceRepository {

	/**
	 * Columns covered by the snapshot hash, in a fixed order.
	 */
	public const SNAPSHOT_COLUMNS = array( 'uuid', 'issuer_id', 'environment', 'series_id', 'num_serie_factura', 'issue_date', 'operation_date', 'invoice_type', 'rectification_type', 'source', 'order_id', 'refund_id', 'order_original_key', 'recipient', 'line_items', 'totals', 'refs', 'currency', 'cuota_total', 'importe_total' );

	/**
	 * Columns covered by the snapshot hash only when they hold a value (0.2.8): the hash of the
	 * invoices issued before they existed does not change.
	 */
	public const SNAPSHOT_OPTIONAL_COLUMNS = array( 'issuer_data', 'recipient_address' );

	/**
	 * Constructor.
	 *
	 * @param Connection $db Connection.
	 */
	public function __construct( private Connection $db ) {
	}

	/**
	 * Inserts a frozen invoice. `snapshot_hash` is computed here from the row.
	 *
	 * @param array<string, string|int|null> $row Columns.
	 * @return array{0: int, 1: string} Id and snapshot hash.
	 */
	public function insert( array $row ): array {
		$row['snapshot_hash'] = self::snapshot_hash( $row );
		$id                   = Rows::insert( $this->db, $this->db->prefix() . 'factova_invoices', $row );
		return array( $id, (string) $row['snapshot_hash'] );
	}

	/**
	 * Inserts one tax breakdown line.
	 *
	 * @param array<string, string|int|null> $row Columns.
	 */
	public function insert_tax( array $row ): int {
		return Rows::insert( $this->db, $this->db->prefix() . 'factova_invoice_taxes', $row );
	}

	/**
	 * Invoice by id.
	 *
	 * @param int $id Id.
	 * @return array<string, string|null>|null
	 */
	public function find( int $id ): ?array {
		$p = $this->db->prefix();
		return $this->db->row( "SELECT * FROM {$p}factova_invoices WHERE id = %d", array( $id ) );
	}

	/**
	 * Original invoice of an order in an environment (idempotency key).
	 *
	 * @param int    $order_id    Order id.
	 * @param string $environment Environment.
	 * @return array<string, string|null>|null
	 */
	public function find_original_for_order( int $order_id, string $environment ): ?array {
		$p = $this->db->prefix();
		return $this->db->row( "SELECT * FROM {$p}factova_invoices WHERE order_original_key = %d AND environment = %s", array( $order_id, $environment ) );
	}

	/**
	 * Tax lines of an invoice.
	 *
	 * @param int $invoice_id Invoice id.
	 * @return list<array<string, string|null>>
	 */
	public function taxes( int $invoice_id ): array {
		$p = $this->db->prefix();
		return $this->db->rows( "SELECT * FROM {$p}factova_invoice_taxes WHERE invoice_id = %d ORDER BY id", array( $invoice_id ) );
	}

	/**
	 * SHA-256 of the canonical JSON of the snapshot columns. Every value is compared as a string
	 * (or null), so the hash is the same whether computed before the insert or from a read row.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	public static function snapshot_hash( array $row ): string {
		$canonical = array();
		foreach ( self::SNAPSHOT_COLUMNS as $column ) {
			$value                = $row[ $column ] ?? null;
			$canonical[ $column ] = null === $value ? null : (string) $value;
		}
		foreach ( self::SNAPSHOT_OPTIONAL_COLUMNS as $column ) {
			if ( isset( $row[ $column ] ) ) {
				$canonical[ $column ] = (string) $row[ $column ];
			}
		}
		return hash( 'sha256', (string) json_encode( $canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure PHP, also used without WordPress.
	}
}
