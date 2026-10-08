<?php
/**
 * Tiny manual dependency injection container.
 *
 * @package PaywallProjectAccess
 */

declare( strict_types=1 );

namespace PaywallProjectAccess;

/**
 * Tiny manual dependency injection container.
 *
 * @package PaywallProjectAccess
 */
final class Container {

	/** @var array<string,mixed> */
	private array $services = array();

	/** @var array<string,callable> */
	private array $factories = array();

	/**
	 * Set a service in the container.
	 *
	 * @param string $key   The service key.
	 * @param mixed  $value The service value.
	 * @return void
	 */
	public function set( string $key, mixed $value ): void {
		$this->services[ $key ] = $value;
	}

	/**
	 * Register a factory function for lazy service creation.
	 *
	 * Registering the same key twice is refused rather than silently accepted.
	 * It used to overwrite, which is a bad failure to have: two branches each
	 * adding a registration for the same service merge without a conflict, the
	 * later line wins, and whichever dependencies only the earlier line passed
	 * are quietly dropped — no error, no failing test, just a feature that
	 * stops working. Throwing turns that into a fatal on the first page load,
	 * which CI catches.
	 *
	 * Every lazy registration in this plugin already guards with has() before
	 * calling this, so nothing legitimate is caught by it. Deliberate
	 * replacement — injecting a mock in a test — goes through set(), which
	 * stays permissive on purpose.
	 *
	 * @param string   $key     The service key.
	 * @param callable $factory The factory function.
	 * @return void
	 * @throws \LogicException When the key already has a factory.
	 */
	public function factory( string $key, callable $factory ): void {
		if ( isset( $this->factories[ $key ] ) ) {
			throw new \LogicException(
				sprintf( 'Service "%s" is already registered; use set() to replace it deliberately.', esc_html( $key ) )
			);
		}
		$this->factories[ $key ] = $factory;
	}

	/**
	 * Check if a service exists in the container.
	 *
	 * @param string $key The service key.
	 * @return bool
	 */
	public function has( string $key ): bool {
		return isset( $this->services[ $key ] ) || isset( $this->factories[ $key ] );
	}

	/**
	 * Get a service from the container.
	 *
	 * @param string $key The service key.
	 * @return mixed The service value.
	 * @throws \RuntimeException When the service is not found.
	 */
	public function get( string $key ): mixed {
		if ( ! isset( $this->services[ $key ] ) && isset( $this->factories[ $key ] ) ) {
			$this->services[ $key ] = ( $this->factories[ $key ] )( $this );
		}
		if ( ! isset( $this->services[ $key ] ) ) {
			throw new \RuntimeException( sprintf( 'Service "%s" not found in container.', esc_html( $key ) ) );
		}
		return $this->services[ $key ];
	}
}
