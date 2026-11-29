<?php
/**
 * SOAP envelope of a submission.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Xml;

use Factova\Fiscal\FiscalException;
use Factova\Fiscal\Xml\Schema\V1_0;

defined( 'ABSPATH' ) || exit;

/**
 * Builds `soapenv:Envelope` › `soapenv:Body` › `sum:RegFactuSistemaFacturacion` with the `Cabecera`
 * and one `sum:RegistroFactura` per stored fragment, inserted byte by byte (ARCHITECTURE D7).
 * SOAP 1.1, document/literal (WSDL binding `sfVerifactu`) [V].
 *
 * Every fragment must belong to the header's obligado: IDEmisorFactura (alta) or
 * IDEmisorFacturaAnulada (anulación) equals ObligadoEmision/NIF (validations 3.1.3.1 and 3.1.4.1) [V].
 * One submission = one obligado (FAQ) [V].
 *
 * @since 0.1.0
 */
final class EnvelopeBuilder {

	/**
	 * Builds the envelope.
	 *
	 * @param EnvelopeHeader $header    Header.
	 * @param string[]       $fragments Stored `RegistroAlta` / `RegistroAnulacion` fragments (1-1000).
	 * @throws FiscalException When the list is empty, too long, or a fragment is invalid or of another obligado.
	 */
	public function build( EnvelopeHeader $header, array $fragments ): string {
		$count = count( $fragments );
		if ( 0 === $count || $count > V1_0::MAX_RECORDS_PER_SUBMISSION ) {
			throw new FiscalException( 'envelope_count', 'A submission must have between 1 and 1000 records.' );
		}
		foreach ( $fragments as $fragment ) {
			$this->assert_fragment( (string) $fragment, $header->issuer_nif );
		}

		$w = new \XMLWriter();
		$w->openMemory();
		$w->setIndent( false );
		$w->startDocument( '1.0', 'UTF-8' );
		$w->startElementNs( V1_0::PREFIX_SOAP, 'Envelope', V1_0::NS_SOAP );
		$w->writeAttribute( 'xmlns:' . V1_0::PREFIX_LR, V1_0::NS_LR );
		$w->writeAttribute( 'xmlns:' . V1_0::PREFIX_INFO, V1_0::NS_INFO );
		$w->startElementNs( V1_0::PREFIX_SOAP, 'Header', null );
		$w->endElement();
		$w->startElementNs( V1_0::PREFIX_SOAP, 'Body', null );
		$w->startElementNs( V1_0::PREFIX_LR, 'RegFactuSistemaFacturacion', null );

		$w->startElementNs( V1_0::PREFIX_LR, 'Cabecera', null );
		$this->person( $w, 'ObligadoEmision', $header->issuer_name, $header->issuer_nif );
		if ( null !== $header->representative_name && null !== $header->representative_nif ) {
			$this->person( $w, 'Representante', $header->representative_name, $header->representative_nif );
		}
		if ( $header->incident ) {
			$w->startElementNs( V1_0::PREFIX_INFO, 'RemisionVoluntaria', null );
			$w->startElementNs( V1_0::PREFIX_INFO, 'Incidencia', null );
			$w->text( 'S' );
			$w->endElement();
			$w->endElement();
		}
		$w->endElement(); // Cabecera.

		foreach ( $fragments as $fragment ) {
			$w->startElementNs( V1_0::PREFIX_LR, 'RegistroFactura', null );
			$w->writeRaw( (string) $fragment );
			$w->endElement();
		}

		$w->endElement(); // RegFactuSistemaFacturacion.
		$w->endElement(); // Body.
		$w->endElement(); // Envelope.
		$w->endDocument();

		return $w->outputMemory();
	}

	/**
	 * PersonaFisicaJuridicaESType inside the Cabecera (children in the SuministroInformacion namespace).
	 *
	 * @param \XMLWriter $w    Writer.
	 * @param string     $name Element.
	 * @param string     $who  NombreRazon.
	 * @param string     $nif  NIF.
	 */
	private function person( \XMLWriter $w, string $name, string $who, string $nif ): void {
		$w->startElementNs( V1_0::PREFIX_INFO, $name, null );
		$w->startElementNs( V1_0::PREFIX_INFO, 'NombreRazon', null );
		$w->text( $who );
		$w->endElement();
		$w->startElementNs( V1_0::PREFIX_INFO, 'NIF', null );
		$w->text( $nif );
		$w->endElement();
		$w->endElement();
	}

	/**
	 * Checks that a fragment is a well-formed record of the obligado.
	 *
	 * @param string $fragment   Fragment.
	 * @param string $issuer_nif NIF of the obligado.
	 * @throws FiscalException When it is not.
	 */
	private function assert_fragment( string $fragment, string $issuer_nif ): void {
		$doc      = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$loaded   = '' !== $fragment && ! str_contains( $fragment, '<!DOCTYPE' ) && $doc->loadXML( $fragment, LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
		$root       = $loaded ? $doc->documentElement : null;
		$root_ns    = $root ? $root->namespaceURI : null;
		$root_local = $root ? $root->localName : null;
		// phpcs:enable
		if ( ! $root || V1_0::NS_INFO !== $root_ns || ! in_array( $root_local, array( 'RegistroAlta', 'RegistroAnulacion' ), true ) ) {
			throw new FiscalException( 'envelope_fragment', 'Each fragment must be a RegistroAlta or RegistroAnulacion element.' );
		}

		$xpath = new \DOMXPath( $doc );
		$xpath->registerNamespace( 'sf', V1_0::NS_INFO );
		$nif = 'RegistroAlta' === $root_local
			? $xpath->evaluate( 'string(/sf:RegistroAlta/sf:IDFactura/sf:IDEmisorFactura)' )
			: $xpath->evaluate( 'string(/sf:RegistroAnulacion/sf:IDFactura/sf:IDEmisorFacturaAnulada)' );
		if ( $nif !== $issuer_nif ) {
			throw new FiscalException( 'envelope_obligado', 'Every record of a submission must belong to the obligado of the header.' );
		}
	}
}
