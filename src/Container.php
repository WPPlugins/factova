<?php
/**
 * Minimal service container with sealed services.
 *
 * @package Factova
 */

declare( strict_types=1 );

namespace Factova;

defined( 'ABSPATH' ) || exit;

/**
 * Lazy, shared-instance service container.
 *
 * Services that generate, hash, persist or send fiscal records are *sealed*: once sealed, neither
 * `set()` nor `extend()` can replace or decorate them (ARCHITECTURE § 1.4). Only input services
 * (resolvers, templates, exporters, channels) stay open to extensions.
 *
 * @since 0.1.0
 */
final class Container {

	/**
	 * Service factories.
	 *
	 * @var array<string, callable>
	 */
	private array $factories = array();

	/**
	 * Resolved instances.
	 *
	 * @var array<string, mixed>
	 */
	private array $instances = array();

	/**
	 * Sealed service ids.
	 *
	 * @var array<string, true>
	 */
	private array $sealed = array();

	/**
	 * Registers (or replaces) a service factory. The factory receives the container.
	 *
	 * @param string   $id      Service id.
	 * @param callable $factory Factory: fn( Container $c ): mixed.
	 * @throws \LogicException When the service is sealed.
	 */
	public function set( string $id, callable $factory ): void {
		$this->assert_not_sealed( $id );
		$this->factories[ $id ] = $factory;
		unset( $this->instances[ $id ] );
	}

	/**
	 * Whether the service is registered.
	 *
	 * @param string $id Service id.
	 */
	public function has( string $id ): bool {
		return isset( $this->factories[ $id ] ) || array_key_exists( $id, $this->instances );
	}

	/**
	 * Resolves a shared service.
	 *
	 * @param string $id Service id.
	 * @return mixed
	 * @throws \OutOfBoundsException When the service is not registered.
	 */
	public function get( string $id ): mixed {
		if ( array_key_exists( $id, $this->instances ) ) {
			return $this->instances[ $id ];
		}
		if ( ! isset( $this->factories[ $id ] ) ) {
			throw new \OutOfBoundsException( sprintf( 'Service "%s" is not registered.', esc_html( $id ) ) );
		}
		$this->instances[ $id ] = ( $this->factories[ $id ] )( $this );
		return $this->instances[ $id ];
	}

	/**
	 * Decorates a registered service. The decorator receives the inner instance and the container.
	 *
	 * @param string   $id        Service id.
	 * @param callable $decorator Decorator: fn( mixed $inner, Container $c ): mixed.
	 * @throws \OutOfBoundsException When the service is not registered (sealed services throw \LogicException).
	 */
	public function extend( string $id, callable $decorator ): void {
		$this->assert_not_sealed( $id );
		if ( ! isset( $this->factories[ $id ] ) ) {
			throw new \OutOfBoundsException( sprintf( 'Service "%s" is not registered.', esc_html( $id ) ) );
		}
		$inner                  = $this->factories[ $id ];
		$this->factories[ $id ] = static fn( Container $c ): mixed => $decorator( $inner( $c ), $c );
		unset( $this->instances[ $id ] );
	}

	/**
	 * Seals services so that nobody can replace or decorate them afterwards.
	 *
	 * @param string ...$ids Service ids (must be registered).
	 * @throws \OutOfBoundsException When a service is not registered.
	 */
	public function seal( string ...$ids ): void {
		foreach ( $ids as $id ) {
			if ( ! isset( $this->factories[ $id ] ) ) {
				throw new \OutOfBoundsException( sprintf( 'Service "%s" is not registered.', esc_html( $id ) ) );
			}
			$this->sealed[ $id ] = true;
		}
	}

	/**
	 * Whether a service is sealed.
	 *
	 * @param string $id Service id.
	 */
	public function is_sealed( string $id ): bool {
		return isset( $this->sealed[ $id ] );
	}

	/**
	 * Throws when the service is sealed.
	 *
	 * @param string $id Service id.
	 * @throws \LogicException When the service is sealed.
	 */
	private function assert_not_sealed( string $id ): void {
		if ( isset( $this->sealed[ $id ] ) ) {
			throw new \LogicException( sprintf( 'Service "%s" is sealed and cannot be replaced or decorated.', esc_html( $id ) ) );
		}
	}
}
