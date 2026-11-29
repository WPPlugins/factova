<?php
/**
 * Business rules of the billing records.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Rules;

use Factova\Fiscal\Codes\Exemption;
use Factova\Fiscal\Codes\IdType;
use Factova\Fiscal\Codes\InvoiceType;
use Factova\Fiscal\Codes\PreviousRejection;
use Factova\Fiscal\Codes\Qualification;
use Factova\Fiscal\Codes\RectificationType;
use Factova\Fiscal\Codes\RegimeKey;
use Factova\Fiscal\Codes\Tax;
use Factova\Fiscal\Money;
use Factova\Fiscal\Rate;
use Factova\Fiscal\Records\AltaRecord;
use Factova\Fiscal\Records\AnulacionRecord;
use Factova\Fiscal\Records\BreakdownLine;

defined( 'ABSPATH' ) || exit;

/**
 * Rules between fields from «Validaciones y errores» v1.2.2 (08-04-2026), sections 3.1.3 and
 * 3.1.4 [V]. Where the AEAT only *accepts with errors* (sums of CuotaTotal and ImporteTotal) we are
 * stricter: the totals must be exact, because we compute them ourselves.
 *
 * The validator only reports; the issuing layer (L2) refuses to generate a record with violations.
 *
 * @since 0.1.0
 */
final class RecordRules {

	/**
	 * Earliest FechaExpedicionFactura: entry into force of the Orden (validations 3.1.3.1) [V].
	 */
	public const MIN_ISSUE_DATE = '2024-10-28';

	/**
	 * Tolerance between quota and base × rate, in cents (validations 15.7, ±10.00 €) [V].
	 */
	public const QUOTA_TOLERANCE_CENTS = 1000;

	/**
	 * F2 ceiling checked by the AEAT: 3,000.00 € + 10.00 € margin (validations 15.8) [V].
	 */
	public const F2_AEAT_MAX_CENTS = 301000;

