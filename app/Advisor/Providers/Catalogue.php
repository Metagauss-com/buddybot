<?php
/**
 * Model catalogue as data (SRS 05 section 9, AIP-090..093, AIP-100).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

use BuddyBot\Advisor\Storage\Options;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Layers: bundled JSON < verified remote option < admin override option < filter `dpwap_ai_model_catalogue`.
 */
final class Catalogue {

	public const JSON_DEPTH = 32;

	/**
	 * Decoded bundled files by path (read once per request).
	 *
	 * @var array<string,array|null>
	 */
	private static array $files = array();

	/**
	 * Bundled JSON path.
	 *
	 * @var string
	 */
	private string $path;

	/**
	 * Merged catalogue of this instance (computed lazily).
	 *
	 * @var array|null
	 */
	private ?array $merged = null;

	/**
	 * Constructor.
	 *
	 * @param string|null $bundled_path Bundled JSON path; null = data/model-catalogue.json.
	 */
	public function __construct( ?string $bundled_path = null ) {
		$this->path = null === $bundled_path ? __DIR__ . '/data/model-catalogue.json' : $bundled_path;
	}

	/**
	 * Effective catalogue_version (highest layer that sets it).
	 *
	 * @return string
	 */
	public function version(): string {
		return (string) $this->merged()['catalogue_version'];
	}

	/**
	 * Models after layering.
	 *
	 * @param string $provider Provider filter ('' = all).
	 * @return Model_Info[]
	 */
	public function models( string $provider = '' ): array {
		$out = array();
		foreach ( $this->merged()['models'] as $row ) {
			if ( '' === $provider || $provider === $row['provider'] ) {
				$out[] = Model_Info::from_array( $row );
			}
		}
		return $out;
	}

	/**
	 * One model, or null when unknown.
	 *
	 * @param string $provider Provider.
	 * @param string $id       Model id.
	 * @return Model_Info|null
	 */
	public function model( string $provider, string $id ): ?Model_Info {
		$key = $provider . '|' . $id;
		$all = $this->merged()['models'];
		return isset( $all[ $key ] ) ? Model_Info::from_array( $all[ $key ] ) : null;
	}

	/**
	 * Profile default model id for a tier.
	 *
	 * @param string $profile  Profile.
	 * @param string $provider Provider.
	 * @param string $tier     Tier.
	 * @return string|null
	 */
	public function tier_default( string $profile, string $provider, string $tier ): ?string {
		$td = $this->merged()['tier_defaults'];
		$id = $td[ $profile ][ $provider ][ $tier ] ?? null;
		return is_string( $id ) && '' !== $id ? $id : null;
	}

	/**
	 * AIP-100: dpwap_ai_tier_models[provider][tier] > profile default > null.
	 * An override id missing from the catalogue gets a synthetic entry (price_known false).
	 *
	 * @param string $provider Provider.
	 * @param string $tier     Tier.
	 * @param string $profile  Profile ('' = option dpwap_ai_quality_profile).
	 * @return Model_Info|null
	 */
	public function resolve( string $provider, string $tier, string $profile = '' ): ?Model_Info {
		$overrides = get_option( Options::TIER_MODELS, array() );
		$id        = is_array( $overrides ) ? ( $overrides[ $provider ][ $tier ] ?? null ) : null;
		if ( is_string( $id ) && 1 === preg_match( '/^[A-Za-z0-9._:\/-]{1,128}$/', $id ) ) {
			$m = $this->model( $provider, $id );
			return null === $m ? Model_Info::synthetic( $provider, $id ) : $m;
		}
		$id = $this->tier_default( '' === $profile ? self::profile() : Tiers::profile( $profile ), $provider, $tier );
		return null === $id ? null : $this->model( $provider, $id );
	}

