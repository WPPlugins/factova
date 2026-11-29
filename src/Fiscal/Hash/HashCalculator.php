<?php
/**
 * Hash (huella) of the billing records.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Hash;

use Factova\Fiscal\Format;
use Factova\Fiscal\Records\AltaRecord;
use Factova\Fiscal\Records\AnulacionRecord;

defined( 'ABSPATH' ) || exit;

/**
 * Implements «Detalle de las especificaciones técnicas para generación de la huella o hash de los
 * registros de facturación», v0.1.2 (27-08-2024) [V]:
 *
 * - Fields, in this order, alta: IDEmisorFactura, NumSerieFactura, FechaExpedicionFactura,
 *   TipoFactura, CuotaTotal, ImporteTotal, Huella (previous record), FechaHoraHusoGenRegistro.
 * - Anulación: IDEmisorFacturaAnulada, NumSerieFacturaAnulada, FechaExpedicionFacturaAnulada,
 *   Huella (previous record), FechaHoraHusoGenRegistro.
 * - `nombre=valor` joined with `&`; values trimmed; an absent value leaves `nombre=`.
 * - UTF-8 bytes, SHA-256, uppercase hexadecimal (64 characters).
 *
 * The values come from Format, the same formatter that writes the XML.
 * Sealed in the container: no filter or add-on can change it.
 *
 * @since 0.1.0
 */
final class HashCalculator {

	/**
	 * Hash of an alta record.
	 *
	 * @param AltaRecord $record Record.
	 */
	public function alta( AltaRecord $record ): HashResult {
		return self::from_fields(
			array(
				'IDEmisorFactura'          => $record->id->issuer_nif,
				'NumSerieFactura'          => $record->id->num_serie,
				'FechaExpedicionFactura'   => $record->id->issue_date_string(),
				'TipoFactura'              => $record->type->value,
				'CuotaTotal'               => Format::amount( $record->quota_total ),
				'ImporteTotal'             => Format::amount( $record->amount_total ),
				'Huella'                   => $record->chain->previous_hash,
				'FechaHoraHusoGenRegistro' => Format::date_time( $record->generated_at ),
			)
		);
	}

	/**
	 * Hash of an anulación record.
	 *
	 * @param AnulacionRecord $record Record.
	 */
	public function anulacion( AnulacionRecord $record ): HashResult {
		return self::from_fields(
			array(
				'IDEmisorFacturaAnulada'        => $record->cancelled->issuer_nif,
				'NumSerieFacturaAnulada'        => $record->cancelled->num_serie,
				'FechaExpedicionFacturaAnulada' => $record->cancelled->issue_date_string(),
				'Huella'                        => $record->chain->previous_hash,
				'FechaHoraHusoGenRegistro'      => Format::date_time( $record->generated_at ),
			)
		);
	}

	/**
	 * Hash from already-formatted fields, in order. Also used by the chain verifier to recompute
	 * the hash from a stored XML fragment.
	 *
	 * @param array<string, string|null> $fields Field name => value, in the order of the specification.
	 */
	public static function from_fields( array $fields ): HashResult {
		$pairs = array();
		foreach ( $fields as $name => $value ) {
			$pairs[] = $name . '=' . trim( (string) $value );
		}
		$input = implode( '&', $pairs );
		return new HashResult( $input, strtoupper( hash( 'sha256', $input ) ) );
	}
}
