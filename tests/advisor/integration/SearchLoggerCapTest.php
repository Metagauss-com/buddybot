<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/GoogleTestCase.php';

use BuddyBot\Advisor\Google\Search_Logger;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\SnapshotRepository;
use BuddyBot\Advisor\Storage\Schema;
use BuddyBot\Advisor\Support\Clock;

/**
 * Search and 404 logger caps (WP-21d, audit F-05): bots on random paths cannot grow bbai_snapshots without bound.
 */
class SearchLoggerCapTest extends GoogleTestCase {

	/** Monday 2026-12-14 12:00 UTC. */
	private const T0 = 1797249600;

	private function wp_rows() {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::table( 'snapshots' ) . " WHERE source = 'wp'" ); // phpcs:ignore WordPress.DB
	}

	private function impressions() {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT SUM(impressions) FROM ' . Schema::table( 'snapshots' ) . " WHERE source = 'wp'" ); // phpcs:ignore WordPress.DB
	}

	/** Random lower-case letters (hex or digit runs would be refused as token-like by the PII filter). */
	private static function letters( $n ) {
		$out = '';
		for ( $i = 0; $i < $n; $i++ ) {
			$out .= chr( 97 + mt_rand( 0, 25 ) );
		}
		return $out;
	}

	public function set_up() {
		parent::set_up();
		Clock::freeze( self::T0 );
		delete_option( Options::LOGGER_CAPS );
		Search_Logger::reset_for_tests();
	}

	public function tear_down() {
		Clock::freeze( null );
		delete_option( Options::LOGGER_CAPS );
		remove_all_filters( 'bbai_search_log_max_terms_per_day' );
		remove_all_filters( 'bbai_search_log_max_terms_per_week' );
		remove_all_filters( 'bbai_search_log_max_length' );
		Search_Logger::reset_for_tests();
		parent::tear_down();
	}

	public function test_ten_thousand_random_404_hits_store_a_bounded_number_of_rows() {
		$repo = new SnapshotRepository();
		mt_srand( 21 );
		for ( $i = 0; $i < 10000; $i++ ) {
			Search_Logger::reset_for_tests(); // Each hit is its own request.
			Search_Logger::record( '404', '/' . self::letters( 14 ) . '/' . self::letters( 6 ), $repo );
		}
		$this->assertSame( Search_Logger::MAX_TERMS_PER_DAY + 1, $this->wp_rows(), 'the daily cap of distinct terms plus one _other row' );
		$this->assertSame( 10000, $this->impressions(), 'every hit is still counted' );
		$rows = array_column( $repo->rows_for_source( 'wp', '2026-12-14', '2026-12-20' ), null, 'query' );
		$this->assertSame( 10000 - Search_Logger::MAX_TERMS_PER_DAY, $rows['_404:_other']['impressions'] );
	}

	public function test_known_terms_keep_counting_after_the_cap() {
		add_filter( 'bbai_search_log_max_terms_per_day', fn() => 2 );
		$repo = new SnapshotRepository();
		foreach ( array( 'a', 'b', 'c', 'a', 'b', 'c', 'a' ) as $t ) {
			Search_Logger::reset_for_tests();
			Search_Logger::record( 'search', $t, $repo );
		}
		$rows = array_column( $repo->rows_for_source( 'wp', '2026-12-14', '2026-12-20' ), null, 'query' );
		$this->assertSame( 3, $rows['_search:a']['impressions'] );
		$this->assertSame( 2, $rows['_search:b']['impressions'] );
		$this->assertSame( 2, $rows['_search:_other']['impressions'], 'c fell into the other bucket, both times' );
		$this->assertArrayNotHasKey( '_search:c', $rows );
		$this->assertSame( 3, $this->wp_rows() );
	}

	public function test_day_counter_resets_the_next_day_and_the_week_cap_holds() {
		add_filter( 'bbai_search_log_max_terms_per_day', fn() => 2 );
		add_filter( 'bbai_search_log_max_terms_per_week', fn() => 3 );
		$repo = new SnapshotRepository();
		$hit  = function ( $t ) use ( $repo ) {
			Search_Logger::reset_for_tests();
			Search_Logger::record( 'search', $t, $repo );
		};
		$hit( 'a' );
		$hit( 'b' );
		$hit( 'c' );
		$this->assertSame( 3, $this->wp_rows(), 'a, b and the other bucket' );
		Clock::freeze( self::T0 + DAY_IN_SECONDS ); // Tuesday: new day, same week.
		$hit( 'd' );
		$hit( 'e' );
		$this->assertSame( 4, $this->wp_rows(), 'one more distinct term (week cap 3), the rest in other' );
		Clock::freeze( self::T0 + 7 * DAY_IN_SECONDS ); // Next Monday: new week.
		$hit( 'f' );
		$hit( 'g' );
		$this->assertSame( 6, $this->wp_rows(), 'new week, fresh caps' );
	}

	public function test_long_terms_are_ignored_and_the_limit_is_filterable() {
		$repo = new SnapshotRepository();
		$this->assertFalse( Search_Logger::record( 'search', str_repeat( 'x', Search_Logger::MAX_LEN + 1 ), $repo ) );
		$this->assertSame( 0, $this->wp_rows() );
		add_filter( 'bbai_search_log_max_length', fn() => 120 );
		$this->assertTrue( Search_Logger::record( 'search', str_repeat( 'x', 100 ), $repo ) );
		$this->assertSame( 191, ( function () {
			remove_all_filters( 'bbai_search_log_max_length' );
			add_filter( 'bbai_search_log_max_length', fn() => 5000 );
			return Search_Logger::max_length();
		} )(), 'clamped to the column size' );
	}

	public function test_404_key_is_a_normalised_path_without_query_or_fragment() {
		$this->assertSame( '/old/page', Search_Logger::path_key( '/Old//Page/?utm=1&x=2#frag' ) );
		$this->assertSame( '/', Search_Logger::path_key( '/?s=zebra' ) );
		$this->assertSame( '/a', Search_Logger::path_key( '//a/' ) );
		$this->assertSame( '', Search_Logger::path_key( '' ) );
		$repo = new SnapshotRepository();
		$this->assertTrue( Search_Logger::record( '404', '/missing/?token=abc123&x=1#top', $repo ) );
		$rows = $repo->rows_for_source( 'wp', '2026-12-14', '2026-12-20' );
		$this->assertCount( 1, $rows );
		$this->assertSame( '_404:/missing/', $rows[0]['query'] );
		$this->assertStringNotContainsString( 'token', wp_json_encode( $rows ) );
	}

	public function test_other_bucket_is_not_a_search_term_and_old_wp_rows_are_prunable() {
		add_filter( 'bbai_search_log_max_terms_per_day', fn() => 1 );
		$repo = new SnapshotRepository();
		foreach ( array( 'first', 'second', 'third' ) as $t ) {
			Search_Logger::reset_for_tests();
			Search_Logger::record( 'search', $t, $repo );
		}
		$terms = array_column( $repo->window_search_terms( '2026-12-14', '2026-12-20' ), 'query' );
		$this->assertSame( array( '_search:first' ), $terms, 'the other bucket never reaches the detectors' );
		$this->assertCount( 2, $repo->prune_ids_older_than( '2027-01-01' ), 'wp rows (first and the other bucket) are covered by the retention prune' );
	}
}
