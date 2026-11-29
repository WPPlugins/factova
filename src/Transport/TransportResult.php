<?php
/**
 * Result of a submission.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Transport;

use Factova\Fiscal\Xml\Response\ParsedResponse;

defined( 'ABSPATH' ) || exit;

/**
 * Classified outcome of an exchange with the AEAT.
 *
 * @since 0.2.0
 */
final class TransportResult {

	public const BUSINESS     = 'business';
	public const FAULT_CLIENT = 'fault_client';
	public const FAULT_SERVER = 'fault_server';
	public const TRANSPORT    = 'transport';
	public const UNPARSEABLE  = 'unparseable';

	/**
	 * Constructor.
	 *
	 * @param string              $kind     One of the constants.
	 * @param HttpResponse        $http     Raw exchange.
	 * @param ParsedResponse|null $response Parsed body.
	 * @param string              $detail   Error detail.
	 */
	public function __construct(
		public readonly string $kind,
		public readonly HttpResponse $http,
		public readonly ?ParsedResponse $response = null,
		public readonly string $detail = ''
	) {
	}
}
