<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/ApplyTestCase.php';
require_once dirname( __DIR__ ) . '/Doubles/cache-purger-stubs.php';

use BuddyBot\Advisor\Cache\CachePurger;
use BuddyBot\Advisor\Support\ErrorCatalogue;

/**
 * SUG-172 cache purge after apply and undo (TST-156): stubbed page-cache plugins, no network.
 *
 * @covers-req SUG-172
 * @covers-req TST-156
 */
class CachePurgerTest extends ApplyTestCase {

	public function set_up() {
		parent::set_up();
		CachePurger::reset();
		$GLOBALS['bbai_test_purges'] = array();
		remove_all_actions( 'bbai_purge_post_cache' );
		$log = $this->log;
		add_action(
			'bbai_purge_post_cache',
			static function ( $pid, $url ) use ( $log ) {
				( new CachePurger( $log ) )->purge( (int) $pid, (string) $url );
			},
			10,
			2
		);
		add_action( 'litespeed_purge_post', array( $this, 'litespeed' ) );
	}

	public function tear_down() {
		remove_all_actions( 'bbai_purge_post_cache' );
		remove_all_actions( 'litespeed_purge_post' );
		remove_all_filters( 'bbai_cache_purgers' );
		add_action( 'bbai_purge_post_cache', array( CachePurger::class, 'on_purge' ), 10, 2 );
		CachePurger::reset();
		parent::tear_down();
	}

	public function litespeed( $id ) {
		$GLOBALS['bbai_test_purges']['litespeed'][] = $id;
	}

	private function counts() {
		$out = array();
		foreach ( array( 'wp_rocket', 'litespeed', 'w3_total_cache', 'wp_super_cache' ) as $k ) {
			$out[ $k ] = count( $GLOBALS['bbai_test_purges'][ $k ] ?? array() );
		}
		return $out;
	}

	public function test_each_builtin_once_on_apply_and_once_on_undo() {
		list( $pid, $id ) = $this->simple();
		$res              = $this->apply->apply( $id, array( 'op1' ), array(), $this->admin );
		$this->assertSame( 'applied', $res['status'] );
		$this->assertSame( '', $res['cache_note'] );
		$this->assertSame( array_fill_keys( array( 'wp_rocket', 'litespeed', 'w3_total_cache', 'wp_super_cache' ), 1 ), $this->counts() );
		$this->assertSame( array( $pid ), $GLOBALS['bbai_test_purges']['wp_rocket'] );
		$GLOBALS['bbai_test_purges'] = array();
		$undo                        = $this->undo_service()->undo( $id, $this->admin );
		$this->assertSame( 'undone', $undo['status'] );
		$this->assertSame( '', $undo['cache_note'] );
		$this->assertSame( array_fill_keys( array( 'wp_rocket', 'litespeed', 'w3_total_cache', 'wp_super_cache' ), 1 ), $this->counts() );
	}

	public function test_same_post_state_purged_once_per_request() {
		$pid = self::factory()->post->create();
		$p   = new CachePurger( $this->log );
		$this->assertCount( 4, $p->purge( $pid )['ran'] );
		$this->assertSame( array(), $p->purge( $pid )['ran'] );
		$this->assertSame( 1, $this->counts()['wp_rocket'] );
	}

	public function test_throwing_purger_logs_warning_and_apply_still_applied() {
		add_filter(
			'bbai_cache_purgers',
			static function ( $p ) {
				$p['boom'] = static function () {
					throw new \RuntimeException( 'cdn down' );
				};
				return $p;
			}
		);
		list( , $id ) = $this->simple();
		$res          = $this->apply->apply( $id, array( 'op1' ), array(), $this->admin );
		$this->assertSame( 'applied', $res['status'] );
		$this->assertContains( 'cache_purge_failed', $this->errors( 'warning' ) );
		$this->assertNotContains( 'cache_purge_failed', $this->errors( 'error' ) );
		$this->assertSame( 'AI-APL-028', ErrorCatalogue::for_code( 'cache_purge_failed' ) );
		$this->assertSame( 1, $this->counts()['wp_rocket'] );
	}

	public function test_filter_adds_and_removes_purgers() {
		$hits = array();
		add_filter(
			'bbai_cache_purgers',
			static function ( $p ) use ( &$hits ) {
				unset( $p['wp_rocket'] );
				$p['my_cdn'] = static function ( $id ) use ( &$hits ) {
					$hits[] = $id;
					return true;
				};
				return $p;
			}
		);
		list( $pid, $id ) = $this->simple();
		$this->apply->apply( $id, array( 'op1' ), array(), $this->admin );
		$this->assertSame( 0, $this->counts()['wp_rocket'] );
		$this->assertSame( 1, $this->counts()['litespeed'] );
		$this->assertSame( array( $pid ), $hits );
	}

	public function test_no_purger_present_sets_cache_note() {
		add_filter( 'bbai_cache_purgers', '__return_empty_array' );
		list( , $id ) = $this->simple();
		$res          = $this->apply->apply( $id, array( 'op1' ), array(), $this->admin );
		$this->assertSame( 'applied', $res['status'] );
		$this->assertSame( 'If your site uses a page cache or CDN, it may show the old version for a while.', $res['cache_note'] );
		$undo = $this->undo_service()->undo( $id, $this->admin );
		$this->assertSame( $res['cache_note'], $undo['cache_note'] );
	}
}
