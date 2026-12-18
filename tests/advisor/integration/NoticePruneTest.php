<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/NoticesTestCase.php';

use BuddyBot\Advisor\Notifications\NoticeService;
use BuddyBot\Advisor\Support\Clock;

/**
 * Notice prune (WP-17e): NTF-030 ages, NTF-031 500-row cap, open manual tasks kept.
 *
 * @covers-req NTF-030
 * @covers-req NTF-031
 */
class NoticePruneTest extends NoticesTestCase {

	private function seed( $type, $level, $days, array $over = array() ) {
		global $wpdb;
		$at = gmdate( 'Y-m-d H:i:s', Clock::now() - $days * DAY_IN_SECONDS );
		$wpdb->insert( // phpcs:ignore
			$this->notices->table(),
			$over + array(
				'type'        => $type,
				'level'       => $level,
				'dedupe_key'  => $type . ':' . wp_generate_password( 8, false ),
				'title'       => 't',
				'created_gmt' => $at,
				'updated_gmt' => $at,
			)
		);
		return (int) $wpdb->insert_id;
	}

	public function test_ages() {
		$old = gmdate( 'Y-m-d H:i:s', Clock::now() - 40 * DAY_IN_SECONDS );
		$gone = array(
			$this->seed( 'review_ready', 'info', 40, array( 'read_gmt' => $old, 'user_id' => 5 ) ),
			$this->seed( 'health_issue', 'warning', 10, array( 'dismissed_gmt' => gmdate( 'Y-m-d H:i:s', Clock::now() - 8 * DAY_IN_SECONDS ) ) ),
			$this->seed( 'review_ready', 'info', 91 ),
			$this->seed( 'run_failed', 'error', 181 ),
		);
		$kept = array(
			$this->seed( 'review_ready', 'info', 89 ),
			$this->seed( 'run_failed', 'error', 170 ),
			$this->seed( 'manual_task', 'info', 400 ),
			$this->seed( 'health_issue', 'warning', 3, array( 'dismissed_gmt' => Clock::now_gmt() ) ),
		);
		$res = $this->svc->prune();
		$this->assertSame( 4, $res['aged'] );
		$ids = array_map( 'intval', array_column( $this->rows(), 'id' ) );
		$this->assertSame( $kept, $ids );
		$this->assertEmpty( array_intersect( $gone, $ids ) );
	}

	public function test_row_cap_removes_read_first_and_keeps_open_tasks() {
		$task = $this->seed( 'manual_task', 'info', 5 );
		$read = $this->seed( 'review_ready', 'info', 1, array( 'read_gmt' => Clock::now_gmt(), 'user_id' => 3 ) );
		for ( $i = 0; $i < NoticeService::ROW_CAP + 3; $i++ ) {
			$this->seed( 'review_ready', 'info', 2 );
		}
		$res = $this->svc->prune();
		$this->assertSame( 5, $res['capped'] );
		$ids = array_map( 'intval', array_column( $this->rows(), 'id' ) );
		$this->assertCount( NoticeService::ROW_CAP, $ids );
		$this->assertContains( $task, $ids, 'open manual task kept' );
		$this->assertNotContains( $read, $ids, 'read row removed first' );
	}
}
