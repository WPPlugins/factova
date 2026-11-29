<?php
/**
 * Reads the hash fields back from a stored record fragment.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Xml;

use Factova\Fiscal\FiscalException;
use Factova\Fiscal\Xml\Schema\V1_0;

defined( 'ABSPATH' ) || exit;

/**
 * Extracts, in the order of the hash specification, the fields of a stored `RegistroAlta` or
 * `RegistroAnulacion`, so the chain verifier can recompute the hash from what was really sent.
 *
 * @since 0.2.0
 */
final class RecordXmlReader {

	/**
	 * Hash fields (name => value) and the stored hash.
	 *
	 * @param string $xml Fragment.
	 * @return array{kind: string, fields: array<string, string>, hash: string, id: array{nif: string, num: string, date: string}}
	 * @throws FiscalException When the fragment is not a record.
	 */
	public function hash_fields( string $xml ): array {
		if ( str_contains( $xml, '<!DOCTYPE' ) ) {
			throw new FiscalException( 'record_xml', 'Unexpected DOCTYPE in a stored record.' );
		}
		$doc      = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$loaded   = $doc->loadXML( $xml, LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( ! $loaded || null === $doc->documentElement ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
			throw new FiscalException( 'record_xml', 'The stored record is not well-formed XML.' );
		}

		$x = new \DOMXPath( $doc );
		$x->registerNamespace( 's', V1_0::NS_INFO );
		$get = static fn( string $path ): string => trim( (string) $x->evaluate( 'string(' . $path . ')' ) );

		if ( $x->evaluate( 'count(/s:RegistroAlta)' ) > 0 ) {
			$fields = array(
				'IDEmisorFactura'          => $get( '/s:RegistroAlta/s:IDFactura/s:IDEmisorFactura' ),
				'NumSerieFactura'          => $get( '/s:RegistroAlta/s:IDFactura/s:NumSerieFactura' ),
				'FechaExpedicionFactura'   => $get( '/s:RegistroAlta/s:IDFactura/s:FechaExpedicionFactura' ),
				'TipoFactura'              => $get( '/s:RegistroAlta/s:TipoFactura' ),
				'CuotaTotal'               => $get( '/s:RegistroAlta/s:CuotaTotal' ),
				'ImporteTotal'             => $get( '/s:RegistroAlta/s:ImporteTotal' ),
				'Huella'                   => $get( '/s:RegistroAlta/s:Encadenamiento/s:RegistroAnterior/s:Huella' ),
				'FechaHoraHusoGenRegistro' => $get( '/s:RegistroAlta/s:FechaHoraHusoGenRegistro' ),
			);
			return array(
				'kind'   => 'alta',
				'fields' => $fields,
				'hash'   => $get( '/s:RegistroAlta/s:Huella' ),
				'id'     => array(
					'nif'  => $fields['IDEmisorFactura'],
					'num'  => $fields['NumSerieFactura'],
					'date' => $fields['FechaExpedicionFactura'],
				),
			);
		}
		if ( $x->evaluate( 'count(/s:RegistroAnulacion)' ) > 0 ) {
			$fields = array(
				'IDEmisorFacturaAnulada'        => $get( '/s:RegistroAnulacion/s:IDFactura/s:IDEmisorFacturaAnulada' ),
				'NumSerieFacturaAnulada'        => $get( '/s:RegistroAnulacion/s:IDFactura/s:NumSerieFacturaAnulada' ),
				'FechaExpedicionFacturaAnulada' => $get( '/s:RegistroAnulacion/s:IDFactura/s:FechaExpedicionFacturaAnulada' ),
				'Huella'                        => $get( '/s:RegistroAnulacion/s:Encadenamiento/s:RegistroAnterior/s:Huella' ),
				'FechaHoraHusoGenRegistro'      => $get( '/s:RegistroAnulacion/s:FechaHoraHusoGenRegistro' ),
			);
			return array(
				'kind'   => 'anulacion',
				'fields' => $fields,
				'hash'   => $get( '/s:RegistroAnulacion/s:Huella' ),
				'id'     => array(
					'nif'  => $fields['IDEmisorFacturaAnulada'],
					'num'  => $fields['NumSerieFacturaAnulada'],
					'date' => $fields['FechaExpedicionFacturaAnulada'],
				),
			);
		}
		throw new FiscalException( 'record_xml', 'The stored fragment is neither RegistroAlta nor RegistroAnulacion.' );
	}
}
