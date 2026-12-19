<?php
namespace BuddyBot\Advisor\Tests\Unit;

use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Guards for owner decision F-01 (WordPress.org Guideline 5): no numeric usage cap on any plan.
 * Plans differ by features only; free users run on their own AI key.
 *
 * @covers-req LIC-080
 */
class NoPlanCapsTest extends TestCase {

	private function root(): string {
		return dirname( __DIR__, 3 );
	}

	private function keys( array $a ): array {
		$out = array();
		foreach ( $a as $k => $v ) {
			$out[] = (string) $k;
			if ( is_array( $v ) ) {
				$out = array_merge( $out, $this->keys( $v ) );
			}
		}
		return $out;
	}

	public function test_plans_php_holds_no_quota_keys() {
		$plans = require $this->root() . '/app/Advisor/Licensing/plans.php';
		$keys  = $this->keys( $plans );
		foreach ( $keys as $k ) {
			$this->assertDoesNotMatchRegularExpression( '/_per_month|_per_week|runs_min_interval|scheduled_min_interval|history_retention|providers_connected|google_properties|email_digest_min_interval|regenerate_per|_per_run|refine_turns/', $k, $k );
		}
		$this->assertNotContains( 'limits', $keys );
		$this->assertNotContains( 'bounds', $keys );
		foreach ( $plans['plans'] as $key => $p ) {
			$this->assertSame( array( 'label', 'rank', 'display', 'features' ), array_keys( $p ), $key );
		}
		$src = (string) file_get_contents( $this->root() . '/app/Advisor/Licensing/plans.php' );
		$this->assertDoesNotMatchRegularExpression( '/_per_month|_per_week|runs_min_interval|history_retention|providers_connected|google_properties/', $src );
	}

	/**
	 * No PHP outside the premium-only files reads a numeric plan limit (a `limits` block, `->limit(` on
	 * entitlements, usage meters or throttle decisions).
	 */
	public function test_no_php_reads_a_numeric_plan_limit() {
		$it  = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->root() . '/app', \FilesystemIterator::SKIP_DOTS ) );
		$bad = array();
		foreach ( $it as $f ) {
			$path = $f->getPathname();
			if ( 'php' !== $f->getExtension() || false !== strpos( $path, '/node_modules/' ) || false !== strpos( $path, '/Licensing/freemius/' ) || false !== strpos( $path, '__premium_only' ) ) {
				continue;
			}
			$src = (string) file_get_contents( $path );
			if ( preg_match( "/\\['limits'\\]|\\['bounds'\\]|->limit\\(\\s*'|->usage\\(\\s*'|->reserve\\(\\s*'(?:suggestions|runs)'|Throttle_Gate|ThrottleDecision|UsageRepository|suggestions_per_month|new_posts_per_month|suggestions_per_week|runs_min_interval|scheduled_min_interval|providers_connected|google_properties|email_digest_min_interval|regenerate_per_suggestion/", $src, $m ) ) {
				$bad[] = substr( $path, strlen( $this->root() ) + 1 ) . ': ' . $m[0];
			}
		}
		$this->assertSame( array(), $bad );
	}

	public function test_the_entitlement_contract_has_no_counting_methods() {
		$methods = array_map( fn( $m ) => $m->getName(), ( new \ReflectionClass( \BuddyBot\Advisor\Contracts\Entitlement::class ) )->getMethods() );
		foreach ( array( 'limit', 'usage', 'reserve', 'consume', 'release' ) as $gone ) {
			$this->assertNotContains( $gone, $methods, $gone );
		}
		$this->assertContains( 'can', $methods );
	}

	public function test_regenerate_rail_is_a_fixed_two() {
		$this->assertSame( 2, \BuddyBot\Advisor\Jobs\RegenerateJob::MAX );
	}

	/**
	 * The free-zip scan (bin/lib/scan-free.php) refuses quota wording and accepts a clean tree.
	 */
	public function test_free_scan_finds_no_quota_strings() {
		$php  = PHP_BINARY;
		$scan = $this->root() . '/bin/lib/scan-free.php';
		$dir  = sys_get_temp_dir() . '/bbai-quota-scan-' . getmypid();
		@mkdir( $dir . '/app/Advisor', 0777, true );
		file_put_contents( $dir . '/app/Advisor/clean.php', "<?php\n// Plans differ by features. Your AI key pays for the work.\n" );
		exec( escapeshellarg( $php ) . ' ' . escapeshellarg( $scan ) . ' ' . escapeshellarg( $dir ) . ' ' . escapeshellarg( $this->root() ) . ' 2>&1', $out, $rc );
		$this->assertSame( 0, $rc, implode( "\n", $out ) );
		foreach ( array( "// You've used your plan's allowance for this period.", "'suggestions_per_month' => 10,", '// 50 suggestions a month on Plus.', '// quota reached' ) as $line ) {
			file_put_contents( $dir . '/app/Advisor/bad.php', "<?php\n" . $line . "\n" );
			$out = array();
			exec( escapeshellarg( $php ) . ' ' . escapeshellarg( $scan ) . ' ' . escapeshellarg( $dir ) . ' ' . escapeshellarg( $this->root() ) . ' 2>&1', $out, $rc );
			$this->assertSame( 1, $rc, $line );
			$this->assertStringContainsString( 'quota', implode( "\n", $out ), $line );
		}
		unlink( $dir . '/app/Advisor/bad.php' );
		unlink( $dir . '/app/Advisor/clean.php' );
		rmdir( $dir . '/app/Advisor' );
		rmdir( $dir . '/app' );
		rmdir( $dir );
	}
}
