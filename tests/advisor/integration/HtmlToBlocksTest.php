<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Pipeline\Html_To_Blocks;

/**
 * Converter: allow-list, href stripping, attribute inheritance, round trip (needs WordPress block
 * parser, so it lives in the integration suite).
 *
 * @covers-req PIP-112
 * @covers-req TST-029
 */
class HtmlToBlocksTest extends \WP_UnitTestCase {

	public function tear_down() {
		remove_all_filters( 'bbai_allowed_generated_html' );
		parent::tear_down();
	}

	private function roundtrip( $markup ) {
		$parsed = parse_blocks( $markup );
		foreach ( $parsed as $b ) {
			$this->assertFalse( null === $b['blockName'] && '' !== trim( $b['innerHTML'] ), 'no freeform: ' . $markup );
		}
		$this->assertSame( $markup, serialize_blocks( $parsed ) );
		return $parsed;
	}

	public function test_every_allowed_tag_combination_converts_and_round_trips() {
		$cases = array(
			'<p>Plain <strong>bold</strong> and <em>soft</em> text<br>next line.</p>' => array( 'core/paragraph' ),
			'<h2>Two</h2><h3>Three</h3><h4>Four</h4>'                                  => array( 'core/heading', 'core/heading', 'core/heading' ),
			'<ul><li>One</li><li>Two <a data-link="L1">care guide here</a></li></ul>'  => array( 'core/list' ),
			'<ol><li>First</li><li>Second</li></ol>'                                   => array( 'core/list' ),
			'<blockquote><p>Quoted words.</p></blockquote>'                            => array( 'core/quote' ),
			'<table><thead><tr><th>A</th></tr></thead><tbody><tr><td>1</td></tr></tbody></table>' => array( 'core/table' ),
			'Loose text with <em>inline</em> words.'                                   => array( 'core/paragraph' ),
			'<p>Para</p><ul><li>x</li></ul><blockquote>Loose quote</blockquote>'       => array( 'core/paragraph', 'core/list', 'core/quote' ),
		);
		foreach ( $cases as $html => $names ) {
			$r = Html_To_Blocks::convert( $html );
			$this->assertIsArray( $r, $html );
			$this->assertSame( $names, array_column( $r['blocks'], 'blockName' ), $html );
			$parsed = $this->roundtrip( $r['markup'] );
			$this->assertSame( $names, array_values( array_filter( array_column( $parsed, 'blockName' ) ) ) );
		}
		$h = Html_To_Blocks::convert( '<h3>Three</h3>' );
		$this->assertSame( 3, $h['blocks'][0]['attrs']['level'] );
		$l = Html_To_Blocks::convert( '<ol><li>a</li><li>b</li></ol>' );
		$this->assertTrue( $l['blocks'][0]['attrs']['ordered'] );
		$this->assertSame( array( 'core/list-item', 'core/list-item' ), array_column( $l['blocks'][0]['innerBlocks'], 'blockName' ) );
	}

	public function test_href_stripped_silently() {
		$r = Html_To_Blocks::convert( '<p>See <a href="https://spam.example.test/" data-link="L2">the care guide</a>.</p>' );
		$this->assertIsArray( $r );
		$this->assertSame( array( 'href' ), $r['stripped'] );
		$this->assertStringNotContainsString( 'href', $r['markup'] );
		$this->assertStringContainsString( 'data-link="L2"', $r['markup'] );
	}

	public function test_disallowed_markup_is_an_error() {
		foreach ( array(
			'<p>x</p><script>alert(1)</script>',
			'<svg><circle/></svg>',
			'<iframe src="https://example.test/"></iframe>',
			'<p onclick="x()">click</p>',
			'<p class="big">styled</p>',
			'<p>a</p><!-- wp:html --><div>x</div><!-- /wp:html -->',
			'<img src="https://example.test/a.png">',
			'<p>[[KEEP:1 block=core/image]]</p>',
			'<a data-link="javascript:x">bad id</a>',
		) as $html ) {
			$r = Html_To_Blocks::convert( $html );
			$this->assertInstanceOf( \WP_Error::class, $r, $html );
			$this->assertSame( 'bbai_disallowed_markup', $r->get_error_code() );
			$this->assertNotEmpty( $r->get_error_data()['stripped'] );
		}
		$this->assertInstanceOf( \WP_Error::class, Html_To_Blocks::convert( '<p>open <strong>bold</p>' ) );
		$this->assertInstanceOf( \WP_Error::class, Html_To_Blocks::convert( '   ' ) );
		$this->assertInstanceOf( \WP_Error::class, Html_To_Blocks::convert( '<h2>Heading</h2>', null, array( 'h2' ) ) );
	}

	public function test_attributes_inherited_on_same_name_replace_only() {
		$r = Html_To_Blocks::convert(
			'<p>New text</p>',
			array(
				'name'  => 'core/paragraph',
				'attrs' => array(
					'align'     => 'center',
					'anchor'    => 'intro',
					'className' => 'lead',
					'style'     => array( 'x' => 1 ),
				),
			)
		);
		$this->assertSame( array( 'align' => 'center', 'anchor' => 'intro', 'className' => 'lead' ), $r['blocks'][0]['attrs'] );
		$this->assertStringContainsString( 'id="intro"', $r['markup'] );
		$this->assertStringContainsString( 'lead has-text-align-center', $r['markup'] );
		$this->roundtrip( $r['markup'] );
		$other = Html_To_Blocks::convert( '<h2>New</h2>', array( 'name' => 'core/paragraph', 'attrs' => array( 'className' => 'lead' ) ) );
		$this->assertSame( array(), $other['blocks'][0]['attrs'] );
	}

	public function test_filter_may_only_remove_tags() {
		add_filter(
			'bbai_allowed_generated_html',
			function ( $a ) {
				unset( $a['table'] );
				$a['script'] = array();
				return $a;
			}
		);
		$allowed = Html_To_Blocks::allowed();
		$this->assertArrayNotHasKey( 'table', $allowed );
		$this->assertArrayNotHasKey( 'script', $allowed );
		$this->assertInstanceOf( \WP_Error::class, Html_To_Blocks::convert( '<table><tr><td>1</td></tr></table>' ) );
	}
}
