<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Providers\Catalogue;
use BuddyBot\Advisor\Providers\Cost_Estimate;
use BuddyBot\Advisor\Providers\Ledger_Writer;
use BuddyBot\Advisor\Providers\Request;
use BuddyBot\Advisor\Providers\Result;
use BuddyBot\Advisor\Providers\Usage;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Repository\LedgerRepository;

/**
 * @covers-req AIP-112
 * @covers-req AIP-120
 * @covers-req AIP-121
 * @covers-req AIP-123
 * @covers-req AIP-124
 * @covers-req JOB-124
 */
class LedgerWriterTest extends RealTablesTestCase {

	/** @var LedgerRepository */
	private $repo;

	/** @var Catalogue */
	private $cat;

	/** @var int */
	private $now;

	/** @var int[] */
	private $orphans = array();

	public function set_up() {
		parent::set_up();
		$this->assertTrue( Migrator::ensure() );
		$this->repo = new LedgerRepository();
		Catalogue::reset_cache();
		$this->cat = new Catalogue();
		$this->now = strtotime( '2026-12-14 23:30:00 UTC' );
		update_option( 'timezone_string', 'Asia/Kolkata' );
	}

	public function tear_down() {
		update_option( 'timezone_string', '' );
		parent::tear_down();
	}

	private function writer() {
		$orphans = &$this->orphans;
		return new Ledger_Writer(
			$this->repo,
			$this->cat,
			function () {
				return $this->now;
			},
			function ( $job_id ) use ( &$orphans ) {
				return in_array( $job_id, $orphans, true );
			}
		);
	}

	private function req( $job = 1, $attempt = 1, $stage = 'section' ) {
		return Request::from_array( array( 'run_id' => 7, 'job_id' => $job, 'attempt' => $attempt, 'stage' => $stage, 'tier' => 'draft', 'system' => 'SECRET PROMPT TEXT' ) );
	}

	private function est( $expected = 5000 ) {
		$e                  = new Cost_Estimate();
		$e->expected_micros = $expected;
		$e->max_micros      = $expected * 2;
		$e->tokens_in       = 400;
		$e->tokens_out      = 100;
		return $e;
	}

	public function test_reserve_settle_writes_answering_model_and_site_date() {
		$w     = $this->writer();
		$m     = $this->cat->model( 'anthropic', 'claude-opus-5-5' );
		$id    = $w->reserve( $this->req(), $m, 'anthropic', $this->est() );
		$row   = $this->repo->find( $id );
		$this->assertSame( 'reserved', $row['status'] );
		$this->assertSame( '2026-12-15', $row['usage_date'] ); // 23:30 UTC = 05:00 next day in Kolkata.
		$this->assertSame( 5000, $row['cost_micros'] );
		$this->assertSame( 'execute', $row['purpose'] );
		global $wpdb;
		$prev = $wpdb->suppress_errors( true );
		$this->assertSame( 0, $w->reserve( $this->req(), $m, 'anthropic', $this->est() ), 'duplicate job/attempt' );
		$wpdb->suppress_errors( $prev );

		$res             = new Result();
		$res->model      = 'claude-sonnet-5-5';
		$res->provider   = 'anthropic';
		$res->usage      = Usage::from_array( array( 'input' => 1000, 'output' => 500, 'cached_read' => 10, 'reasoning' => 3 ) );
		$res->request_id = str_repeat( 'r', 150 );
		$res->raw_text   = 'RESPONSE TEXT';
		$this->assertTrue( $w->settle( $id, $res, $m ) );
		$row = $this->repo->find( $id );
		$this->assertSame( 'settled', $row['status'] );
		$this->assertSame( 'claude-sonnet-5-5', $row['model'] );
		$this->assertSame( 7001, $row['cost_micros'] ); // 7000 + 10 cached x 100,000 / 1e6 = 1.
		$this->assertSame( 7001, $res->cost_micros );
		$this->assertSame( 0, $row['cost_estimated'] );
		$this->assertSame( '2026-12-17.2', $row['price_version'] );
		$this->assertSame( 100, strlen( $row['request_id'] ) );
		$this->assertSame( 10, $row['tokens_cache_read'] );
		$this->assertSame( 3, $row['tokens_reasoning'] );
		$this->assertFalse( $w->settle( $id, $res, $m ), 'CAS: already settled' );
		foreach ( $row as $v ) {
			$this->assertStringNotContainsString( 'SECRET PROMPT', (string) $v );
			$this->assertStringNotContainsString( 'RESPONSE TEXT', (string) $v );
		}
	}

