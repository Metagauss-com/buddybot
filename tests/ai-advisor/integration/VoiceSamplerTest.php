<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/PipelineTestCase.php';

use BuddyBot\Advisor\Pipeline\Voice_Sampler;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\DigestRepository;
use BuddyBot\Advisor\Storage\Repository\SnapshotRepository;
use BuddyBot\Advisor\Tests\Doubles\PipelineKit;

/**
 * Voice sample: deterministic, category cap, guests, paragraphs, cap, clicks.
 *
 * @covers-req PIP-050
 * @covers-req PIP-051
 */
class VoiceSamplerTest extends PipelineTestCase {

	private function cat( $name ) {
		unset( $name );
		return self::factory()->category->create();
	}

	private function sampler() {
		return new Voice_Sampler( new DigestRepository(), new SnapshotRepository() );
	}

	public function test_deterministic_pick_with_caps_and_exclusions() {
		$this->stack();
		$a   = $this->cat( 'Cat A' );
		$ids = array();
		for ( $i = 0; $i < 16; $i++ ) {
			$ids[] = PipelineKit::voice_post( 10 + $i % 4, array( 'post_category' => array( $i < 6 ? $a : $this->cat( 'C' . $i ) ) ) );
		}
		$guest = PipelineKit::voice_post( 11 );
		update_post_meta( $guest, Options::POST_META_GUEST, '1' );
		$young = PipelineKit::voice_post( 11, array( 'post_date' => '2027-01-10 10:00:00', 'post_date_gmt' => '2027-01-10 10:00:00' ) );
		$one   = $this->sampler()->pick( 'default' );
		$two   = $this->sampler()->pick( 'default' );
		$this->assertSame( $one, $two, 'deterministic' );
		$this->assertCount( 12, $one['post_ids'] );
		$this->assertCount( 12, $one['excerpts'] );
		$this->assertNotContains( $guest, $one['post_ids'] );
		$this->assertNotContains( $young, $one['post_ids'] );
		$this->assertLessThanOrEqual( 3, count( array_intersect( $one['post_ids'], array_slice( $ids, 0, 6 ) ) ), 'max 3 per category' );
		foreach ( $one['excerpts'] as $e ) {
			$this->assertStringNotContainsString( 'FIRSTPARA', $e['text'] );
			$this->assertStringNotContainsString( 'LASTPARA', $e['text'] );
			$this->assertStringNotContainsString( 'LINKLIST', $e['text'] );
			$this->assertGreaterThanOrEqual( 150, $e['words'] );
			$this->assertLessThanOrEqual( 200, $e['words'] );
		}
		$this->assertCount( 3, $one['anchors'] );
		foreach ( $one['anchors'] as $anchor ) {
			$this->assertLessThanOrEqual( 280, mb_strlen( $anchor ) );
			$this->assertStringEndsWith( '.', $anchor );
		}
		$this->assertArrayHasKey( 'avg_sentence_words', $one['stats'] );
		add_filter(
			'dpwap_ai_voice_sample_size',
			function () {
				return 2;
			}
		);
		$this->assertCount( 6, $this->sampler()->pick( 'default' )['post_ids'], 'clamped to 6' );
		remove_all_filters( 'dpwap_ai_voice_sample_size' );
	}

	public function test_authors_with_few_posts_skipped_and_clicks_preferred() {
		$this->stack();
		$u1  = self::factory()->user->create();
		$u2  = self::factory()->user->create();
		$ids = array();
		for ( $i = 0; $i < 4; $i++ ) {
			$ids[] = PipelineKit::voice_post( 12, array( 'post_author' => $u1, 'post_category' => array( $this->cat( 'X' . $i ) ) ) );
		}
		$lone = PipelineKit::voice_post( 12, array( 'post_author' => $u2 ) );
		$pick = $this->sampler()->pick( 'default' );
		$this->assertNotContains( $lone, $pick['post_ids'] );
		$this->assertSame( $ids, $pick['post_ids'], 'equal distance: ids ascending' );
		( new SnapshotRepository() )->upsert_many(
			array(
				array(
					'source'       => 'gsc',
					'period_start' => '2027-01-04',
					'period_end'   => '2027-01-10',
					'post_id'      => $ids[3],
					'page_id'      => 9,
					'row_kind'     => 'page',
					'clicks'       => 50,
				),
			)
		);
		$this->assertSame( $ids[3], $this->sampler()->pick( 'default' )['post_ids'][0], 'more clicks first' );
	}

	public function test_excerpt_never_first_or_last_paragraph() {
		$this->assertSame( '', Voice_Sampler::excerpt( array( 'a', 'b' ) ) );
		$this->assertSame( 'b', Voice_Sampler::excerpt( array( 'a', 'b', 'c' ) ) );
	}
}
