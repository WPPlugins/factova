<?php
/**
 * Result of issuing.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Issuing;

defined( 'ABSPATH' ) || exit;

/**
 * What was committed.
 *
 * @since 0.2.0
 */
final class IssueResult {

	/**
	 * Constructor.
	 *
	 * @param int    $invoice_id Invoice id (the cancelled one for an anulación).
	 * @param int    $record_id  Record id.
	 * @param int    $chain_id   Chain id.
	 * @param int    $seq        Seq in the chain.
	 * @param string $num_serie  NumSerieFactura.
	 * @param string $hash       Hash of the record.
	 * @param string $kind       `alta` or `anulacion`.
	 */
	public function __construct(
		public readonly int $invoice_id,
		public readonly int $record_id,
		public readonly int $chain_id,
		public readonly int $seq,
		public readonly string $num_serie,
		public readonly string $hash,
		public readonly string $kind
	) {
	}
}
