<?php
namespace BuddyBot\Advisor\Tests\Unit;

use Yoast\PHPUnitPolyfills\TestCases\TestCase;
use BuddyBot\Advisor\Pipeline\Job_Factory;
use BuddyBot\Advisor\Pipeline\Stage_Registry;

/**
 * Canonical JSON and input hashes.
 *
 * @covers-req PIP-002
 * @covers-req PIP-005
 */
class JobFactoryTest extends TestCase {

	public function test_canonical_json_sorts_keys_recursively_and_keeps_lists() {
		$a = array( 'b' => 1, 'a' => array( 'z' => 'é/x', 'y' => array( 3, 1 ) ) );
		$this->assertSame( '{"a":{"y":[3,1],"z":"é/x"},"b":1}', Job_Factory::canonical_json( $a ) );
		$this->assertSame( Job_Factory::canonical_json( $a ), Job_Factory::canonical_json( array( 'a' => array( 'y' => array( 3, 1 ), 'z' => 'é/x' ), 'b' => 1 ) ) );
	}

	public function test_hash_identical_for_identical_inputs_and_per_stage() {
		$in = array( 'title' => 'T', 'body' => 'B' );
		$h  = Job_Factory::input_hash( 'digest', $in );
		$this->assertSame( 64, strlen( $h ) );
		$this->assertSame( $h, Job_Factory::input_hash( 'digest', array( 'body' => 'B', 'title' => 'T' ) ) );
		$this->assertNotSame( $h, Job_Factory::input_hash( 'profile', $in ) );
		$this->assertSame( hash( 'sha256', 'digest|1|1|{"body":"B","title":"T"}' ), $h );
		$this->assertSame( '1.1', Stage_Registry::digest_version() );
	}
}
