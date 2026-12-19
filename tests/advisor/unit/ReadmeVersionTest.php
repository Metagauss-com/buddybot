<?php
namespace BuddyBot\Advisor\Tests\Unit;

use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * WP-20d: readme and version are consistent for the release (Release Finalization).
 *
 * @covers-req TST-130
 */
class ReadmeVersionTest extends TestCase {

	private $root;

	public function set_up() {
		parent::set_up();
		$this->root = dirname( __DIR__, 3 );
	}

	private function readme() {
		return (string) file_get_contents( $this->root . '/readme.txt' );
	}

	private function header( $key ) {
		$this->assertSame( 1, preg_match( '/^[ \t\/*#@]*' . preg_quote( $key, '/' ) . ':\s*(.+)$/mi', (string) file_get_contents( $this->root . '/buddybot.php' ), $m ), $key );
		return trim( $m[1] );
	}

	private function section( $name ) {
		$this->assertSame( 1, preg_match( '/^== ' . preg_quote( $name, '/' ) . ' ==\s*$(.*?)(?=^== |\z)/ms', $this->readme(), $m ), $name );
		return trim( $m[1] );
	}

	public function test_readme_title_equals_plugin_name_header() {
		$this->assertSame( 1, preg_match( '/^=== (.+) ===/m', $this->readme(), $m ) );
		$this->assertSame( $this->header( 'Plugin Name' ), trim( $m[1] ) );
	}

	public function test_stable_tag_header_version_and_constant_agree() {
		$this->assertSame( 1, preg_match( '/^Stable tag:\s*(\S+)/mi', $this->readme(), $m ) );
		$this->assertSame( $this->header( 'Version' ), $m[1] );
		$this->assertSame( \BuddyBot\Advisor\Bootstrap::VERSION, $m[1] );
		$pkg = json_decode( (string) file_get_contents( $this->root . '/app/Advisor/assets/package.json' ), true );
		$this->assertSame( $m[1], $pkg['version'] );
	}

	public function test_requirements_match_the_header() {
		$this->assertSame( 1, preg_match( '/^Requires PHP:\s*(\S+)/mi', $this->readme(), $p ) );
		$this->assertSame( $this->header( 'Requires PHP' ), $p[1] );
		$this->assertSame( 1, preg_match( '/^Requires at least:\s*(\S+)/mi', $this->readme(), $w ) );
		$this->assertSame( $this->header( 'Requires at least' ), $w[1] );
	}

	public function test_short_description_is_at_most_150_characters() {
		$this->assertSame( 1, preg_match( '/^License URI:[^\r\n]*\R\R([^\r\n]+)\R\R== Description ==/m', $this->readme(), $m ) );
		$short = trim( $m[1] );
		$this->assertLessThanOrEqual( 150, strlen( $short ), $short );
		$this->assertStringNotContainsString( "\n", $short );
	}

	public function test_upgrade_notice_is_under_300_characters() {
		$this->assertSame( 1, preg_match( '/^= 2\.0\.0 =\R(.+?)(?=\R\R|\z)/ms', $this->section( 'Upgrade Notice' ), $m ) );
		$this->assertLessThan( 300, strlen( trim( $m[1] ) ) );
	}

	public function test_changelog_has_the_release_entry_and_no_prices_or_trial() {
		$this->assertStringContainsString( '= 2.0.0 =', $this->section( 'Changelog' ) );
		$this->assertDoesNotMatchRegularExpression( '/[$€£]\s?\d|\btrial\b|\brefund|\bdiscount/i', preg_replace( '/<!--.*?-->/s', '', $this->readme() ) );
	}

	public function test_readme_follows_the_style_sheet() {
		$body = preg_replace( '/<!--.*?-->/s', '', $this->readme() );
		$this->assertStringNotContainsString( "\xE2\x80\x94", $body, 'no em dashes' );
		$this->assertStringNotContainsString( '!', $body, 'no exclamation marks' );
		$this->assertDoesNotMatchRegularExpression( '/\bwe\b|\bour\b/i', $this->section( 'Description' ) . $this->section( 'Frequently Asked Questions' ) );
	}

	public function test_old_readme_keyphrases_are_kept() {
		$readme = strtolower( $this->readme() );
		foreach ( array( 'openai assistants', 'ai chatbot', 'ai assistant', 'chat agent', 'openai', 'support', 'faqs', 'shortcode', 'wordpress', 'buddybot' ) as $phrase ) {
			$this->assertStringContainsString( $phrase, $readme, $phrase );
		}
		$this->assertSame( 1, preg_match( '/^Tags:\s*(.+)$/mi', $this->readme(), $m ) );
		$tags = array_map( 'trim', explode( ',', $m[1] ) );
		$this->assertLessThanOrEqual( 5, count( $tags ) );
		foreach ( array( 'AI', 'chatbot', 'OpenAI', 'AI assistant' ) as $tag ) {
			$this->assertContains( $tag, $tags );
		}
	}

	public function test_no_old_version_and_no_force_plan_in_release_files() {
		foreach ( array( 'buddybot.php', 'readme.txt' ) as $file ) {
			$text = (string) file_get_contents( $this->root . '/' . $file );
			if ( 'readme.txt' !== $file ) {
				$this->assertStringNotContainsString( '1.6.5', $text, $file );
			}
			$this->assertDoesNotMatchRegularExpression( "/BBAI_FORCE_PLAN'? *,/", $text, $file );
		}
	}
}
