<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Pipeline\Reasoning_Composer;
use BuddyBot\Advisor\Suggestions\ReasoningSchema;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * @covers-req SUG-005
 */
class ReasoningSchemaTest extends TestCase {

	private function note() {
		return array(
			'why_this_post'    => 'The post ranks on page two.',
			'what_changes'     => 'The intro answers first.',
			'expected_benefit' => 'Readers may find it sooner.',
			'evidence'         => array(
				array(
					'key'  => 'E1',
					'text' => 'Position 11.4 for "widget care".',
				),
			),
			'risks'            => '',
		);
	}

	public function test_composed_shape_passes_as_json_string() {
		$n = $this->note();
		$this->assertTrue( ReasoningSchema::valid( json_encode( $n ), $n['evidence'] ) );
		$this->assertTrue( ReasoningSchema::valid( $n ) );
		$b               = $n;
		$b['evidence'][] = array(
			'key'  => 'B',
			'text' => Reasoning_Composer::RUNG_B,
		);
		$this->assertTrue( ReasoningSchema::valid( $b ) );
	}

	public function test_failures() {
		$n = $this->note();
		unset( $n['risks'] );
		$this->assertContains( 'missing:risks', ReasoningSchema::errors( $n ) );
		$n                  = $this->note();
		$n['why_this_post'] = '  ';
		$this->assertContains( 'empty:why_this_post', ReasoningSchema::errors( $n ) );
		$n             = $this->note();
		$n['evidence'] = array();
		$this->assertFalse( ReasoningSchema::valid( $n ) );
		$this->assertFalse( ReasoningSchema::valid( 'not json' ) );
		$this->assertFalse( ReasoningSchema::valid( null ) );
	}

	public function test_model_authored_evidence_text_fails() {
		$n      = $this->note();
		$stored = $n['evidence'];
		$n['evidence'][0]['text'] = 'Traffic will double next month.';
		$this->assertFalse( ReasoningSchema::valid( $n, $stored ) );
		$n                       = $this->note();
		$n['evidence'][0]['key'] = 'model';
		$this->assertFalse( ReasoningSchema::valid( $n ) );
		$n             = $this->note();
		$n['evidence'] = array( array( 'key' => 'B', 'text' => 'Invented rung text.' ) );
		$this->assertFalse( ReasoningSchema::valid( $n ) );
	}
}
