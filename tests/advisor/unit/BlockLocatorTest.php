<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Ops\BlockLocator;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * @covers-req SUG-052
 * @covers-req PIP-211
 * @covers-req PIP-213
 */
class BlockLocatorTest extends TestCase {

	private function leaves() {
		return array(
			array( 'path' => '0', 'hash' => 'aaaaaaaaaaaa' ),
			array( 'path' => '1', 'hash' => 'bbbbbbbbbbbb' ),
			array( 'path' => '2.0', 'hash' => 'cccccccccccc' ),
			array( 'path' => '3', 'hash' => 'dddddddddddd' ),
			array( 'path' => '4', 'hash' => 'dddddddddddd' ),
		);
	}

	private function op( $path, $hash ) {
		return array( 'op' => 'replace_block', 'path' => $path, 'hash' => $hash );
	}

	public function test_path_hit() {
		$this->assertSame( array( 'status' => 'ok', 'path' => '1' ), BlockLocator::locate( $this->leaves(), $this->op( '1', 'bbbbbbbbbbbb' ) ) );
		$this->assertSame( 'ok', BlockLocator::locate( $this->leaves(), $this->op( '3', 'dddddddddddd' ) )['status'] );
	}

	public function test_unique_relocation_into_nested_path() {
		$this->assertSame( array( 'status' => 'relocated', 'path' => '2.0' ), BlockLocator::locate( $this->leaves(), $this->op( '7', 'cccccccccccc' ) ) );
	}

	public function test_duplicate_or_missing_is_conflict() {
		$this->assertSame( 'conflict', BlockLocator::locate( $this->leaves(), $this->op( '9', 'dddddddddddd' ) )['status'] );
		$this->assertSame( 'conflict', BlockLocator::locate( $this->leaves(), $this->op( '1', 'eeeeeeeeeeee' ) )['status'] );
	}

	public function test_classic_pseudo_paragraph_and_targetless_ops() {
		$classic = array(
			array( 'path' => '0', 'hash' => sha1( 'First.' ) ),
			array( 'path' => '1', 'hash' => substr( sha1( 'Second.' ), 0, 12 ) ),
		);
		$this->assertSame( array( 'status' => 'relocated', 'path' => '1' ), BlockLocator::locate( $classic, $this->op( '0', substr( sha1( 'Second.' ), 0, 12 ) ) ) );
		$this->assertSame( 'ok', BlockLocator::locate( $classic, array( 'op' => 'update_meta', 'path' => '', 'hash' => '' ) )['status'] );
		$this->assertSame( 'ok', BlockLocator::locate( $classic, array( 'op' => 'insert_after', 'path' => '', 'hash' => '' ) )['status'] );
	}
}
