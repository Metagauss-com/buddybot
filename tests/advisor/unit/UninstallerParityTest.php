<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Schema;
use BuddyBot\Advisor\Uninstaller;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

class UninstallerParityTest extends TestCase {

	/**
	 * @covers-req ARC-151
	 */
	public function test_uninstaller_copies_match_module_registries() {
		$this->assertSame( Schema::NAMES, Uninstaller::TABLES );
		$a = Uninstaller::SECRET_OPTIONS;
		$b = Options::ALWAYS_PURGED_OPTIONS;
		sort( $a );
		sort( $b );
		$this->assertSame( $b, $a );
		$this->assertSame( Options::CRON_HOOKS, Uninstaller::CRON_HOOKS );
		$this->assertSame( Options::DELETE_DATA, Uninstaller::DELETE_DATA );
		$this->assertSame( Options::SITE_UNINSTALL_INCOMPLETE, Uninstaller::INCOMPLETE );
		$this->assertSame( array_merge( Options::SECRET_OPTIONS, array( Options::CONSENT ) ), Options::ALWAYS_PURGED_OPTIONS );
	}

	public function test_uninstaller_has_no_module_dependency() {
		$src = file_get_contents( dirname( __DIR__, 3 ) . '/app/Advisor/Uninstaller.php' );
		$this->assertDoesNotMatchRegularExpression( '/\buse BuddyBot|Storage\\\\|Support\\\\|Autoloader|wp_remote_|wp_safe_remote/', $src );
	}
}
