<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/RealTablesTestCase.php';

use BuddyBot\Advisor\Authoring\DisclosureFilter;
use BuddyBot\Advisor\Authoring\DisclosureMeta;
use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Options;

/**
 * Front-end AI note (WP-16a).
 *
 * @covers-req SUG-131
 * @covers-req TST-041
 */
class DisclosureFilterTest extends RealTablesTestCase {

	public function set_up() {
		parent::set_up();
		$this->assertTrue( Migrator::ensure() );
	}

	private $queries = array();

	public function capture( $q ) {
		$this->queries[] = $q;
		return $q;
	}

	public function tear_down() {
		remove_all_filters( 'the_content' );
		remove_all_filters( 'bbai_disclosure_text' );
		delete_option( Options::SETTINGS );
		wp_cache_delete( 'alloptions', 'options' );
		Bootstrap::reset_for_tests();
		Bootstrap::run( 'front' );
		parent::tear_down();
	}

	private function enable( array $more = array() ) {
		update_option( Options::SETTINGS, $more + array( Options::SET_DISCLOSURE_ENABLED => true ), true );
		wp_cache_delete( 'alloptions', 'options' );
		wp_load_alloptions();
	}

	public function test_off_registers_nothing_and_runs_no_query() {
		Bootstrap::reset_for_tests();
		remove_all_filters( 'the_content' );
		wp_load_alloptions();
		add_filter( 'query', array( $this, 'capture' ) );
		Bootstrap::run( 'front' );
		remove_filter( 'query', array( $this, 'capture' ) );
		$this->assertFalse( has_filter( 'the_content', array( DisclosureFilter::class, 'filter' ) ) );
		$this->assertSame( array(), $this->queries );
		$this->assertFalse( DisclosureFilter::register() );
	}

	private function view( $pid ) {
		$this->go_to( get_permalink( $pid ) );
		$out = '';
		while ( have_posts() ) {
			the_post();
			$out = apply_filters( 'the_content', get_post()->post_content );
		}
		return $out;
	}

	public function test_on_one_note_on_singular_main_query_only_and_scope() {
		$this->enable();
		$this->assertTrue( DisclosureFilter::register() );
		$new    = self::factory()->post->create( array( 'post_content' => 'Body' ) );
		$edited = self::factory()->post->create( array( 'post_content' => 'Body' ) );
		$plain  = self::factory()->post->create( array( 'post_content' => 'Body' ) );
		DisclosureMeta::record( $new, array( 'type' => 'new_post' ) );
		DisclosureMeta::record( $edited, array( 'type' => 'edit_existing' ) );

		$out = $this->view( $new );
		$this->assertSame( 1, substr_count( $out, 'class="bbai-disclosure"' ) );
		$this->assertStringContainsString( 'drafted with AI assistance', $out );
		$this->assertStringNotContainsString( 'bbai-disclosure', $this->view( $edited ) );
		$this->assertStringNotContainsString( 'bbai-disclosure', $this->view( $plain ) );
		$this->go_to( home_url( '/' ) );
		$this->assertStringNotContainsString( 'bbai-disclosure', apply_filters( 'the_content', 'Body' ) );

		$this->enable( array( Options::SET_DISCLOSURE_SCOPE => 'new_and_edited' ) );
		$this->assertStringContainsString( 'bbai-disclosure', $this->view( $edited ) );

		add_filter( 'bbai_disclosure_text', static fn() => '<a href="x">AI</a>' );
		$out = $this->view( $new );
		$this->assertStringContainsString( '&lt;a href=&quot;x&quot;&gt;AI&lt;/a&gt;', $out );
		$this->assertStringNotContainsString( '<a ', $out );
	}
}
