<?php
/**
 * Result of choosing between F1, F2 or holding the order.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Rules;

use Factova\Fiscal\Codes\InvoiceType;

defined( 'ABSPATH' ) || exit;

/**
 * Either an invoice type or a hold reason (never both).
 *
 * @since 0.1.0
 */
final class InvoiceTypeDecision {

	public const HOLD_TAX_ID_INVALID        = 'tax_id_invalid';
	public const HOLD_F2_OVER_LIMIT         = 'f2_over_limit';
	public const HOLD_RE_NEEDS_FULL         = 'equivalence_surcharge_needs_full_invoice';
	public const HOLD_FULL_INVOICE_REQUIRED = 'full_invoice_required';

	/**
	 * Constructor.
	 *
	 * @param InvoiceType|null $type        Type to issue.
	 * @param string|null      $hold_reason Hold reason.
	 */
	private function __construct(
		public readonly ?InvoiceType $type,
		public readonly ?string $hold_reason
	) {
	}

	/**
	 * Issue with this type.
	 *
	 * @param InvoiceType $type Type.
	 */
	public static function issue( InvoiceType $type ): self {
		return new self( $type, null );
	}

	/**
	 * Hold the order.
	 *
	 * @param string $reason Reason.
	 */
	public static function hold( string $reason ): self {
		return new self( null, $reason );
	}

	/**
	 * Whether the order is held.
	 */
	public function is_hold(): bool {
		return null !== $this->hold_reason;
	}
}
