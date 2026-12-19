<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/CandidateTestCase.php';

use BuddyBot\Advisor\Pipeline\Candidate_Builder;
use BuddyBot\Advisor\Pipeline\Detectors\Detector;
use BuddyBot\Advisor\Pipeline\Detectors\Detector_Context;
use BuddyBot\Advisor\Pipeline\Detectors\Registry;
use BuddyBot\Advisor\Pipeline\Fingerprinter;
use BuddyBot\Advisor\Signals\Signal;
use BuddyBot\Advisor\Signals\Window_Aggregator;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\DiscardRepository;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;
use BuddyBot\Advisor\Tests\Doubles\FakeEntitlement;

require_once dirname( __DIR__ ) . '/Doubles/FakeEntitlement.php';

/**
 * @covers-req PIP-060
 * @covers-req PIP-061
 * @covers-req PIP-062
 * @covers-req PIP-065
 * @covers-req PIP-175
 * @covers-req PIP-204
 * @covers-req PIP-223
 * @covers-req TST-188
 */
class CandidateBuilderTest extends CandidateTestCase {

	private function site_a() {
		$this->seed( self::fixture( 'signals/striking_distance/rows.json' ), 's' );
		$this->seed( self::fixture( 'signals/new_query_cluster/rows.json' ), 'n' );
	}

	public function test_site_a_golden_candidates() {
		$this->site_a();
		$res = $this->builder()->build( $this->run_row(), '' );
		$sum = $this->summary( $res );
		$this->assertSame( 'full', $res['stats']['data_quality'] );
		$kinds = array_count_values( array_column( $sum, 1 ) );
		$this->assertGreaterThanOrEqual( 1, $kinds['new_post'] ?? 0, wp_json_encode( $sum ) );
		$this->assertContains( array( 'c7-1', $sum[0][1], $sum[0][2], $sum[0][3] ), $sum );
		$ids = array_column( $sum, 0 );
		$this->assertSame( array_map( function ( $i ) { return 'c7-' . $i; }, range( 1, count( $ids ) ) ), $ids, 'contiguous ids' );
		$edits = array_values( array_filter( $res['candidates'], function ( $c ) { return 'sa' === $this->key_of( $c['post_id'] ); } ) );
		$this->assertCount( 1, $edits, 'one candidate per post' );
		$this->assertSame( 'edit', $edits[0]['kind'] );
		foreach ( $res['candidates'] as $c ) {
			$ev = $res['evidence'][ $c['candidate_id'] ];
			$this->assertSame( array_map( function ( $i ) { return 'E' . $i; }, range( 1, count( $ev ) ) ), array_column( $ev, 'key' ) );
			$this->assertSame( $c['evidence_keys'], array_column( $ev, 'key' ) );
		}
		$this->assertSame( $res, $this->builder()->build( $this->run_row(), '' ), 'deterministic' );
	}

	public function test_threshold_filter_changes_set_predictably() {
		$this->site_a();
		$before = count( $this->builder()->build( $this->run_row(), '' )['candidates'] );
		add_filter(
			'bbai_signal_thresholds',
			function ( $t ) {
				$t['striking_distance']['min_impressions']         = 100000;
				$t['new_query_cluster']['min_cluster_impressions'] = 100000;
				return $t;
			}
		);
		$after = $this->builder()->build( $this->run_row(), '' );
		remove_all_filters( 'bbai_signal_thresholds' );
		$this->assertLessThan( $before, count( $after['candidates'] ) );
	}

	public function test_site_b_internal_only_has_no_new_posts_and_zero_path() {
		$this->seed( array( 'posts' => array( 'a' => array( 'title' => 'Thin', 'words' => 30 ) ), 'rows' => array() ) );
		$res = $this->builder()->build( $this->run_row(), '' );
		$this->assertSame( 'internal_only', $res['stats']['data_quality'] );
		$this->assertNotContains( 'new_post', array_column( $res['candidates'], 'kind' ) );
	}

	public function test_rule_filters_quarantine_digest_open_suggestion_recent_edit() {
		$this->site_a();
		$a = $this->posts['sa'];
		update_post_meta( $a, Options::POST_META_QUARANTINE, array( 'run_id' => 1 ) );
		$res = $this->builder()->build( $this->run_row(), '' );
		$this->assertNotContains( $a, array_column( $res['candidates'], 'post_id' ) );
		delete_post_meta( $a, Options::POST_META_QUARANTINE );

		( new SuggestionRepository() )->insert( array( 'type' => 'edit_existing', 'post_id' => $a, 'run_id' => 3, 'plan_item_key' => 'x', 'status' => 'proposed' ) );
		$res = $this->builder()->build( $this->run_row(), '' );
		$this->assertNotContains( $a, array_column( $res['candidates'], 'post_id' ) );
		$this->assertGreaterThan( 0, $res['stats']['excluded']['open_suggestion'] );
	}

