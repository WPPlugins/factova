<?php
/**
 * Compatibility services.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Providers;

use Factova\Compat\Requirements;
use Factova\Container;
use Factova\ServiceProviderInterface;

defined( 'ABSPATH' ) || exit;

/**
 * Requirements report for the setup wizard (L8).
 *
 * @since 0.1.0
 */
final class CompatProvider implements ServiceProviderInterface {

	/**
	 * {@inheritDoc}
	 *
	 * @param Container $container Container.
	 */
	public function register( Container $container ): void {
		$container->set( Requirements::class, static fn(): Requirements => new Requirements() );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Container $container Container.
	 */
	public function boot( Container $container ): void {
	}
}
