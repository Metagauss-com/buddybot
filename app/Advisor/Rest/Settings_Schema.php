<?php
/**
 * The one settings key list of bbai/v1 /settings (SRS 08 5.2; 03 section 4; WP-17b).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Rest;

use BuddyBot\Advisor\Authoring\AuthorResolver;
use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Http\ConsentGate;
use BuddyBot\Advisor\Providers\Budget_Guard;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Support\Capabilities;
use BuddyBot\Advisor\Support\Secret_Store;
use BuddyBot\Advisor\Support\Settings;
use BuddyBot\Advisor\Triggers\Dispatcher;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every key the module reads from `bbai_settings`, the budget option and the log level, with
 * type, range/enum, default and label key. Stores: `settings` (inside bbai_settings), `budget`
 * (bbai_budget sub key), `log_level` (option), `consent` and `plan` (read only here: consent has
 * its own route, retention comes from the plan). Unknown keys and bad types are refused by name.
 */
final class Settings_Schema {

	public const MAX_LIST  = 50;
	public const MAX_TEXT  = 200;
	public const ID_RE     = '/^[a-z0-9_]{1,40}$/';
	public const LANG_RE   = '/^[A-Za-z]{2,3}([_-][A-Za-z0-9]{2,8})*$/';
	public const LOG_LEVEL = array( 'error', 'warning', 'info' );

	/**
	 * Keys that widen access or logging; a change is logged with the user id (JOB-416).
	 */
	public const WIDENING = array( 'allow_external_clients', 'log_level', Options::SET_EMAIL_RECIPIENTS, 'notify.webhook_url', 'delete_data_on_uninstall' );

