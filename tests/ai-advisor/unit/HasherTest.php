<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Support\Hasher;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

class HasherTest extends TestCase {

	public function normalise_vectors() {
		return array(
			'crlf'           => array( "a\r\nb", "a\nb" ),
			'cr'             => array( "a\rb", "a\nb" ),
			'trailing space' => array( "a  \nb\t\n c", "a\nb\n c" ),
			'three newlines' => array( "a\n\n\nb", "a\n\nb" ),
			'many newlines'  => array( "a\n\n\n\n\n\nb", "a\n\nb" ),
			'blank lines ws' => array( "a\n  \n \n\nb", "a\n\nb" ),
			'trim'           => array( "\n\n  a b  \n\n", 'a b' ),
			'two kept'       => array( "a\n\nb", "a\n\nb" ),
		);
	}

	/**
	 * @dataProvider normalise_vectors
	 * @covers-req DAT-030
	 */
	public function test_normalise_content( $in, $out ) {
		$this->assertSame( $out, Hasher::normalise_content( $in ) );
	}

	public function test_hash_widths() {
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{40}$/', Hasher::sha1( 'x' ) );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', Hasher::sha256( 'x' ) );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', Hasher::content_hash( 't', 'c' ) );
		$this->assertSame( sha1( 'https://example.org/a/' ), Hasher::url_hash( 'https://example.org/a/' ) );
	}

	public function test_content_hash_stable_across_line_endings() {
		$lf   = Hasher::content_hash( 'Title', "<p>One</p>\n\n\n<p>Two</p>  \n" );
		$crlf = Hasher::content_hash( 'Title', "<p>One</p>\r\n\r\n\r\n<p>Two</p>\r\n" );
		$this->assertSame( $lf, $crlf );
		$this->assertNotSame( $lf, Hasher::content_hash( 'Title 2', "<p>One</p>\n\n<p>Two</p>" ) );
		$this->assertSame( hash( 'sha256', "Title\n<p>One</p>\n\n<p>Two</p>" ), $lf );
	}

	public function test_uuid4_format() {
		$a = Hasher::uuid4();
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $a );
		$this->assertNotSame( $a, Hasher::uuid4() );
	}
}