	public function test_missing_usage_uses_chars_and_flags_estimated() {
		$w           = $this->writer();
		$m           = $this->cat->model( 'anthropic', 'claude-sonnet-5-5' );
		$id          = $w->reserve( $this->req( 2 ), $m, 'anthropic', $this->est() );
		$res         = new Result();
		$res->model  = 'claude-sonnet-5-5';
		$res->raw_text = str_repeat( 'a', 400 );
		$w->settle( $id, $res, $m );
		$row = $this->repo->find( $id );
		$this->assertSame( 1, $row['cost_estimated'] );
		$this->assertSame( 100, $row['tokens_out'] );
		$this->assertSame( 400, $row['tokens_in'] );
	}

	public function test_fail_with_and_without_usage() {
		$w  = $this->writer();
		$m  = $this->cat->model( 'anthropic', 'claude-sonnet-5-5' );
		$a  = $w->reserve( $this->req( 3 ), $m, 'anthropic', $this->est() );
		$this->assertTrue( $w->fail( $a, Usage::from_array( array( 'input' => 1000, 'output' => 500 ) ), $m, 'req-1', 400 ) );
		$b  = $w->reserve( $this->req( 4 ), $m, 'anthropic', $this->est() );
		$this->assertTrue( $w->void( $b ) );
		$this->assertSame( 'failed', $this->repo->find( $a )['status'] );
		$this->assertSame( 7000, $this->repo->find( $a )['cost_micros'] );
		$this->assertSame( 'void', $this->repo->find( $b )['status'] );
		$this->assertSame( 7000, $this->repo->sum_for_run( 7, 'usd_micros' ) );
		$this->assertSame( 1500, $this->repo->sum_tokens_for_run( 7 ) );
	}

	public function test_void_stale_rules() {
		$w = $this->writer();
		$m = $this->cat->model( 'anthropic', 'claude-sonnet-5-5' );
		$this->now = strtotime( '2026-12-10 10:00:00 UTC' );
		$sync   = $w->reserve( $this->req( 10 ), $m, 'anthropic', $this->est() );
		$batch  = $w->reserve( $this->req( 11 ), $m, 'anthropic', $this->est(), true );
		$orphan = $w->reserve( $this->req( 12 ), $m, 'anthropic', $this->est( 4242 ) );
		$this->orphans = array( 12 );
		$fresh_now     = $this->now + 600;
		$this->assertSame( 0, $w->void_stale( $fresh_now ) );
		$this->assertSame( 1, $w->void_stale( $this->now + 1000 ) );
		$this->assertSame( 'void', $this->repo->find( $sync )['status'] );
		$this->assertSame( 'reserved', $this->repo->find( $batch )['status'] );
		$this->assertSame( 'reserved', $this->repo->find( $orphan )['status'] );
		$this->assertSame( 1, $w->void_stale( $this->now + 86401 ) );
		$o = $this->repo->find( $orphan );
		$this->assertSame( 'settled', $o['status'] );
		$this->assertSame( 1, $o['cost_estimated'] );
		$this->assertSame( 4242, $o['cost_micros'] );
		$this->assertSame( 'reserved', $this->repo->find( $batch )['status'] );
		$this->assertSame( 1, $w->void_stale( $this->now + 172801 ) );
		$this->assertSame( 'void', $this->repo->find( $batch )['status'] );
		$this->assertCount( 0, $this->repo->stale_reserved( '2030-01-01 00:00:00', 10 ) );
	}

