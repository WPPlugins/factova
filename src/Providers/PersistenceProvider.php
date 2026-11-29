<?php
/**
 * Persistence services.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Providers;

use Factova\Container;
use Factova\ServiceProviderInterface;

defined( 'ABSPATH' ) || exit;

/**
 * Placeholder for the insert-only repositories, series counter and chain heads (milestone L2).
 * In L0 the schema is managed statically by Persistence\Migrations.
 *
 * @since 0.1.0
 */
final class PersistenceProvider implements ServiceProviderInterface {

	/**
	 * {@inheritDoc}
	 *
	 * @param Container $container Container.
	 */
	public function register( Container $container ): void {
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Container $container Container.
	 */
	public function boot( Container $container ): void {
	}
}
