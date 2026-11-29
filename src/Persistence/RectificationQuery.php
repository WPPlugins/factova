<?php
/**
 * Corrective invoices of an invoice, and what is left after them.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Persistence;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only. A corrective invoice (R1-R5) points at the invoice it corrects through `refs.rectified`
 * (issuer NIF, number and date, as in the record). The link is resolved inside the same obligado and
 * environment, so it also covers corrective invoices issued from the Facturas forms.
 *
 * The balance follows the AEAT meaning of each mode: a corrective invoice by differences (I) adds its
 * amounts (negative when it reduces); one by substitution (S) replaces the amounts with its own.
 *
 * @since 0.2.0
 */
final class RectificationQuery {

	public const NONE    = 'none';
	public const PARTIAL = 'partial';
	public const TOTAL   = 'total';

	/**
	 * Constructor.
	 *
	 * @param Connection $db Connection.
	 */
	public function __construct( private Connection $db ) {
	}

	/**
	 * Corrective invoices of some originals.
	 *
	 * @param list<array<string, string|null>> $originals Invoice rows (id, issuer_id, environment, num_serie_factura).
	 * @return array<int, list<array<string, mixed>>> Original id => corrective invoices, oldest first.
	 */
	public function of( array $originals ): array {
		$out = array();
		$p   = $this->db->prefix();
		foreach ( $originals as $original ) {
			$id         = (int) $original['id'];
			$num        = (string) $original['num_serie_factura'];
			$out[ $id ] = array();
			if ( str_starts_with( (string) ( $original['invoice_type'] ?? 'F' ), 'R' ) ) {
				continue;
			}
			$rows = $this->db->rows(
				"SELECT i.id, i.num_serie_factura, i.invoice_type, i.rectification_type, i.issue_date, i.importe_total, i.cuota_total, i.refund_id, i.order_id, i.refs, i.created_at_gmt, r.kind AS last_kind, q.status AS aeat_status
				FROM {$p}factova_invoices i
				LEFT JOIN {$p}factova_records r ON r.id = (SELECT MAX(r2.id) FROM {$p}factova_records r2 WHERE r2.invoice_id = i.id)
				LEFT JOIN {$p}factova_queue q ON q.record_id = r.id
				WHERE i.issuer_id = %d AND i.environment = %s AND i.invoice_type LIKE %s AND i.id > %d AND i.refs LIKE %s
				ORDER BY i.id ASC",
				array( (int) $original['issuer_id'], (string) $original['environment'], 'R%', $id, '%' . addcslashes( '"num":' . (string) json_encode( $num, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), '_%\\' ) . '%' ) // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Same encoding as the stored refs.
			);
			foreach ( $rows as $row ) {
				if ( self::rectifies( $row, $num ) ) {
					$out[ $id ][] = self::item( $row );
				}
			}
		}
		return $out;
	}

	/**
	 * The invoice each corrective invoice corrects.
	 *
	 * @param list<array<string, string|null>> $rows Corrective invoice rows (id, issuer_id, environment, refs).
	 * @return array<int, array{id: int, number: string}> Corrective id => original.
	 */
	public function originals( array $rows ): array {
		$out = array();
		$p   = $this->db->prefix();
		foreach ( $rows as $row ) {
			$refs = json_decode( (string) ( $row['refs'] ?? '' ), true );
			$num  = is_array( $refs ) ? (string) ( $refs['rectified'][0]['num'] ?? '' ) : '';
			if ( '' === $num ) {
				continue;
			}
			$id = $this->db->value(
				"SELECT id FROM {$p}factova_invoices WHERE issuer_id = %d AND environment = %s AND num_serie_factura = %s",
				array( (int) $row['issuer_id'], (string) $row['environment'], $num )
			);
			if ( null !== $id ) {
				$out[ (int) $row['id'] ] = array(
					'id'     => (int) $id,
					'number' => $num,
				);
			}
		}
		return $out;
	}

	/**
	 * Balance after the corrective invoices (gross cents) and the resulting state.
	 *
	 * @param int                        $total          Total of the original (cents).
	 * @param list<array<string, mixed>> $rectifications Corrective invoices (see of()).
	 * @return array{balance: int, state: string}
	 */
	public static function balance( int $total, array $rectifications ): array {
		$balance = $total;
		foreach ( $rectifications as $r ) {
			$balance = 'S' === $r['mode'] ? (int) $r['total'] : $balance + (int) $r['total'];
		}
		$state = self::NONE;
		if ( $rectifications ) {
			$state = 0 === $total || ( $total > 0 ? $balance <= 0 : $balance >= 0 ) ? self::TOTAL : self::PARTIAL;
		}
		return array(
			'balance' => $balance,
			'state'   => $state,
		);
	}

