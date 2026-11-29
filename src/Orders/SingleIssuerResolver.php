<?php
/**
 * Lite issuer resolver.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Orders;

use Factova\Issuing\IssuerProfile;
use Factova\Persistence\Connection;
use Factova\Persistence\IssuerRepository;

defined( 'ABSPATH' ) || exit;

/**
 * The single active issuer.
 *
 * @since 0.3.0
 */
final class SingleIssuerResolver implements IssuerResolverInterface {

	/**
	 * Constructor.
	 *
	 * @param Connection $db Connection.
	 */
	public function __construct( private Connection $db ) {
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param \WC_Order $order Order.
	 */
	public function for_order( \WC_Order $order ): IssuerProfile|HoldReason|null {
		$row = ( new IssuerRepository( $this->db ) )->first_active();
		return null === $row ? null : IssuerProfile::from_row( $row );
	}
}
