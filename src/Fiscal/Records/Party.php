<?php
/**
 * Person or entity (PersonaFisicaJuridicaType).
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Records;

use Factova\Fiscal\FiscalException;
use Factova\Fiscal\Format;

defined( 'ABSPATH' ) || exit;

/**
 * Name plus either a Spanish NIF or an IDOtro (XSD `PersonaFisicaJuridicaType`) [V].
 *
 * @since 0.1.0
 */
final class Party {

	/**
	 * Name or company name, sanitised and truncated to 120 characters.
	 *
	 * @var string
	 */
	public readonly string $name;

	/**
	 * Constructor.
	 *
	 * @param string       $name     Name (max. 120 characters after sanitising).
	 * @param string|null  $nif      Spanish NIF.
	 * @param OtherId|null $other_id Alternative identifier.
	 * @throws FiscalException When both or neither identifier are given, or the name is empty.
	 */
	public function __construct(
		string $name,
		public readonly ?string $nif = null,
		public readonly ?OtherId $other_id = null
	) {
		$this->name = Format::text( $name, 120 );
		if ( '' === $this->name ) {
			throw new FiscalException( 'party_name', 'NombreRazon cannot be empty.' );
		}
		if ( ( null === $nif ) === ( null === $other_id ) ) {
			throw new FiscalException( 'party_id', 'Exactly one of NIF or IDOtro is required.' );
		}
		if ( null !== $nif ) {
			InvoiceId::assert_nif( $nif );
		}
	}
}
