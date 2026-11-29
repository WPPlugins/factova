<?php
/**
 * Forms of the admin app that create records: manual invoice, F3, corrective invoices and correction.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Admin;

use Factova\Core\Settings;
use Factova\Fiscal\Codes\Exemption;
use Factova\Fiscal\Codes\InvoiceType;
use Factova\Fiscal\Codes\Qualification;
use Factova\Fiscal\Codes\RectificationType;
use Factova\Fiscal\Codes\RegimeKey;
use Factova\Fiscal\Codes\Tax;
use Factova\Fiscal\FiscalException;
use Factova\Fiscal\Money;
use Factova\Fiscal\Rate;
use Factova\Fiscal\RecordRejectedException;
use Factova\Fiscal\Records\BreakdownLine;
use Factova\Fiscal\Records\Party;
use Factova\Fiscal\TaxId\Validator;
use Factova\Integrity\EventLog;
use Factova\Issuing\IssueResult;
use Factova\Issuing\IssuerProfile;
use Factova\Issuing\IssuingException;
use Factova\Issuing\IssuingService;
use Factova\Orders\HoldReason;
use Factova\Orders\ManualInvoiceBuilder;
use Factova\Orders\SeriesResolverInterface;
use Factova\Persistence\Connection;
use Factova\Persistence\InvoiceRepository;
use Factova\Persistence\IssuerRepository;
use Factova\Setup\IssuerAddress;

defined( 'ABSPATH' ) || exit;

/**
 * Validates the input of the forms and calls the services of L6 (ARCHITECTURE § 7.1, row 57 of
 * § 13.6). Every operation creates a record that can never be undone, so each one needs a typed
 * confirmation: the number of the invoice concerned or, for a new manual invoice, its total.
 *
 * Errors are `\InvalidArgumentException` with a code that `Rest\ErrorMessages` translates.
 *
 * @since 0.6.0
 */
final class InvoiceForms {

	/**
	 * Constructor.
	 *
	 * @param Connection              $db      Connection.
	 * @param IssuingService          $service Issuing service.
	 * @param ManualInvoiceBuilder    $manual  Manual invoices.
	 * @param SeriesResolverInterface $series  Series.
	 * @param EventLog                $log     Event log.
	 */
	public function __construct(
		private Connection $db,
		private IssuingService $service,
		private ManualInvoiceBuilder $manual,
		private SeriesResolverInterface $series,
		private EventLog $log
	) {
	}

