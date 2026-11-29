<?php
/**
 * Core services.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova\Providers;

use Factova\Container;
use Factova\Persistence\Installer;
use Factova\ServiceProviderInterface;

defined( 'ABSPATH' ) || exit;

/**
 * Plugin-wide values.
 *
 * @since 0.1.0
 */
final class CoreProvider implements ServiceProviderInterface {

	/**
	 * {@inheritDoc}
	 *
	 * @param Container $container Container.
	 */
	public function register( Container $container ): void {
		$container->set( 'installation_number', static fn(): string => Installer::installation_number() );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Container $container Container.
	 */
	public function boot( Container $container ): void {
		// AUDITORIA-FINAL W-3: the cached «not in production yet» is dropped with the first production record.
		add_action( 'factova_record_created', array( \Factova\Setup\ProductionLock::class, 'record_created' ) );
		// 0.2.8 (WordPress.org): the translations come from translate.wordpress.org and WordPress loads
		// them just in time; the plugin ships only languages/factova.pot and follows the site language.
	}
}
