<?php
namespace DPWAP\AIAdvisor\Tests\Unit;

use Yoast\PHPUnitPolyfills\TestCases\TestCase;
use DPWAP\AIAdvisor\Tests\Doubles\FakeProvider;

class FakeProviderTest extends TestCase {

	public function test_returns_queued_responses_in_order() {
		$p = new FakeProvider( array( array( 'text' => 'one' ) ) );
		$p->queue( array( 'text' => 'two' ) );
		$this->assertSame( 'one', $p->complete( array() )['text'] );
		$this->assertSame( 'two', $p->complete( array() )['text'] );
	}

	public function test_records_calls() {
		$p = new FakeProvider( array( array( 'text' => 'x' ) ) );
		$p->complete( array( 'prompt' => 'hello' ) );
		$this->assertSame( array( array( 'prompt' => 'hello' ) ), $p->calls() );
	}

	public function test_throws_when_queue_empty() {
		$this->expectException( \UnderflowException::class );
		( new FakeProvider() )->complete( array() );
	}
}
