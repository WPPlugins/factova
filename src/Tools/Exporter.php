<?php
/**
 * Exports of Tools: XML of the records, CSV of invoices and tax lines, ZIP of PDFs.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Tools;

use Factova\Integrity\EventLog;
use Factova\Pdf\Storage;
use Factova\Persistence\Connection;

defined( 'ABSPATH' ) || exit;

/**
 * ARCHITECTURE § 7.1: streamed in batches of 500 with `fflush`, without intermediate files with
 * customer data (the ZIP is the exception: `ZipArchive` needs a file, created in the private folder
 * and deleted after the download or, at the latest, after one hour). Every export is logged in
 * `factova_events`.
 *
 * @since 0.5.0
 */
final class Exporter {

	public const CLEANUP_HOOK = 'factova_delete_export';

	/**
	 * Constructor.
	 *
	 * @param Connection $db      Connection.
	 * @param Storage    $storage PDF storage.
	 * @param EventLog   $log     Event log.
	 * @param string     $dir     Private folder.
	 */
	public function __construct( private Connection $db, private Storage $storage, private EventLog $log, private string $dir ) {
	}

	/**
	 * CSV: one row per tax line of each invoice (the invoice columns repeated).
	 *
	 * @param resource $out         Stream.
	 * @param string   $environment Environment.
	 * @param string   $from        Y-m-d.
	 * @param string   $to          Y-m-d.
	 * @param int      $user_id     User.
	 * @return int Invoices exported.
	 */
	public function invoices_csv( $out, string $environment, string $from, string $to, int $user_id ): int {
		$query = new InvoiceQuery( $this->db );
		$p     = $this->db->prefix();
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Streamed download.
		fputcsv( $out, array( 'invoice_id', 'number', 'issue_date', 'type', 'rectification_type', 'order_id', 'refund_id', 'recipient', 'recipient_id', 'tax', 'regime', 'qualification', 'exemption', 'rate', 'base', 'quota', 're_rate', 're_quota', 'invoice_tax_total', 'invoice_total', 'aeat_status' ), ';', '"', '' );
		$count = 0;
		$after = 0;
		do {
			$rows = \Factova\Persistence\CurrentRecipient::apply( $this->db, $query->batch( $environment, $from, $to, $after ) ); // AUDITORIA-0.2.8 M-1.
			foreach ( $rows as $row ) {
				$after   = (int) $row['id'];
				$summary = InvoiceQuery::summary( $row );
				$status  = $this->db->value(
					"SELECT q.status FROM {$p}factova_queue q WHERE q.record_id = (SELECT MAX(id) FROM {$p}factova_records WHERE invoice_id = %d)",
					array( $after )
				);
				foreach ( $this->db->rows( "SELECT * FROM {$p}factova_invoice_taxes WHERE invoice_id = %d ORDER BY id", array( $after ) ) as $tax ) {
					fputcsv(
						$out,
						array(
							$summary['id'],
							self::cell( $summary['number'] ),
							$summary['issue_date'],
							$summary['type'],
							(string) $summary['rectification_type'],
							(string) $summary['order_id'],
							(string) $summary['refund_id'],
							self::cell( $summary['recipient'] ),
							self::cell( $summary['recipient_id'] ),
							$tax['impuesto'],
							(string) $tax['clave_regimen'],
							(string) $tax['calificacion'],
							(string) $tax['exencion'],
							(string) $tax['tipo'],
							self::money( (int) $tax['base'] ),
							null === $tax['cuota'] ? '' : self::money( (int) $tax['cuota'] ),
							(string) $tax['tipo_re'],
							null === $tax['cuota_re'] ? '' : self::money( (int) $tax['cuota_re'] ),
							self::money( $summary['tax_total'] ),
							self::money( $summary['total'] ),
							(string) $status,
						),
						';',
						'"',
						''
					);
				}
				++$count;
			}
			fflush( $out );
			$batch = count( $rows );
		} while ( 500 === $batch );
		$this->logged( 'csv', $environment, $from, $to, $count, $user_id );
		return $count;
	}

