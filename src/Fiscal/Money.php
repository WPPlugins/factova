<?php
/**
 * Money in euro cents.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable amount in integer cents. Never float (ARCHITECTURE § 4.6).
 *
 * Range: the XSD `ImporteSgn12.2Type` admits up to 12 integer digits, so |amount| < 10^14 cents [V].
 *
 * @since 0.1.0
 */
final class Money {

	/**
	 * Largest absolute value accepted by the XSD (999,999,999,999.99), in cents.
	 */
	public const MAX_ABS_CENTS = 99999999999999;

	/**
	 * Amount in cents.
	 *
	 * @var int
	 */
	private int $cents;

	/**
	 * Constructor.
	 *
	 * @param int $cents Amount in cents.
	 * @throws FiscalException When the amount does not fit the XSD.
	 */
	private function __construct( int $cents ) {
		if ( $cents > self::MAX_ABS_CENTS || $cents < -self::MAX_ABS_CENTS ) {
			throw new FiscalException( 'amount_range', 'Amount out of the range admitted by the AEAT schema.' );
		}
		$this->cents = $cents;
	}

	/**
	 * From cents.
	 *
	 * @param int $cents Amount in cents.
	 */
	public static function of_cents( int $cents ): self {
		return new self( $cents );
	}

	/**
	 * Zero.
	 */
	public static function zero(): self {
		return new self( 0 );
	}

	/**
	 * Parses a decimal string with a dot and up to two decimals ("123", "-12.3", "0.40").
	 *
	 * @param string $value Decimal string.
	 * @throws FiscalException When the string is not a valid amount.
	 */
	public static function from_decimal( string $value ): self {
		$value = trim( $value );
		if ( ! preg_match( '/^([+-])?(\d{1,12})(?:\.(\d{1,2}))?$/', $value, $m ) ) {
			throw new FiscalException( 'amount_format', 'Invalid amount format.' );
		}
		$cents = (int) $m[2] * 100 + (int) str_pad( $m[3] ?? '', 2, '0' );
		return new self( '-' === $m[1] ? -$cents : $cents );
	}

	/**
	 * Amount in cents.
	 */
	public function cents(): int {
		return $this->cents;
	}

	/**
	 * Sum.
	 *
	 * @param Money $other Other amount.
	 */
	public function plus( Money $other ): self {
		return new self( $this->cents + $other->cents );
	}

	/**
	 * Difference.
	 *
	 * @param Money $other Other amount.
	 */
	public function minus( Money $other ): self {
		return new self( $this->cents - $other->cents );
	}

	/**
	 * Opposite sign.
	 */
	public function negate(): self {
		return new self( -$this->cents );
	}

	/**
	 * Absolute value.
	 */
	public function abs(): self {
		return new self( abs( $this->cents ) );
	}

	/**
	 * Whether it is zero.
	 */
	public function is_zero(): bool {
		return 0 === $this->cents;
	}

	/**
	 * Whether it is negative.
	 */
	public function is_negative(): bool {
		return $this->cents < 0;
	}

	/**
	 * Whether both amounts are equal.
	 *
	 * @param Money $other Other amount.
	 */
	public function equals( Money $other ): bool {
		return $this->cents === $other->cents;
	}

	/**
	 * Applies a percentage rate, rounding half away from zero to the cent.
	 *
	 * @param Rate $rate Rate.
	 */
	public function apply_rate( Rate $rate ): self {
		// cents × hundredths of a percent / 10000, with integer half-up rounding.
		$product = $this->cents * $rate->hundredths();
		$sign    = $product < 0 ? -1 : 1;
		$abs     = abs( $product );
		$result  = intdiv( $abs, 10000 );
		if ( ( $abs % 10000 ) * 2 >= 10000 ) {
			++$result;
		}
		return new self( $sign * $result );
	}

	/**
	 * Sum of amounts.
	 *
	 * @param Money ...$amounts Amounts.
	 */
	public static function sum( Money ...$amounts ): self {
		$total = 0;
		foreach ( $amounts as $amount ) {
			$total += $amount->cents;
		}
		return new self( $total );
	}
}
