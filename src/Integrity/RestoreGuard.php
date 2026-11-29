<?php
/**
 * Restored backups: detection and guided recovery.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Integrity;

use Factova\Persistence\ChainRepository;
use Factova\Persistence\Connection;
use Factova\Persistence\Installer;
use Factova\Persistence\SeriesCounter;

defined( 'ABSPATH' ) || exit;

/**
 * ARCHITECTURE § 2.7. The Issuer already refuses to issue when a chain is behind its high-water mark;
 * this class lists those chains for the Tools screen and runs the recovery.
 *
 * Recovery in the Lite (discrepancy § 13.6): the records the AEAT received but the restored database
 * lost cannot be rebuilt locally, so the chain of this installation is closed and a **new installation
 * number and chain** start (like a reinstall, AEAT FAQ § 4). The administrator states the last number
 * issued in each series (from the AEAT e-office or the PDFs sent), so no number is ever reused.
 *
 * @since 0.5.0
 */
final class RestoreGuard {

	/**
	 * Chains closed by a recovery: they stay behind their mark for ever and are no longer reported.
	 */
	public const CLOSED_OPTION = 'factova_closed_chains';

	/**
	 * Closed chains.
	 *
	 * @return list<int>
	 */
	public static function closed(): array {
		return array_map( 'intval', (array) get_option( self::CLOSED_OPTION, array() ) );
	}

	/**
	 * Constructor.
	 *
	 * @param Connection    $db   Connection.
	 * @param HighWaterMark $mark High-water mark.
	 * @param EventLog      $log  Event log.
	 */
	public function __construct( private Connection $db, private HighWaterMark $mark, private EventLog $log ) {
	}

	/**
	 * Chains of the current installation behind their mark (or with an invalid mark).
	 *
	 * @return list<array{chain_id: int, environment: string, db_seq: int, mark_seq: int, valid: bool}>
	 */
	public function behind(): array {
		$out    = array();
		$chains = new ChainRepository( $this->db );
		foreach ( $chains->ids() as $id ) {
			$head = $chains->find( $id );
			if ( null === $head || in_array( $id, self::closed(), true ) ) {
				continue;
			}
			$mark = $this->mark->read( $id );
			if ( null !== $mark && ( ! $mark['valid'] || $mark['seq'] > (int) $head['last_seq'] ) ) {
				$out[] = array(
					'chain_id'    => $id,
					'environment' => (string) $head['environment'],
					'db_seq'      => (int) $head['last_seq'],
					'mark_seq'    => (int) $mark['seq'],
					'valid'       => (bool) $mark['valid'],
				);
			}
		}
		return $out;
	}

	/**
	 * Second signal of a restored backup (0.2.8, punto 16): the AEAT answered «duplicate» (3000) for a
	 * record that is new here. If the hosting restored the files too, the high-water mark went back
	 * with the database and did not see it; the mark is moved past the head, so the Issuer stops this
	 * chain (orders wait in Pending) and Tools offers the recovery.
	 *
	 * @param int $chain_id Chain.
	 */
	public function signal_duplicate( int $chain_id ): void {
		$head = ( new ChainRepository( $this->db ) )->find( $chain_id );
		if ( null === $head || in_array( $chain_id, self::closed(), true ) ) {
			return;
		}
		$this->mark->raise( $chain_id, (int) $head['last_seq'] + 1, hash( 'sha256', 'aeat-duplicate|' . $chain_id . '|' . (string) $head['last_hash'] ) );
		$this->log->append( 'restore_signal_aeat_duplicate', array( 'chain_id' => $chain_id ), 0 );
	}

	/**
	 * Proposed «last number issued» of each series for the recovery: the highest number the AEAT
	 * answered as duplicate (3000) in that series. An extension may add what its reconciliation with the
	 * AEAT found (filter `factova_restore_series_proposal`). The merchant always confirms.
	 *
	 * @return array<int, int> Series id => last number already at the AEAT.
	 */
	public function proposal(): array {
		$p    = $this->db->prefix();
		$rows = $this->db->rows(
			"SELECT DISTINCT i.series_id, i.num_serie_factura FROM {$p}factova_responses s
			INNER JOIN {$p}factova_records r ON r.id = s.record_id
			INNER JOIN {$p}factova_invoices i ON i.id = r.invoice_id
			WHERE s.error_code = %d",
			array( 3000 )
		);
		$out  = array();
		foreach ( $rows as $row ) {
			$number = self::trailing_number( (string) $row['num_serie_factura'] );
			$series = (int) $row['series_id'];
			if ( $number > ( $out[ $series ] ?? 0 ) ) {
				$out[ $series ] = $number;
			}
		}
		/**
		 * Filters the proposal of the last number already issued of each series after a restored
		 * backup (an extension may add what its reconciliation with the AEAT found).
		 *
		 * @since 0.2.8
		 *
		 * @param array<int, int>                  $out    Series id => last number.
		 * @param list<array<string, string|null>> $series Series rows (id, environment, code, year, next_number, format).
		 */
		$filtered = apply_filters( 'factova_restore_series_proposal', $out, $this->series() );
		return is_array( $filtered ) ? array_map( 'intval', $filtered ) : $out;
	}

	/**
	 * Number at the end of an invoice number («TEST-S2026-000021» → 21).
	 *
	 * @param string $num Invoice number.
	 */
	public static function trailing_number( string $num ): int {
		return preg_match( '/(\d+)\D*$/', $num, $m ) ? (int) $m[1] : 0;
	}

	/**
	 * Series of the current year with their next number, for the recovery form.
	 *
	 * @return list<array<string, string|null>>
	 */
	public function series(): array {
		$p = $this->db->prefix();
		return $this->db->rows( "SELECT id, environment, code, year, next_number, format FROM {$p}factova_series ORDER BY environment, code, year" );
	}

	/**
	 * Recovery: new installation and chain, series moved past the numbers already issued.
	 *
	 * @param int             $user_id     User (already re-authenticated by the caller).
	 * @param array<int, int> $last_issued Series id => last number already issued (0: unchanged).
	 * @throws \InvalidArgumentException When nothing is behind.
	 */
	public function recover( int $user_id, array $last_issued ): void {
		$behind = $this->behind();
		if ( ! $behind ) {
			throw new \InvalidArgumentException( 'No chain is behind its high-water mark.' );
		}
		$counter = new SeriesCounter( $this->db );
		$raised  = array();
		foreach ( $last_issued as $series_id => $last ) {
			if ( (int) $last > 0 ) {
				$counter->raise_to( (int) $series_id, (int) $last + 1 );
				$raised[ (int) $series_id ] = (int) $last;
			}
		}
		update_option( self::CLOSED_OPTION, array_values( array_unique( array_merge( self::closed(), array_column( $behind, 'chain_id' ) ) ) ), false );
		$old = Installer::installation_number();
		Installer::mark_uninstalled();
		Installer::ensure_installation_identity();
		$this->log->append(
			'restore_recovery',
			array(
				'chains'                       => $behind,
				'previous_installation_number' => $old,
				'installation_number'          => Installer::installation_number(),
				'series_last_issued'           => $raised,
			),
			$user_id
		);
	}
}
