<?php
/**
 * XML fragment of a billing record.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Xml;

use Factova\Fiscal\Codes\Tax;
use Factova\Fiscal\Format;
use Factova\Fiscal\Hash\HashResult;
use Factova\Fiscal\Records\AltaRecord;
use Factova\Fiscal\Records\AnulacionRecord;
use Factova\Fiscal\Records\BreakdownLine;
use Factova\Fiscal\Records\ChainLink;
use Factova\Fiscal\Records\InvoiceId;
use Factova\Fiscal\Records\Party;
use Factova\Fiscal\Records\SoftwareIdentity;
use Factova\Fiscal\Xml\Schema\V1_0;

defined( 'ABSPATH' ) || exit;

/**
 * Writes `sum1:RegistroAlta` and `sum1:RegistroAnulacion` with XMLWriter, in the element order of
 * the XSD sequences [V]. The fragment declares its own namespace, so it can be stored once and
 * inserted byte by byte in any envelope (ARCHITECTURE D7).
 *
 * Escaping is done by XMLWriter, never by concatenation. Sealed in the container.
 *
 * @since 0.1.0
 */
final class RecordXmlBuilder {

	/**
	 * Schema version written by this builder.
	 */
	public function xsd_version(): string {
		return V1_0::VERSION;
	}

	/**
	 * `RegistroAlta` fragment.
	 *
	 * @param AltaRecord $record Record.
	 * @param HashResult $hash   Its hash (from HashCalculator::alta() on the same object).
	 */
	public function alta( AltaRecord $record, HashResult $hash ): string {
		$w = $this->start( 'RegistroAlta' );

		$this->el( $w, 'IDVersion', V1_0::VERSION );
		$this->invoice_id( $w, 'IDFactura', $record->id );
		$this->opt( $w, 'RefExterna', $record->external_ref );
		$this->el( $w, 'NombreRazonEmisor', $record->issuer_name );
		if ( $record->correction ) {
			$this->el( $w, 'Subsanacion', 'S' );
		}
		if ( null !== $record->previous_rejection ) {
			$this->el( $w, 'RechazoPrevio', $record->previous_rejection->value );
		}
		$this->el( $w, 'TipoFactura', $record->type->value );
		$this->opt( $w, 'TipoRectificativa', $record->rectification_type?->value );

		if ( $record->rectified ) {
			$this->open( $w, 'FacturasRectificadas' );
			foreach ( $record->rectified as $id ) {
				$this->invoice_id( $w, 'IDFacturaRectificada', $id );
			}
			$w->endElement();
		}
		if ( $record->substituted ) {
			$this->open( $w, 'FacturasSustituidas' );
			foreach ( $record->substituted as $id ) {
				$this->invoice_id( $w, 'IDFacturaSustituida', $id );
			}
			$w->endElement();
		}
		if ( null !== $record->rectified_amounts ) {
			$this->open( $w, 'ImporteRectificacion' );
			$this->el( $w, 'BaseRectificada', Format::amount( $record->rectified_amounts->base ) );
			$this->el( $w, 'CuotaRectificada', Format::amount( $record->rectified_amounts->quota ) );
			if ( null !== $record->rectified_amounts->re_quota ) {
				$this->el( $w, 'CuotaRecargoRectificado', Format::amount( $record->rectified_amounts->re_quota ) );
			}
			$w->endElement();
		}

		if ( null !== $record->operation_date ) {
			$this->el( $w, 'FechaOperacion', Format::date( $record->operation_date ) );
		}
		$this->el( $w, 'DescripcionOperacion', $record->description );
		if ( $record->simplified_art_7273 ) {
			$this->el( $w, 'FacturaSimplificadaArt7273', 'S' );
		}
		if ( $record->no_recipient_art_61d ) {
			$this->el( $w, 'FacturaSinIdentifDestinatarioArt61d', 'S' );
		}
		if ( $record->is_macrodato() ) {
			$this->el( $w, 'Macrodato', 'S' );
		}

		if ( $record->recipients ) {
			$this->open( $w, 'Destinatarios' );
			foreach ( $record->recipients as $party ) {
				$this->party( $w, 'IDDestinatario', $party );
			}
			$w->endElement();
		}
		if ( $record->coupon ) {
			$this->el( $w, 'Cupon', 'S' );
		}

		$this->open( $w, 'Desglose' );
		foreach ( $record->breakdown as $line ) {
			$this->breakdown_line( $w, $line );
		}
		$w->endElement();

		$this->el( $w, 'CuotaTotal', Format::amount( $record->quota_total ) );
		$this->el( $w, 'ImporteTotal', Format::amount( $record->amount_total ) );
		$this->chain( $w, $record->chain );
		$this->software( $w, $record->software );
		$this->el( $w, 'FechaHoraHusoGenRegistro', Format::date_time( $record->generated_at ) );
		$this->el( $w, 'TipoHuella', V1_0::HASH_TYPE_SHA256 );
		$this->el( $w, 'Huella', $hash->hash );

		return $this->finish( $w );
	}

