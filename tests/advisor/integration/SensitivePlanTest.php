<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/PlanTestCase.php';

use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\DigestRepository;

/**
 * Sensitive new-post ideas are dropped at plan time unless the setting is on; the topic is
 * inherited from the idea's neighbours (WP-16d, SUG-178, PIP-202, TST-161).
 *
 * @covers-req SUG-178
 * @covers-req PIP-202
 * @covers-req TST-161
 */
class SensitivePlanTest extends PlanTestCase {

	public function tear_down() {
		delete_option( Options::SETTINGS );
		parent::tear_down();
	}

	private function plan( $st, $run, array $c ) {
		$over = array();
		foreach ( $c as $cand ) {
			if ( 'new_post' === $cand['kind'] ) {
				$over[ $cand['candidate_id'] ] = array( 'overlap_post_ids' => array( $this->ids[0] ) );
			}
		}
		$data = $this->plan_json( $c, $over )['json'];
		return $st->plan->postprocess( (int) $run['id'], array(), array( 1 => array( 'data' => $data, 'skip' => array() ) ) );
	}

	private static function blocked( array $plan ) {
		return array_values(
			array_filter(
				$plan['items'],
				static function ( $i ) {
					return 'sensitive_new_post_blocked' === ( $i['skip_reason'] ?? '' );
				}
			)
		);
	}

	public function test_health_neighbour_blocks_new_post_unless_setting_on() {
		$this->seed_posts( 1 );
		$d   = new DigestRepository();
		$row = $d->find( $this->ids[0] );
		$js  = $row['digest_json'];
		$js['llm']['sensitive_topic'] = 'health';
		$d->save( $this->ids[0], array( 'digest_json' => $js ) );

		$this->new_queries = array( 'solar battery' );
		$st                = $this->part2( array() );
		$run               = $this->new_run( $st );
		$c                 = $this->predict( $st, $run )['candidates'];
		$this->assertNotEmpty( array_filter( array_column( $c, 'kind' ), static fn( $k ) => 'new_post' === $k ) );

		$plan    = $this->plan( $st, $run, $c );
		$blocked = self::blocked( $plan );
		$this->assertNotEmpty( $blocked );
		$this->assertSame( 'ignore', $blocked[0]['action'] );
		$this->assertSame( 'health', $blocked[0]['sensitive_topic'] );
		$codes = array_map( static fn( $l ) => $l[2]['code'] ?? '', $st->logger->lines );
		$this->assertContains( 'AI-SUG-016', $codes );

		update_option( Options::SETTINGS, array( Options::SET_ALLOW_SENSITIVE_NEW_POSTS => true ) );
		$plan = $this->plan( $st, $run, $c );
		$this->assertSame( array(), self::blocked( $plan ) );
		$news = array_values( array_filter( $plan['items'], static fn( $i ) => isset( $i['sensitive_topic'] ) ) );
		$this->assertSame( 'health', $news[0]['sensitive_topic'] );
	}
}
