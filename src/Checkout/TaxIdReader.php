<?php
/**
 * The only way to read the tax data captured for an order.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Checkout;

use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields;
use Automattic\WooCommerce\Blocks\Package;

defined( 'ABSPATH' ) || exit;

/**
 * Reads "wants a complete invoice" and the tax id from the block checkout fields (Additional
 * Checkout Fields API) or, for the classic checkout, from the order meta written by ClassicFields
 * (ARCHITECTURE § 5.1). Input data for the DraftBuilder; never read from an issued invoice.
 *
 * @since 0.3.0
 */
final class TaxIdReader {

	public const FIELD_WANTS  = 'factova/wants-invoice';
	public const FIELD_TAX_ID = 'factova/tax-id';
	public const META_WANTS   = '_factova_wants_invoice';
	public const META_TAX_ID  = '_factova_tax_id';

	/**
	 * Reads an order.
	 *
	 * @param \WC_Order $order Order.
	 * @return array{wants_invoice: bool, tax_id: string, country: string}
	 */
	public function read( \WC_Order $order ): array {
		// The API field wins when it has a value (it is also what the admin edits before the invoice);
		// WooCommerce 10.0 returns false, not null, for a checkbox the order never had.
		$tax_id = (string) $this->api_value( $order, self::FIELD_TAX_ID );
		if ( '' === $tax_id ) {
			$tax_id = (string) $order->get_meta( self::META_TAX_ID );
		}
		$truthy = static fn( $v ): bool => in_array( $v, array( '1', 'yes', 'true', true, 1 ), true );
		return array(
			'wants_invoice' => $truthy( $this->api_value( $order, self::FIELD_WANTS ) ) || $truthy( $order->get_meta( self::META_WANTS ) ),
			'tax_id'        => (string) $tax_id,
			'country'       => (string) $order->get_billing_country(),
		);
	}

	/**
	 * Value of an additional checkout field of the contact location, or null.
	 *
	 * @param \WC_Order $order Order.
	 * @param string    $key   Field id.
	 * @return mixed
	 */
	private function api_value( \WC_Order $order, string $key ): mixed {
		if ( ! class_exists( Package::class ) ) {
			return null;
		}
		try {
			$fields = Package::container()->get( CheckoutFields::class );
			return $fields->get_field_from_object( $key, $order, 'other' );
		} catch ( \Throwable $e ) {
			return null;
		}
	}
}
