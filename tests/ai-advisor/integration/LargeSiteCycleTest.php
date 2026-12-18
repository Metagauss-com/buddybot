<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once dirname( __DIR__ ) . '/fixtures/FixtureGenerator.php';

use BuddyBot\Advisor\Analytics\SnapshotWriter;
use BuddyBot\Advisor\Google\Fetch_Job;
use BuddyBot\Advisor\Google\Page_Mapper;
use BuddyBot\Advisor\Google\Query_Filter;
use BuddyBot\Advisor\Google\Source_Manager;
use BuddyBot\Advisor\Pipeline\Detectors\Detector_Context;
use BuddyBot\Advisor\Pipeline\Detectors\Registry;
use BuddyBot\Advisor\Signals\Engine;
use BuddyBot\Advisor\Signals\Window_Aggregator;
use BuddyBot\Advisor\Storage\Repository\PageMapRepository;
use BuddyBot\Advisor\Storage\Repository\SnapshotRepository;
use BuddyBot\Advisor\Support\UrlNormalizer;
use BuddyBot\Advisor\Tests\Doubles\FakeGoogleSource;
use BuddyBot\Advisor\Tests\Fixtures\FixtureGenerator;

/**
 * 5,000-post cycle (TST-058, NFR-096): fetch + map + signals over many real-clock step() calls; no
 * step above the NFR-093 budget plus one unit; memory peak and row counts written to STDERR.
 * Slow group only (D-087): `phpunit -c phpunit-integration.xml.dist --group slow`.
 *
 * @group slow
 * @covers-req TST-058
 * @covers-req NFR-096
 * @covers-req NFR-093
 */
class LargeSiteCycleTest extends FetchTestCase {

	const POSTS  = 5000;
	const BUDGET = 20.0;

	public function test_5000_posts_fetch_map_signals() {
		global $wpdb;
		$t0   = microtime( true );
		$site = FixtureGenerator::site( 10, self::POSTS );
		wp_defer_term_counting( true );
		$urls = array();
		foreach ( $site['posts'] as $p ) {
			$slug   = 'lp-' . $p['id'] . '-' . $p['slug'];
			$id     = wp_insert_post(
				array(
					'post_title'   => $p['title'],
					'post_name'    => $slug,
					'post_content' => $p['body'],
					'post_status'  => 'publish',
					'post_type'    => 'post',
				)
			);
			$urls[] = array( 'https://example.test/' . $slug . '/', $p['title'] );
			unset( $id );
		}
		wp_defer_term_counting( false );
		$seed_s = microtime( true ) - $t0;

		$w0_start = '2026-11-16';
		FakeGoogleSource::$fallback['gsc'] = function ( $w, $dims ) use ( $urls, $w0_start ) {
			if ( $w->start < $w0_start ) {
				return null;
			}
			$rows = array();
			foreach ( $urls as $i => $u ) {
				$impr   = 5 + ( $i * 37 ) % 400;
				$rows[] = array(
					'page_url'    => $u[0],
					'query'       => strtolower( $u[1] ),
					'clicks'      => $i % 7,
					'impressions' => $impr,
					'ctr'         => ( $i % 7 ) / $impr,
					'position'    => 1 + ( $i % 30 ),
				);
			}
			return array(
				'type' => 'rows',
				'rows' => $rows,
			);
		};

		$snaps   = new SnapshotRepository();
		$manager = new Source_Manager(
			function ( $class_name ) {
				return new $class_name();
			}
		);
		$job     = new Fetch_Job(
			$manager,
			new SnapshotWriter( $snaps, new Query_Filter( fn() => array() ) ),
			new Page_Mapper( new PageMapRepository(), null, UrlNormalizer::from_wp() ),
			null,
			fn() => $this->now
		);
		$t1    = microtime( true );
		$steps = 0;
		$max   = 0.0;
		for ( $i = 0; $i < 200; $i++ ) {
			$s = microtime( true );
			$r = $job->step( self::BUDGET );
			$d = microtime( true ) - $s;
			$max = max( $max, $d );
			++$steps;
			$this->assertIsArray( $r );
			if ( 'done' === $r['state'] ) {
				break;
			}
		}
		$this->assertSame( 'done', $r['state'] );
		$fetch_s = microtime( true ) - $t1;
		$this->assertLessThan( self::BUDGET * 2, $max, 'one step stays within budget plus one unit' );

		$t2  = microtime( true );
		$ctx = new Detector_Context( new Window_Aggregator( $snaps, new PageMapRepository() ) );
		$res = ( new Engine( Registry::defaults() ) )->run( $ctx );
		$sig_s = microtime( true ) - $t2;
		$this->assertGreaterThan( 0, $res['stats']['signals'] );

		$rows  = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $snaps->table() );
		$maps  = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . ( new PageMapRepository() )->table() );
		$bytes = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT DATA_LENGTH + INDEX_LENGTH FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $snaps->table() ) );
		$this->assertGreaterThanOrEqual( self::POSTS, $maps );
		fwrite(
			STDERR,
			sprintf(
				"\nLargeSiteCycle: posts=%d seed=%.1fs fetch=%.1fs steps=%d max_step=%.2fs signals=%.1fs signal_count=%d snapshot_rows=%d page_map_rows=%d snapshot_bytes=%d peak_mem=%.1fMB\n",
				self::POSTS,
				$seed_s,
				$fetch_s,
				$steps,
				$max,
				$sig_s,
				$res['stats']['signals'],
				$rows,
				$maps,
				$bytes,
				memory_get_peak_usage( true ) / 1048576
			)
		);
	}
}