	/**
	 * Manual invoice (F1 with recipient, F2 without).
	 *
	 * @param array<string, mixed> $in      lines[{description, quantity, unit_cents, rate_id}], recipient{name, tax_id, country}|null, description, confirm_total (cents).
	 * @param int                  $user_id User.
	 * @throws \InvalidArgumentException When the input is not valid.
	 */
	public function manual( array $in, int $user_id ): IssueResult {
		$lines = array();
		foreach ( (array) ( $in['lines'] ?? array() ) as $line ) {
			$line        = (array) $line;
			$description = trim( sanitize_text_field( (string) ( $line['description'] ?? '' ) ) );
			$quantity    = (float) ( $line['quantity'] ?? 0 );
			$unit        = (int) ( $line['unit_cents'] ?? 0 );
			if ( '' === $description || $quantity <= 0 || $unit <= 0 || (int) ( $line['rate_id'] ?? 0 ) <= 0 ) {
				throw new \InvalidArgumentException( 'invalid_lines' );
			}
			$lines[] = array(
				'description' => mb_substr( $description, 0, 200 ),
				'quantity'    => $quantity,
				'unit_cents'  => $unit,
				'rate_id'     => (int) $line['rate_id'],
			);
		}
		if ( ! $lines || count( $lines ) > 50 ) {
			throw new \InvalidArgumentException( 'invalid_lines' );
		}
		$recipient = null;
		if ( ! empty( $in['recipient']['tax_id'] ) || ! empty( $in['recipient']['name'] ) ) {
			$this->party( (array) $in['recipient'] );
			$recipient = array(
				'name'    => trim( sanitize_text_field( (string) $in['recipient']['name'] ) ),
				'tax_id'  => Validator::normalize( (string) $in['recipient']['tax_id'] ),
				'country' => strtoupper( sanitize_key( (string) ( $in['recipient']['country'] ?? 'ES' ) ) ),
			);
		}
		$issuer = $this->issuer( isset( $in['issuer_id'] ) ? (int) $in['issuer_id'] : null );
		// H-1: a new invoice only with an issuer that may issue new invoices now (main NIF, or an
		// additional one allowed by an extension through `factova_issuer_can_issue_new`).
		if ( ! \Factova\Issuing\NewInvoicePolicy::allows( $this->db, $issuer->id ) ) {
			throw new \InvalidArgumentException( 'issuer_not_allowed' );
		}
		$draft = $this->manual->build( $issuer, $lines, $recipient, $this->description( $in ), $user_id );
		if ( $draft instanceof HoldReason ) {
			throw new \InvalidArgumentException( esc_html( $draft->code ) ); // Hold reason code, mapped by ErrorMessages.
		}
		// 0.2.8 (PRUEBAS-PREPORTAL B-2): the address of the customer of a complete invoice (art. 6.1.e).
		$address = null === $recipient ? array() : self::recipient_address( $in, (string) $recipient['country'] );
		if ( $address ) {
			$draft = $draft->with_recipient_address( $address );
		}
		$total = 0;
		foreach ( $draft->breakdown as $line ) {
			$total += $line->base->cents() + ( $line->quota?->cents() ?? 0 ) + ( $line->re_quota?->cents() ?? 0 );
		}
		if ( (int) ( $in['confirm_total'] ?? -1 ) !== $total ) {
			throw new \InvalidArgumentException( 'confirm_total' );
		}
		return $this->run( 'form_manual', array(), fn(): IssueResult => $this->service->issue_manual( $draft ), $user_id );
	}

	/**
	 * F3 replacing simplified invoices.
	 *
	 * @param array<string, mixed> $in      invoice_ids[], recipient{name, tax_id, country}, description, confirm_number (of the first F2).
	 * @param int                  $user_id User.
	 * @throws \InvalidArgumentException When the input is not valid.
	 */
	public function substitute( array $in, int $user_id ): IssueResult {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', (array) ( $in['invoice_ids'] ?? array() ) ) ) ) );
		if ( ! $ids ) {
			throw new \InvalidArgumentException( 'choose_invoices' );
		}
		$first = $this->invoice( $ids[0] );
		$this->confirm( $in, (string) $first['num_serie_factura'] );
		$party = $this->party( (array) ( $in['recipient'] ?? array() ) );
		// The F3 is issued by the obligado of the simplified invoices it replaces; all must share it.
		foreach ( $ids as $f2 ) {
			if ( (int) $this->invoice( $f2 )['issuer_id'] !== (int) $first['issuer_id'] ) {
				throw new \InvalidArgumentException( 'mixed_issuers' );
			}
		}
		$issuer = $this->issuer( (int) $first['issuer_id'], false );
		return $this->run(
			'form_substitution',
			array( 'invoices' => $ids ),
			fn(): IssueResult => $this->service->substitute_simplified( $issuer, $ids, $party, $this->series->for_type( InvoiceType::F3, $issuer ), $this->description( $in ), self::recipient_address( $in, null === $party->nif ? (string) ( $party->other_id?->country ?? '' ) : 'ES' ) ),
			$user_id
		);
	}

