<?php
/**
 * Tax id fields of the block checkout.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Checkout;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Factova\Core\Settings;
use Factova\Fiscal\TaxId\Validator;

defined( 'ABSPATH' ) || exit;

/**
 * Additional Checkout Fields API (ARCHITECTURE § 5.1), location `contact`: stored on the customer
 * (editable in My Account for future orders) and on the order. The tax id is shown and required when
 * the box is ticked or the cart total is above the F2 ceiling (JSON Schema rules, WooCommerce 9.9+);
 * the same rule is enforced again on the server when the order is created, because 10.0 sends the
 * total as a string.
 *
 * @since 0.3.0
 */
final class BlocksFields {

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'woocommerce_init', array( $this, 'register_fields' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'on_checkout' ), 10, 2 );
	}

	/**
	 * Registers the two fields.
	 */
	public function register_fields(): void {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}
		woocommerce_register_additional_checkout_field(
			array(
				'id'       => TaxIdReader::FIELD_WANTS,
				'label'    => __( 'I need a complete invoice (with tax ID)', 'factova' ),
				'location' => 'contact',
				'type'     => 'checkbox',
			)
		);
		woocommerce_register_additional_checkout_field(
			array(
				'id'                => TaxIdReader::FIELD_TAX_ID,
				'label'             => __( 'Tax ID (NIF, NIE, CIF or EU VAT number)', 'factova' ),
				'location'          => 'contact',
				'type'              => 'text',
				'required'          => self::required_rule(),
				'hidden'            => array( 'not' => self::required_rule() ),
				'attributes'        => array(
					'autocomplete' => 'off',
					'maxLength'    => 20,
				),
				'sanitize_callback' => static fn( $value ): string => Validator::normalize( (string) $value ),
				'validate_callback' => array( self::class, 'validate' ),
			)
		);
	}

	/**
	 * JSON Schema: box ticked, or cart total above the F2 ceiling (when that setting is on).
	 *
	 * @return array<string, mixed>
	 */
	public static function required_rule(): array {
		$ticked    = array(
			'type'       => 'object',
			'required'   => array( 'customer' ),
			'properties' => array(
				'customer' => array(
					'type'       => 'object',
					'required'   => array( 'additional_fields' ),
					'properties' => array(
						'additional_fields' => array(
							'type'       => 'object',
							'required'   => array( TaxIdReader::FIELD_WANTS ),
							'properties' => array( TaxIdReader::FIELD_WANTS => array( 'const' => true ) ),
						),
					),
				),
			),
		);
		$limit     = Settings::f2_limit_cents();
		$over_rule = array(
			'type'       => 'object',
			'required'   => array( 'cart' ),
			'properties' => array(
				'cart' => array(
					'type'       => 'object',
					'required'   => array( 'totals' ),
					'properties' => array(
						'totals' => array(
							'type'       => 'object',
							'required'   => array( 'total_price' ),
							'properties' => array(
								'total_price' => array(
									'anyOf' => array(
										array(
											'type' => 'integer',
											'exclusiveMinimum' => $limit,
										),
										array(
											'type'    => 'string',
											'pattern' => Rules::greater_than_pattern( $limit ),
										),
									),
								),
							),
						),
					),
				),
			),
		);
		return array( 'anyOf' => array( $ticked, $over_rule ) );
	}

	/**
	 * Field validation (offline).
	 *
	 * @param mixed $value Value.
	 * @return \WP_Error|null
	 */
	public static function validate( $value ): ?\WP_Error {
		$country = ( function_exists( 'WC' ) && WC()->customer ) ? (string) WC()->customer->get_billing_country() : 'ES';
		$message = Rules::error_for( (string) $value, $country );
		// The Store API validates this field before it copies the billing address of the request to the
		// customer, so the stored country may be the shop's. A number with an EU prefix is checked
		// against its own country here; on_checkout() checks it again with the order's real country.
		$value = Validator::normalize( (string) $value );
		if ( '' !== $message && preg_match( '/^[A-Z]{2}/', $value ) ) {
			$prefix = substr( $value, 0, 2 );
			if ( '' === Rules::error_for( $value, 'EL' === $prefix ? 'GR' : $prefix ) ) {
				$message = '';
			}
		}
		return '' === $message ? null : new \WP_Error( 'factova_tax_id_invalid', $message );
	}

	/**
	 * Server-side rules when the order is created from the block checkout.
	 *
	 * @param \WC_Order        $order   Order.
	 * @param \WP_REST_Request $request Request.
	 * @throws RouteException When the tax id is required and missing or invalid.
	 */
	public function on_checkout( $order, $request ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$fields  = (array) ( $request['additional_fields'] ?? array() );
		$wants   = in_array( $fields[ TaxIdReader::FIELD_WANTS ] ?? false, array( true, 1, '1', 'true' ), true );
		$tax_id  = Validator::normalize( (string) ( $fields[ TaxIdReader::FIELD_TAX_ID ] ?? '' ) );
		$country = (string) $order->get_billing_country();

		if ( '' === $tax_id && Rules::tax_id_required( $wants, (int) round( (float) $order->get_total() * 100 ) ) ) {
			throw new RouteException( 'factova_tax_id_required', esc_html( Rules::required_message() ), 400 );
		}
		$error = Rules::error_for( $tax_id, $country );
		if ( '' !== $error ) {
			throw new RouteException( 'factova_tax_id_invalid', esc_html( $error ), 400 );
		}

		OrderTaxData::store( $order, $wants, $tax_id );
	}
}
