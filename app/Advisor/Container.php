<?php
/**
 * Minimal service container with lazy singletons.
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lazy singleton per service id.
 */
final class Container {

	/**
	 * Factories by id.
	 *
	 * @var array<string, callable>
	 */
	private array $factories = array();

	/**
	 * Built instances by id.
	 *
	 * @var array<string, mixed>
	 */
	private array $instances = array();

	/**
	 * Registers a factory; replaces any earlier one and its instance.
	 *
	 * @param string   $id      Service id.
	 * @param callable $factory Receives the container, returns the service.
	 * @return void
	 */
	public function set( string $id, callable $factory ): void {
		$this->factories[ $id ] = $factory;
		unset( $this->instances[ $id ] );
	}

	/**
	 * Returns the service, building it on first use.
	 *
	 * @param string $id Service id.
	 * @return mixed
	 * @throws \OutOfBoundsException When the id is unknown.
	 */
	public function get( string $id ) {
		if ( array_key_exists( $id, $this->instances ) ) {
			return $this->instances[ $id ];
		}
		if ( ! isset( $this->factories[ $id ] ) ) {
			throw new \OutOfBoundsException( 'Unknown service id.' );
		}
		$this->instances[ $id ] = call_user_func( $this->factories[ $id ], $this );
		return $this->instances[ $id ];
	}

	/**
	 * Whether a factory is registered for the id.
	 *
	 * @param string $id Service id.
	 * @return bool
	 */
	public function has( string $id ): bool {
		return isset( $this->factories[ $id ] );
	}
}