	/**
	 * Corrective invoice of an invoice: by differences (amounts = the difference) or by substitution
	 * (amounts = the whole corrected invoice).
	 *
	 * @param int                  $id      Original invoice.
	 * @param array<string, mixed> $in      type (R1-R5), mode (I|S), reason, lines{tax_line_id: base_cents}, confirm_number.
	 * @param int                  $user_id User.
	 * @throws \InvalidArgumentException When the input is not valid.
	 */
	public function rectify( int $id, array $in, int $user_id ): IssueResult {
		$original = $this->invoice( $id );
		$this->confirm( $in, (string) $original['num_serie_factura'] );
		$type = InvoiceType::tryFrom( (string) ( $in['type'] ?? '' ) );
		$mode = RectificationType::tryFrom( (string) ( $in['mode'] ?? '' ) );
		if ( null === $type || ! $type->is_rectificative() || null === $mode ) {
			throw new \InvalidArgumentException( 'invalid_type' );
		}
		$reason = trim( sanitize_textarea_field( (string) ( $in['reason'] ?? '' ) ) );
		if ( '' === $reason ) {
			throw new \InvalidArgumentException( 'reason_required' );
		}
		$breakdown = array();
		$changed   = false;
		$bases     = (array) ( $in['lines'] ?? array() );
		foreach ( ( new InvoiceRepository( $this->db ) )->taxes( $id ) as $row ) {
			$base = (int) ( $bases[ (int) $row['id'] ] ?? ( RectificationType::SUBSTITUTION === $mode ? (int) $row['base'] : 0 ) );
			if ( 0 === $base && RectificationType::DIFFERENCES === $mode ) {
				continue;
			}
			$changed     = $changed || $base !== (int) $row['base'] || RectificationType::DIFFERENCES === $mode;
			$breakdown[] = self::line( $row, $base );
		}
		if ( ! $breakdown || ! $changed ) {
			throw new \InvalidArgumentException( 'no_amounts' );
		}
		$issuer = $this->issuer( (int) $original['issuer_id'], false );
		return $this->run(
			'form_rectification',
			array(
				'invoice_id' => $id,
				'type'       => $type->value,
				'mode'       => $mode->value,
				'reason'     => $reason,
			),
			fn(): IssueResult => $this->service->rectify( $issuer, $id, $type, $mode, $breakdown, mb_substr( $reason, 0, 500 ), $this->series->for_type( $type, $issuer ) ),
			$user_id
		);
	}

	/**
	 * Subsanación: only data that do not change the invoice (description, regime key and
	 * qualification or exemption of each line) and, while the invoice is not at the AEAT because its
	 * alta was rejected, the recipient's NIF and name (0.2.8). The Issuer refuses anything else.
	 *
	 * @param int                  $id      Invoice.
	 * @param array<string, mixed> $in      description, lines[index]{clave_regimen, calificacion|exencion}, recipient{name, tax_id, country}, confirm_number.
	 * @param int                  $user_id User.
	 * @throws \InvalidArgumentException When the input is not valid.
	 */
	public function correct( int $id, array $in, int $user_id ): IssueResult {
		$invoice = $this->invoice( $id );
		$this->confirm( $in, (string) $invoice['num_serie_factura'] );
		$description = isset( $in['description'] ) ? trim( sanitize_text_field( (string) $in['description'] ) ) : '';
		$changes     = (array) ( $in['lines'] ?? array() );
		// 0.2.8 (PRUEBAS-PREPORTAL F-2): the recipient (NIF and name, e.g. after the error 1239), only
		// while the invoice is not at the AEAT: the Issuer refuses any change of the recipient otherwise.
		$recipient = is_array( $in['recipient'] ?? null ) && '' !== trim( self::text( $in['recipient']['tax_id'] ?? '' ) ) ? $this->party( (array) $in['recipient'] ) : null;
		$change    = static function ( array $fields ) use ( $description, $changes, $recipient ): array {
			if ( '' !== $description ) {
				$fields['description'] = mb_substr( $description, 0, 500 );
			}
			if ( null !== $recipient && 1 === count( $fields['recipients'] ) ) {
				$fields['recipients'] = array( $recipient );
			}
			$lines = array();
			foreach ( $fields['breakdown'] as $i => $line ) {
				$new = (array) ( $changes[ $i ] ?? array() );
				if ( ! $new ) {
					$lines[] = $line;
					continue;
				}
				$regime    = RegimeKey::tryFrom( (string) ( $new['clave_regimen'] ?? '' ) ) ?? $line->regime;
				$exemption = Exemption::tryFrom( (string) ( $new['exencion'] ?? '' ) );
				$q         = null === $exemption ? ( Qualification::tryFrom( (string) ( $new['calificacion'] ?? '' ) ) ?? $line->qualification ) : null;
				$lines[]   = new BreakdownLine( $line->tax, $regime, $q, $exemption, $line->rate, $line->base, $line->quota, $line->re_rate, $line->re_quota );
			}
			$fields['breakdown'] = $lines;
			return $fields;
		};
		$payload   = array( 'invoice_id' => $id );
		// AUDITORIA-0.2.8 M-2: the address of a new customer travels with the event (insert-only), never
		// in factova_invoices; the PDF prints it only for that same customer (CurrentRecipient::address()).
		if ( null !== $recipient && is_array( $in['recipient']['address'] ?? null ) ) {
			$address = IssuerAddress::normalize( (array) $in['recipient']['address'] );
			if ( '' !== implode( '', $address ) ) {
				$payload['recipient_id']      = (string) ( $recipient->nif ?? $recipient->other_id?->id );
				$payload['recipient_address'] = $address + array( 'country' => $recipient->nif ? 'ES' : (string) ( $recipient->other_id?->country ?? '' ) );
			}
		}
		return $this->run( 'form_correction', $payload, fn(): IssueResult => $this->service->correct( $this->issuer( (int) $invoice['issuer_id'], false ), $id, $change ), $user_id );
	}

