<?php
/**
 * Prompt files `Pipeline/PromptStore/<id>.md` (SRS 06 PIP-005; SRS 13 TST-110; A-13a-2).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

use BuddyBot\Advisor\Providers\Errors;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Each file: front matter (`id`, `semver`, `stage`, `schema_id`) between `---` lines, then the
 * sections `## system` and `## user`. Placeholders are `{{name}}`. The shared preamble is prepended
 * to every stage system prompt. Rendering is a pure function of (prompt, inputs); data blocks are
 * Request::$user_blocks and are rendered only by Providers\Prompt_Renderer.
 */
final class Prompt_Store {

	public const PREAMBLE = 'preamble';
	public const REPAIR   = 'repair';

	/**
	 * Parsed prompts by id (per request).
	 *
	 * @var array<string,array>
	 */
	private array $cache = array();

	/**
	 * Folder.
	 *
	 * @var string
	 */
	private string $dir;

	/**
	 * Constructor.
	 *
	 * @param string|null $dir Folder (null = filter dpwap_ai_prompt_store_dir, default module folder).
	 */
	public function __construct( ?string $dir = null ) {
		$default   = __DIR__ . '/PromptStore';
		$this->dir = null === $dir ? (string) apply_filters( 'dpwap_ai_prompt_store_dir', $default ) : $dir;
	}

	/**
	 * Parsed prompt.
	 *
	 * @param string $id Prompt id.
	 * @return array|\WP_Error {id, semver, stage, schema_id, system, user}
	 */
	public function get( string $id ) {
		if ( isset( $this->cache[ $id ] ) ) {
			return $this->cache[ $id ];
		}
		$file = $this->dir . '/' . $id . '.md';
		if ( 1 !== preg_match( '/^[a-z0-9_.]{1,40}$/', $id ) || ! is_readable( $file ) ) {
			return Errors::make( Errors::INTERNAL, '', array( 'raw_code' => 'prompt_missing' ) );
		}
		$parsed = self::parse( (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- module-local prompt file, never a URL
		if ( null === $parsed || $parsed['id'] !== $id ) {
			return Errors::make( Errors::INTERNAL, '', array( 'raw_code' => 'prompt_invalid' ) );
		}
		$this->cache[ $id ] = $parsed;
		return $parsed;
	}

	/**
	 * Parses a prompt file.
	 *
	 * @param string $src File text.
	 * @return array|null
	 */
	public static function parse( string $src ): ?array {
		$src = str_replace( "\r\n", "\n", $src );
		if ( 1 !== preg_match( '/^---\n(.*?)\n---\n(.*)$/s', $src, $m ) ) {
			return null;
		}
		$out = array(
			'id'        => '',
			'semver'    => '',
			'stage'     => '',
			'schema_id' => '',
			'system'    => '',
			'user'      => '',
		);
		foreach ( explode( "\n", $m[1] ) as $line ) {
			$kv = explode( ':', $line, 2 );
			if ( 2 === count( $kv ) && array_key_exists( trim( $kv[0] ), $out ) ) {
				$out[ trim( $kv[0] ) ] = trim( $kv[1] );
			}
		}
		$parts = preg_split( '/^## (system|user)\s*$/m', $m[2], -1, PREG_SPLIT_DELIM_CAPTURE );
		$count = is_array( $parts ) ? count( $parts ) : 0;
		for ( $i = 1; $i + 1 < $count; $i += 2 ) {
			$out[ $parts[ $i ] ] = trim( $parts[ $i + 1 ], "\n" );
		}
		if ( '' === $out['id'] || 1 !== preg_match( '/^\d+\.\d+\.\d+$/', $out['semver'] ) ) {
			return null;
		}
		return $out;
	}

	/**
	 * Preamble + "\n\n" + stage system text with placeholders replaced.
	 *
	 * @param string $id   Prompt id.
	 * @param array  $vars name => value.
	 * @return string|\WP_Error
	 */
	public function system( string $id, array $vars ) {
		$pre = $this->get( self::PREAMBLE );
		$p   = $this->get( $id );
		if ( $pre instanceof \WP_Error ) {
			return $pre;
		}
		if ( $p instanceof \WP_Error ) {
			return $p;
		}
		$text = self::fill( $p['system'], $vars );
		if ( $text instanceof \WP_Error ) {
			return $text;
		}
		return $pre['system'] . "\n\n" . $text;
	}

	/**
	 * User section without the data-block lines (the blocks are Request::$user_blocks).
	 *
	 * @param string $id Prompt id.
	 * @return string
	 */
	public function user_instruction( string $id ): string {
		$p = $this->get( $id );
		if ( $p instanceof \WP_Error ) {
			return '';
		}
		$lines = array();
		foreach ( explode( "\n", $p['user'] ) as $line ) {
			if ( 0 !== strpos( ltrim( $line ), '{{data_block' ) && '' !== trim( $line ) ) {
				$lines[] = $line;
			}
		}
		return implode( "\n", $lines );
	}

	/**
	 * Replaces {{name}} placeholders; an unknown placeholder is an error.
	 *
	 * @param string $text Text.
	 * @param array  $vars Values.
	 * @return string|\WP_Error
	 */
	public static function fill( string $text, array $vars ) {
		$missing = '';
		$out     = preg_replace_callback(
			'/\{\{([a-z_]+)\}\}/',
			static function ( $m ) use ( $vars, &$missing ) {
				if ( ! array_key_exists( $m[1], $vars ) ) {
					$missing = $m[1];
					return $m[0];
				}
				return (string) $vars[ $m[1] ];
			},
			$text
		);
		if ( '' !== $missing || ! is_string( $out ) ) {
			return Errors::make(
				Errors::INTERNAL,
				'',
				array(
					'raw_code' => 'prompt_placeholder',
					'name'     => $missing,
				)
			);
		}
		return $out;
	}
}
