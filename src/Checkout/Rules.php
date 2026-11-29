<?php
/**
 * Checkout rules shared by the block and classic checkouts.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Checkout;

use Factova\Core\Settings;
use Factova\Fiscal\TaxId\Validator;

defined( 'ABSPATH' ) || exit;

/**
 * When the tax id is required and whether it is valid (ARCHITECTURE § 5.1-5.2): required when the
 * customer asks for a complete invoice or, with the default setting, when the order total is above
 * the F2 ceiling (400 € or 3,000 € for retail).
 *
 * @since 0.3.0
 */
final class Rules {

	/**
	 * Whether the tax id is required.
	 *
	 * @param bool $wants_invoice Box ticked.
	 * @param int  $total_cents   Order total with taxes, in cents.
	 */
	public static function tax_id_required( bool $wants_invoice, int $total_cents ): bool {
		// 0.2.8 (decision of Alvaro): always required above the limit of the simplified invoice.
		return $wants_invoice || $total_cents > Settings::f2_limit_cents();
	}

	/**
	 * Validation message for a value ('' when valid or empty).
	 *
	 * @param string $value   Value.
	 * @param string $country Billing country.
	 */
	public static function error_for( string $value, string $country ): string {
		if ( '' === trim( $value ) ) {
			return '';
		}
		$result = ( new Validator() )->validate( $value, '' === $country ? 'ES' : $country );
		if ( $result->is_valid() ) {
			return '';
		}
		$spanish = 'ES' === $country || '' === $country || 'spanish_nif' === $result->reason;
		return $spanish
			? __( 'The tax ID is not a valid Spanish NIF, NIE or CIF. Check the number and the control letter.', 'factova' )
			: __( 'The tax ID is not valid for the billing country. For EU companies, type the VAT number with its country prefix (for example DE123456789).', 'factova' );
	}

	/**
	 * Message when the tax id is missing.
	 */
	public static function required_message(): string {
		return sprintf(
			/* translators: %s: amount, e.g. 400,00 €. */
			__( 'Please enter your tax ID (NIF/NIE/CIF or EU VAT number). It is required for a complete invoice and for orders above %s.', 'factova' ),
			wp_strip_all_tags( wc_price( Settings::f2_limit_cents() / 100 ) )
		);
	}

	/**
	 * Regular expression (no delimiters) matching decimal integer strings strictly greater than $n.
	 * Used in the JSON Schema rules because WooCommerce 10.0 sends `cart.totals.total_price` as a
	 * string and 11.x as an integer.
	 *
	 * @param int $n Non-negative integer.
	 */
	public static function greater_than_pattern( int $n ): string {
		$digits = (string) $n;
		$length = strlen( $digits );
		$parts  = array( '[1-9]\d{' . $length . ',}' );
		for ( $i = 0; $i < $length; $i++ ) {
			$current = (int) $digits[ $i ];
			if ( $current < 9 ) {
				$prefix  = substr( $digits, 0, $i );
				$rest    = $length - $i - 1;
				$first   = ( 0 === $i ) ? max( 1, $current + 1 ) : $current + 1;
				$parts[] = $prefix . '[' . $first . '-9]' . ( $rest > 0 ? '\d{' . $rest . '}' : '' );
			}
		}
		return '^(' . implode( '|', $parts ) . ')$';
	}
}
