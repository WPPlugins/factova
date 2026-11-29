<?php
/**
 * AEAT SOAP client.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Transport;

use Factova\Credentials\Credential;
use Factova\Fiscal\FiscalException;
use Factova\Fiscal\Xml\ResponseParser;
use Factova\Fiscal\Xml\Schema\V1_0;

defined( 'ABSPATH' ) || exit;

/**
 * Posts a SOAP 1.1 envelope (`Content-Type: text/xml; charset=utf-8`, `SOAPAction: ""` as in the
 * WSDL) and classifies the answer: business response, client or server Fault, transport error or
 * unparseable body. Sealed.
 *
 * @since 0.2.0
 */
final class AeatClient {

	/**
	 * Constructor.
	 *
	 * @param MtlsHttp       $http   Transport.
	 * @param ResponseParser $parser  Parser.
	 * @param int            $timeout Seconds (60 in production, ARCHITECTURE § 3.5).
	 */
	public function __construct( private MtlsHttp $http, private ResponseParser $parser, private int $timeout = 60 ) {
	}

	/**
	 * Sends an envelope.
	 *
	 * @param Endpoint   $endpoint   Endpoint.
	 * @param string     $envelope   SOAP envelope.
	 * @param Credential $credential Client certificate.
	 */
	public function send( Endpoint $endpoint, string $envelope, Credential $credential ): TransportResult {
		$http = $this->http->post(
			$endpoint->url,
			$envelope,
			array(
				'Content-Type' => 'text/xml; charset=utf-8',
				'SOAPAction'   => '"' . V1_0::SOAP_ACTION . '"',
			),
			$credential,
			$this->timeout
		);

		if ( null !== $http->error ) {
			return new TransportResult( TransportResult::TRANSPORT, $http, null, $http->error );
		}
		try {
			$parsed = $this->parser->parse( $http->body );
		} catch ( FiscalException $e ) {
			// HTTP 5xx pages, proxies, truncated bodies: treated as an incident.
			return new TransportResult( TransportResult::UNPARSEABLE, $http, null, 'HTTP ' . $http->status . ': ' . $e->getMessage() );
		}
		if ( $parsed->is_fault() ) {
			return new TransportResult( $parsed->fault?->is_client() ? TransportResult::FAULT_CLIENT : TransportResult::FAULT_SERVER, $http, $parsed, (string) $parsed->fault?->message );
		}
		return new TransportResult( TransportResult::BUSINESS, $http, $parsed );
	}
}
