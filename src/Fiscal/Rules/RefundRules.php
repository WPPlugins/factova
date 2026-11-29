<?php
/**
 * Corrective invoices from WooCommerce refunds.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Rules;

use Factova\Fiscal\Codes\InvoiceType;
use Factova\Fiscal\FiscalException;

defined( 'ABSPATH' ) || exit;

/**
 * ARCHITECTURE § 4.4 [ASESOR]: a refund of an F1 or F3 is an R1 by differences; of an F2, an R5 by
 * differences. A full refund is also a corrective invoice, never an anulación. Corrective invoices
 * are only possible within four years of the original (art. 15 RD 1619/2012).
 *
 * @since 0.1.0
 */
final class RefundRules {

	/**
	 * Corrective type for a refund of the current invoice of an order.
	 *
	 * @param InvoiceType $current Type of the invoice being corrected.
	 * @throws FiscalException When the invoice is itself corrective.
	 */
	public function rectificative_type_for( InvoiceType $current ): InvoiceType {
		return match ( $current ) {
			InvoiceType::F1, InvoiceType::F3 => InvoiceType::R1,
			InvoiceType::F2 => InvoiceType::R5,
			default => throw new FiscalException( 'refund_of_rectificative', 'Refunds correct the current F1, F2 or F3 invoice, not a corrective invoice.' ),
		};
	}

	/**
	 * Whether a corrective invoice can still be issued (four years).
	 *
	 * @param \DateTimeImmutable $original_issue Issue date of the original.
	 * @param \DateTimeImmutable $now            Now.
	 */
	public function within_time_limit( \DateTimeImmutable $original_issue, \DateTimeImmutable $now ): bool {
		return $now->format( 'Y-m-d' ) <= $original_issue->modify( '+4 years' )->format( 'Y-m-d' );
	}
}
