<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/ApplyTestCase.php';

use BuddyBot\Advisor\Ops\PostTypeRules;
use BuddyBot\Advisor\Tests\Doubles\ApplyKit;
use BuddyBot\Advisor\Tests\Doubles\PipelineKit;

/**
 * Custom post type rules and the remove-only filter (WP-16d, SUG-173).
 *
 * @covers-req SUG-173
 */
class CptRulesTest extends ApplyTestCase {

	public function tear_down() {
		unregister_post_type( 'bbai_note' );
		unregister_post_type( 'bbai_doc' );
		parent::tear_down();
	}

	public function test_cpt_without_editor_gets_meta_only() {
		register_post_type(
			'bbai_note',
			array(
				'public'   => true,
				'supports' => array( 'title', 'excerpt' ),
			)
		);
		register_post_type(
			'bbai_doc',
			array(
				'public'   => true,
				'supports' => array( 'title', 'editor' ),
			)
		);
		$note = get_post( PipelineKit::post( ApplyKit::body( 'block' ), array( 'post_type' => 'bbai_note' ) ) );
		$doc  = get_post( PipelineKit::post( ApplyKit::body( 'block' ), array( 'post_type' => 'bbai_doc' ) ) );
		$this->assertFalse( PostTypeRules::allows( $note, array( 'op' => 'replace_block' ) ) );
		$this->assertTrue( PostTypeRules::allows( $note, array( 'op' => 'update_title' ) ) );
		$this->assertTrue(
			PostTypeRules::allows(
				$note,
				array(
					'op'         => 'update_meta',
					'meta_field' => 'excerpt',
				)
			)
		);
		$this->assertTrue( PostTypeRules::allows( $doc, array( 'op' => 'replace_block' ) ) );
		$this->assertFalse( PostTypeRules::allows( $doc, array( 'op' => 'update_slug' ) ) );
		$post = get_post( PipelineKit::post( ApplyKit::body( 'block' ) ) );
		$this->assertTrue( PostTypeRules::allows( $post, array( 'op' => 'update_slug' ) ) );
	}

	public function test_filter_can_only_remove_ops() {
		$post = get_post( PipelineKit::post( ApplyKit::body( 'block' ) ) );
		$add  = static function ( $ops ) {
			$ops[] = 'made_up_op';
			return array_values( array_diff( $ops, array( 'delete_block' ) ) );
		};
		add_filter( 'bbai_post_type_rules', $add );
		$allowed = PostTypeRules::allowed_ops( $post );
		remove_filter( 'bbai_post_type_rules', $add );
		$this->assertNotContains( 'made_up_op', $allowed );
		$this->assertNotContains( 'delete_block', $allowed );
		$this->assertContains( 'replace_block', $allowed );
	}

	public function test_apply_refuses_op_the_rules_refuse() {
		$pid  = PipelineKit::post( ApplyKit::body( 'block' ) );
		$sid  = ApplyKit::insert( $pid, array( ApplyKit::op( 'replace_block', ApplyKit::leaf( $pid, '1' ), '<p>Clean widgets every week with a soft dry cloth.</p>' ) ) );
		$deny = static function ( $ops ) {
			return array_values( array_diff( $ops, array( 'replace_block' ) ) );
		};
		add_filter( 'bbai_post_type_rules', $deny );
		$res = $this->apply->apply( $sid, array( 'op1' ), array(), $this->admin );
		remove_filter( 'bbai_post_type_rules', $deny );
		$this->assertSame( 'AI-APL-003', $res->get_error_data()['catalogue'] );
		$this->assertSame( 'op_not_allowed', $res->get_error_data()['reason'] );
		$this->assertSame( 'proposed', $this->repo->find( $sid )['status'] );
	}
}
