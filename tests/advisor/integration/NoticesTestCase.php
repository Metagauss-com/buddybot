<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/RestTestCase.php';

use BuddyBot\Advisor\Jobs\Lock;
use BuddyBot\Advisor\Notifications\NoticeService;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\LockRepository;
use BuddyBot\Advisor\Storage\Repository\NoticeRepository;

/**
 * Notice fixtures (WP-17e): real notices table, a service wired to the test ApplyService.
 */
abstract class NoticesTestCase extends RestTestCase {

	/** @var NoticeRepository */
	protected $notices;

	/** @var NoticeService */
	protected $svc;

	public function set_up() {
		parent::set_up();
		global $wpdb;
		$this->notices = new NoticeRepository();
		$wpdb->query( 'DELETE FROM ' . $this->notices->table() ); // phpcs:ignore
		delete_option( NoticeService::GENERATION );
		$apply     = $this->apply;
		$this->svc = new NoticeService( $this->notices, new Lock( new LockRepository() ), static function () use ( $apply ) {
			return $apply;
		} );
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . $this->notices->table() ); // phpcs:ignore
		delete_metadata( 'user', 0, Options::USER_META_NOTICE_STATE, '', true );
		parent::tear_down();
	}

	protected function rows() {
		global $wpdb;
		return $wpdb->get_results( 'SELECT * FROM ' . $this->notices->table() . ' ORDER BY id ASC', ARRAY_A ); // phpcs:ignore
	}

	protected function second_admin() {
		$id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $id );
		}
		return $id;
	}
}