	/**
	 * `RegistroAnulacion` fragment.
	 *
	 * @param AnulacionRecord $record Record.
	 * @param HashResult      $hash   Its hash (from HashCalculator::anulacion() on the same object).
	 */
	public function anulacion( AnulacionRecord $record, HashResult $hash ): string {
		$w = $this->start( 'RegistroAnulacion' );

		$this->el( $w, 'IDVersion', V1_0::VERSION );
		$this->open( $w, 'IDFactura' );
		$this->el( $w, 'IDEmisorFacturaAnulada', $record->cancelled->issuer_nif );
		$this->el( $w, 'NumSerieFacturaAnulada', $record->cancelled->num_serie );
		$this->el( $w, 'FechaExpedicionFacturaAnulada', $record->cancelled->issue_date_string() );
		$w->endElement();
		$this->opt( $w, 'RefExterna', $record->external_ref );
		if ( $record->without_prior ) {
			$this->el( $w, 'SinRegistroPrevio', 'S' );
		}
		if ( $record->previous_rejection ) {
			$this->el( $w, 'RechazoPrevio', 'S' );
		}
		$this->chain( $w, $record->chain );
		$this->software( $w, $record->software );
		$this->el( $w, 'FechaHoraHusoGenRegistro', Format::date_time( $record->generated_at ) );
		$this->el( $w, 'TipoHuella', V1_0::HASH_TYPE_SHA256 );
		$this->el( $w, 'Huella', $hash->hash );

		return $this->finish( $w );
	}

	/**
	 * Opens the writer with the root element and its namespace declaration.
	 *
	 * @param string $root Root element.
	 */
	private function start( string $root ): \XMLWriter {
		$w = new \XMLWriter();
		$w->openMemory();
		$w->setIndent( false );
		$w->startElementNs( V1_0::PREFIX_INFO, $root, V1_0::NS_INFO );
		return $w;
	}

	/**
	 * Closes the root and returns the fragment.
	 *
	 * @param \XMLWriter $w Writer.
	 */
	private function finish( \XMLWriter $w ): string {
		$w->endElement();
		return $w->outputMemory();
	}

	/**
	 * Opens a child element.
	 *
	 * @param \XMLWriter $w    Writer.
	 * @param string     $name Element.
	 */
	private function open( \XMLWriter $w, string $name ): void {
		$w->startElementNs( V1_0::PREFIX_INFO, $name, null );
	}

	/**
	 * Writes an element with text.
	 *
	 * @param \XMLWriter $w     Writer.
	 * @param string     $name  Element.
	 * @param string     $value Text.
	 */
	private function el( \XMLWriter $w, string $name, string $value ): void {
		$w->startElementNs( V1_0::PREFIX_INFO, $name, null );
		$w->text( $value );
		$w->endElement();
	}

	/**
	 * Writes an element only when there is a value.
	 *
	 * @param \XMLWriter  $w     Writer.
	 * @param string      $name  Element.
	 * @param string|null $value Text.
	 */
	private function opt( \XMLWriter $w, string $name, ?string $value ): void {
		if ( null !== $value && '' !== $value ) {
			$this->el( $w, $name, $value );
		}
	}

	/**
	 * IDFactura-like block (IDEmisorFactura, NumSerieFactura, FechaExpedicionFactura).
	 *
	 * @param \XMLWriter $w    Writer.
	 * @param string     $name Element.
	 * @param InvoiceId  $id   Identifier.
	 */
	private function invoice_id( \XMLWriter $w, string $name, InvoiceId $id ): void {
		$this->open( $w, $name );
		$this->el( $w, 'IDEmisorFactura', $id->issuer_nif );
		$this->el( $w, 'NumSerieFactura', $id->num_serie );
		$this->el( $w, 'FechaExpedicionFactura', $id->issue_date_string() );
		$w->endElement();
	}

