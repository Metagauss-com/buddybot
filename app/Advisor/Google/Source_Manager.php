<?php
/**
 * Source registry, active source per family and fallback chain (SRS 04 GOO-002, GOO-003, GOO-016, GOO-063).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Google;

use BuddyBot\Advisor\Contracts\GoogleSource;
use BuddyBot\Advisor\Storage\Options;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Only the manager constructs sources (lazy; nothing on front-end boot).
 */
final class Source_Manager {

	/** Rung D placeholder (GOO-063, A-09-14): while disabled, oauth_relay is never registered. */
	public const RELAY_STATUS = 'disabled';

	public const FAMILIES = array( 'gsc', 'ga4' );

	public const DEFAULTS = array(
		'internal'        => Internal_Source::class,
		'csv'             => Csv_Source::class,
		'sitekit'         => Sitekit_Source::class,
		'service_account' => Service_Account_Source::class,
	);

	/** Families each built-in source can serve. Filter-registered sources may serve any family. */
	public const SOURCE_FAMILIES = array(
		'internal'        => array( 'wp' ),
		'csv'             => array( 'gsc', 'ga4' ),
		'sitekit'         => array( 'gsc', 'ga4' ),
		'service_account' => array( 'gsc', 'ga4' ),
	);

	public const FALLBACKS = array( 'csv', 'internal' );

	/**
	 * Factory ( string $class, string $id ) => GoogleSource.
	 *
	 * @var callable|null
	 */
	private $factory;

	/**
	 * Built sources.
	 *
	 * @var array<string,GoogleSource>
	 */
	private array $built = array();

	/**
	 * Registry cache.
	 *
	 * @var array<string,string>|null
	 */
	private ?array $registry = null;

	/**
	 * Constructor.
	 *
	 * @param callable|null $factory Source factory (tests, container).
	 */
	public function __construct( ?callable $factory = null ) {
		$this->factory = $factory;
	}

	/**
	 * Registry id => class, through `dpwap_ai_google_sources_registry`.
	 *
	 * @return array<string,string>
	 */
	public function registry(): array {
		if ( null !== $this->registry ) {
			return $this->registry;
		}
		$reg = apply_filters( 'dpwap_ai_google_sources_registry', self::DEFAULTS );
		$reg = is_array( $reg ) ? $reg : self::DEFAULTS;
		$out = array();
		foreach ( $reg as $id => $class ) {
			if ( ! is_string( $id ) || 1 !== preg_match( '/^[a-z0-9_]{1,32}$/', $id ) || ! is_string( $class ) ) {
				continue;
			}
			if ( 'oauth_relay' === $id && 'disabled' === self::RELAY_STATUS ) {
				continue;
			}
			if ( ! class_exists( $class ) || ! in_array( GoogleSource::class, (array) class_implements( $class ), true ) ) {
				continue;
			}
			$out[ $id ] = $class;
		}
		$out           += array( 'internal' => Internal_Source::class );
		$this->registry = $out;
		return $out;
	}

	/**
	 * Registered ids.
	 *
	 * @return string[]
	 */
	public function ids(): array {
		return array_keys( $this->registry() );
	}

	/**
	 * Source instance (lazy) or null.
	 *
	 * @param string $id Id.
	 * @return GoogleSource|null
	 */
	public function get( string $id ): ?GoogleSource {
		if ( isset( $this->built[ $id ] ) ) {
			return $this->built[ $id ];
		}
		$reg = $this->registry();
		if ( ! isset( $reg[ $id ] ) ) {
			return null;
		}
		$class = $reg[ $id ];
		$src   = null === $this->factory ? new $class() : call_user_func( $this->factory, $class, $id );
		if ( ! $src instanceof GoogleSource ) {
			return null;
		}
		$this->built[ $id ] = $src;
		return $src;
	}

	/**
	 * Active source map {gsc: id, ga4: id}.
	 *
	 * @return array<string,string>
	 */
	public static function active_map(): array {
		$map = get_option( Options::GOOGLE_SOURCES, array() );
		$out = array();
		foreach ( self::FAMILIES as $f ) {
			if ( is_array( $map ) && isset( $map[ $f ] ) && is_string( $map[ $f ] ) ) {
				$out[ $f ] = $map[ $f ];
			}
		}
		return $out;
	}

	/**
	 * Active source of a family.
	 *
	 * @param string $family gsc|ga4.
	 * @return GoogleSource|null
	 */
	public function active( string $family ): ?GoogleSource {
		$map = self::active_map();
		return isset( $map[ $family ] ) ? $this->get( $map[ $family ] ) : null;
	}

