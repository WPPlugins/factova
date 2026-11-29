<?php
/**
 * Recipient in force of an invoice.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Persistence;

use Factova\Fiscal\Xml\AltaRecordReader;
use Factova\Issuing\Issuer;

defined( 'ABSPATH' ) || exit;

/**
 * Single source of the «recipient in force» (0.2.8, AUDITORIA-0.2.8 M-1). `factova_invoices.recipient`
 * is insert-only and keeps the recipient the invoice was issued with. A subsanación of a rejected
 * alta (error 1239) may correct it: then the recipient in force is the one of the last alta record.
 * The list, the CSV, the privacy exporter, the order warnings, the PDF and extensions read it
 * from here.
 *
 * @since 0.2.8
 */
final class CurrentRecipient {

	/**
	 * Recipient JSON (same shape as `factova_invoices.recipient`) of the invoices whose last alta is a
	 * subsanación; the others keep the stored one.
	 *
	 * @param Connection             $db  Connection.
	 * @param array<int|string|null> $ids Invoice ids.
	 * @return array<int, string> Invoice id => recipient JSON.
	 */
	public static function corrected( Connection $db, array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		$p      = $db->prefix();
		$rows   = $db->rows(
			"SELECT r.invoice_id, r.record_xml, r.subsanacion FROM {$p}factova_records r
			WHERE r.id IN (SELECT MAX(r2.id) FROM {$p}factova_records r2 WHERE r2.kind = 'alta' AND r2.invoice_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') GROUP BY r2.invoice_id)',
			$ids
		);
		$out    = array();
		$reader = new AltaRecordReader();
		$tz     = new \DateTimeZone( 'Europe/Madrid' );
		foreach ( $rows as $row ) {
			if ( 'S' !== (string) $row['subsanacion'] ) {
				continue;
			}
			try {
				$parties = $reader->read( (string) $row['record_xml'], $tz )['recipients'];
			} catch ( \Throwable $e ) {
				continue;
			}
			if ( $parties ) {
				$out[ (int) $row['invoice_id'] ] = (string) json_encode( array_map( array( Issuer::class, 'party_array' ), $parties ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Also used without WordPress.
			}
		}
		return $out;
	}

	/**
	 * Rows with `recipient` replaced by the recipient in force.
	 *
	 * @param Connection                       $db     Connection.
	 * @param list<array<string, string|null>> $rows   Rows with `recipient`.
	 * @param string                           $id_key Key of the invoice id in the rows.
	 * @return list<array<string, string|null>>
	 */
	public static function apply( Connection $db, array $rows, string $id_key = 'id' ): array {
		$map = self::corrected( $db, array_column( $rows, $id_key ) );
		if ( ! $map ) {
			return $rows;
		}
		foreach ( $rows as $i => $row ) {
			$id = (int) ( $row[ $id_key ] ?? 0 );
			if ( isset( $map[ $id ] ) ) {
				$rows[ $i ]['recipient'] = $map[ $id ];
			}
		}
		return $rows;
	}

	/**
	 * Address of the recipient in force, for the PDF (AUDITORIA-0.2.8 M-2): the one frozen with the
	 * invoice while the recipient is the same; for a customer corrected after a 1239, the address
	 * typed in that subsanación (event `form_correction`), and nothing if there is none: the address
	 * of the previous customer is never mixed with the new one.
	 *
	 * @param Connection                 $db      Connection.
	 * @param array<string, string|null> $invoice Invoice row.
	 * @return array<string, string>
	 */
	public static function address( Connection $db, array $invoice ): array {
		$current = self::apply( $db, array( $invoice ) )[0]['recipient'] ?? null;
		$id      = self::first_id( $current );
		if ( self::first_id( $invoice['recipient'] ?? null ) === $id ) {
			$frozen = json_decode( (string) ( $invoice['recipient_address'] ?? '' ), true );
			return is_array( $frozen ) ? array_map( 'strval', $frozen ) : array();
		}
		$p       = $db->prefix();
		$raw     = $db->value(
			"SELECT payload FROM {$p}factova_events WHERE type = %s AND payload LIKE %s AND payload LIKE %s ORDER BY id DESC LIMIT 1",
			array( 'form_correction', '%"invoice_id":' . (int) $invoice['id'] . ',%', '%"recipient_address"%' )
		);
		$payload = json_decode( (string) $raw, true );
		if ( ! is_array( $payload ) || (string) ( $payload['recipient_id'] ?? '' ) !== $id || ! is_array( $payload['recipient_address'] ?? null ) ) {
			return array();
		}
		return array_map( 'strval', $payload['recipient_address'] );
	}

	/**
	 * Identification (NIF or other id) of the first recipient of a recipient JSON.
	 *
	 * @param string|null $json Recipient JSON.
	 */
	public static function first_id( ?string $json ): string {
		$parties = json_decode( (string) $json, true );
		return is_array( $parties ) && isset( $parties[0] ) && is_array( $parties[0] ) ? (string) ( $parties[0]['nif'] ?? $parties[0]['id'] ?? '' ) : '';
	}
}
