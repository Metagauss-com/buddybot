<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/ApplyTestCase.php';

use BuddyBot\Advisor\Pipeline\Block_Index;
use BuddyBot\Advisor\Pipeline\Builder_Task_Converter;
use BuddyBot\Advisor\Tests\Doubles\ApplyKit;
use BuddyBot\Advisor\Tests\Doubles\PipelineKit;

/**
 * Builder posts: copy task for content, normal row for title/excerpt/meta/alt, no layout writes
 * (WP-16d, SUG-173, PIP-200, TST-157).
 *
 * @covers-req SUG-173
 * @covers-req PIP-200
 * @covers-req TST-157
 */
class BuilderPostTest extends ApplyTestCase {

	/** @var string[] */
	private $meta_writes = array();

	/** @var callable */
	private $spy;

	public function set_up() {
		parent::set_up();
		$this->meta_writes = array();
		$this->spy         = function ( $check, $object_id, $meta_key ) {
			$this->meta_writes[] = (string) $meta_key;
			return $check;
		};
		add_filter( 'update_post_metadata', $this->spy, 10, 3 );
		add_filter( 'add_post_metadata', $this->spy, 10, 3 );
		add_filter( 'delete_post_metadata', $this->spy, 10, 3 );
	}

	public function tear_down() {
		remove_filter( 'update_post_metadata', $this->spy, 10 );
		remove_filter( 'add_post_metadata', $this->spy, 10 );
		remove_filter( 'delete_post_metadata', $this->spy, 10 );
		parent::tear_down();
	}

	private function builder_post( $kind ) {
		$body = ApplyKit::body( 'block' );
		if ( 'wpbakery' === $kind ) {
			$body .= "\n\n<!-- wp:shortcode -->\n[vc_row][vc_column][/vc_column][/vc_row]\n<!-- /wp:shortcode -->";
		}
		$id = PipelineKit::post( $body );
		if ( 'elementor' === $kind ) {
			update_post_meta( $id, '_elementor_edit_mode', 'builder' );
			update_post_meta( $id, '_elementor_data', '[]' );
		} elseif ( 'divi' === $kind ) {
			update_post_meta( $id, '_et_pb_use_builder', 'on' );
		}
		Block_Index::reset();
		return $id;
	}

	private static function ops( $pid ) {
		return array(
			ApplyKit::op( 'replace_block', ApplyKit::leaf( $pid, '1' ), '<p>Clean widgets <strong>every week</strong> with a soft dry cloth.</p>' ),
			ApplyKit::op( 'insert_after', ApplyKit::leaf( $pid, '2' ), '<p>Store them in a dry box.</p>' ),
			ApplyKit::op( 'update_title', null, '', array( 'new_value' => 'Widget care in five minutes' ) ),
			ApplyKit::op(
				'update_meta',
				null,
				'',
				array(
					'meta_field' => 'excerpt',
					'new_value'  => 'How to care for widgets.',
				)
			),
		);
	}

	private function builder_writes() {
		return array_values(
			array_filter(
				$this->meta_writes,
				static function ( $k ) {
					return (bool) preg_match( '/^(_elementor_|_et_pb_|_fl_builder_|_bricks_|ct_builder_|_wpb_)/', $k );
				}
			)
		);
	}

