<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once dirname( __DIR__ ) . '/Doubles/PipelineKit.php';
require_once dirname( __DIR__ ) . '/Doubles/ApplyKit.php';
require_once dirname( __DIR__ ) . '/Doubles/NullLogger.php';
require_once dirname( __DIR__ ) . '/Doubles/FakeClock.php';

use BuddyBot\Advisor\Pipeline\Block_Index;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Repository\DiscardRepository;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;
use BuddyBot\Advisor\Suggestions\SuggestionStateMachine;
use BuddyBot\Advisor\Tests\Doubles\FakeClock;
use BuddyBot\Advisor\Tests\Doubles\NullLogger;
use BuddyBot\Advisor\Tests\Doubles\PipelineKit;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Real tables, fake clock, recording logger (WP-15a).
 */
abstract class SuggestionsTestCase extends RealTablesTestCase {

	/** @var SuggestionRepository */
	protected $repo;

	/** @var DiscardRepository */
	protected $discards;

	/** @var NullLogger */
	protected $log;

	/** @var SuggestionStateMachine */
	protected $machine;

	/** @var FakeClock */
	protected $clock;

	public function set_up() {
		parent::set_up();
		PipelineKit::wipe_posts();
		$this->assertTrue( Migrator::ensure() );
		Block_Index::reset();
		$this->clock    = new FakeClock( 1800000000 );
		$this->repo     = new SuggestionRepository();
		$this->discards = new DiscardRepository();
		$this->log      = new NullLogger();
		$this->machine  = new SuggestionStateMachine( $this->repo, $this->log );
	}

	public function tear_down() {
		PipelineKit::wipe_posts();
		parent::tear_down();
	}

	protected function audits( $action = null ) {
		$out = array();
		foreach ( $this->log->lines as $l ) {
			if ( 'info' === $l[0] && 'suggestion' === ( $l[2]['channel'] ?? '' ) && ( null === $action || $action === $l[2]['action'] ) ) {
				$out[] = $l[2];
			}
		}
		return $out;
	}

	protected function warnings() {
		return array_values(
			array_filter(
				$this->log->lines,
				static function ( $l ) {
					return 'warning' === $l[0];
				}
			)
		);
	}
}
