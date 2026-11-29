<?php
/**
 * Tax rate.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal;

defined( 'ABSPATH' ) || exit;

/**
 * Percentage rate stored in hundredths of a percent (21 % = 2100; 5.2 % = 520).
 *
 * XSD `Tipo2.2Type`: up to three integer digits and two decimals, no sign [V].
 *
 * @since 0.1.0
 */
final class Rate {

	/**
	 * Hundredths of a percent.
	 *
	 * @var int
	 */
	private int $hundredths;

	/**
	 * Constructor.
	 *
	 * @param int $hundredths Hundredths of a percent.
	 * @throws FiscalException When out of range.
	 */
	private function __construct( int $hundredths ) {
		if ( $hundredths < 0 || $hundredths > 99999 ) {
			throw new FiscalException( 'rate_range', 'Rate out of the range admitted by the AEAT schema.' );
		}
		$this->hundredths = $hundredths;
	}

	/**
	 * From hundredths of a percent.
	 *
	 * @param int $hundredths Hundredths of a percent.
	 */
	public static function of_hundredths( int $hundredths ): self {
		return new self( $hundredths );
	}

	/**
	 * Parses "21", "5.2", "1.75", "0".
	 *
	 * @param string $value Percentage with a dot and up to two decimals.
	 * @throws FiscalException When the format is invalid.
	 */
	public static function from_decimal( string $value ): self {
		$value = trim( $value );
		if ( ! preg_match( '/^(\d{1,3})(?:\.(\d{1,2}))?$/', $value, $m ) ) {
			throw new FiscalException( 'rate_format', 'Invalid rate format.' );
		}
		return new self( (int) $m[1] * 100 + (int) str_pad( $m[2] ?? '', 2, '0' ) );
	}

	/**
	 * Hundredths of a percent.
	 */
	public function hundredths(): int {
		return $this->hundredths;
	}

	/**
	 * Whether both rates are equal.
	 *
	 * @param Rate $other Other rate.
	 */
	public function equals( Rate $other ): bool {
		return $this->hundredths === $other->hundredths;
	}
}
