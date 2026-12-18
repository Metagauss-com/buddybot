<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Pipeline\Discard_Matcher;
use BuddyBot\Advisor\Pipeline\Fingerprinter;
use BuddyBot\Advisor\Signals\Signal;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Repository\DiscardRepository;
use BuddyBot\Advisor\Support\Clock;

/**
 * @covers-req DAT-066
 * @covers-req DAT-067
 * @covers-req DAT-069
 * @covers-req TST-031
 */
class DiscardMatcherTest extends RealTablesTestCase {

	private $repo;

	public function set_up() {
		parent::set_up();
		$this->assertTrue( Migrator::ensure() );
		$this->repo = new DiscardRepository();
		Clock::freeze( strtotime( '2026-06-01 00:00:00 UTC' ) );
	}

	public function tear_down() {
		Clock::freeze( null );
		parent::tear_down();
	}

	private function discard( array $item, $scope, $lang = 'en', array $over = array() ) {
		$fp = Fingerprinter::for_item( $item, $lang );
		return $this->repo->insert(
			$over + array(
				'scope'       => $scope,
				'post_id'     => (int) ( $item['target_post_id'] ?? 0 ),
				'type'        => $fp['type'],
				'fp_exact'    => $fp['fp_exact'],
				'fp_topic'    => $fp['fp_topic'],
				'simhash'     => $fp['simhash'],
				'tokens'      => $fp['tokens'],
				'title'       => (string) ( $item['working_title'] ?? '' ),
				'reason_code' => 'not_relevant',
				'reason_note' => 'private note',
			)
		);
	}

	private function blocks( array $item, $lang = 'en' ) {
		$fp = Fingerprinter::for_item( $item, $lang );
		return ( new Discard_Matcher( $this->repo ) )->blocks( $fp, (int) ( $item['target_post_id'] ?? 0 ), $fp['type'], $lang );
	}

	public function test_exact_topic_similarity_and_language() {
		$idea = array( 'action' => 'new_post', 'target_post_id' => 0, 'primary_query' => 'blue widget sizes', 'working_title' => 'Blue widget size guide' );
		$id   = $this->discard( $idea, 'idea' );
		$this->assertSame( $id, (int) $this->blocks( $idea )['id'], 'exact' );
		$this->assertSame( $id, (int) $this->blocks( array( 'action' => 'new_post', 'primary_query' => 'sizes blue widget', 'working_title' => 'Other' ) )['id'], 'topic' );
		$this->assertNull( $this->blocks( $idea, 'de' ), 'other language never matches' );
		$this->assertNull( $this->blocks( array( 'action' => 'new_post', 'primary_query' => 'espresso ratio', 'working_title' => 'Espresso' ) ) );

		$edit = array( 'action' => 'edit', 'target_post_id' => 5, 'primary_query' => 'garden hose length chart', 'working_title' => 'Garden hose length chart', 'change_kind' => 'add_section' );
		$this->discard( $edit, 'variant' );
		$similar = array( 'action' => 'edit', 'target_post_id' => 5, 'primary_query' => 'garden hose length', 'working_title' => 'Garden hose length chart guide', 'change_kind' => 'add_faq' );
		$this->assertNotNull( $this->blocks( $similar ), 'jaccard same type and target' );
		$this->assertNull( $this->blocks( array( 'target_post_id' => 6 ) + $similar ), 'other target' );
	}

	public function test_simhash_for_permanent_and_expired_restored_never_match() {
		$perm = array( 'action' => 'new_post', 'primary_query' => 'solar panel cleaning', 'working_title' => 'How to clean solar panels safely', 'summary' => 'Cleaning steps for rooftop panels' );
		$id   = $this->discard( $perm, 'permanent' );
		$near = array( 'action' => 'new_post', 'primary_query' => 'washing pv modules', 'working_title' => 'How to clean solar panels safely', 'summary' => 'Cleaning steps for rooftop panels' );
		$this->assertSame( $id, (int) $this->blocks( $near )['id'] );
		$this->repo->restore( $id );
		$this->assertNull( $this->blocks( $near ) );

		$v = array( 'action' => 'meta_only', 'target_post_id' => 9, 'primary_query' => 'kettle descaling' );
		$this->discard( $v, 'variant' );
		Clock::freeze( strtotime( '2026-10-01 00:00:00 UTC' ) );
		$this->assertNull( $this->blocks( $v ), 'expired variant' );
	}

	public function test_signal_callable_place_one() {
		$this->discard( array( 'action' => 'meta_only', 'target_post_id' => 3, 'primary_query' => 'blue widget' ), 'idea' );
		$cb = ( new Discard_Matcher( $this->repo ) )->for_signal( 'en' );
		$this->assertTrue( $cb( new Signal( 'ctr_gap', 3, 'blue widget', array(), array() ) ) );
		$this->assertFalse( $cb( new Signal( 'ctr_gap', 4, 'red widget', array(), array() ) ) );
	}

	public function test_prompt_rows_and_low_quality() {
		for ( $i = 0; $i < 25; $i++ ) {
			$this->discard( array( 'action' => 'edit', 'target_post_id' => 1, 'primary_query' => 'q' . $i, 'working_title' => 'T' . $i ), 'idea', 'en', array( 'reason_code' => $i < 4 ? 'other' : 'low_quality' ) );
		}
		$rows = $this->repo->recent_for_prompt( array( 1 ), array() );
		$this->assertCount( 20, $rows );
		$this->assertSame( array( 'title', 'reason_code' ), array_keys( $rows[0] ) );
		$this->assertSame( 10, $this->repo->low_quality_share( 10 ) );
	}
}
