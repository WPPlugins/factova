<?php
/**
 * Series counters (mutable, only under lock).
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Persistence;

defined( 'ABSPATH' ) || exit;

/**
 * `factova_series`. The row of each year is created with INSERT IGNORE before the transaction, so
 * the lock is always on an existing row (no InnoDB gap locks); the counter only moves inside the
 * issuing transaction, after `SELECT … FOR UPDATE` (ARCHITECTURE § 2.5).
 *
 * @since 0.2.0
 */
final class SeriesCounter {

	/**
	 * Constructor.
	 *
	 * @param Connection $db Connection.
	 */
	public function __construct( private Connection $db ) {
	}

	/**
	 * Ensures the row of a series and year exists and returns its id. The format is frozen by the
	 * first insert of the year: later calls with another format do not change it.
	 *
	 * @param int    $issuer_id   Issuer.
	 * @param string $environment Environment.
	 * @param string $code        Series code.
	 * @param string $kind        Kind.
	 * @param int    $year        Year.
	 * @param string $format      Format.
	 */
	public function ensure( int $issuer_id, string $environment, string $code, string $kind, int $year, string $format ): int {
		$p = $this->db->prefix();
		Rows::insert(
			$this->db,
			$p . 'factova_series',
			array(
				'issuer_id'   => $issuer_id,
				'environment' => $environment,
				'code'        => $code,
				'kind'        => $kind,
				'year'        => $year,
				'format'      => $format,
			),
			true
		);
		return (int) $this->db->value(
			"SELECT id FROM {$p}factova_series WHERE issuer_id = %d AND environment = %s AND code = %s AND year = %d",
			array( $issuer_id, $environment, $code, $year )
		);
	}

	/**
	 * Locks a series row (inside a transaction).
	 *
	 * @param int $id Series id.
	 * @return array<string, string|null>
	 * @throws DbException When it does not exist.
	 */
	public function lock( int $id ): array {
		$p   = $this->db->prefix();
		$row = $this->db->row( "SELECT * FROM {$p}factova_series WHERE id = %d FOR UPDATE", array( $id ) );
		if ( null === $row ) {
			throw new DbException( 'Series not found.', 0 );
		}
		return $row;
	}

	/**
	 * Consumes the current number (inside the issuing transaction, after lock()).
	 *
	 * @param int $id Series id.
	 */
	public function advance( int $id ): void {
		$p = $this->db->prefix();
		$this->db->execute( "UPDATE {$p}factova_series SET next_number = next_number + 1, issued_count = issued_count + 1 WHERE id = %d", array( $id ) );
	}

	/**
	 * Moves the next number forward (never back): recovery after a restored backup, when the
	 * administrator states the last number already issued in a series (ARCHITECTURE § 2.7).
	 *
	 * @param int $id   Series.
	 * @param int $next Next number to use.
	 */
	public function raise_to( int $id, int $next ): void {
		$p = $this->db->prefix();
		$this->db->execute( "UPDATE {$p}factova_series SET next_number = GREATEST(next_number, %d) WHERE id = %d", array( $next, $id ) );
	}
}
