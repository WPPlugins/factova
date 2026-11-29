<?php
/**
 * AEAT endpoint.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Transport;

use Factova\Fiscal\Environment;

defined( 'ABSPATH' ) || exit;

/**
 * A URL of the VERI*FACTU service.
 *
 * @since 0.2.0
 */
final class Endpoint {

	/**
	 * Constructor.
	 *
	 * @param string      $url         URL.
	 * @param Environment $environment Environment.
	 * @param bool        $seal        Whether it is the access for electronic seal certificates.
	 */
	public function __construct(
		public readonly string $url,
		public readonly Environment $environment,
		public readonly bool $seal = false
	) {
	}
}
