<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Pipeline\Detectors\Detector_Context;
use BuddyBot\Advisor\Pipeline\Detectors\Registry;
use BuddyBot\Advisor\Signals\Engine;
use BuddyBot\Advisor\Signals\Scorer;
use BuddyBot\Advisor\Signals\Signal;
use BuddyBot\Advisor\Signals\Window_Aggregator;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\PageMapRepository;
use BuddyBot\Advisor\Storage\Repository\SnapshotRepository;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\Hasher;
use BuddyBot\Advisor\Support\Settings;

/**
 * Golden fixtures per signal (boundary in/out), skipped reasons, enable list, discard-before-score,
 * scorer weights and determinism, language separation, window pro-rating and gsc-over-csv.
 *
 * @covers-req GOO-093
 * @covers-req GOO-094
 * @covers-req GOO-095
 * @covers-req GOO-080
 * @covers-req DAT-027
 * @covers-req PIP-223
 */
class SignalsGoldenTest extends RealTablesTestCase {

	const TODAY = '2026-12-17';

	/** @var SnapshotRepository */
	private $snaps;

	/** @var array key => post id */
	private $posts = array();

	public function set_up() {
		parent::set_up();
		$this->assertTrue( Migrator::ensure() );
		Clock::freeze( 1797508800 );
		PageMappingTest::purge_posts();
		$this->snaps = new SnapshotRepository();
		$this->posts = array();
		delete_option( Options::SETTINGS );
	}

	public function tear_down() {
		PageMappingTest::purge_posts();
		delete_option( Options::SETTINGS );
		remove_all_filters( 'dpwap_ai_signal_weights' );
		parent::tear_down();
	}

	public function golden_ids() {
		return array(
			array( 'striking_distance' ),
			array( 'ctr_gap' ),
			array( 'zero_click' ),
			array( 'new_query_cluster' ),
			array( 'orphan_thin' ),
			array( 'search_gap' ),
			array( 'download_demand' ),
		);
	}

	/**
	 * @dataProvider golden_ids
	 */
	public function test_golden_fixture( $id ) {
		$dir = dirname( __DIR__ ) . '/fixtures/signals/' . $id . '/';
		$in  = json_decode( file_get_contents( $dir . 'rows.json' ), true );
		$exp = json_decode( file_get_contents( $dir . 'expected.json' ), true );
		$this->seed( $in );
		$res = $this->engine()->run( $this->ctx() );
		$got = array();
		foreach ( $res['signals'] as $s ) {
			if ( $id === $s->type ) {
				$got[] = array( $this->key_of( $s->post_id ), $s->query );
				$this->assertNotEmpty( $s->evidence_refs );
			}
		}
		$want = array_map(
			static function ( $e ) {
				return array( $e['post'], $e['query'] );
			},
			$exp['signals']
		);
		sort( $got );
		sort( $want );
		$this->assertSame( $want, $got, $id );
		if ( isset( $exp['skipped'] ) ) {
			$this->assertSame( $exp['skipped'], $res['skipped'][ $id ] ?? null );
		}
	}

	public function test_missing_data_reasons() {
		$res = $this->engine()->run( $this->ctx() );
		$this->assertSame( 'skipped:no_data', $res['skipped']['striking_distance'] );
		$this->assertSame( 'skipped:no_search_log', $res['skipped']['search_gap'] );
		$this->assertSame( 'skipped:no_item_counts', $res['skipped']['download_demand'] );
		// CSV holds no pairs: pair detectors record no_pairs.
		$this->seed(
			array(
				'posts' => array( 'a' => array( 'title' => 'A' ) ),
				'rows'  => array( self::fx( 'a', '', '2026-12-07', 50, 1, 4, 'csv', 'page' ) ),
			)
		);
		$res = $this->engine()->run( $this->ctx() );
		$this->assertSame( 'skipped:no_pairs', $res['skipped']['striking_distance'] );
	}

	public function test_disabled_signal_not_run() {
		update_option( Options::SETTINGS, array( Settings::SIGNALS_ENABLED => array( 'zero_click' ) ) );
		$res = $this->engine()->run( $this->ctx() );
		$this->assertSame( 'skipped:disabled', $res['skipped']['ctr_gap'] );
		$this->assertNotSame( 'skipped:disabled', $res['skipped']['zero_click'] ?? '', 'enabled detector ran' );
	}

