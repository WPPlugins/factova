<?php
/**
 * Read-only view of a committed record.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Issuing;

defined( 'ABSPATH' ) || exit;

/**
 * What the public actions receive after the COMMIT (ARCHITECTURE § 1.5): readonly, no setters, no
 * way back to the database.
 *
 * @since 0.2.0
 */
final class RecordView {

	/**
	 * Constructor.
	 *
	 * @param int    $record_id  Record.
	 * @param int    $invoice_id Invoice.
	 * @param int    $chain_id   Chain.
	 * @param int    $seq        Seq.
	 * @param string $kind       `alta` or `anulacion`.
	 * @param string $num_serie  NumSerieFactura.
	 * @param string $hash       Hash.
	 */
	public function __construct(
		public readonly int $record_id,
		public readonly int $invoice_id,
		public readonly int $chain_id,
		public readonly int $seq,
		public readonly string $kind,
		public readonly string $num_serie,
		public readonly string $hash
	) {
	}

	/**
	 * From an issue result.
	 *
	 * @param IssueResult $r Result.
	 */
	public static function from_result( IssueResult $r ): self {
		return new self( $r->record_id, $r->invoice_id, $r->chain_id, $r->seq, $r->kind, $r->num_serie, $r->hash );
	}
}
