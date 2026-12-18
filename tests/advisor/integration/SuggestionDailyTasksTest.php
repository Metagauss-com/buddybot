<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/SuggestionsTestCase.php';

use BuddyBot\Advisor\Cli\Suggestion_Commands;
use BuddyBot\Advisor\Suggestions\Upkeep_Tasks;
use BuddyBot\Advisor\Tests\Doubles\ApplyKit;

/**
 * @covers-req SUG-072
 * @covers-req SUG-080
 * @covers-req SUG-005
 */
class SuggestionDailyTasksTest extends SuggestionsTestCase {

	/** @var Upkeep_Tasks */
	private $tasks;

	/** @var int */
	private $pid;

	public function set_up() {
		parent::set_up();
		$this->tasks = new Upkeep_Tasks( $this->repo, $this->machine, $this->log );
		$this->pid   = ApplyKit::post( 'block' );
	}

	private function row( $q, array $opt = array() ) {
		return ApplyKit::insert( $this->pid, array( ApplyKit::op( 'delete_block', ApplyKit::leaf( $this->pid, '2' ) ) ), $opt + array( 'query' => $q, 'title' => ucfirst( $q ) ) );
	}

	public function test_tasks_registered_through_filter() {
		$tasks = apply_filters( 'bbai_daily_tasks', array() );
		foreach ( array( 'suggestions_expire', 'suggestions_unstick', 'suggestions_reasoning' ) as $k ) {
			$this->assertArrayHasKey( $k, $tasks );
			$this->assertIsCallable( $tasks[ $k ] );
		}
	}

	public function test_expiry_with_and_without_expires_gmt() {
		$plain = $this->row( 'garden hose repair' );
		$needs = $this->row( 'kitchen knife care', array( 'needs' => array( array( 'id' => 'a', 'kind' => 'text', 'prompt' => 'p', 'why' => 'w' ) ) ) );
		$short = $this->row( 'bicycle chain oil', array( 'over' => array( 'expires_gmt' => gmdate( 'Y-m-d H:i:s', 1800000000 + DAY_IN_SECONDS ) ) ) );
		$this->assertSame( 'expired:0', $this->tasks->expire() );
		$this->clock->advance( DAY_IN_SECONDS );
		$this->assertSame( 'expired:1', $this->tasks->expire() );
		$this->assertSame( 'expired', $this->repo->find( $short )['status'] );
		$this->clock->advance( 44 * DAY_IN_SECONDS - 1 );
		$this->assertSame( 'expired:0', $this->tasks->expire() );
		$this->clock->advance( 1 );
		$this->assertSame( 'expired:2', $this->tasks->expire() );
		$this->assertSame( 'expired', $this->repo->find( $plain )['status'] );
		$this->assertSame( 'expired', $this->repo->find( $needs )['status'] );
		$this->assertSame( 'expired:0', $this->tasks->expire() );
		add_filter(
			'bbai_suggestion_ttl_days',
			static function () {
				return 1;
			}
		);
		$late = $this->row( 'window frame paint' );
		$this->clock->advance( DAY_IN_SECONDS );
		$this->assertSame( 'expired:1', $this->tasks->expire() );
		$this->assertSame( 'expired', $this->repo->find( $late )['status'] );
	}

	public function test_unstick_after_five_minutes() {
		$id = $this->row( 'laptop battery storage' );
		$this->machine->transition( $id, 'accept', array( 'user_id' => 1 ) );
		$this->clock->advance( 299 );
		$this->assertSame( 'unstuck:0', $this->tasks->unstick() );
		$this->clock->advance( 2 );
		$this->assertSame( 'unstuck:1', $this->tasks->unstick() );
		$row = $this->repo->find( $id );
		$this->assertSame( 'proposed', $row['status'] );
		$this->assertSame( 'accept_timeout', $row['last_error'] );
		$this->assertSame( 'unstuck:0', $this->tasks->unstick() );
		$this->assertCount( 1, $this->audits( 'unstick' ) );
	}

	public function test_reasoning_gate_failures_become_failed() {
		$good = $this->row( 'coffee grinder upkeep' );
		$bad  = $this->row( 'boot leather oiling', array( 'over' => array( 'reasoning' => '{"why_this_post":"x"}' ) ) );
		$this->assertSame( 'failed:1', $this->tasks->reasoning() );
		$this->assertSame( 'failed', $this->repo->find( $bad )['status'] );
		$this->assertSame( 'reasoning_invalid', $this->repo->find( $bad )['last_error'] );
		$this->assertSame( 'proposed', $this->repo->find( $good )['status'] );
		$this->assertSame( 'failed:0', $this->tasks->reasoning() );
		$this->assertSame( 'AI-SUG-115', $this->audits( 'fail' )[0]['code'] );
	}

	public function test_no_post_or_revision_written_and_cli_is_read_only() {
		$id     = $this->row( 'piano key polish' );
		$before = get_post( $this->pid );
		$this->clock->advance( 60 * DAY_IN_SECONDS );
		$this->tasks->expire();
		$this->tasks->unstick();
		$this->tasks->reasoning();
		$this->assertSame( $before->post_modified_gmt, get_post( $this->pid )->post_modified_gmt );
		$this->assertSame( $before->post_content, get_post( $this->pid )->post_content );
		$this->assertCount( 0, wp_get_post_revisions( $this->pid ) );

		$show = Suggestion_Commands::show_data( $id );
		$this->assertSame( 'expired', $show['status'] );
		$this->assertSame( 1, $show['ops'] );
		$this->assertSame( 'yes', $show['reasoning_valid'] );
		$this->assertStringNotContainsString( 'widget', strtolower( wp_json_encode( $show ) ) );
		$this->assertSame( 'not_found', Suggestion_Commands::show_data( 999999 )['error'] );
		$lines = Suggestion_Commands::transitions_data();
		$this->assertGreaterThan( 25, count( $lines ) );
		$this->assertStringContainsString( 'proposed', $lines[0] );
		$this->assertSame( 'expired', $this->repo->find( $id )['status'] );
	}
}
