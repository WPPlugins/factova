<?php
/**
 * Invoice identifier (IDFactura).
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Records;

use Factova\Fiscal\FiscalException;
use Factova\Fiscal\Format;

defined( 'ABSPATH' ) || exit;

/**
 * NIF of the issuer + series and number + issue date: the unique key of a record at the AEAT
 * (web services spec § 3) [V].
 *
 * @since 0.1.0
 */
final class InvoiceId {

	/**
	 * Characters forbidden in NumSerieFactura besides those outside ASCII 32-126:
	 * " ' < > = (validations 3.1.3.1, v1.1.4) [V].
	 */
	private const FORBIDDEN_SERIES_CHARS = array( '"', "'", '<', '>', '=' );

	/**
	 * Constructor.
	 *
	 * @param string             $issuer_nif NIF of the issuer (9 characters, XSD `NIFType`).
	 * @param string             $num_serie  Series and number (1-60 printable ASCII characters).
	 * @param \DateTimeImmutable $issue_date Issue date (only the calendar day is used).
	 * @throws FiscalException When a value breaks the schema or the validations.
	 */
	public function __construct(
		public readonly string $issuer_nif,
		public readonly string $num_serie,
		public readonly \DateTimeImmutable $issue_date
	) {
		self::assert_nif( $issuer_nif );
		self::assert_num_serie( $num_serie );
	}

	/**
	 * Issue date as DD-MM-AAAA.
	 */
	public function issue_date_string(): string {
		return Format::date( $this->issue_date );
	}

	/**
	 * Validates the shape of a NIF field (XSD length 9; uppercase letters and digits).
	 *
	 * @param string $nif NIF.
	 * @throws FiscalException When invalid.
	 */
	public static function assert_nif( string $nif ): void {
		if ( ! preg_match( '/^[A-Z0-9]{9}$/', $nif ) ) {
			throw new FiscalException( 'nif_format', 'A NIF must have 9 uppercase letters or digits.' );
		}
	}

	/**
	 * Validates NumSerieFactura.
	 *
	 * @param string $num_serie Series and number.
	 * @throws FiscalException When invalid.
	 */
	public static function assert_num_serie( string $num_serie ): void {
		$length = strlen( $num_serie );
		if ( $length < 1 || $length > 60 ) {
			throw new FiscalException( 'num_serie_length', 'NumSerieFactura must have between 1 and 60 characters.' );
		}
		if ( trim( $num_serie ) !== $num_serie ) {
			throw new FiscalException( 'num_serie_spaces', 'NumSerieFactura cannot start or end with spaces.' );
		}
		if ( ! preg_match( '/^[\x20-\x7E]+$/', $num_serie ) ) {
			throw new FiscalException( 'num_serie_chars', 'NumSerieFactura only admits printable ASCII characters (32-126).' );
		}
		foreach ( self::FORBIDDEN_SERIES_CHARS as $char ) {
			if ( str_contains( $num_serie, $char ) ) {
				throw new FiscalException( 'num_serie_chars', 'NumSerieFactura cannot contain " \' < > or =.' );
			}
		}
	}
}
