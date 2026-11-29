<?php
/**
 * Submissions and responses (insert-only).
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Persistence;

defined( 'ABSPATH' ) || exit;

/**
 * `factova_submissions` and `factova_responses`: insert and read only. A submission row is written
 * once, when the exchange finished (request, response or transport error together).
 *
 * @since 0.2.0
 */
final class SubmissionRepository {

	/**
	 * Constructor.
	 *
	 * @param Connection $db Connection.
	 */
	public function __construct( private Connection $db ) {
	}

	/**
	 * Inserts a submission. XML bodies are stored compressed.
	 *
	 * @param array<string, string|int|null> $row Columns; request_xml/response_xml uncompressed.
	 */
	public function insert( array $row ): int {
		$row['request_xml'] = (string) gzcompress( (string) $row['request_xml'] );
		if ( isset( $row['response_xml'] ) ) {
			$row['response_xml'] = (string) gzcompress( (string) $row['response_xml'] );
		}
		return Rows::insert( $this->db, $this->db->prefix() . 'factova_submissions', $row );
	}

	/**
	 * Inserts the response for one record.
	 *
	 * @param array<string, string|int|null> $row Columns.
	 */
	public function insert_response( array $row ): int {
		return Rows::insert( $this->db, $this->db->prefix() . 'factova_responses', $row );
	}

	/**
	 * Submission by id, with the XML bodies decompressed.
	 *
	 * @param int $id Id.
	 * @return array<string, string|null>|null
	 */
	public function find( int $id ): ?array {
		$p   = $this->db->prefix();
		$row = $this->db->row( "SELECT * FROM {$p}factova_submissions WHERE id = %d", array( $id ) );
		if ( null === $row ) {
			return null;
		}
		foreach ( array( 'request_xml', 'response_xml' ) as $column ) {
			if ( null !== $row[ $column ] ) {
				$row[ $column ] = (string) gzuncompress( (string) $row[ $column ] );
			}
		}
		return $row;
	}

	/**
	 * Responses of a record, oldest first.
	 *
	 * @param int $record_id Record id.
	 * @return list<array<string, string|null>>
	 */
	public function responses_for_record( int $record_id ): array {
		$p = $this->db->prefix();
		return $this->db->rows( "SELECT * FROM {$p}factova_responses WHERE record_id = %d ORDER BY id ASC", array( $record_id ) );
	}
}
