<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/ProviderTestCase.php';

use BuddyBot\Advisor\Contracts\AiProvider;
use BuddyBot\Advisor\Providers\Provider_Base;
use BuddyBot\Advisor\Providers\Request;
use BuddyBot\Advisor\Providers\Result;
use BuddyBot\Advisor\Tests\Doubles\FakeProvider;

/**
 * The double goes through the real Provider_Base flow (moved from unit: it needs the ledger tables).
 */
class FakeProviderTest extends ProviderTestCase {

	private function req( $text = 'hello' ) {
		return Request::from_array( array( 'run_id' => 3, 'stage' => 'section', 'tier' => 'draft', 'user_blocks' => array( array( 'text' => $text ) ) ) );
	}

	public function test_implements_contract_through_base() {
		$p = new FakeProvider();
		$this->assertInstanceOf( AiProvider::class, $p );
		$this->assertInstanceOf( Provider_Base::class, $p );
		$m = new \ReflectionMethod( Provider_Base::class, 'complete' );
		$this->assertTrue( $m->isFinal() );
	}

	public function test_returns_queued_responses_in_order() {
		$p = new FakeProvider( array( array( 'text' => 'one' ) ) );
		$p->queue( array( 'text' => 'two' ) );
		$a = $p->complete( $this->req() );
		$b = $p->complete( $this->req() );
		$this->assertInstanceOf( Result::class, $a );
		$this->assertSame( 'one', $a->raw_text );
		$this->assertSame( 'two', $b->raw_text );
	}

	public function test_records_calls() {
		$p = new FakeProvider( array( array( 'text' => 'x' ) ) );
		$p->complete( $this->req( 'hello' ) );
		$this->assertCount( 1, $p->calls() );
		$this->assertSame( 'hello', $p->calls()[0]->user_blocks[0]['text'] );
	}

	public function test_empty_queue_becomes_internal_error_without_throwing() {
		$e = ( new FakeProvider() )->complete( $this->req() );
		$this->assertInstanceOf( \WP_Error::class, $e );
		$this->assertSame( 'dpwap_ai_internal', $e->get_error_code() );
		$this->assertSame( 'void', $this->rows( 3 )[0]['status'] );
	}
}