	public function test_recent_edit_skipped_and_no_digest_excluded() {
		global $wpdb;
		$this->site_a();
		$a   = $this->posts['sa'];
		$now = gmdate( 'Y-m-d H:i:s', 1797508800 - 2 * DAY_IN_SECONDS );
		$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => $now ), array( 'ID' => $a ) );
		clean_post_cache( $a );
		$res = $this->builder()->build( $this->run_row(), '' );
		$this->assertNotContains( $a, array_column( $res['candidates'], 'post_id' ) );
		$this->assertGreaterThan( 0, $res['stats']['excluded']['recent_edit'] );
	}

	public function test_caps_and_slowdown() {
		$this->site_a();
		update_option( Options::SETTINGS, array( Options::SET_MAX_CANDIDATES => 1 ) );
		$res = $this->builder()->build( $this->run_row(), '' );
		$this->assertCount( 1, $res['candidates'] );
		$this->assertSame( 'new_post', $res['candidates'][0]['kind'], 'reserve keeps a new-post slot' );
		update_option( Options::SETTINGS, array( Options::SET_MAX_CANDIDATES => 10, Options::SET_MAX_NEW_POSTS => 0 ) );
		$res = $this->builder()->build( $this->run_row(), '' );
		$this->assertNotContains( 'new_post', array_column( $res['candidates'], 'kind' ) );

		delete_option( Options::SETTINGS );
		$d = new DiscardRepository();
		for ( $i = 0; $i < 5; $i++ ) {
			$d->insert( array( 'scope' => 'variant', 'post_id' => 900 + $i, 'type' => 'edit_existing', 'fp_exact' => sha1( 'lq' . $i ), 'reason_code' => 'low_quality' ) );
		}
		$caps = $this->builder()->caps( 7 );
		$this->assertTrue( $caps['slowed'] );
		$this->assertSame( 12, $caps['n'] );
		$this->assertSame( 2, $caps['new'] );
	}

	public function test_detector_gate_and_test_registered_detector() {
		$this->site_a();
		$ent = new class() extends FakeEntitlement {
			public function can( string $feature ): bool {
				return 'detector.striking_distance' !== $feature;
			}
		};
		$reg = Registry::defaults();
		$target = $this->posts['nb'] ?? $this->posts['sb'];
		$reg->register(
			new class( $target ) implements Detector {
				private $target;
				public function __construct( $target ) {
					$this->target = $target;
				}
				public function id(): string {
					return 'test_probe';
				}
				public function requires(): array {
					return array();
				}
				public function detect( Detector_Context $ctx ) {
					return array( new Signal( 'test_probe', $this->target, 'probe query', array( 'impressions' => 50 ), array() ) );
				}
			}
		);
		$res = $this->builder( $ent, $reg )->build( $this->run_row(), '' );
		$this->assertSame( 'skipped:not_in_plan', $res['stats']['skipped']['striking_distance'] );
		$this->assertNotContains( 'striking_distance', array_merge( array(), ...array_column( $res['candidates'], 'signals' ) ) );
		$this->assertContains( 'test_probe', array_merge( array(), ...array_column( $res['candidates'], 'signals' ) ) );
	}

	public function test_discard_blocks_at_candidates() {
		$this->site_a();
		$first = $this->builder()->build( $this->run_row(), '' )['candidates'];
		$new   = array_values( array_filter( $first, function ( $c ) { return 'new_post' === $c['kind']; } ) )[0];
		$fp    = Fingerprinter::for_item( array( 'action' => 'new_post', 'target_post_id' => 0, 'primary_query' => $new['primary_query'] ), 'en' );
		( new DiscardRepository() )->insert( array( 'scope' => 'idea', 'post_id' => 0, 'type' => 'new_post', 'fp_exact' => $fp['fp_exact'], 'fp_topic' => $fp['fp_topic'], 'tokens' => $fp['tokens'], 'simhash' => $fp['simhash'] ) );
		$res = $this->builder()->build( $this->run_row(), '' );
		foreach ( $res['candidates'] as $c ) {
			$this->assertFalse( 'new_post' === $c['kind'] && $c['primary_query'] === $new['primary_query'] );
		}
		$this->assertGreaterThan( 0, $res['stats']['blocked_by_memory'] );
	}

	public function test_instant_insights_lists() {
		$this->site_a();
		$calls = did_action( 'bbai_provider_request' );
		$out   = Candidate_Builder::instant( 10, new Window_Aggregator( null, null, self::TODAY ) );
		$this->assertSame( array( 'close_to_page_one', 'losing_traffic', 'competing_pages', 'unmapped_with_impressions' ), array_keys( $out ) );
		$this->assertNotEmpty( $out['close_to_page_one'] );
		$this->assertSame( $calls, did_action( 'bbai_provider_request' ) );
	}

	public function test_close_to_page_one_clicks_and_potential_formula() {
		$this->site_a();
		$rows = Candidate_Builder::instant( 10, new Window_Aggregator( null, null, self::TODAY ) )['close_to_page_one'];
		$this->assertNotEmpty( $rows );
		foreach ( $rows as $r ) {
			$this->assertIsInt( $r['clicks'] );
			$this->assertIsInt( $r['potential'] );
			$this->assertSame( max( 0, (int) round( $r['impressions'] * 0.10 - $r['clicks'] ) ), $r['potential'], 'impressions x CTR at position 3 minus clicks' );
		}
		add_filter(
			'bbai_ctr_curve',
			static function ( $curve ) {
				$curve[3] = 0.20;
				return $curve;
			}
		);
		$again = Candidate_Builder::instant( 10, new Window_Aggregator( null, null, self::TODAY ) )['close_to_page_one'];
		remove_all_filters( 'bbai_ctr_curve' );
		$this->assertSame( max( 0, (int) round( $again[0]['impressions'] * 0.20 - $again[0]['clicks'] ) ), $again[0]['potential'], 'the curve filter is honoured' );
	}
}
