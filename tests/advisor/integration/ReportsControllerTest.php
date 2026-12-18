<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/RestTestCase.php';

use BuddyBot\Advisor\Storage\Repository\LedgerRepository;
use BuddyBot\Advisor\Support\Clock;

/**
 * Report routes (WP-17c): outcomes, history (retention), CSV export (BOM, header, injection
 * guard, kinds, 6/hour, no temp files), SEO status.
 *
 * @covers-req SUG-170
 * @covers-req SUG-175
 */
class ReportsControllerTest extends RestTestCase {

	private $n = 0;

	private function decided( array $over ) {
		++$this->n;
		return $this->repo->insert(
			$over + array(
				'run_id'        => 1,
				'plan_item_key' => 'r' . $this->n,
				'type'          => 'edit_existing',
				'status'        => 'applied',
				'post_id'       => 0,
				'decided_by'    => $this->admin,
				'decided_gmt'   => Clock::now_gmt( -DAY_IN_SECONDS ),
				'reasoning'     => 'SECRET REASONING',
			)
		);
	}

	public function test_outcomes_shape_and_filters() {
		$a = $this->decided( array( 'outcome_json' => array( 'verdict' => 'improved', 'change_kind' => 'title', 'measured_gmt' => Clock::now_gmt(), 'queries' => array( array( 'q' => 'secret query' ) ) ) ) );
		$this->decided( array( 'outcome_json' => array( 'verdict' => 'flat', 'change_kind' => 'title', 'measured_gmt' => Clock::now_gmt() ) ) );
		$res = $this->req( 'GET', '/outcomes', null, false );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( '2', $res->get_headers()['X-WP-Total'] );
		$data = $res->get_data();
		$this->assertIsArray( $data['summary'] );
		$this->assertSame( array( 'suggestion_id', 'verdict', 'change_kind', 'before', 'after', 'site_trend_pct', 'queries', 'confounders', 'measured_gmt', 'type', 'post_id', 'post_title', 'edit_link' ), array_keys( $data['rows'][0] ) );
		$this->assertStringNotContainsString( 'secret query', wp_json_encode( $data ) );
		$one = $this->req( 'GET', '/outcomes', null, false, array( 'verdict' => 'improved' ) )->get_data()['rows'];
		$this->assertSame( array( $a ), array_column( $one, 'suggestion_id' ) );
		$this->assertSame( 400, $this->req( 'GET', '/outcomes', null, false, array( 'verdict' => 'great' ) )->get_status() );
	}

	public function test_history_shape_and_retention() {
		$a = $this->decided( array() );
		$this->decided( array( 'decided_gmt' => Clock::now_gmt( -400 * DAY_IN_SECONDS ) ) );
		$this->decided( array( 'status' => 'discarded_idea', 'discard_mode' => 'idea' ) );
		$res = $this->req( 'GET', '/history', null, false );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( '2', $res->get_headers()['X-WP-Total'], 'row older than the plan retention is hidden' );
		$this->assertSame( array( 'id', 'decided_gmt', 'action', 'type', 'user_id', 'user', 'post_id', 'post_title', 'scope', 'verdict', 'edit_link' ), array_keys( $res->get_data()[0] ) );
		$applied = $this->req( 'GET', '/history', null, false, array( 'action' => 'applied' ) )->get_data();
		$this->assertSame( array( $a ), array_column( $applied, 'id' ) );
		$this->assertStringNotContainsString( 'SECRET', wp_json_encode( $res->get_data() ) );
	}

	public function test_export_csv_bom_header_injection_and_limit() {
		$pid = self::factory()->post->create( array( 'post_title' => '=1+1', 'post_content' => 'SECRET CONTENT' ) );
		$this->decided( array( 'post_id' => $pid ) );
		foreach ( array( '+x', '-x', '@x', "\tx" ) as $i => $t ) {
			$this->decided( array( 'post_id' => self::factory()->post->create( array( 'post_title' => $t ) ), 'title' => $t ) );
		}
		( new LedgerRepository() )->reserve( array( 'run_id' => 1, 'usage_date' => gmdate( 'Y-m-d', Clock::now() ), 'provider' => 'openai', 'model' => 'm', 'unit' => 'usd_micros', 'cost_micros' => 10 ) );
		$tmp_before = glob( sys_get_temp_dir() . '/*' );

		$res = $this->req( 'GET', '/reports/export', null, false, array( 'kind' => 'history' ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertStringStartsWith( 'text/csv', $res->get_headers()['Content-Type'] );
		$csv = $res->get_data();
		$this->assertStringStartsWith( "\xEF\xBB\xBF\"id\",\"decided_gmt\",\"action\"", $csv );
		foreach ( array( "\"'=1+1\"", "\"'+x\"", "\"'-x\"", "\"'@x\"" ) as $cell ) {
			$this->assertStringContainsString( $cell, $csv );
		}
		$this->assertStringNotContainsString( 'SECRET', $csv );

		$sug = $this->req( 'GET', '/reports/export', null, false, array( 'kind' => 'suggestions' ) )->get_data();
		$this->assertStringStartsWith( "\xEF\xBB\xBF\"id\",\"created_gmt\",\"type\"", $sug );
		$this->assertStringContainsString( "\"'+x\"", $sug );
		$this->assertStringContainsString( "\"'\tx\"", $sug, 'tab guarded (post titles lose it, suggestion titles keep it)' );
		$this->assertStringNotContainsString( 'SECRET', $sug );
		$this->assertStringStartsWith( "\xEF\xBB\xBF\"suggestion_id\"", $this->req( 'GET', '/reports/export', null, false, array( 'kind' => 'outcomes' ) )->get_data() );
		$led = $this->req( 'GET', '/reports/export', null, false, array( 'kind' => 'ledger' ) )->get_data();
		$this->assertStringContainsString( '"usd_micros","1"', $led );
		$this->assertSame( $tmp_before, glob( sys_get_temp_dir() . '/*' ), 'no temp files' );

		$this->assertSame( 400, $this->req( 'GET', '/reports/export', null, false, array( 'kind' => 'posts' ) )->get_status() );
		$this->assertSame( 400, $this->req( 'GET', '/reports/export', null, false, array( 'kind' => 'history', 'format' => 'json' ) )->get_status() );
	}

	public function test_export_six_per_hour() {
		for ( $i = 0; $i < 6; $i++ ) {
			$this->assertSame( 200, $this->req( 'GET', '/reports/export', null, false, array( 'kind' => 'ledger' ) )->get_status() );
		}
		$this->assertSame( 429, $this->req( 'GET', '/reports/export', null, false, array( 'kind' => 'ledger' ) )->get_status() );
		$this->clock->advance( 3601 );
		$this->assertSame( 200, $this->req( 'GET', '/reports/export', null, false, array( 'kind' => 'ledger' ) )->get_status() );
	}

	public function test_seo_status_shape() {
		$data = $this->req( 'GET', '/seo/status', null, false )->get_data();
		$this->assertSame( array( 'adapter', 'detected', 'writable_fields' ), array_keys( $data ) );
		$this->assertSame( 'none', $data['adapter'] );
	}
}
