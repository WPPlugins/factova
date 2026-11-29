<?php
/**
 * Transactional issuer.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Issuing;

use Factova\Fiscal\Codes\RectificationType;
use Factova\Fiscal\Format;
use Factova\Fiscal\GeneratedRecord;
use Factova\Fiscal\Money;
use Factova\Fiscal\RecordFactory;
use Factova\Fiscal\Records\AltaRecord;
use Factova\Fiscal\Records\AnulacionRecord;
use Factova\Fiscal\Records\ChainLink;
use Factova\Fiscal\Records\InvoiceId;
use Factova\Fiscal\Records\Party;
use Factova\Integrity\ChainVerifier;
use Factova\Integrity\HighWaterMark;
use Factova\Integrity\IntegrityMac;
use Factova\Persistence\ChainRepository;
use Factova\Persistence\Connection;
use Factova\Persistence\DbException;
use Factova\Persistence\InvoiceRepository;
use Factova\Persistence\IssuerRepository;
use Factova\Persistence\QueueRepository;
use Factova\Persistence\RecordRepository;
use Factova\Persistence\SeriesCounter;
use Factova\Setup\IssuerAddress;

defined( 'ABSPATH' ) || exit;

/**
 * Atomic issuing (ARCHITECTURE § 2.5, D5): one transaction locks the chain head and then the series
 * row (always in that order), checks the high-water mark, the tail of the chain and the clock,
 * reserves the number, fixes FechaHoraHusoGenRegistro, computes the hash and the XML, and inserts
 * invoice, tax lines, record and queue row. No hook, filter or network call inside. Deadlocks and
 * lock timeouts are retried up to 3 times with a random 50-250 ms wait; a ROLLBACK leaves no gap.
 *
 * Pure PHP over Connection: the same class runs in WordPress and in the concurrency workers.
 * Sealed in the container.
 *
 * @since 0.2.0
 */
final class Issuer {

	/**
	 * First attempt plus 3 retries.
	 */
	private const MAX_ATTEMPTS = 4;

	/**
	 * Allowed clock difference with the last record, in seconds (art. 7.i.2 Orden; FAQ § 15).
	 */
	public const CLOCK_TOLERANCE = 60;

