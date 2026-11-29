<?php
/**
 * Result of a hash calculation.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Hash;

defined( 'ABSPATH' ) || exit;

/**
 * The exact input string (stored in `factova_records.hash_input` for audits) and the hash.
 *
 * @since 0.1.0
 */
final class HashResult {

	/**
	 * Constructor.
	 *
	 * @param string $input Input string `campo=valor&campo=valor…`.
	 * @param string $hash  SHA-256, 64 uppercase hexadecimal characters.
	 */
	public function __construct(
		public readonly string $input,
		public readonly string $hash
	) {
	}
}
