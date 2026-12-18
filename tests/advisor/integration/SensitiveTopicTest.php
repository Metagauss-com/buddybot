<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/ApplyTestCase.php';

use BuddyBot\Advisor\Apply\ApplyService;
use BuddyBot\Advisor\Apply\NewPostCreator;
use BuddyBot\Advisor\Ops\OpExecutor;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\DigestRepository;
use BuddyBot\Advisor\Suggestions\SensitiveTopicRules;
use BuddyBot\Advisor\Tests\Doubles\ApplyKit;

/**
 * Sensitive topics: required reviewer input kept private, claim ops default to reject, sensitive
 * new posts refused at create unless the setting is on (WP-16d, SUG-178, TST-161).
 *
 * @covers-req SUG-178
 * @covers-req TST-161
 */
class SensitiveTopicTest extends ApplyTestCase {

	public function tear_down() {
		delete_option( Options::SETTINGS );
		parent::tear_down();
	}

	private static function digest( $pid, $topic ) {
		( new DigestRepository() )->save(
			$pid,
			array(
				'status'      => 'fresh',
				'digest_json' => array(
					'llm'      => array( 'sensitive_topic' => $topic ),
					'language' => 'en',
				),
			)
		);
	}

	public function test_health_post_needs_reviewer_and_claims_default_to_reject() {
		$pid = ApplyKit::post( 'block' );
		self::digest( $pid, 'health' );
		$ops = array(
			ApplyKit::op( 'replace_block', ApplyKit::leaf( $pid, '1' ), '<p>Clean widgets twice a day for 14 days.</p>' ),
			ApplyKit::op( 'replace_block', ApplyKit::leaf( $pid, '2' ), '<p>Check the seals for cracks before you put the parts back.</p>' ),
		);
		$row = ApplyKit::wp14_row( $pid, $ops );
		$this->assertSame( 'needs_input', $row['status'] );
		$this->assertSame( 'health', $row['payload']['sensitive_topic'] );
		$rev = array_values( array_filter( $row['needs_input'], static fn( $n ) => 'reviewer' === $n['id'] ) );
		$this->assertCount( 1, $rev );
		$this->assertTrue( $rev[0]['required'] );
		$this->assertFalse( $rev[0]['published'] );
		$this->assertSame( 'Who reviewed this for accuracy?', $rev[0]['label'] );
		$this->assertSame( 'reject', $row['payload']['ops'][0]['default_decision'] );
		$this->assertArrayNotHasKey( 'default_decision', $row['payload']['ops'][1] );

		$id  = $this->repo->insert( $row );
		$res = $this->apply->apply( $id, array( 'op1', 'op2' ), array(), $this->admin );
		$this->assertSame( 'AI-APL-006', $res->get_error_data()['catalogue'] );
		$this->assertStringNotContainsString( 'twice a day', get_post( $pid )->post_content );

		$res = $this->apply->apply( $id, array( 'op1', 'op2' ), array( 'reviewer' => 'Dr Quill Reviewer' ), $this->admin );
		$this->assertIsArray( $res );
		$this->assertSame( 'applied', $res['status'] );
		$post = get_post( $pid );
		$this->assertStringContainsString( 'twice a day', $post->post_content );
		$this->assertStringNotContainsString( 'Quill', $post->post_content . $post->post_title . $post->post_excerpt );
		$this->assertStringNotContainsString( 'Quill', wp_json_encode( get_post_meta( $pid ) ) );
		$this->assertSame( 'Dr Quill Reviewer', $this->repo->find( $id )['input_values']['reviewer'] );
	}

	public function test_none_topic_changes_nothing() {
		$pid = ApplyKit::post( 'block' );
		self::digest( $pid, 'none' );
		$row = ApplyKit::wp14_row( $pid, array( ApplyKit::op( 'replace_block', ApplyKit::leaf( $pid, '1' ), '<p>Clean widgets 2 times.</p>' ) ) );
		$this->assertSame( 'proposed', $row['status'] );
		$this->assertArrayNotHasKey( 'sensitive_topic', $row['payload'] );
		$this->assertArrayNotHasKey( 'default_decision', $row['payload']['ops'][0] );
		$this->assertSame( 'health', SensitiveTopicRules::inherit( array( 'health', 'none' ) ) );
		$this->assertSame( 'none', SensitiveTopicRules::inherit( array( 'health', 'none', 'none' ) ) );
		$this->assertSame( 'none', SensitiveTopicRules::topic( 'weird' ) );
	}

	public function test_sensitive_new_post_refused_at_create_unless_setting_on() {
		$creator     = new NewPostCreator( $this->repo, $this->machine, $this->lock, $this->log );
		$this->apply = new ApplyService( $this->repo, $this->machine, new OpExecutor(), $this->lock, $this->log, fn() => $creator );
		$make        = function () {
			return ApplyKit::plain(
				'new_post',
				array(
					'payload' => array(
						'post'            => array(
							'title'       => 'Widget dosage',
							'blocks_html' => "<!-- wp:paragraph -->\n<p>Keep widgets dry.</p>\n<!-- /wp:paragraph -->",
						),
						'sensitive_topic' => 'health',
					),
				)
			);
		};
		$sid = $make();
		$res = $this->apply->apply( $sid, array(), array(), $this->admin );
		$this->assertSame( 'AI-APL-003', $res->get_error_data()['catalogue'] );
		$this->assertSame( 'sensitive_topic', $res->get_error_data()['reason'] );

		update_option( Options::SETTINGS, array( Options::SET_ALLOW_SENSITIVE_NEW_POSTS => true ) );
		$res = $this->apply->apply( $make(), array(), array(), $this->admin );
		$this->assertIsArray( $res );
		$this->assertGreaterThan( 0, $res['post_id'] );
	}
}
