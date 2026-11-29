<?php
/**
 * Response processor.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Responses;

use Factova\Fiscal\Codes\DuplicateState;
use Factova\Fiscal\Codes\OperationType;
use Factova\Fiscal\Codes\RecordState;
use Factova\Fiscal\Xml\RecordXmlReader;
use Factova\Fiscal\Xml\Response\ResponseLine;
use Factova\Persistence\Connection;
use Factova\Persistence\DispatchStateRepository;
use Factova\Persistence\QueueRepository;
use Factova\Persistence\SubmissionRepository;
use Factova\Queue\DispatchOutcome;
use Factova\Queue\RetryPolicy;
use Factova\Transport\Endpoint;
use Factova\Transport\TransportResult;

defined( 'ABSPATH' ) || exit;

/**
 * Stores every exchange (insert-only) and moves the sending state of each record (ARCHITECTURE § 3.6
 * and § 3.7):
 *
 * | Result                                   | Queue                                          |
 * |------------------------------------------|------------------------------------------------|
 * | Correcto                                 | accepted                                       |
 * | AceptadoConErrores                       | accepted_with_errors + needs_action            |
 * | Incorrecto                               | rejected + needs_action                        |
 * | Duplicate (3000) stored as `Correcta`    | accepted (idempotent resend after a timeout)   |
 * | Duplicate stored otherwise               | rejected + needs_action + possible restore alert |
 * | Record missing from the response         | pending again, incident                        |
 * | Transport error, 5xx, server Fault       | pending again, incident, 1-60 min backoff      |
 * | Client Fault                             | pending, chain paused (envelope_error), 6 h    |
 *
 * Sealed.
 *
 * @since 0.2.0
 */
final class Processor {

	/**
	 * Constructor.
	 *
	 * @param Connection $db Connection.
	 */
	public function __construct( private Connection $db ) {
	}

	/**
	 * Processes an exchange.
	 *
	 * @param int                              $chain_id    Chain.
	 * @param Endpoint                         $endpoint    Endpoint used.
	 * @param list<array<string, string|null>> $records     Queue rows sent (record_id, attempts, record_xml, kind…).
	 * @param string                           $request     Envelope sent.
	 * @param bool                             $incident    Whether Incidencia = S was sent.
	 * @param TransportResult                  $result      Result.
	 * @param int                              $started_at  Timestamp before sending.
	 * @param int                              $now         Timestamp after the response.
	 */
	public function process( int $chain_id, Endpoint $endpoint, array $records, string $request, bool $incident, TransportResult $result, int $started_at, int $now ): DispatchOutcome {
		$queue    = new QueueRepository( $this->db );
		$dispatch = new DispatchStateRepository( $this->db );
		$response = $result->response;
		$gmt      = static fn( int $ts ): string => gmdate( 'Y-m-d H:i:s', $ts );

		$submission_id = ( new SubmissionRepository( $this->db ) )->insert(
			array(
				'chain_id'        => $chain_id,
				'environment'     => $endpoint->environment->value,
				'endpoint'        => $endpoint->url,
				'record_count'    => count( $records ),
				'incident_flag'   => $incident ? 1 : 0,
				'request_xml'     => $request,
				'http_status'     => 0 === $result->http->status ? null : $result->http->status,
				'response_xml'    => '' === $result->http->body ? null : $result->http->body,
				'csv'             => $response?->csv,
				'estado_envio'    => $response?->state?->value,
				'wait_seconds'    => $response && ! $response->is_fault() ? $response->wait_seconds : null,
				'transport_error' => TransportResult::BUSINESS === $result->kind ? null : mb_substr( $result->detail, 0, 2000 ),
				'started_at_gmt'  => $gmt( $started_at ),
				'finished_at_gmt' => $gmt( $now ),
				'server_date'     => $result->http->server_date,
			)
		);
		$ids           = array_map( static fn( array $r ): int => (int) $r['record_id'], $records );

		if ( TransportResult::FAULT_CLIENT === $result->kind ) {
			$queue->retry( $ids, $gmt( $now + RetryPolicy::CLIENT_FAULT_DELAY ), false, $submission_id );
			$dispatch->pause( $chain_id, DispatchStateRepository::PAUSE_ENVELOPE, $gmt( $now + RetryPolicy::CLIENT_FAULT_DELAY ) );
			return new DispatchOutcome( DispatchOutcome::FAULT, $now + RetryPolicy::CLIENT_FAULT_DELAY, count( $ids ), array( 'envelope_error' ), $result->detail );
		}

		if ( TransportResult::BUSINESS !== $result->kind || null === $response ) {
			$attempt = 1 + max( 0, ...array_map( static fn( array $r ): int => (int) $r['attempts'], $records ) );
			$next    = $now + RetryPolicy::incident_delay( $attempt );
			$queue->retry( $ids, $gmt( $next ), true, $submission_id );
			$dispatch->after_exchange( $chain_id, RetryPolicy::incident_delay( $attempt ), $gmt( $next ), null );
			return new DispatchOutcome( DispatchOutcome::INCIDENT, $next, count( $ids ), array( 'incident' ), $result->detail );
		}

		$lines   = $response->lines_by_key();
		$reader  = new RecordXmlReader();
		$alerts  = array();
		$missing = array();
		foreach ( $records as $record ) {
			$parsed = $reader->hash_fields( (string) $record['record_xml'] );
			$key    = ResponseLine::make_key( $parsed['id']['nif'], $parsed['id']['num'], $parsed['id']['date'], 'anulacion' === $parsed['kind'] ? OperationType::ANULACION : OperationType::ALTA );
			$line   = $lines[ $key ] ?? null;
			if ( null === $line ) {
				$missing[] = (int) $record['record_id'];
				continue;
			}

			list( $status, $needs_action, $alert ) = self::classify( $line, ! self::sent_before( $record ) );
			if ( null !== $alert ) {
				$alerts[] = $alert;
			}
			( new SubmissionRepository( $this->db ) )->insert_response(
				array(
					'submission_id'   => $submission_id,
					'record_id'       => (int) $record['record_id'],
					'estado_registro' => $line->state->value,
					'error_code'      => $line->error_code,
					'error_text'      => $line->error_text,
					'duplicate_info'  => null === $line->duplicate ? null : (string) json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Also used without WordPress.
						array(
							'id_peticion' => $line->duplicate->request_id,
							'estado'      => $line->duplicate->state->value,
							'code'        => $line->duplicate->error_code,
							'text'        => $line->duplicate->error_text,
						)
					),
					'received_at_gmt' => $gmt( $now ),
				)
			);
			$queue->resolve( (int) $record['record_id'], $status, $needs_action, $submission_id );
		}

