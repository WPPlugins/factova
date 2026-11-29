<?php
/**
 * F1 or F2 for an order.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Rules;

use Factova\Fiscal\Codes\InvoiceType;
use Factova\Fiscal\Money;

defined( 'ABSPATH' ) || exit;

/**
 * Decides between a complete invoice (F1), a simplified one (F2) or holding the order
 * (ARCHITECTURE § 4.2) [ASESOR]:
 *
 * - A valid tax identifier → F1 (a complete invoice is always possible).
 * - Without one: surcharge customers, operations that require a complete invoice (art. 4.3
 *   RD 1619/2012 exclusions, e.g. intra-EU supplies) and customers who asked for a complete
 *   invoice with an invalid identifier are held.
 * - Otherwise F2 up to 400 € (or 3,000 € for retail sales, art. 4.1 RD 1619/2012); above it, held.
 *
 * @since 0.1.0
 */
final class InvoiceTypeResolver {

	/**
	 * General F2 ceiling, VAT included: 400.00 € (art. 4.1 RD 1619/2012).
	 */
	public const F2_LIMIT_CENTS = 40000;

	/**
	 * F2 ceiling for retail sales: 3,000.00 € (art. 4.1.a RD 1619/2012).
	 */
	public const F2_RETAIL_LIMIT_CENTS = 300000;

	/**
	 * Decides.
	 *
	 * @param bool  $has_valid_tax_id       Whether the customer gave a valid NIF or VAT number.
	 * @param bool  $wants_invoice          Whether the customer asked for a complete invoice.
	 * @param Money $total                  Order total, VAT included.
	 * @param bool  $retail                 Whether the merchant applies the retail ceiling.
	 * @param bool  $equivalence_surcharge  Whether the customer is under recargo de equivalencia.
	 * @param bool  $requires_full_invoice  Whether the operation is excluded from simplified invoices.
	 */
	public function resolve( bool $has_valid_tax_id, bool $wants_invoice, Money $total, bool $retail = false, bool $equivalence_surcharge = false, bool $requires_full_invoice = false ): InvoiceTypeDecision {
		if ( $has_valid_tax_id ) {
			return InvoiceTypeDecision::issue( InvoiceType::F1 );
		}
		if ( $equivalence_surcharge ) {
			return InvoiceTypeDecision::hold( InvoiceTypeDecision::HOLD_RE_NEEDS_FULL );
		}
		if ( $requires_full_invoice ) {
			return InvoiceTypeDecision::hold( InvoiceTypeDecision::HOLD_FULL_INVOICE_REQUIRED );
		}
		if ( $wants_invoice ) {
			return InvoiceTypeDecision::hold( InvoiceTypeDecision::HOLD_TAX_ID_INVALID );
		}
		$limit = $retail ? self::F2_RETAIL_LIMIT_CENTS : self::F2_LIMIT_CENTS;
		if ( $total->abs()->cents() > $limit ) {
			return InvoiceTypeDecision::hold( InvoiceTypeDecision::HOLD_F2_OVER_LIMIT );
		}
		return InvoiceTypeDecision::issue( InvoiceType::F2 );
	}
}
