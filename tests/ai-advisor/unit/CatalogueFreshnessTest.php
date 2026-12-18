<?php
namespace BuddyBot\Advisor\Tests\Unit;

use Yoast\PHPUnitPolyfills\TestCases\TestCase;
use BuddyBot\Advisor\Providers\Catalogue;

/**
 * Release check: the bundled catalogue must be younger than 90 days (AIP-092).
 *
 * @group release
 * @covers-req AIP-092
 */
class CatalogueFreshnessTest extends TestCase {

	public function test_catalogue_is_fresh() {
		$GLOBALS['dpwap_test_options'] = array();
		Catalogue::reset_cache();
		$age = ( new Catalogue() )->age_days();
		$this->assertLessThanOrEqual( 90, $age, 'catalogue_version is older than 90 days: re-verify prices (AIP-092).' );
	}
}