	public function test_discard_removes_before_scoring() {
		$this->seed( json_decode( file_get_contents( dirname( __DIR__ ) . '/fixtures/signals/striking_distance/rows.json' ), true ) );
		$seen = array();
		$res  = $this->engine()->run(
			$this->ctx(),
			function ( Signal $s ) use ( &$seen ) {
				$seen[] = $s->score;
				return 'hedge trimmer' === $s->query;
			}
		);
		$this->assertSame( array( 0.0 ), array_values( array_unique( $seen ) ), 'matcher sees unscored signals' );
		$this->assertGreaterThan( 0, $res['stats']['discarded'] );
		foreach ( $res['signals'] as $s ) {
			$this->assertNotSame( 'hedge trimmer', $s->query );
		}
	}

	public function test_scorer_weights_and_determinism() {
		$mk = static function ( $post, $q, $impr, $gap ) {
			return new Signal( 'x', $post, $q, array( 'impressions' => $impr, 'position_gap' => $gap ), array() );
		};
		$set = array( $mk( 2, 'b', 100, 0 ), $mk( 1, 'a', 100, 0 ), $mk( 3, 'c', 300, 10 ) );
		$out = ( new Scorer() )->score( $set );
		$this->assertSame( 3, $out[0]->post_id );
		$this->assertEqualsWithDelta( 0.65, $out[0]->score, 1e-6, '0.40 + 0.25 on the two populated terms' );
		$this->assertSame( array( 1, 2 ), array( $out[1]->post_id, $out[2]->post_id ), 'ties by post id' );
		add_filter(
			'dpwap_ai_signal_weights',
			static function () {
				return array(
					'impressions'    => 2,
					'position_gap'   => 2,
					'gap'            => 0,
					'business_boost' => 0,
					'effort_inverse' => 0,
				);
			}
		);
		$this->assertEqualsWithDelta( 1.0, array_sum( Scorer::weights() ), 1e-9 );
		$out = ( new Scorer() )->score( array( $mk( 2, 'b', 100, 0 ), $mk( 3, 'c', 300, 10 ) ) );
		$this->assertEqualsWithDelta( 1.0, $out[0]->score, 1e-6 );
	}

	public function test_languages_not_mixed() {
		$this->seed( json_decode( file_get_contents( dirname( __DIR__ ) . '/fixtures/signals/striking_distance/rows.json' ), true ) );
		$map = new PageMapRepository();
		$map->upsert(
			array(
				'url_hash' => Hasher::sha1( 'https://example.org/a' ),
				'url'      => 'https://example.org/a',
				'post_id'  => $this->posts['a'],
				'status'   => 'mapped',
				'lang'     => 'fr',
			)
		);
		$res = $this->engine()->run( $this->ctx( 'en' ) );
		foreach ( $res['signals'] as $s ) {
			$this->assertNotSame( $this->posts['a'], $s->post_id, 'fr post excluded from en pass' );
		}
		$res = $this->engine()->run( $this->ctx( 'fr' ) );
		$ids = array_unique( array_map( fn( $s ) => $s->post_id, $res['signals'] ) );
		$this->assertContains( $this->posts['a'], $ids );
	}

	public function test_windows_and_wy() {
		$w = ( new Window_Aggregator( null, null, self::TODAY ) )->windows();
		$this->assertSame( array( '2026-11-16', '2026-12-13' ), array( $w['W0']->start, $w['W0']->end ) );
		$this->assertSame( array( '2026-10-19', '2026-11-15' ), array( $w['W1']->start, $w['W1']->end ) );
		$this->assertSame( array( '2026-09-14', '2026-12-13' ), array( $w['W90']->start, $w['W90']->end ) );
		$this->assertSame( array( '2025-11-17', '2025-12-14' ), array( $w['WY']->start, $w['WY']->end ) );
	}

	public function test_month_rows_pro_rated_and_gsc_preferred_over_csv() {
		$this->seed(
			array(
				'posts' => array( 'a' => array( 'title' => 'A' ) ),
				'rows'  => array(
					self::fx( 'a', '', '2026-12-07', 100, 10, 4, 'gsc', 'page' ),
					self::fx( 'a', '', '2026-12-07', 999, 99, 9, 'csv', 'page' ),
					self::fx( 'a', '', '2026-11-30', 40, 4, 6, 'csv', 'page' ),
				),
			)
		);
		// October month row: W0 starts 2026-11-16 so none of it counts; W90 (from 09-14) counts all 31 days.
		$m                 = $this->row( 'a', '', '2026-10-01', 310, 31, 2, 'gsc', 'page' );
		$m['period_type']  = 'month';
		$m['period_end']   = '2026-10-31';
		$this->snaps->upsert_many( array( $m ) );
		// September month row: 17 of 30 days inside W90 (09-14..09-30).
		$s                 = $this->row( 'a', '', '2026-09-01', 300, 30, 2, 'gsc', 'page' );
		$s['period_type']  = 'month';
		$s['period_end']   = '2026-09-30';
		$this->snaps->upsert_many( array( $s ) );
		$agg = new Window_Aggregator( null, null, self::TODAY );
		$w0  = $agg->page_totals( 'W0' )[ $this->posts['a'] ];
		$this->assertEqualsWithDelta( 140.0, $w0['impressions'], 1e-6, 'gsc week 12-07 + csv week 11-30; csv 12-07 ignored' );
		$this->assertEqualsWithDelta( 14.0, $w0['clicks'], 1e-6 );
		$this->assertEqualsWithDelta( ( 100 * 4 + 40 * 6 ) / 140, $w0['position'], 1e-4 );
		$w90 = $agg->page_totals( 'W90' )[ $this->posts['a'] ];
		$this->assertEqualsWithDelta( 140 + 310 + 170, $w90['impressions'], 1e-3 );
	}

