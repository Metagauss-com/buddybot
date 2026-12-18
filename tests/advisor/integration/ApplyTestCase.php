<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/SuggestionsTestCase.php';

use BuddyBot\Advisor\Apply\ApplyService;
use BuddyBot\Advisor\Apply\UndoService;
use BuddyBot\Advisor\Jobs\Lock;
use BuddyBot\Advisor\Ops\OpExecutor;
use BuddyBot\Advisor\Storage\Repository\LockRepository;
use BuddyBot\Advisor\Support\Capabilities;
use BuddyBot\Advisor\Tests\Doubles\ApplyKit;

/**
 * Apply/undo fixtures (WP-15b): real tables, real posts, users, CAS lock.
 */
abstract class ApplyTestCase extends SuggestionsTestCase {

	/** @var ApplyService */
	protected $apply;

	/** @var Lock */
	protected $lock;

	/** @var int */
	protected $admin;

	public function set_up() {
		parent::set_up();
		if ( false === has_filter( 'map_meta_cap', array( Capabilities::class, 'map' ) ) ) {
			Capabilities::register();
		}
		$this->lock  = new Lock( new LockRepository() );
		$this->apply = new ApplyService( $this->repo, $this->machine, new OpExecutor(), $this->lock, $this->log );
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $this->admin );
		}
		wp_set_current_user( $this->admin );
	}

	public function tear_down() {
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	protected function undo_service() {
		return new UndoService( $this->repo, $this->machine, $this->lock, $this->log );
	}

	/**
	 * Block post with one replace op on leaf 1 (+ optional more).
	 *
	 * @return array{0:int,1:int} post id, suggestion id.
	 */
	protected function simple( array $args = array(), array $opt = array() ) {
		$pid = ApplyKit::post( 'block', $args );
		$ops = array( ApplyKit::op( 'replace_block', ApplyKit::leaf( $pid, '1' ), '<p>Clean widgets every week with a soft dry cloth.</p>' ) );
		return array( $pid, ApplyKit::insert( $pid, $ops, $opt ) );
	}

	protected function errors( $level = 'error' ) {
		$out = array();
		foreach ( $this->log->lines as $l ) {
			if ( $level === $l[0] ) {
				$out[] = $l[2]['code'] ?? '';
			}
		}
		return $out;
	}
}
