<?php
namespace BuddyBot\Advisor\Tests\Unit;

use Yoast\PHPUnitPolyfills\TestCases\TestCase;
use BuddyBot\Advisor\Providers\Ledger_Writer;
use BuddyBot\Advisor\Storage\Repository\LedgerRepository;

/**
 * @covers-req AIP-120
 * @covers-req AIP-124
 */
class LedgerWriterUnitTest extends TestCase {

	public function test_purpose_map() {
		$map = array(
			'digest'   => 'digest',
			'voice'    => 'profile',
			'plan'     => 'plan',
			'generate' => 'execute',
			'section'  => 'execute',
			'outline'  => 'execute',
			'verify'   => 'verify',
			'refine'   => 'refine',
			'unknown'  => '',
			''         => '',
		);
		foreach ( $map as $stage => $purpose ) {
			$this->assertSame( $purpose, Ledger_Writer::purpose_for( $stage ), $stage );
			$this->assertContains( $purpose, LedgerRepository::PURPOSES );
		}
		foreach ( array( 'repair', 'regenerate', 'test' ) as $kind ) {
			$this->assertSame( $kind, Ledger_Writer::purpose_for( 'section', $kind ) );
		}
		$this->assertSame( 'execute', Ledger_Writer::purpose_for( 'section', 'bogus' ) );
	}

	/**
	 * Public writer methods take typed objects or scalars only: no free-form array of text can reach a row.
	 */
	public function test_signatures_take_typed_objects_only() {
		$rc = new \ReflectionClass( Ledger_Writer::class );
		foreach ( $rc->getMethods( \ReflectionMethod::IS_PUBLIC ) as $m ) {
			foreach ( $m->getParameters() as $p ) {
				$t = $p->getType();
				$this->assertNotNull( $t, $m->getName() . ' $' . $p->getName() );
				$this->assertNotSame( 'array', $t->getName(), $m->getName() . ' $' . $p->getName() );
				if ( 'string' === $t->getName() ) {
					$this->assertContains( $p->getName(), array( 'provider', 'request_id', 'stage', 'kind' ), $m->getName() );
				}
			}
		}
	}
}
