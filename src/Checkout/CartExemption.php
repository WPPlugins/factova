<?php
/**
 * Intra-Community exemption in the cart when VIES validates the VAT number.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Checkout;

use Factova\Core\Settings;
use Factova\Fiscal\TaxId\TaxIdResult;
use Factova\Fiscal\TaxId\Validator;

defined( 'ABSPATH' ) || exit;

/**
 * ARCHITECTURE § 5.3 (pending #32 of L4-L5). Only with VIES **and** "apply the exemption" enabled
 * by the merchant: a customer who asks for a complete invoice with an EU VAT number of another member
 * state, whose billing country is that state, and whose number VIES answers as valid, buys without
 * Spanish VAT (`WC_Customer::set_is_vat_exempt()`), before paying, so the total charged is already the
 * exempt one. Any other answer (invalid, VIES unavailable) keeps the VAT: an exemption is never
 * applied on a doubt.
 *
 * Block checkout: `woocommerce_store_api_checkout_update_customer_from_request` (POST and PUT of
 * /checkout, before the totals are calculated) and `woocommerce_store_api_cart_update_customer_from_request`
 * (address changes). Classic checkout: `woocommerce_checkout_update_order_review` and
 * `woocommerce_checkout_process`.
 *
 * Factova only removes an exemption that Factova itself applied (session flag), so it does not
 * interfere with other plugins that manage exemptions.
 *
 * @since 0.5.0
 */
final class CartExemption {

