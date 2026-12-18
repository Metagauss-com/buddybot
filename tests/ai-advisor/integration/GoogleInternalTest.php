<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/GoogleTestCase.php';

use BuddyBot\Advisor\Google\Download_Counts;
use BuddyBot\Advisor\Google\Internal_Signals;
use BuddyBot\Advisor\Google\Search_Logger;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\SnapshotRepository;

/**
 * Internal signals, search/404 logger and the optional download counter.
 *
 * @covers-req GOO-076
 * @covers-req GOO-077
 * @covers-req GOO-078
 * @covers-req GOO-090
 * @covers-req TST-022
 * @covers-req TST-023
 */
class GoogleInternalTest extends GoogleTestCase {

	public function tear_down() {
		remove_all_filters( 'dpwap_ai_exclude_post' );
		Search_Logger::reset_for_tests();
		parent::tear_down();
	}

	public function test_exclusions_counts_and_orphans() {
		$f      = self::factory()->post;
		$target = $f->create( array( 'post_content' => '<h2>A</h2><p>one two three</p><img src="x.png"><a href="https://other.test/x">o</a>' ) );
		$link   = get_permalink( $target );
		$linker = $f->create( array( 'post_content' => '<a href="' . $link . '">in</a>' ) );
		$orphan = $f->create( array( 'post_content' => 'alone' ) );
		$draft  = $f->create( array( 'post_status' => 'draft' ) );
		$priv   = $f->create( array( 'post_status' => 'private' ) );
		$pass   = $f->create( array( 'post_password' => 'x' ) );
		$excl   = $f->create();
		update_post_meta( $excl, Options::POST_META_EXCLUDE, '1' );
		$filt   = $f->create();
		$att    = $f->create( array( 'post_type' => 'attachment', 'post_status' => 'inherit' ) );
		add_filter(
			'dpwap_ai_exclude_post',
			function ( $ex, $id ) use ( $filt ) {
				return $ex || $id === $filt;
			},
			10,
			2
		);
		$out = ( new Internal_Signals() )->collect( array( $target, $linker, $orphan, $draft, $priv, $pass, $excl, $filt, $att ) );
		$this->assertFalse( $out['_partial'] );
		unset( $out['_partial'] );
		$this->assertSame( array( $target, $linker, $orphan ), array_keys( $out ) );
		$this->assertSame( 1, $out[ $target ]['inbound_links'] );
		$this->assertSame( 0, $out[ $orphan ]['inbound_links'] );
		$this->assertSame( 1, $out[ $target ]['headings'] );
		$this->assertSame( 1, $out[ $target ]['images'] );
		$this->assertSame( 1, $out[ $target ]['outbound_links'] );
		$this->assertSame( 3, $out[ $target ]['words'] );
		$this->assertCount( 1, $out[ $target ]['terms'] );
	}

	public function test_time_box_partial() {
		$a   = self::factory()->post->create();
		$out = ( new Internal_Signals( -1.0 ) )->collect( array( $a ) );
		$this->assertTrue( $out['_partial'] );
	}

	public function test_logger_off_by_default_and_opt_in() {
		$this->assertSame( array( 'search' => false, 'not_found' => false ), Search_Logger::settings() );
		remove_all_actions( 'template_redirect' );
		$this->assertFalse( Search_Logger::register() );
		$this->assertFalse( has_action( 'template_redirect', array( Search_Logger::class, 'on_template_redirect' ) ) );
		Search_Logger::save_settings( true, false );
		wp_cache_delete( 'alloptions', 'options' );
		$this->assertTrue( Search_Logger::register() );
		$this->assertNotFalse( has_action( 'template_redirect', array( Search_Logger::class, 'on_template_redirect' ) ) );
		Search_Logger::save_settings( false, false );
		$this->assertFalse( get_option( Options::LOG_SEARCHES ) );
	}

	public function test_logger_record_aggregate_pii_and_one_write() {
		$_SERVER['REMOTE_ADDR']     = '203.0.113.9';
		$_SERVER['HTTP_USER_AGENT'] = 'UA-SHOULD-NOT-BE-STORED';
		$repo                       = new SnapshotRepository();
		$this->assertTrue( Search_Logger::record( 'search', '  Blue   WIDGETS ', $repo ) );
		$this->assertFalse( Search_Logger::record( 'search', 'blue widgets', $repo ), 'once per request' );
		Search_Logger::reset_for_tests();
		$this->assertTrue( Search_Logger::record( 'search', 'blue widgets', $repo ) );
		$this->assertFalse( Search_Logger::record( 'search', 'me@example.test', $repo ) );
		$this->assertFalse( Search_Logger::record( 'search', str_repeat( 'a', 81 ), $repo ) );
		$this->assertTrue( Search_Logger::record( '404', '/old-page/', $repo ) );
		$rows = $repo->rows_for_source( 'wp', '2026-12-01', '2026-12-31' );
		$this->assertCount( 2, $rows );
		$by = array_column( $rows, null, 'query' );
		$this->assertSame( 2, $by['_search:blue widgets']['impressions'] );
		$this->assertSame( 'week', $by['_search:blue widgets']['period_type'] );
		$this->assertSame( '2026-12-14', $by['_search:blue widgets']['period_start'] );
		$this->assertArrayHasKey( '_404:/old-page/', $by );
		$flat = wp_json_encode( $rows );
		$this->assertStringNotContainsString( '203.0.113.9', $flat );
		$this->assertStringNotContainsString( 'UA-SHOULD', $flat );
		unset( $_SERVER['HTTP_USER_AGENT'] );
	}

	public function test_download_counts_absent() {
		$this->assertFalse( defined( 'DPWAP_VERSION' ) );
		$this->assertSame( 'absent', Download_Counts::status() );
		$this->assertFalse( Download_Counts::record_daily() );
		$this->assertSame( 0, ( new SnapshotRepository() )->count_rows() );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_download_counts_present() {
		define( 'DPWAP_VERSION', '9.9.9' );
		update_option( 'dpwap_free_download_count', 42 );
		$this->assertSame( 'present', Download_Counts::status() );
		$this->assertTrue( Download_Counts::record_daily() );
		$rows = ( new SnapshotRepository() )->rows_for_source( 'wp', '2026-12-17', '2026-12-17' );
		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'signal' => 'downloads_total', 'count' => 42 ), $rows[0]['extra'] );
		$this->assertSame( 0, (int) $rows[0]['page_id'] );
		delete_option( 'dpwap_free_download_count' );
	}
}
