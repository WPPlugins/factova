<?php
/**
 * Drafts of corrective invoices and F3 built from frozen invoices.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Issuing;

use Factova\Fiscal\Codes\Exemption;
use Factova\Fiscal\Codes\InvoiceType;
use Factova\Fiscal\Codes\Qualification;
use Factova\Fiscal\Codes\RectificationType;
use Factova\Fiscal\Codes\RegimeKey;
use Factova\Fiscal\Codes\Tax;
use Factova\Fiscal\Environment;
use Factova\Fiscal\Money;
use Factova\Fiscal\Rate;
use Factova\Fiscal\Records\BreakdownLine;
use Factova\Fiscal\Records\InvoiceId;
use Factova\Fiscal\Records\Party;
use Factova\Fiscal\Records\RectifiedAmounts;
use Factova\Fiscal\Rules\RefundRules;
use Factova\Fiscal\Xml\AltaRecordReader;
use Factova\Persistence\Connection;
use Factova\Persistence\InvoiceRepository;
use Factova\Persistence\RecordRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Builds drafts from what is frozen in `factova_invoices`, `factova_invoice_taxes` and the stored
 * records, never from the current order (ARCHITECTURE § 4.2-4.4):
 *
 * - rectification(): R1-R4 on F1/F3, R5 on F2; by differences (I) or by substitution (S, with
 *   ImporteRectificacion = the original amounts); within four years (art. 15 RD 1619/2012).
 * - substitution(): F3 replacing one or more F2 of the same issuer and environment, with the
 *   amounts of the F2 net of their R5; an F2 already replaced cannot be replaced again.
 *
 * @since 0.4.0
 */
final class DraftFactory {

	/**
	 * Constructor.
	 *
	 * @param Connection $db Connection.
	 */
	public function __construct( private Connection $db ) {
	}

