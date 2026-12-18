<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/ApplyTestCase.php';
require_once dirname( __DIR__ ) . '/Doubles/SeoKit.php';

use BuddyBot\Advisor\Ops\OpSchema;
use BuddyBot\Advisor\Seo\OpExecutors;
use BuddyBot\Advisor\Tests\Doubles\ApplyKit;
use BuddyBot\Advisor\Tests\Doubles\SeoKit;

/**
 * Apply, rollback and undo of title and SEO ops through the adapter (WP-16b).
 *
 * @covers-req SUG-052
 * @covers-req SUG-054
 * @covers-req SUG-113
 * @covers-req TST-034
 * @covers-req AC-07-G
 */
class SeoApplyTest extends ApplyTestCase {

	public function set_up() {
		parent::set_up();
		add_filter( 'bbai_op_executors', array( OpExecutors::class, 'register' ) );
	}

	public function tear_down() {
		remove_filter( 'bbai_op_executors', array( OpExecutors::class, 'register' ) );
		SeoKit::clear();
		parent::tear_down();
	}

	private function seo_row( $pid, array $extra = array() ) {
		$ops = array_merge(
			array(
				ApplyKit::op( 'replace_block', ApplyKit::leaf( $pid, '1' ), '<p>Clean widgets weekly.</p>' ),
				ApplyKit::op( 'update_meta', null, '', array( 'meta_field' => 'seo_title', 'new_value' => 'Widget care in five steps' ) ),
				ApplyKit::op( 'update_meta', null, '', array( 'meta_field' => 'meta_description', 'new_value' => 'How to keep widgets clean and working for years.' ) ),
			),
			$extra
		);
		return ApplyKit::insert( $pid, $ops );
	}

	public function test_support_follows_the_adapter() {
		$op = array(
			'op'         => 'update_meta',
			'meta_field' => 'seo_title',
		);
		$this->assertSame( 'unsupported', OpSchema::support( $op ) );
		$this->assertSame( 'ok', OpSchema::support( array( 'op' => 'update_title' ) ) );
		$this->assertSame( 'ok', OpSchema::support( array( 'op' => 'update_image_alt' ) ) );
		SeoKit::activate( 'yoast' );
		$this->assertSame( 'ok', OpSchema::support( $op ) );
		$this->assertSame( 'ok', OpSchema::support( array( 'op' => 'update_focus_keyphrase' ) ) );
		$this->assertSame( 'unsupported', OpSchema::support( array( 'op' => 'update_slug' ) ) );
	}

	public function test_apply_writes_content_then_meta_and_undo_restores() {
		SeoKit::activate( 'yoast' );
		$pid = ApplyKit::post( 'block', array( 'post_title' => 'Widget care' ) );
		update_post_meta( $pid, '_yoast_wpseo_title', '%%title%% %%sep%% %%sitename%%' );
		$id  = $this->seo_row( $pid, array( ApplyKit::op( 'update_title', null, '', array( 'new_value' => 'Widget care: <b>five</b> steps' ) ) ) );
		$p   = $this->apply->preview( $id );
		$this->assertSame( array( 'ok', 'ok', 'ok', 'ok' ), array_column( $p['ops'], 'status' ) );
		$res = $this->apply->apply( $id, array( 'op1', 'op2', 'op3', 'op4' ), array(), $this->admin );
		$this->assertIsArray( $res );
		$this->assertStringContainsString( 'Clean widgets weekly.', get_post( $pid )->post_content );
		$this->assertSame( 'Widget care: five steps', get_post( $pid )->post_title );
		$this->assertSame( 'Widget care in five steps', get_post_meta( $pid, '_yoast_wpseo_title', true ) );
		$this->assertSame( 'How to keep widgets clean and working for years.', get_post_meta( $pid, '_yoast_wpseo_metadesc', true ) );
		$snap = $this->repo->find( $id )['undo_snapshot'];
		$this->assertSame( 'yoast', $snap['seo']['adapter'] );
		$this->assertSame( '%%title%% %%sep%% %%sitename%%', $snap['seo']['fields']['seo_title'] );
		$undo = $this->undo_service()->undo( $id, $this->admin );
		$this->assertIsArray( $undo );
		$this->assertSame( array(), $undo['warnings'] );
		$this->assertSame( 'Widget care', get_post( $pid )->post_title );
		$this->assertSame( '%%title%% %%sep%% %%sitename%%', get_post_meta( $pid, '_yoast_wpseo_title', true ) );
		$this->assertSame( array(), get_post_meta( $pid, '_yoast_wpseo_metadesc' ) );
	}