	public function test_builders_get_copy_task_and_surface_row() {
		$names = array(
			'elementor' => 'Edit in Elementor',
			'divi'      => 'Edit in Divi',
			'wpbakery'  => 'Edit in WPBakery',
		);
		foreach ( $names as $kind => $title ) {
			$pid  = $this->builder_post( $kind );
			$row  = ApplyKit::wp14_row( $pid, self::ops( $pid ) );
			$rows = Builder_Task_Converter::split( $row );
			$this->assertCount( 2, $rows, $kind );
			list( $edit, $task ) = $rows;
			$this->assertSame( 'edit_existing', $edit['type'] );
			$this->assertSame( array( 'update_title', 'update_meta' ), array_column( $edit['payload']['ops'], 'op' ) );
			$this->assertSame( $row['plan_item_key'], $edit['plan_item_key'] );
			$this->assertSame( $row['plan_item_key'] . '~task', $task['plan_item_key'] );
			$this->assertSame( 'manual_task', $task['type'] );
			$this->assertSame( $title, $task['title'] );
			$this->assertSame( 'other', $task['payload']['task_kind'] );
			$this->assertSame( 'none', $task['payload']['verify']['kind'] );
			$this->assertSame( $pid, $task['payload']['target_post_id'] );
			$this->assertNotSame( '', $task['payload']['why_not_automated'] );
			$this->assertSame( $row['reasoning'], $task['reasoning'] );
			$this->assertSame( $row['evidence'], $task['evidence'] );
			$steps = $task['payload']['steps'];
			$this->assertCount( 2, $steps );
			$this->assertSame( 'Clean widgets every week with a soft dry cloth.', $steps[0]['copy_text'] );
			$this->assertSame( 'Why widget care matters', $steps[0]['heading'] );
			$this->assertSame( 1, $steps[0]['n'] );
			$this->assertSame( 'add', $steps[1]['action'] );
		}
	}

	public function test_content_only_becomes_one_task_with_plan_key() {
		$pid  = $this->builder_post( 'elementor' );
		$row  = ApplyKit::wp14_row( $pid, array_slice( self::ops( $pid ), 0, 2 ) );
		$rows = Builder_Task_Converter::split( $row );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'manual_task', $rows[0]['type'] );
		$this->assertSame( $row['plan_item_key'], $rows[0]['plan_item_key'] );
		$plain = PipelineKit::post( ApplyKit::body( 'block' ) );
		$prow  = ApplyKit::wp14_row( $plain, self::ops( $plain ) );
		$this->assertSame( array( $prow ), Builder_Task_Converter::split( $prow ) );
	}

	public function test_apply_and_done_never_write_content_or_builder_meta() {
		$pid     = $this->builder_post( 'elementor' );
		$before  = get_post( $pid )->post_content;
		$rows    = Builder_Task_Converter::split( ApplyKit::wp14_row( $pid, self::ops( $pid ) ) );
		$edit_id = $this->repo->insert( $rows[0] );
		$task_id = $this->repo->insert( $rows[1] );
		$this->assertGreaterThan( 0, $task_id );

		$content_writes = array();
		$watch          = static function ( $data, $postarr ) use ( &$content_writes, $before ) {
			if ( isset( $postarr['post_content'] ) && wp_unslash( $postarr['post_content'] ) !== $before ) {
				$content_writes[] = $postarr['post_content'];
			}
			return $data;
		};
		add_filter( 'wp_insert_post_data', $watch, 10, 2 );

		$this->meta_writes = array();
		$res               = $this->apply->apply( $edit_id, array( 'op1', 'op2' ), array(), $this->admin );
		$this->assertIsArray( $res );
		$this->assertSame( 'Widget care in five minutes', get_post( $pid )->post_title );
		$this->assertSame( 'How to care for widgets.', get_post( $pid )->post_excerpt );

		$content_op = ApplyKit::insert( $pid, array( self::ops( $pid )[0] ) );
		$refused    = $this->apply->apply( $content_op, array( 'op1' ), array(), $this->admin );
		$this->assertSame( 'builder_managed', $refused->get_error_data()['reason'] );

		$t0   = \BuddyBot\Advisor\Support\Clock::now_gmt();
		$done = $this->apply->complete_task( $task_id, $this->admin );
		remove_filter( 'wp_insert_post_data', $watch, 10 );
		$this->assertIsArray( $done );
		$this->assertSame( 'applied', $this->repo->find( $task_id )['status'] );
		$this->assertNotEmpty( $this->repo->find( $task_id )['applied_gmt'] );
		$this->assertGreaterThanOrEqual( strtotime( $t0 ) - 5, strtotime( $this->repo->find( $task_id )['applied_gmt'] ) );
		$this->assertSame( $before, get_post( $pid )->post_content );
		$this->assertSame( array(), $content_writes );
		$this->assertSame( array(), $this->builder_writes() );
	}
}
