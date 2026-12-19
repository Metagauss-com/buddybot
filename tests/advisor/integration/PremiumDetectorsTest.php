<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/PremiumTestCase.php';

use BuddyBot\Advisor\Admin\Assets;
use BuddyBot\Advisor\Pipeline\Detectors\Detector_Context;
use BuddyBot\Advisor\Pipeline\Detectors\Registry;
use BuddyBot\Advisor\Signals\Engine;
use BuddyBot\Advisor\Signals\Window_Aggregator;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Repository\SnapshotRepository;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\Hasher;

/**
 * WP-20b: the three premium detectors (content_decay, cannibalisation, yoy) on snapshot fixtures
 * (frozen at 2026-12-17: W0 2026-11-16..12-13, W1 2026-10-19..11-15, WY 2025-11-17..12-14), and
 * their registration per plan with and without the premium code (D-127 table, plus yoy).
 *
 * @covers-req GOO-093
 * @covers-req PIP-223
 * @covers-req LIC-036
 * @covers-req TST-188
 * @covers-req TST-049
 */
class PremiumDetectorsTest extends PremiumTestCase {

	const TODAY = '2026-12-17';

	/** @var SnapshotRepository */
	private $snaps;

	/** @var array key => post id */
	private $posts = array();

	public function set_up() {
		parent::set_up();
		$this->assertTrue( Migrator::ensure() );
		Clock::freeze( 1797508800 );
		PageMappingTest::purge_posts();
		$this->snaps = new SnapshotRepository();
		$this->posts = array();
	}

	public function tear_down() {
		PageMappingTest::purge_posts();
		parent::tear_down();
	}

	private function post( string $key, string $date ): void {
		$this->posts[ $key ] = self::factory()->post->create(
			array(
				'post_title'    => 'Post ' . $key,
				'post_content'  => 'Body ' . $key,
				'post_status'   => 'publish',
				'post_name'     => 'prem-' . $key,
				'post_date'     => $date,
				'post_date_gmt' => $date,
			)
		);
	}

	private function row( string $post, string $query, string $week, int $impr, int $clicks, float $pos, string $kind ): array {
		$keys = array_keys( $this->posts );
		return array(
			'source'       => 'gsc',
			'period_type'  => 'week',
			'period_start' => $week,
			'period_end'   => gmdate( 'Y-m-d', strtotime( $week . ' +6 days' ) ),
			'page_id'      => 1 + (int) array_search( $post, $keys, true ),
			'post_id'      => $this->posts[ $post ],
			'query_hash'   => 'query' === $kind ? Hasher::sha1( $query ) : '',
			'query'        => 'query' === $kind ? $query : '',
			'row_kind'     => $kind,
			'clicks'       => $clicks,
			'impressions'  => $impr,
			'ctr'          => $impr ? $clicks / $impr : 0,
			'position'     => $pos,
		);
	}

	/** Page rows: one week in each window. */
	private function page( string $post, int $w1, int $w0, ?int $wy = null ): array {
		$rows   = array();
		$rows[] = $this->row( $post, '', '2026-10-19', $w1 * 10, $w1, 5, 'page' );
		$rows[] = $this->row( $post, '', '2026-11-16', $w0 * 10, $w0, 5, 'page' );
		if ( null !== $wy ) {
			$rows[] = $this->row( $post, '', '2025-11-17', $wy * 10, $wy, 5, 'page' );
		}
		return $rows;
	}

	private function ctx(): Detector_Context {
		return new Detector_Context( new Window_Aggregator( null, null, self::TODAY ) );
	}

	private function engine(): Engine {
		$this->load_premium( true );
		$this->entitle( 'agency' );
		return new Engine( Registry::defaults() );
	}

	private function types( array $res, string $type ): array {
		$out = array();
		foreach ( $res['signals'] as $s ) {
			if ( $type === $s->type ) {
				$out[] = array_search( $s->post_id, $this->posts, true );
			}
		}
		sort( $out );
		return $out;
	}

