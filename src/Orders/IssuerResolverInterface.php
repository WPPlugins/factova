<?php
/**
 * Which issuer invoices an order.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Orders;

use Factova\Issuing\IssuerProfile;

defined( 'ABSPATH' ) || exit;

/**
 * Open input service (ARCHITECTURE § 1.4): an extension resolves several NIF by store, channel or rules.
 *
 * @since 0.3.0
 */
interface IssuerResolverInterface {

	/**
	 * Issuer for an order; a HoldReason to hold the order with a visible motive (since 0.2.0); or
	 * null when none is configured. Implementations that only return ?IssuerProfile stay compatible.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function for_order( \WC_Order $order ): IssuerProfile|HoldReason|null;
}
