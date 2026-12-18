<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/PipelineTestCase.php';

use BuddyBot\Advisor\Pipeline\Stages\Section_Stage;
use BuddyBot\Advisor\Pipeline\Stages\Verify_Stage;
use BuddyBot\Advisor\Pipeline\Validation_Outcome;
use BuddyBot\Advisor\Pipeline\Validator;
use BuddyBot\Advisor\Providers\Model_Info;
use BuddyBot\Advisor\Tests\Doubles\FakeProvider;

/**
 * Replay library entries for the generation stages (TST-113): recorded outputs give the expected verdict.
 *
 * @covers-req TST-113 PIP-140 PIP-151
 */
class GenerationReplayTest extends PipelineTestCase {

	const DIR = __DIR__ . '/../fixtures/pipeline/replay';

	public function test_generation_library_verdicts() {
		$v = new Validator();
		$v->register_semantic( 'section', array( Section_Stage::class, 'semantic' ) );
		$v->register_semantic( 'verify', array( Verify_Stage::class, 'semantic' ) );
		$model = Model_Info::synthetic( 'compat', 'replay' );
		$ctx   = array(
			'section' => array(
				'section_id'   => 's2',
				'heading'      => 'Steps each week',
				'target_words' => 110,
				'prev_opening' => '',
				'sources'      => array(),
				'lang'         => 'en',
			),
		);
		$seen  = 0;
		foreach ( array( 'section', 'verify' ) as $stage ) {
			foreach ( glob( self::DIR . '/' . $stage . '/*.json' ) as $file ) {
				$case = json_decode( file_get_contents( $file ), true );
				$out  = $v->check( $stage, FakeProvider::to_result( $case['item'], $model ), $ctx );
				$name = $stage . '/' . basename( $file );
				$this->assertSame( $case['expect'], $out->kind(), $name );
				if ( Validation_Outcome::ACCEPT === $out->kind() ) {
					$this->assertSame( $case['injection'], (bool) $out->data()['injection_suspected'], $name );
				}
				++$seen;
			}
		}
		$this->assertGreaterThanOrEqual( 11, $seen );
	}
}
