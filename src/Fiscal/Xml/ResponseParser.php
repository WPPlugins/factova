<?php
/**
 * Parser of the AEAT responses.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Fiscal\Xml;

use Factova\Fiscal\Codes\DuplicateState;
use Factova\Fiscal\Codes\OperationType;
use Factova\Fiscal\Codes\RecordState;
use Factova\Fiscal\Codes\SubmissionState;
use Factova\Fiscal\FiscalException;
use Factova\Fiscal\Xml\Response\DuplicateInfo;
use Factova\Fiscal\Xml\Response\ParsedResponse;
use Factova\Fiscal\Xml\Response\ResponseLine;
use Factova\Fiscal\Xml\Response\SoapFault;
use Factova\Fiscal\Xml\Schema\V1_0;

defined( 'ABSPATH' ) || exit;

/**
 * Parses a SOAP response with DOMDocument and DOMXPath, without network access and rejecting any
 * DOCTYPE (no external or internal entities). Element names and namespaces come from
 * RespuestaSuministro.xsd and SuministroInformacion.xsd [V].
 *
 * It only reads; deciding what to do (accept, retry, pause, alert) is Responses\Processor (L3).
 * Sealed in the container.
 *
 * @since 0.1.0
 */
final class ResponseParser {

	/**
	 * Parses a response body.
	 *
	 * @param string $xml Body as received.
	 * @throws FiscalException When it is not a well-formed SOAP envelope with a known body.
	 */
	public function parse( string $xml ): ParsedResponse {
		$xpath = $this->load( $xml );

		$fault = $xpath->query( '/soap:Envelope/soap:Body/soap:Fault' );
		if ( $fault && $fault->length > 0 ) {
			return new ParsedResponse( $this->fault( $xpath, $fault->item( 0 ) ) );
		}

		$nodes = $xpath->query( '/soap:Envelope/soap:Body/r:RespuestaRegFactuSistemaFacturacion' );
		if ( ! $nodes || 1 !== $nodes->length ) {
			throw new FiscalException( 'response_body', 'The SOAP body is neither a Fault nor a RespuestaRegFactuSistemaFacturacion.' );
		}
		$root = $nodes->item( 0 );

		$state = SubmissionState::tryFrom( $this->text( $xpath, 'r:EstadoEnvio', $root ) ?? '' );
		if ( null === $state ) {
			throw new FiscalException( 'response_state', 'Missing or unknown EstadoEnvio.' );
		}

		$wait_text = $this->text( $xpath, 'r:TiempoEsperaEnvio', $root );
		$wait      = ( null !== $wait_text && ctype_digit( $wait_text ) ) ? (int) $wait_text : ParsedResponse::DEFAULT_WAIT_SECONDS;

		$lines = array();
		$found = $xpath->query( 'r:RespuestaLinea', $root );
		if ( $found ) {
			foreach ( $found as $line ) {
				$lines[] = $this->line( $xpath, $line );
			}
		}

		return new ParsedResponse(
			null,
			$state,
			$wait,
			$this->text( $xpath, 'r:CSV', $root ),
			$this->text( $xpath, 'r:DatosPresentacion/sf:NIFPresentador', $root ),
			$this->text( $xpath, 'r:DatosPresentacion/sf:TimestampPresentacion', $root ),
			$lines
		);
	}

