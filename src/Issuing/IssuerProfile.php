<?php
/**
 * Issuer profile.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Issuing;

use Factova\Fiscal\Records\InvoiceId;

defined( 'ABSPATH' ) || exit;

/**
 * The obligado: id, NIF, name and the time zone of its tax domicile (ARCHITECTURE § 4.7).
 *
 * @since 0.2.0
 */
final class IssuerProfile {

	/**
	 * Constructor.
	 *
	 * @param int    $id       factova_issuers.id.
	 * @param string $nif      NIF.
	 * @param string $name     Name.
	 * @param string $timezone Time zone (Europe/Madrid in common territory; Atlantic/Canary from 1.1).
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $nif,
		public readonly string $name,
		public readonly string $timezone = 'Europe/Madrid'
	) {
		InvoiceId::assert_nif( $nif );
	}

	/**
	 * Time zone.
	 */
	public function tz(): \DateTimeZone {
		return new \DateTimeZone( $this->timezone );
	}

	/**
	 * From a factova_issuers row.
	 *
	 * @param array<string, string|null> $row Row.
	 */
	public static function from_row( array $row ): self {
		$tz = 'canarias' === ( $row['tax_territory'] ?? 'common' ) ? 'Atlantic/Canary' : 'Europe/Madrid';
		return new self( (int) $row['id'], (string) $row['nif'], (string) $row['name'], $tz );
	}
}
