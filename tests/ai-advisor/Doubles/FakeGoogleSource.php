<?php
namespace BuddyBot\Advisor\Tests\Doubles;

use BuddyBot\Advisor\Contracts\GoogleSource;
use BuddyBot\Advisor\Google\Errors;
use BuddyBot\Advisor\Google\Ga4_Query;
use BuddyBot\Advisor\Google\Row_Set;
use BuddyBot\Advisor\Google\Source_Status;
use BuddyBot\Advisor\Google\Window;

/**
 * Scripted GoogleSource (dev only). Each family has a queue of responses in the fixture shape
 * {type: rows|error, rows[], truncated, meta{}, code, retry_after}; an empty queue answers with `fallback`.
 * Never touches the network.
 */
class FakeGoogleSource implements GoogleSource {

	/** @var array<string,array> family => queue */
	public static $script = array();

	/** @var array<string,array|null> family => fallback response */
	public static $fallback = array();

	/** @var array[] */
	public static $calls = array();

	/** @var string */
	public static $id = 'fake';

	public static function reset() {
		self::$script   = array( 'gsc' => array(), 'ga4' => array() );
		self::$fallback = array( 'gsc' => null, 'ga4' => null );
		self::$calls    = array();
		self::$id       = 'fake';
	}

	/**
	 * Fixture under tests/ai-advisor/fixtures/google/fetch/.
	 */
	public static function fixture( $name ) {
		return json_decode( file_get_contents( dirname( __DIR__ ) . '/fixtures/google/fetch/' . $name . '.json' ), true );
	}

	public function id(): string {
		return self::$id;
	}

	public function is_available(): bool {
		return true;
	}

	public function status(): Source_Status {
		return new Source_Status( self::$id, 'connected', array( 'gsc' => true, 'ga4' => true ), array( 'query_page_pairs' => true ) );
	}

	public function fetch_search_analytics( Window $w, array $dimensions, int $row_limit ) {
		self::$calls[] = array( 'gsc', $w->start, $w->end, $dimensions, $row_limit );
		return $this->answer( 'gsc', $w, $dimensions );
	}

	public function fetch_ga4_report( Window $w, Ga4_Query $q ) {
		self::$calls[] = array( 'ga4', $w->start, $w->end, $q->dimensions, $q->limit );
		return $this->answer( 'ga4', $w, array() );
	}

	public function list_properties() {
		return array();
	}

	public function disconnect(): void {
	}

	private function answer( $family, Window $w, array $dims ) {
		$r = array() !== self::$script[ $family ] ? array_shift( self::$script[ $family ] ) : self::$fallback[ $family ];
		if ( is_callable( $r ) ) {
			$r = call_user_func( $r, $w, $dims );
		}
		if ( null === $r ) {
			return Errors::make( 'no_data', self::$id, 200, 0, 'empty' );
		}
		if ( 'error' === $r['type'] ) {
			return Errors::make( $r['code'], self::$id, (int) ( $r['status'] ?? 0 ), (int) ( $r['retry_after'] ?? 0 ), (string) ( $r['raw_code'] ?? '' ) );
		}
		$set = new Row_Set( self::$id, $family );
		foreach ( (array) $r['rows'] as $row ) {
			if ( 'gsc' === $family && ! in_array( 'query', $dims, true ) ) {
				unset( $row['query'] );
			}
			$set->add( $w, $row );
		}
		$set->truncated = ! empty( $r['truncated'] );
		$set->meta      = (array) ( $r['meta'] ?? array() );
		return $set;
	}
}
