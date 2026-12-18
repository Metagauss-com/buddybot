<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/PipelineTestCase.php';

use BuddyBot\Advisor\Pipeline\Candidate_Builder;
use BuddyBot\Advisor\Pipeline\Detectors\Detector;
use BuddyBot\Advisor\Pipeline\Detectors\Detector_Context;
use BuddyBot\Advisor\Pipeline\Detectors\Registry;
use BuddyBot\Advisor\Signals\Signal;
use BuddyBot\Advisor\Storage\Repository\DigestRepository;
use BuddyBot\Advisor\Storage\Repository\DiscardRepository;
use BuddyBot\Advisor\Storage\Repository\SnapshotRepository;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;
use BuddyBot\Advisor\Support\Hasher;
use BuddyBot\Advisor\Tests\Doubles\FakeProvider;
use BuddyBot\Advisor\Tests\Doubles\PipelineStack;
use BuddyBot\Advisor\Tests\Doubles\RunnerKit;

/**
 * Plan-stage harness: posts with fresh digests, one probe detector with fixed signals, runs limited
 * to the candidates and plan stages (scope_json.stages).
 */
abstract class PlanTestCase extends PipelineTestCase {

	protected $ids = array();

	protected $new_queries = array();

	public function tear_down() {
		remove_all_actions( 'bbai_plan_ready' );
		remove_all_filters( 'bbai_stage_budgets' );
		parent::tear_down();
	}

	protected function seed_posts( $n ) {
		global $wpdb;
		$d         = new DigestRepository();
		$this->ids = array();
		for ( $i = 1; $i <= $n; $i++ ) {
			$id  = self::factory()->post->create( array( 'post_title' => 'Widget guide ' . $i, 'post_status' => 'publish', 'post_content' => 'Body ' . $i, 'post_category' => array( self::factory()->category->create() ) ) );
			$old = '2026-01-01 00:00:00';
			$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => $old, 'post_modified' => $old ), array( 'ID' => $id ) );
			clean_post_cache( $id );
			$d->save(
				$id,
				array(
					'status'        => 'fresh',
					'word_count'    => 800 + $i,
					'keywords_text' => 'widget guide ' . $i,
					'digest_json'   => array(
						'llm'      => array(
							'topic'           => 'Widgets ' . $i,
							'primary_keyword' => 'widget topic' . $i,
							'search_intent'   => 'informational',
							'summary'         => 'A guide about widget model ' . $i,
						),
						'facts'    => array( 'heading_list' => array() ),
						'language' => 'en',
					),
				)
			);
			$this->ids[] = $id;
		}
		( new SnapshotRepository() )->upsert_many(
			array(
				array(
					'source'       => 'gsc',
					'period_type'  => 'week',
					'period_start' => '2026-11-16',
					'period_end'   => '2026-11-22',
					'page_id'      => 1,
					'post_id'      => $this->ids[0],
					'query_hash'   => Hasher::sha1( 'widget' ),
					'query'        => 'widget',
					'row_kind'     => 'query',
					'clicks'       => 1,
					'impressions'  => 5,
					'ctr'          => 0.2,
					'position'     => 40,
				),
			)
		);
		return $this->ids;
	}

	protected function registry() {
		$ids = $this->ids;
		$new = $this->new_queries;
		$r   = new Registry();
		$r->register(
			new class( $ids, $new ) implements Detector {
				private $ids;
				private $new;
				public function __construct( $ids, $new ) {
					$this->ids = $ids;
					$this->new = $new;
				}
				public function id(): string {
					return 'probe';
				}
				public function requires(): array {
					return array();
				}
				public function detect( Detector_Context $ctx ) {
					$out = array();
					foreach ( $this->ids as $i => $id ) {
						$out[] = new Signal( 'striking_distance', $id, 'widget query ' . ( $i + 1 ), array( 'impressions' => 2000 - 10 * $i, 'clicks' => 10, 'ctr' => 0.005, 'position' => 11.4, 'position_gap' => 0.5, 'effort_inverse' => 1.0 ), array( 'gsc:W90:' . $id ) );
					}
					foreach ( $this->new as $q ) {
						$out[] = new Signal( 'new_query_cluster', 0, $q, array( 'impressions' => 500, 'queries' => 2, 'effort_inverse' => 0.3 ), array() );
					}
					return $out;
				}
			}
		);
		return $r;
	}

	protected function part2( array $queue ) {
		$kit         = new RunnerKit();
		$provider    = new FakeProvider( $queue );
		$self        = $this;
		$st          = new PipelineStack(
			$kit,
			$provider,
			false,
			true,
			function () use ( $self ) {
				return $self->registry();
			}
		);
		$st->ent     = $kit->entitlement;
		$kit->runner->set_context_services( $kit->entitlement, null );
		return $st;
	}

	protected function new_run( $st ) {
		return $st->kit->runs->create(
			array(
				'trigger_type' => 'manual',
				'mode'         => 'analysis',
				'status'       => 'queued',
				'scope_json'   => array( 'stages' => array( 'candidates', 'plan' ) ),
			)
		);
	}

	/** Candidates the stage will build for this run (the builder is deterministic). */
	protected function predict( $st, array $run ) {
		$b = new Candidate_Builder( $this->registry(), new DigestRepository(), new SuggestionRepository(), new DiscardRepository(), $st->ent );
		return $b->build( $run, '' );
	}

	protected function opp( array $c, $prio, array $over = array() ) {
		$new = 'new_post' === $c['kind'];
		return $over + array(
			'candidate_id'           => $c['candidate_id'],
			'action'                 => $new ? 'new_post' : ( 'meta' === $c['kind'] ? 'meta_only' : 'edit' ),
			'target_post_id'         => $new ? 0 : $c['post_id'],
			'working_title'          => $new ? 'New guide for ' . $c['primary_query'] : 'Widget guide refresh ' . $c['post_id'],
			'primary_query'          => (string) $c['primary_query'],
			'secondary_queries'      => array(),
			'search_intent'          => 'informational',
			'rationale'              => 'This post sits just off the first page for its main query and keeps getting impressions, so a focused update should help [E1].',
			'evidence_refs'          => array( 'E1' ),
			'expected_impact'        => 'medium',
			'priority'               => $prio,
			'overlap_post_ids'       => array(),
			'merge_into_post_id'     => 0,
			'needs_user_input_hints' => array(),
			'skip_reason'            => '',
			'change_kind'            => $new ? 'new_article' : 'add_section',
			'unique_angle'           => $new ? 'Our own test bench results' : '',
		);
	}

	protected function plan_json( array $cands, array $over = array(), array $top = array() ) {
		$opps = array();
		foreach ( array_values( $cands ) as $i => $c ) {
			$opps[] = $this->opp( $c, $i + 1, $over[ $c['candidate_id'] ] ?? array() );
		}
		return array(
			'json'  => $top + array(
				'opportunities'            => $opps,
				'cannibalisation_findings' => array(),
				'admin_summary'            => 'Several posts sit just off page one; start with the first item.',
				'injection_suspected'      => false,
			),
			'usage' => array( 'input' => 3000, 'output' => 900 ),
		);
	}
}
