<?php
/**
 * Injection-safe prompt renderer (SRS 05 AIP-030, AIP-033, AIP-161; 06 PIP-010, PIP-011).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wraps every variable text in a delimited data block:
 *   <<<DATA id="7F3A91C2" label="POST_BODY" untrusted="true">>>
 *   ...
 *   <<<END id="7F3A91C2">>>
 * Ids are 8 upper-case hex chars, fresh per block and per render() call. Inside text every `<<<`
 * becomes `< < <`, so content can never open or close a block. Prompt text is not translated.
 */
final class Prompt_Renderer {

	public const LABEL_PATTERN = '/^[A-Z_]{1,32}$/';
	public const DEFAULT_LABEL = 'DATA';

	/**
	 * Random id source: fn(): string (8 hex chars).
	 *
	 * @var callable
	 */
	private $random_hex;

	/**
	 * Eligibility: fn( int $post_id ): bool (AIP-161 last gate).
	 *
	 * @var callable
	 */
	private $eligible;

	/**
	 * Constructor.
	 *
	 * @param callable|null $random_hex fn(): string; default random_bytes(4).
	 * @param callable|null $eligible   fn( int $post_id ): bool; default filter 'dpwap_ai_post_eligible' (true) until WP-13.
	 */
	public function __construct( ?callable $random_hex = null, ?callable $eligible = null ) {
		$this->random_hex = null === $random_hex ? array( self::class, 'random_id' ) : $random_hex;
		$this->eligible   = null === $eligible ? array( self::class, 'filter_eligible' ) : $eligible;
	}

	/**
	 * Renders the request's text parts.
	 *
	 * @param Request $r Request.
	 * @return array{system:string,prefix:string,user:string}|\WP_Error 'dpwap_ai_excluded' | 'dpwap_ai_encode_failed'.
	 */
	public function render( Request $r ) {
		$prefix = $this->blocks( $r->prefix_blocks );
		if ( $prefix instanceof \WP_Error ) {
			return $prefix;
		}
		$user = $this->blocks( $r->user_blocks );
		if ( $user instanceof \WP_Error ) {
			return $user;
		}
		return array(
			'system' => wp_check_invalid_utf8( $r->system, true ),
			'prefix' => implode( "\n\n", $prefix ),
			'user'   => implode( "\n\n", $user ),
		);
	}

	/**
	 * One block.
	 *
	 * @param string $label     Label (A-Z and _, max 32).
	 * @param string $text      Text.
	 * @param bool   $untrusted Untrusted flag.
	 * @param string $id        8-hex id.
	 * @return string
	 */
	public static function block( string $label, string $text, bool $untrusted, string $id ): string {
		$text = str_replace( '<<<', '< < <', wp_check_invalid_utf8( $text, true ) );
		return '<<<DATA id="' . $id . '" label="' . $label . '" untrusted="' . ( $untrusted ? 'true' : 'false' ) . '">>>' . "\n" . $text . "\n" . '<<<END id="' . $id . '">>>';
	}

	/**
	 * Renders a block list; the eligibility gate runs over all blocks before any output (no partial render).
	 *
	 * @param array $blocks Blocks: string or array{text,label?,untrusted?,post_id?}.
	 * @return string[]|\WP_Error
	 */
	private function blocks( array $blocks ) {
		$norm = array();
		foreach ( $blocks as $b ) {
			if ( is_string( $b ) ) {
				$b = array( 'text' => $b );
			}
			if ( ! is_array( $b ) || ! isset( $b['text'] ) || ! is_scalar( $b['text'] ) ) {
				return Errors::make( Errors::ENCODE_FAILED, '', array( 'raw_code' => 'bad_block' ) );
			}
			$label = isset( $b['label'] ) ? (string) $b['label'] : self::DEFAULT_LABEL;
			if ( 1 !== preg_match( self::LABEL_PATTERN, $label ) ) {
				return Errors::make( Errors::ENCODE_FAILED, '', array( 'raw_code' => 'bad_label' ) );
			}
			if ( isset( $b['post_id'] ) && ! (bool) call_user_func( $this->eligible, (int) $b['post_id'] ) ) {
				return Errors::make(
					Errors::EXCLUDED,
					'',
					array(
						'raw_code' => 'post_not_eligible',
						'post_id'  => (int) $b['post_id'],
					)
				);
			}
			$norm[] = array( $label, (string) $b['text'], array_key_exists( 'untrusted', $b ) ? (bool) $b['untrusted'] : true );
		}
		$out = array();
		foreach ( $norm as $n ) {
			$id = strtoupper( (string) call_user_func( $this->random_hex ) );
			if ( 1 !== preg_match( '/^[0-9A-F]{8}$/', $id ) ) {
				return Errors::make( Errors::ENCODE_FAILED, '', array( 'raw_code' => 'bad_block_id' ) );
			}
			$out[] = self::block( $n[0], $n[1], $n[2], $id );
		}
		return $out;
	}

	/**
	 * Default id: 4 random bytes as upper-case hex.
	 *
	 * @return string
	 */
	public static function random_id(): string {
		return strtoupper( bin2hex( random_bytes( 4 ) ) );
	}

	/**
	 * Default eligibility: filter `dpwap_ai_post_eligible` (true), replaced by Eligibility::allowed in WP-13.
	 *
	 * @param int $post_id Post id.
	 * @return bool
	 */
	public static function filter_eligible( int $post_id ): bool {
		return (bool) apply_filters( 'dpwap_ai_post_eligible', true, $post_id );
	}
}
