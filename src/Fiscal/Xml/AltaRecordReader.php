<?php
/**
 * Rebuilds the content of a stored RegistroAlta.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Xml;

use Factova\Fiscal\Codes\Exemption;
use Factova\Fiscal\Codes\IdType;
use Factova\Fiscal\Codes\InvoiceType;
use Factova\Fiscal\Codes\Qualification;
use Factova\Fiscal\Codes\RectificationType;
use Factova\Fiscal\Codes\RegimeKey;
use Factova\Fiscal\Codes\Tax;
use Factova\Fiscal\FiscalException;
use Factova\Fiscal\Money;
use Factova\Fiscal\Rate;
use Factova\Fiscal\Records\BreakdownLine;
use Factova\Fiscal\Records\InvoiceId;
use Factova\Fiscal\Records\OtherId;
use Factova\Fiscal\Records\Party;
use Factova\Fiscal\Records\RectifiedAmounts;
use Factova\Fiscal\Xml\Schema\V1_0;

defined( 'ABSPATH' ) || exit;

/**
 * Reads back every invoice field of a stored `RegistroAlta` fragment (element names of the XSD) [V]:
 * a subsanación repeats the record with only the corrected fields changed, and the PDF shows the
 * frozen record, never the current order. Chain, software and generation time are not read: a new
 * record always gets new ones.
 *
 * @since 0.4.0
 */
final class AltaRecordReader {

	/**
	 * Parses a fragment.
	 *
	 * @param string        $xml Fragment.
	 * @param \DateTimeZone $tz  Time zone of the issuer (dates are calendar days).
	 * @return array<string, mixed> Named arguments for AltaRecord (without chain, software, generated_at, totals).
	 * @throws FiscalException When the fragment is not a RegistroAlta.
	 */
	public function read( string $xml, \DateTimeZone $tz ): array {
		if ( str_contains( $xml, '<!DOCTYPE' ) ) {
			throw new FiscalException( 'record_xml', 'Unexpected DOCTYPE in a stored record.' );
		}
		$doc      = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$loaded   = $doc->loadXML( $xml, LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		$x = new \DOMXPath( $doc );
		$x->registerNamespace( 's', V1_0::NS_INFO );
		if ( ! $loaded || 0.0 === (float) $x->evaluate( 'count(/s:RegistroAlta)' ) ) {
			throw new FiscalException( 'record_xml', 'The fragment is not a RegistroAlta.' );
		}
		$root = $x->query( '/s:RegistroAlta' )->item( 0 );
		$get  = static fn( string $path, ?\DOMNode $ctx = null ): string => trim( (string) $x->evaluate( 'string(' . $path . ')', $ctx ?? $root ) );
		$opt  = static fn( string $path, ?\DOMNode $ctx = null ): ?string => '' === $get( $path, $ctx ) ? null : $get( $path, $ctx );
		$date = static function ( string $value ) use ( $tz ): \DateTimeImmutable {
			$parsed = \DateTimeImmutable::createFromFormat( '!d-m-Y', $value, $tz );
			if ( false === $parsed ) {
				throw new FiscalException( 'record_xml', 'Invalid date in a stored record.' );
			}
			return $parsed;
		};
		$ids  = static function ( string $path ) use ( $x, $root, $get, $date ): array {
			$out = array();
			foreach ( $x->query( $path, $root ) as $node ) {
				$out[] = new InvoiceId( $get( 's:IDEmisorFactura', $node ), $get( 's:NumSerieFactura', $node ), $date( $get( 's:FechaExpedicionFactura', $node ) ) );
			}
			return $out;
		};

		$recipients = array();
		foreach ( $x->query( 's:Destinatarios/s:IDDestinatario', $root ) as $node ) {
			$nif          = $opt( 's:NIF', $node );
			$other        = null === $nif ? new OtherId( IdType::from( $get( 's:IDOtro/s:IDType', $node ) ), $get( 's:IDOtro/s:ID', $node ), $opt( 's:IDOtro/s:CodigoPais', $node ) ) : null;
			$recipients[] = new Party( $get( 's:NombreRazon', $node ), $nif, $other );
		}

		$breakdown = array();
		foreach ( $x->query( 's:Desglose/s:DetalleDesglose', $root ) as $node ) {
			$rate     = $opt( 's:TipoImpositivo', $node );
			$quota    = $opt( 's:CuotaRepercutida', $node );
			$re_rate  = $opt( 's:TipoRecargoEquivalencia', $node );
			$re_quota = $opt( 's:CuotaRecargoEquivalencia', $node );
			$regime   = $opt( 's:ClaveRegimen', $node );
			$q        = $opt( 's:CalificacionOperacion', $node );
			$e        = $opt( 's:OperacionExenta', $node );

			$breakdown[] = new BreakdownLine(
				Tax::from( $opt( 's:Impuesto', $node ) ?? Tax::IVA->value ),
				null === $regime ? null : RegimeKey::from( $regime ),
				null === $q ? null : Qualification::from( $q ),
				null === $e ? null : Exemption::from( $e ),
				null === $rate ? null : Rate::from_decimal( $rate ),
				Money::from_decimal( $get( 's:BaseImponibleOimporteNoSujeto', $node ) ),
				null === $quota ? null : Money::from_decimal( $quota ),
				null === $re_rate ? null : Rate::from_decimal( $re_rate ),
				null === $re_quota ? null : Money::from_decimal( $re_quota )
			);
		}

		$rect_type = $opt( 's:TipoRectificativa' );
		$amounts   = null;
		if ( null !== $opt( 's:ImporteRectificacion/s:BaseRectificada' ) ) {
			$re      = $opt( 's:ImporteRectificacion/s:CuotaRecargoRectificado' );
			$amounts = new RectifiedAmounts(
				Money::from_decimal( $get( 's:ImporteRectificacion/s:BaseRectificada' ) ),
				Money::from_decimal( $get( 's:ImporteRectificacion/s:CuotaRectificada' ) ),
				null === $re ? null : Money::from_decimal( $re )
			);
		}
		$operation = $opt( 's:FechaOperacion' );

		return array(
			'id'                   => new InvoiceId( $get( 's:IDFactura/s:IDEmisorFactura' ), $get( 's:IDFactura/s:NumSerieFactura' ), $date( $get( 's:IDFactura/s:FechaExpedicionFactura' ) ) ),
			'issuer_name'          => $get( 's:NombreRazonEmisor' ),
			'type'                 => InvoiceType::from( $get( 's:TipoFactura' ) ),
			'description'          => $get( 's:DescripcionOperacion' ),
			'breakdown'            => $breakdown,
			'recipients'           => $recipients,
			'external_ref'         => $opt( 's:RefExterna' ),
			'rectification_type'   => null === $rect_type ? null : RectificationType::from( $rect_type ),
			'rectified'            => $ids( 's:FacturasRectificadas/s:IDFacturaRectificada' ),
			'substituted'          => $ids( 's:FacturasSustituidas/s:IDFacturaSustituida' ),
			'rectified_amounts'    => $amounts,
			'operation_date'       => null === $operation ? null : $date( $operation ),
			'simplified_art_7273'  => 'S' === $opt( 's:FacturaSimplificadaArt7273' ),
			'no_recipient_art_61d' => 'S' === $opt( 's:FacturaSinIdentifDestinatarioArt61d' ),
			'coupon'               => 'S' === $opt( 's:Cupon' ),
		);
	}
}
