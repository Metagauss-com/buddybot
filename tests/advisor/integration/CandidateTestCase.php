<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Pipeline\Candidate_Builder;
use BuddyBot\Advisor\Pipeline\Detectors\Detector_Context;
use BuddyBot\Advisor\Pipeline\Detectors\Registry;
use BuddyBot\Advisor\Signals\Window_Aggregator;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\DigestRepository;
use BuddyBot\Advisor\Storage\Repository\DiscardRepository;
use BuddyBot\Advisor\Storage\Repository\SnapshotRepository;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\Hasher;

/**
 * Seeds posts, digests and weekly snapshots from fixtures/signals-style JSON for the candidate stage.
 */
abstract class CandidateTestCase extends RealTablesTestCase {

	const TODAY = '2026-12-17';

	protected $posts = array();

	public function set_up() {
		parent::set_up();
		$this->assertTrue( Migrator::ensure() );
		Clock::freeze( 1797508800 );
		PageMappingTest::purge_posts();
		$this->posts = array();
		delete_option( Options::SETTINGS );
	}

	public function tear_down() {
		PageMappingTest::purge_posts();
		delete_option( Options::SETTINGS );
		Clock::freeze( null );
		parent::tear_down();
	}

	protected static function fixture( $name ) {
		return json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/' . $name ), true );
	}

	/**
	 * Seeds posts (with old modification dates and fresh digests unless 'digest' => false) and rows.
	 */
	protected function seed( array $in, $prefix = '' ) {
		global $wpdb;
		$digests = new DigestRepository();
		foreach ( $in['posts'] as $key => $p ) {
			$words = (int) ( $p['words'] ?? 400 );
			$id    = self::factory()->post->create(
				array(
					'post_title'   => $p['title'],
					'post_content' => trim( str_repeat( 'lorem ', $words ) ),
					'post_status'  => 'publish',
				)
			);
			$old   = '2026-01-01 00:00:00';
			$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => $old, 'post_modified' => $old, 'post_date_gmt' => $old, 'post_date' => $old ), array( 'ID' => $id ) );
			clean_post_cache( $id );
			$this->posts[ $prefix . $key ] = $id;
			if ( false !== ( $p['digest'] ?? true ) ) {
				$digests->save(
					$id,
					array(
						'status'        => 'fresh',
						'word_count'    => $words,
						'keywords_text' => (string) ( $p['keywords'] ?? $p['title'] ),
						'digest_json'   => array(
							'llm'      => array(
								'primary_keyword'    => (string) ( $p['keywords'] ?? $p['title'] ),
								'secondary_keywords' => array(),
								'search_intent'      => (string) ( $p['intent'] ?? 'informational' ),
								'summary'            => (string) ( $p['summary'] ?? $p['title'] ),
								'entities'           => array(),
							),
							'facts'    => array( 'heading_list' => array() ),
							'language' => 'en',
						),
					)
				);
			}
		}
		$rows = array();
		$keys = array_keys( $this->posts );
		foreach ( $in['rows'] as $r ) {
			$post   = '' === $r['post'] ? '' : $prefix . $r['post'];
			$rows[] = array(
				'source'       => $r['source'],
				'period_type'  => 'week',
				'period_start' => $r['week'],
				'period_end'   => gmdate( 'Y-m-d', strtotime( $r['week'] . ' +6 days' ) ),
				'page_id'      => '' === $post ? 0 : 1 + (int) array_search( $post, $keys, true ),
				'post_id'      => '' === $post ? 0 : $this->posts[ $post ],
				'query_hash'   => 'query' === $r['kind'] ? Hasher::sha1( $r['query'] ) : '',
				'query'        => 'query' === $r['kind'] ? $r['query'] : '',
				'row_kind'     => $r['kind'],
				'clicks'       => $r['clicks'],
				'impressions'  => $r['impressions'],
				'ctr'          => $r['impressions'] ? $r['clicks'] / $r['impressions'] : 0,
				'position'     => $r['position'],
			);
		}
		if ( array() !== $rows ) {
			( new SnapshotRepository() )->upsert_many( $rows );
		}
	}

	protected function builder( $ent = null, $registry = null ) {
		return new Candidate_Builder(
			null === $registry ? Registry::defaults() : $registry,
			new DigestRepository(),
			new SuggestionRepository(),
			new DiscardRepository(),
			$ent,
			function ( $run, $lang ) {
				$scope = isset( $run['scope_json']['post_id'] ) ? array( (int) $run['scope_json']['post_id'] ) : null;
				return new Detector_Context( new Window_Aggregator( null, null, self::TODAY ), null, null, null, $lang, $scope, (int) $run['id'] );
			}
		);
	}

	protected function run_row( $id = 7, array $scope = array() ) {
		return array(
			'id'          => $id,
			'mode'        => 'analysis',
			'created_gmt' => '2026-12-17 08:00:00',
			'scope_json'  => $scope,
		);
	}

	protected function key_of( $post_id ) {
		$k = array_search( (int) $post_id, $this->posts, true );
		return false === $k ? (string) $post_id : $k;
	}

	protected function summary( array $res ) {
		$out = array();
		foreach ( $res['candidates'] as $c ) {
			$out[] = array( $c['candidate_id'], $c['kind'], 0 === $c['post_id'] ? '' : $this->key_of( $c['post_id'] ), (string) $c['primary_query'] );
		}
		return $out;
	}
}
