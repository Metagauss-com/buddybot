<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once dirname( __DIR__ ) . '/Doubles/PipelineKit.php';

use BuddyBot\Advisor\Pipeline\Eligibility;
use BuddyBot\Advisor\Providers\Prompt_Renderer;
use BuddyBot\Advisor\Providers\Request;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Tests\Doubles\PipelineKit;

/**
 * Eligibility matrix and the renderer gate.
 *
 * @covers-req PIP-030
 * @covers-req DAT-036
 * @covers-req PIP-013
 */
class EligibilityTest extends \WP_UnitTestCase {

	public function tear_down() {
		remove_all_filters( 'dpwap_ai_exclude_post' );
		remove_all_filters( 'dpwap_ai_post_eligible' );
		remove_all_filters( 'dpwap_ai_supported_post_types' );
		delete_option( Options::SETTINGS );
		parent::tear_down();
	}

	public function test_matrix() {
		$ok = PipelineKit::post( 'Body' );
		$this->assertSame( '', Eligibility::reason( $ok ) );
		$this->assertSame( 'status', Eligibility::reason( PipelineKit::post( 'x', array( 'post_status' => 'draft' ) ) ) );
		$this->assertSame( 'status', Eligibility::reason( PipelineKit::post( 'x', array( 'post_status' => 'private' ) ) ) );
		$this->assertSame( 'status', Eligibility::reason( PipelineKit::post( 'x', array( 'post_status' => 'pending' ) ) ) );
		$this->assertSame( 'password', Eligibility::reason( PipelineKit::post( 'x', array( 'post_password' => 'pw' ) ) ) );
		$this->assertSame( 'type', Eligibility::reason( PipelineKit::post( 'x', array( 'post_type' => 'wp_block' ) ) ) );
		$ex = PipelineKit::post( 'x' );
		update_post_meta( $ex, Options::POST_META_EXCLUDE, '1' );
		$this->assertSame( 'excluded', Eligibility::reason( $ex ) );
		$q = PipelineKit::post( 'x' );
		update_post_meta( $q, Options::POST_META_QUARANTINE, array( 'stage' => 'digest' ) );
		$this->assertSame( 'quarantined', Eligibility::reason( $q ) );
		$f = PipelineKit::post( 'x' );
		add_filter(
			'dpwap_ai_exclude_post',
			function ( $v, $id ) use ( $f ) {
				return $id === $f;
			},
			10,
			2
		);
		$this->assertSame( 'filtered', Eligibility::reason( $f ) );
		$this->assertSame( 'missing', Eligibility::reason( 999999 ) );
		update_option( Options::SETTINGS, array( 'languages' => array( 'de' ) ) );
		$this->assertSame( 'language', Eligibility::reason( $ok ) );
		update_option( Options::SETTINGS, array( 'post_types' => array( 'page' ) ) );
		$this->assertSame( 'type', Eligibility::reason( $ok ) );
	}

	public function test_filter_and_renderer_gate() {
		$draft = PipelineKit::post( 'Secret draft', array( 'post_status' => 'draft' ) );
		$ok    = PipelineKit::post( 'Body' );
		add_filter( 'dpwap_ai_post_eligible', array( Eligibility::class, 'filter' ), 10, 2 );
		$this->assertTrue( apply_filters( 'dpwap_ai_post_eligible', true, $ok ) );
		$this->assertFalse( apply_filters( 'dpwap_ai_post_eligible', false, $ok ), 'AND with the incoming value' );
		$this->assertFalse( apply_filters( 'dpwap_ai_post_eligible', true, $draft ), 'post id: full rule incl. status' );
		$this->assertTrue( apply_filters( 'dpwap_ai_post_eligible', true, get_post( $draft ) ), 'WP_Post from PostHooks: status left to PostHooks' );
		update_post_meta( $draft, Options::POST_META_EXCLUDE, '1' );
		$this->assertFalse( apply_filters( 'dpwap_ai_post_eligible', true, get_post( $draft ) ) );
		delete_post_meta( $draft, Options::POST_META_EXCLUDE );
		$r              = new Request();
		$r->user_blocks = array(
			array(
				'label'   => 'POST_BODY',
				'text'    => 'Secret draft',
				'post_id' => $draft,
			),
		);
		$out = ( new Prompt_Renderer() )->render( $r );
		$this->assertWPError( $out );
		$this->assertSame( 'dpwap_ai_excluded', $out->get_error_code() );
	}
}