	public function test_content_decay_fixture() {
		$old = '2025-01-01 00:00:00';
		foreach ( array( 'a', 'b', 'c', 'e', 'f' ) as $k ) {
			$this->post( $k, $old );
		}
		$this->post( 'd', '2026-12-10 00:00:00' );
		$rows = array_merge(
			$this->page( 'a', 100, 50 ), // Down 50%.
			$this->page( 'b', 100, 80 ), // Down 20%: not enough.
			$this->page( 'c', 20, 0 ), // Prior window too small.
			$this->page( 'd', 100, 10 ), // Post younger than 180 days.
			$this->page( 'e', 100, 60, 62 ), // Seasonal: last year was as low.
			$this->page( 'f', 100, 60, 200 ) // Down against last year as well.
		);
		$this->snaps->upsert_many( $rows );
		$res = $this->engine()->run( $this->ctx() );
		$this->assertSame( array( 'a', 'f' ), $this->types( $res, 'content_decay' ) );
		foreach ( $res['signals'] as $s ) {
			if ( 'content_decay' === $s->type && $s->post_id === $this->posts['a'] ) {
				$this->assertSame( 50.0, $s->metrics['clicks_w0'] );
				$this->assertSame( 100.0, $s->metrics['clicks_w1'] );
				$this->assertEqualsWithDelta( 0.5, $s->metrics['gap'], 1e-9 );
				$this->assertSame( array( 'gsc:W0:' . $this->posts['a'], 'gsc:W1:' . $this->posts['a'] ), $s->evidence_refs );
			}
		}
	}

	public function test_yoy_fixture() {
		foreach ( array( 'a', 'b', 'c' ) as $k ) {
			$this->post( $k, '2024-01-01 00:00:00' );
		}
		$rows = array_merge(
			$this->page( 'a', 90, 50, 100 ), // Down 50% on last year.
			$this->page( 'b', 90, 90, 100 ), // Down 10%.
			$this->page( 'c', 90, 0, 20 ) // Last year too small.
		);
		$this->snaps->upsert_many( $rows );
		$res = $this->engine()->run( $this->ctx() );
		$this->assertSame( array( 'a' ), $this->types( $res, 'yoy' ) );
	}

	public function test_yoy_skips_without_year_ago_window() {
		$this->post( 'a', '2024-01-01 00:00:00' );
		$this->snaps->upsert_many( $this->page( 'a', 100, 10 ) );
		$res = $this->engine()->run( $this->ctx() );
		$this->assertSame( 'skipped:no_year_ago_data', $res['skipped']['yoy'] );
		$this->assertSame( array( 'a' ), $this->types( $res, 'content_decay' ), 'decay still runs' );
	}

	public function test_cannibalisation_fixture() {
		foreach ( array( 'a', 'b', 'c' ) as $k ) {
			$this->post( $k, '2024-01-01 00:00:00' );
		}
		$w   = '2026-11-16';
		$rows = array(
			$this->row( 'a', 'blue widget', $w, 60, 6, 4, 'query' ), // 60% share.
			$this->row( 'b', 'blue widget', $w, 40, 2, 7, 'query' ), // 40% share: both qualify.
			$this->row( 'a', 'red widget', $w, 95, 9, 3, 'query' ), // Only one holder.
			$this->row( 'b', 'red widget', $w, 5, 0, 9, 'query' ),
			$this->row( 'a', 'green widget', $w, 25, 2, 3, 'query' ), // Query total below 50.
			$this->row( 'b', 'green widget', $w, 15, 1, 5, 'query' ),
			$this->row( 'a', 'tiny', $w, 80, 3, 3, 'query' ), // 100 total, c has 20% but under 10? no, c has 20.
			$this->row( 'c', 'tiny', $w, 20, 1, 8, 'query' ),
			$this->row( 'a', 'blue widget', $w, 5, 0, 4, 'page' ),
		);
		$this->snaps->upsert_many( $rows );
		$res  = $this->engine()->run( $this->ctx() );
		$sigs = array_values(
			array_filter(
				$res['signals'],
				static function ( $s ) {
					return 'cannibalisation' === $s->type;
				}
			)
		);
		$queries = array_map( static fn( $s ) => $s->query, $sigs );
		sort( $queries );
		$this->assertSame( array( 'blue widget', 'tiny' ), $queries );
		foreach ( $sigs as $s ) {
			if ( 'blue widget' === $s->query ) {
				$this->assertSame( $this->posts['a'], $s->post_id, 'lead = most impressions' );
				$this->assertSame( array( $this->posts['b'] ), $s->metrics['members'] );
				$this->assertSame( 100.0, $s->metrics['impressions'] );
			}
		}
	}

