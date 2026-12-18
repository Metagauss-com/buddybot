<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Licensing\UsageRepository;
use BuddyBot\Advisor\Licensing\Windows;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Repository\RunRepository;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;

/**
 * Real rows across month/week boundaries in a non-UTC timezone; one query per count.
 *
 * @covers-req LIC-062
 * @covers-req LIC-063
 * @covers-req LIC-064
 * @covers-req LIC-065
 */
class UsageCountingTest extends RealTablesTestCase {

	/** @var SuggestionRepository */
	private $s;
	/** @var RunRepository */
	private $r;
	/** @var UsageRepository */
	private $u;
	private $n = 0;

	public function set_up() {
		parent::set_up();
		$this->assertTrue( Migrator::ensure() );
		update_option( 'timezone_string', 'Asia/Kolkata' );
		$this->s = new SuggestionRepository();
		$this->r = new RunRepository();
		$this->u = new UsageRepository( $this->s, $this->r );
	}

	public function tear_down() {
		update_option( 'timezone_string', '' );
		parent::tear_down();
	}

	private function add( string $created, string $type = 'edit_existing', string $status = 'proposed', array $extra = array() ): int {
		++$this->n;
		return $this->s->insert(
			$extra + array(
				'run_id'        => 1,
				'plan_item_key' => 'k' . $this->n,
				'post_id'       => 1,
				'type'          => $type,
				'status'        => $status,
				'created_gmt'   => $created,
			)
		);
	}

	public function test_counts_follow_rules_and_site_month() {
		// Local month Jan 2027 in +05:30 = [2026-12-31 18:30, 2027-01-31 18:30) GMT.
		list( $from, $to ) = Windows::month( strtotime( '2027-01-15 00:00:00 UTC' ) );
		$this->add( '2026-12-31 18:29:59' ); // December local: out.
		$this->add( '2026-12-31 18:30:00' ); // In.
		$this->add( '2027-01-10 00:00:00', 'new_post' ); // In, new post.
		$this->add( '2027-01-10 00:00:00', 'edit_existing', 'proposed', array( 'origin' => 'regenerate' ) ); // Regeneration counts.
		$this->add( '2027-01-11 00:00:00', 'manual_task' ); // Free of quota.
		$this->add( '2027-01-11 00:00:00', 'edit_existing', 'failed' ); // Not counted.
		$this->add( '2027-01-12 00:00:00', 'edit_existing', 'superseded' ); // Never reached the queue.
		$this->add( '2027-01-12 00:00:00', 'new_post', 'superseded', array( 'ready_gmt' => '2027-01-12 00:01:00' ) ); // Consumed, counts.
		$this->add( '2027-01-31 18:30:00' ); // February local: out.
		global $wpdb;
		$before = $wpdb->num_queries;
		$this->assertSame( 4, $this->u->suggestions_between( $from, $to ) );
		$this->assertSame( 1, $wpdb->num_queries - $before );
		$before = $wpdb->num_queries;
		$this->assertSame( 2, $this->u->new_posts_between( $from, $to ) );
		$this->assertSame( 1, $wpdb->num_queries - $before );
	}

	public function test_iso_week_boundary() {
		// Friday 2027-01-01 local; week = Mon 2026-12-28 00:00 local = 2026-12-27 18:30 GMT.
		list( $from, $to ) = Windows::week( strtotime( '2027-01-01 00:00:00 UTC' ) );
		$this->add( '2026-12-27 18:29:59' );
		$this->add( '2026-12-27 18:30:00' );
		$this->add( '2027-01-03 18:29:59' );
		$this->add( '2027-01-03 18:30:00' );
		$this->assertSame( 2, $this->u->suggestions_between( $from, $to ) );
	}

	public function test_last_generating_run_ignores_analysis_and_dry_run() {
		$this->assertNull( $this->u->last_generating_run_started_gmt() );
		$this->r->create( array( 'trigger_type' => 'manual', 'mode' => 'refresh', 'started_gmt' => '2027-01-01 00:00:00' ) );
		$this->r->create( array( 'trigger_type' => 'manual', 'mode' => 'post', 'started_gmt' => '2027-01-02 00:00:00' ) );
		$this->r->create( array( 'trigger_type' => 'manual', 'mode' => 'analysis', 'started_gmt' => '2027-01-05 00:00:00' ) );
		$this->r->create( array( 'trigger_type' => 'manual', 'mode' => 'dry_run', 'started_gmt' => '2027-01-06 00:00:00' ) );
		$this->r->create( array( 'trigger_type' => 'manual', 'mode' => 'refresh' ) ); // Never started.
		global $wpdb;
		$before = $wpdb->num_queries;
		$this->assertSame( '2027-01-02 00:00:00', $this->u->last_generating_run_started_gmt() );
		$this->assertSame( 1, $wpdb->num_queries - $before );
		$this->assertSame( '2027-01-01 00:00:00', $this->u->last_generating_run_started_gmt( '2027-01-02 00:00:00' ) );
		$this->assertNull( $this->r->last_started_gmt( array( 'bogus' ) ) );
	}
}
