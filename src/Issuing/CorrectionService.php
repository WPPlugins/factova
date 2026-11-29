<?php
/**
 * Subsanación and anulación with the flags the AEAT expects.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Issuing;

use Factova\Fiscal\Codes\RecordState;
use Factova\Fiscal\Rules\CorrectionFlags;
use Factova\Persistence\Connection;
use Factova\Persistence\QueueRepository;
use Factova\Persistence\RecordRepository;
use Factova\Persistence\SubmissionRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Works out Subsanacion / RechazoPrevio / SinRegistroPrevio from what the AEAT actually answered
 * (validations annex 6, web services spec 9.1-9.2) [V] and refuses while the previous record has no
 * answer yet, because the right flags depend on it.
 *
 * @since 0.4.0
 */
final class CorrectionService {

	/**
	 * Constructor.
	 *
	 * @param Connection $db     Connection.
	 * @param Issuer     $issuer Issuer.
	 */
	public function __construct( private Connection $db, private Issuer $issuer ) {
	}

	/**
	 * Subsanación of an invoice's alta record.
	 *
	 * @param IssuerProfile $issuer     Obligado.
	 * @param int           $invoice_id Invoice.
	 * @param callable|null $change     See Issuer::correct().
	 * @throws IssuingException When the last record has no answer or the invoice was cancelled.
	 */
	public function correct( IssuerProfile $issuer, int $invoice_id, ?callable $change = null ): IssueResult {
		$state = $this->state( $invoice_id );
		if ( null === $state['last_alta'] ) {
			throw new IssuingException( IssuingException::NOT_FOUND, 'The invoice has no alta record.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}
		if ( $state['cancelled'] ) {
			throw new IssuingException( IssuingException::ALREADY_CANCELLED, 'The invoice is cancelled.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}
		if ( ! $state['last_alta_answered'] ) {
			throw new IssuingException( IssuingException::NOT_ANSWERED, 'Wait for the AEAT answer to the last record before correcting it.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}
		$last_correction_rejected = 'S' === $state['last_alta']['subsanacion'] && $state['last_alta_rejected'];
		return $this->issuer->correct( $issuer, $invoice_id, CorrectionFlags::for_alta_correction( $state['stored'], $last_correction_rejected ), $change );
	}

	/**
	 * Anulación of an invoice issued by mistake. Never automatic.
	 *
	 * @param IssuerProfile $issuer     Obligado.
	 * @param int           $invoice_id Invoice.
	 * @throws IssuingException When already cancelled or a record has no answer yet.
	 */
	public function cancel( IssuerProfile $issuer, int $invoice_id ): IssueResult {
		$state = $this->state( $invoice_id );
		if ( null === $state['last_alta'] ) {
			throw new IssuingException( IssuingException::NOT_FOUND, 'The invoice has no alta record.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}
		if ( $state['cancelled'] ) {
			throw new IssuingException( IssuingException::ALREADY_CANCELLED, 'The invoice is already cancelled.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}
		if ( ! $state['last_alta_answered'] || ( null !== $state['last_anulacion'] && ! $state['last_anulacion_answered'] ) ) {
			throw new IssuingException( IssuingException::NOT_ANSWERED, 'Wait for the AEAT answer before cancelling.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}
		$flags = CorrectionFlags::for_anulacion( $state['stored'], $state['anulacion_rejected'] );
		return $this->issuer->cancel( $issuer, $invoice_id, $flags['without_prior'], $flags['previous_rejection'] );
	}

	/**
	 * AEAT state of an invoice.
	 *
	 * @param int $invoice_id Invoice.
	 * @return array{last_alta: array<string, string|null>|null, last_alta_answered: bool, last_alta_rejected: bool, stored: bool, last_anulacion: array<string, string|null>|null, last_anulacion_answered: bool, anulacion_rejected: bool, cancelled: bool}
	 */
	public function state( int $invoice_id ): array {
		$records   = ( new RecordRepository( $this->db ) )->for_invoice( $invoice_id );
		$queue     = new QueueRepository( $this->db );
		$responses = new SubmissionRepository( $this->db );

		$out = array(
			'last_alta'               => null,
			'last_alta_answered'      => false,
			'last_alta_rejected'      => false,
			'stored'                  => false,
			'last_anulacion'          => null,
			'last_anulacion_answered' => false,
			'anulacion_rejected'      => false,
			'cancelled'               => false,
		);
		foreach ( $records as $record ) {
			$answers  = $responses->responses_for_record( (int) $record['id'] );
			$last     = $answers ? $answers[ count( $answers ) - 1 ] : null;
			$accepted = null !== $last && RecordState::INCORRECT->value !== $last['estado_registro'];
			$status   = (string) ( $queue->find( (int) $record['id'] )['status'] ?? '' );
			// A duplicate already stored as Correcta counts as accepted (queue says so).
			$accepted = $accepted || in_array( $status, array( QueueRepository::ACCEPTED, QueueRepository::ACCEPTED_WITH_ERRORS ), true );
			$answered = null !== $last || in_array( $status, array( QueueRepository::ACCEPTED, QueueRepository::ACCEPTED_WITH_ERRORS, QueueRepository::REJECTED ), true );

			if ( 'alta' === $record['kind'] ) {
				$out['last_alta']          = $record;
				$out['last_alta_answered'] = $answered;
				$out['last_alta_rejected'] = $answered && ! $accepted;
				$out['stored']             = $out['stored'] || $accepted;
			} else {
				$out['last_anulacion']          = $record;
				$out['last_anulacion_answered'] = $answered;
				$out['anulacion_rejected']      = $out['anulacion_rejected'] || ( $answered && ! $accepted );
				$out['cancelled']               = $out['cancelled'] || $accepted;
			}
		}
		return $out;
	}
}
