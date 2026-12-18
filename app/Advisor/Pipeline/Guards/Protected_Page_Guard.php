<?php
/**
 * Protected-page guard (SRS 06b PIP-222; A-13b-7).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline\Guards;

use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Recently human-edited pages and the top 5 % pages by W90 clicks get title/meta work only,
 * unless the admin set post meta `_bbai_allow_body` = '1'.
 */
final class Protected_Page_Guard {

	public const MIN_DAYS     = 14;
	public const TOP_SHARE    = 0.05;
	public const MIN_CLICKED  = 20;
	public const BODY_ACTIONS = array( 'edit', 'merge' );

	/**
	 * W90 clicks reader: () => [post_id => clicks].
	 *
	 * @var callable|null
	 */
	private $clicks;

	/**
	 * Top-page ids (memo).
	 *
	 * @var array|null
	 */
	private ?array $top = null;

	/**
	 * Constructor.
	 *
	 * @param callable|null $clicks Clicks reader.
	 */
	public function __construct( ?callable $clicks = null ) {
		$this->clicks = $clicks;
	}

	/**
	 * Days a human edit protects a page (setting, then filter).
	 *
	 * @return int
	 */
	public static function min_days(): int {
		return max( 0, (int) apply_filters( 'bbai_min_days_since_edit', (int) Settings::get( Options::SET_MIN_DAYS_SINCE_EDIT, self::MIN_DAYS ) ) );
	}

	/**
	 * Whether the post was edited by a human in the protection window.
	 *
	 * @param int $post_id Post.
	 * @return bool
	 */
	public static function recently_human_edited( int $post_id ): bool {
		$p = get_post( $post_id );
		if ( ! $p instanceof \WP_Post ) {
			return false;
		}
		$mod = (int) strtotime( (string) $p->post_modified_gmt . ' UTC' );
		if ( $mod <= 0 || Clock::now() - $mod > self::min_days() * DAY_IN_SECONDS ) {
			return false;
		}
		$assisted = get_post_meta( $post_id, Options::POST_META_ASSISTED, true );
		$assisted = is_string( $assisted ) ? json_decode( $assisted, true ) : $assisted;
		$last     = is_array( $assisted ) ? ( isset( $assisted['date'] ) ? $assisted : end( $assisted ) ) : null;
		$at       = is_array( $last ) ? (int) strtotime( (string) ( $last['date'] ?? '' ) . ' UTC' ) : 0;
		// An automator apply at or after the last modification means the change was not human.
		return ! ( $at > 0 && $at >= $mod );
	}

	/**
	 * Protection reason: '' | recent_edit | top_pages.
	 *
	 * @param int $post_id Post.
	 * @return string
	 */
	public function is_protected( int $post_id ): string {
		if ( $post_id <= 0 ) {
			return '';
		}
		if ( self::recently_human_edited( $post_id ) ) {
			return 'recent_edit';
		}
		return isset( $this->top_pages()[ $post_id ] ) ? 'top_pages' : '';
	}

	/**
	 * Whether the admin allowed body changes.
	 *
	 * @param int $post_id Post.
	 * @return bool
	 */
	public static function allow_body( int $post_id ): bool {
		return '1' === (string) get_post_meta( $post_id, Options::POST_META_ALLOW_BODY, true );
	}

	/**
	 * Top 5 % pages by W90 clicks (only with at least 20 clicked posts).
	 *
	 * @return array post_id => true
	 */
	public function top_pages(): array {
		if ( null !== $this->top ) {
			return $this->top;
		}
		$clicks    = array_filter(
			null === $this->clicks ? array() : (array) call_user_func( $this->clicks ),
			static function ( $c ) {
				return $c > 0;
			}
		);
		$this->top = array();
		if ( count( $clicks ) < self::MIN_CLICKED ) {
			return $this->top;
		}
		uksort(
			$clicks,
			static function ( $a, $b ) use ( $clicks ) {
				$c = $clicks[ $b ] <=> $clicks[ $a ];
				return 0 !== $c ? $c : $a <=> $b;
			}
		);
		foreach ( array_slice( array_keys( $clicks ), 0, (int) ceil( count( $clicks ) * self::TOP_SHARE ) ) as $id ) {
			$this->top[ (int) $id ] = true;
		}
		return $this->top;
	}

	/**
	 * Downgrades body actions on protected targets to meta_only.
	 *
	 * @param array $items Items.
	 * @param array $ctx   Unused.
	 * @return array{items: array, flags: array}
	 */
	public function apply( array $items, array $ctx ): array {
		unset( $ctx );
		$flags = array( 'protected' => 0 );
		foreach ( $items as $k => $it ) {
			$pid                       = (int) ( $it['target_post_id'] ?? 0 );
			$reason                    = $this->is_protected( $pid );
			$allow                     = $pid > 0 && self::allow_body( $pid );
			$items[ $k ]['protected']  = '' === $reason ? 'none' : $reason;
			$items[ $k ]['allow_body'] = $allow;
			if ( '' !== $reason && ! $allow && in_array( (string) ( $it['action'] ?? '' ), self::BODY_ACTIONS, true ) ) {
				$items[ $k ]['action']        = 'meta_only';
				$items[ $k ]['guard_flags'][] = 'protected_' . $reason;
				++$flags['protected'];
			}
		}
		return array(
			'items' => $items,
			'flags' => $flags,
		);
	}
}
