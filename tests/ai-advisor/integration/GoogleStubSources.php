<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Contracts\GoogleSource;
use BuddyBot\Advisor\Google\Errors;
use BuddyBot\Advisor\Google\Ga4_Query;
use BuddyBot\Advisor\Google\Row_Set;
use BuddyBot\Advisor\Google\Source_Status;
use BuddyBot\Advisor\Google\Window;

/**
 * Source answering with one fixed error code, or rows for 'rows'.
 */
class StubSource implements GoogleSource {
	private $code;
	private $calls;
	public function __construct( $code, array &$calls ) {
		$this->code  = $code;
		$this->calls = &$calls;
	}
	public function id(): string {
		return 'rows' === $this->code ? 'csv' : 'service_account';
	}
	public function is_available(): bool {
		return true;
	}
	public function status(): Source_Status {
		return new Source_Status( $this->id(), 'connected' );
	}
	public function fetch_search_analytics( Window $w, array $dimensions, int $row_limit ) {
		$this->calls[] = $this->code;
		if ( 'rows' === $this->code ) {
			$s = new Row_Set( 'csv', 'gsc' );
			$s->add( $w, array( 'query' => 'q', 'impressions' => 9 ) );
			return $s;
		}
		return Errors::make( $this->code, $this->id() );
	}
	public function fetch_ga4_report( Window $w, Ga4_Query $q ) {
		return Errors::not_supported( $this->id() );
	}
	public function list_properties() {
		return array();
	}
	public function disconnect(): void {
	}
}

/**
 * Source whose fetch throws.
 */
class ThrowingSource extends StubSource {
	public function __construct() {
		$calls = array();
		parent::__construct( 'x', $calls );
	}
	public function fetch_search_analytics( Window $w, array $dimensions, int $row_limit ) {
		throw new \RuntimeException( 'boom' );
	}
}
