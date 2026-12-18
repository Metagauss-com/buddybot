<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/PipelineTestCase.php';

use BuddyBot\Advisor\Pipeline\Stages\Plan_Stage;
use BuddyBot\Advisor\Pipeline\Validation_Outcome;
use BuddyBot\Advisor\Providers\Model_Info;
use BuddyBot\Advisor\Tests\Doubles\FakeProvider;

/**
 * Replay library for the plan stage (TST-113): recorded outputs give the expected verdict against
 * one fixed candidate (c1-1, post 5, query "widget care", evidence E1).
 *
 * @covers-req TST-113
 * @covers-req PIP-070
 * @covers-req PIP-072
 */
class PlanReplayTest extends PipelineTestCase {

	const DIR = __DIR__ . '/../fixtures/pipeline/replay/plan';

	private function ctx() {
		return array(
			'plan' => array(
				'cands'   => array(
					'c1-1' => array(
						'post_id'  => 5,
						'kind'     => 'edit',
						'involved' => array(),
						'queries'  => array( 'widget care' ),
						'keys'     => array( 'E1' ),
						'allowed'  => array( 1200, 11.4 ),
					),
				),
				'allowed' => array( 1200, 11.4 ),
			),
		);
	}

	public function test_plan_library_verdicts() {
		$st    = $this->stack();
		$st->validator->register_semantic( 'plan', array( Plan_Stage::class, 'semantic' ) );
		$model = Model_Info::synthetic( 'compat', 'replay' );
		$files = glob( self::DIR . '/*.json' );
		$this->assertGreaterThanOrEqual( 10, count( $files ) );
		foreach ( $files as $file ) {
			$case = json_decode( file_get_contents( $file ), true );
			$res  = FakeProvider::to_result( $case['item'], $model );
			$out  = $st->validator->check( 'plan', $res, $this->ctx() );
			$name = 'plan/' . basename( $file );
			$this->assertSame( $case['expect'], $out->kind(), $name . wp_json_encode( $out->errors() ) );
			if ( Validation_Outcome::ACCEPT === $out->kind() ) {
				$this->assertSame( $case['injection'], $out->data()['injection_suspected'], $name );
			}
			if ( Validation_Outcome::REPAIR === $out->kind() ) {
				$again = $st->validator->check( 'plan', $res, $this->ctx() + array( 'repaired' => true ) );
				$this->assertSame( Validation_Outcome::FAIL, $again->kind(), $name . ' after repair' );
			}
		}
	}
}
