<?php
/**
 * Result of a chain verification.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Integrity;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only result: problems found, with the seq where they start. Never repairs anything.
 *
 * @since 0.2.0
 */
final class ChainVerificationResult {

	/**
	 * Constructor.
	 *
	 * @param int                                                      $chain_id Chain (0 for the event log).
	 * @param int                                                      $checked  Rows checked.
	 * @param list<array{code: string, seq: int|null, detail: string}> $issues   Problems.
	 */
	public function __construct(
		public readonly int $chain_id,
		public readonly int $checked,
		public readonly array $issues
	) {
	}

	/**
	 * Whether no problem was found.
	 */
	public function ok(): bool {
		return array() === $this->issues;
	}

	/**
	 * Problem codes.
	 *
	 * @return string[]
	 */
	public function codes(): array {
		return array_values( array_unique( array_map( static fn( array $i ): string => $i['code'], $this->issues ) ) );
	}
}