	public function test_registry_defaults_filter_and_duplicates() {
		$ids = array_keys( Registry::defaults()->all() );
		$this->assertSame( array( 'striking_distance', 'ctr_gap', 'zero_click', 'new_query_cluster', 'orphan_thin', 'search_gap', 'download_demand' ), $ids );
		$cb = static function ( $d ) {
			unset( $d['ctr_gap'] );
			$dup = $d['zero_click'];
			return array_values( $d ) + array( 99 => $dup, 100 => 'not a detector' );
		};
		add_filter( 'dpwap_ai_detectors', $cb );
		$r = Registry::defaults();
		remove_filter( 'dpwap_ai_detectors', $cb );
		$this->assertNull( $r->get( 'ctr_gap' ) );
		$this->assertCount( 6, $r->all() );
		$this->assertNotNull( $r->get( 'zero_click' ) );
	}

	/* ---- helpers ---- */

	private function engine() {
		return new Engine( Registry::defaults() );
	}

	private function ctx( $lang = '' ) {
		return new Detector_Context( new Window_Aggregator( null, null, self::TODAY ), null, null, null, $lang );
	}

	private function key_of( $post_id ) {
		$k = array_search( $post_id, $this->posts, true );
		return false === $k ? '' : $k;
	}

	private function seed( array $in ) {
		foreach ( $in['posts'] as $key => $p ) {
			$words = (int) ( $p['words'] ?? 400 );
			$body  = trim( str_repeat( 'lorem ', $words ) );
			$this->posts[ $key ] = self::factory()->post->create(
				array(
					'post_title'   => $p['title'],
					'post_content' => $body,
					'post_status'  => 'publish',
					'post_name'    => 'golden-' . $key,
				)
			);
		}
		foreach ( $in['posts'] as $key => $p ) {
			if ( ! empty( $p['links_to'] ) ) {
				$links = '';
				foreach ( $p['links_to'] as $to ) {
					$links .= ' <a href="' . get_permalink( $this->posts[ $to ] ) . '">x</a>';
				}
				wp_update_post(
					array(
						'ID'           => $this->posts[ $key ],
						'post_content' => get_post( $this->posts[ $key ] )->post_content . $links,
					)
				);
			}
		}
		$rows = array();
		foreach ( $in['rows'] as $r ) {
			$rows[] = $this->row( $r['post'], $r['query'], $r['week'], $r['impressions'], $r['clicks'], $r['position'], $r['source'], $r['kind'] );
		}
		$this->snaps->upsert_many( $rows );
	}

	private static function fx( $post, $q, $week, $impr, $clicks, $pos, $source, $kind ) {
		return array(
			'post'        => $post,
			'query'       => $q,
			'week'        => $week,
			'impressions' => $impr,
			'clicks'      => $clicks,
			'position'    => $pos,
			'source'      => $source,
			'kind'        => $kind,
		);
	}

	private function row( $post, $q, $week, $impr, $clicks, $pos, $source, $kind ) {
		$pid  = '' === $post ? 0 : $this->posts[ $post ];
		$keys = array_keys( $this->posts );
		return array(
			'source'       => $source,
			'period_type'  => 'week',
			'period_start' => $week,
			'period_end'   => gmdate( 'Y-m-d', strtotime( $week . ' +6 days' ) ),
			'page_id'      => '' === $post ? 0 : 1 + (int) array_search( $post, $keys, true ),
			'post_id'      => $pid,
			'query_hash'   => 'query' === $kind ? Hasher::sha1( $q ) : '',
			'query'        => 'query' === $kind ? $q : '',
			'row_kind'     => $kind,
			'clicks'       => $clicks,
			'impressions'  => $impr,
			'ctr'          => $impr ? $clicks / $impr : 0,
			'position'     => $pos,
		);
	}
}