	/**
	 * Rule-1 downgrade target: the balanced model of the same provider and tier when it is cheaper;
	 * nothing for triage; never below mid for draft.
	 *
	 * @param string $provider      Provider.
	 * @param string $tier          Tier.
	 * @param string $current_model Current model id.
	 * @return Model_Info|null
	 */
	public function cheaper_in_tier( string $provider, string $tier, string $current_model ): ?Model_Info {
		if ( Tiers::TRIAGE === $tier ) {
			return null;
		}
		$id = $this->tier_default( 'balanced', $provider, $tier );
		if ( null === $id || $id === $current_model ) {
			return null;
		}
		$target  = $this->model( $provider, $id );
		$current = $this->model( $provider, $current_model );
		if ( null === $target || ( null !== $current && Tiers::hint_rank( $target->tier_hint ) >= Tiers::hint_rank( $current->tier_hint ) ) ) {
			return null;
		}
		if ( Tiers::DRAFT === $tier && ! in_array( $target->tier_hint, Tiers::MID_OR_ABOVE, true ) ) {
			return null;
		}
		return $target;
	}

	/**
	 * Past deprecated_after (end of that UTC day).
	 *
	 * @param Model_Info $m   Model.
	 * @param int|null   $now Unix time.
	 * @return bool
	 */
	public function is_deprecated( Model_Info $m, ?int $now = null ): bool {
		if ( null === $m->deprecated_after ) {
			return false;
		}
		$now = null === $now ? time() : $now;
		return $now > strtotime( $m->deprecated_after . ' 23:59:59 UTC' );
	}

	/**
	 * Models within $days of deprecated_after or past it (AIP-091).
	 *
	 * @param int      $days Window.
	 * @param int|null $now  Unix time.
	 * @return array[] { provider, id, deprecated_after, past }
	 */
	public function deprecation_warnings( int $days = 60, ?int $now = null ): array {
		$now = null === $now ? time() : $now;
		$out = array();
		foreach ( $this->models() as $m ) {
			if ( null === $m->deprecated_after ) {
				continue;
			}
			$at = (int) strtotime( $m->deprecated_after . ' 23:59:59 UTC' );
			if ( $at - $now <= $days * DAY_IN_SECONDS ) {
				$out[] = array(
					'provider'         => $m->provider,
					'id'               => $m->id,
					'deprecated_after' => $m->deprecated_after,
					'past'             => $now > $at,
				);
			}
		}
		return $out;
	}

	/**
	 * Days since the catalogue_version date (AIP-092 release check).
	 *
	 * @param int|null $now Unix time.
	 * @return int
	 */
	public function age_days( ?int $now = null ): int {
		$now  = null === $now ? time() : $now;
		$date = substr( $this->version(), 0, 10 );
		$ts   = 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? strtotime( $date . ' 00:00:00 UTC' ) : false;
		return false === $ts ? PHP_INT_MAX : (int) floor( ( $now - $ts ) / DAY_IN_SECONDS );
	}

	/**
	 * Per-provider metadata (`provider_meta`, e.g. the pinned anthropic-version), WP-07. Layers in
	 * the model order: bundled, signed remote, override option (the filter layer carries models only).
	 *
	 * @param string $provider Provider id.
	 * @return array
	 */
	public function provider_meta( string $provider ): array {
		$meta   = array();
		$remote = get_option( Options::CATALOGUE_REMOTE, null );
		$layers = array(
			$this->bundled(),
			is_array( $remote ) && true === ( $remote['signature_ok'] ?? null ) ? ( $remote['catalogue'] ?? null ) : null,
			get_option( Options::CATALOGUE_OVERRIDE, null ),
		);
		foreach ( $layers as $layer ) {
			if ( is_array( $layer ) && isset( $layer['provider_meta'][ $provider ] ) && is_array( $layer['provider_meta'][ $provider ] ) ) {
				$meta = array_merge( $meta, $layer['provider_meta'][ $provider ] );
			}
		}
		return $meta;
	}

	/**
	 * Quality profile option (default balanced).
	 *
	 * @return string
	 */
	public static function profile(): string {
		$p = get_option( Options::QUALITY_PROFILE, Tiers::DEFAULT_PROFILE );
		return Tiers::profile( is_string( $p ) ? $p : '' );
	}

	/**
	 * Clears the static file cache.
	 *
	 * @internal tests only.
	 * @return void
	 */
	public static function reset_cache(): void {
		self::$files = array();
	}

