<?php
/**
 * Fiscal mapping of one WooCommerce tax rate or tax-free scenario.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Tax;

use Factova\Fiscal\Codes\Exemption;
use Factova\Fiscal\Codes\Qualification;
use Factova\Fiscal\Codes\RegimeKey;
use Factova\Fiscal\Codes\Tax;

defined( 'ABSPATH' ) || exit;

/**
 * Impuesto, ClaveRegimen and CalificacionOperacion or OperacionExenta (lists L1, L8A, L9, L10) [V],
 * plus who reviewed it and when. Only a reviewed mapping can issue (ARCHITECTURE § 4.6).
 *
 * @since 0.3.0
 */
final class TaxMapping {

	/**
	 * Constructor.
	 *
	 * @param Tax                $tax           Impuesto.
	 * @param RegimeKey          $regime        ClaveRegimen.
	 * @param Qualification|null $qualification CalificacionOperacion.
	 * @param Exemption|null     $exemption     OperacionExenta.
	 * @param int                $reviewed_by   User who ticked "Reviewed" (0 = not reviewed).
	 * @param string             $reviewed_at   When (UTC), '' if not reviewed.
	 */
	public function __construct(
		public readonly Tax $tax,
		public readonly RegimeKey $regime,
		public readonly ?Qualification $qualification,
		public readonly ?Exemption $exemption,
		public readonly int $reviewed_by = 0,
		public readonly string $reviewed_at = ''
	) {
	}

	/**
	 * Whether the merchant reviewed it.
	 */
	public function is_reviewed(): bool {
		return $this->reviewed_by > 0 && '' !== $this->reviewed_at;
	}

	/**
	 * Whether the line carries a tax rate and a quota (S1/S2).
	 */
	public function is_taxed(): bool {
		return null !== $this->qualification && ! $this->qualification->is_not_subject();
	}

	/**
	 * As stored.
	 *
	 * @return array<string, string|int|null>
	 */
	public function to_array(): array {
		return array(
			'impuesto'      => $this->tax->value,
			'clave_regimen' => $this->regime->value,
			'calificacion'  => $this->qualification?->value,
			'exencion'      => $this->exemption?->value,
			'reviewed_by'   => $this->reviewed_by,
			'reviewed_at'   => $this->reviewed_at,
		);
	}

	/**
	 * From storage (null when invalid).
	 *
	 * @param array<string, mixed> $data Data.
	 */
	public static function from_array( array $data ): ?self {
		$tax    = Tax::tryFrom( (string) ( $data['impuesto'] ?? '' ) );
		$regime = RegimeKey::tryFrom( (string) ( $data['clave_regimen'] ?? '' ) );
		$q      = Qualification::tryFrom( (string) ( $data['calificacion'] ?? '' ) );
		$e      = Exemption::tryFrom( (string) ( $data['exencion'] ?? '' ) );
		if ( null === $tax || null === $regime || ( null === $q ) === ( null === $e ) ) {
			return null;
		}
		return new self( $tax, $regime, $q, $e, (int) ( $data['reviewed_by'] ?? 0 ), (string) ( $data['reviewed_at'] ?? '' ) );
	}
}
