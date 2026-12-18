<?php
/**
 * JSON schema compiler with the conservative strict-mode subset (SRS 05 AIP-040, 4.1; 06 PIP-020).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Checks a source schema against the subset every v1 provider accepts and returns the copy that is
 * sent. Knows no stage names. Deterministic: same input, same output (key order preserved).
 */
final class Schema_Compiler {

	public const MAX_DEPTH = 5;
	public const FORBIDDEN = array( 'oneOf', 'allOf', 'not', '$ref', '$defs', 'definitions', 'patternProperties', 'if', 'then', 'else', 'dependentSchemas' );
	public const PHP_ONLY  = array( 'x-max', 'x-min' );

	/**
	 * Provider copy of a conforming schema.
	 *
	 * @param array  $schema   Source schema.
	 * @param string $provider Provider id.
	 * @return array|\WP_Error 'dpwap_ai_bad_request' with data.violations on a non-conforming source.
	 */
	public static function for_provider( array $schema, string $provider ) {
		$violations = self::check_subset( $schema );
		if ( array() !== $violations ) {
			return Errors::make(
				Errors::BAD_REQUEST,
				$provider,
				array(
					'raw_code'   => 'schema_not_subset',
					'violations' => $violations,
				)
			);
		}
		$out = self::strip( $schema );
		switch ( $provider ) {
			case Provider_Ids::GEMINI:
				// WP-08: Gemini responseJsonSchema accepts the whole subset (ai.google.dev structured output); identical copy.
				return $out;
			case Provider_Ids::COMPAT:
				// WP-08: OpenAI strict subset; json_object/prompt_only modes send the same text in the system prompt.
				return $out;
			case Provider_Ids::WP_CLIENT:
				// WP-08: as_json_response() takes the same schema; the connector may ignore it (AIP-022).
				return $out;
			case Provider_Ids::ANTHROPIC:
			case Provider_Ids::OPENAI:
			default:
				// Same subset for every v1 provider (OpenAI strict mode).
				return $out;
		}
	}

	/**
	 * Subset violations as "<json path>: <rule>"; empty when the schema conforms.
	 *
	 * @param array $schema Schema.
	 * @return string[]
	 */
	public static function check_subset( array $schema ): array {
		$out = array();
		if ( 'object' !== ( $schema['type'] ?? null ) ) {
			$out[] = '$: root must be an object';
		}
		self::walk( $schema, '$', 1, $out );
		return $out;
	}

	/**
	 * Recursive check.
	 *
	 * @param array    $node  Schema node.
	 * @param string   $path  JSON path.
	 * @param int      $depth Object/array nesting depth (root = 1).
	 * @param string[] $out   Violations.
	 * @return void
	 */
	private static function walk( array $node, string $path, int $depth, array &$out ): void {
		if ( $depth > self::MAX_DEPTH ) {
			$out[] = $path . ': depth over ' . self::MAX_DEPTH;
			return;
		}
		foreach ( self::FORBIDDEN as $kw ) {
			if ( array_key_exists( $kw, $node ) ) {
				$out[] = $path . ': keyword ' . $kw . ' not allowed';
			}
		}
		if ( isset( $node['minItems'] ) && ! in_array( $node['minItems'], array( 0, 1 ), true ) ) {
			$out[] = $path . ': minItems must be 0 or 1';
		}
		if ( array_key_exists( 'anyOf', $node ) && ! self::nullable_any_of( $node['anyOf'] ) ) {
			$out[] = $path . ': anyOf only as [ {type:X}, {type:null} ]';
		}
		if ( array_key_exists( 'anyOf', $node ) && is_array( $node['anyOf'] ) ) {
			foreach ( $node['anyOf'] as $i => $alt ) {
				if ( is_array( $alt ) ) {
					self::walk( $alt, $path . '.anyOf[' . $i . ']', $depth, $out );
				}
			}
		}
		$type = $node['type'] ?? null;
		if ( is_array( $type ) && ! self::nullable_type( $type ) ) {
			$out[] = $path . ': type list only as [X, "null"]';
		}
		$types = is_array( $type ) ? $type : array( $type );
		if ( in_array( 'object', $types, true ) ) {
			$props = $node['properties'] ?? array();
			if ( ! is_array( $props ) ) {
				$out[] = $path . ': properties must be an object';
				$props = array();
			}
			if ( false !== ( $node['additionalProperties'] ?? null ) ) {
				$out[] = $path . ': additionalProperties must be false';
			}
			$required = $node['required'] ?? null;
			if ( ! is_array( $required ) || array_values( $required ) !== array_map( 'strval', array_keys( $props ) ) ) {
				$out[] = $path . ': required must list every property in order';
			}
			foreach ( $props as $name => $child ) {
				if ( is_array( $child ) ) {
					self::walk( $child, $path . '.' . $name, $depth + 1, $out );
				} else {
					$out[] = $path . '.' . $name . ': property schema must be an object';
				}
			}
		}
		if ( in_array( 'array', $types, true ) && isset( $node['items'] ) ) {
			if ( is_array( $node['items'] ) ) {
				self::walk( $node['items'], $path . '[]', $depth + 1, $out );
			} else {
				$out[] = $path . '[]: items must be a schema';
			}
		}
	}

	/**
	 * Nullable anyOf pattern: exactly [ {type:X}, {type:null} ] (either order).
	 *
	 * @param mixed $any anyOf value.
	 * @return bool
	 */
	private static function nullable_any_of( $any ): bool {
		if ( ! is_array( $any ) || 2 !== count( $any ) ) {
			return false;
		}
		$types = array();
		foreach ( $any as $alt ) {
			if ( ! is_array( $alt ) || ! isset( $alt['type'] ) || ! is_string( $alt['type'] ) ) {
				return false;
			}
			$types[] = $alt['type'];
		}
		return in_array( 'null', $types, true ) && 'null' !== ( 'null' === $types[0] ? $types[1] : $types[0] );
	}

	/**
	 * Nullable type list: [X, "null"].
	 *
	 * @param array $type Type list.
	 * @return bool
	 */
	private static function nullable_type( array $type ): bool {
		return 2 === count( $type ) && in_array( 'null', $type, true ) && 1 === count( array_diff( $type, array( 'null' ) ) );
	}

	/**
	 * Removes PHP_ONLY keys at every level; order of everything else unchanged.
	 *
	 * @param array $node Node.
	 * @return array
	 */
	private static function strip( array $node ): array {
		$out = array();
		foreach ( $node as $k => $v ) {
			if ( is_string( $k ) && in_array( $k, self::PHP_ONLY, true ) ) {
				continue;
			}
			$out[ $k ] = is_array( $v ) ? self::strip( $v ) : $v;
		}
		return $out;
	}
}
