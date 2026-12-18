<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Support\Tokenizer;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * @covers-req DAT-063
 * @covers-req GOO-093
 */
class TokenizerTest extends TestCase {

	public function test_stopwords_punctuation_and_case() {
		$this->assertSame( array( 'best', 'widget', 'pric' ), Tokenizer::tokens( 'The BEST widget, for pricing!' ) );
	}

	public function test_stemming_samples() {
		$this->assertSame( 'widget', Tokenizer::stem( 'widgets' ) );
		$this->assertSame( 'category', Tokenizer::stem( 'categories' ) );
		$this->assertSame( 'class', Tokenizer::stem( 'classes' ) );
		$this->assertSame( 'install', Tokenizer::stem( 'installed' ) );
		$this->assertSame( 'build', Tokenizer::stem( 'building' ) );
		$this->assertSame( 'glass', Tokenizer::stem( 'glass' ) );
		$this->assertSame( 'status', Tokenizer::stem( 'status' ) );
		$this->assertSame( 'gas', Tokenizer::stem( 'gas' ) );
		$this->assertSame( 'h2o', Tokenizer::stem( 'h2o' ) );
	}

	public function test_other_language_not_stemmed_and_no_stopwords() {
		$this->assertSame( array( 'the', 'widgets' ), Tokenizer::tokens( 'the widgets', 'de' ) );
	}

	public function test_nfkc_when_available() {
		if ( ! class_exists( '\Normalizer' ) ) {
			$this->markTestSkipped( 'intl missing' );
		}
		// Full-width letters fold to ASCII under NFKC.
		$this->assertSame( array( 'widget' ), Tokenizer::tokens( "\u{FF57}\u{FF49}\u{FF44}\u{FF47}\u{FF45}\u{FF54}" ) );
	}

	public function test_deterministic_and_unique() {
		$a = Tokenizer::tokens( 'widget widgets Widget pricing guide' );
		$this->assertSame( $a, Tokenizer::tokens( 'widget widgets Widget pricing guide' ) );
		$this->assertSame( array( 'widget', 'pric', 'guide' ), $a );
	}

	public function test_overlap_and_jaccard() {
		$this->assertSame( 0.5, Tokenizer::overlap( array( 'a', 'b' ), array( 'b', 'c' ) ) );
		$this->assertSame( 0.0, Tokenizer::overlap( array(), array( 'b' ) ) );
		$this->assertEqualsWithDelta( 1 / 3, Tokenizer::jaccard( array( 'a', 'b' ), array( 'b', 'c' ) ), 1e-9 );
		$this->assertSame( 0.0, Tokenizer::jaccard( array(), array() ) );
	}
}
