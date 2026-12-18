<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/PipelineTestCase.php';

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Cli\Commands;
use BuddyBot\Advisor\Jobs\Handler_Registry;
use BuddyBot\Advisor\Pipeline\Eligibility;
use BuddyBot\Advisor\Tests\Doubles\PipelineKit;

/**
 * Bootstrap wiring (lazy container ids, seams) and the pipeline/voice CLI bodies.
 *
 * @covers-req PIP-001
 * @covers-req TST-041
 * @covers-req NFR-020
 */
class PipelineWiringTest extends PipelineTestCase {

	private $context;

	public function set_up() {
		parent::set_up();
		$this->context = Bootstrap::context();
	}

	public function tear_down() {
		Bootstrap::reset_for_tests();
		if ( '' !== (string) $this->context ) {
			Bootstrap::run( $this->context );
		}
		parent::tear_down();
	}

	public function test_front_boot_builds_no_pipeline_service() {
		$ids   = array( 'pipeline.orchestrator', 'pipeline.registry', 'pipeline.validator', 'pipeline.prompts', 'pipeline.collector', 'pipeline.voice', 'pipeline.digest', 'pipeline.dirty' );
		$built = array();
		Bootstrap::reset_for_tests();
		Bootstrap::run( 'front' );
		$c = Bootstrap::container();
		foreach ( $ids as $id ) {
			$this->assertTrue( $c->has( $id ), $id );
			$c->set(
				$id,
				function () use ( $id, &$built ) {
					$built[] = $id;
					return null;
				}
			);
		}
		do_action( 'wp_loaded' );
		$this->assertSame( array(), $built );
		$this->assertNotFalse( has_filter( 'dpwap_ai_post_eligible', array( Eligibility::class, 'filter' ) ) );
	}

	public function test_seams_register_stages_and_dirty_processor() {
		Bootstrap::reset_for_tests();
		Bootstrap::run( 'cli' );
		$r = Handler_Registry::defaults( null );
		foreach ( array( 'collect', 'digest', 'profile' ) as $stage ) {
			$this->assertNotNull( $r->get( $stage ), $stage );
		}
		$p = apply_filters( 'dpwap_ai_dirty_processor', null );
		$this->assertIsCallable( $p );
		$out = call_user_func( $p, 1.0 );
		$this->assertSame( 0, $out['processed'] );
		$id = PipelineKit::post( PipelineKit::block_post() );
		update_post_meta( $id, '_dpwap_ai_exclude', '1' );
		$this->assertFalse( apply_filters( 'dpwap_ai_post_eligible', true, get_post( $id ) ) );
	}

	public function test_cli_bodies_without_provider_calls() {
		Bootstrap::reset_for_tests();
		Bootstrap::run( 'cli' );
		$id  = PipelineKit::post( PipelineKit::block_post() );
		$out = Commands::pipeline_digest_data( $id, true );
		$this->assertSame( array( 'POST_TITLE', 'HEADINGS', 'POST_BODY', 'INSTRUCTION' ), $out['labels'] );
		$this->assertGreaterThan( 0, $out['user_chars'] );
		$this->assertArrayNotHasKey( 'user', $out, 'no prompt text outside the debug window' );
		$this->assertSame( 'not_eligible', Commands::pipeline_digest_data( 999999, true )['error'] );
		$this->assertSame( 'not enough posts', Commands::voice_sample_data( 'default' )['message'] );
		$this->assertNull( Commands::voice_show_data( 'default' )['profile'] );
		for ( $i = 0; $i < 3; $i++ ) {
			PipelineKit::voice_post( 10 + $i, array( 'post_category' => array( self::factory()->category->create() ) ) );
		}
		$this->assertCount( 3, Commands::voice_sample_data( 'default' )['post_ids'] );
	}
}