		if ( $missing ) {
			$queue->retry( $missing, $gmt( $now + RetryPolicy::incident_delay( 1 ) ), true, $submission_id );
			$alerts[] = 'missing_in_response';
		}

		$wait = max( 0, $response->wait_seconds );
		$dispatch->after_exchange( $chain_id, $wait, $gmt( $now + $wait ), $gmt( $now ) );
		$pending = $queue->pending_summary( $chain_id );

		return new DispatchOutcome(
			DispatchOutcome::SENT,
			$pending['count'] > 0 ? $now + $wait : null,
			count( $ids ),
			array_values( array_unique( $alerts ) )
		);
	}

	/**
	 * Whether a queued record was already sent before this exchange (a resend: a duplicate answer can
	 * be our own record).
	 *
	 * @param array<string, string|null> $record Queue row of the record.
	 */
	private static function sent_before( array $record ): bool {
		return (int) ( $record['attempts'] ?? 0 ) > 0 || null !== ( $record['last_submission_id'] ?? null ) || '1' === (string) ( $record['incident'] ?? '0' );
	}

	/**
	 * Local state for a response line.
	 *
	 * 0.2.8 (PRUEBAS-PREPORTAL D-1, punto 16): a duplicate (3000) whose original is not «Correcta»
	 * and that is not a resend of our own record (first submission) means the AEAT already had
	 * **another** invoice with that number: a restored backup. It is rejected and raises
	 * `possible_restore`, which blocks the chain (RestoreGuard::signal_duplicate()).
	 *
	 * @param ResponseLine $line  Line.
	 * @param bool         $first Whether this was the first submission of the record.
	 * @return array{0: string, 1: bool, 2: string|null} Status, needs action, alert.
	 */
	public static function classify( ResponseLine $line, bool $first = false ): array {
		if ( $line->is_duplicate() ) {
			if ( DuplicateState::CORRECT === $line->duplicate?->state ) {
				return array( QueueRepository::ACCEPTED, false, null );
			}
			if ( DuplicateState::ACCEPTED_WITH_ERRORS === $line->duplicate?->state && ! $first ) {
				return array( QueueRepository::ACCEPTED_WITH_ERRORS, true, 'accepted_with_errors' );
			}
			return array( QueueRepository::REJECTED, true, 'possible_restore' );
		}
		return match ( $line->state ) {
			RecordState::CORRECT              => array( QueueRepository::ACCEPTED, false, null ),
			RecordState::ACCEPTED_WITH_ERRORS => array( QueueRepository::ACCEPTED_WITH_ERRORS, true, 'accepted_with_errors' ),
			RecordState::INCORRECT            => array( QueueRepository::REJECTED, true, 'rejected' ),
		};
	}
}
