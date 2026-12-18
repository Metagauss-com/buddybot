<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/PipelineTestCase.php';

use BuddyBot\Advisor\Pipeline\Voice_Profile;
use BuddyBot\Advisor\Storage\Repository\DigestRepository;
use BuddyBot\Advisor\Tests\Doubles\PipelineKit;

/**
 * Voice profile storage: locks, reset, refresh rules, autoload, render.
 *
 * @covers-req PIP-052
 * @covers-req PIP-053
 * @covers-req PIP-055
 */
class VoiceProfileTest extends PipelineTestCase {

	private function sample( array $ids ) {
		$d      = new DigestRepository();
		$hashes = array();
		foreach ( $ids as $id ) {
			$hashes[ (string) $id ] = $d->find( $id )['content_hash'];
		}
		return array(
			'post_ids'       => $ids,
			'stats'          => array( 'avg_sentence_words' => 12.0 ),
			'anchors'        => array( 'One anchor.', 'Two anchor.', 'Three anchor.', 'Four.' ),
			'content_hashes' => $hashes,
		);
	}

	public function test_locked_fields_reset_autoload_and_render() {
		$st      = $this->stack();
		$v       = new Voice_Profile( new DigestRepository() );
		$fired   = array();
		add_action(
			'dpwap_ai_voice_profile_updated',
			function ( $lang, $ver ) use ( &$fired ) {
				$fired[] = array( $lang, $ver );
			},
			10,
			2
		);
		$rec = $v->save_detected( 'default', PipelineKit::voice(), $this->sample( array() ), 'model' );
		$this->assertSame( array( 1, 'model', 3 ), array( $rec['version'], $rec['source'], count( $rec['anchors'] ) ) );
		global $wpdb;
		$this->assertContains( $wpdb->get_var( "SELECT autoload FROM {$wpdb->options} WHERE option_name = 'dpwap_ai_voice_default'" ), array( 'no', 'off' ) );
		$this->assertInstanceOf( \WP_Error::class, $v->update_fields( 'default', array( 'formality' => 'shouty' ), array(), 1 ) );
		$this->assertInstanceOf( \WP_Error::class, $v->update_fields( 'default', array( 'nope' => 'x' ), array(), 1 ) );
		$edit = $v->update_fields( 'default', array( 'formality' => 'formal' ), array( 'formality', 'bogus' ), 7 );
		$this->assertSame( array( 'formal', array( 'formality' ), 7 ), array( $edit['model']['formality'], $edit['locked_fields'], $edit['edited_by'] ) );
		$rec = $v->save_detected( 'default', PipelineKit::voice( array( 'formality' => 'casual', 'humour' => 'light' ) ), $this->sample( array() ), 'model' );
		$this->assertSame( array( 'formal', 'light', 2 ), array( $rec['model']['formality'], $rec['model']['humour'], $rec['version'] ), 'locked field survives a refresh' );
		$rec = $v->reset_to_detected( 'default' );
		$this->assertSame( array( 'casual', array() ), array( $rec['model']['formality'], $rec['locked_fields'] ) );
		$this->assertSame( array( array( 'default', 1 ), array( 'default', 2 ) ), $fired );
		$text = $v->render( 'default' );
		$this->assertStringStartsWith( 'VOICE_PROFILE', $text );
		$this->assertStringContainsString( 'do_rules:', $text );
		$this->assertStringContainsString( 'anchor 3: Three anchor.', $text );
		$this->assertLessThanOrEqual( Voice_Profile::RENDER_CHARS, mb_strlen( $text ) );
		$php = $v->php_only( 'de', $this->sample( array() ) );
		$this->assertSame( 'php_only', $php['source'] );
		$this->assertStringNotContainsString( 'do_rules', $v->render( 'de' ) );
		$this->assertStringContainsString( 'stats: avg_sentence_words=12', $v->render( 'de' ) );
		unset( $st );
	}

	public function test_needs_refresh_rules() {
		$st  = $this->stack();
		$v   = new Voice_Profile( new DigestRepository() );
		$ids = array();
		for ( $i = 0; $i < 4; $i++ ) {
			$ids[] = PipelineKit::voice_post();
		}
		$this->assertTrue( $v->needs_refresh( 'default' ), 'no profile' );
		$v->save_detected( 'default', PipelineKit::voice(), $this->sample( $ids ), 'model' );
		$this->assertFalse( $v->needs_refresh( 'default' ) );
		$v->request_redetect( 'default' );
		$this->assertTrue( $v->needs_refresh( 'default' ), 're-detect asked' );
		$v->save_detected( 'default', PipelineKit::voice(), $this->sample( $ids ), 'model' );
		( new DigestRepository() )->save( $ids[0], array( 'content_hash' => str_repeat( 'a', 64 ) ) );
		$this->assertFalse( $v->needs_refresh( 'default' ), '25 % changed is not more than 25 %' );
		( new DigestRepository() )->save( $ids[1], array( 'content_hash' => str_repeat( 'b', 64 ) ) );
		$this->assertFalse( $v->needs_refresh( 'default' ), '50 % changed but younger than 90 days' );
		$st->kit->clock->advance( 91 * DAY_IN_SECONDS );
		$this->assertTrue( $v->needs_refresh( 'default' ) );
	}
}
