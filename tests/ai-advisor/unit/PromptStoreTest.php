<?php
namespace BuddyBot\Advisor\Tests\Unit;

use Yoast\PHPUnitPolyfills\TestCases\TestCase;
use BuddyBot\Advisor\Pipeline\Prompt_Store;
use BuddyBot\Advisor\Pipeline\Stage_Registry;

/**
 * Prompt store: front matter, sections, placeholders, preamble.
 *
 * @covers-req PIP-005
 * @covers-req TST-110
 */
class PromptStoreTest extends TestCase {

	public function test_front_matter_and_sections() {
		$s = new Prompt_Store();
		foreach ( array( 'preamble' => 'shared', 'repair' => 'shared', 'digest.v1' => 'digest', 'voice.v1' => 'voice' ) as $id => $stage ) {
			$p = $s->get( $id );
			$this->assertIsArray( $p, $id );
			$this->assertSame( array( $id, '1.0.0', $stage ), array( $p['id'], $p['semver'], $p['stage'] ), $id );
		}
		$this->assertSame( 'dpwap_digest_v1', $s->get( 'digest.v1' )['schema_id'] );
		$this->assertSame( Stage_Registry::STAGES['profile']['prompt_id'], $s->get( 'voice.v1' )['id'] );
		$this->assertStringStartsWith( 'TASK: DIGEST', $s->get( 'digest.v1' )['system'] );
		$this->assertSame( 'Return the JSON object for this post.', $s->user_instruction( 'digest.v1' ) );
		$this->assertSame( 'Return the JSON object.', $s->user_instruction( 'voice.v1' ) );
		$this->assertStringStartsWith( 'REPAIR REQUEST.', $s->user_instruction( 'repair' ) );
		$this->assertInstanceOf( \WP_Error::class, $s->get( '../x' ) );
	}

	public function test_preamble_prepended_byte_identical_and_placeholders() {
		$s   = new Prompt_Store();
		$pre = $s->get( 'preamble' )['system'];
		$a   = $s->system( 'digest.v1', array( 'language' => 'en' ) );
		$b   = $s->system( 'voice.v1', array( 'language' => 'de' ) );
		$this->assertSame( $pre . "\n\n", substr( $a, 0, strlen( $pre ) + 2 ) );
		$this->assertSame( $pre . "\n\n", substr( $b, 0, strlen( $pre ) + 2 ) );
		$this->assertStringEndsWith( 'LANGUAGE: en', $a );
		$this->assertStringContainsString( 'SECURITY RULES', $pre );
		$e = $s->system( 'digest.v1', array() );
		$this->assertInstanceOf( \WP_Error::class, $e );
		$this->assertSame( 'dpwap_ai_internal', $e->get_error_code() );
		$this->assertSame( 'prompt_placeholder', $e->get_error_data()['raw_code'] );
		$this->assertSame( $a, $s->system( 'digest.v1', array( 'language' => 'en' ) ), 'pure function' );
	}
}