	/**
	 * Validates an alta record.
	 *
	 * @param AltaRecord         $r   Record.
	 * @param \DateTimeImmutable $now Current moment (issuer time zone).
	 * @return RuleViolation[]
	 */
	public function validate_alta( AltaRecord $r, \DateTimeImmutable $now ): array {
		$v    = array();
		$type = $r->type;

		// 3.1.3.1 IDFactura dates.
		$issue = $r->id->issue_date->format( 'Y-m-d' );
		if ( $issue > $now->format( 'Y-m-d' ) ) {
			$v[] = new RuleViolation( 'issue_date_future', 'AEAT 3.1.3.1', 'FechaExpedicionFactura cannot be later than today.' );
		}
		if ( $issue < self::MIN_ISSUE_DATE ) {
			$v[] = new RuleViolation( 'issue_date_min', 'AEAT 3.1.3.1', 'FechaExpedicionFactura cannot be earlier than 28-10-2024.' );
		}

		// 3.1.3.2 RechazoPrevio.
		if ( PreviousRejection::NOT_IN_AEAT === $r->previous_rejection && ! $r->correction ) {
			$v[] = new RuleViolation( 'rechazo_x_without_subsanacion', 'AEAT 3.1.3.2', 'RechazoPrevio X requires Subsanacion S.' );
		}
		if ( PreviousRejection::YES === $r->previous_rejection && ! $r->correction ) {
			$v[] = new RuleViolation( 'rechazo_s_without_subsanacion', 'AEAT 3.1.3.2', 'RechazoPrevio S requires Subsanacion S.' );
		}

		// 3.1.3.3-6 Corrective and substitute invoices.
		if ( $type->is_rectificative() !== ( null !== $r->rectification_type ) ) {
			$v[] = new RuleViolation( 'rectification_type', 'AEAT 3.1.3.3', 'TipoRectificativa is mandatory for R1-R5 and forbidden otherwise.' );
		}
		if ( $r->rectified && ! $type->is_rectificative() ) {
			$v[] = new RuleViolation( 'rectified_not_r', 'AEAT 3.1.3.4', 'FacturasRectificadas is only allowed in R1-R5.' );
		}
		if ( $type->is_rectificative() && ! $r->rectified ) {
			$v[] = new RuleViolation( 'rectified_missing', 'factova', 'A corrective invoice must reference the invoice it corrects.' );
		}
		if ( $r->substituted && InvoiceType::F3 !== $type ) {
			$v[] = new RuleViolation( 'substituted_not_f3', 'AEAT 3.1.3.5', 'FacturasSustituidas is only allowed in F3.' );
		}
		if ( InvoiceType::F3 === $type && ! $r->substituted ) {
			$v[] = new RuleViolation( 'substituted_missing', 'factova', 'An F3 must list the simplified invoices it replaces.' );
		}
		$is_substitution = RectificationType::SUBSTITUTION === $r->rectification_type;
		$has_amounts     = null !== $r->rectified_amounts;
		if ( $has_amounts !== $is_substitution ) {
			$v[] = new RuleViolation( 'importe_rectificacion', 'AEAT 3.1.3.6', 'ImporteRectificacion is mandatory if and only if TipoRectificativa is S.' );
		}

		// 3.1.3.7 FechaOperacion.
		if ( null !== $r->operation_date ) {
			$op = $r->operation_date->format( 'Y-m-d' );
			if ( $op < $now->modify( '-20 years' )->format( 'Y-m-d' ) || (int) $r->operation_date->format( 'Y' ) > (int) $now->format( 'Y' ) + 1 ) {
				$v[] = new RuleViolation( 'operation_date_range', 'AEAT 3.1.3.7', 'FechaOperacion must be within the last 20 years and not after next year.' );
			}
			$pending = $this->has_regime( $r, RegimeKey::PUBLIC_WORKS_PENDING ) || $this->has_regime( $r, RegimeKey::SUCCESSIVE_PENDING );
			if ( ! $pending && $op > $now->format( 'Y-m-d' ) ) {
				$v[] = new RuleViolation( 'operation_date_future', 'AEAT 3.1.3.7', 'FechaOperacion can only be in the future with ClaveRegimen 14 or 15.' );
			}
			if ( ! $pending && $issue < $op ) {
				$v[] = new RuleViolation( 'issue_before_operation', 'AEAT 3.1.3.1', 'FechaExpedicionFactura can only be earlier than FechaOperacion with ClaveRegimen 14 or 15.' );
			}
		}

		// 3.1.3.8-9 Simplified-invoice flags.
		if ( $r->simplified_art_7273 && ! in_array( $type, array( InvoiceType::F1, InvoiceType::F3, InvoiceType::R1, InvoiceType::R2, InvoiceType::R3, InvoiceType::R4 ), true ) ) {
			$v[] = new RuleViolation( 'art_7273', 'AEAT 3.1.3.8', 'FacturaSimplificadaArt7273 = S only in F1, F3 and R1-R4.' );
		}
		if ( $r->no_recipient_art_61d && ! $type->is_simplified() ) {
			$v[] = new RuleViolation( 'art_61d', 'AEAT 3.1.3.9', 'FacturaSinIdentifDestinatarioArt61d = S only in F2 and R5.' );
		}

		// 3.1.3.13 Destinatarios.
		if ( $type->requires_recipient() && ! $r->recipients ) {
			$v[] = new RuleViolation( 'recipient_missing', 'AEAT 3.1.3.13', 'Destinatarios is mandatory in F1, F3 and R1-R4.' );
		}
		if ( $type->forbids_recipient() && $r->recipients ) {
			$v[] = new RuleViolation( 'recipient_forbidden', 'AEAT 3.1.3.13', 'Destinatarios is forbidden in F2 and R5.' );
		}
		foreach ( $r->recipients as $party ) {
			if ( null !== $party->other_id && IdType::VAT_NUMBER === $party->other_id->id_type && ! $type->requires_recipient() ) {
				$v[] = new RuleViolation( 'recipient_vat_type', 'AEAT 3.1.3.13', 'IDType 02 is only allowed in F1, F3 and R1-R4.' );
			}
		}

		// 3.1.3.14 Cupon.
		if ( $r->coupon && ! in_array( $type, array( InvoiceType::R1, InvoiceType::R5 ), true ) ) {
			$v[] = new RuleViolation( 'coupon', 'AEAT 3.1.3.14', 'Cupon = S only in R1 and R5.' );
		}

		// 3.1.3.15 Breakdown lines.
		$is_diff_or_r23 = RectificationType::DIFFERENCES === $r->rectification_type || in_array( $type, array( InvoiceType::R2, InvoiceType::R3 ), true );
		$operation_day  = ( $r->operation_date ?? $r->id->issue_date )->format( 'Y-m-d' );
		foreach ( $r->breakdown as $index => $line ) {
			foreach ( $this->validate_line( $line, $r, $operation_day, $is_diff_or_r23 ) as $violation ) {
				$v[] = new RuleViolation( $violation->code, $violation->source, sprintf( 'DetalleDesglose %d: %s', $index + 1, $violation->message ) );
			}
		}

		// 15.8 F2 ceiling.
		if ( InvoiceType::F2 === $type && ! $r->no_recipient_art_61d ) {
			$gross = Money::zero();
			foreach ( $r->breakdown as $line ) {
				$gross = $gross->plus( $line->base )->plus( $line->quota ?? Money::zero() );
			}
			if ( $gross->cents() > self::F2_AEAT_MAX_CENTS ) {
				$v[] = new RuleViolation( 'f2_ceiling', 'AEAT 3.1.3.15.8', 'An F2 cannot exceed 3,000.00 € (base plus quota).' );
			}
		}

		// 16-17 Totals: exact (the AEAT tolerates ±10 € with "AceptadoConErrores").
		if ( ! $this->totals_exempt( $r ) ) {
			$quota  = Money::zero();
			$amount = Money::zero();
			foreach ( $r->breakdown as $line ) {
				$quota  = $quota->plus( $line->total_quota() );
				$amount = $amount->plus( $line->base )->plus( $line->total_quota() );
			}
			if ( ! $quota->equals( $r->quota_total ) ) {
				$v[] = new RuleViolation( 'cuota_total', 'AEAT 3.1.3.16 (exact in Factova)', 'CuotaTotal must equal the sum of CuotaRepercutida and CuotaRecargoEquivalencia.' );
			}
			if ( ! $amount->equals( $r->amount_total ) ) {
				$v[] = new RuleViolation( 'importe_total', 'AEAT 3.1.3.17 (exact in Factova)', 'ImporteTotal must equal the sum of bases, quotas and surcharges.' );
			}
		}

		// 3.1.3.18 Previous hash format (also enforced by ChainLink).
		if ( ! $r->chain->is_first() && ! preg_match( '/^[0-9A-F]{64}$/', $r->chain->previous_hash ) ) {
			$v[] = new RuleViolation( 'previous_hash', 'AEAT 3.1.3.18', 'The previous hash must be 64 uppercase hexadecimal characters.' );
		}

		// 3.1.3.20 FechaHoraHusoGenRegistro not in the future.
		if ( $r->generated_at > $now->modify( '+60 seconds' ) ) {
			$v[] = new RuleViolation( 'generated_future', 'AEAT 3.1.3.20', 'FechaHoraHusoGenRegistro cannot be later than now.' );
		}

		return $v;
	}

