<?php
/**
 * Read-only queries for the admin, the exports and WP-CLI.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Tools;

use Factova\Persistence\Connection;
use Factova\Persistence\QueueRepository;
use Factova\Persistence\RectificationQuery;

defined( 'ABSPATH' ) || exit;

/**
 * Only SELECT. Every list joins the **latest** record of each invoice with its queue row, so the
 * AEAT status shown is the one of the last alta, subsanación or anulación.
 *
 * @since 0.5.0
 */
final class InvoiceQuery {

	public const PER_PAGE = 20;

	/**
	 * Constructor.
	 *
	 * @param Connection $db Connection.
	 */
	public function __construct( private Connection $db ) {
	}

	/**
	 * Paged list with filters.
	 *
	 * @param array<string, mixed> $filters type, series (code prefix), status, from, to (Y-m-d, creation), environment, search, page, per_page.
	 * @return array{items: list<array<string, mixed>>, total: int, pages: int}
	 */
	public function list( array $filters ): array {
		$p      = $this->db->prefix();
		$where  = array( 'i.environment = %s' );
		$params = array( (string) ( $filters['environment'] ?? 'test' ) );
		if ( ! empty( $filters['type'] ) && preg_match( '/^(F[1-3]|R[1-5])$/', (string) $filters['type'] ) ) {
			$where[]  = 'i.invoice_type = %s';
			$params[] = (string) $filters['type'];
		}
		$kind = (string) ( $filters['kind'] ?? '' );
		if ( 'rectifications' === $kind ) {
			$where[] = "i.invoice_type LIKE 'R%%'";
		} elseif ( 'originals' === $kind ) {
			$where[] = "i.invoice_type LIKE 'F%%'";
		}
		if ( ! empty( $filters['search'] ) ) {
			$where[]  = '(i.num_serie_factura LIKE %s OR i.order_id = %d)';
			$params[] = '%' . addcslashes( (string) $filters['search'], '_%\\' ) . '%';
			$params[] = (int) $filters['search'];
		}
		if ( ! empty( $filters['from'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $filters['from'] ) ) {
			$where[]  = 'i.created_at_gmt >= %s';
			$params[] = $filters['from'] . ' 00:00:00';
		}
		if ( ! empty( $filters['to'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $filters['to'] ) ) {
			$where[]  = 'i.created_at_gmt <= %s';
			$params[] = $filters['to'] . ' 23:59:59';
		}
		$status = (string) ( $filters['status'] ?? '' );
		if ( in_array( $status, array( QueueRepository::PENDING, QueueRepository::ACCEPTED, QueueRepository::ACCEPTED_WITH_ERRORS, QueueRepository::REJECTED ), true ) ) {
			$where[]  = 'q.status = %s';
			$params[] = $status;
		}
		// 0.2.8: «Accepted with errors» still open (not reviewed) and by code of the AEAT (Overview links).
		if ( ! empty( $filters['open'] ) ) {
			$where[] = 'q.needs_action = 1';
		}
		if ( isset( $filters['aeat_code'] ) && '' !== (string) $filters['aeat_code'] && ctype_digit( (string) $filters['aeat_code'] ) ) {
			$where[]  = "(SELECT s.error_code FROM {$this->db->prefix()}factova_responses s WHERE s.record_id = r.id ORDER BY s.id DESC LIMIT 1) = %d";
			$params[] = (int) $filters['aeat_code'];
		}
		$per_page = max( 1, min( 100, (int) ( $filters['per_page'] ?? self::PER_PAGE ) ) );
		$page     = max( 1, (int) ( $filters['page'] ?? 1 ) );
		$sql_from = "FROM {$p}factova_invoices i
			LEFT JOIN {$p}factova_records r ON r.id = (SELECT MAX(r2.id) FROM {$p}factova_records r2 WHERE r2.invoice_id = i.id)
			LEFT JOIN {$p}factova_queue q ON q.record_id = r.id
			WHERE " . implode( ' AND ', $where );
		$total    = (int) $this->db->value( "SELECT COUNT(*) {$sql_from}", $params );
		$rows     = $this->db->rows(
			"SELECT i.id, i.uuid, i.issuer_id, i.environment, i.refs, i.num_serie_factura, i.issue_date, i.invoice_type, i.rectification_type, i.source, i.order_id, i.refund_id, i.recipient, i.cuota_total, i.importe_total, i.created_at_gmt,
				r.kind AS last_kind, q.status AS aeat_status, q.needs_action {$sql_from} ORDER BY i.id DESC LIMIT %d OFFSET %d",
			array_merge( $params, array( $per_page, ( $page - 1 ) * $per_page ) )
		);
		// AUDITORIA-0.2.8 M-1: the recipient in force (corrected by a subsanación after a 1239).
		$rows = \Factova\Persistence\CurrentRecipient::apply( $this->db, $rows );
		return array(
			'items' => $this->with_rectifications( $rows ),
			'total' => $total,
			'pages' => (int) ceil( $total / $per_page ),
		);
	}

	/**
	 * Detail: frozen data, tax lines, records with their fingerprint, queue and AEAT answers.
	 *
	 * @param int $id Invoice.
	 * @return array<string, mixed>|null
	 */
	public function detail( int $id ): ?array {
		$p   = $this->db->prefix();
		$row = $this->db->row( "SELECT * FROM {$p}factova_invoices WHERE id = %d", array( $id ) );
		if ( null === $row ) {
			return null;
		}
		$records              = $this->db->rows(
			"SELECT r.id, r.chain_id, r.seq, r.kind, r.subsanacion, r.rechazo_previo, r.sin_registro_previo, r.generated_at, r.hash, r.prev_hash, r.record_xml, q.status, q.attempts, q.needs_action, q.incident
			FROM {$p}factova_records r LEFT JOIN {$p}factova_queue q ON q.record_id = r.id WHERE r.invoice_id = %d ORDER BY r.id",
			array( $id )
		);
		$responses            = $this->db->rows(
			"SELECT s.record_id, s.estado_registro, s.error_code, s.error_text, s.received_at_gmt, sub.csv
			FROM {$p}factova_responses s LEFT JOIN {$p}factova_submissions sub ON sub.id = s.submission_id
			WHERE s.record_id IN (SELECT id FROM {$p}factova_records WHERE invoice_id = %d) ORDER BY s.id",
			array( $id )
		);
		$summary              = self::summary( $row );
		$summary['taxes']     = $this->db->rows( "SELECT id, impuesto, clave_regimen, calificacion, exencion, tipo, base, cuota, tipo_re, cuota_re FROM {$p}factova_invoice_taxes WHERE invoice_id = %d ORDER BY id", array( $id ) );
		$summary['lines']     = json_decode( (string) $row['line_items'], true );
		$summary['refs']      = json_decode( (string) ( $row['refs'] ?? 'null' ), true );
		$summary              = $this->with_rectifications( array( $row ) )[0] + $summary;
		$summary['records']   = $records;
		$summary['responses'] = $responses;
		return self::with_state( $summary, $records, $responses );
	}

	/**
	 * AEAT state of the detail (0.2.8, PRUEBAS-PREPORTAL): the status of the last record (the list
	 * already had it), whether it is cancelled, the last error of the AEAT, the recipient as the last
	 * alta says it (a subsanación may have corrected it) and whether the recipient's NIF can still be
	 * corrected (the alta was rejected and the AEAT has no accepted alta of the invoice).
	 *
	 * @param array<string, mixed>             $summary   Detail.
	 * @param list<array<string, string|null>> $records   Records with their queue status.
	 * @param list<array<string, string|null>> $responses Answers of the AEAT.
	 * @return array<string, mixed>
	 */
	private static function with_state( array $summary, array $records, array $responses ): array {
		$accepted = array( QueueRepository::ACCEPTED, QueueRepository::ACCEPTED_WITH_ERRORS );
		$last     = $records ? $records[ count( $records ) - 1 ] : null;
		$altas    = array_values( array_filter( $records, static fn( array $r ): bool => 'alta' === $r['kind'] ) );
		$alta     = $altas ? $altas[ count( $altas ) - 1 ] : null;
		$stored   = (bool) array_filter( $altas, static fn( array $r ): bool => in_array( (string) $r['status'], $accepted, true ) );

		$summary['last_kind']   = null === $last ? null : (string) $last['kind'];
		$summary['aeat_status'] = null === $last ? null : $last['status'];
		$summary['cancelled']   = null !== $last && 'anulacion' === $last['kind'] && in_array( (string) $last['status'], $accepted, true );
		$errors                 = array_values( array_filter( $responses, static fn( array $r ): bool => null !== $r['error_code'] && '' !== (string) $r['error_code'] ) );
		$summary['last_error']  = $errors ? array(
			'code' => (int) $errors[ count( $errors ) - 1 ]['error_code'],
			'text' => (string) $errors[ count( $errors ) - 1 ]['error_text'],
		) : null;

		$summary['recipient_correctable'] = null !== $alta && QueueRepository::REJECTED === $alta['status'] && ! $stored;
		$summary['recipient_party']       = null;
		if ( null !== $alta ) {
			try {
				$read  = ( new \Factova\Fiscal\Xml\AltaRecordReader() )->read( (string) $alta['record_xml'], new \DateTimeZone( 'Europe/Madrid' ) );
				$party = $read['recipients'][0] ?? null;
				if ( $party instanceof \Factova\Fiscal\Records\Party ) {
					$summary['recipient_party'] = array(
						'name'    => $party->name,
						'tax_id'  => (string) ( $party->nif ?? $party->other_id?->id ),
						'country' => null === $party->nif ? (string) ( $party->other_id?->country ?? '' ) : 'ES',
					);
					$summary['recipient']       = $party->name;
					$summary['recipient_id']    = $summary['recipient_party']['tax_id'];
				}
			} catch ( \Throwable $e ) {
				$summary['recipient_party'] = null;
			}
		}
		return $summary;
	}

	/**
	 * List rows with the link between corrective invoices and the invoices they correct: a corrective
	 * invoice carries `rectifies` (the original), an original carries `rectified` (none, partial or
	 * total, with the balance left and its corrective invoices).
	 *
	 * @param list<array<string, string|null>> $rows Invoice rows (with issuer_id, environment, refs).
	 * @return list<array<string, mixed>>
	 */
	private function with_rectifications( array $rows ): array {
		$query     = new RectificationQuery( $this->db );
		$originals = array_values( array_filter( $rows, static fn( array $r ): bool => ! str_starts_with( (string) $r['invoice_type'], 'R' ) ) );
		$correct   = array_values( array_filter( $rows, static fn( array $r ): bool => str_starts_with( (string) $r['invoice_type'], 'R' ) ) );
		$of        = $query->of( $originals );
		$parents   = $query->originals( $correct );
		$out       = array();
		foreach ( $rows as $row ) {
			$item = self::summary( $row );
			$id   = (int) $row['id'];
			if ( isset( $of[ $id ] ) ) {
				$balance           = RectificationQuery::balance( (int) $row['importe_total'], $of[ $id ] );
				$item['rectified'] = array(
					'state'          => $balance['state'],
					'balance'        => $balance['balance'],
					'rectifications' => $of[ $id ],
				);
			}
			$item['rectifies'] = $parents[ $id ] ?? null;
			$out[]             = $item;
		}
		return $out;
	}

	/**
	 * Rows created in a range, in batches (exports).
	 *
	 * @param string $environment Environment.
	 * @param string $from        Y-m-d.
	 * @param string $to          Y-m-d.
	 * @param int    $after_id    Last id of the previous batch.
	 * @param int    $limit       Batch size.
	 * @return list<array<string, string|null>>
	 */
	public function batch( string $environment, string $from, string $to, int $after_id, int $limit = 500 ): array {
		$p = $this->db->prefix();
		return $this->db->rows(
			"SELECT * FROM {$p}factova_invoices WHERE environment = %s AND created_at_gmt BETWEEN %s AND %s AND id > %d ORDER BY id LIMIT %d",
			array( $environment, $from . ' 00:00:00', $to . ' 23:59:59', $after_id, $limit )
		);
	}

	/**
	 * Counts for the Overview, per chain.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function chains(): array {
		$p    = $this->db->prefix();
		$rows = $this->db->rows(
			"SELECT c.id, c.environment, c.installation_number, c.last_seq, c.last_generated_at,
				d.paused_reason, d.next_allowed_at_gmt, d.last_success_at_gmt,
				(SELECT COUNT(*) FROM {$p}factova_queue q WHERE q.chain_id = c.id AND q.status IN ('pending','in_flight')) AS pending,
				(SELECT COUNT(*) FROM {$p}factova_queue q WHERE q.chain_id = c.id AND q.needs_action = 1 AND q.status IN ('rejected','accepted_with_errors')) AS needs_action
			FROM {$p}factova_chains c LEFT JOIN {$p}factova_dispatch_state d ON d.chain_id = c.id ORDER BY c.id"
		);
		// V-3: records of a chain of another environment (the test chain after going to production)
		// are never sent: they are not «waiting to be sent», they are shown apart.
		$current = (string) \Factova\Core\Settings::get( 'environment' );
		foreach ( $rows as $i => $row ) {
			$other                  = (string) $row['environment'] !== $current;
			$rows[ $i ]['not_sent'] = $other ? (string) $row['pending'] : '0';
			$rows[ $i ]['pending']  = $other ? '0' : (string) $row['pending'];
			$rows[ $i ]['sendable'] = $other ? '0' : '1';
		}
		return $rows;
	}

	/**
	 * List row.
	 *
	 * @param array<string, string|null> $row Row.
	 * @return array<string, mixed>
	 */
	public static function summary( array $row ): array {
		$recipient = json_decode( (string) ( $row['recipient'] ?? 'null' ), true );
		return array(
			'id'                 => (int) $row['id'],
			'uuid'               => (string) $row['uuid'],
			'number'             => (string) $row['num_serie_factura'],
			'issue_date'         => (string) $row['issue_date'],
			'type'               => (string) $row['invoice_type'],
			'rectification_type' => $row['rectification_type'] ?? null,
			'source'             => (string) $row['source'],
			'order_id'           => null === ( $row['order_id'] ?? null ) ? null : (int) $row['order_id'],
			'refund_id'          => null === ( $row['refund_id'] ?? null ) ? null : (int) $row['refund_id'],
			'recipient'          => is_array( $recipient ) && isset( $recipient[0]['name'] ) ? (string) $recipient[0]['name'] : '',
			'recipient_id'       => is_array( $recipient ) && isset( $recipient[0] ) ? (string) ( $recipient[0]['nif'] ?? $recipient[0]['id'] ?? '' ) : '',
			'tax_total'          => (int) $row['cuota_total'],
			'total'              => (int) $row['importe_total'],
			'created_at_gmt'     => (string) $row['created_at_gmt'],
			'last_kind'          => $row['last_kind'] ?? null,
			'aeat_status'        => $row['aeat_status'] ?? null,
			'needs_action'       => isset( $row['needs_action'] ) && '1' === (string) $row['needs_action'],
			// 0.2.8: an accepted anulación is the last record of a cancelled invoice (not «accepted»).
			'cancelled'          => 'anulacion' === ( $row['last_kind'] ?? null ) && in_array( (string) ( $row['aeat_status'] ?? '' ), array( QueueRepository::ACCEPTED, QueueRepository::ACCEPTED_WITH_ERRORS ), true ),
		);
	}
}
