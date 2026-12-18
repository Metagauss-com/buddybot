<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Pipeline\Fingerprinter;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * @covers-req DAT-062
 * @covers-req DAT-063
 * @covers-req DAT-064
 */
class FingerprinterTest extends TestCase {

	public function test_known_sha1_values() {
		$fp = Fingerprinter::for_item( array( 'action' => 'new_post', 'target_post_id' => 0, 'primary_query' => 'Blue Widgets, sizes!', 'working_title' => 'Blue widget sizes' ), 'en' );
		$this->assertSame( sha1( 'new_post|q:blue widget size|new_article|blue widget size' ), $fp['fp_exact'] );
		$this->assertSame( sha1( 'blue size widget' ), $fp['fp_topic'] );
		$this->assertSame( 'new_post', $fp['type'] );
		$this->assertSame( 'en|blue widget size', $fp['tokens'] );

		$e = Fingerprinter::for_item( array( 'action' => 'edit', 'target_post_id' => 7, 'primary_query' => 'widget', 'change_kind' => 'add_faq' ), '' );
		$this->assertSame( sha1( 'edit_existing|post:7|add_faq|widget' ), $e['fp_exact'] );
		$this->assertSame( 'title_meta', Fingerprinter::change_kind_for( array( 'action' => 'meta_only' ) ) );
		$this->assertSame( 'merge_into', Fingerprinter::change_kind_for( array( 'action' => 'merge' ) ) );
		$this->assertSame( 'other', Fingerprinter::change_kind_for( array( 'action' => 'edit', 'change_kind' => 'bogus' ) ) );
	}

	public function test_normalisation_and_max_tokens() {
		$a = Fingerprinter::for_item( array( 'action' => 'new_post', 'primary_query' => 'ｗｉｄｇｅｔ sizes' ), 'en' );
		$b = Fingerprinter::for_item( array( 'action' => 'new_post', 'primary_query' => 'widget size' ), 'en' );
		$this->assertSame( $b['fp_topic'], $a['fp_topic'], 'NFKC + stem' );
		$de = Fingerprinter::for_item( array( 'action' => 'new_post', 'primary_query' => 'Die Größen der Widgets' ), 'de' );
		$this->assertSame( sha1( 'der die größen widgets' ), $de['fp_topic'], 'no stop words or stem for de' );
		$long = Fingerprinter::for_item( array( 'action' => 'new_post', 'primary_query' => 'alpha bravo charlie delta echo foxtrot golf hotel india juliet' ), 'en' );
		$this->assertSame( sha1( 'alpha bravo charlie delta echo foxtrot golf hotel' ), $long['fp_topic'] );
	}

	public function test_simhash_stable_and_hamming() {
		$h = Fingerprinter::simhash( 'How to choose blue widget sizes for small rooms' );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{16}$/', $h );
		$this->assertSame( $h, Fingerprinter::simhash( 'HOW to choose blue widget sizes, for small rooms!' ) );
		$this->assertSame( 0, Fingerprinter::hamming( $h, $h ) );
		$this->assertSame( 64, Fingerprinter::hamming( '0000000000000000', 'ffffffffffffffff' ) );
		$this->assertSame( 1, Fingerprinter::hamming( '0000000000000000', '0000000000000001' ) );
		$this->assertSame( 64, Fingerprinter::hamming( 'x', $h ) );
		$near = Fingerprinter::simhash( 'How to choose blue widget sizes for small room' );
		$far  = Fingerprinter::simhash( 'Espresso ratio guide for beginners at home' );
		$this->assertLessThan( Fingerprinter::hamming( $h, $far ), Fingerprinter::hamming( $h, $near ) );
	}

	public function test_tokens_pack_roundtrip() {
		$p = Fingerprinter::pack_tokens( 'de', array( 'größe', 'widget' ) );
		$this->assertSame( array( 'lang' => 'de', 'tokens' => array( 'größe', 'widget' ) ), Fingerprinter::unpack_tokens( $p ) );
		$this->assertLessThanOrEqual( 255, strlen( Fingerprinter::pack_tokens( 'en', array_fill( 0, 100, 'abcdefgh' ) ) ) );
	}
}