	/**
	 * Runs a service call and maps its failures to codes.
	 *
	 * @param string               $event   Event type.
	 * @param array<string, mixed> $payload Event payload.
	 * @param callable             $call    Call.
	 * @param int                  $user_id User.
	 * @throws \InvalidArgumentException With the code of the failure.
	 */
	private function run( string $event, array $payload, callable $call, int $user_id ): IssueResult {
		try {
			$result = $call();
		} catch ( IssuingException $e ) {
			// The code of the failure (mapped to a translated text by ErrorMessages), with the cause.
			$failure = new \InvalidArgumentException( esc_html( $e->reason() ), 0, $e );
			throw $failure;
		} catch ( RecordRejectedException | FiscalException $e ) {
			$failure = new \InvalidArgumentException( 'record_rules', 0, $e );
			throw $failure;
		}
		$this->log->append( $event, $payload + array( 'record_id' => $result->record_id ), $user_id );
		return $result;
	}

	/**
	 * Recipient of a form, validated offline.
	 *
	 * @param array<string, mixed> $in name, tax_id, country.
	 * @throws \InvalidArgumentException When it is not valid.
	 */
	private function party( array $in ): Party {
		$name    = trim( sanitize_text_field( self::text( $in['name'] ?? '' ) ) );
		$country = strtoupper( substr( sanitize_key( self::text( $in['country'] ?? 'ES' ) ), 0, 2 ) );
		$result  = ( new Validator() )->validate( self::text( $in['tax_id'] ?? '' ), '' === $country ? 'ES' : $country );
		if ( '' === $name || mb_strlen( $name ) > 120 ) {
			throw new \InvalidArgumentException( 'invalid_recipient' );
		}
		if ( ! $result->is_valid() || ( null === $result->nif() && null === $result->other_id() ) ) {
			throw new \InvalidArgumentException( 'invalid_recipient' );
		}
		return new Party( $name, $result->nif(), $result->other_id() );
	}

	/**
	 * Address of the customer typed in a form (`recipient.address`), or none.
	 *
	 * @param array<string, mixed> $in      Input.
	 * @param string               $country Country of the customer.
	 * @return array<string, string>
	 */
	private static function recipient_address( array $in, string $country ): array {
		$raw = $in['recipient']['address'] ?? null;
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$address = IssuerAddress::normalize( $raw );
		if ( '' === implode( '', $address ) ) {
			return array();
		}
		return $address + array( 'country' => strtoupper( substr( sanitize_key( $country ), 0, 2 ) ) );
	}