	/**
	 * Merged layers: catalogue_version, models (keyed provider|id), tier_defaults.
	 *
	 * @return array
	 */
	private function merged(): array {
		if ( null !== $this->merged ) {
			return $this->merged;
		}
		$cat = array(
			'catalogue_version' => '',
			'models'            => array(),
			'tier_defaults'     => array(),
		);
		$cat = $this->apply_layer( $cat, $this->bundled(), 'bundled' );

		$remote = get_option( Options::CATALOGUE_REMOTE, null );
		if ( is_array( $remote ) && true === ( $remote['signature_ok'] ?? null ) ) {
			$cat = $this->apply_layer( $cat, $remote['catalogue'] ?? null, 'remote' );
		}
		$override = get_option( Options::CATALOGUE_OVERRIDE, null );
		if ( null !== $override && false !== $override && '' !== $override ) {
			if ( is_array( $override ) && ! isset( $override['models'] ) && array_values( $override ) === $override ) {
				$override = array( 'models' => $override );
			}
			$cat = $this->apply_layer( $cat, $override, 'override' );
		}
		$public   = array(
			'catalogue_version' => $cat['catalogue_version'],
			'models'            => array_values( $cat['models'] ),
			'tier_defaults'     => $cat['tier_defaults'],
		);
		$filtered = apply_filters( 'dpwap_ai_model_catalogue', $public );
		if ( $filtered !== $public ) {
			$base = array(
				'catalogue_version' => $cat['catalogue_version'],
				'models'            => array(),
				'tier_defaults'     => array(),
			);
			$next = $this->apply_layer( $base, $filtered, 'filter' );
			$cat  = $next === $base ? $cat : $next;
		}
		$this->merged = $cat;
		return $cat;
	}

	/**
	 * Applies one layer per model id; a malformed layer is ignored with one warning.
	 *
	 * @param array  $cat   Current merged catalogue.
	 * @param mixed  $layer Layer.
	 * @param string $name  Layer name.
	 * @return array
	 */
	private function apply_layer( array $cat, $layer, string $name ): array {
		if ( ! is_array( $layer ) || ( isset( $layer['models'] ) && ! is_array( $layer['models'] ) ) || ( isset( $layer['tier_defaults'] ) && ! is_array( $layer['tier_defaults'] ) ) ) {
			Provider_Log::warn_once(
				'catalogue_' . $name,
				'Model catalogue layer ignored',
				array(
					'code'          => 'AI-SYS-099',
					'original_code' => 'catalogue_layer_invalid',
					'layer'         => $name,
				)
			);
			return $cat;
		}
		if ( isset( $layer['catalogue_version'] ) && is_string( $layer['catalogue_version'] ) && '' !== $layer['catalogue_version'] ) {
			$cat['catalogue_version'] = $layer['catalogue_version'];
		}
		foreach ( (array) ( $layer['models'] ?? array() ) as $row ) {
			if ( ! is_array( $row ) || empty( $row['id'] ) || empty( $row['provider'] ) || ! is_string( $row['id'] ) || ! is_string( $row['provider'] ) ) {
				continue;
			}
			$key                   = $row['provider'] . '|' . $row['id'];
			$cat['models'][ $key ] = isset( $cat['models'][ $key ] ) ? array_merge( $cat['models'][ $key ], $row ) : $row;
		}
		foreach ( (array) ( $layer['tier_defaults'] ?? array() ) as $profile => $providers ) {
			if ( ! is_array( $providers ) ) {
				continue;
			}
			foreach ( $providers as $provider => $tiers ) {
				if ( is_array( $tiers ) ) {
					$cat['tier_defaults'][ $profile ][ $provider ] = array_merge( $cat['tier_defaults'][ $profile ][ $provider ] ?? array(), $tiers );
				}
			}
		}
		return $cat;
	}

	/**
	 * Bundled JSON (local path only, read once per request).
	 *
	 * @return array|null
	 */
	private function bundled(): ?array {
		if ( ! array_key_exists( $this->path, self::$files ) ) {
			$data = null;
			if ( is_readable( $this->path ) ) {
				$raw  = file_get_contents( $this->path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- bundled local JSON file, never a URL
				$data = is_string( $raw ) ? json_decode( $raw, true, self::JSON_DEPTH ) : null;
			}
			self::$files[ $this->path ] = is_array( $data ) ? $data : null;
		}
		return self::$files[ $this->path ];
	}
}
