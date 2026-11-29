<?php
/**
 * One broken rule.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Rules;

defined( 'ABSPATH' ) || exit;

/**
 * A broken rule with its code and its source (AEAT validations document section, or "factova"
 * for stricter rules of our own).
 *
 * @since 0.1.0
 */
final class RuleViolation {

	/**
	 * Constructor.
	 *
	 * @param string $code    Machine-readable code.
	 * @param string $source  Source, e.g. `AEAT 3.1.3.13`.
	 * @param string $message Technical message (English, not translated).
	 */
	public function __construct(
		public readonly string $code,
		public readonly string $source,
		public readonly string $message
	) {
	}
}
