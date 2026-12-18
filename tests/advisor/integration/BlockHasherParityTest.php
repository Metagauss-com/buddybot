<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/SuggestionsTestCase.php';

use BuddyBot\Advisor\Ops\BlockHasher;
use BuddyBot\Advisor\Pipeline\Block_Index;
use BuddyBot\Advisor\Pipeline\Op_Applier_Preview;
use BuddyBot\Advisor\Tests\Doubles\ApplyKit;

/**
 * BlockHasher equals Block_Index on every fixture leaf (A-15-4).
 *
 * @covers-req SUG-025
 * @covers-req AC-07-B
 */
class BlockHasherParityTest extends \WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Block_Index::reset();
	}

	/** Parsed block at a Block_Index path (same counting: empty freeform skipped). */
	private function block_at( array $blocks, $path ) {
		$items = $blocks;
		$b     = null;
		foreach ( explode( '.', $path ) as $seg ) {
			$i = 0;
			$b = null;
			foreach ( $items as $cand ) {
				if ( null === $cand['blockName'] && '' === trim( Block_Index::saved_html( $cand ) ) ) {
					continue;
				}
				if ( (int) $seg === $i ) {
					$b = $cand;
					break;
				}
				++$i;
			}
			if ( null === $b ) {
				return null;
			}
			$items = $b['innerBlocks'];
		}
		return $b;
	}

	public function test_block_fixtures() {
		$n = 0;
		foreach ( array( 'block', 'nested', 'duplicate', 'builder' ) as $key ) {
			$pid    = ApplyKit::post( $key );
			$post   = get_post( $pid );
			$blocks = parse_blocks( $post->post_content );
			foreach ( Block_Index::build( $post ) as $leaf ) {
				$b = $this->block_at( $blocks, $leaf['path'] );
				$this->assertNotNull( $b, $key . ' ' . $leaf['path'] );
				$this->assertSame( $leaf['hash'], BlockHasher::hash( $b ), $key . ' ' . $leaf['path'] );
				++$n;
			}
		}
		$this->assertGreaterThan( 12, $n );
	}

	public function test_classic_fixture() {
		$post   = get_post( ApplyKit::post( 'classic' ) );
		$chunks = Op_Applier_Preview::classic_chunks( $post->post_content );
		$n      = 0;
		foreach ( Block_Index::build( $post ) as $leaf ) {
			if ( 0 === strpos( $leaf['name'], 'classic/' ) ) {
				$this->assertSame( $leaf['hash'], BlockHasher::classic( '<!--more-->' ) );
				continue;
			}
			$this->assertSame( $leaf['hash'], BlockHasher::classic( $chunks[ $leaf['path'] ]['text'] ), $leaf['path'] );
			++$n;
		}
		$this->assertSame( 5, $n );
	}
}