	/**
	 * Validates an anulación record.
	 *
	 * @param AnulacionRecord    $r   Record.
	 * @param \DateTimeImmutable $now Current moment.
	 * @return RuleViolation[]
	 */
	public function validate_anulacion( AnulacionRecord $r, \DateTimeImmutable $now ): array {
		$v = array();
		if ( ! $r->chain->is_first() && ! preg_match( '/^[0-9A-F]{64}$/', $r->chain->previous_hash ) ) {
			$v[] = new RuleViolation( 'previous_hash', 'AEAT 3.1.4.4', 'The previous hash must be 64 uppercase hexadecimal characters.' );
		}
		if ( $r->generated_at > $now->modify( '+60 seconds' ) ) {
			$v[] = new RuleViolation( 'generated_future', 'AEAT 3.1.4.6', 'FechaHoraHusoGenRegistro cannot be later than now.' );
		}
		return $v;
	}

	/**
	 * Rules of one DetalleDesglose (validations 15.1-15.7) [V].
	 *
	 * @param BreakdownLine $line           Line.
	 * @param AltaRecord    $r              Record.
	 * @param string        $operation_day  Y-m-d of FechaOperacion or, if absent, FechaExpedicionFactura.
	 * @param bool          $skip_quota_sum Whether the quota = base × rate check does not apply.
	 * @return RuleViolation[]
	 */
	private function validate_line( BreakdownLine $line, AltaRecord $r, string $operation_day, bool $skip_quota_sum ): array {
		$v       = array();
		$is_vat  = Tax::IVA === $line->tax;
		$is_igic = Tax::IGIC === $line->tax;
		$q       = $line->qualification;
		$e       = $line->exemption;
		$regime  = $line->regime;

		// 15.6 ClaveRegimen.
		if ( $line->tax->has_regime_key() && null === $regime ) {
			$v[] = new RuleViolation( 'regime_missing', 'AEAT 15.6', 'ClaveRegimen is mandatory for IVA, IGIC and IPSI.' );
		}
		if ( Tax::OTHER === $line->tax && null !== $regime ) {
			$v[] = new RuleViolation( 'regime_other_tax', 'AEAT 15.6', 'ClaveRegimen is not allowed with Impuesto 05.' );
		}
		if ( $is_vat && RegimeKey::IGIC_SIMPLIFIED === $regime ) {
			$v[] = new RuleViolation( 'regime_l8a', 'AEAT 15.6', 'ClaveRegimen 21 is not in list L8A (IVA).' );
		}

		// 15.5 Exemption.
		if ( null !== $e ) {
			if ( ! $is_igic && in_array( $e, array( Exemption::E7, Exemption::E8 ), true ) ) {
				$v[] = new RuleViolation( 'exemption_igic_only', 'AEAT 15.5', 'E7 and E8 are only valid for IGIC.' );
			}
			if ( ( $is_vat || $is_igic ) && RegimeKey::GENERAL === $regime && in_array( $e, array( Exemption::E2, Exemption::E3 ), true ) ) {
				$v[] = new RuleViolation( 'exemption_e2e3_general', 'AEAT 15.5', 'E2 and E3 are not allowed with ClaveRegimen 01.' );
			}
			if ( null !== $line->rate || null !== $line->quota || null !== $line->re_rate ) {
				$v[] = new RuleViolation( 'exemption_with_rate', 'AEAT 15.5', 'An exempt line cannot have TipoImpositivo, CuotaRepercutida or surcharge.' );
			}
			if ( $is_vat && Exemption::E5 === $e ) {
				foreach ( $r->recipients as $party ) {
					if ( null === $party->other_id ) {
						$v[] = new RuleViolation( 'exemption_e5_idotro', 'AEAT 15.5.1', 'With E5 the recipients must be identified with IDOtro.' );
						break;
					}
				}
			}
		}

		// 15.6.x per regime key (IVA or IGIC).
		if ( $is_vat || $is_igic ) {
			if ( RegimeKey::EXPORT === $regime && null === $e ) {
				$v[] = new RuleViolation( 'regime_02_exempt', 'AEAT 15.6.1', 'ClaveRegimen 02 only admits OperacionExenta.' );
			}
			if ( RegimeKey::REBU === $regime && null !== $q && Qualification::S1 !== $q ) {
				$v[] = new RuleViolation( 'regime_03', 'AEAT 15.6.2', 'ClaveRegimen 03 only admits S1 as CalificacionOperacion.' );
			}
			if ( RegimeKey::INVESTMENT_GOLD === $regime && null !== $q && Qualification::S2 !== $q ) {
				$v[] = new RuleViolation( 'regime_04', 'AEAT 15.6.3', 'ClaveRegimen 04 only admits S2 or OperacionExenta.' );
			}
			if ( RegimeKey::VAT_GROUP_ADVANCED === $regime ) {
				$v[] = new RuleViolation( 'regime_06_unsupported', 'AEAT 15.6.4', 'ClaveRegimen 06 needs BaseImponibleACoste, which Factova does not support.' );
			}
			if ( RegimeKey::CASH_ACCOUNTING === $regime && ( in_array( $q, array( Qualification::S2, Qualification::N1, Qualification::N2 ), true ) || in_array( $e, array( Exemption::E2, Exemption::E3, Exemption::E4, Exemption::E5 ), true ) ) ) {
				$v[] = new RuleViolation( 'regime_07', 'AEAT 15.6.5', 'ClaveRegimen 07 does not admit S2, N1, N2 or E2-E5.' );
			}
			if ( RegimeKey::IPSI_IGIC_OPERATIONS === $regime && Qualification::N2 !== $q ) {
				$v[] = new RuleViolation( 'regime_08', 'AEAT 15.6.6', 'ClaveRegimen 08 requires CalificacionOperacion N2.' );
			}
			if ( RegimeKey::THIRD_PARTY_FEES === $regime ) {
				$all_nif = array() !== $r->recipients && array() === array_filter( $r->recipients, static fn( $p ): bool => null === $p->nif );
				if ( Qualification::N1 !== $q || InvoiceType::F1 !== $r->type || ! $all_nif ) {
					$v[] = new RuleViolation( 'regime_10', 'AEAT 15.6.7', 'ClaveRegimen 10 requires N1, an F1 and recipients identified by NIF.' );
				}
			}
			if ( RegimeKey::PUBLIC_WORKS_PENDING === $regime ) {
				$ok_type  = in_array( $r->type, array( InvoiceType::F1, InvoiceType::R1, InvoiceType::R2, InvoiceType::R3, InvoiceType::R4 ), true );
				$ok_date  = null !== $r->operation_date && $r->operation_date > $r->id->issue_date;
				$ok_party = array() !== $r->recipients && array() === array_filter( $r->recipients, static fn( $p ): bool => null === $p->nif || ! in_array( $p->nif[0], array( 'P', 'Q', 'S', 'V' ), true ) );
				if ( ! $ok_type || ! $ok_date || ! $ok_party ) {
					$v[] = new RuleViolation( 'regime_14', 'AEAT 15.6.9', 'ClaveRegimen 14 requires F1/R1-R4, a later FechaOperacion and public-administration NIF recipients.' );
				}
			}
		}
		if ( $is_vat && RegimeKey::BUSINESS_PREMISES === $regime && ( null === $line->rate || 2100 !== $line->rate->hundredths() ) ) {
			$v[] = new RuleViolation( 'regime_11', 'AEAT 15.6.8', 'ClaveRegimen 11 only admits TipoImpositivo 21.' );
		}

		// 15.4 Qualification.
		if ( Qualification::S2 === $q ) {
			if ( ! $r->type->requires_recipient() ) {
				$v[] = new RuleViolation( 's2_type', 'AEAT 15.4', 'S2 is only allowed in F1, F3 and R1-R4.' );
			}
			if ( null === $line->rate || 0 !== $line->rate->hundredths() || null === $line->quota || ! $line->quota->is_zero() ) {
				$v[] = new RuleViolation( 's2_zero', 'AEAT 15.4', 'With S2, TipoImpositivo and CuotaRepercutida must be present and 0.' );
			}
		}
		if ( null !== $q && $q->is_not_subject() && $is_vat && ( null !== $line->rate || null !== $line->quota || null !== $line->re_rate ) ) {
			$v[] = new RuleViolation( 'not_subject_with_rate', 'AEAT 15.4', 'With N1/N2 there can be no TipoImpositivo, CuotaRepercutida or surcharge.' );
		}

		// 15.7 Quota.
		if ( Qualification::S1 !== $q && null !== $line->quota && ! $line->quota->is_zero() ) {
			$v[] = new RuleViolation( 'quota_not_s1', 'AEAT 15.7', 'CuotaRepercutida can only be non-zero with S1.' );
		}
		if ( Qualification::S1 === $q ) {
			if ( null === $line->rate || null === $line->quota ) {
				$v[] = new RuleViolation( 's1_rate_quota', 'AEAT 15.7', 'With S1, TipoImpositivo and CuotaRepercutida are mandatory.' );
			} elseif ( ! $skip_quota_sum ) {
				$expected = $line->base->apply_rate( $line->rate );
				if ( ! $line->quota->is_zero() && ! $line->base->is_zero() && $line->quota->is_negative() !== $line->base->is_negative() ) {
					$v[] = new RuleViolation( 'quota_sign', 'AEAT 15.7', 'CuotaRepercutida and the base must have the same sign.' );
				}
				if ( abs( $expected->cents() - $line->quota->cents() ) > self::QUOTA_TOLERANCE_CENTS ) {
					$v[] = new RuleViolation( 'quota_mismatch', 'AEAT 15.7', 'CuotaRepercutida differs from base × rate by more than 10.00 €.' );
				}
			}
			if ( $is_vat && null !== $line->rate && ! self::vat_rate_allowed( $line->rate, $operation_day ) ) {
				$v[] = new RuleViolation( 'vat_rate', 'AEAT 15.1', 'TipoImpositivo not admitted for IVA S1 on the operation date.' );
			}
			if ( $is_vat && null !== $line->rate && null !== $line->re_rate && ! self::re_rate_allowed( $line->rate, $line->re_rate, $operation_day ) ) {
				$v[] = new RuleViolation( 're_rate', 'AEAT 15.3', 'TipoRecargoEquivalencia not admitted for this TipoImpositivo.' );
			}
		}

		return $v;
	}