	/**
	 * Sets the active source of a family. Never deletes snapshots.
	 *
	 * @param string $family gsc|ga4.
	 * @param string $id     Source id.
	 * @return true|\WP_Error
	 */
	public function set_active( string $family, string $id ) {
		$reg = $this->registry();
		if ( ! in_array( $family, self::FAMILIES, true ) || ! isset( $reg[ $id ] ) || ( isset( self::SOURCE_FAMILIES[ $id ] ) && ! in_array( $family, self::SOURCE_FAMILIES[ $id ], true ) ) ) {
			return new \WP_Error( 'dpwap_ai_invalid_param', __( 'This data source cannot be used for that kind of data.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), array( 'status' => 400 ) );
		}
		$map            = self::active_map();
		$map[ $family ] = $id;
		update_option( Options::GOOGLE_SOURCES, $map, false );
		return true;
	}

	/**
	 * Removes a source from the active map.
	 *
	 * @param string $id Source id.
	 * @return void
	 */
	public static function forget( string $id ): void {
		$map = self::active_map();
		$new = array_filter(
			$map,
			static function ( $v ) use ( $id ) {
				return $v !== $id;
			}
		);
		if ( $new !== $map ) {
			update_option( Options::GOOGLE_SOURCES, $new, false );
		}
	}

	/**
	 * Fallback source id (GOO-016, A-09-15).
	 *
	 * @return string
	 */
	public function fallback_id(): string {
		$v = get_option( Options::GOOGLE_FALLBACK, '' );
		if ( is_string( $v ) && in_array( $v, self::FALLBACKS, true ) ) {
			return $v;
		}
		$csv = $this->get( 'csv' );
		return null !== $csv && $csv->is_available() ? 'csv' : 'internal';
	}

	/**
	 * Active, then fallback, then internal (deduplicated).
	 *
	 * @param string $family gsc|ga4.
	 * @return GoogleSource[]
	 */
	public function chain( string $family ): array {
		$ids = array();
		$map = self::active_map();
		if ( isset( $map[ $family ] ) ) {
			$ids[] = $map[ $family ];
		}
		$ids[] = $this->fallback_id();
		$ids[] = 'internal';
		$out   = array();
		foreach ( array_unique( $ids ) as $id ) {
			$src = $this->get( $id );
			if ( null !== $src ) {
				$out[] = $src;
			}
		}
		return $out;
	}

	/**
	 * Search analytics through the chain.
	 *
	 * @param Window $w          Window.
	 * @param array  $dimensions Dimensions.
	 * @param int    $row_limit  Row limit.
	 * @return Row_Set|\WP_Error
	 */
	public function fetch_search_analytics( Window $w, array $dimensions, int $row_limit ) {
		return $this->walk(
			'gsc',
			static function ( GoogleSource $s ) use ( $w, $dimensions, $row_limit ) {
				return $s->fetch_search_analytics( $w, $dimensions, $row_limit );
			}
		);
	}

	/**
	 * GA4 report through the chain.
	 *
	 * @param Window    $w Window.
	 * @param Ga4_Query $q Query.
	 * @return Row_Set|\WP_Error
	 */
	public function fetch_ga4_report( Window $w, Ga4_Query $q ) {
		return $this->walk(
			'ga4',
			static function ( GoogleSource $s ) use ( $w, $q ) {
				return $s->fetch_ga4_report( $w, $q );
			}
		);
	}

	/**
	 * Walks the chain: non-transient failures move on, transient ones go back to the caller (WP-10 reschedules).
	 *
	 * @param string   $family Family.
	 * @param callable $call   Call.
	 * @return Row_Set|\WP_Error
	 */
	private function walk( string $family, callable $call ) {
		$last = null;
		foreach ( $this->chain( $family ) as $src ) {
			try {
				if ( ! $src->is_available() ) {
					continue;
				}
				$res = call_user_func( $call, $src );
			} catch ( \Throwable $e ) {
				$res = Errors::internal( $src->id() );
			}
			if ( $res instanceof Row_Set ) {
				return $res;
			}
			if ( ! $res instanceof \WP_Error ) {
				$res = Errors::internal( $src->id() );
			}
			if ( in_array( Errors::code( $res ), Errors::TRANSIENT, true ) ) {
				return $res;
			}
			$last = $res;
		}
		return null === $last ? Errors::make( 'google_unavailable', 'manager' ) : $last;
	}
}