	/**
	 * XML with every stored record (exactly as generated) of the invoices of the range.
	 *
	 * @param resource $out         Stream.
	 * @param string   $environment Environment.
	 * @param string   $from        Y-m-d.
	 * @param string   $to          Y-m-d.
	 * @param int      $user_id     User.
	 * @return int Records exported.
	 */
	public function records_xml( $out, string $environment, string $from, string $to, int $user_id ): int {
		$query = new InvoiceQuery( $this->db );
		$p     = $this->db->prefix();
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Streamed download.
		fwrite( $out, '<?xml version="1.0" encoding="UTF-8"?>' . "\n" );
		fwrite( $out, sprintf( '<FactovaExport version="%s" environment="%s" from="%s" to="%s" generated="%s">' . "\n", esc_attr( FACTOVA_VERSION ), esc_attr( $environment ), esc_attr( $from ), esc_attr( $to ), esc_attr( gmdate( 'c' ) ) ) );
		$count = 0;
		$after = 0;
		do {
			$rows = $query->batch( $environment, $from, $to, $after );
			foreach ( $rows as $row ) {
				$after = (int) $row['id'];
				foreach ( $this->db->rows( "SELECT id, chain_id, seq, kind, hash, prev_hash, record_xml FROM {$p}factova_records WHERE invoice_id = %d ORDER BY id", array( $after ) ) as $record ) {
					$xml = (string) preg_replace( '/^<\?xml[^>]*\?>\s*/', '', (string) $record['record_xml'] );
					fwrite( $out, sprintf( '<Record chain="%d" seq="%d" kind="%s" hash="%s" prev_hash="%s">', (int) $record['chain_id'], (int) $record['seq'], esc_attr( (string) $record['kind'] ), esc_attr( (string) $record['hash'] ), esc_attr( (string) $record['prev_hash'] ) ) . $xml . "</Record>\n" );
					++$count;
				}
			}
			fflush( $out );
			$batch = count( $rows );
		} while ( 500 === $batch );
		fwrite( $out, "</FactovaExport>\n" );
		// phpcs:enable
		$this->logged( 'xml', $environment, $from, $to, $count, $user_id );
		return $count;
	}

	/**
	 * ZIP with the stored PDFs of the range. The caller sends it and deletes it; a single action
	 * deletes it after one hour anyway.
	 *
	 * @param string $environment Environment.
	 * @param string $from        Y-m-d.
	 * @param string $to          Y-m-d.
	 * @param int    $user_id     User.
	 * @return string Path of the ZIP.
	 * @throws \RuntimeException When ZipArchive is missing or the file cannot be created.
	 */
	public function pdf_zip( string $environment, string $from, string $to, int $user_id ): string {
		if ( ! class_exists( \ZipArchive::class ) ) {
			throw new \RuntimeException( 'ZipArchive is not available.' );
		}
		$folder = trailingslashit( $this->dir ) . 'exports';
		if ( ! is_dir( $folder ) && ! wp_mkdir_p( $folder ) ) {
			throw new \RuntimeException( 'Cannot create the export folder.' );
		}
		$path = $folder . '/facturas-' . $from . '-' . $to . '-' . bin2hex( random_bytes( 8 ) ) . '.zip';
		$zip  = new \ZipArchive();
		if ( true !== $zip->open( $path, \ZipArchive::CREATE | \ZipArchive::EXCL ) ) {
			throw new \RuntimeException( 'Cannot create the ZIP file.' );
		}
		$query = new InvoiceQuery( $this->db );
		$count = 0;
		$after = 0;
		do {
			$rows = $query->batch( $environment, $from, $to, $after );
			foreach ( $rows as $row ) {
				$after = (int) $row['id'];
				$file  = $this->storage->get( $after );
				$zip->addFile( $file, sanitize_file_name( (string) $row['num_serie_factura'] ) . '.pdf' );
				++$count;
			}
			$batch = count( $rows );
		} while ( 500 === $batch );
		if ( 0 === $count ) {
			$zip->addFromString( 'LEEME.txt', __( 'No invoices in this range.', 'factova' ) );
		}
		$zip->close();
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + HOUR_IN_SECONDS, self::CLEANUP_HOOK, array( basename( $path ) ), 'factova' );
		}
		$this->logged( 'pdf_zip', $environment, $from, $to, $count, $user_id );
		return $path;
	}

	/**
	 * Deletes an export ZIP (scheduled cleanup). Only files of the exports folder.
	 *
	 * @param mixed $name File name.
	 */
	public function delete_export( $name ): void {
		$name = basename( (string) $name );
		$path = trailingslashit( $this->dir ) . 'exports/' . $name;
		if ( str_ends_with( $name, '.zip' ) && is_file( $path ) ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * Logs an export.
	 *
	 * @param string $kind        Kind.
	 * @param string $environment Environment.
	 * @param string $from        From.
	 * @param string $to          To.
	 * @param int    $count       Items.
	 * @param int    $user_id     User.
	 */
	private function logged( string $kind, string $environment, string $from, string $to, int $count, int $user_id ): void {
		$this->log->append(
			'export',
			array(
				'kind'        => $kind,
				'environment' => $environment,
				'from'        => $from,
				'to'          => $to,
				'items'       => $count,
			),
			$user_id
		);
	}

	/**
	 * Euros with a dot and two decimals.
	 *
	 * @param int $cents Cents.
	 */
	private static function money( int $cents ): string {
		return number_format( $cents / 100, 2, '.', '' );
	}

	/**
	 * Neutralises spreadsheet formulas (CSV injection).
	 *
	 * @param string $value Value.
	 */
	private static function cell( string $value ): string {
		return '' !== $value && in_array( $value[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ? "'" . $value : $value;
	}
}
