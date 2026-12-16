<?php
namespace DPWAP\AIAdvisor\Tests\Doubles;

/**
 * A second registrable provider class (registry/router tests): FakeProvider with id openai.
 */
final class FakeProviderB extends \DPWAP\AIAdvisor\Providers\Provider_Base {

	/** @var FakeProvider */
	private $inner;

	public function __construct() {
		$this->inner = new FakeProvider( array(), array( 'id' => 'openai' ) );
		parent::__construct( new \DPWAP\AIAdvisor\Providers\Catalogue(), new \DPWAP\AIAdvisor\Providers\Transport( new \DPWAP\AIAdvisor\Http\Client() ), new \DPWAP\AIAdvisor\Providers\Budget_Guard( new \DPWAP\AIAdvisor\Storage\Repository\LedgerRepository(), new \DPWAP\AIAdvisor\Providers\Catalogue() ), new \DPWAP\AIAdvisor\Providers\Ledger_Writer( new \DPWAP\AIAdvisor\Storage\Repository\LedgerRepository(), new \DPWAP\AIAdvisor\Providers\Catalogue() ), new NullLogger(), new \DPWAP\AIAdvisor\Providers\Circuit_Breaker() );
	}

	public function id(): string {
		return 'openai';
	}

	public function label(): string {
		return 'Fake B';
	}

	public function capabilities(): \DPWAP\AIAdvisor\Providers\Capabilities {
		return $this->inner->capabilities();
	}

	public function is_configured(): bool {
		return true;
	}

	public function test_connection() {
		return true;
	}

	protected function do_complete( \DPWAP\AIAdvisor\Providers\Request $request, \DPWAP\AIAdvisor\Providers\Model_Info $model ) {
		unset( $request, $model );
		return new \DPWAP\AIAdvisor\Providers\Result();
	}
}