	/**
	 * Key list.
	 *
	 * @return array<string,array> key => definition.
	 */
	public static function keys(): array {
		$int  = static function ( int $default_value, int $min, int $max, string $store = 'settings' ): array {
			return array(
				'type'    => 'integer',
				'default' => $default_value,
				'minimum' => $min,
				'maximum' => $max,
				'store'   => $store,
			);
		};
		$bool = static function ( bool $default_value = false ): array {
			return array(
				'type'    => 'boolean',
				'default' => $default_value,
				'store'   => 'settings',
			);
		};
		$b    = Budget_Guard::DEFAULTS;
		$keys = array(
			Options::SET_MAX_CANDIDATES            => $int( 25, 1, 30 ),
			Options::SET_MAX_NEW_POSTS             => $int( 5, 0, 10 ),
			Options::SET_MIN_DAYS_SINCE_EDIT       => $int( 14, 0, 365 ),
			Options::SET_AUTHORSHIP                => array(
				'type'       => 'object',
				'default'    => array( 'mode' => 'approver' ),
				'store'      => 'settings',
				'properties' => array(
					'mode'             => array(
						'type' => 'string',
						'enum' => AuthorResolver::MODES,
					),
					'user_ids'         => array(
						'type'  => 'array',
						'items' => array( 'type' => 'integer' ),
					),
					'category_map'     => array( 'type' => 'object' ),
					'fallback_user_id' => array( 'type' => 'integer' ),
				),
			),
			Options::SET_ALLOW_NEW_TAGS            => $bool(),
			Options::SET_DISCLOSURE_ENABLED        => $bool(),
			Options::SET_DISCLOSURE_TEXT           => array(
				'type'       => 'string',
				'default'    => '',
				'max_length' => self::MAX_TEXT,
				'store'      => 'settings',
			),
			Options::SET_DISCLOSURE_SCOPE          => array(
				'type'    => 'string',
				'default' => 'new_only',
				'enum'    => array( 'new_only', 'new_and_edited' ),
				'store'   => 'settings',
			),
			Options::SET_ALLOW_SENSITIVE_NEW_POSTS => $bool(),
			Settings::SNAPSHOT_TOP_N               => $int( Settings::DEFAULT_TOP_N, 1, 1000 ),
			Settings::MIN_IMPRESSIONS              => $int( Settings::DEFAULT_MIN_IMPRESS, 0, 100000 ),
			Settings::RETENTION_SNAPSHOTS          => $int( Settings::DEFAULT_RETENTION, 1, Settings::RETENTION_MAX_DAYS ),
			Settings::SNAPSHOT_MAX_ROWS            => $int( Settings::DEFAULT_MAX_ROWS, 1000, 10000000 ),
			Settings::SIGNALS_ENABLED              => array(
				'type'    => array( 'array', 'null' ),
				'default' => null,
				'items'   => array(
					'type'    => 'string',
					'pattern' => self::ID_RE,
				),
				'store'   => 'settings',
			),
			'languages'                            => array(
				'type'    => 'array',
				'default' => array(),
				'items'   => array(
					'type'    => 'string',
					'pattern' => self::LANG_RE,
				),
				'store'   => 'settings',
			),
			'post_types'                           => array(
				'type'    => 'array',
				'default' => array(),
				'items'   => array(
					'type'    => 'string',
					'pattern' => self::ID_RE,
				),
				'store'   => 'settings',
			),
			'schedule'                             => array(
				'type'       => 'object',
				'default'    => array(
					'cadence' => 'off',
					'weekday' => 1,
					'hour'    => 3,
				),
				'store'      => 'settings',
				'properties' => array(
					'cadence' => array(
						'type' => 'string',
						'enum' => Dispatcher::CADENCES,
					),
					'weekday' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 7,
					),
					'hour'    => array(
						'type'    => 'integer',
						'minimum' => 0,
						'maximum' => 23,
					),
				),
			),
			'time_budget'                          => $int( 0, 0, 300 ),
			'seo_adapter'                          => array(
				'type'    => 'string',
				'default' => 'auto',
				'pattern' => self::ID_RE,
				'store'   => 'settings',
			),
			'allow_external_clients'               => $bool(),
			// WP-21b (H-30): the uninstall flag has its own option (read by uninstall.php without the module).
			'delete_data_on_uninstall'             => array(
				'type'    => 'boolean',
				'default' => false,
				'store'   => 'delete_data',
			),
			Options::SET_EMAIL_RECIPIENTS          => array(
				'type'    => 'array',
				'default' => array(),
				'items'   => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'store'   => 'settings',
			),
			Options::SET_EMAIL_HTML                => $bool(),
			Options::SET_EMAIL_HOUR                => $int( 9, 0, 23 ),
			'onboarding'                           => array(
				'type'     => 'object',
				'default'  => array(),
				'store'    => 'settings',
				'readonly' => true,
			),
			'log_level'                            => array(
				'type'    => 'string',
				'default' => 'warning',
				'enum'    => self::LOG_LEVEL,
				'store'   => 'log_level',
			),
			'consent.payload_level'                => array(
				'type'     => 'string',
				'default'  => 'titles_urls_metrics',
				'enum'     => Options::PAYLOAD_LEVELS,
				'store'    => 'consent',
				'readonly' => true,
			),
			'history_retention_days'               => array(
				'type'     => 'integer',
				'default'  => 30,
				'store'    => 'plan',
				'readonly' => true,
			),
		);
		foreach ( array( 'run_cap_micros', 'day_cap_micros', 'month_cap_micros', 'run_cap_tokens' ) as $k ) {
			$keys[ 'budget.' . $k ] = $int( (int) $b[ $k ], 0, PHP_INT_MAX, 'budget' );
		}
		$keys['budget.warn_pct']              = $int( (int) $b['warn_pct'], 1, 100, 'budget' );
		$keys['budget.downgrade_pct']         = $int( (int) $b['downgrade_pct'], 1, 100, 'budget' );
		$keys['budget.unknown_price_mode']    = array(
			'type'    => 'string',
			'default' => $b['unknown_price_mode'],
			'enum'    => array( 'tokens', 'block' ),
			'store'   => 'budget',
		);
		$keys['budget.auto_resume_scheduled'] = array(
			'type'    => 'boolean',
			'default' => true,
			'store'   => 'budget',
		);
		$keys['budget.auto_resume_manual']    = array(
			'type'    => 'boolean',
			'default' => false,
			'store'   => 'budget',
		);
		$keys['budget.currency']              = array(
			'type'     => 'string',
			'default'  => 'USD',
			'store'    => 'budget',
			'readonly' => true,
		);
		// WP-20b: extra keys (the premium build adds its own; core keys are never replaced).
		$extra = apply_filters( 'bbai_settings_schema_keys', array() );
		foreach ( is_array( $extra ) ? $extra : array() as $k => $def ) {
			if ( is_string( $k ) && is_array( $def ) && ! isset( $keys[ $k ] ) && isset( $def['type'], $def['store'] ) && 'settings' === $def['store'] ) {
				$keys[ $k ] = $def;
			}
		}
		foreach ( $keys as $k => $def ) {
			$keys[ $k ]['label']     = 'settings.' . $k;
			$keys[ $k ]['readonly']  = ! empty( $def['readonly'] );
			$keys[ $k ]['secret']    = ! empty( $def['secret'] ); // Core settings are never secrets; an extra key may be (masked on read, bbai_secrets to change).
			$keys[ $k ]['secret_id'] = isset( $def['secret_id'] ) && is_string( $def['secret_id'] ) && '' !== Secret_Store::option_for( $def['secret_id'] ) ? $def['secret_id'] : ''; // H-51: the value lives encrypted in the Secret_Store, never in bbai_settings.
		}
		return $keys;
	}

	/**
	 * Public schema list (no storage detail).
	 *
	 * @return array[]
	 */
	public static function public_list(): array {
		$out = array();
		foreach ( self::keys() as $k => $def ) {
			unset( $def['store'], $def['secret_id'] );
			$out[] = array( 'key' => $k ) + $def;
		}
		return $out;
	}

	/**
	 * Current values (defaults when unset); `fields` narrows the list.
	 *
	 * @param string[]|null $fields Keys.
	 * @return array|\WP_Error
	 */
	public static function read( ?array $fields = null ) {
		$keys = self::keys();
		if ( null !== $fields ) {
			foreach ( $fields as $f ) {
				if ( ! isset( $keys[ $f ] ) ) {
					return BaseController::invalid( 'fields' );
				}
			}
			$keys = array_intersect_key( $keys, array_flip( $fields ) );
		}
		$set    = get_option( Options::SETTINGS, array() );
		$set    = is_array( $set ) ? $set : array();
		$budget = Budget_Guard::settings();
		$out    = array();
		foreach ( $keys as $k => $def ) {
			if ( '' !== $def['secret_id'] ) {
				// Never the value. Users with bbai_secrets get the hint (host and the last characters); everyone else
				// only learns whether one is set (WP-21c).
				$hint      = self::secret_hint( $def, $k );
				$out[ $k ] = current_user_can( Capabilities::SECRETS ) ? $hint : '' !== $hint;
				continue;
			}
			switch ( $def['store'] ) {
				case 'budget':
					$v = $budget[ substr( $k, 7 ) ] ?? $def['default'];
					break;
				case 'delete_data':
					$v = '1' === (string) get_option( Options::DELETE_DATA, '0' );
					break;
				case 'log_level':
					$v = get_option( Options::LOG_LEVEL, $def['default'] );
					$v = in_array( $v, self::LOG_LEVEL, true ) ? $v : $def['default'];
					break;
				case 'consent':
					$rec = ConsentGate::record();
					$v   = is_array( $rec ) && in_array( $rec['payload_level'] ?? '', Options::PAYLOAD_LEVELS, true ) ? $rec['payload_level'] : $def['default'];
					break;
				case 'plan':
					$c = Bootstrap::container();
					$v = null !== $c && $c->has( 'entitlements' ) ? (int) $c->get( 'entitlements' )->limit( 'history_retention_days' ) : $def['default'];
					break;
				default:
					$v = array_key_exists( $k, $set ) ? $set[ $k ] : $def['default'];
			}
			if ( Options::SET_AUTHORSHIP === $k && is_array( $v ) ) {
				unset( $v['rr_cursor'] );
			}
			$out[ $k ] = $def['secret'] ? '' : $v;
		}
		return $out;
	}

	/**
	 * Validates a partial body; unknown, read-only or wrongly typed keys -> 400 naming the key.
	 *
	 * @param array $body Body.
	 * @return array|\WP_Error Clean key => value.
	 */
	public static function validate( array $body ) {
		$keys = self::keys();
		$out  = array();
		foreach ( $body as $k => $v ) {
			$k = (string) $k;
			if ( ! isset( $keys[ $k ] ) || $keys[ $k ]['readonly'] ) {
				return self::refuse( $k );
			}
			$clean = self::value( $keys[ $k ], $v );
			if ( null === $clean && ! ( null === $v && is_array( $keys[ $k ]['type'] ) ) ) {
				return self::refuse( $k );
			}
			$out[ $k ] = $clean;
		}
		return $out;
	}

	/**
	 * 400 naming the key (dots kept for budget.* keys).
	 *
	 * @param string $key Key.
	 * @return \WP_Error
	 */
	private static function refuse( string $key ): \WP_Error {
		return BaseController::error( 'invalid_param', array( 'field' => substr( (string) preg_replace( '/[^a-z0-9_.]/', '', strtolower( $key ) ), 0, 64 ) ) );
	}

	/**
	 * Saves clean values (partial merge per store).
	 *
	 * @param array $clean Clean values.
	 * @return string[] Changed keys.
	 */
	public static function write( array $clean ): array {
		$keys    = self::keys();
		$before  = self::read( array_keys( $clean ) );
		$set     = get_option( Options::SETTINGS, array() );
		$set     = is_array( $set ) ? $set : array();
		$budget  = get_option( Options::BUDGET, array() );
		$budget  = is_array( $budget ) ? $budget : array();
		$changed = array();
		foreach ( $clean as $k => $v ) {
			if ( '' !== $keys[ $k ]['secret_id'] ) {
				if ( self::write_secret( $keys[ $k ], $k, (string) $v ) ) {
					$changed[] = $k;
				}
				continue;
			}
			if ( is_array( $before ) && ( $before[ $k ] ?? null ) === $v ) {
				continue;
			}
			$changed[] = $k;
			switch ( $keys[ $k ]['store'] ) {
				case 'budget':
					$budget[ substr( $k, 7 ) ] = $v;
					break;
				case 'log_level':
					update_option( Options::LOG_LEVEL, $v, false );
					break;
				case 'delete_data':
					update_option( Options::DELETE_DATA, $v ? '1' : '0', false );
					break;
				default:
					if ( 'object' === $keys[ $k ]['type'] ) {
						$old = is_array( $set[ $k ] ?? null ) ? $set[ $k ] : array();
						$v   = array_merge( $old, $v );
					}
					$set[ $k ] = $v;
			}
		}
		if ( array() !== $changed ) {
			update_option( Options::SETTINGS, $set, false );
			update_option( Options::BUDGET, $budget, false );
		}
		return $changed;
	}

	/**
	 * Secret store from the container.
	 *
	 * @return Secret_Store
	 */
	private static function secrets(): Secret_Store {
		$c = Bootstrap::container();
		return null !== $c && $c->has( 'secrets' ) ? $c->get( 'secrets' ) : new Secret_Store();
	}

	/**
	 * Masked hint of a stored secret setting (adopts a plaintext value from an earlier build first).
	 *
	 * @param array  $def Definition.
	 * @param string $key Setting key.
	 * @return string
	 */
	private static function secret_hint( array $def, string $key ): string {
		$store = self::secrets();
		$store->adopt_legacy( $def['secret_id'], $key );
		return $store->masked( $def['secret_id'] );
	}

	/**
	 * Stores or clears a secret setting.
	 *
	 * @param array  $def   Definition.
	 * @param string $key   Setting key.
	 * @param string $value New value ('' clears).
	 * @return bool Whether the stored value changed.
	 */
	private static function write_secret( array $def, string $key, string $value ): bool {
		$store = self::secrets();
		$id    = $def['secret_id'];
		$store->adopt_legacy( $id, $key );
		$old = $store->get( $id );
		if ( '' === $value ) {
			if ( null === $old && 'missing' === $store->status( $id ) ) {
				return false;
			}
			$store->delete( $id );
			return true;
		}
		if ( trim( $value ) === $old ) {
			return false;
		}
		return $store->set( $id, $value )->ok;
	}

	/**
	 * Refuses a save of a secret setting that can't be stored (no encryption on this server), before anything is written.
	 *
	 * @param array $clean Clean values.
	 * @return \WP_Error|null
	 */
	public static function preflight_secrets( array $clean ): ?\WP_Error {
		foreach ( self::keys() as $k => $def ) {
			if ( '' === $def['secret_id'] || ! isset( $clean[ $k ] ) || '' === $clean[ $k ] ) {
				continue;
			}
			if ( '' === \BuddyBot\Advisor\Support\Encryption::available_method() ) {
				return new \WP_Error(
					'bbai_invalid_param',
					__( 'This server can\'t encrypt secrets (no sodium or OpenSSL). Define the key in wp-config.php instead.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
					array(
						'status' => 400,
						'param'  => $k,
						'reason' => 'cannot_encrypt',
					)
				);
			}
		}
		return null;
	}

	/**
	 * Clean value for a definition, or null when invalid.
	 *
	 * @param array $def Definition.
	 * @param mixed $v   Value.
	 * @return mixed|null
	 */
	private static function value( array $def, $v ) {
		$type = is_array( $def['type'] ) ? $def['type'][0] : $def['type'];
		switch ( $type ) {
			case 'boolean':
				return is_bool( $v ) ? $v : null;
			case 'integer':
				if ( ! is_int( $v ) || ( isset( $def['minimum'] ) && $v < $def['minimum'] ) || ( isset( $def['maximum'] ) && $v > $def['maximum'] ) ) {
					return null;
				}
				return $v;
			case 'string':
				if ( ! is_string( $v ) || ( isset( $def['enum'] ) && ! in_array( $v, $def['enum'], true ) ) || ( isset( $def['pattern'] ) && ! preg_match( $def['pattern'], $v ) ) ) {
					return null;
				}
				if ( isset( $def['max_length'] ) && strlen( $v ) > $def['max_length'] ) {
					return null;
				}
				return isset( $def['max_length'] ) ? sanitize_text_field( $v ) : $v;
			case 'array':
				if ( ! is_array( $v ) || count( $v ) > self::MAX_LIST || array_values( $v ) !== $v ) {
					return null;
				}
				foreach ( $v as $one ) {
					if ( null === self::value( $def['items'], $one ) ) {
						return null;
					}
				}
				return array_values( array_unique( $v ) );
			case 'object':
				return self::object( $def, $v );
		}
		return null;
	}

	/**
	 * Object value: only declared properties; category_map term id => user id.
	 *
	 * @param array $def Definition.
	 * @param mixed $v   Value.
	 * @return array|null
	 */
	private static function object( array $def, $v ): ?array {
		if ( ! is_array( $v ) || empty( $def['properties'] ) ) {
			return null;
		}
		$out = array();
		foreach ( $v as $k => $one ) {
			$prop = $def['properties'][ (string) $k ] ?? null;
			if ( null === $prop ) {
				return null;
			}
			if ( 'category_map' === $k ) {
				if ( ! is_array( $one ) || count( $one ) > self::MAX_LIST ) {
					return null;
				}
				$map = array();
				foreach ( $one as $term => $user ) {
					if ( ! is_numeric( $term ) || (int) $term < 1 || ! is_int( $user ) || $user < 1 ) {
						return null;
					}
					$map[ (int) $term ] = $user;
				}
				$out[ $k ] = $map;
				continue;
			}
			$clean = 'integer' === $prop['type'] && ! isset( $prop['minimum'] ) ? ( is_int( $one ) && $one >= 0 ? $one : null ) : self::value( $prop + array( 'items' => array( 'type' => 'integer' ) ), $one );
			if ( null === $clean ) {
				return null;
			}
			$out[ (string) $k ] = $clean;
		}
		return $out;
	}
}
