<?php
/**
 * Result of validating a tax identifier.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\TaxId;

use Factova\Fiscal\Codes\IdType;
use Factova\Fiscal\Records\OtherId;

defined( 'ABSPATH' ) || exit;

/**
 * Normalised identifier, its kind and how it goes into the record (`NIF` or `IDOtro`).
 *
 * @since 0.1.0
 */
final class TaxIdResult {

	public const KIND_DNI     = 'dni';
	public const KIND_NIE     = 'nie';
	public const KIND_CIF     = 'cif';
	public const KIND_KLM     = 'klm';
	public const KIND_EU_VAT  = 'eu_vat';
	public const KIND_FOREIGN = 'foreign';
	public const KIND_INVALID = 'invalid';

	/**
	 * Constructor.
	 *
	 * @param string      $kind       One of the KIND_* constants.
	 * @param string      $normalized Normalised value (uppercase, no separators).
	 * @param string|null $country    ISO country of a foreign identifier.
	 * @param string      $reason     Reason when invalid.
	 */
	public function __construct(
		public readonly string $kind,
		public readonly string $normalized,
		public readonly ?string $country = null,
		public readonly string $reason = ''
	) {
	}

	/**
	 * Whether the identifier is valid.
	 */
	public function is_valid(): bool {
		return self::KIND_INVALID !== $this->kind;
	}

	/**
	 * Whether it is a Spanish NIF (goes in the `NIF` element).
	 */
	public function is_spanish(): bool {
		return in_array( $this->kind, array( self::KIND_DNI, self::KIND_NIE, self::KIND_CIF, self::KIND_KLM ), true );
	}

	/**
	 * Spanish NIF or null.
	 */
	public function nif(): ?string {
		return $this->is_spanish() ? $this->normalized : null;
	}

	/**
	 * `IDOtro` for non-Spanish identifiers, or null.
	 *
	 * EU VAT numbers go as IDType 02 without CodigoPais, which is optional for 02 (validations
	 * 3.1.3.13) [V] and avoids error 1122 for Greece (prefix EL, ISO code GR). Other foreign ids go as
	 * IDType 04 with the billing country [ASESOR].
	 */
	public function other_id(): ?OtherId {
		if ( self::KIND_EU_VAT === $this->kind ) {
			return new OtherId( IdType::VAT_NUMBER, $this->normalized );
		}
		if ( self::KIND_FOREIGN === $this->kind && null !== $this->country ) {
			return new OtherId( IdType::RESIDENCE_COUNTRY, $this->normalized, $this->country );
		}
		return null;
	}
}
