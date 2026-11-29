<?php
/**
 * A record that breaks rules.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal;

use Factova\Fiscal\Rules\RuleViolation;

defined( 'ABSPATH' ) || exit;

/**
 * Carries every broken rule so the admin can show all of them at once.
 *
 * @since 0.1.0
 */
final class RecordRejectedException extends FiscalException {

	/**
	 * Violations.
	 *
	 * @var RuleViolation[]
	 */
	private array $violations;

	/**
	 * Constructor.
	 *
	 * @param RuleViolation[] $violations Violations.
	 */
	public function __construct( array $violations ) {
		parent::__construct( 'record_rules', implode( ' ', array_map( static fn( RuleViolation $v ): string => $v->message, $violations ) ) );
		$this->violations = $violations;
	}

	/**
	 * Violations.
	 *
	 * @return RuleViolation[]
	 */
	public function violations(): array {
		return $this->violations;
	}
}
