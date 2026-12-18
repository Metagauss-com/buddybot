<?php
/**
 * Provider registry (SRS 05 AIP-001, AIP-163).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

use BuddyBot\Advisor\Contracts\AiProvider;
use BuddyBot\Advisor\Storage\Options;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The only place that constructs provider adapters. Classes come only from the
 * `dpwap_ai_providers` filter (id => class). Never makes a network call.
 */
final class Provider_Registry {

	/**
	 * Catalogue.
	 *
	 * @var Catalogue
	 */
	private Catalogue $catalogue;

	/**
	 * Factory: fn( string $class, string $id ): AiProvider.
	 *
	 * @var callable|null
	 */
	private $factory;

	/**
	 * Constructed providers.
	 *
	 * @var array<string,AiProvider|null>
	 */
	private array $built = array();

	/**
	 * Registered classes (resolved once).
	 *
	 * @var array<string,string>|null
	 */
	private ?array $classes = null;

	/**
	 * Constructor.
	 *
	 * @param Catalogue     $catalogue Catalogue.
	 * @param callable|null $factory   fn( string $class, string $id ): AiProvider; default `new $class()`.
	 */
	public function __construct( Catalogue $catalogue, ?callable $factory = null ) {
		$this->catalogue = $catalogue;
		$this->factory   = $factory;
	}

	/**
	 * Registered ids.
	 *
	 * @return string[]
	 */
	public function ids(): array {
		return array_keys( $this->classes() );
	}

	/**
	 * Provider by id, constructed lazily once.
	 *
	 * @param string $id Provider id.
	 * @return AiProvider|null
	 */
	public function get( string $id ): ?AiProvider {
		if ( array_key_exists( $id, $this->built ) ) {
			return $this->built[ $id ];
		}
		$classes            = $this->classes();
		$this->built[ $id ] = isset( $classes[ $id ] ) ? $this->build( $classes[ $id ], $id ) : null;
		return $this->built[ $id ];
	}

	/**
	 * All registered providers.
	 *
	 * @return array<string,AiProvider>
	 */
	public function all(): array {
		$out = array();
		foreach ( $this->ids() as $id ) {
			$p = $this->get( $id );
			if ( null !== $p ) {
				$out[ $id ] = $p;
			}
		}
		return $out;
	}

	/**
	 * Active provider: provider_settings['active'] when registered and configured.
	 *
	 * @return AiProvider|null
	 */
	public function active(): ?AiProvider {
		$settings = get_option( Options::PROVIDER_SETTINGS, array() );
		$id       = is_array( $settings ) && isset( $settings['active'] ) && is_string( $settings['active'] ) ? $settings['active'] : '';
		if ( '' === $id ) {
			return null;
		}
		$p = $this->get( $id );
		return null !== $p && $p->is_configured() ? $p : null;
	}

	/**
	 * Catalogue (for adapters built by the default factory).
	 *
	 * @return Catalogue
	 */
	public function catalogue(): Catalogue {
		return $this->catalogue;
	}

	/**
	 * Filtered id => class map; invalid classes are dropped and logged once.
	 *
	 * @return array<string,string>
	 */
	private function classes(): array {
		if ( null !== $this->classes ) {
			return $this->classes;
		}
		$raw           = apply_filters( 'dpwap_ai_providers', array() );
		$this->classes = array();
		foreach ( is_array( $raw ) ? $raw : array() as $id => $class ) {
			if ( ! is_string( $id ) || ! is_string( $class ) || ! class_exists( $class ) || ! is_subclass_of( $class, AiProvider::class ) ) {
				Provider_Log::warn_once(
					'provider_class_invalid_' . ( is_scalar( $id ) ? (string) $id : '?' ),
					'A registered AI provider class was ignored.',
					array(
						'code'          => 'AI-SYS-099',
						'original_code' => 'provider_class_invalid',
						'provider'      => is_scalar( $id ) ? substr( (string) $id, 0, 40 ) : '',
					)
				);
				continue;
			}
			$this->classes[ $id ] = $class;
		}
		return $this->classes;
	}

	/**
	 * Constructs one provider.
	 *
	 * @param string $class_name Class.
	 * @param string $id    Id.
	 * @return AiProvider|null
	 */
	private function build( string $class_name, string $id ): ?AiProvider {
		try {
			$p = null === $this->factory ? new $class_name() : call_user_func( $this->factory, $class_name, $id );
		} catch ( \Throwable $e ) {
			unset( $e );
			$p = null;
		}
		return $p instanceof AiProvider ? $p : null;
	}
}
