<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/PipelineTestCase.php';

use BuddyBot\Advisor\Pipeline\Validation_Outcome;
use BuddyBot\Advisor\Providers\Model_Info;
use BuddyBot\Advisor\Tests\Doubles\FakeProvider;

/**
 * Replay library (TST-113): recorded outputs per stage give the expected verdict.
 *
 * @covers-req TST-113
 * @covers-req PIP-020
 * @covers-req PIP-021
 * @covers-req PIP-022
 * @covers-req PIP-023
 * @covers-req PIP-054
 */
class ReplayLibraryTest extends PipelineTestCase {

	const DIR = __DIR__ . '/../fixtures/pipeline/replay';

	public function test_library_verdicts() {
		$st    = $this->stack();
		$model = Model_Info::synthetic( 'compat', 'replay' );
		$seen  = 0;
		foreach ( array( 'digest', 'profile' ) as $stage ) {
			$files = glob( self::DIR . '/' . $stage . '/*.json' );
			$this->assertNotEmpty( $files );
			foreach ( $files as $file ) {
				$case = json_decode( file_get_contents( $file ), true );
				$res  = FakeProvider::to_result( $case['item'], $model );
				$ctx  = 'profile' === $stage ? array( 'excerpts' => array( 'Every widget needs care.' ) ) : array();
				$out  = $st->validator->check( $stage, $res, $ctx );
				$name = $stage . '/' . basename( $file );
				$this->assertSame( $case['expect'], $out->kind(), $name );
				if ( Validation_Outcome::ACCEPT === $out->kind() ) {
					$this->assertSame( $case['injection'], $out->data()['injection_suspected'], $name );
				}
				if ( Validation_Outcome::REPAIR === $out->kind() ) {
					$again = $st->validator->check( $stage, $res, $ctx + array( 'repaired' => true ) );
					$this->assertSame( Validation_Outcome::FAIL, $again->kind(), $name . ' after repair' );
				}
				++$seen;
			}
		}
		$this->assertGreaterThanOrEqual( 15, $seen );
		$term = json_decode( file_get_contents( self::DIR . '/profile/term_not_in_excerpts.json' ), true );
		$out  = $st->validator->check( 'profile', FakeProvider::to_result( $term['item'], $model ), array( 'excerpts' => array( 'Every widget needs care.' ) ) );
		$this->assertSame( array(), $out->data()['preferred_terms'] );
		$enum = json_decode( file_get_contents( self::DIR . '/digest/enum_case.json' ), true );
		$out  = $st->validator->check( 'digest', FakeProvider::to_result( $enum['item'], $model ), array() );
		$this->assertSame( array( 'informational', 'how_to' ), array( $out->data()['search_intent'], $out->data()['content_type'] ) );
	}
}
