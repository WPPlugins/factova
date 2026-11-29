<?php
/**
 * A generated record ready to be stored.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal;

defined( 'ABSPATH' ) || exit;

/**
 * What goes into `factova_records`: kind, exact hash input, hash, XML fragment and schema version.
 *
 * @since 0.1.0
 */
final class GeneratedRecord {

	/**
	 * Constructor.
	 *
	 * @param string $kind        `alta` or `anulacion`.
	 * @param string $hash_input  Exact hash input.
	 * @param string $hash        Hash.
	 * @param string $xml         XML fragment.
	 * @param string $xsd_version Schema version.
	 */
	public function __construct(
		public readonly string $kind,
		public readonly string $hash_input,
		public readonly string $hash,
		public readonly string $xml,
		public readonly string $xsd_version
	) {
	}
}