	/**
	 * PersonaFisicaJuridicaType.
	 *
	 * @param \XMLWriter $w     Writer.
	 * @param string     $name  Element.
	 * @param Party      $party Party.
	 */
	private function party( \XMLWriter $w, string $name, Party $party ): void {
		$this->open( $w, $name );
		$this->el( $w, 'NombreRazon', $party->name );
		if ( null !== $party->nif ) {
			$this->el( $w, 'NIF', $party->nif );
		} elseif ( null !== $party->other_id ) {
			$this->open( $w, 'IDOtro' );
			$this->opt( $w, 'CodigoPais', $party->other_id->country );
			$this->el( $w, 'IDType', $party->other_id->id_type->value );
			$this->el( $w, 'ID', $party->other_id->id );
			$w->endElement();
		}
		$w->endElement();
	}

	/**
	 * DetalleDesglose.
	 *
	 * @param \XMLWriter    $w    Writer.
	 * @param BreakdownLine $line Line.
	 */
	private function breakdown_line( \XMLWriter $w, BreakdownLine $line ): void {
		$this->open( $w, 'DetalleDesglose' );
		$this->el( $w, 'Impuesto', $line->tax->value );
		if ( null !== $line->regime && Tax::OTHER !== $line->tax ) {
			$this->el( $w, 'ClaveRegimen', $line->regime->value );
		}
		if ( null !== $line->qualification ) {
			$this->el( $w, 'CalificacionOperacion', $line->qualification->value );
		} elseif ( null !== $line->exemption ) {
			$this->el( $w, 'OperacionExenta', $line->exemption->value );
		}
		if ( null !== $line->rate ) {
			$this->el( $w, 'TipoImpositivo', Format::rate( $line->rate ) );
		}
		$this->el( $w, 'BaseImponibleOimporteNoSujeto', Format::amount( $line->base ) );
		if ( null !== $line->quota ) {
			$this->el( $w, 'CuotaRepercutida', Format::amount( $line->quota ) );
		}
		if ( null !== $line->re_rate && null !== $line->re_quota ) {
			$this->el( $w, 'TipoRecargoEquivalencia', Format::rate( $line->re_rate ) );
			$this->el( $w, 'CuotaRecargoEquivalencia', Format::amount( $line->re_quota ) );
		}
		$w->endElement();
	}

	/**
	 * Encadenamiento.
	 *
	 * @param \XMLWriter $w     Writer.
	 * @param ChainLink  $chain Link.
	 */
	private function chain( \XMLWriter $w, ChainLink $chain ): void {
		$this->open( $w, 'Encadenamiento' );
		if ( $chain->is_first() || null === $chain->previous_id ) {
			$this->el( $w, 'PrimerRegistro', 'S' );
		} else {
			$this->open( $w, 'RegistroAnterior' );
			$this->el( $w, 'IDEmisorFactura', $chain->previous_id->issuer_nif );
			$this->el( $w, 'NumSerieFactura', $chain->previous_id->num_serie );
			$this->el( $w, 'FechaExpedicionFactura', $chain->previous_id->issue_date_string() );
			$this->el( $w, 'Huella', $chain->previous_hash );
			$w->endElement();
		}
		$w->endElement();
	}

	/**
	 * SistemaInformatico.
	 *
	 * @param \XMLWriter       $w        Writer.
	 * @param SoftwareIdentity $software Identity.
	 */
	private function software( \XMLWriter $w, SoftwareIdentity $software ): void {
		$this->open( $w, 'SistemaInformatico' );
		$this->el( $w, 'NombreRazon', $software->producer_name );
		$this->el( $w, 'NIF', $software->producer_nif );
		$this->el( $w, 'NombreSistemaInformatico', $software->system_name );
		$this->el( $w, 'IdSistemaInformatico', $software->system_id );
		$this->el( $w, 'Version', $software->version );
		$this->el( $w, 'NumeroInstalacion', $software->installation_number );
		$this->el( $w, 'TipoUsoPosibleSoloVerifactu', Format::yes_no( $software->only_verifactu ) );
		$this->el( $w, 'TipoUsoPosibleMultiOT', Format::yes_no( $software->multi_ot ) );
		$this->el( $w, 'IndicadorMultiplesOT', Format::yes_no( $software->multiple_ot ) );
		$w->endElement();
	}
}
