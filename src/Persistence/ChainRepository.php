<?php
/**
 * Chain heads (mutable, only under lock).
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Persistence;

defined( 'ABSPATH' ) || exit;

/**
 * `factova_chains`: one head per issuer, environment and installation number. Verified against
 * `factova_records` before every record (ARCHITECTURE § 2.5, step 5).
 *
 * @since 0.2.0
 */
final class ChainRepository {

	/**
	 * Constructor.
	 *
	 * @param Connection $db Connection.
	 */
	public function __construct( private Connection $db ) {
	}

	/**
	 * Ensures the head exists (seq 0) and returns its id.
	 *
	 * @param int    $issuer_id           Issuer.
	 * @param string $environment         Environment.
	 * @param string $installation_number Installation number.
	 */
	public function ensure( int $issuer_id, string $environment, string $installation_number ): int {
		$p = $this->db->prefix();
		Rows::insert(
			$this->db,
			$p . 'factova_chains',
			array(
				'issuer_id'           => $issuer_id,
				'environment'         => $environment,
				'installation_number' => $installation_number,
				'created_at_gmt'      => gmdate( 'Y-m-d H:i:s' ),
			),
			true
		);
		return (int) $this->db->value(
			"SELECT id FROM {$p}factova_chains WHERE issuer_id = %d AND environment = %s AND installation_number = %s",
			array( $issuer_id, $environment, $installation_number )
		);
	}

	/**
	 * Head without locking.
	 *
	 * @param int $id Chain id.
	 * @return array<string, string|null>|null
	 */
	public function find( int $id ): ?array {
		$p = $this->db->prefix();
		return $this->db->row( "SELECT * FROM {$p}factova_chains WHERE id = %d", array( $id ) );
	}

	/**
	 * All chain ids.
	 *
	 * @return int[]
	 */
	public function ids(): array {
		$p = $this->db->prefix();
		return array_map( static fn( array $r ): int => (int) $r['id'], $this->db->rows( "SELECT id FROM {$p}factova_chains ORDER BY id" ) );
	}

	/**
	 * Locks the head (inside a transaction). Always lock the chain first and the series second.
	 *
	 * @param int $id Chain id.
	 * @return array<string, string|null>
	 * @throws DbException When it does not exist.
	 */
	public function lock( int $id ): array {
		$p   = $this->db->prefix();
		$row = $this->db->row( "SELECT * FROM {$p}factova_chains WHERE id = %d FOR UPDATE", array( $id ) );
		if ( null === $row ) {
			throw new DbException( 'Chain not found.', 0 );
		}
		return $row;
	}

	/**
	 * Moves the head to the record just inserted (inside the issuing transaction).
	 *
	 * @param int    $id              Chain id.
	 * @param int    $seq             New last seq.
	 * @param int    $record_id       Record id.
	 * @param string $hash            Record hash.
	 * @param string $generated_at    FechaHoraHusoGenRegistro.
	 * @param string $last_id_factura JSON of the record's IDFactura.
	 * @throws DbException When the head was not at seq - 1.
	 */
	public function advance( int $id, int $seq, int $record_id, string $hash, string $generated_at, string $last_id_factura ): void {
		$p        = $this->db->prefix();
		$affected = $this->db->execute(
			"UPDATE {$p}factova_chains SET last_seq = %d, last_record_id = %d, last_hash = %s, last_generated_at = %s, last_id_factura = %s WHERE id = %d AND last_seq = %d",
			array( $seq, $record_id, $hash, $generated_at, $last_id_factura, $id, $seq - 1 )
		);
		if ( 1 !== $affected ) {
			throw new DbException( 'The chain head moved while it was locked.', 0 );
		}
	}
}
