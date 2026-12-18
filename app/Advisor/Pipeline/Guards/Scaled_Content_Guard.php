<?php
/**
 * Scaled-content guard (SRS 06b PIP-218 (a), (b), (d) data; A-13b-12).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline\Guards;

use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\RunRepository;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Weekly new-post ceiling across runs, unique-angle rule and the AI-assisted share.
 */
final class Scaled_Content_Guard {

	public const CEILING = 8;
	public const DAYS    = 7;

	/**
	 * Suggestions.
	 *
	 * @var SuggestionRepository|null
	 */
	private ?SuggestionRepository $suggestions;

	/**
	 * Runs.
	 *
	 * @var RunRepository|null
	 */
	private ?RunRepository $runs;

	/**
	 * Constructor.
	 *
	 * @param SuggestionRepository|null $suggestions Repository.
	 * @param RunRepository|null        $runs        Repository.
	 */
	public function __construct( ?SuggestionRepository $suggestions = null, ?RunRepository $runs = null ) {
		$this->suggestions = $suggestions;
		$this->runs        = $runs;
	}

	/**
	 * Ceiling (filter may only lower it).
	 *
	 * @return int
	 */
	public static function ceiling(): int {
		return max( 0, min( self::CEILING, (int) apply_filters( 'bbai_new_post_weekly_ceiling', self::CEILING ) ) );
	}

	/**
	 * New posts still allowed in the rolling 7 days.
	 *
	 * @param string $now_gmt    Now.
	 * @param int    $exclude_run This run (its own items do not count).
	 * @return int
	 */
	public function weekly_room( string $now_gmt, int $exclude_run = 0 ): int {
		$since = gmdate( 'Y-m-d H:i:s', (int) strtotime( $now_gmt . ' UTC' ) - self::DAYS * DAY_IN_SECONDS );
		$used  = null === $this->suggestions ? 0 : $this->suggestions->count_type_since( 'new_post', $since );
		foreach ( null === $this->runs ? array() : $this->runs->stats_since( $since ) as $row ) {
			if ( (int) $row['id'] === $exclude_run || ! is_array( $row['stats_json']['plan']['items'] ?? null ) ) {
				continue;
			}
			foreach ( $row['stats_json']['plan']['items'] as $it ) {
				if ( 'new_post' === ( $it['action'] ?? '' ) && empty( $it['suggestion_id'] ) ) {
					++$used;
				}
			}
		}
		return max( 0, self::ceiling() - $used );
	}

	/**
	 * Applies (b) then (a). Items are processed in priority order.
	 *
	 * @param array $items Plan items.
	 * @param array $ctx   {room: int} or {now_gmt, run_id}.
	 * @return array{items: array, flags: array}
	 */
	public function apply( array $items, array $ctx ): array {
		$room  = isset( $ctx['room'] ) ? (int) $ctx['room'] : $this->weekly_room( (string) ( $ctx['now_gmt'] ?? gmdate( 'Y-m-d H:i:s' ) ), (int) ( $ctx['run_id'] ?? 0 ) );
		$flags = array(
			'manual_task'   => 0,
			'weekly_capped' => 0,
			'room'          => $room,
		);
		$order = array_keys( $items );
		usort(
			$order,
			static function ( $a, $b ) use ( $items ) {
				return (int) ( $items[ $a ]['priority'] ?? 999 ) <=> (int) ( $items[ $b ]['priority'] ?? 999 );
			}
		);
		foreach ( $order as $k ) {
			if ( 'new_post' !== ( $items[ $k ]['action'] ?? '' ) ) {
				continue;
			}
			if ( '' === trim( (string) ( $items[ $k ]['unique_angle'] ?? '' ) ) ) {
				$items[ $k ]['action']        = 'manual_task';
				$items[ $k ]['skip_reason']   = 'write this yourself';
				$items[ $k ]['guard_flags'][] = 'no_unique_angle';
				++$flags['manual_task'];
				continue;
			}
			if ( $room <= 0 ) {
				$items[ $k ]['action']        = 'ignore';
				$items[ $k ]['skip_reason']   = 'weekly new post limit';
				$items[ $k ]['guard_flags'][] = 'weekly_ceiling';
				++$flags['weekly_capped'];
				continue;
			}
			--$room;
		}
		return array(
			'items' => $items,
			'flags' => $flags,
		);
	}

	/**
	 * Share of published posts in the window that carry the AI-assisted marker (read only).
	 *
	 * @param int $days Window.
	 * @return array{published: int, ai_assisted: int, share: float, note: bool}
	 */
	public function ai_share( int $days = 90 ): array {
		$published = 0;
		$assisted  = 0;
		for ( $page = 1; $page <= 50; $page++ ) {
			$ids = get_posts(
				array(
					'post_type'      => 'any',
					'post_status'    => 'publish',
					'fields'         => 'ids',
					'posts_per_page' => 100,
					'paged'          => $page,
					'orderby'        => 'ID',
					'order'          => 'ASC',
					'no_found_rows'  => true,
					'date_query'     => array( array( 'after' => max( 1, $days ) . ' days ago' ) ),
				)
			);
			if ( array() === $ids ) {
				break;
			}
			update_meta_cache( 'post', $ids );
			foreach ( $ids as $id ) {
				++$published;
				if ( '' !== get_post_meta( (int) $id, Options::POST_META_ASSISTED, true ) ) {
					++$assisted;
				}
			}
		}
		$share = $published > 0 ? round( $assisted / $published, 4 ) : 0.0;
		return array(
			'published'   => $published,
			'ai_assisted' => $assisted,
			'share'       => $share,
			'note'        => $share > 0.3,
		);
	}
}