	/**
	 * IVA rates admitted with S1 (validations 15.1) [V].
	 *
	 * @param Rate   $rate Rate.
	 * @param string $day  Y-m-d of the operation.
	 */
	public static function vat_rate_allowed( Rate $rate, string $day ): bool {
		$h = $rate->hundredths();
		if ( in_array( $h, array( 0, 400, 1000, 2100 ), true ) ) {
			return true;
		}
		if ( 500 === $h ) {
			return $day >= '2022-07-01' && $day <= '2024-09-30';
		}
		if ( 200 === $h || 750 === $h ) {
			return $day >= '2024-10-01' && $day <= '2024-12-31';
		}
		return false;
	}

	/**
	 * Surcharge rates admitted for each IVA rate (validations 15.3) [V].
	 *
	 * @param Rate   $rate    IVA rate.
	 * @param Rate   $re_rate Surcharge rate.
	 * @param string $day     Y-m-d of the operation.
	 */
	public static function re_rate_allowed( Rate $rate, Rate $re_rate, string $day ): bool {
		$h  = $rate->hundredths();
		$re = $re_rate->hundredths();
		if ( ! in_array( $re, array( 0, 26, 50, 62, 100, 140, 175, 520 ), true ) ) {
			return false;
		}
		$q4_2024 = $day >= '2024-10-01' && $day <= '2024-12-31';
		switch ( $h ) {
			case 2100:
				return in_array( $re, array( 520, 175 ), true );
			case 1000:
				return 140 === $re;
			case 750:
				return 100 === $re && $q4_2024;
			case 500:
				return $day <= '2022-12-31' ? 50 === $re : 62 === $re;
			case 400:
				return 50 === $re;
			case 200:
				return 26 === $re && $q4_2024;
			case 0:
				return 0 === $re;
			default:
				return false;
		}
	}

	/**
	 * Whether a regime key appears in the breakdown.
	 *
	 * @param AltaRecord $r      Record.
	 * @param RegimeKey  $regime Key.
	 */
	private function has_regime( AltaRecord $r, RegimeKey $regime ): bool {
		foreach ( $r->breakdown as $line ) {
			if ( $regime === $line->regime ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the totals checks do not apply: ClaveRegimen 03, 05, 06, 08 or 09 (validations 16-17) [V].
	 *
	 * @param AltaRecord $r Record.
	 */
	private function totals_exempt( AltaRecord $r ): bool {
		foreach ( $r->breakdown as $line ) {
			if ( in_array( $line->regime, array( RegimeKey::REBU, RegimeKey::TRAVEL_AGENCIES, RegimeKey::VAT_GROUP_ADVANCED, RegimeKey::IPSI_IGIC_OPERATIONS, RegimeKey::TRAVEL_AGENCIES_AGENT ), true ) ) {
				return true;
			}
		}
		return false;
	}
}