	public function test_adapter_failure_rolls_back_content_title_and_meta() {
		$fail = SeoKit::activate( 'rankmath', true );
		$pid  = ApplyKit::post( 'block', array( 'post_title' => 'Widget care' ) );
		update_post_meta( $pid, 'rank_math_title', 'Old title' );
		$before = get_post( $pid );
		$id     = $this->seo_row( $pid, array( ApplyKit::op( 'update_title', null, '', array( 'new_value' => 'New title' ) ) ) );
		$res    = $this->apply->apply( $id, array( 'op1', 'op2', 'op4' ), array(), $this->admin );
		$this->assertWPError( $res );
		$this->assertSame( 'bbai_apply_failed', $res->get_error_code() );
		$after = get_post( $pid );
		$this->assertSame( $before->post_content, $after->post_content );
		$this->assertSame( 'Widget care', $after->post_title );
		$this->assertSame( 'Old title', get_post_meta( $pid, 'rank_math_title', true ) );
		$this->assertSame( 'proposed', $this->repo->find( $id )['status'] );
		unset( $fail );
	}

	public function test_partial_meta_write_restored_on_rollback() {
		$fail = SeoKit::activate( 'yoast', true );
		$pid  = ApplyKit::post( 'block' );
		$id   = $this->seo_row( $pid );
		// First SEO write succeeds, the second fails: the first is restored.
		$calls = 0;
		add_filter(
			'bbai_op_executors',
			static function ( $ex ) use ( $fail, &$calls ) {
				$ex['update_meta:meta_description'] = static function () use ( &$calls ) {
					++$calls;
					return false;
				};
				$fail->fail = false;
				return $ex;
			},
			5
		);
		$res = $this->apply->apply( $id, array( 'op1', 'op2', 'op3' ), array(), $this->admin );
		$this->assertWPError( $res );
		$this->assertSame( 1, $calls );
		$this->assertSame( array(), get_post_meta( $pid, '_yoast_wpseo_title' ) );
	}

	public function test_adapter_switched_before_undo_warns_and_restores_content() {
		SeoKit::activate( 'yoast' );
		$pid    = ApplyKit::post( 'block' );
		$before = get_post( $pid )->post_content;
		$id     = $this->seo_row( $pid );
		$this->assertIsArray( $this->apply->apply( $id, array( 'op1', 'op2' ), array(), $this->admin ) );
		SeoKit::activate( 'rankmath' );
		$undo = $this->undo_service()->undo( $id, $this->admin );
		$this->assertIsArray( $undo );
		$this->assertSame( array( 'seo_adapter_changed' ), $undo['warnings'] );
		$this->assertSame( $before, get_post( $pid )->post_content );
		$this->assertSame( 'Widget care in five steps', get_post_meta( $pid, '_yoast_wpseo_title', true ) );
		$this->assertContains( 'AI-APL-023', $this->errors( 'warning' ) );
	}

	public function test_title_changed_since_base_is_stale() {
		SeoKit::activate( 'yoast' );
		$pid = ApplyKit::post( 'block', array( 'post_title' => 'Widget care' ) );
		$ops = array( ApplyKit::op( 'update_title', null, '', array( 'new_value' => 'Better title', 'old_value' => 'Widget care' ) ) );
		$id  = ApplyKit::insert( $pid, $ops );
		wp_update_post(
			array(
				'ID'         => $pid,
				'post_title' => 'Human title',
			)
		);
		$res = $this->apply->apply( $id, array( 'op1' ), array(), $this->admin );
		$this->assertSame( 'AI-APL-008', $res->get_error_data()['catalogue'] );
		$this->assertSame( 'Human title', get_post( $pid )->post_title );
		$this->assertSame( 'stale', $this->repo->find( $id )['status'] );
	}
}
