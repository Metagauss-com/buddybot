<?php
namespace BuddyBot\Advisor\Tests\Unit;

use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * WP-20b: the strip rule and the free-zip scan work on fixture trees (TST-081, TST-082, LIC-038).
 * The real tree is covered by bin/check-free-build.sh and the harness step `free`.
 *
 * @covers-req LIC-036
 * @covers-req LIC-038
 * @covers-req TST-081
 * @covers-req TST-082
 */
class FreeBuildScriptsTest extends TestCase {

	/** @var string */
	private $dir;

	/** @var string */
	private $root;

	public function set_up() {
		parent::set_up();
		$this->root = dirname( __DIR__, 3 );
		$this->dir  = sys_get_temp_dir() . '/bbai-fixture-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->dir . '/app/Advisor', 0777, true );
	}

	public function tear_down() {
		$this->rm( $this->dir );
		parent::tear_down();
	}

	private function rm( $p ) {
		if ( is_dir( $p ) ) {
			foreach ( array_diff( scandir( $p ), array( '.', '..' ) ) as $e ) {
				$this->rm( $p . '/' . $e );
			}
			rmdir( $p );
		} elseif ( file_exists( $p ) ) {
			unlink( $p );
		}
	}

	private function put( $rel, $body ) {
		$path = $this->dir . '/' . $rel;
		@mkdir( dirname( $path ), 0777, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- test fixture folder.
		file_put_contents( $path, $body );
	}

	private function run_script( $cmd, &$out = null ) {
		exec( $cmd . ' 2>&1', $out, $rc );
		return $rc;
	}

	private function clean() {
		$this->put( 'app/Advisor/Thing.php', "<?php\nfinal class Thing {\n\tpublic function ok() {\n\t\treturn 1;\n\t}\n}\n" );
	}

	public function test_clean_tree_passes() {
		$this->clean();
		$rc = $this->run_script( 'bash ' . escapeshellarg( $this->root . '/bin/scan-free-zip.sh' ) . ' ' . escapeshellarg( $this->dir ), $out );
		$this->assertSame( 0, $rc, implode( "\n", $out ) );
		$this->assertStringContainsString( '0 finding(s)', implode( "\n", $out ) );
	}

	public function test_planted_premium_class_name_fails_with_file_and_line() {
		$this->clean();
		$this->put( 'app/Advisor/Leak.php', "<?php\n// ok\n\$x = new Content_Decay();\n" );
		$rc = $this->run_script( 'bash ' . escapeshellarg( $this->root . '/bin/scan-free-zip.sh' ) . ' ' . escapeshellarg( $this->dir ), $out );
		$this->assertSame( 1, $rc );
		$this->assertStringContainsString( 'app/Advisor/Leak.php:3: premium class name Content_Decay', implode( "\n", $out ) );
		$this->assertStringNotContainsString( 'Thing.php', implode( "\n", $out ) );
	}

	public function test_planted_upgrade_text_fails_and_is_case_insensitive() {
		$this->clean();
		foreach ( array( 'Upgrade to unlock this', 'GO PRO today', 'Upgrade now', 'it will unlock' ) as $i => $text ) {
			$this->put( 'app/Advisor/Ui' . $i . '.php', "<?php\n\$s = '" . $text . "';\n" );
			$rc = $this->run_script( 'bash ' . escapeshellarg( $this->root . '/bin/scan-free-zip.sh' ) . ' ' . escapeshellarg( $this->dir ), $out );
			$this->assertSame( 1, $rc, $text );
			$this->assertStringContainsString( 'app/Advisor/Ui' . $i . '.php:2: upsell word', implode( "\n", $out ) );
			unlink( $this->dir . '/app/Advisor/Ui' . $i . '.php' );
		}
	}

	public function test_allow_listed_lines_pass_only_in_their_file() {
		$this->put( 'app/Advisor/Pipeline/Data/banned-phrases.php', "<?php\nreturn array( 'unlock the power' );\n" );
		$this->assertSame( 0, $this->run_script( 'bash ' . escapeshellarg( $this->root . '/bin/scan-free-zip.sh' ) . ' ' . escapeshellarg( $this->dir ) ) );
		$this->put( 'app/Advisor/Pipeline/Data/banned-phrases.php', "<?php\nreturn array( 'Upgrade to unlock more' );\n" );
		$this->assertSame( 1, $this->run_script( 'bash ' . escapeshellarg( $this->root . '/bin/scan-free-zip.sh' ) . ' ' . escapeshellarg( $this->dir ) ), 'a different line in an allow-listed file still fails' );
	}

	public function test_premium_file_marker_secret_and_plan_id_fail() {
		$this->clean();
		$cases = array(
			array( 'app/Advisor/X__premium_only.php', "<?php\n" ),
			array( 'app/Advisor/Marker.php', "<?php\nif ( fs()->is__premium_only() ) {}\n" ),
			array( 'app/Advisor/Key.php', "<?php\n\$k = 'sk_live_abcdefghijklmnop';\n" ),
			array( 'app/Advisor/Token.php', "<?php\n\$k = 'api_token';\n" ),
			array( 'app/Advisor/Plan.php', "<?php\n\$p = 86349;\n" ),
		);
		foreach ( $cases as $c ) {
			$this->put( $c[0], $c[1] );
			$this->assertSame( 1, $this->run_script( 'bash ' . escapeshellarg( $this->root . '/bin/scan-free-zip.sh' ) . ' ' . escapeshellarg( $this->dir ), $out ), $c[0] );
			$this->assertStringContainsString( $c[0], implode( "\n", $out ) );
			unlink( $this->dir . '/' . $c[0] );
		}
	}

	public function test_vendored_sdk_folder_is_skipped() {
		$this->clean();
		$this->put( 'app/Advisor/Licensing/freemius/includes/abstract.php', "<?php\nfunction is__premium_only() {}\n// Upgrade now\n" );
		$this->assertSame( 0, $this->run_script( 'bash ' . escapeshellarg( $this->root . '/bin/scan-free-zip.sh' ) . ' ' . escapeshellarg( $this->dir ) ) );
	}

	public function test_scan_reads_a_zip() {
		if ( ! class_exists( 'ZipArchive' ) || '' === trim( (string) shell_exec( 'command -v unzip' ) ) ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec -- test environment probe.
			$this->markTestSkipped( 'ZipArchive or unzip missing.' );
		}
		$this->clean();
		$this->put( 'app/Advisor/Leak.php', "<?php\n\$x = 'Go Pro';\n" );
		$zip_path = $this->dir . '.zip';
		$zip      = new \ZipArchive();
		$zip->open( $zip_path, \ZipArchive::CREATE );
		$zip->addFile( $this->dir . '/app/Advisor/Thing.php', 'slug/app/Advisor/Thing.php' );
		$zip->addFile( $this->dir . '/app/Advisor/Leak.php', 'slug/app/Advisor/Leak.php' );
		$zip->close();
		$rc = $this->run_script( 'bash ' . escapeshellarg( $this->root . '/bin/scan-free-zip.sh' ) . ' ' . escapeshellarg( $zip_path ), $out );
		unlink( $zip_path );
		$this->assertSame( 1, $rc );
		$this->assertStringContainsString( 'slug/app/Advisor/Leak.php:2', implode( "\n", $out ) );
	}

	/* ---- strip rule ---- */

	public function test_strip_removes_files_blocks_and_functions_and_the_result_lints() {
		$this->put( 'buddybot.php', "<?php\n/**\n * Plugin Name: Fixture\n * @fs_premium_only /extra/, /lib/one.php\n */\n" );
		$this->put( 'app/Advisor/A__premium_only.php', "<?php\nclass A {}\n" );
		$this->put( 'app/Advisor/assets/p__premium_only.js', 'x' );
		$this->put( 'extra/file.php', "<?php\n" );
		$this->put( 'lib/one.php', "<?php\n" );
		$this->put(
			'app/Advisor/Gate.php',
			"<?php\nfinal class Gate {\n\tpublic static function load(): bool {\n\t\tif ( fs()->can_use_premium_code__premium_only() ) {\n\t\t\trequire_once __DIR__ . '/A__premium_only.php';\n\t\t\tif ( true ) {\n\t\t\t\treturn true;\n\t\t\t}\n\t\t}\n\t\treturn false;\n\t}\n\n\t/** Doc. */\n\tpublic function only__premium_only() {\n\t\treturn 1;\n\t}\n\n\tpublic function keep() {\n\t\treturn 2;\n\t}\n}\n"
		);
		$rc = $this->run_script( 'php ' . escapeshellarg( $this->root . '/bin/lib/strip-premium.php' ) . ' ' . escapeshellarg( $this->dir ), $out );
		$this->assertSame( 0, $rc, implode( "\n", $out ) );
		$this->assertFileDoesNotExist( $this->dir . '/app/Advisor/A__premium_only.php' );
		$this->assertFileDoesNotExist( $this->dir . '/app/Advisor/assets/p__premium_only.js' );
		$this->assertFileDoesNotExist( $this->dir . '/extra' );
		$this->assertFileDoesNotExist( $this->dir . '/lib/one.php' );
		$gate = (string) file_get_contents( $this->dir . '/app/Advisor/Gate.php' );
		$this->assertStringNotContainsString( '__premium_only', $gate );
		$this->assertStringNotContainsString( 'return true', $gate );
		$this->assertStringContainsString( 'function keep()', $gate );
		$this->assertStringContainsString( 'return false;', $gate );
		$this->assertSame( 0, $this->run_script( 'php -l ' . escapeshellarg( $this->dir . '/app/Advisor/Gate.php' ), $lint ), implode( "\n", $lint ) );
	}

	public function test_strip_refuses_else_and_stray_calls() {
		$this->put( 'app/Advisor/E.php', "<?php\nif ( fs()->is__premium_only() ) {\n\t\$a = 1;\n} else {\n\t\$a = 2;\n}\n" );
		$this->assertSame( 3, $this->run_script( 'php ' . escapeshellarg( $this->root . '/bin/lib/strip-premium.php' ) . ' ' . escapeshellarg( $this->dir ), $out ) );
		$this->assertStringContainsString( 'else or elseif', implode( "\n", $out ) );
		unlink( $this->dir . '/app/Advisor/E.php' );
		$this->put( 'app/Advisor/S.php', "<?php\n\$ok = fs()->is__premium_only();\n" );
		$this->assertSame( 3, $this->run_script( 'php ' . escapeshellarg( $this->root . '/bin/lib/strip-premium.php' ) . ' ' . escapeshellarg( $this->dir ), $out ) );
		$this->assertStringContainsString( 'outside a premium-only', implode( "\n", $out ) );
	}

	public function test_strip_leaves_the_vendored_sdk_alone() {
		$sdk = "<?php\nclass F {\n\tfunction is__premium_only() {\n\t\treturn 1;\n\t}\n}\n";
		$this->put( 'app/Advisor/Licensing/freemius/includes/f.php', $sdk );
		$this->assertSame( 0, $this->run_script( 'php ' . escapeshellarg( $this->root . '/bin/lib/strip-premium.php' ) . ' ' . escapeshellarg( $this->dir ) ) );
		$this->assertSame( $sdk, file_get_contents( $this->dir . '/app/Advisor/Licensing/freemius/includes/f.php' ) );
	}

	/* ---- updater (WP-20d) ---- */

	private function scan() {
		$this->run_script( 'bash ' . escapeshellarg( $this->root . '/bin/scan-free-zip.sh' ) . ' ' . escapeshellarg( $this->dir ), $out );
		return implode( "\n", $out );
	}

	public function test_scan_flags_update_api_hooks_everywhere_including_the_sdk_folder() {
		$this->clean();
		$this->put( 'app/Advisor/Licensing/freemius/includes/u.php', "<?php\nadd_filter( 'pre_set_site_transient_update_plugins', 'x' );\n" );
		$this->put( 'app/Advisor/Other.php', "<?php\nadd_filter( 'plugins_api', 'x' );\nadd_filter( 'site_transient_update_plugins', 'x' );\n" );
		$out = $this->scan();
		$this->assertStringContainsString( 'app/Advisor/Licensing/freemius/includes/u.php:2: plugin update API "pre_set_site_transient_update_plugins"', $out );
		$this->assertStringContainsString( 'app/Advisor/Other.php:2: plugin update API "plugins_api"', $out );
		$this->assertStringContainsString( 'app/Advisor/Other.php:3: plugin update API "site_transient_update_plugins"', $out );
		$this->assertStringContainsString( '3 finding(s)', $out );
		$this->put( 'app/Advisor/Other.php', "<?php\nclass FS_Plugin_Updater {}\n" );
		$this->assertStringContainsString( 'Other.php:2: plugin update API', $this->scan() );
	}

	public function test_scan_allow_list_is_exact() {
		$this->clean();
		$this->put( 'app/Advisor/Licensing/freemius/require.php', "<?php\nrequire_once WP_FS__DIR_INCLUDES . '/class-fs-plugin-updater.php';\n" );
		$this->assertStringContainsString( '0 finding(s)', $this->scan() );
		$this->put( 'app/Advisor/Licensing/freemius/require.php', "<?php\nrequire_once 'x/class-fs-plugin-updater.php';\n" );
		$this->assertStringContainsString( '1 finding(s)', $this->scan() );
	}

	public function test_strip_updater_replaces_the_updater_and_removes_the_install_page_filter() {
		$inc = 'app/Advisor/Licensing/freemius/includes/';
		$this->put( $inc . 'class-fs-plugin-updater.php', "<?php\nclass FS_Plugin_Updater { function f() { add_filter( 'plugins_api', 'x' ); } }\n" );
		$this->put( $inc . 'class-freemius.php', "<?php\nadd_filter( 'site_transient_update_plugins', array( 'Freemius', '_remove_fs_updates_from_plugin_install_page' ), 10, 2 );\n" );
		$rc = $this->run_script( 'php ' . escapeshellarg( $this->root . '/bin/lib/strip-updater.php' ) . ' ' . escapeshellarg( $this->dir ), $out );
		$this->assertSame( 0, $rc, implode( "\n", $out ) );
		$stub = (string) file_get_contents( $this->dir . '/' . $inc . 'class-fs-plugin-updater.php' );
		$this->assertStringContainsString( "class_alias( 'FS_Plugin_Inert', 'FS_Plugin_Updater' )", $stub );
		$this->assertDoesNotMatchRegularExpression( '/class [A-Z_]+_Plugin_Updater/i', $stub, 'Plugin Check pattern' );
		$this->assertStringNotContainsString( 'add_filter', $stub );
		$this->assertStringNotContainsString( 'site_transient_update_plugins', (string) file_get_contents( $this->dir . '/' . $inc . 'class-freemius.php' ) );
		$this->assertStringContainsString( '0 finding(s)', $this->scan() );
		$this->assertSame( 0, $this->run_script( 'php -l ' . escapeshellarg( $this->dir . '/' . $inc . 'class-fs-plugin-updater.php' ), $lint ), implode( "\n", $lint ) );
	}

	public function test_strip_updater_refuses_an_sdk_it_does_not_recognise() {
		$inc = 'app/Advisor/Licensing/freemius/includes/';
		$this->put( $inc . 'class-fs-plugin-updater.php', "<?php\n" );
		$this->put( $inc . 'class-freemius.php', "<?php\n// changed upstream\n" );
		$this->assertSame( 3, $this->run_script( 'php ' . escapeshellarg( $this->root . '/bin/lib/strip-updater.php' ) . ' ' . escapeshellarg( $this->dir ), $out ) );
		$this->assertStringContainsString( 'exactly once', implode( "\n", $out ) );
	}

	public function test_real_free_tree_has_no_updater_and_real_tree_keeps_it() {
		$sdk  = $this->root . '/app/Advisor/Licensing/freemius/includes/class-fs-plugin-updater.php';
		$main = getenv( 'BBAI_TEST_PLUGIN_FILE' );
		$tree = $main ? dirname( $main ) : $this->root;
		$file = $tree . '/app/Advisor/Licensing/freemius/includes/class-fs-plugin-updater.php';
		$this->assertFileExists( $sdk );
		$code = (string) file_get_contents( $file );
		if ( is_file( $tree . '/app/Advisor/Premium/Loader__premium_only.php' ) ) {
			$this->assertStringContainsString( 'pre_set_site_transient_update_plugins', $code, 'the source and premium trees keep the SDK updater' );
		} else {
			$this->assertStringNotContainsString( 'pre_set_site_transient_update_plugins', $code, 'the free tree has no updater' );
			$this->assertStringNotContainsString( 'plugins_api', $code );
		}
	}
}
