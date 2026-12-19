<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/RestTestCase.php';

use BuddyBot\Advisor\Cli\DemoCommand;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\LogRepository;
use BuddyBot\Advisor\Storage\Repository\NoticeRepository;
use BuddyBot\Advisor\Storage\Repository\RunRepository;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;

/**
 * WP-QA-b: guarded demo seed (refusal, idempotency, clear scope, REST shapes per role).
 */
class DemoCommandTest extends RestTestCase {

	public function tear_down() {
		if ( null !== DemoCommand::manifest() ) {
			DemoCommand::$allow = true;
			DemoCommand::clear_data();
		}
		DemoCommand::$allow = null;
		parent::tear_down();
	}

	public function test_refuses_without_local_environment_and_constant() {
		DemoCommand::$allow = null;
		$this->assertFalse( defined( 'BBAI_DEMO' ), 'the test site never defines BBAI_DEMO' );
		$this->assertNotSame( '', DemoCommand::refusal() );
		$before = ( new SuggestionRepository() )->count_rows();
		try {
			DemoCommand::seed_data();
			$this->fail( 'seed_data must refuse' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'refused', $e->getMessage() );
		}
		$this->assertNull( DemoCommand::manifest() );
		$this->assertSame( $before, ( new SuggestionRepository() )->count_rows() );
		$this->assertFalse( get_option( Options::CONSENT, false ) );
	}

	public function test_seed_is_idempotent_and_covers_every_status() {
		DemoCommand::$allow = true;
		$caps  = get_role( 'editor' )->capabilities;
		$first = DemoCommand::seed_data( false, $this->admin );
		$count = ( new SuggestionRepository() )->count_rows();
		$again = DemoCommand::seed_data( false, $this->admin );
		$this->assertSame( $first['keys'], $again['keys'] );
		$this->assertSame( $count, ( new SuggestionRepository() )->count_rows() );
		$this->assertCount( 14, $first['ids']['suggestions'] );
		$this->assertCount( 13, $first['ids']['posts'] );
		$this->assertCount( 3, $first['ids']['runs'] ); // Done, failed and today's refresh run.
		$this->assertCount( 8, $first['ids']['notices'] );
		$this->assertCount( 8, $first['ids']['logs'] );
		$this->assertNotEmpty( $first['ids']['ledger'] );
		$this->assertNotEmpty( $first['ids']['snapshots'] );
		$by = ( new SuggestionRepository() )->count_by_status();
		foreach ( array( 'proposed', 'needs_input', 'stale', 'applied', 'discarded_idea', 'superseded' ) as $st ) {
			$this->assertGreaterThan( 0, (int) ( $by[ $st ] ?? 0 ), $st );
		}
		$this->assertSame( $caps, get_role( 'editor' )->capabilities, 'roles unchanged' );

		$reset = DemoCommand::seed_data( true, $this->admin );
		$this->assertSame( $count, ( new SuggestionRepository() )->count_rows() );
		$this->assertSame( array_map( 'count', $first['ids'] ), array_map( 'count', $reset['ids'] ) );
	}

	public function test_clear_leaves_non_demo_rows_and_restores_options() {
		$real_post   = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$real_sug    = \BuddyBot\Advisor\Tests\Doubles\ApplyKit::plain( 'manual_task' );
		$real_notice = ( new NoticeRepository() )->insert_or_merge(
			array(
				'dedupe_key' => 'real:1',
				'type'       => 'review_ready',
				'title'      => 'Real',
			)
		);
		$real_log    = ( new LogRepository() )->insert(
			array(
				'channel' => 'runner',
				'code'    => 'real',
				'message' => 'Real row.',
			)
		);
		$real_run    = ( new RunRepository() )->create( array( 'trigger_type' => 'manual' ) );
		update_option( Options::BUDGET, array( 'month_cap_micros' => 7 ), false );

		DemoCommand::$allow = true;
		$m = DemoCommand::seed_data( false, $this->admin );
		$this->assertSame( 25000000, get_option( Options::BUDGET )['month_cap_micros'] );
		$this->assertGreaterThan( 0, DemoCommand::clear_data() );

		$this->assertNull( DemoCommand::manifest() );
		$this->assertNotNull( get_post( $real_post ) );
		$this->assertNotNull( ( new SuggestionRepository() )->find( $real_sug ) );
		$this->assertNotNull( ( new NoticeRepository() )->find( $real_notice ) );
		$this->assertNotNull( ( new LogRepository() )->find( $real_log ) );
		$this->assertNotNull( ( new RunRepository() )->find( (int) $real_run['id'] ) );
		foreach ( $m['ids']['suggestions'] as $id ) {
			$this->assertNull( ( new SuggestionRepository() )->find( $id ) );
		}
		foreach ( $m['ids']['posts'] as $id ) {
			$this->assertNull( get_post( $id ) );
		}
		$this->assertSame( array( 'month_cap_micros' => 7 ), get_option( Options::BUDGET ) );
		$this->assertFalse( get_option( Options::CONSENT, false ) );
		$this->assertSame( 'missing', ( new \BuddyBot\Advisor\Support\Secret_Store() )->status( 'provider:anthropic' ) );
	}

