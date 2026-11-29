<?php
/**
 * Billing records (insert-only).
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Persistence;

defined( 'ABSPATH' ) || exit;

/**
 * `factova_records`: insert and read only.
 *
 * @since 0.2.0
 */
final class RecordRepository {

	/**
	 * Constructor.
	 *
	 * @param Connection $db Connection.
	 */
	public function __construct( private Connection $db ) {
	}

	/**
	 * Inserts a record.
	 *
	 * @param array<string, string|int|null> $row Columns.
	 */
	public function insert( array $row ): int {
		return Rows::insert( $this->db, $this->db->prefix() . 'factova_records', $row );
	}

	/**
	 * Record by id.
	 *
	 * @param int $id Id.
	 * @return array<string, string|null>|null
	 */
	public function find( int $id ): ?array {
		$p = $this->db->prefix();
		return $this->db->row( "SELECT * FROM {$p}factova_records WHERE id = %d", array( $id ) );
	}

	/**
	 * Last record of a chain (highest seq).
	 *
	 * @param int $chain_id Chain id.
	 * @return array<string, string|null>|null
	 */
	public function last_in_chain( int $chain_id ): ?array {
		$p = $this->db->prefix();
		return $this->db->row( "SELECT * FROM {$p}factova_records WHERE chain_id = %d ORDER BY seq DESC LIMIT 1", array( $chain_id ) );
	}

	/**
	 * Record of a chain by seq.
	 *
	 * @param int $chain_id Chain id.
	 * @param int $seq      Sequence.
	 * @return array<string, string|null>|null
	 */
	public function by_seq( int $chain_id, int $seq ): ?array {
		$p = $this->db->prefix();
		return $this->db->row( "SELECT * FROM {$p}factova_records WHERE chain_id = %d AND seq = %d", array( $chain_id, $seq ) );
	}

	/**
	 * Batch of records of a chain after a seq, in order.
	 *
	 * @param int $chain_id  Chain id.
	 * @param int $after_seq Exclusive lower bound.
	 * @param int $limit     Batch size.
	 * @return list<array<string, string|null>>
	 */
	public function batch( int $chain_id, int $after_seq, int $limit ): array {
		$p = $this->db->prefix();
		return $this->db->rows( "SELECT * FROM {$p}factova_records WHERE chain_id = %d AND seq > %d ORDER BY seq ASC LIMIT %d", array( $chain_id, $after_seq, $limit ) );
	}

	/**
	 * Records of an invoice, oldest first.
	 *
	 * @param int $invoice_id Invoice id.
	 * @return list<array<string, string|null>>
	 */
	public function for_invoice( int $invoice_id ): array {
		$p = $this->db->prefix();
		return $this->db->rows( "SELECT * FROM {$p}factova_records WHERE invoice_id = %d ORDER BY id ASC", array( $invoice_id ) );
	}
}
