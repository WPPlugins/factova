<?php
/**
 * Which series an invoice uses.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Orders;

use Factova\Fiscal\Codes\InvoiceType;
use Factova\Issuing\IssuerProfile;
use Factova\Issuing\SeriesRef;

defined( 'ABSPATH' ) || exit;

/**
 * Open input service (ARCHITECTURE § 1.4): an extension picks series by channel, role or rules.
 *
 * @since 0.3.0
 */
interface SeriesResolverInterface {

	/**
	 * Series for an invoice type.
	 *
	 * @param InvoiceType    $type   Type.
	 * @param IssuerProfile  $issuer Issuer.
	 * @param \WC_Order|null $order  Order, if any.
	 */
	public function for_type( InvoiceType $type, IssuerProfile $issuer, ?\WC_Order $order = null ): SeriesRef;
}
