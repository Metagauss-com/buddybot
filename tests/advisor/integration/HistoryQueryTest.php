<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/SuggestionsTestCase.php';

use BuddyBot\Advisor\Suggestions\HistoryQuery;

/**
 * SUG-175 decision history (TST-159 part): filters, retention, CSV guard, no post text.
 *
 * @covers-req SUG-175
 * @covers-req TST-159
 */
class HistoryQueryTest extends SuggestionsTestCase {

	private $days = 30;

	private $n = 0;

	private function history() {
		return new HistoryQuery(
			$this->repo,
			function () {
				return $this->days;
			}
		);
	}

	private function row( array $over ) {
		++$this->n;
		return $this->repo->insert(
			$over + array(
				'run_id'        => 1,
				'plan_item_key' => 'h' . $this->n,
				'type'          => 'edit_existing',
				'status'        => 'applied',
				'post_id'       => 0,
				'decided_by'    => 0,
				'decided_gmt'   => '2027-01-10 10:00:00',
				'reasoning'     => 'SECRET REASONING',
				'input_values'  => array( 'who' => 'SECRET INPUT' ),
			)
		);
	}

	public function test_filters_actions_and_retention() {
		$u    = self::factory()->user->create( array( 'display_name' => 'Editor Ann' ) );
		$pid  = self::factory()->post->create(
			array(
				'post_title'   => 'Widget care',
				'post_content' => 'SECRET CONTENT',
			)
		);
		$a    = $this->row(
			array(
				'post_id'      => $pid,
				'decided_by'   => $u,
				'ops_total'    => 3,
				'ops_applied'  => 2,
				'outcome_json' => array( 'verdict' => 'improved' ),
			)
		);
		$d    = $this->row(
			array(
				'status'         => 'discarded_permanent',
				'discard_mode'   => 'permanent',
				'discard_reason' => 'not_relevant',
				'decided_gmt'    => '2027-01-05 10:00:00',
			)
		);
		$t    = $this->row( array( 'type' => 'manual_task' ) );
		$un   = $this->row( array( 'undone_gmt' => '2027-01-11 00:00:00' ) );
		$old  = $this->row( array( 'decided_gmt' => '2026-11-01 00:00:00' ) );
		$open = $this->row(
			array(
				'status'      => 'proposed',
				'decided_gmt' => null,
			)
		);
		$res  = $this->history()->list( array(), 1, 50 );
		$this->assertSame( 4, $res['total'] );
		$by = array_column( $res['rows'], null, 'id' );
		$this->assertSame( array( $un, $t, $a, $d ), array_keys( $by ) );
		$this->assertSame( 'partial', $by[ $a ]['action'] );
		$this->assertSame( '2/3', $by[ $a ]['scope'] );
		$this->assertSame( 'Editor Ann', $by[ $a ]['user'] );
		$this->assertSame( 'Widget care', $by[ $a ]['post_title'] );
		$this->assertSame( 'improved', $by[ $a ]['verdict'] );
		$this->assertSame( 'discarded', $by[ $d ]['action'] );
		$this->assertSame( 'permanent:not_relevant', $by[ $d ]['scope'] );
		$this->assertSame( 'task_done', $by[ $t ]['action'] );
		$this->assertSame( 'undone', $by[ $un ]['action'] );
		$this->assertArrayNotHasKey( $old, $by, 'outside 30-day retention' );
		$this->assertArrayNotHasKey( $open, $by, 'not decided' );

		$this->days = 365;
		$this->assertSame( 5, $this->history()->list( array(), 1, 50 )['total'], 'longer plan retention' );
		$this->days = 30;

		$this->assertSame( array( $a ), array_column( $this->history()->list( array( 'user_id' => $u ), 1, 50 )['rows'], 'id' ) );
		$this->assertSame( array( $a ), array_column( $this->history()->list( array( 'post_id' => $pid ), 1, 50 )['rows'], 'id' ) );
		$this->assertSame( array( $a ), array_column( $this->history()->list( array( 'verdict' => 'improved' ), 1, 50 )['rows'], 'id' ) );
		$this->assertSame( array( $t ), array_column( $this->history()->list( array( 'type' => 'manual_task' ), 1, 50 )['rows'], 'id' ) );
		$this->assertSame( array( $d ), array_column( $this->history()->list( array( 'to' => '2027-01-06' ), 1, 50 )['rows'], 'id' ) );
		$this->assertSame( 3, $this->history()->list( array( 'from' => '2027-01-08' ), 1, 50 )['total'] );
		$page2 = $this->history()->list( array(), 2, 3 );
		$this->assertSame( array( $d ), array_column( $page2['rows'], 'id' ) );
		$this->assertSame( 4, $page2['total'] );
	}

	public function test_csv_header_guard_and_no_post_text() {
		$pid = self::factory()->post->create(
			array(
				'post_title'   => '=HYPERLINK("http://evil.example")',
				'post_content' => 'SECRET CONTENT',
			)
		);
		$u   = self::factory()->user->create( array( 'display_name' => '@admin "boss"' ) );
		$this->row(
			array(
				'post_id'    => $pid,
				'decided_by' => $u,
			)
		);
		$csv   = $this->history()->csv( array() );
		$lines = explode( "\r\n", trim( $csv ) );
		$this->assertSame( '"id","decided_gmt","action","type","user_id","user","post_id","post_title","scope","verdict"', $lines[0] );
		$this->assertCount( 2, $lines );
		$this->assertStringContainsString( "\"'=HYPERLINK(\"\"http://evil.example\"\")\"", $lines[1] );
		$this->assertStringContainsString( "\"'@admin \"\"boss\"\"\"", $lines[1] );
		foreach ( array( 'SECRET CONTENT', 'SECRET REASONING', 'SECRET INPUT' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $csv );
		}
		$this->assertSame( '"\'-1"', HistoryQuery::csv_cell( '-1' ) );
		$this->assertSame( '"\'+x"', HistoryQuery::csv_cell( '+x' ) );
		$this->assertSame( '"a b"', HistoryQuery::csv_cell( "a\nb" ) );
	}

	public function test_cli_export_uses_the_same_csv() {
		$this->row( array( 'decided_gmt' => '2027-01-14 00:00:00' ) );
		$csv = \BuddyBot\Advisor\Cli\Suggestion_Commands::history_export_data( array( 'format' => 'csv' ) );
		$this->assertStringStartsWith( '"id","decided_gmt","action"', $csv );
		$this->assertStringNotContainsString( 'SECRET', $csv );
	}
}
