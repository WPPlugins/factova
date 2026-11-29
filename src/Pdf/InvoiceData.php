<?php
/**
 * Frozen data of an invoice for its PDF.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Pdf;

use Factova\Fiscal\Environment;
use Factova\Fiscal\Money;
use Factova\Fiscal\Qr\QrUrl;
use Factova\Fiscal\Records\InvoiceId;
use Factova\Fiscal\Xml\AltaRecordReader;
use Factova\Persistence\Connection;
use Factova\Persistence\InvoiceRepository;
use Factova\Persistence\IssuerRepository;
use Factova\Persistence\QueueRepository;
use Factova\Persistence\RecordRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Everything the PDF prints comes from `factova_invoices`, `factova_invoice_taxes`, the issuer and
 * the last stored alta record, never from the current order (ARCHITECTURE § 6.2). No filter reaches
 * these data: only the presentation can be filtered.
 *
 * The issuer (0.2.8) is the one frozen with the invoice (`issuer_data`: NIF, name and address as they
 * were when it was issued). Invoices issued before 0.2.8 have no snapshot: their NIF and name come
 * from the stored record (frozen too) and their address from `factova_issuers`.
 *
 * @since 0.4.0
 */
final class InvoiceData {

	/**
	 * Constructor.
	 *
	 * @param array<string, string|null>       $invoice     Invoice row.
	 * @param list<array<string, string|null>> $taxes       Tax lines.
	 * @param array<string, string|null>       $issuer      Issuer row.
	 * @param array<string, mixed>             $record      Fields of the last alta (AltaRecordReader).
	 * @param bool                             $cancelled   Whether an anulación exists (not rejected).
	 * @param string                           $qr_url      URL of the QR.
	 * @param array<string, string>            $recipient_address Address of the recipient in force (0.2.8, CurrentRecipient::address()).
	 */
	public function __construct(
		public readonly array $invoice,
		public readonly array $taxes,
		public readonly array $issuer,
		public readonly array $record,
		public readonly bool $cancelled,
		public readonly string $qr_url,
		public readonly array $recipient_address = array()
	) {
	}

	/**
	 * Loads an invoice.
	 *
	 * @param Connection $db Connection.
	 * @param int        $id Invoice id.
	 * @throws \RuntimeException When the invoice or its record is missing.
	 */
	public static function load( Connection $db, int $id ): self {
		$invoices = new InvoiceRepository( $db );
		$invoice  = $invoices->find( $id );
		if ( null === $invoice ) {
			throw new \RuntimeException( 'Invoice not found.' );
		}
		$issuer = ( new IssuerRepository( $db ) )->find( (int) $invoice['issuer_id'] );
		if ( null === $issuer ) {
			throw new \RuntimeException( 'Issuer not found.' );
		}
		$tz        = new \DateTimeZone( 'canarias' === $issuer['tax_territory'] ? 'Atlantic/Canary' : 'Europe/Madrid' );
		$records   = ( new RecordRepository( $db ) )->for_invoice( $id );
		$queue     = new QueueRepository( $db );
		$altas     = array_values( array_filter( $records, static fn( array $r ): bool => 'alta' === $r['kind'] ) );
		$cancelled = (bool) array_filter( $records, static fn( array $r ): bool => 'anulacion' === $r['kind'] && QueueRepository::REJECTED !== ( $queue->find( (int) $r['id'] )['status'] ?? '' ) );
		if ( ! $altas ) {
			throw new \RuntimeException( 'Invoice without alta record.' );
		}
		$record = ( new AltaRecordReader() )->read( (string) $altas[ count( $altas ) - 1 ]['record_xml'], $tz );
		$date   = \DateTimeImmutable::createFromFormat( '!d-m-Y', (string) $invoice['issue_date'], $tz );
		$qr     = ( new QrUrl() )->build(
			Environment::from( (string) $invoice['environment'] ),
			new InvoiceId( (string) $issuer['nif'], (string) $invoice['num_serie_factura'], false === $date ? new \DateTimeImmutable( 'now', $tz ) : $date ),
			Money::of_cents( (int) $invoice['importe_total'] )
		);
		return new self( $invoice, $invoices->taxes( $id ), self::issuer_as_issued( $invoice, $issuer, $record ), $record, $cancelled, $qr, \Factova\Persistence\CurrentRecipient::address( $db, $invoice ) );
	}

	/**
	 * Issuer row with the data frozen with the invoice: `issuer_data` or, for invoices issued before
	 * 0.2.8, the NIF and name of the record (the address stays the one of `factova_issuers`).
	 *
	 * @param array<string, string|null> $invoice Invoice row.
	 * @param array<string, string|null> $issuer  Issuer row.
	 * @param array<string, mixed>       $record  Fields of the alta.
	 * @return array<string, string|null>
	 */
	public static function issuer_as_issued( array $invoice, array $issuer, array $record ): array {
		$frozen = json_decode( (string) ( $invoice['issuer_data'] ?? '' ), true );
		if ( is_array( $frozen ) ) {
			$issuer['nif']     = (string) ( $frozen['nif'] ?? $issuer['nif'] );
			$issuer['name']    = (string) ( $frozen['name'] ?? $issuer['name'] );
			$issuer['address'] = \Factova\Setup\IssuerAddress::encode( \Factova\Setup\IssuerAddress::normalize( (array) ( $frozen['address'] ?? array() ) ) );
			return $issuer;
		}
		if ( '' !== (string) ( $record['issuer_name'] ?? '' ) ) {
			$issuer['name'] = (string) $record['issuer_name'];
		}
		if ( ( $record['id'] ?? null ) instanceof InvoiceId ) {
			$issuer['nif'] = $record['id']->issuer_nif;
		}
		return $issuer;
	}

	/**
	 * Whether it was issued in the test environment.
	 */
	public function is_test(): bool {
		return Environment::TEST->value === $this->invoice['environment'];
	}

	/**
	 * Decoded JSON column.
	 *
	 * @param string $column Column.
	 * @return array<mixed>
	 */
	public function json( string $column ): array {
		$value = json_decode( (string) ( $this->invoice[ $column ] ?? '' ), true );
		return is_array( $value ) ? $value : array();
	}
}
