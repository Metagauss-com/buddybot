<?php
namespace BuddyBot\Advisor\Tests\Doubles;

/**
 * A second registrable provider class (registry/router tests): FakeProvider with id openai.
 */
final class FakeProviderB extends \BuddyBot\Advisor\Providers\Provider_Base {

	/** @var FakeProvider */
	private $inner;

	public function __construct() {
		$this->inner = new FakeProvider( array(), array( 'id' => 'openai' ) );
		parent::__construct( new \BuddyBot\Advisor\Providers\Catalogue(), new \BuddyBot\Advisor\Providers\Transport( new \BuddyBot\Advisor\Http\Client() ), new \BuddyBot\Advisor\Providers\Budget_Guard( new \BuddyBot\Advisor\Storage\Repository\LedgerRepository(), new \BuddyBot\Advisor\Providers\Catalogue() ), new \BuddyBot\Advisor\Providers\Ledger_Writer( new \BuddyBot\Advisor\Storage\Repository\LedgerRepository(), new \BuddyBot\Advisor\Providers\Catalogue() ), new NullLogger(), new \BuddyBot\Advisor\Providers\Circuit_Breaker() );
	}

	public function id(): string {
		return 'openai';
	}

	public function label(): string {
		return 'Fake B';
	}

	public function capabilities(): \BuddyBot\Advisor\Providers\Capabilities {
		return $this->inner->capabilities();
	}

	public function is_configured(): bool {
		return true;
	}

	public function test_connection() {
		return true;
	}

	protected function do_complete( \BuddyBot\Advisor\Providers\Request $request, \BuddyBot\Advisor\Providers\Model_Info $model ) {
		unset( $request, $model );
		return new \BuddyBot\Advisor\Providers\Result();
	}
}