	/**
	 * Corrective invoice.
	 *
	 * @param IssuerProfile      $issuer      Obligado.
	 * @param int                $original_id Invoice being corrected.
	 * @param InvoiceType        $type        R1-R5.
	 * @param RectificationType  $mode        I (differences) or S (substitution).
	 * @param BreakdownLine[]    $breakdown   Differences (I) or the full corrected amounts (S).
	 * @param string             $description DescripcionOperacion (the reason).
	 * @param SeriesRef          $series      Corrective series.
	 * @param \DateTimeImmutable $now         Now.
	 * @param Party|null         $recipient   Recipient when the original has none (R1-R4 need one).
	 * @param int|null           $refund_id   WooCommerce refund, if any.
	 * @param array<int, mixed>  $line_items  Lines for the PDF.
	 * @throws IssuingException When the correction is not allowed.
	 */
	public function rectification( IssuerProfile $issuer, int $original_id, InvoiceType $type, RectificationType $mode, array $breakdown, string $description, SeriesRef $series, \DateTimeImmutable $now, ?Party $recipient = null, ?int $refund_id = null, array $line_items = array() ): InvoiceDraft {
		$original  = $this->load( $issuer, $original_id );
		$orig_type = InvoiceType::from( (string) $original['invoice_type'] );
		if ( $orig_type->is_rectificative() ) {
			throw new IssuingException( IssuingException::NOT_ALLOWED, 'Correct the original invoice, not a corrective one.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}
		if ( ! $type->is_rectificative() || ( InvoiceType::R5 === $type ) !== ( InvoiceType::F2 === $orig_type ) ) {
			throw new IssuingException( IssuingException::NOT_ALLOWED, 'R5 corrects simplified invoices (F2); R1-R4 correct F1 and F3.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}
		$id = $this->invoice_id( $issuer, $original );
		if ( ! ( new RefundRules() )->within_time_limit( $id->issue_date, $now ) ) {
			throw new IssuingException( IssuingException::TOO_OLD, 'More than four years since the original invoice.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}

		$recipients = array();
		if ( $type->requires_recipient() ) {
			$recipients = null !== $recipient ? array( $recipient ) : $this->stored_recipients( $issuer, $original_id );
		}

		$amounts = null;
		if ( RectificationType::SUBSTITUTION === $mode ) {
			$base  = 0;
			$quota = 0;
			$re    = 0;
			foreach ( ( new InvoiceRepository( $this->db ) )->taxes( $original_id ) as $tax ) {
				$base  += (int) $tax['base'];
				$quota += (int) ( $tax['cuota'] ?? 0 );
				$re    += (int) ( $tax['cuota_re'] ?? 0 );
			}
			$amounts = new RectifiedAmounts( Money::of_cents( $base ), Money::of_cents( $quota ), 0 === $re ? null : Money::of_cents( $re ) );
		}

		return new InvoiceDraft(
			issuer: $issuer,
			environment: Environment::from( (string) $original['environment'] ),
			series: $series,
			type: $type,
			description: $description,
			breakdown: $breakdown,
			recipients: $recipients,
			source: null === $refund_id ? 'rectification' : 'refund',
			line_items: $line_items,
			order_id: null === $original['order_id'] ? null : (int) $original['order_id'],
			refund_id: $refund_id,
			rectification_type: $mode,
			rectified: array( $id ),
			rectified_amounts: $amounts,
			// 0.2.8: the customer's address of the invoice it corrects (same customer).
			recipient_address: $recipients && null === $recipient ? self::stored_address( $original ) : array()
		);
	}

	/**
	 * F3 replacing simplified invoices.
	 *
	 * @param IssuerProfile $issuer      Obligado.
	 * @param int[]         $f2_ids      F2 invoices.
	 * @param Party         $recipient   Recipient with NIF or IDOtro.
	 * @param SeriesRef     $series      Ordinary series.
	 * @param string        $description Description.
	 * @throws IssuingException When an invoice is not a replaceable F2.
	 */
	public function substitution( IssuerProfile $issuer, array $f2_ids, Party $recipient, SeriesRef $series, string $description ): InvoiceDraft {
		if ( ! $f2_ids ) {
			throw new IssuingException( IssuingException::NOT_ALLOWED, 'Choose at least one simplified invoice.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}
		$p        = $this->db->prefix();
		$replaced = array();
		foreach ( $this->db->rows( "SELECT refs FROM {$p}factova_invoices WHERE issuer_id = %d AND invoice_type = %s", array( $issuer->id, InvoiceType::F3->value ) ) as $row ) {
			foreach ( (array) ( json_decode( (string) $row['refs'], true )['substituted'] ?? array() ) as $ref ) {
				$replaced[ (string) $ref['num'] ] = true;
			}
		}

		$ids         = array();
		$groups      = array();
		$environment = null;
		$orders      = array();
		$lines       = array();
		foreach ( array_values( array_unique( array_map( 'intval', $f2_ids ) ) ) as $f2_id ) {
			$f2 = $this->load( $issuer, $f2_id );
			if ( InvoiceType::F2->value !== $f2['invoice_type'] ) {
				throw new IssuingException( IssuingException::NOT_ALLOWED, 'Only simplified invoices (F2) can be replaced by an F3.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
			}
			if ( isset( $replaced[ (string) $f2['num_serie_factura'] ] ) ) {
				throw new IssuingException( IssuingException::NOT_ALLOWED, 'This simplified invoice was already replaced by an F3.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
			}
			if ( null !== $environment && $environment !== $f2['environment'] ) {
				throw new IssuingException( IssuingException::NOT_ALLOWED, 'Invoices of different environments.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
			}
			$environment = (string) $f2['environment'];
			$ids[]       = $this->invoice_id( $issuer, $f2 );
			$orders[]    = $f2['order_id'];
			$lines       = array_merge( $lines, (array) json_decode( (string) $f2['line_items'], true ) );

			// The F2 and its R5, so the F3 shows the current amounts.
			$related = array_merge( array( $f2_id ), $this->r5_of( $issuer, (string) $f2['num_serie_factura'] ) );
			foreach ( $related as $invoice_id ) {
				foreach ( ( new InvoiceRepository( $this->db ) )->taxes( $invoice_id ) as $tax ) {
					$key = implode( '|', array( $tax['impuesto'], $tax['clave_regimen'], $tax['calificacion'], $tax['exencion'], $tax['tipo'], $tax['tipo_re'] ) );
					if ( ! isset( $groups[ $key ] ) ) {
						$groups[ $key ] = array(
							'row'      => $tax,
							'base'     => 0,
							'cuota'    => 0,
							'cuota_re' => 0,
						);
					}
					$groups[ $key ]['base']     += (int) $tax['base'];
					$groups[ $key ]['cuota']    += (int) ( $tax['cuota'] ?? 0 );
					$groups[ $key ]['cuota_re'] += (int) ( $tax['cuota_re'] ?? 0 );
				}
			}
		}

		$breakdown = array();
		foreach ( $groups as $group ) {
			$row         = $group['row'];
			$breakdown[] = new BreakdownLine(
				Tax::from( (string) $row['impuesto'] ),
				null === $row['clave_regimen'] ? null : RegimeKey::from( (string) $row['clave_regimen'] ),
				null === $row['calificacion'] ? null : Qualification::from( (string) $row['calificacion'] ),
				null === $row['exencion'] ? null : Exemption::from( (string) $row['exencion'] ),
				null === $row['tipo'] ? null : Rate::from_decimal( self::decimal( (string) $row['tipo'] ) ),
				Money::of_cents( $group['base'] ),
				null === $row['cuota'] ? null : Money::of_cents( $group['cuota'] ),
				null === $row['tipo_re'] ? null : Rate::from_decimal( self::decimal( (string) $row['tipo_re'] ) ),
				null === $row['cuota_re'] ? null : Money::of_cents( $group['cuota_re'] )
			);
		}

		$orders   = array_values( array_unique( $orders ) );
		$order_id = 1 === count( $orders ) && isset( $orders[0] ) ? (int) $orders[0] : null;
		return new InvoiceDraft(
			issuer: $issuer,
			environment: Environment::from( (string) $environment ),
			series: $series,
			type: InvoiceType::F3,
			description: $description,
			breakdown: $breakdown,
			recipients: array( $recipient ),
			source: 'f3',
			line_items: $lines,
			order_id: $order_id,
			substituted: $ids
		);
	}

	/**
	 * Invoice row of the issuer.
	 *
	 * @param IssuerProfile $issuer Obligado.
	 * @param int           $id     Invoice.
	 * @return array<string, string|null>
	 * @throws IssuingException When not found.
	 */
	private function load( IssuerProfile $issuer, int $id ): array {
		$row = ( new InvoiceRepository( $this->db ) )->find( $id );
		if ( null === $row || (int) $row['issuer_id'] !== $issuer->id ) {
			throw new IssuingException( IssuingException::NOT_FOUND, 'Invoice not found for this issuer.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}
		return $row;
	}

	/**
	 * IDFactura of an invoice row.
	 *
	 * @param IssuerProfile              $issuer Obligado.
	 * @param array<string, string|null> $row    Row.
	 * @throws IssuingException When the stored date is invalid.
	 */
	private function invoice_id( IssuerProfile $issuer, array $row ): InvoiceId {
		$date = \DateTimeImmutable::createFromFormat( '!d-m-Y', (string) $row['issue_date'], $issuer->tz() );
		if ( false === $date ) {
			throw new IssuingException( IssuingException::CHAIN_INTEGRITY, 'Invalid stored date.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Technical message of the pure-PHP core (no WordPress there), escaped where it is shown.
		}
		return new InvoiceId( $issuer->nif, (string) $row['num_serie_factura'], $date );
	}

	/**
	 * Recipients of the last alta record of an invoice.
	 *
	 * @param IssuerProfile $issuer Obligado.
	 * @param int           $id     Invoice.
	 * @return Party[]
	 */
	private function stored_recipients( IssuerProfile $issuer, int $id ): array {
		$altas = array_values( array_filter( ( new RecordRepository( $this->db ) )->for_invoice( $id ), static fn( array $r ): bool => 'alta' === $r['kind'] ) );
		if ( ! $altas ) {
			return array();
		}
		return ( new AltaRecordReader() )->read( (string) $altas[ count( $altas ) - 1 ]['record_xml'], $issuer->tz() )['recipients'];
	}

	/**
	 * Recipient address frozen with an invoice (0.2.8).
	 *
	 * @param array<string, string|null> $invoice Invoice row.
	 * @return array<string, string>
	 */
	private static function stored_address( array $invoice ): array {
		$address = json_decode( (string) ( $invoice['recipient_address'] ?? '' ), true );
		return is_array( $address ) ? array_map( 'strval', $address ) : array();
	}

	/**
	 * R5 invoices that correct an F2.
	 *
	 * @param IssuerProfile $issuer Obligado.
	 * @param string        $num    NumSerieFactura of the F2.
	 * @return int[]
	 */
	private function r5_of( IssuerProfile $issuer, string $num ): array {
		$p   = $this->db->prefix();
		$out = array();
		foreach ( $this->db->rows( "SELECT id, refs FROM {$p}factova_invoices WHERE issuer_id = %d AND invoice_type = %s", array( $issuer->id, InvoiceType::R5->value ) ) as $row ) {
			foreach ( (array) ( json_decode( (string) $row['refs'], true )['rectified'] ?? array() ) as $ref ) {
				if ( (string) $ref['num'] === $num ) {
					$out[] = (int) $row['id'];
				}
			}
		}
		return $out;
	}

	/**
	 * DECIMAL(5,2) from MySQL ("21.00") to a rate string ("21").
	 *
	 * @param string $value Value.
	 */
	private static function decimal( string $value ): string {
		return number_format( (float) $value, 2, '.', '' );
	}
}
