<?php
/**
 * Tax breakdown line (DetalleDesglose).
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Records;

use Factova\Fiscal\Codes\Exemption;
use Factova\Fiscal\Codes\Qualification;
use Factova\Fiscal\Codes\RegimeKey;
use Factova\Fiscal\Codes\Tax;
use Factova\Fiscal\FiscalException;
use Factova\Fiscal\Money;
use Factova\Fiscal\Rate;

defined( 'ABSPATH' ) || exit;

/**
 * One `DetalleDesglose` (XSD `DetalleType`) [V]. Business rules between fields live in
 * Rules\RecordRules; the constructor only enforces the XSD choice.
 *
 * @since 0.1.0
 */
final class BreakdownLine {

	/**
	 * Constructor.
	 *
	 * @param Tax                $tax           Impuesto (written even for IVA, explicit is clearer).
	 * @param RegimeKey|null     $regime        ClaveRegimen.
	 * @param Qualification|null $qualification CalificacionOperacion (XSD choice with $exemption).
	 * @param Exemption|null     $exemption     OperacionExenta.
	 * @param Rate|null          $rate          TipoImpositivo.
	 * @param Money              $base          BaseImponibleOimporteNoSujeto.
	 * @param Money|null         $quota         CuotaRepercutida.
	 * @param Rate|null          $re_rate       TipoRecargoEquivalencia.
	 * @param Money|null         $re_quota      CuotaRecargoEquivalencia.
	 * @throws FiscalException When both or neither of qualification and exemption are given.
	 */
	public function __construct(
		public readonly Tax $tax,
		public readonly ?RegimeKey $regime,
		public readonly ?Qualification $qualification,
		public readonly ?Exemption $exemption,
		public readonly ?Rate $rate,
		public readonly Money $base,
		public readonly ?Money $quota = null,
		public readonly ?Rate $re_rate = null,
		public readonly ?Money $re_quota = null
	) {
		if ( ( null === $qualification ) === ( null === $exemption ) ) {
			throw new FiscalException( 'breakdown_choice', 'Exactly one of CalificacionOperacion or OperacionExenta is required.' );
		}
		if ( ( null === $re_rate ) !== ( null === $re_quota ) ) {
			throw new FiscalException( 'breakdown_re', 'TipoRecargoEquivalencia and CuotaRecargoEquivalencia go together.' );
		}
	}

	/**
	 * Quota plus surcharge quota (zero when absent).
	 */
	public function total_quota(): Money {
		return Money::sum( $this->quota ?? Money::zero(), $this->re_quota ?? Money::zero() );
	}
}
