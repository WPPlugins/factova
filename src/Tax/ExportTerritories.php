<?php
/**
 * Canary Islands, Ceuta and Melilla: Spanish territory outside the VAT.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Tax;

defined( 'ABSPATH' ) || exit;

/**
 * 0.2.8 (PRUEBAS-PREPORTAL C-1). The Canary Islands, Ceuta and Melilla are Spain but outside the
 * territory where the Spanish VAT applies (art. 3 LIVA). A supply of **goods** shipped there from
 * the peninsula or the Balearic Islands is treated as an export (exempt, art. 21 LIVA): no VAT,
 * regime key 02 and exemption E2 (the `export` scenario of the tax mapping).
 *
 * WooCommerce knows them as the provinces GC (Las Palmas), TF (Santa Cruz de Tenerife), CE (Ceuta)
 * and ML (Melilla) of ES. Its tax rates must charge 0 % there; if they charge VAT, the order is held
 * (the invoice would carry a VAT that does not apply) and the Overview warns.
 *
 * Services and digital products (orders without anything to ship) follow other place-of-supply
 * rules and are not treated here [ASESOR].
 *
 * @since 0.2.8
 */
final class ExportTerritories {

	/**
	 * WooCommerce province codes of ES outside the VAT.
	 */
	public const STATES = array( 'GC', 'TF', 'CE', 'ML' );

	/**
	 * Destination of the goods of an order (shipping address, or billing without one) when it is one
	 * of these territories and the order ships something; '' otherwise.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function goods_destination( \WC_Order $order ): string {
		$country = (string) $order->get_shipping_country();
		$state   = (string) $order->get_shipping_state();
		if ( '' === $country ) {
			$country = (string) $order->get_billing_country();
			$state   = (string) $order->get_billing_state();
		}
		if ( 'ES' !== strtoupper( $country ) || ! in_array( strtoupper( $state ), self::STATES, true ) ) {
			return '';
		}
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$product = $item instanceof \WC_Order_Item_Product ? $item->get_product() : null;
			if ( $product instanceof \WC_Product && $product->needs_shipping() ) {
				return strtoupper( $state );
			}
		}
		return '';
	}

	/**
	 * Address WooCommerce calculates the tax with (Settings > Tax > «Calculate tax based on»):
	 * `shipping`, `billing` or `base` (AUDITORIA-0.2.8-B B-B1). With `billing` or `base`, a customer
	 * billed in the peninsula who receives the goods in the Canary Islands is charged VAT whatever the
	 * rows for GC, TF, CE and ML say, so the warnings explain this setting too.
	 */
	public static function tax_based_on(): string {
		$value = (string) get_option( 'woocommerce_tax_based_on', 'shipping' );
		return in_array( $value, array( 'shipping', 'billing', 'base' ), true ) ? $value : 'shipping';
	}

	/**
	 * Territories where the tax rates of WooCommerce charge VAT (any tax class), for the warnings of
	 * the Overview, the setup and Settings.
	 *
	 * @return list<string> Province codes.
	 */
	public static function taxed_states(): array {
		if ( ! class_exists( '\WC_Tax' ) ) {
			return array();
		}
		$classes = array_merge( array( '' ), array_map( 'sanitize_title', \WC_Tax::get_tax_classes() ) );
		$taxed   = array();
		foreach ( self::STATES as $state ) {
			foreach ( $classes as $class ) {
				$rates = \WC_Tax::find_rates(
					array(
						'country'   => 'ES',
						'state'     => $state,
						'postcode'  => '',
						'city'      => '',
						'tax_class' => $class,
					)
				);
				foreach ( $rates as $rate ) {
					if ( (float) ( $rate['rate'] ?? 0 ) > 0 ) {
						$taxed[] = $state;
						break 2;
					}
				}
			}
		}
		return $taxed;
	}
}
