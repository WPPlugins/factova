<?php
/**
 * Writes the captured tax data to the order (input data, never fiscal records).
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Checkout;

use Factova\Fiscal\TaxId\TaxIdResult;
use Factova\Fiscal\TaxId\Validator;
use Factova\Tax\EquivalenceSurcharge;

defined( 'ABSPATH' ) || exit;

/**
 * Common to both checkouts: canonical tax id meta, the frozen surcharge flag and the optional VIES
 * result. Always through the WC_Order CRUD (HPOS).
 *
 * @since 0.3.0
 */
final class OrderTaxData {

	/**
	 * Stores the data (the caller or WooCommerce saves the order).
	 *
	 * @param \WC_Order $order  Order.
	 * @param bool      $wants  Box ticked.
	 * @param string    $tax_id Normalised tax id ('' if none).
	 */
	public static function store( \WC_Order $order, bool $wants, string $tax_id ): void {
		$order->update_meta_data( TaxIdReader::META_WANTS, $wants ? '1' : '0' );
		$order->update_meta_data( TaxIdReader::META_TAX_ID, $tax_id );

		$customer_id = (int) $order->get_customer_id();
		$order->update_meta_data( EquivalenceSurcharge::ORDER_META, EquivalenceSurcharge::resolver()->applies_to( $customer_id, $order ) ? 'yes' : 'no' );

		if ( '' !== $tax_id && Vies::enabled() ) {
			$result = ( new Validator() )->validate( $tax_id, (string) $order->get_billing_country() );
			if ( TaxIdResult::KIND_EU_VAT === $result->kind && ! str_starts_with( $result->normalized, 'ES' ) ) {
				$vies = Vies::from_settings()->check( $result->normalized );
				if ( null !== $vies ) {
					// AUDITORIA-0.2.8-B B-M2: the number checked, so a later change of the order does not
					// inherit the result (DraftBuilder::vies_confirms()).
					$order->update_meta_data( Vies::META, $vies + array( 'number' => $result->normalized ) );
				}
			}
		}
	}
}