	/**
	 * Loads the XML safely.
	 *
	 * @param string $xml XML.
	 * @throws FiscalException When it cannot be loaded.
	 */
	private function load( string $xml ): \DOMXPath {
		if ( '' === trim( $xml ) ) {
			throw new FiscalException( 'response_empty', 'Empty response.' );
		}
		if ( preg_match( '/<!DOCTYPE/i', $xml ) ) {
			throw new FiscalException( 'response_doctype', 'Responses with a DOCTYPE are rejected.' );
		}

		$doc      = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$loaded   = $doc->loadXML( $xml, LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		if ( ! $loaded ) {
			throw new FiscalException( 'response_xml', 'The response is not well-formed XML.' );
		}

		$xpath = new \DOMXPath( $doc );
		$xpath->registerNamespace( 'soap', V1_0::NS_SOAP );
		$xpath->registerNamespace( 'r', V1_0::NS_RESPONSE );
		$xpath->registerNamespace( 'sf', V1_0::NS_INFO );
		return $xpath;
	}

	/**
	 * Reads a SOAP Fault. faultcode and faultstring are unqualified (SOAP 1.1).
	 *
	 * @param \DOMXPath     $xpath XPath.
	 * @param \DOMNode|null $node  Fault node.
	 */
	private function fault( \DOMXPath $xpath, ?\DOMNode $node ): SoapFault {
		$code    = trim( (string) $xpath->evaluate( 'string(faultcode)', $node ) );
		$message = trim( (string) $xpath->evaluate( 'string(faultstring)', $node ) );

		$local = str_contains( $code, ':' ) ? substr( $code, (int) strrpos( $code, ':' ) + 1 ) : $code;

		$aeat_code = null;
		if ( preg_match( '/Codigo\[(\d+)\]/', $message, $m ) ) {
			$aeat_code = (int) $m[1];
		}

		return new SoapFault( $local, $message, $aeat_code );
	}

	/**
	 * Reads a RespuestaLinea.
	 *
	 * @param \DOMXPath $xpath XPath.
	 * @param \DOMNode  $line  Node.
	 * @throws FiscalException When mandatory elements are missing or unknown.
	 */
	private function line( \DOMXPath $xpath, \DOMNode $line ): ResponseLine {
		$operation = OperationType::tryFrom( $this->text( $xpath, 'r:Operacion/sf:TipoOperacion', $line ) ?? '' );
		$state     = RecordState::tryFrom( $this->text( $xpath, 'r:EstadoRegistro', $line ) ?? '' );
		if ( null === $operation || null === $state ) {
			throw new FiscalException( 'response_line', 'A RespuestaLinea lacks a known TipoOperacion or EstadoRegistro.' );
		}

		$duplicate = null;
		$dup_nodes = $xpath->query( 'r:RegistroDuplicado', $line );
		if ( $dup_nodes && $dup_nodes->length > 0 ) {
			$dup       = $dup_nodes->item( 0 );
			$dup_state = DuplicateState::tryFrom( $this->text( $xpath, 'sf:EstadoRegistroDuplicado', $dup ) ?? '' );
			if ( null === $dup_state ) {
				throw new FiscalException( 'response_duplicate', 'RegistroDuplicado lacks a known EstadoRegistroDuplicado.' );
			}
			$duplicate = new DuplicateInfo(
				(string) $this->text( $xpath, 'sf:IdPeticionRegistroDuplicado', $dup ),
				$dup_state,
				$this->int( $this->text( $xpath, 'sf:CodigoErrorRegistro', $dup ) ),
				$this->text( $xpath, 'sf:DescripcionErrorRegistro', $dup )
			);
		}

		return new ResponseLine(
			(string) $this->text( $xpath, 'r:IDFactura/sf:IDEmisorFactura', $line ),
			(string) $this->text( $xpath, 'r:IDFactura/sf:NumSerieFactura', $line ),
			(string) $this->text( $xpath, 'r:IDFactura/sf:FechaExpedicionFactura', $line ),
			$operation,
			$this->text( $xpath, 'r:Operacion/sf:Subsanacion', $line ),
			$this->text( $xpath, 'r:Operacion/sf:RechazoPrevio', $line ),
			$this->text( $xpath, 'r:Operacion/sf:SinRegistroPrevio', $line ),
			$this->text( $xpath, 'r:RefExterna', $line ),
			$state,
			$this->int( $this->text( $xpath, 'r:CodigoErrorRegistro', $line ) ),
			$this->text( $xpath, 'r:DescripcionErrorRegistro', $line ),
			$duplicate
		);
	}

	/**
	 * Trimmed text of the first node matching a relative path, or null.
	 *
	 * @param \DOMXPath     $xpath   XPath.
	 * @param string        $path    Relative path.
	 * @param \DOMNode|null $context Context.
	 */
	private function text( \DOMXPath $xpath, string $path, ?\DOMNode $context ): ?string {
		$nodes = $xpath->query( $path, $context );
		if ( ! $nodes || 0 === $nodes->length ) {
			return null;
		}
		$node = $nodes->item( 0 );
		return null === $node ? null : trim( (string) $node->textContent ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
	}

	/**
	 * Integer or null.
	 *
	 * @param string|null $value Text.
	 */
	private function int( ?string $value ): ?int {
		return ( null !== $value && preg_match( '/^-?\d+$/', $value ) ) ? (int) $value : null;
	}
}