	public function test_rollup_collapses_and_is_idempotent() {
		$w = $this->writer();
		$m = $this->cat->model( 'anthropic', 'claude-sonnet-5-5' );
		$this->now = strtotime( '2026-06-05 10:00:00 UTC' );
		$ids       = array();
		foreach ( array( array( 20, 'section' ), array( 21, 'outline' ), array( 22, 'digest' ) ) as $j ) {
			$id    = $w->reserve( $this->req( $j[0], 1, $j[1] ), $m, 'anthropic', $this->est() );
			$res   = new Result();
			$res->model = $m->id;
			$res->usage = Usage::from_array( array( 'input' => 1000, 'output' => 500 ) );
			$w->settle( $id, $res, $m );
			$ids[] = $id;
		}
		$this->now = strtotime( '2026-06-20 10:00:00 UTC' );
		$recent    = $w->reserve( $this->req( 23 ), $m, 'anthropic', $this->est() );
		$res       = new Result();
		$res->model = $m->id;
		$res->usage = Usage::from_array( array( 'input' => 1000, 'output' => 500 ) );
		$w->settle( $recent, $res, $m );

		$before = $this->repo->sum_cost( 'usd_micros', '2026-01-01', '2026-12-31', true );
		$this->assertSame( 28000, $before );
		$cands = $this->repo->rollup_candidates( '2026-06-10', 100 );
		$this->assertCount( 2, $cands ); // execute (2 rows) + digest.
		$now = strtotime( '2026-09-10 10:00:00 UTC' ); // 90 days after 2026-06-12.
		$this->assertSame( 1, $w->rollup( $now, 1 ) );
		$this->assertSame( 1, $w->rollup( $now, 1 ) ); // Second execute row merges into the same roll-up row.
		$this->assertSame( 1, $w->rollup( $now, 1 ) );
		$this->assertSame( 0, $w->rollup( $now ) );
		$this->assertSame( $before, $this->repo->sum_cost( 'usd_micros', '2026-01-01', '2026-12-31', true ) );
		$by = $this->repo->sum_by( 'purpose', '2026-01-01', '2026-12-31' );
		$keys = array_column( $by, 'cost_micros', 'key' );
		$this->assertSame( array( 'execute' => 7000, 'rollup' => 21000 ), $keys );
		global $wpdb;
		$rollups = $wpdb->get_results( "SELECT usage_date, request_id, cost_micros, tokens_in FROM {$this->repo->table()} WHERE purpose = 'rollup' ORDER BY request_id", ARRAY_A );
		$this->assertSame(
			array(
				array( 'usage_date' => '2026-06-01', 'request_id' => 'rollup:digest', 'cost_micros' => '7000', 'tokens_in' => '1000' ),
				array( 'usage_date' => '2026-06-01', 'request_id' => 'rollup:execute', 'cost_micros' => '14000', 'tokens_in' => '2000' ),
			),
			$rollups
		);
		foreach ( $ids as $id ) {
			$this->assertNull( $this->repo->find( $id ) );
		}
		$this->assertNotNull( $this->repo->find( $recent ) );
	}

	public function test_sum_by_groups_and_delete_ids() {
		$w = $this->writer();
		$m = $this->cat->model( 'openai', 'gpt-6.2-sol' );
		$a = $w->reserve( $this->req( 30 ), $m, 'openai', $this->est( 100 ) );
		$b = $w->reserve( $this->req( 31, 1, 'digest' ), $m, 'openai', $this->est( 50 ) );
		$by = $this->repo->sum_by( 'provider', '2026-01-01', '2026-12-31' );
		$this->assertSame( array( array( 'key' => 'openai', 'unit' => 'usd_micros', 'calls' => 2, 'tokens_in' => 800, 'tokens_out' => 200, 'cost_micros' => 150 ) ), $by );
		$this->assertCount( 1, $this->repo->sum_by( 'usage_date', '2026-01-01', '2026-12-31' ) );
		$this->assertCount( 1, $this->repo->sum_by( 'model', '2026-01-01', '2026-12-31' ) );
		$this->assertSame( 2, $this->repo->delete_ids( array( $a, $b ) ) );
		$this->expectException( \InvalidArgumentException::class );
		$this->repo->sum_by( 'request_id; DROP', '2026-01-01', '2026-12-31' );
	}

	public function test_test_purpose_has_no_job() {
		$w            = $this->writer();
		$r            = $this->req( 40 );
		$r->purpose_kind = 'test';
		$id           = $w->reserve( $r, $this->cat->model( 'openai', 'gpt-6-luna' ), 'openai', $this->est() );
		$row          = $this->repo->find( $id );
		$this->assertNull( $row['job_id'] );
		$this->assertSame( 'test', $row['purpose'] );
	}
}
