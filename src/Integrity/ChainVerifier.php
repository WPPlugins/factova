<?php
/**
 * Verifies the AEAT chain, the internal MAC chain and the frozen invoices.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Integrity;

use Factova\Fiscal\FiscalException;
use Factova\Fiscal\Hash\HashCalculator;
use Factova\Fiscal\Xml\RecordXmlReader;
use Factova\Persistence\ChainRepository;
use Factova\Persistence\Connection;
use Factova\Persistence\InvoiceRepository;
use Factova\Persistence\RecordRepository;

defined( 'ABSPATH' ) || exit;

/**
 * ARCHITECTURE § 2.6, per chain:
 * 1. seq contiguous from 1, without gaps or duplicates;
 * 2. each record: prev_hash = hash of the previous; hash_input recomputed from record_xml; hash = SHA-256(hash_input);
 * 3. snapshot_hash of the invoice and its tax lines adding up to the totals;
 * 4. internal MAC chain;
 * 5. head = last record;
 * and, separately, the MAC chain of factova_events.
 *
 * If every MAC fails from the very first record while the AEAT chain is fine, the integrity key
 * changed (rotated salts): reported as `mac_key_changed`, not as tampering. Sealed.
 *
 * @since 0.2.0
 */
final class ChainVerifier {

	/**
	 * Batch size of the full verification.
	 */
	public const BATCH = 500;

	/**
	 * Constructor.
	 *
	 * @param Connection    $db   Connection.
	 * @param IntegrityMac  $mac  MAC.
	 * @param KeyGuard|null $keys Key epochs (null: every MAC with the current key).
	 */
	public function __construct( private Connection $db, private IntegrityMac $mac, private ?KeyGuard $keys = null ) {
	}

	/**
	 * Full verification of a chain, in batches.
	 *
	 * @param int  $chain_id  Chain.
	 * @param bool $aeat_only Only the AEAT fingerprint chain, no internal MACs (key change recovery).
	 */
	public function verify( int $chain_id, bool $aeat_only = false ): ChainVerificationResult {
		// MACs are checked from the current key epoch on (AUDITORIA B1); before it, only the AEAT chain.
		$epoch    = $this->keys?->epoch();
		$mac_from = $aeat_only ? PHP_INT_MAX : ( null === $epoch ? 1 : ( $epoch['records'][ $chain_id ] ?? 1 ) );
		$records  = new RecordRepository( $this->db );
		$invoices = new InvoiceRepository( $this->db );
		$reader   = new RecordXmlReader();
		$issues   = array();

		$expected_seq = 1;
		$prev_hash    = '';
		$prev_mac     = '';
		$checked      = 0;
		$mac_fail     = array();
		$last         = null;
		$after        = 0;
		$snapshots    = array();

		do {
			$batch = $records->batch( $chain_id, $after, self::BATCH );
			foreach ( $batch as $row ) {
				$seq = (int) $row['seq'];
				++$checked;
				$last  = $row;
				$after = $seq;

				if ( $seq !== $expected_seq ) {
					$issues[] = self::issue( 'seq_gap', $seq, sprintf( 'Expected seq %d.', $expected_seq ) );
				}
				$expected_seq = $seq + 1;

				if ( (string) $row['prev_hash'] !== $prev_hash ) {
					$issues[] = self::issue( 'prev_hash', $seq, 'prev_hash does not match the hash of the previous record.' );
				}

				try {
					$parsed     = $reader->hash_fields( (string) $row['record_xml'] );
					$recomputed = HashCalculator::from_fields( $parsed['fields'] );
					if ( $recomputed->input !== (string) $row['hash_input'] ) {
						$issues[] = self::issue( 'hash_input', $seq, 'hash_input differs from the stored XML.' );
					}
					if ( $parsed['hash'] !== (string) $row['hash'] || $parsed['fields']['Huella'] !== $prev_hash ) {
						$issues[] = self::issue( 'xml_hash', $seq, 'The hashes inside the XML differ from the stored ones.' );
					}
				} catch ( FiscalException $e ) {
					$issues[] = self::issue( 'record_xml', $seq, $e->getMessage() );
				}
				if ( strtoupper( hash( 'sha256', (string) $row['hash_input'] ) ) !== (string) $row['hash'] ) {
					$issues[] = self::issue( 'hash', $seq, 'hash is not SHA-256(hash_input).' );
				}

				$invoice_id = (int) $row['invoice_id'];
				if ( ! isset( $snapshots[ $invoice_id ] ) ) {
					$snapshots[ $invoice_id ] = $this->check_invoice( $invoices, $invoice_id, $seq, $issues );
				}
				$expected_mac = $this->mac->record( $prev_mac, $snapshots[ $invoice_id ], (string) $row['hash_input'], (string) $row['record_xml'] );
				if ( $seq >= $mac_from && ! hash_equals( $expected_mac, (string) $row['integrity_mac'] ) ) {
					$mac_fail[] = $seq;
				}

				$prev_hash = (string) $row['hash'];
				$prev_mac  = (string) $row['integrity_mac'];
			}
			$full = self::BATCH === count( $batch );
		} while ( $full );

		if ( $mac_fail ) {
			$aeat_ok  = array() === $issues;
			$all_fail = count( $mac_fail ) === $checked;
			$issues[] = $all_fail && $aeat_ok
				? self::issue( 'mac_key_changed', 1, 'Every MAC fails and the AEAT chain is fine: the integrity key changed.' )
				: self::issue( 'mac', $mac_fail[0], 'Internal MAC chain broken.' );
		}

		$head = ( new ChainRepository( $this->db ) )->find( $chain_id );
		if ( null === $head ) {
			$issues[] = self::issue( 'head_missing', null, 'Chain head not found.' );
		} elseif ( null === $last ? 0 !== (int) $head['last_seq'] : ( (int) $head['last_seq'] !== (int) $last['seq'] || (int) $head['last_record_id'] !== (int) $last['id'] || (string) $head['last_hash'] !== (string) $last['hash'] ) ) {
			$issues[] = self::issue( 'head', null === $last ? null : (int) $last['seq'], 'The chain head does not match the last record.' );
		}

		return new ChainVerificationResult( $chain_id, $checked, $issues );
	}