	public function test_rest_routes_return_seeded_rows_and_roles_are_unchanged() {
		DemoCommand::$allow = true;
		$m = DemoCommand::seed_data( false, $this->admin );

		$res = $this->req( 'GET', '/suggestions', null, true, array( 'per_page' => 50 ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertCount( 14, $res->get_data() );
		foreach ( array( 'id', 'type', 'status', 'title', 'post_id' ) as $k ) {
			$this->assertArrayHasKey( $k, $res->get_data()[0] );
		}
		$one = $this->req( 'GET', '/suggestions/' . $m['keys']['suggestion_long'] );
		$this->assertSame( 200, $one->get_status() );
		$this->assertSame( 'edit_existing', $one->get_data()['type'] );
		$this->assertGreaterThan( 150, strlen( $one->get_data()['title'] ) );
		$pre = $this->req( 'GET', '/suggestions/' . $m['keys']['suggestion_long'] . '/preview' );
		$this->assertSame( 200, $pre->get_status() );
		$this->assertSame( 'ok', $pre->get_data()['ops'][0]['status'] );
		$sens = $this->req( 'GET', '/suggestions/' . $m['keys']['suggestion_sensitive'] )->get_data();
		$this->assertSame( 'needs_input', $sens['status'] );

		$runs = $this->req( 'GET', '/runs' );
		$this->assertSame( 200, $runs->get_status() );
		$statuses = array_column( $runs->get_data(), 'status' );
		$this->assertContains( 'completed', $statuses );
		$this->assertContains( 'failed', $statuses );
		$failed = $this->req( 'GET', '/runs/' . $m['keys']['run_failed'] )->get_data();
		$this->assertSame( 'provider_unavailable', $failed['error_code'] );
		$this->assertGreaterThan( 0, $failed['stage_counts']['failed'] );

		$logs = $this->req( 'GET', '/logs', null, true, array( 'level' => 'debug' ) );
		$this->assertSame( 200, $logs->get_status() );
		$this->assertGreaterThanOrEqual( 8, (int) $logs->get_headers()['X-WP-Total'] );

		$hist = $this->req( 'GET', '/history' );
		$this->assertSame( 200, $hist->get_status() );
		$actions = array_unique( array_column( $hist->get_data(), 'action' ) );
		sort( $actions );
		$this->assertSame( array( 'applied', 'discarded', 'partial', 'regenerated', 'task_done', 'undone' ), $actions );

		$dash = $this->req( 'GET', '/dashboard' );
		$this->assertSame( 200, $dash->get_status() );
		$d = $dash->get_data();
		$this->assertGreaterThan( 0, $d['kpis']['clicks_w0'] );
		// Free plan (H-03): the premium lists are empty and flagged locked; the demo rows stay in the database.
		$this->assertSame( 0, $d['opportunities']['losing_traffic']['count'] );
		$this->assertTrue( $d['opportunities']['losing_traffic']['locked'] );
		$this->assertSame( 0, $d['opportunities']['competing_pages']['count'] );
		$this->assertTrue( $d['opportunities']['competing_pages']['locked'] );
		$this->assertGreaterThan( 0, $d['opportunities']['close_to_page_one']['count'] );
		$this->assertSame( $m['keys']['run_failed'], $d['status']['last_run']['id'] );

		$out      = $this->req( 'GET', '/outcomes' )->get_data();
		$verdicts = array_unique( array_column( $out['rows'], 'verdict' ) );
		sort( $verdicts );
		$this->assertSame( array( 'declined', 'flat', 'improved', 'insufficient_data' ), $verdicts );

		// Per role: a subscriber still gets nothing.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		foreach ( array( '/suggestions', '/runs', '/logs', '/history', '/dashboard' ) as $path ) {
			$this->assertContains( $this->req( 'GET', $path )->get_status(), array( 401, 403 ), $path );
		}
	}
}
