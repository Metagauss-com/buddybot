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

	/**
	 * WP-21f (owner D-180): the public name has no "Chat Agent", there is no `chatbot` tag, nothing describes a chatbot as a
	 * current feature, and the name sits beside the approval and drafts promise.
	 */
	public function test_public_name_and_tags_follow_the_rule() {
		$this->assertSame( 'BuddyBot AI - SEO Content Automation', $this->header( 'Plugin Name' ) );
		$this->assertStringNotContainsStringIgnoringCase( 'chat agent', $this->header( 'Plugin Name' ) );
		$this->assertSame( 1, preg_match( '/^=== (.+) ===/m', $this->readme(), $t ) );
		$this->assertStringNotContainsStringIgnoringCase( 'chat agent', $t[1] );
		$this->assertSame( 1, preg_match( '/^Tags:\s*(.+)$/mi', $this->readme(), $m ) );
		$tags = array_map( 'strtolower', array_map( 'trim', explode( ',', $m[1] ) ) );
		$this->assertLessThanOrEqual( 5, count( $tags ) );
		$this->assertNotContains( 'chatbot', $tags );
		$this->assertContains( 'openai', $tags );
	}

	public function test_short_description_and_first_paragraph_promise_approval_and_drafts() {
		$this->assertSame( 1, preg_match( '/^License URI:.*\R\R(.+)$/mi', $this->readme(), $s ) );
		$short = trim( $s[1] );
		$this->assertLessThanOrEqual( 150, strlen( $short ), 'wordpress.org truncates the short description at 150 characters' );
		$this->assertMatchesRegularExpression( '/without admin approval/i', $short );
		$this->assertMatchesRegularExpression( '/drafts/i', $short );
		$first = $this->section( 'Description' );
		$this->assertMatchesRegularExpression( '/without an administrator\'s approval/i', $first );
		$this->assertMatchesRegularExpression( '/always saved as drafts/i', $first );
		$this->assertStringNotContainsStringIgnoringCase( 'chatbot', $short );
	}

	public function test_chatbot_is_only_described_as_gone() {
		$desc = $this->section( 'Description' );
		$this->assertSame( 1, preg_match( '/^= BuddyBot 2\.0 and the earlier chatbot =\R(.+)\z/ms', $desc, $m ) );
		$this->assertStringContainsString( 'The chatbot is gone.', $m[1] );
		$current = str_replace( $m[0], '', $desc );
		$current = preg_replace( '/^\*\*Major change in 2\.0:\*\*.*$/m', '', $current );
		$this->assertDoesNotMatchRegularExpression( '/chat ?bot|chat agent|chat assistant/i', $current, 'the Description lists no chatbot as a feature' );
	}

	public function test_description_opens_with_the_major_change_line() {
		$first = $this->section( 'Description' );
		$this->assertStringContainsString( 'BuddyBot 2.0 replaces the chatbot with an AI content advisor. Shortcodes and the chat block stop working. Back up your site and read the announcement before updating.', $first );
		$this->assertSame( 0, strpos( $first, '**Major change in 2.0:**' ) );
	}

	public function test_upgrade_notice_names_the_major_change() {
		$this->assertStringContainsString( 'Major change: 2.0 replaces the chatbot with an AI content advisor. Shortcodes and the chat block stop working. Back up and read the announcement before updating.', $this->section( 'Upgrade Notice' ) );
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
