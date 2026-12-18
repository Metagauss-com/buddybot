<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once dirname( __DIR__ ) . '/Doubles/FakeGoogleSource.php';
require_once dirname( __DIR__ ) . '/Doubles/NullLogger.php';

use BuddyBot\Advisor\Analytics\SnapshotWriter;
use BuddyBot\Advisor\Google\Csv_Source;
use BuddyBot\Advisor\Google\Fetch_Job;
use BuddyBot\Advisor\Google\Page_Mapper;
use BuddyBot\Advisor\Google\Query_Filter;
use BuddyBot\Advisor\Google\Source_Manager;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\PageMapRepository;
use BuddyBot\Advisor\Storage\Repository\SnapshotRepository;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\UrlNormalizer;
use BuddyBot\Advisor\Tests\Doubles\FakeGoogleSource;
use BuddyBot\Advisor\Tests\NetworkGuard;

/**
 * Real tables, posts on https://example.test, a scripted fake source as the active GSC source,
 * and clock/jitter/budget seams. No network.
 */
abstract class FetchTestCase extends RealTablesTestCase {

	const NOW = 1797508800; // 2026-12-17 12:00:00 UTC = 04:00 PT Thursday.

	/** @var int */
	protected $now = self::NOW;

	/** @var float */
	protected $tick = 0.0;

	/** @var float */
	protected $tick_step = 0.0;

	/** @var float */
	protected $jitter = 0.0;

	/** @var array<string,int> */
	protected $posts = array();

	public function set_up() {
		parent::set_up();
		NetworkGuard::reset();
		$this->assertTrue( Migrator::ensure() );
		$this->now = self::NOW;
		Clock::freeze( self::NOW );
		update_option( 'home', 'https://example.test' );
		update_option( 'siteurl', 'https://example.test' );
		$this->set_permalink_structure( '/%postname%/' );
		PageMappingTest::purge_posts();
		foreach ( array( 'widget-guide', 'about' ) as $slug ) {
			$this->posts[ $slug ] = self::factory()->post->create( array( 'post_name' => $slug, 'post_title' => ucwords( str_replace( '-', ' ', $slug ) ), 'post_status' => 'publish', 'post_type' => 'post' ) );
		}
		FakeGoogleSource::reset();
		add_filter( 'dpwap_ai_google_sources_registry', array( $this, 'registry' ) );
		update_option( Options::GOOGLE_SOURCES, array( 'gsc' => 'fake' ), false );
	}

	public function tear_down() {
		$this->assertSame( array(), NetworkGuard::blocked_calls(), 'no outbound call' );
		remove_filter( 'dpwap_ai_google_sources_registry', array( $this, 'registry' ) );
		remove_all_filters( 'dpwap_ai_gsc_max_rows' );
		PageMappingTest::purge_posts();
		FakeGoogleSource::reset();
		parent::tear_down();
	}

	public function registry( $reg ) {
		$reg['fake'] = FakeGoogleSource::class;
		return $reg;
	}

	protected function set_now( $ts ) {
		$this->now = $ts;
		Clock::freeze( $ts );
	}

	protected function job() {
		$snaps   = new SnapshotRepository();
		$manager = new Source_Manager(
			function ( $class_name, $id ) use ( $snaps ) {
				return 'csv' === $id ? new Csv_Source( $snaps ) : new $class_name();
			}
		);
		return new Fetch_Job(
			$manager,
			new SnapshotWriter( $snaps, new Query_Filter( fn() => array() ) ),
			new Page_Mapper( new PageMapRepository(), null, UrlNormalizer::from_wp() ),
			null,
			function () {
				return $this->now;
			},
			function () {
				return $this->jitter;
			},
			function () {
				$this->tick += $this->tick_step;
				return $this->tick;
			}
		);
	}

	/**
	 * Runs steps (advancing the clock to wait_until) until done; returns the last result.
	 */
	protected function run_to_done( $job, $max = 400 ) {
		for ( $i = 0; $i < $max; $i++ ) {
			$r = $job->step( 20 );
			$this->assertIsArray( $r );
			if ( 'done' === $r['state'] ) {
				return $r;
			}
			if ( isset( $r['wait_until'] ) && $r['wait_until'] > $this->now ) {
				$this->set_now( $r['wait_until'] );
			}
		}
		$this->fail( 'fetch did not finish' );
	}

	protected function snap_rows( $where = '1=1' ) {
		global $wpdb;
		return $wpdb->get_results( 'SELECT * FROM ' . ( new SnapshotRepository() )->table() . ' WHERE ' . $where . ' ORDER BY id', ARRAY_A );
	}
}