	public function test_cannibalisation_needs_pairs() {
		$this->post( 'a', '2024-01-01 00:00:00' );
		$this->snaps->upsert_many( array( $this->row( 'a', '', '2026-11-16', 100, 10, 4, 'page' ) ) );
		$res = $this->engine()->run( $this->ctx() );
		$this->assertSame( 'skipped:no_pairs', $res['skipped']['cannibalisation'] );
	}

	public function test_nothing_on_empty_data() {
		$res = $this->engine()->run( $this->ctx() );
		foreach ( array( 'content_decay', 'cannibalisation', 'yoy' ) as $id ) {
			$this->assertSame( 'skipped:no_data', $res['skipped'][ $id ], $id );
		}
		$this->assertSame( array(), $res['signals'] );
	}

	public function test_registered_per_plan_and_code() {
		$premium = array( 'content_decay', 'cannibalisation', 'yoy' );
		$matrix  = array(
			'free'   => array(),
			'plus'   => array( 'content_decay' ),
			'pro'    => $premium,
			'agency' => $premium,
		);
		foreach ( $matrix as $plan => $expected ) {
			$this->unload_premium();
			$this->load_premium( true );
			$ent = $this->entitle( $plan );
			$ids = array_keys( Registry::defaults()->all() );
			$this->assertSame( $expected, array_values( array_intersect( $premium, $ids ) ), 'code present, plan ' . $plan );
			foreach ( $premium as $id ) {
				$this->assertSame( in_array( $id, $expected, true ), $ent->can( 'detector.' . $id ), $plan . ' ' . $id );
			}
			$boot = Assets::boot( 'overview' );
			$this->assertSame( $ent->can( 'detector.content_decay' ), $boot['features']['detector.content_decay'] );
			$this->assertSame( $ent->can( 'detector.cannibalisation' ), $boot['features']['detector.cannibalisation'] );
			// The seven free detectors are always there.
			$this->assertCount( 7 + count( $expected ), $ids );
		}
	}

	public function test_paid_plan_without_code_adds_nothing_and_downgrade_drops_them() {
		$this->load_premium( false );
		$ent = $this->entitle( 'pro' );
		$this->assertCount( 7, Registry::defaults()->all() );
		$this->assertFalse( $ent->can( 'detector.cannibalisation' ) );
		// Lapsed licence: the premium code stops loading and the three are gone again.
		$this->unload_premium();
		$this->load_premium( true );
		$this->entitle( 'pro' );
		$this->assertCount( 10, Registry::defaults()->all() );
		$this->unload_premium();
		$this->load_premium( false );
		$this->entitle( 'pro' );
		$this->assertCount( 7, Registry::defaults()->all() );
	}

	public function test_evidence_text_for_the_premium_signals() {
		$s = new \BuddyBot\Advisor\Signals\Signal( 'content_decay', 1, '', array( 'clicks_w0' => 50, 'clicks_w1' => 100 ), array( 'gsc:W0:1' ) );
		$this->assertSame( 'Clicks fell to 50 in the last 28 days, from 100 in the 28 days before.', \BuddyBot\Advisor\Pipeline\Evidence::from_signal( $s, 1 )['text'] );
		$s = new \BuddyBot\Advisor\Signals\Signal( 'yoy', 1, '', array( 'clicks_w0' => 50, 'clicks_wy' => 100 ), array( 'gsc:WY:1' ) );
		$this->assertStringContainsString( 'a year ago', \BuddyBot\Advisor\Pipeline\Evidence::from_signal( $s, 1 )['text'] );
		$s = new \BuddyBot\Advisor\Signals\Signal( 'cannibalisation', 1, 'blue widget', array( 'posts' => 2, 'impressions' => 100 ), array( 'gsc:W90:1:x' ) );
		$this->assertStringContainsString( '2 posts share it', \BuddyBot\Advisor\Pipeline\Evidence::from_signal( $s, 1 )['text'] );
	}
}
