<?php
/**
 * Plugin bootstrap.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova;

use Factova\Compat\Requirements;
use Factova\Persistence\Installer;
use Factova\Persistence\Migrations;

defined( 'ABSPATH' ) || exit;

/**
 * Main plugin object (singleton, available through factova()).
 *
 * Sequence (ARCHITECTURE § 1.2): plugins_loaded:10 → requirements (PHP, WordPress, WooCommerce,
 * extensions, InnoDB) → pending migrations → `factova_loaded` → providers filter → register() of
 * every provider → init:5 → boot() of every provider → `factova_init`.
 *
 * If a requirement fails, nothing of the issuing engine is loaded: orders are left untouched and a
 * notice appears only on the Plugins screen and on the plugin's own screen.
 *
 * @since 0.1.0
 */
final class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Service container.
	 *
	 * @var Container
	 */
	private Container $container;

	/**
	 * Registered providers.
	 *
	 * @var ServiceProviderInterface[]
	 */
	private array $providers = array();

	/**
	 * Whether the providers were registered.
	 *
	 * @var bool
	 */
	private bool $loaded = false;

	/**
	 * Whether the providers were booted.
	 *
	 * @var bool
	 */
	private bool $booted = false;

	/**
	 * Constructor.
	 */
	private function __construct() {
		$this->container = new Container();
	}

	/**
	 * Returns the singleton.
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Plugin version.
	 */
	public function version(): string {
		return FACTOVA_VERSION;
	}

	/**
	 * Public hook contract version.
	 */
	public function api_version(): string {
		return FACTOVA_API_VERSION;
	}

	/**
	 * Service container.
	 */
	public function container(): Container {
		return $this->container;
	}

	/**
	 * Whether the providers are registered (requirements met).
	 */
	public function is_loaded(): bool {
		return $this->loaded;
	}

	/**
	 * Entry point on `plugins_loaded` (priority 10).
	 */
	public static function bootstrap(): void {
		$requirements = new Requirements();
		if ( ! $requirements->met() ) {
			$requirements->register_notice();
			return;
		}

		// Pending schema migrations (plugin updated without re-activation).
		if ( Migrations::needs_migration() ) {
			Migrations::migrate();
			if ( ! ( new Requirements() )->met() ) {
				$requirements->register_notice();
				return;
			}
		}

		self::instance()->load();
	}

	/**
	 * Registers providers and schedules boot.
	 */
	private function load(): void {
		if ( $this->loaded ) {
			return;
		}
		$this->loaded = true;

		/**
		 * Fires when the Lite is ready to register its services. Starting point for extensions.
		 *
		 * @since 0.1.0
		 *
		 * @param Plugin $plugin Plugin instance.
		 */
		do_action( 'factova_loaded', $this );

		/**
		 * Filters the service providers. Items may be ServiceProviderInterface instances or class names.
		 *
		 * @since 0.1.0
		 *
		 * @param array $providers Providers.
		 */
		// AUDITORIA R1: without a usable key nothing that needs it is registered (safe mode).
		$providers = null !== \Factova\Credentials\KeyProvider::problem()
			? array( new Providers\CoreProvider(), new Providers\SafeModeProvider(), new Providers\PdfProvider(), new Providers\CompatProvider() )
			: apply_filters( 'factova_service_providers', $this->default_providers() );

		foreach ( (array) $providers as $provider ) {
			if ( is_string( $provider ) && class_exists( $provider ) ) {
				$provider = new $provider();
			}
			if ( $provider instanceof ServiceProviderInterface ) {
				$this->providers[] = $provider;
			}
		}

		foreach ( $this->providers as $provider ) {
			try {
				$provider->register( $this->container );
			} catch ( \Throwable $e ) {
				self::failed( $provider, $e );
			}
		}

		add_action( 'init', array( $this, 'boot' ), 5 );
	}

	/**
	 * Boots providers on `init` priority 5.
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		foreach ( $this->providers as $provider ) {
			// AUDITORIA R1: Factova never takes the shop down; the reconciliation catches up later.
			try {
				$provider->boot( $this->container );
			} catch ( \Throwable $e ) {
				self::failed( $provider, $e );
			}
		}

		/**
		 * Fires once every provider is booted.
		 *
		 * @since 0.1.0
		 *
		 * @param Container $container Service container.
		 */
		do_action( 'factova_init', $this->container );
	}

	/**
	 * Lite providers, in order.
	 *
	 * @return ServiceProviderInterface[]
	 */
	private function default_providers(): array {
		return array(
			new Providers\CoreProvider(),
			new Providers\FiscalProvider(),
			new Providers\PersistenceProvider(),
			new Providers\IssuingProvider(),
			new Providers\TransportProvider(),
			new Providers\OrdersProvider(),
			new Providers\PdfProvider(),
			new Providers\AdminProvider(),
			new Providers\CompatProvider(),
		);
	}

	/**
	 * Reports a provider that failed (the notices explain the usual causes).
	 *
	 * @param ServiceProviderInterface $provider Provider.
	 * @param \Throwable               $e        Error.
	 */
	private static function failed( ServiceProviderInterface $provider, \Throwable $e ): void {
		// 0.2.8 (WordPress.org): no error_log(); the action below carries the provider and the error
		// for whoever debugs it (for example a logging plugin).
		/**
		 * Fires when a service provider of Factova fails to register or boot.
		 *
		 * @since 0.6.0
		 *
		 * @param string     $provider Provider class.
		 * @param \Throwable $error    Error.
		 */
		do_action( 'factova_provider_failed', get_class( $provider ), $e );
	}

	/**
	 * Activation hook. Creates the tables, the installation identity and the capabilities.
	 * No remote calls and no fiscal data.
	 *
	 * @param bool $network_wide Whether the plugin is being network-activated.
	 */
	public static function activate( bool $network_wide = false ): void {
		Installer::activate( $network_wide );
		Admin\DeactivationWindow::on_activate();
	}

	/**
	 * Deactivation hook. Deletes nothing (ARCHITECTURE § 2.9).
	 */
	public static function deactivate(): void {
		Admin\DeactivationWindow::on_deactivate();
		Installer::deactivate();
	}
}
