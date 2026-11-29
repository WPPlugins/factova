<?php
/**
 * Service provider contract.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova;

defined( 'ABSPATH' ) || exit;

/**
 * Providers register services first (all of them) and boot afterwards (all of them), so an
 * extension can replace open input services before anything is used.
 *
 * @since 0.1.0
 */
interface ServiceProviderInterface {

	/**
	 * Registers services in the container. Must not add hooks that run code immediately.
	 *
	 * @param Container $container Service container.
	 */
	public function register( Container $container ): void;

	/**
	 * Adds hooks. Runs on `init` priority 5.
	 *
	 * @param Container $container Service container.
	 */
	public function boot( Container $container ): void;
}