	/**
	 * Constructor.
	 *
	 * @param Connection              $db                  Connection.
	 * @param RecordFactory           $factory             Rules + hash + XML.
	 * @param IntegrityMac            $mac                 Internal MAC.
	 * @param HighWaterMark           $mark                High-water mark.
	 * @param Clock                   $clock               Clock.
	 * @param SoftwareIdentityFactory $software            SistemaInformatico.
	 * @param string|\Closure         $installation_number NumeroInstalacion, or a closure fn( int $issuer_id ): string (one per obligado), that reads it
	 *                                                       each time (it changes after a clone or restore resolution).
	 * @throws IssuingException When there is no installation number.
	 */
	public function __construct(
		private Connection $db,
		private RecordFactory $factory,
		private IntegrityMac $mac,
		private HighWaterMark $mark,
		private Clock $clock,
		private SoftwareIdentityFactory $software,
		private string|\Closure $installation_number
	) {
		if ( is_string( $installation_number ) && '' === $installation_number ) {
			throw new IssuingException( IssuingException::NOT_CONFIGURED, 'No installation number: activate the plugin first.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}
	}

	/**
	 * SistemaInformatico of the records of an obligado: its own NumeroInstalacion, and
	 * IndicadorMultiplesOT = S when the database has more than one distinct NIF (active or with
	 * invoices), with or without extensions.
	 *
	 * @param IssuerProfile $issuer      Obligado.
	 * @param string        $environment Environment of the record ('' = any).
	 * @throws IssuingException When there is no installation number.
	 */
	private function software_for( IssuerProfile $issuer, string $environment = '' ): \Factova\Fiscal\Records\SoftwareIdentity {
		$software = $this->software->for_installation( $this->installation( $issuer ), $issuer );
		if ( $software->multiple_ot || ! $this->several_obligados( $environment ) ) {
			return $software;
		}
		return $software->with_multiple_ot( true );
	}

	/**
	 * Whether more than one obligado is active or has invoices. 0.2.8 (DECISIONES 18-11-2026, M-3): a
	 * retired issuer counts only with invoices of the same environment, so the issuer used in test and
	 * replaced before production does not turn the production records into «several obligados».
	 *
	 * @param string $environment Environment of the record ('' = any).
	 */
	private function several_obligados( string $environment = '' ): bool {
		$p = $this->db->prefix();
		// AUDITORIA-FINAL F-4: distinct NIF, as extensions count them (a NIF retired and added again is
		// still one obligado). TipoUsoPosibleMultiOT stays as declared by the identity: the AEAT
		// validations do not tie it to IndicadorMultiplesOT ([ASESOR], PREGUNTAS-ASESOR.md).
		if ( '' === $environment ) {
			return (int) $this->db->value( "SELECT COUNT(DISTINCT i.nif) FROM {$p}factova_issuers i WHERE i.status = %s OR EXISTS (SELECT 1 FROM {$p}factova_invoices f WHERE f.issuer_id = i.id)", array( 'active' ) ) > 1;
		}
		return (int) $this->db->value( "SELECT COUNT(DISTINCT i.nif) FROM {$p}factova_issuers i WHERE i.status = %s OR EXISTS (SELECT 1 FROM {$p}factova_invoices f WHERE f.issuer_id = i.id AND f.environment = %s)", array( 'active', $environment ) ) > 1;
	}

	/**
	 * NumeroInstalacion of an obligado.
	 *
	 * @param IssuerProfile $issuer Obligado.
	 * @throws IssuingException When there is none.
	 */
	private function installation( IssuerProfile $issuer ): string {
		// One NumeroInstalacion per obligado (AEAT FAQ § 4, DECISIONES «P0-P2»).
		$number = $this->installation_number instanceof \Closure ? (string) ( $this->installation_number )( $issuer->id ) : $this->installation_number;
		if ( '' === $number ) {
			throw new IssuingException( IssuingException::NOT_CONFIGURED, 'No installation number: activate the plugin first.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}
		return $number;
	}

	/**
	 * Issues an invoice and its alta record.
	 *
	 * @param InvoiceDraft $draft Draft.
	 * @throws IssuingException                     For hold reasons (clock, integrity, restore, retry later, already issued).
	 * @throws \Factova\Fiscal\FiscalException      When the record breaks AEAT rules.
	 */
	public function issue( InvoiceDraft $draft ): IssueResult {
		return $this->with_retries( fn(): IssueResult => $this->issue_once( $draft ) );
	}

	/**
	 * Generates an anulación record for an invoice issued by mistake (never automatic).
	 *
	 * @param IssuerProfile $issuer             Obligado.
	 * @param int           $invoice_id         Invoice to cancel.
	 * @param bool          $without_prior      SinRegistroPrevio = S (the alta never reached the AEAT).
	 * @param bool          $previous_rejection RechazoPrevio = S (a previous anulación was rejected).
	 * @param string|null   $external_ref       RefExterna.
	 * @throws IssuingException                     For hold reasons.
	 * @throws \Factova\Fiscal\FiscalException      When the record breaks AEAT rules.
	 */
	public function cancel( IssuerProfile $issuer, int $invoice_id, bool $without_prior = false, bool $previous_rejection = false, ?string $external_ref = null ): IssueResult {
		return $this->with_retries( fn(): IssueResult => $this->cancel_once( $issuer, $invoice_id, $without_prior, $previous_rejection, $external_ref ) );
	}

	/**
	 * Subsanación (ARCHITECTURE § 3.7): a new alta record with the same IDFactura, chained after the
	 * last record of the chain, rebuilt from the last stored alta of the invoice. The callback may only
	 * change what does not change the invoice (description, regime key or qualification of a line, the
	 * IDType of a recipient); amounts and identifiers are checked and a change throws NOT_ALLOWED
	 * (that is a corrective invoice). Previous alta records of the invoice become `superseded`.
	 *
	 * @param IssuerProfile        $issuer     Obligado.
	 * @param int                  $invoice_id Invoice.
	 * @param array<string, mixed> $flags      From Rules\CorrectionFlags::for_alta_correction().
	 * @param callable|null        $change     fn( array $fields ): array, over the AltaRecordReader fields.
	 */
	public function correct( IssuerProfile $issuer, int $invoice_id, array $flags, ?callable $change = null ): IssueResult {
		return $this->with_retries( fn(): IssueResult => $this->correct_once( $issuer, $invoice_id, $flags, $change ) );
	}

	/**
	 * One attempt of correct().
	 *
	 * @param IssuerProfile        $issuer     Obligado.
	 * @param int                  $invoice_id Invoice.
	 * @param array<string, mixed> $flags      Flags.
	 * @param callable|null        $change     Change.
	 * @throws IssuingException When not allowed.
	 * @throws \Throwable       Anything else, after the rollback.
	 */
	private function correct_once( IssuerProfile $issuer, int $invoice_id, array $flags, ?callable $change ): IssueResult {
		$invoice = ( new InvoiceRepository( $this->db ) )->find( $invoice_id );
		if ( null === $invoice || (int) $invoice['issuer_id'] !== $issuer->id ) {
			throw new IssuingException( IssuingException::NOT_FOUND, 'Invoice not found for this issuer.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}
		$records = new RecordRepository( $this->db );
		$altas   = array_values( array_filter( $records->for_invoice( $invoice_id ), static fn( array $r ): bool => 'alta' === $r['kind'] ) );
		if ( ! $altas ) {
			throw new IssuingException( IssuingException::NOT_FOUND, 'The invoice has no alta record.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}
		$tz       = $issuer->tz();
		$last     = $altas[ count( $altas ) - 1 ];
		$original = ( new \Factova\Fiscal\Xml\AltaRecordReader() )->read( (string) $last['record_xml'], $tz );
		$fields   = null === $change ? $original : (array) $change( $original );
		// 0.2.8 (PRUEBAS-PREPORTAL F-2): while the invoice is not at the AEAT (its alta was rejected,
		// RechazoPrevio = X), the identification of the recipient can be corrected: the AEAT never had
		// it, and the error 1239 (NIF and name not in the census) has no other way out. [ASESOR]
		$recipient_free = \Factova\Fiscal\Codes\PreviousRejection::NOT_IN_AEAT === ( $flags['previous_rejection'] ?? null );
		self::assert_same_invoice( $original, $fields, $recipient_free );

		$now      = $this->clock->now( $tz );
		$chains   = new ChainRepository( $this->db );
		$chain_id = $chains->ensure( $issuer->id, (string) $invoice['environment'], $this->installation( $issuer ) );
		$rejected = $flags['previous_rejection'] ?? null;

		$previous_timeout = (string) $this->db->value( 'SELECT @@SESSION.innodb_lock_wait_timeout' );
		$this->db->execute( 'SET SESSION innodb_lock_wait_timeout = 10' );
		$this->db->begin();
		try {
			$head = $chains->lock( $chain_id );
			$this->preflight( $head, $now );

			$quota  = Money::zero();
			$amount = Money::zero();
			foreach ( $fields['breakdown'] as $line ) {
				$quota  = $quota->plus( $line->total_quota() );
				$amount = $amount->plus( $line->base )->plus( $line->total_quota() );
			}
			$record    = new AltaRecord(
				...array_merge(
					$fields,
					array(
						'quota_total'        => $quota,
						'amount_total'       => $amount,
						'chain'              => $this->link( $head, $tz ),
						'software'           => $this->software_for( $issuer, (string) $invoice['environment'] ),
						'generated_at'       => $now,
						'correction'         => true,
						'previous_rejection' => $rejected,
					)
				)
			);
			$generated = $this->factory->alta( $record, $now );
			$result    = $this->append_record( $head, $invoice_id, (string) $invoice['snapshot_hash'], $generated, $now, $original['id'], (string) $invoice['num_serie_factura'], 'S', $rejected?->value, null, $issuer );
			$queue     = new QueueRepository( $this->db );
			foreach ( $altas as $old ) {
				$queue->supersede( (int) $old['id'] );
			}
			$this->db->commit();
		} catch ( \Throwable $e ) {
			$this->db->rollback();
			throw $e;
		} finally {
			// AUDITORIA L4: the rest of the WordPress request keeps its own timeout.
			$this->db->execute( 'SET SESSION innodb_lock_wait_timeout = ' . max( 1, (int) $previous_timeout ) );
		}

		$this->mark->raise( $result->chain_id, $result->seq, $result->hash );
		return $result;
	}

	/**
	 * A subsanación cannot change amounts, type, identifiers or references. The recipient (NIF and
	 * name) can change only while the invoice is not at the AEAT ($recipient_free; 0.2.8).
	 *
	 * @param array<string, mixed> $a              Original fields.
	 * @param array<string, mixed> $b              Corrected fields.
	 * @param bool                 $recipient_free Whether the recipient may change.
	 * @throws IssuingException When something that defines the invoice changed.
	 */
	private static function assert_same_invoice( array $a, array $b, bool $recipient_free = false ): void {
		$key = static function ( array $f ) use ( $recipient_free ): string {
			$lines = array_map( static fn( $l ): string => implode( '|', array( $l->tax->value, $l->rate?->hundredths(), $l->base->cents(), $l->quota?->cents(), $l->re_rate?->hundredths(), $l->re_quota?->cents() ) ), $f['breakdown'] );
			// AUDITORIA-0.2.8 A-1: with the invoice at the AEAT the whole recipient (identification and
			// name, art. 6.1.d RD 1619/2012) is fixed: changing it needs a corrective invoice.
			$ids  = $recipient_free ? array( count( $f['recipients'] ) ) : array_map( static fn( $p ): string => (string) ( $p->nif ?? $p->other_id?->id ) . '|' . $p->name, $f['recipients'] );
			$refs = array_map( static fn( $i ): string => $i->num_serie, array_merge( $f['rectified'], $f['substituted'] ) );
			return self::json( array( $f['id']->num_serie, $f['id']->issue_date_string(), $f['type']->value, $f['rectification_type']?->value, $lines, $ids, $refs ) );
		};
		if ( $key( $a ) !== $key( $b ) ) {
			throw new IssuingException( IssuingException::NOT_ALLOWED, 'This change alters the invoice: issue a corrective invoice instead of a subsanación.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}
	}

	/**
	 * AUDITORIA-FINAL F-1 and F-5: a corrective invoice by differences can never correct more than
	 * what is left of the invoices it corrects. Checked with the chain locked, so two corrective
	 * invoices of the same invoice (two clicks, a click and a refund) cannot both pass: the second
	 * one sees the first. The reads here are the first consistent reads of the transaction, taken
	 * after the lock.
	 *
	 * @param InvoiceDraft $d Draft.
	 * @throws IssuingException When it exceeds the balance.
	 */
	private function assert_within_balance( InvoiceDraft $d ): void {
		if ( RectificationType::DIFFERENCES !== $d->rectification_type || ! $d->rectified ) {
			return;
		}
		$amount = 0;
		foreach ( $d->breakdown as $line ) {
			$amount += $line->base->plus( $line->total_quota() )->cents();
		}
		if ( $amount >= 0 ) {
			return; // An increase never exceeds anything.
		}
		$p       = $this->db->prefix();
		$query   = new \Factova\Persistence\RectificationQuery( $this->db );
		$balance = 0;
		foreach ( $d->rectified as $id ) {
			$row = $this->db->row(
				"SELECT * FROM {$p}factova_invoices WHERE issuer_id = %d AND environment = %s AND num_serie_factura = %s",
				array( $d->issuer->id, $d->environment->value, $id->num_serie )
			);
			if ( null === $row || (int) $row['importe_total'] <= 0 ) {
				return; // Not ours, or not a positive invoice: nothing to compare with.
			}
			$balance += \Factova\Persistence\RectificationQuery::balance( (int) $row['importe_total'], $query->of( array( $row ) )[ (int) $row['id'] ] ?? array() )['balance'];
		}
		if ( $balance + $amount < 0 ) {
			throw new IssuingException( IssuingException::EXCEEDS_BALANCE, sprintf( 'The corrective invoice (%d) exceeds what is left of the invoice (%d).', $amount, $balance ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}
	}

	/**
	 * One attempt of issue().
	 *
	 * @param InvoiceDraft $d Draft.
	 * @throws IssuingException When the order already has its invoice.
	 * @throws \Throwable       Anything else, after the rollback.
	 */
	private function issue_once( InvoiceDraft $d ): IssueResult {
		// Whatever chose the series (settings, a resolver, a filter), it must not be able to collide.
		if ( ! SeriesPolicy::valid( $d->series->code, $d->series->format ) ) {
			throw new IssuingException( IssuingException::SERIES_INVALID, 'Invalid series ' . $d->series->code . ' / ' . $d->series->format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}
		$tz       = $d->issuer->tz();
		$now      = $this->clock->now( $tz );
		$year     = (int) $now->format( 'Y' );
		$chains   = new ChainRepository( $this->db );
		$series   = new SeriesCounter( $this->db );
		$invoices = new InvoiceRepository( $this->db );

		// Prepared outside the transaction: the locks are always on existing rows.
		$chain_id  = $chains->ensure( $d->issuer->id, $d->environment->value, $this->installation( $d->issuer ) );
		$series_id = $series->ensure( $d->issuer->id, $d->environment->value, $d->series->code, $d->series->kind, $year, $d->series->format );

		$previous_timeout = (string) $this->db->value( 'SELECT @@SESSION.innodb_lock_wait_timeout' );
		$this->db->execute( 'SET SESSION innodb_lock_wait_timeout = 10' );
		$this->db->begin();
		try {
			$head = $chains->lock( $chain_id );
			$row  = $series->lock( $series_id );
			// AUDITORIA L4: the generation time is taken once the locks are held, so it never goes
			// behind the previous record; a change of year meanwhile retries with the new series.
			$now = $this->clock->now( $tz );
			if ( (int) $now->format( 'Y' ) !== $year ) {
				throw new IssuingException( IssuingException::RETRY_LATER, 'The year changed while waiting for the lock.' );
			}
			$this->preflight( $head, $now );
			$this->assert_within_balance( $d );

			$num_serie = SeriesRef::render_format( (string) $row['format'], $d->environment, $year, (int) $row['next_number'] );
			$id        = new InvoiceId( $d->issuer->nif, $num_serie, $now->setTime( 0, 0 ) );

			$quota  = Money::zero();
			$amount = Money::zero();
			foreach ( $d->breakdown as $line ) {
				$quota  = $quota->plus( $line->total_quota() );
				$amount = $amount->plus( $line->base )->plus( $line->total_quota() );
			}
			$operation_date = ( null !== $d->operation_date && $d->operation_date->format( 'Y-m-d' ) !== $now->format( 'Y-m-d' ) ) ? $d->operation_date : null;

			$record    = new AltaRecord(
				id: $id,
				issuer_name: $d->issuer->name,
				type: $d->type,
				description: $d->description,
				breakdown: $d->breakdown,
				quota_total: $quota,
				amount_total: $amount,
				chain: $this->link( $head, $tz ),
				software: $this->software_for( $d->issuer, $d->environment->value ),
				generated_at: $now,
				recipients: $d->recipients,
				external_ref: $d->external_ref,
				rectification_type: $d->rectification_type,
				rectified: $d->rectified,
				substituted: $d->substituted,
				rectified_amounts: $d->rectified_amounts,
				operation_date: $operation_date
			);
			$generated = $this->factory->alta( $record, $now );

			list( $invoice_id, $snapshot ) = $invoices->insert(
				array(
					'uuid'               => self::uuid4(),
					'issuer_id'          => $d->issuer->id,
					'environment'        => $d->environment->value,
					'series_id'          => $series_id,
					'num_serie_factura'  => $num_serie,
					'issue_date'         => $id->issue_date_string(),
					'operation_date'     => null === $operation_date ? null : Format::date( $operation_date ),
					'invoice_type'       => $d->type->value,
					'rectification_type' => $d->rectification_type?->value,
					'source'             => $d->source,
					'order_id'           => $d->order_id,
					'refund_id'          => $d->refund_id,
					'order_original_key' => $d->original_key(),
					'recipient'          => $d->recipients ? self::json( array_map( array( self::class, 'party_array' ), $d->recipients ) ) : null,
					'line_items'         => self::json( $d->line_items ),
					'totals'             => self::json(
						array(
							'cuota_total'   => Format::amount( $quota ),
							'importe_total' => Format::amount( $amount ),
						)
					),
					'refs'               => ( $d->rectified || $d->substituted ) ? self::json(
						array(
							'rectified'   => array_map( array( self::class, 'id_array' ), $d->rectified ),
							'substituted' => array_map( array( self::class, 'id_array' ), $d->substituted ),
						)
					) : null,
					'currency'           => $d->currency,
					'cuota_total'        => $quota->cents(),
					'importe_total'      => $amount->cents(),
					'issuer_data'        => $this->issuer_snapshot( $d->issuer ),
					'recipient_address'  => $d->recipients && $d->recipient_address ? self::json( $d->recipient_address ) : null,
					'created_at_gmt'     => gmdate( 'Y-m-d H:i:s', $now->getTimestamp() ),
					'created_by'         => $d->created_by,
				)
			);
			foreach ( $d->breakdown as $i => $line ) {
				$invoices->insert_tax(
					array(
						'invoice_id'    => $invoice_id,
						'impuesto'      => $line->tax->value,
						'clave_regimen' => $line->regime?->value,
						'calificacion'  => $line->qualification?->value,
						'exencion'      => $line->exemption?->value,
						'tipo'          => null === $line->rate ? null : Format::rate( $line->rate ),
						'base'          => $line->base->cents(),
						'cuota'         => $line->quota?->cents(),
						'tipo_re'       => null === $line->re_rate ? null : Format::rate( $line->re_rate ),
						'cuota_re'      => $line->re_quota?->cents(),
						'wc_rate_id'    => $d->wc_rate_ids[ $i ] ?? null,
					)
				);
			}

			$result = $this->append_record( $head, $invoice_id, $snapshot, $generated, $now, $id, $num_serie, null, null, null, $d->issuer );
			$series->advance( $series_id );
			$this->db->commit();
		} catch ( \Throwable $e ) {
			$this->db->rollback();
			if ( $e instanceof DbException && $e->is_duplicate() && $d->is_order_original && null !== $d->order_id ) {
				$existing = $invoices->find_original_for_order( $d->order_id, $d->environment->value );
				// AUDITORIA B2: only an invoice that really exists means "already issued".
				if ( null !== $existing ) {
					throw new IssuingException( IssuingException::ALREADY_ISSUED, 'The order already has its invoice.', (int) $existing['id'], $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
				}
			}
			if ( $e instanceof DbException && $e->is_duplicate() ) {
				throw new IssuingException( IssuingException::DUPLICATE_NUMBER, 'Duplicate key while inserting the invoice: ' . $e->getMessage(), 0, $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
			}
			throw $e;
		} finally {
			// AUDITORIA L4: the rest of the WordPress request keeps its own timeout.
			$this->db->execute( 'SET SESSION innodb_lock_wait_timeout = ' . max( 1, (int) $previous_timeout ) );
		}

		$this->mark->raise( $result->chain_id, $result->seq, $result->hash );
		return $result;
	}

	/**
	 * One attempt of cancel().
	 *
	 * @param IssuerProfile $issuer             Obligado.
	 * @param int           $invoice_id         Invoice.
	 * @param bool          $without_prior      SinRegistroPrevio.
	 * @param bool          $previous_rejection RechazoPrevio.
	 * @param string|null   $external_ref       RefExterna.
	 * @throws IssuingException When the invoice does not exist or belongs to another issuer.
	 * @throws \Throwable       Anything else, after the rollback.
	 */
	private function cancel_once( IssuerProfile $issuer, int $invoice_id, bool $without_prior, bool $previous_rejection, ?string $external_ref ): IssueResult {
		$invoice = ( new InvoiceRepository( $this->db ) )->find( $invoice_id );
		if ( null === $invoice || (int) $invoice['issuer_id'] !== $issuer->id ) {
			throw new IssuingException( IssuingException::NOT_FOUND, 'Invoice not found for this issuer.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}
		$tz       = $issuer->tz();
		$now      = $this->clock->now( $tz );
		$chains   = new ChainRepository( $this->db );
		$chain_id = $chains->ensure( $issuer->id, (string) $invoice['environment'], $this->installation( $issuer ) );

		$previous_timeout = (string) $this->db->value( 'SELECT @@SESSION.innodb_lock_wait_timeout' );
		$this->db->execute( 'SET SESSION innodb_lock_wait_timeout = 10' );
		$this->db->begin();
		try {
			$head = $chains->lock( $chain_id );
			$this->preflight( $head, $now );

			$cancelled = new InvoiceId( $issuer->nif, (string) $invoice['num_serie_factura'], self::date( (string) $invoice['issue_date'], $tz ) );
			$record    = new AnulacionRecord( $cancelled, $this->link( $head, $tz ), $this->software_for( $issuer, (string) $invoice['environment'] ), $now, $external_ref, $without_prior, $previous_rejection );
			$generated = $this->factory->anulacion( $record, $now );

			$result = $this->append_record(
				$head,
				$invoice_id,
				(string) $invoice['snapshot_hash'],
				$generated,
				$now,
				$cancelled,
				(string) $invoice['num_serie_factura'],
				null,
				$previous_rejection ? 'S' : null,
				$without_prior ? 'S' : null,
				$issuer
			);
			$this->db->commit();
		} catch ( \Throwable $e ) {
			$this->db->rollback();
			throw $e;
		} finally {
			// AUDITORIA L4: the rest of the WordPress request keeps its own timeout.
			$this->db->execute( 'SET SESSION innodb_lock_wait_timeout = ' . max( 1, (int) $previous_timeout ) );
		}

		$this->mark->raise( $result->chain_id, $result->seq, $result->hash );
		return $result;
	}

	/**
	 * Checks before generating a record, with the head locked: high-water mark, tail of the chain
	 * and clock.
	 *
	 * @param array<string, string|null> $head Locked head.
	 * @param \DateTimeImmutable         $now  Now.
	 * @throws IssuingException When issuing must stop.
	 */
	private function preflight( array $head, \DateTimeImmutable $now ): void {
		$mark = $this->mark->read( (int) $head['id'] );
		if ( null !== $mark && ( ! $mark['valid'] || $mark['seq'] > (int) $head['last_seq'] ) ) {
			throw new IssuingException( IssuingException::RESTORED_BACKUP, 'The database is behind the high-water mark: it looks restored from an older backup.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}

		$problem = ( new ChainVerifier( $this->db, $this->mac ) )->verify_tail( $head );
		if ( null !== $problem ) {
			throw new IssuingException( IssuingException::CHAIN_INTEGRITY, 'Chain integrity check failed: ' . $problem ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}

		if ( null !== $head['last_generated_at'] && '' !== $head['last_generated_at'] ) {
			$last = new \DateTimeImmutable( (string) $head['last_generated_at'] );
			if ( $last->getTimestamp() > $now->getTimestamp() + self::CLOCK_TOLERANCE ) {
				throw new IssuingException( IssuingException::CLOCK_BEHIND, 'The server clock is behind the last record by more than one minute.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
			}
		}
	}

	/**
	 * Inserts the record and its queue row and moves the head (inside the transaction).
	 *
	 * @param array<string, string|null> $head               Locked head.
	 * @param int                        $invoice_id         Invoice.
	 * @param string                     $snapshot           Invoice snapshot hash.
	 * @param GeneratedRecord            $generated          Generated record.
	 * @param \DateTimeImmutable         $now                Now.
	 * @param InvoiceId                  $id                 IDFactura of the record.
	 * @param string                     $num_serie          NumSerieFactura.
	 * @param string|null                $subsanacion        Subsanacion flag.
	 * @param string|null                $rechazo_previo     RechazoPrevio flag.
	 * @param string|null                $sin_registro_previo SinRegistroPrevio flag.
	 * @param IssuerProfile              $issuer             Obligado.
	 */
	private function append_record( array $head, int $invoice_id, string $snapshot, GeneratedRecord $generated, \DateTimeImmutable $now, InvoiceId $id, string $num_serie, ?string $subsanacion, ?string $rechazo_previo, ?string $sin_registro_previo, IssuerProfile $issuer ): IssueResult {
		$records  = new RecordRepository( $this->db );
		$chain_id = (int) $head['id'];
		$seq      = (int) $head['last_seq'] + 1;
		$previous = null === $head['last_record_id'] ? null : $records->find( (int) $head['last_record_id'] );
		$prev_mac = null === $previous ? '' : (string) $previous['integrity_mac'];
		$software = $this->software_for( $issuer, (string) ( $head['environment'] ?? '' ) );

		$record_id = $records->insert(
			array(
				'chain_id'            => $chain_id,
				'seq'                 => $seq,
				'invoice_id'          => $invoice_id,
				'kind'                => $generated->kind,
				'subsanacion'         => $subsanacion,
				'rechazo_previo'      => $rechazo_previo,
				'sin_registro_previo' => $sin_registro_previo,
				'generated_at'        => Format::date_time( $now ),
				'prev_hash'           => '' === (string) $head['last_hash'] ? null : (string) $head['last_hash'],
				'hash'                => $generated->hash,
				'hash_input'          => $generated->hash_input,
				'record_xml'          => $generated->xml,
				'xsd_version'         => $generated->xsd_version,
				'software_version'    => $software->version,
				'installation_number' => (string) $head['installation_number'],
				'integrity_mac'       => $this->mac->record( $prev_mac, $snapshot, $generated->hash_input, $generated->xml ),
				'created_at_gmt'      => gmdate( 'Y-m-d H:i:s', $now->getTimestamp() ),
			)
		);
		( new QueueRepository( $this->db ) )->enqueue( $record_id, $chain_id, gmdate( 'Y-m-d H:i:s', $now->getTimestamp() ) );
		( new ChainRepository( $this->db ) )->advance( $chain_id, $seq, $record_id, $generated->hash, Format::date_time( $now ), self::json( self::id_array( $id ) ) );

		return new IssueResult( $invoice_id, $record_id, $chain_id, $seq, $num_serie, $generated->hash, $generated->kind );
	}

	/**
	 * Chain link from the locked head.
	 *
	 * @param array<string, string|null> $head Head.
	 * @param \DateTimeZone              $tz   Time zone.
	 */
	private function link( array $head, \DateTimeZone $tz ): ChainLink {
		if ( 0 === (int) $head['last_seq'] ) {
			return ChainLink::first();
		}
		$last = json_decode( (string) $head['last_id_factura'], true );
		return ChainLink::after(
			new InvoiceId( (string) ( $last['nif'] ?? '' ), (string) ( $last['num'] ?? '' ), self::date( (string) ( $last['date'] ?? '' ), $tz ) ),
			(string) $head['last_hash']
		);
	}

	/**
	 * Runs an attempt, retrying deadlocks and lock wait timeouts.
	 *
	 * @param callable(): IssueResult $attempt Attempt.
	 * @throws IssuingException When the retries are exhausted (the caller schedules a later retry).
	 * @throws DbException      On a non-retryable database error.
	 */
	private function with_retries( callable $attempt ): IssueResult {
		for ( $i = 1; ; $i++ ) {
			try {
				return $attempt();
			} catch ( DbException $e ) {
				if ( ! $e->is_retryable() ) {
					throw $e;
				}
				if ( $i >= self::MAX_ATTEMPTS ) {
					throw new IssuingException( IssuingException::RETRY_LATER, 'Database busy; the invoice will be issued in a retry.', 0, $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
				}
				usleep( random_int( 50000, 250000 ) );
			}
		}
	}

	/**
	 * DD-MM-AAAA to a date at midnight in the time zone.
	 *
	 * @param string        $date Date.
	 * @param \DateTimeZone $tz   Time zone.
	 * @throws IssuingException When the stored date is invalid.
	 */
	private static function date( string $date, \DateTimeZone $tz ): \DateTimeImmutable {
		$parsed = \DateTimeImmutable::createFromFormat( '!d-m-Y', $date, $tz );
		if ( false === $parsed ) {
			throw new IssuingException( IssuingException::CHAIN_INTEGRITY, 'Invalid stored date.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}
		return $parsed;
	}

	/**
	 * IDFactura as an array.
	 *
	 * @param InvoiceId $id Id.
	 * @return array{nif: string, num: string, date: string}
	 */
	public static function id_array( InvoiceId $id ): array {
		return array(
			'nif'  => $id->issuer_nif,
			'num'  => $id->num_serie,
			'date' => $id->issue_date_string(),
		);
	}

	/**
	 * Party as an array.
	 *
	 * @param Party $party Party.
	 * @return array<string, string|null>
	 */
	public static function party_array( Party $party ): array {
		return array(
			'name'    => $party->name,
			'nif'     => $party->nif,
			'id_type' => $party->other_id?->id_type->value,
			'id'      => $party->other_id?->id,
			'country' => $party->other_id?->country,
		);
	}

	/**
	 * Issuer data frozen with the invoice (0.2.8): NIF and name as they go in the record and the
	 * postal address of `factova_issuers` at this moment, so changing the address later never alters
	 * the PDF of an invoice already issued. A plain read inside the transaction (no hook).
	 *
	 * @param IssuerProfile $issuer Issuer.
	 */
	private function issuer_snapshot( IssuerProfile $issuer ): string {
		$row = ( new IssuerRepository( $this->db ) )->find( $issuer->id );
		return self::json(
			array(
				'nif'     => $issuer->nif,
				'name'    => $issuer->name,
				'address' => IssuerAddress::decode( null === $row ? '' : (string) ( $row['address'] ?? '' ) ),
			)
		);
	}

	/**
	 * JSON.
	 *
	 * @param mixed $data Data.
	 */
	private static function json( mixed $data ): string {
		return (string) json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Also used without WordPress.
	}

	/**
	 * UUID v4.
	 */
	private static function uuid4(): string {
		$b    = random_bytes( 16 );
		$b[6] = chr( ord( $b[6] ) & 0x0f | 0x40 );
		$b[8] = chr( ord( $b[8] ) & 0x3f | 0x80 );
		return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $b ), 4 ) );
	}
}
