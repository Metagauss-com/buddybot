<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Support\UrlNormalizer;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

class UrlNormalizerTest extends TestCase {

	private function n( $structure = '/%postname%/', $lang = false ) {
		return new UrlNormalizer( 'https://example.com', $structure, array(), $lang );
	}

	public function vectors() {
		return array(
			'non-http rejected'      => array( 'ftp://example.com/a/', 'invalid', '' ),
			'mailto rejected'        => array( 'mailto:a@example.com', 'invalid', '' ),
			'garbage rejected'       => array( 'not a url', 'invalid', '' ),
			'case and www to home'   => array( 'HTTP://WWW.Example.com/Foo/', 'ok', 'https://example.com/Foo/' ),
			'foreign host'           => array( 'https://other.org/a/', 'foreign', '' ),
			'subdomain is foreign'   => array( 'https://blog.example.com/a/', 'foreign', '' ),
			'default port+fragment'  => array( 'https://example.com:443/a/#top', 'ok', 'https://example.com/a/' ),
			'http default port'      => array( 'http://example.com:80/a/', 'ok', 'https://example.com/a/' ),
			'percent unreserved'     => array( 'https://example.com/%7Euser/%41b%2d/', 'ok', 'https://example.com/~user/Ab-/' ),
			'percent upper hex'      => array( 'https://example.com/a%2fb%c3%a9/', 'ok', 'https://example.com/a%2Fb%C3%A9/' ),
			'utm_source removed'     => array( 'https://example.com/a/?utm_source=x&utm_medium=y', 'ok', 'https://example.com/a/' ),
			'all tracking removed'   => array( 'https://example.com/a/?gclid=1&fbclid=2&msclkid=3&mc_cid=4&mc_eid=5&ref=6&_ga=7&_gl=8', 'ok', 'https://example.com/a/' ),
			'other args dropped'     => array( 'https://example.com/a/?foo=1&bar=2', 'ok', 'https://example.com/a/' ),
			'p kept'                 => array( 'https://example.com/?p=12', 'ok', 'https://example.com/?p=12' ),
			'args sorted'            => array( 'https://example.com/?page_id=5&attachment_id=3&p=1', 'ok', 'https://example.com/?attachment_id=3&p=1&page_id=5' ),
			'lang dropped by default' => array( 'https://example.com/a/?lang=de', 'ok', 'https://example.com/a/' ),
			'slash added'            => array( 'https://example.com/foo', 'ok', 'https://example.com/foo/' ),
			'file no slash'          => array( 'https://example.com/files/report.pdf/', 'ok', 'https://example.com/files/report.pdf' ),
			'root'                   => array( 'https://example.com', 'ok', 'https://example.com/' ),
		);
	}

	/**
	 * @dataProvider vectors
	 * @covers-req DAT-080
	 */
	public function test_vectors( $raw, $status, $url ) {
		$r = $this->n()->normalise( $raw );
		$this->assertSame( $status, $r['status'] );
		$this->assertSame( $url, $r['url'] );
		$this->assertSame( '' === $url ? '' : sha1( $url ), $r['hash'] );
	}

	public function test_lang_kept_in_lang_param_mode() {
		$r = $this->n( '/%postname%/', true )->normalise( 'https://example.com/a/?lang=de&utm_campaign=z' );
		$this->assertSame( 'https://example.com/a/?lang=de', $r['url'] );
	}

	public function test_no_trailing_slash_structure() {
		$r = $this->n( '/%year%/%postname%' )->normalise( 'https://example.com/2026/foo/' );
		$this->assertSame( 'https://example.com/2026/foo', $r['url'] );
		$this->assertSame( 'https://example.com/', $this->n( '/%postname%' )->normalise( 'https://example.com/' )['url'] );
	}

	public function test_index_php_prefix_stripped() {
		$n = $this->n( '/index.php/%postname%/' );
		$this->assertSame( 'https://example.com/foo/', $n->normalise( 'https://example.com/index.php/foo' )['url'] );
		$this->assertSame( 'https://example.com/index.php/foo/', $this->n()->normalise( 'https://example.com/index.php/foo' )['url'] );
	}

	/**
	 * @covers-req DAT-081
	 */
	public function test_slash_variants_share_hash() {
		$n = $this->n();
		$this->assertSame( $n->normalise( 'https://example.com/foo' )['hash'], $n->normalise( 'http://www.example.com/foo/?utm_x=1#a' )['hash'] );
		$m = $this->n( '/%postname%' );
		$this->assertSame( $m->normalise( 'https://example.com/foo' )['hash'], $m->normalise( 'https://example.com/foo/' )['hash'] );
	}

	public function test_custom_tracking_list() {
		$n = new UrlNormalizer( 'https://example.com', '/%postname%/', array( 'x_*' ), false );
		$this->assertSame( 'https://example.com/?p=1', $n->normalise( 'https://example.com/?x_a=1&p=1' )['url'] );
	}

	public function test_non_default_port_kept() {
		$this->assertSame( 'https://example.com:8443/a/', $this->n()->normalise( 'https://example.com:8443/a' )['url'] );
	}
}
