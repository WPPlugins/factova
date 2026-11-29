<?php
/**
 * Invoices the AEAT accepted with a warning («AceptadoConErrores») that are still open.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Tools;

use Factova\Persistence\Connection;
use Factova\Persistence\QueueRepository;

defined( 'ABSPATH' ) || exit;

/**
 * 0.2.8 (petición de Alvaro): the Overview and the alert email say which warning and which
 * invoices, read from the database every time (never from a stored alert that could stay open, as
 * happened with N-1). An invoice is open while its **latest** record (alta, subsanación or anulación)
 * is `accepted_with_errors` and the merchant has not marked it «Reviewed, no changes needed»
 * (`needs_action` = 0). A later subsanación answered «Correcto», or an anulación, closes it.
 *
 * Only SELECT (the review itself is QueueRepository::acknowledge(), on the queue, not on a fiscal
 * table).
 *
 * @since 0.2.8
 */
final class AeatWarnings {

	public const PER_GROUP  = 5;
	public const MAX_GROUPS = 20;

	/**
	 * Constructor.
	 *
	 * @param Connection $db Connection.
	 */
	public function __construct( private Connection $db ) {
	}

	/**
	 * FROM/WHERE shared by the queries (one argument: the environment).
	 */
	private function open_sql(): string {
		$p = $this->db->prefix();
		return "FROM {$p}factova_queue q
			INNER JOIN {$p}factova_records r ON r.id = q.record_id
			INNER JOIN {$p}factova_invoices i ON i.id = r.invoice_id
			LEFT JOIN {$p}factova_responses s ON s.id = (SELECT MAX(s2.id) FROM {$p}factova_responses s2 WHERE s2.record_id = r.id)
			WHERE q.status = '" . QueueRepository::ACCEPTED_WITH_ERRORS . "' AND q.needs_action = 1 AND i.environment = %s
			AND r.id = (SELECT MAX(r2.id) FROM {$p}factova_records r2 WHERE r2.invoice_id = i.id)";
	}

	/**
	 * Number of open invoices.
	 *
	 * @param string $environment test|production.
	 */
	public function count( string $environment ): int {
		return (int) $this->db->value( 'SELECT COUNT(*) ' . $this->open_sql(), array( $environment ) );
	}

	/**
	 * One group per distinct message of the AEAT (code + text), the most frequent first, each with
	 * its first invoices (newest first).
	 *
	 * @param string $environment test|production.
	 * @param int    $per_group   Invoices listed per group.
	 * @return list<array{code: int|null, text: string, count: int, invoices: list<array{id: int, number: string}>}>
	 */
	public function groups( string $environment, int $per_group = self::PER_GROUP ): array {
		$from   = $this->open_sql();
		$groups = $this->db->rows(
			"SELECT s.error_code, COALESCE(s.error_text, '') AS error_text, COUNT(*) AS n {$from}
			GROUP BY s.error_code, COALESCE(s.error_text, '') ORDER BY n DESC, s.error_code LIMIT %d",
			array( $environment, self::MAX_GROUPS )
		);
		$out    = array();
		foreach ( $groups as $group ) {
			$code     = null === $group['error_code'] ? null : (int) $group['error_code'];
			$text     = (string) $group['error_text'];
			$invoices = $this->db->rows(
				"SELECT i.id, i.num_serie_factura {$from}
				AND COALESCE(s.error_code, 0) = %d AND COALESCE(s.error_text, '') = %s ORDER BY i.id DESC LIMIT %d",
				array( $environment, (int) $code, $text, max( 1, $per_group ) )
			);
			$out[]    = array(
				'code'     => $code,
				'text'     => $text,
				'count'    => (int) $group['n'],
				'invoices' => array_map(
					static fn( array $row ): array => array(
						'id'     => (int) $row['id'],
						'number' => (string) $row['num_serie_factura'],
					),
					$invoices
				),
			);
		}
		return $out;
	}

	/**
	 * Latest record of an invoice when it is open (null otherwise).
	 *
	 * @param int $invoice_id Invoice.
	 * @return array<string, string|null>|null Row with record_id, num_serie_factura, error_code.
	 */
	public function open_record( int $invoice_id ): ?array {
		$p = $this->db->prefix();
		return $this->db->row(
			"SELECT r.id AS record_id, i.num_serie_factura, s.error_code
			FROM {$p}factova_records r
			INNER JOIN {$p}factova_invoices i ON i.id = r.invoice_id
			INNER JOIN {$p}factova_queue q ON q.record_id = r.id
			LEFT JOIN {$p}factova_responses s ON s.id = (SELECT MAX(s2.id) FROM {$p}factova_responses s2 WHERE s2.record_id = r.id)
			WHERE r.id = (SELECT MAX(r2.id) FROM {$p}factova_records r2 WHERE r2.invoice_id = %d)
			AND q.status = %s AND q.needs_action = 1",
			array( $invoice_id, QueueRepository::ACCEPTED_WITH_ERRORS )
		);
	}
}
