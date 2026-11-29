<?php
/**
 * Default equivalence surcharge resolver: the user meta flag.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Tax;

defined( 'ABSPATH' ) || exit;

/**
 * Flag `factova_re` in the user profile (ARCHITECTURE § 4.5).
 *
 * @since 0.2.0
 */
final class UserMetaReCustomerResolver implements ReCustomerResolverInterface {

	/**
	 * {@inheritDoc}
	 *
	 * @param int            $user_id Customer.
	 * @param \WC_Order|null $order   Order.
	 */
	public function applies_to( int $user_id, ?\WC_Order $order = null ): bool {
		return $user_id > 0 && EquivalenceSurcharge::is_customer_flagged( $user_id );
	}
}
