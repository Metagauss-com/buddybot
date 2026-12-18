<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once dirname( __DIR__ ) . '/Doubles/PipelineKit.php';

use BuddyBot\Advisor\Pipeline\Block_Index;
use BuddyBot\Advisor\Pipeline\Text_Extractor;
use BuddyBot\Advisor\Tests\Doubles\PipelineKit;

/**
 * Digest body sampling and word counting.
 *
 * @covers-req PIP-040
 * @covers-req PIP-214
 * @covers-req TST-172
 */
class DigestInputTest extends \WP_UnitTestCase {

	public function test_short_and_medium_bodies() {
		$this->assertSame( PipelineKit::words( 150 ), Text_Extractor::digest_body( PipelineKit::words( 150 ), array() ) );
		$text = 'HEAD ' . PipelineKit::words( 1500 ) . ' TAIL';
		$body = Text_Extractor::digest_body( $text, array() );
		$this->assertStringStartsWith( 'HEAD ', $body );
		$this->assertStringEndsWith( ' TAIL', $body );
		$this->assertStringContainsString( ' [...] ', $body );
		$this->assertCount( 900 + 1 + 150, Text_Extractor::words( $body ) );
	}

	public function test_long_post_samples_each_h2() {
		Block_Index::reset();
		$p    = get_post( PipelineKit::post( PipelineKit::long_post() ) );
		$ix   = Block_Index::build( $p );
		$text = Text_Extractor::post_text( $p );
		$this->assertGreaterThan( 3000, count( Text_Extractor::words( $text ) ) );
		$body = Text_Extractor::digest_body( $text, Block_Index::headings( $ix ) );
		$this->assertStringContainsString( "Section number 6\nStart6 widget", $body, 'middle H2 with its first words' );
		$this->assertStringContainsString( 'Section number 10', $body );
		$this->assertLessThan( 1400, count( Text_Extractor::words( $body ) ) );
	}

	public function test_cjk_counted_per_character() {
		$this->assertCount( 7, Text_Extractor::words( 'ウィジェット abc' ) );
	}
}