	public const SESSION = 'factova_vat_exempt';

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'woocommerce_store_api_checkout_update_customer_from_request', array( $this, 'from_store_api' ), 10, 2 );
		add_action( 'woocommerce_store_api_cart_update_customer_from_request', array( $this, 'from_store_api' ), 10, 2 );
		add_action( 'woocommerce_checkout_update_order_review', array( $this, 'from_classic_review' ) );
		add_action( 'woocommerce_checkout_process', array( $this, 'from_classic_post' ) );
	}

	/**
	 * Whether the exemption applies.
	 *
	 * @param bool   $wants   The customer asked for a complete invoice.
	 * @param string $tax_id  Tax id as typed.
	 * @param string $country Billing country.
	 * @param Vies   $vies    VIES client.
	 */
	public static function applies( bool $wants, string $tax_id, string $country, Vies $vies ): bool {
		if ( ! $wants || ! Vies::enabled() || true !== Settings::get( 'vies_exemption' ) ) {
			return false;
		}
		$result = ( new Validator() )->validate( $tax_id, $country );
		if ( TaxIdResult::KIND_EU_VAT !== $result->kind || str_starts_with( $result->normalized, 'ES' ) ) {
			return false;
		}
		$prefix = substr( $result->normalized, 0, 2 );
		if ( ( 'EL' === $prefix ? 'GR' : $prefix ) !== strtoupper( $country ) ) {
			return false;
		}
		$answer = $vies->check( $result->normalized );
		return is_array( $answer ) && Vies::VALID === $answer['status'];
	}

	/**
	 * Store API (block checkout).
	 *
	 * @param mixed $customer WC_Customer.
	 * @param mixed $request  WP_REST_Request.
	 */
	public function from_store_api( $customer, $request ): void {
		if ( ! $customer instanceof \WC_Customer || ! $request instanceof \WP_REST_Request ) {
			return;
		}
		$fields = (array) ( $request['additional_fields'] ?? array() );
		if ( ! array_key_exists( TaxIdReader::FIELD_TAX_ID, $fields ) && ! array_key_exists( TaxIdReader::FIELD_WANTS, $fields ) ) {
			// Address change only: keep the tax id the customer typed before.
			$stored = $this->stored_fields( $customer );
			$fields = array_merge( $stored, $fields );
		}
		$wants = in_array( $fields[ TaxIdReader::FIELD_WANTS ] ?? false, array( true, 1, '1', 'true' ), true );
		$this->set( $customer, self::applies( $wants, (string) ( $fields[ TaxIdReader::FIELD_TAX_ID ] ?? '' ), (string) $customer->get_billing_country(), Vies::from_settings() ) );
	}

	/**
	 * Classic checkout, AJAX review.
	 *
	 * @param mixed $post_data Serialised form.
	 */
	public function from_classic_review( $post_data ): void {
		if ( ! function_exists( 'WC' ) || ! WC()->customer ) {
			return;
		}
		$data = array();
		parse_str( (string) $post_data, $data );
		$this->classic(
			! empty( $data[ ClassicFields::KEY_WANTS ] ),
			sanitize_text_field( is_scalar( $data[ ClassicFields::KEY_TAX_ID ] ?? '' ) ? (string) ( $data[ ClassicFields::KEY_TAX_ID ] ?? '' ) : '' ),
			isset( $data['billing_country'] ) && is_scalar( $data['billing_country'] ) ? sanitize_text_field( (string) $data['billing_country'] ) : null
		);
	}

	/**
	 * Classic checkout, final POST. 0.2.8 (WordPress.org): only the three fields used, one by one,
	 * unslashed and sanitised. 0.2.10: WooCommerce already checked its checkout nonce before
	 * `woocommerce_checkout_process`; Factova checks the same nonce again before reading the form.
	 */
	public function from_classic_post(): void {
		if ( ! function_exists( 'WC' ) || ! WC()->customer ) {
			return;
		}
		// The same nonce and the same fields WooCommerce reads in WC_Checkout::process_checkout().
		if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_REQUEST['woocommerce-process-checkout-nonce'] ?? $_REQUEST['_wpnonce'] ?? '' ) ), 'woocommerce-process_checkout' ) ) {
			return;
		}
		$wants   = isset( $_POST[ ClassicFields::KEY_WANTS ] ) && ! empty( sanitize_text_field( wp_unslash( $_POST[ ClassicFields::KEY_WANTS ] ) ) );
		$tax_id  = isset( $_POST[ ClassicFields::KEY_TAX_ID ] ) ? sanitize_text_field( wp_unslash( $_POST[ ClassicFields::KEY_TAX_ID ] ) ) : '';
		$country = isset( $_POST['billing_country'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_country'] ) ) : null;
		$this->classic( $wants, $tax_id, $country );
	}

	/**
	 * Classic form values (already sanitised).
	 *
	 * @param bool        $wants   «I want an invoice with my tax ID».
	 * @param string      $tax_id  Tax ID.
	 * @param string|null $country Billing country (null: the one of the customer).
	 */
	private function classic( bool $wants, string $tax_id, ?string $country ): void {
		$country = $country ?? (string) WC()->customer->get_billing_country();
		$this->set( WC()->customer, self::applies( $wants, $tax_id, $country, Vies::from_settings() ) );
	}

	/**
	 * Applies or removes (only ours) the exemption.
	 *
	 * @param \WC_Customer $customer Customer.
	 * @param bool         $exempt   Exempt.
	 */
	private function set( \WC_Customer $customer, bool $exempt ): void {
		$session = function_exists( 'WC' ) && WC()->session ? WC()->session : null;
		if ( $exempt ) {
			$customer->set_is_vat_exempt( true );
			$session?->set( self::SESSION, true );
		} elseif ( $session && true === $session->get( self::SESSION ) ) {
			$customer->set_is_vat_exempt( false );
			$session->set( self::SESSION, false );
		}
	}

	/**
	 * Contact fields stored on the customer by the block checkout.
	 *
	 * @param \WC_Customer $customer Customer.
	 * @return array<string, mixed>
	 */
	private function stored_fields( \WC_Customer $customer ): array {
		if ( ! class_exists( \Automattic\WooCommerce\Blocks\Package::class ) ) {
			return array();
		}
		try {
			$controller = \Automattic\WooCommerce\Blocks\Package::container()->get( \Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields::class );
			return array(
				TaxIdReader::FIELD_WANTS  => $controller->get_field_from_object( TaxIdReader::FIELD_WANTS, $customer, 'other' ),
				TaxIdReader::FIELD_TAX_ID => $controller->get_field_from_object( TaxIdReader::FIELD_TAX_ID, $customer, 'other' ),
			);
		} catch ( \Throwable $e ) {
			return array();
		}
	}
}
