<?php
namespace DPWAP\AIAdvisor\Tests\Unit;

use DPWAP\DevTools\ChangedLinesGate;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

require_once dirname( __DIR__, 3 ) . '/bin/lib/ChangedLinesGate.php';

class ChangedLinesGateTest extends TestCase {

	private function fixture( $name ) {
		return file_get_contents( dirname( __DIR__ ) . '/fixtures/gate/' . $name );
	}

	private function phpcs_findings() {
		return ChangedLinesGate::normalise_phpcs( json_decode( $this->fixture( 'phpcs.json' ), true ) );
	}

	protected function set_up() {
		parent::set_up();
		putenv( 'DPWAP_PLUGIN_ROOT=/plugin' );
	}

	protected function tear_down() {
		putenv( 'DPWAP_PLUGIN_ROOT' );
		parent::tear_down();
	}

	public function test_parse_diff_added_lines() {
		$d = ChangedLinesGate::parse_diff( $this->fixture( 'sample.diff' ) );
		$this->assertSame( array( 10, 11, 12 ), array_keys( $d['app/Sample.php']['lines'] ) );
		$this->assertFalse( $d['app/Sample.php']['all'] );
	}

	public function test_parse_diff_pure_deletion_has_no_lines() {
		$d = ChangedLinesGate::parse_diff( $this->fixture( 'sample.diff' ) );
		$this->assertArrayNotHasKey( 32, $d['app/Sample.php']['lines'] );
		$this->assertArrayNotHasKey( 'app/Removed.php', $d );
	}

	public function test_new_file_is_fully_changed() {
		$d = ChangedLinesGate::parse_diff( $this->fixture( 'sample.diff' ) );
		$this->assertTrue( $d['app/Fresh.php']['all'] );
	}

	public function test_finding_on_changed_line_is_new() {
		$d   = ChangedLinesGate::parse_diff( $this->fixture( 'sample.diff' ) );
		$new = ChangedLinesGate::intersect( $this->phpcs_findings(), $d );
		$this->assertContains( 11, array_column( $new, 'line' ) );
		$this->assertContains( 'app/Fresh.php', array_column( $new, 'file' ) );
		$this->assertCount( 2, $new );
	}

	public function test_finding_on_untouched_line_is_ignored() {
		$d   = ChangedLinesGate::parse_diff( $this->fixture( 'sample.diff' ) );
		$new = ChangedLinesGate::intersect( $this->phpcs_findings(), $d );
		$this->assertNotContains( 40, array_column( $new, 'line' ) );
	}

	public function test_finding_in_untouched_file_is_ignored() {
		$d   = ChangedLinesGate::parse_diff( $this->fixture( 'sample.diff' ) );
		$new = ChangedLinesGate::intersect( $this->phpcs_findings(), $d );
		$this->assertNotContains( 'app/Untouched.php', array_column( $new, 'file' ) );
	}

	public function test_security_classification() {
		$this->assertTrue( ChangedLinesGate::is_security_relevant( array( 'source' => 'WordPress.Security.EscapeOutput.OutputNotEscaped' ) ) );
		$this->assertTrue( ChangedLinesGate::is_security_relevant( array( 'source' => 'WordPress.DB.PreparedSQL.NotPrepared' ) ) );
		$this->assertTrue( ChangedLinesGate::is_security_relevant( array( 'source' => 'Squiz.PHP.Eval.Discouraged' ) ) );
		$this->assertFalse( ChangedLinesGate::is_security_relevant( array( 'source' => 'WordPress.PHP.YodaConditions.NotYoda' ) ) );
	}

	public function test_plugin_check_normaliser() {
		$f = ChangedLinesGate::normalise_plugin_check( $this->fixture( 'plugin-check.txt' ) );
		$this->assertCount( 3, $f );
		$this->assertSame( 'plugin-check', $f[0]['tool'] );
		$this->assertSame( 'app/Sample.php', $f[0]['file'] );
		$this->assertSame( 12, $f[0]['line'] );
		$this->assertSame( 'PluginCheck.CodeAnalysis.Example', $f[0]['source'] );
		$d   = ChangedLinesGate::parse_diff( $this->fixture( 'sample.diff' ) );
		$new = ChangedLinesGate::intersect( $f, $d );
		$this->assertCount( 1, $new );
	}

	public function test_plugin_check_real_output_paths() {
		$raw = "FILE: /srv/site/wp-content/plugins/app/AIAdvisor/Loader.php\n[{\"line\":56,\"column\":19,\"type\":\"WARNING\",\"code\":\"WordPress.Security.NonceVerification.Missing\",\"message\":\"m\",\"docs\":\"\"}]\n"
			. "FILE: /srv/site/wp-content/plugins/bb-pc-head/app/AIAdvisor/Uninstaller.php\n[{\"line\":3,\"column\":1,\"type\":\"ERROR\",\"code\":\"X.Y\",\"message\":\"m\",\"docs\":\"\"}]\n"
			. "FILE: buddybot.php\n[{\"line\":7,\"column\":1,\"type\":\"ERROR\",\"code\":\"X.Z\",\"message\":\"m\",\"docs\":\"\"}]\n";
		$f   = ChangedLinesGate::normalise_plugin_check( $raw );
		$this->assertSame( array( 'app/AIAdvisor/Loader.php', 'app/AIAdvisor/Uninstaller.php', 'buddybot.php' ), array_column( $f, 'file' ) );
	}

	public function test_temp_copy_text_domain_artifact_is_ignored_exactly() {
		$raw = "FILE: buddybot.php\n[{\"line\":0,\"column\":0,\"type\":\"WARNING\",\"code\":\"textdomain_mismatch\",\"message\":\"The \\\"Text Domain\\\" header in the plugin file does not match the slug. Found \\\"buddybot-ai-custom-ai-assistant-and-chat-agent\\\", expected \\\"bb-pc-head\\\".\",\"docs\":\"\"}]\n"
			. "FILE: app/AIAdvisor/Loader.php\n[{\"line\":5,\"column\":1,\"type\":\"ERROR\",\"code\":\"WordPress.WP.I18n.TextDomainMismatch\",\"message\":\"Mismatched text domain. Expected 'bb-pc-head' but got 'x'.\",\"docs\":\"\"}]\n"
			. "FILE: readme.txt\n[{\"line\":0,\"column\":0,\"type\":\"WARNING\",\"code\":\"textdomain_mismatch\",\"message\":\"expected \\\"other\\\"\",\"docs\":\"\"}]\n";
		$f   = ChangedLinesGate::normalise_plugin_check( $raw );
		$this->assertSame( array( 'readme.txt' ), array_column( $f, 'file' ) );
	}
}
