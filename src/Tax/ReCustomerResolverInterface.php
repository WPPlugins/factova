<?php
/**
 * Who is a customer under the equivalence surcharge.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Tax;

defined( 'ABSPATH' ) || exit;

/**
 * Open service (an extension may replace it with its rules). The Lite default reads the user meta flag set
 * in the user profile.
 *
 * @since 0.2.0
 */
interface ReCustomerResolverInterface {

	/**
	 * Whether the surcharge applies to a customer (and, when known, to that order).
	 *
	 * @param int            $user_id Customer (0: guest).
	 * @param \WC_Order|null $order   Order being created, if any.
	 */
	public function applies_to( int $user_id, ?\WC_Order $order = null ): bool;
}