	/**
	 * Tax lines left after the corrective invoices (substitution replaces, differences add).
	 *
	 * @param int                        $original_id    Original invoice.
	 * @param list<array<string, mixed>> $rectifications Corrective invoices (see of()).
	 * @return list<array{row: array<string, string|null>, base: int, quota: int, re: int}>
	 */
	public function remaining_lines( int $original_id, array $rectifications ): array {
		$p     = $this->db->prefix();
		$taxes = fn( int $id ): array => $this->db->rows( "SELECT * FROM {$p}factova_invoice_taxes WHERE invoice_id = %d ORDER BY id", array( $id ) );
		$lines = array();
		$add   = static function ( array &$lines, array $row ): void {
			$key = implode( '|', array( $row['impuesto'], $row['clave_regimen'], $row['calificacion'], $row['exencion'], (string) (float) $row['tipo'], (string) (float) $row['tipo_re'] ) );
			if ( ! isset( $lines[ $key ] ) ) {
				$lines[ $key ] = array(
					'row'   => $row,
					'base'  => 0,
					'quota' => 0,
					're'    => 0,
				);
			}
			$lines[ $key ]['base']  += (int) $row['base'];
			$lines[ $key ]['quota'] += (int) $row['cuota'];
			$lines[ $key ]['re']    += (int) $row['cuota_re'];
		};
		foreach ( $taxes( $original_id ) as $row ) {
			$add( $lines, $row );
		}
		foreach ( $rectifications as $r ) {
			if ( 'S' === $r['mode'] ) {
				$lines = array();
			}
			foreach ( $taxes( (int) $r['id'] ) as $row ) {
				$add( $lines, $row );
			}
		}
		return array_values( array_filter( $lines, static fn( array $l ): bool => 0 !== $l['base'] || 0 !== $l['quota'] || 0 !== $l['re'] ) );
	}

	/**
	 * The current invoice of an order (its latest F1, F2 or F3) and its corrective invoices.
	 *
	 * @param int    $order_id    Order.
	 * @param string $environment Environment.
	 * @return array{invoice: array<string, string|null>, rectifications: list<array<string, mixed>>, balance: int, state: string}|null
	 */
	public function order_state( int $order_id, string $environment ): ?array {
		$p       = $this->db->prefix();
		$invoice = $this->db->row(
			"SELECT * FROM {$p}factova_invoices WHERE order_id = %d AND environment = %s AND invoice_type IN ('F1','F2','F3') ORDER BY id DESC LIMIT 1",
			array( $order_id, $environment )
		);
		if ( null === $invoice ) {
			return null;
		}
		$rectifications = $this->of( array( $invoice ) )[ (int) $invoice['id'] ] ?? array();
		return array(
			'invoice'        => $invoice,
			'rectifications' => $rectifications,
		) + self::balance( (int) $invoice['importe_total'], $rectifications );
	}

	/**
	 * Round of the next invoice of an order whose invoices were all fully corrected (2, 3…).
	 *
	 * @param int    $order_id    Order.
	 * @param string $environment Environment.
	 */
	public function next_round( int $order_id, string $environment ): int {
		$p = $this->db->prefix();
		return 1 + (int) $this->db->value( "SELECT COUNT(*) FROM {$p}factova_invoices WHERE order_id = %d AND environment = %s AND order_original_key IS NOT NULL", array( $order_id, $environment ) );
	}

	/**
	 * Whether a row corrects (not substitutes) a number.
	 *
	 * @param array<string, string|null> $row Row.
	 * @param string                     $num Number.
	 */
	private static function rectifies( array $row, string $num ): bool {
		$refs = json_decode( (string) $row['refs'], true );
		foreach ( (array) ( is_array( $refs ) ? ( $refs['rectified'] ?? array() ) : array() ) as $ref ) {
			if ( is_array( $ref ) && (string) ( $ref['num'] ?? '' ) === $num ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Public shape of a corrective invoice.
	 *
	 * @param array<string, string|null> $row Row.
	 * @return array<string, mixed>
	 */
	private static function item( array $row ): array {
		return array(
			'id'          => (int) $row['id'],
			'number'      => (string) $row['num_serie_factura'],
			'type'        => (string) $row['invoice_type'],
			'mode'        => (string) $row['rectification_type'],
			'issue_date'  => (string) $row['issue_date'],
			'total'       => (int) $row['importe_total'],
			'refund_id'   => null === $row['refund_id'] ? null : (int) $row['refund_id'],
			'aeat_status' => $row['aeat_status'],
			'last_kind'   => $row['last_kind'],
		);
	}
}