	/**
	 * A scalar input as text ('' for arrays and objects; AUDITORIA-0.2.8 B-3).
	 *
	 * @param mixed $value Value.
	 */
	private static function text( mixed $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Typed confirmation.
	 *
	 * @param array<string, mixed> $in       Input.
	 * @param string               $expected Invoice number.
	 * @throws \InvalidArgumentException When it does not match.
	 */
	private function confirm( array $in, string $expected ): void {
		if ( trim( (string) ( $in['confirm_number'] ?? '' ) ) !== $expected ) {
			throw new \InvalidArgumentException( 'confirm_number' );
		}
	}

	/**
	 * An invoice of the current environment.
	 *
	 * @param int $id Id.
	 * @return array<string, string|null>
	 * @throws \InvalidArgumentException When not found.
	 */
	private function invoice( int $id ): array {
		$row = ( new InvoiceRepository( $this->db ) )->find( $id );
		if ( null === $row || (string) Settings::get( 'environment' ) !== (string) $row['environment'] ) {
			throw new \InvalidArgumentException( 'not_found' );
		}
		return $row;
	}

	/**
	 * An issuer: the given one (a selector, or the issuer of an invoice) or the primary one.
	 *
	 * @param int|null $issuer_id   Issuer id (null: primary).
	 * @param bool     $active_only Only active issuers (new invoices); corrections use the invoice's issuer as it is.
	 * @throws \InvalidArgumentException When there is none.
	 */
	private function issuer( ?int $issuer_id = null, bool $active_only = true ): IssuerProfile {
		$repo = new IssuerRepository( $this->db );
		$row  = null === $issuer_id || $issuer_id <= 0 ? $repo->first_active() : $repo->find( $issuer_id );
		if ( null === $row || ( $active_only && 'active' !== (string) ( $row['status'] ?? 'active' ) ) ) {
			throw new \InvalidArgumentException( 'no_issuer' );
		}
		return IssuerProfile::from_row( $row );
	}

	/**
	 * DescripcionOperacion of a form.
	 *
	 * @param array<string, mixed> $in Input.
	 * @throws \InvalidArgumentException When empty.
	 */
	private function description( array $in ): string {
		$description = trim( sanitize_text_field( (string) ( $in['description'] ?? '' ) ) );
		if ( '' === $description ) {
			throw new \InvalidArgumentException( 'description_required' );
		}
		return mb_substr( $description, 0, 500 );
	}

	/**
	 * Breakdown line with the mapping and rates of an original tax line and a new base; the quota
	 * is base × rate, rounded like every other line of Factova.
	 *
	 * @param array<string, string|null> $row  Original tax line.
	 * @param int                        $base Base (cents).
	 */
	private static function line( array $row, int $base ): BreakdownLine {
		$rate  = static fn( ?string $v ): ?Rate => null === $v ? null : Rate::from_decimal( number_format( (float) $v, 2, '.', '' ) );
		$money = Money::of_cents( $base );
		$tipo  = $rate( $row['tipo'] );
		$re    = $rate( $row['tipo_re'] );
		return new BreakdownLine(
			Tax::from( (string) $row['impuesto'] ),
			null === $row['clave_regimen'] ? null : RegimeKey::from( (string) $row['clave_regimen'] ),
			null === $row['calificacion'] ? null : Qualification::from( (string) $row['calificacion'] ),
			null === $row['exencion'] ? null : Exemption::from( (string) $row['exencion'] ),
			$tipo,
			$money,
			null === $row['cuota'] || null === $tipo ? null : $money->apply_rate( $tipo ),
			$re,
			null === $re ? null : $money->apply_rate( $re )
		);
	}
}
