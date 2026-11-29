<?php
/**
 * Tax id fields of the classic (shortcode) checkout.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Checkout;

use Factova\Fiscal\TaxId\Validator;

defined( 'ABSPATH' ) || exit;

/**
 * Two billing fields after the company (WooCommerce does not render the Additional Checkout Fields
 * in the classic checkout, checked in 10.0.4 and 11.3.0, so there is no duplication). Prefixed
 * `billing_` so WooCommerce also keeps them on the customer for the next order. The script that
 * shows the tax id when needed is only loaded on the classic checkout page.
 *
 * @since 0.3.0
 */
final class ClassicFields {

	public const KEY_WANTS  = 'billing_factova_wants_invoice';
	public const KEY_TAX_ID = 'billing_factova_tax_id';

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_filter( 'woocommerce_checkout_fields', array( $this, 'fields' ) );
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'validate' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'save' ), 10, 2 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Adds the fields.
	 *
	 * @param array<string, array<string, mixed>> $fields Fields.
	 * @return array<string, array<string, mixed>>
	 */
	public function fields( $fields ): array {
		$fields                                = (array) $fields;
		$company                               = (int) ( $fields['billing']['billing_company']['priority'] ?? 30 );
		$fields['billing'][ self::KEY_WANTS ]  = array(
			'type'     => 'checkbox',
			'label'    => __( 'I need a complete invoice (with tax ID)', 'factova' ),
			'required' => false,
			'class'    => array( 'form-row-wide' ),
			'priority' => $company + 1,
		);
		$fields['billing'][ self::KEY_TAX_ID ] = array(
			'type'              => 'text',
			'label'             => __( 'Tax ID (NIF, NIE, CIF or EU VAT number)', 'factova' ),
			'required'          => false,
			'class'             => array( 'form-row-wide', 'factova-tax-id' ),
			'priority'          => $company + 2,
			'custom_attributes' => array(
				'maxlength'        => '20',
				'autocomplete'     => 'off',
				'aria-describedby' => 'factova-tax-id-help',
			),
			'description'       => __( 'Required for a complete invoice and for large orders.', 'factova' ),
		);
		return $fields;
	}

	/**
	 * Server-side validation (the script only helps; the server decides).
	 *
	 * @param array<string, mixed> $data   Posted data.
	 * @param \WP_Error            $errors Errors.
	 */
	public function validate( $data, $errors ): void {
		$data   = (array) $data;
		$wants  = ! empty( $data[ self::KEY_WANTS ] );
		$tax_id = Validator::normalize( (string) ( $data[ self::KEY_TAX_ID ] ?? '' ) );
		$total  = ( function_exists( 'WC' ) && WC()->cart ) ? (int) round( (float) WC()->cart->get_total( 'edit' ) * 100 ) : 0;

		if ( '' === $tax_id && Rules::tax_id_required( $wants, $total ) ) {
			$errors->add( 'factova_tax_id_required', Rules::required_message(), array( 'id' => self::KEY_TAX_ID ) );
			return;
		}
		$error = Rules::error_for( $tax_id, (string) ( $data['billing_country'] ?? '' ) );
		if ( '' !== $error ) {
			$errors->add( 'factova_tax_id_invalid', $error, array( 'id' => self::KEY_TAX_ID ) );
		}
	}

	/**
	 * Canonical meta on the order.
	 *
	 * @param \WC_Order            $order Order.
	 * @param array<string, mixed> $data  Posted data.
	 */
	public function save( $order, $data ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$data = (array) $data;
		OrderTaxData::store( $order, ! empty( $data[ self::KEY_WANTS ] ), Validator::normalize( (string) ( $data[ self::KEY_TAX_ID ] ?? '' ) ) );
	}

	/**
	 * Script only on the classic checkout page.
	 */
	public function enqueue(): void {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_order_received_page() || has_block( 'woocommerce/checkout' ) ) {
			return;
		}
		$asset = FACTOVA_PATH . 'build/classic-checkout.asset.php';
		if ( ! is_readable( $asset ) ) {
			return;
		}
		$meta = include $asset;
		wp_enqueue_script( 'factova-classic-checkout', FACTOVA_URL . 'build/classic-checkout.js', (array) $meta['dependencies'], (string) $meta['version'], true );
		wp_set_script_translations( 'factova-classic-checkout', 'factova' );
		wp_localize_script(
			'factova-classic-checkout',
			'factovaCheckout',
			array(
				'limitCents' => \Factova\Core\Settings::f2_limit_cents(),
				'overLimit'  => true, // 0.2.8: always (decision of Alvaro).
				'totalCents' => ( function_exists( 'WC' ) && WC()->cart ) ? (int) round( (float) WC()->cart->get_total( 'edit' ) * 100 ) : 0,
			)
		);
	}
}
