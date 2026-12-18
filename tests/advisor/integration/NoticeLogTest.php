<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Repository\LogRepository;
use BuddyBot\Advisor\Storage\Repository\NoticeRepository;
use BuddyBot\Advisor\Support\Clock;

class NoticeLogTest extends RealTablesTestCase {

	public function set_up() {
		parent::set_up();
		$this->assertTrue( Migrator::ensure() );
	}

	public function test_notice_merge_list_read_prune_privacy() {
		$r = new NoticeRepository();
		Clock::freeze( strtotime( '2026-01-01 00:00:00 UTC' ) );
		$a = $r->insert_or_merge( array( 'type' => 'run_failed', 'level' => 'error', 'dedupe_key' => 'run_failed:x:1', 'actions' => array( array( 'id' => 'retry' ) ) ) );
		$this->assertSame( $a, $r->insert_or_merge( array( 'type' => 'run_failed', 'level' => 'error', 'dedupe_key' => 'run_failed:x:1' ) ) );
		$this->assertSame( 2, $r->find( $a )['occurrences'] );
		$this->assertSame( array( array( 'id' => 'retry' ) ), $r->find( $a )['actions'] );
		$u = $r->insert_or_merge( array( 'type' => 'review_ready', 'dedupe_key' => 'rr:1', 'user_id' => 5 ) );
		$m = $r->insert_or_merge( array( 'type' => 'manual_task', 'dedupe_key' => 'mt:1' ) );
		$this->assertCount( 3, $r->list_for_user( 5, true, 10, 0 ) );
		$this->assertCount( 2, $r->list_for_user( 6, true, 10, 0 ) );
		$this->assertFalse( $r->mark_read( $a ) ); // Broadcast rows: read state is per-user meta.
		$this->assertTrue( $r->mark_read( $u ) );
		$this->assertCount( 2, $r->list_for_user( 5, true, 10, 0 ) );
		$prune = $r->prune_ids( '2026-08-01 00:00:00' ); // >180 d: error unread + read user row; manual task never.
		$this->assertSame( array( $a, $u ), $prune );
		$this->assertSame( array( $u ), $r->prune_ids( '2026-02-15 00:00:00' ) );
		$this->assertNotContains( $m, $r->prune_ids( '2030-01-01 00:00:00' ) );
		$this->assertCount( 1, $r->user_refs( 5, 10, 0 ) );
		$this->assertSame( 1, $r->anonymise_user( 5 ) );
		$this->assertNull( $r->find( $u ) );
		$this->expectException( \InvalidArgumentException::class );
		$r->insert_or_merge( array( 'type' => 'run_failed' ) );
	}

	public function test_log_insert_query_prune() {
		$r = new LogRepository();
		Clock::freeze( strtotime( '2026-01-01 00:00:00 UTC' ) );
		$d = $r->insert( array( 'level' => 100, 'channel' => 'runner', 'code' => 'A', 'message' => str_repeat( 'é', 600 ), 'context' => array( 'k' => 'v' ) ) );
		$e = $r->insert( array( 'level' => 400, 'channel' => 'storage', 'code' => 'B', 'run_id' => 2 ) );
		$row = $r->find( $d );
		$this->assertSame( 500, mb_strlen( $row['message'] ) );
		$this->assertSame( array( 'k' => 'v' ), $row['context'] );
		$this->assertSame( array( $e ), array_column( $r->query( array( 'level' => 300 ), 10, 0 ), 'id' ) );
		$this->assertSame( array( $e, $d ), array_column( $r->query( array(), 10, 0 ), 'id' ) );
		$this->assertSame( array( $e ), array_column( $r->query( array( 'run_id' => 2, 'code' => 'B', 'channel' => 'storage' ), 10, 0 ), 'id' ) );
		$this->assertSame( 2, $r->count_rows() );
		$this->assertSame( array( $d ), $r->prune_ids( array( 100 => '2026-01-02 00:00:00', 400 => '2025-01-01 00:00:00' ) ) );
		$this->assertSame( array(), $r->prune_ids( array() ) );
	}
}