	/**
	 * Constant-cost check before every new record (ARCHITECTURE § 2.5 step 5 and FAQ § 15): the head
	 * matches the last record, the last record is well chained to the previous one and its hash is
	 * SHA-256 of its stored input.
	 *
	 * @param array<string, string|null> $head Locked head.
	 * @return string|null Problem code, or null when fine.
	 */
	public function verify_tail( array $head ): ?string {
		$records = new RecordRepository( $this->db );
		$last    = $records->last_in_chain( (int) $head['id'] );
		$seq     = (int) $head['last_seq'];

		if ( null === $last ) {
			return 0 === $seq ? null : 'head_ahead_of_records';
		}
		if ( (int) $last['seq'] !== $seq || (int) $last['id'] !== (int) $head['last_record_id'] || (string) $last['hash'] !== (string) $head['last_hash'] ) {
			return 'head';
		}
		if ( strtoupper( hash( 'sha256', (string) $last['hash_input'] ) ) !== (string) $last['hash'] ) {
			return 'hash';
		}
		if ( $seq > 1 ) {
			$previous = $records->by_seq( (int) $head['id'], $seq - 1 );
			if ( null === $previous || (string) $previous['hash'] !== (string) $last['prev_hash'] ) {
				return 'prev_hash';
			}
		}
		return null;
	}

	/**
	 * Verifies the MAC chain of factova_events.
	 */
	public function verify_events(): ChainVerificationResult {
		$p        = $this->db->prefix();
		$issues   = array();
		$prev     = '';
		$checked  = 0;
		$after    = 0;
		$epoch    = $this->keys?->epoch();
		$mac_from = null === $epoch ? 0 : $epoch['event_id'];
		do {
			$rows = $this->db->rows( "SELECT * FROM {$p}factova_events WHERE id > %d ORDER BY id ASC LIMIT %d", array( $after, self::BATCH ) );
			foreach ( $rows as $row ) {
				++$checked;
				$after    = (int) $row['id'];
				$actor    = null === $row['actor_user_id'] ? null : (int) $row['actor_user_id'];
				$expected = $this->mac->event( $prev, (string) $row['type'], $actor, (string) $row['payload'], (string) $row['created_at_gmt'] );
				if ( (string) ( $row['prev_mac'] ?? '' ) !== $prev || ( $after >= $mac_from && ! hash_equals( $expected, (string) $row['mac'] ) ) ) {
					$issues[] = self::issue( 'event_mac', $after, 'Event MAC chain broken.' );
					break 2;
				}
				$prev = (string) $row['mac'];
			}
			$full = self::BATCH === count( $rows );
		} while ( $full );

		return new ChainVerificationResult( 0, $checked, $issues );
	}

	/**
	 * Checks the snapshot and the tax totals of an invoice; returns the stored snapshot hash.
	 *
	 * @param InvoiceRepository                                        $invoices Repository.
	 * @param int                                                      $id       Invoice id.
	 * @param int                                                      $seq      Seq of the record that references it.
	 * @param list<array{code: string, seq: int|null, detail: string}> $issues   Problems (by reference).
	 */
	private function check_invoice( InvoiceRepository $invoices, int $id, int $seq, array &$issues ): string {
		$invoice = $invoices->find( $id );
		if ( null === $invoice ) {
			$issues[] = self::issue( 'invoice_missing', $seq, 'Invoice row missing.' );
			return '';
		}
		if ( InvoiceRepository::snapshot_hash( $invoice ) !== (string) $invoice['snapshot_hash'] ) {
			$issues[] = self::issue( 'snapshot', $seq, 'The frozen invoice was modified.' );
		}
		$quota = 0;
		$total = 0;
		foreach ( $invoices->taxes( $id ) as $tax ) {
			$q      = (int) ( $tax['cuota'] ?? 0 ) + (int) ( $tax['cuota_re'] ?? 0 );
			$quota += $q;
			$total += (int) $tax['base'] + $q;
		}
		if ( $quota !== (int) $invoice['cuota_total'] || $total !== (int) $invoice['importe_total'] ) {
			$issues[] = self::issue( 'tax_totals', $seq, 'The tax lines do not add up to the invoice totals.' );
		}
		return (string) $invoice['snapshot_hash'];
	}

	/**
	 * Builds an issue.
	 *
	 * @param string   $code   Code.
	 * @param int|null $seq    Seq.
	 * @param string   $detail Detail.
	 * @return array{code: string, seq: int|null, detail: string}
	 */
	private static function issue( string $code, ?int $seq, string $detail ): array {
		return array(
			'code'   => $code,
			'seq'    => $seq,
			'detail' => $detail,
		);
	}
}
