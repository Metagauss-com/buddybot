<?php
/**
 * New-post outline (SRS 06b 3.1, PIP-130..133, PIP-171/172; WP-14).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline\Stages;

use BuddyBot\Advisor\Jobs\Step_Context;
use BuddyBot\Advisor\Jobs\Step_Result;
use BuddyBot\Advisor\Pipeline\Archetype_Picker;
use BuddyBot\Advisor\Pipeline\Attempts;
use BuddyBot\Advisor\Pipeline\Edit_Validator;
use BuddyBot\Advisor\Pipeline\Fingerprinter;
use BuddyBot\Advisor\Pipeline\Forbidden_Patterns;
use BuddyBot\Advisor\Pipeline\Generation_Inputs;
use BuddyBot\Advisor\Pipeline\Job_Factory;
use BuddyBot\Advisor\Pipeline\Link_Target_Builder;
use BuddyBot\Advisor\Pipeline\Prompt_Store;
use BuddyBot\Advisor\Pipeline\Repair;
use BuddyBot\Advisor\Pipeline\Stage_Registry;
use BuddyBot\Advisor\Pipeline\Validation_Outcome;
use BuddyBot\Advisor\Pipeline\Validator;
use BuddyBot\Advisor\Providers\Request;
use BuddyBot\Advisor\Providers\Result;
use BuddyBot\Advisor\Providers\Tiers;
use BuddyBot\Advisor\Storage\Repository\JobRepository;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Worker for execute items of type `outline` (tier ANALYSIS). Accept enqueues the first section
 * job; the sections run one after another (Section_Stage enqueues the next).
 */
final class Outline_Stage {

	public const ITEM        = 'outline';
	public const MIN_WORDS   = 400;
	public const MAX_WORDS   = 2200;
	public const SIMILAR     = 0.55;
	public const MIN_DIFF    = 60;
	public const TRUNC_ADD   = 'At most 6 sections, key_points at most 3 each.';
	public const GENERIC     = array( 'comprehensive guide', 'ultimate guide' );
	public const META_RANGES = array(
		'seo_title'        => array( 30, 65 ),
		'meta_description' => array( 70, 160 ),
	);

	/**
	 * Services.
	 *
	 * @var array
	 */
	private array $s;

	/**
	 * Router.
	 *
	 * @var callable
	 */
	private $router;

	/**
	 * Constructor.
	 *
	 * @param JobRepository        $jobs        Jobs.
	 * @param Validator            $validator   Validator.
	 * @param Prompt_Store         $prompts     Prompts.
	 * @param Job_Factory          $factory     Factory.
	 * @param Edit_Stage           $edit        Edit worker (expected seconds).
	 * @param Generation_Inputs    $gen         Inputs.
	 * @param SuggestionRepository $suggestions Suggestions (recent new posts).
	 * @param callable             $router      Router.
	 */
	public function __construct( JobRepository $jobs, Validator $validator, Prompt_Store $prompts, Job_Factory $factory, Edit_Stage $edit, Generation_Inputs $gen, SuggestionRepository $suggestions, callable $router ) {
		$this->s      = array(
			'jobs'        => $jobs,
			'validator'   => $validator,
			'prompts'     => $prompts,
			'factory'     => $factory,
			'edit'        => $edit,
			'gen'         => $gen,
			'suggestions' => $suggestions,
		);
		$this->router = $router;
		$validator->register_semantic( Stage_Registry::OUTLINE, array( self::class, 'semantic' ) );
	}

	/**
	 * Job item for a new-post plan item.
	 *
	 * @param array  $item   Plan item.
	 * @param string $suffix Key suffix.
	 * @param array  $extra  Extra input.
	 * @return array
	 */
	public function item( array $item, string $suffix = '', array $extra = array() ): array {
		$cid = (string) ( $item['candidate_id'] ?? '' );
		return array(
			'item_key'         => 'outline:' . $cid . $suffix,
			'item_type'        => self::ITEM,
			'item_id'          => 0,
			'input_json'       => $extra + array( 'candidate_id' => $cid ),
			'input_hash'       => Job_Factory::input_hash( Stage_Registry::OUTLINE, array( $item, $extra, 'outline.v1' ) ),
			'expected_seconds' => $this->s['edit']->seconds( Stage_Registry::OUTLINE, 3000 ),
			'exec_mode'        => 'sync',
		);
	}

	/**
	 * One step.
	 *
	 * @param array        $job Job.
	 * @param Step_Context $ctx Context.
	 * @return Step_Result
	 */
	public function handle( array $job, Step_Context $ctx ): Step_Result {
		try {
			return $this->step( $job, $ctx );
		} catch ( \Throwable $e ) {
			return Step_Result::failed( 'internal', get_class( $e ) );
		}
	}

	/**
	 * Step body.
	 *
	 * @param array        $job Job.
	 * @param Step_Context $ctx Context.
	 * @return Step_Result
	 */
	private function step( array $job, Step_Context $ctx ): Step_Result {
		$gen    = $this->s['gen'];
		$run_id = $ctx->run_id();
		$in     = is_array( $job['input_json'] ?? null ) ? $job['input_json'] : array();
		$cid    = (string) ( $in['candidate_id'] ?? '' );
		$c      = $gen->context( $run_id, $cid );
		if ( null === $c ) {
			$gen->record( $run_id, 'dropped', 'not_in_plan', $cid );
			return Step_Result::skipped( 'not_in_plan' );
		}
		$state    = Attempts::state( $job );
		$used     = Attempts::used_after( $state );
		$provider = call_user_func( $this->router, Tiers::ANALYSIS );
		if ( null === $provider ) {
			return Step_Result::failed( 'no_provider', 'No AI provider is set up.' );
		}
		$built = $this->build( $job, $ctx, $c, $state );
		$res   = $provider->complete( $built['request'] );
		$out   = $this->s['validator']->check( Stage_Registry::OUTLINE, $res, Attempts::flags( $used ) + array( 'outline' => $built['vctx'] ) );
		$kind  = $out->kind();
		$trunc = in_array( 'truncation_retry', $used, true );
		if ( in_array( $kind, array( Validation_Outcome::REPAIR, Validation_Outcome::TRUNCATION_RETRY ), true ) && ( (int) ( $job['attempts'] ?? 1 ) >= Attempts::MAX || ( Validation_Outcome::TRUNCATION_RETRY === $kind && $trunc ) ) ) {
			$kind = Validation_Outcome::FAIL;
		}
		switch ( $kind ) {
			case Validation_Outcome::ACCEPT:
				$data = $out->data();
				if ( ! empty( $data['injection_suspected'] ) ) {
					$gen->record( $run_id, 'dropped', 'injection_suspected', $cid );
					return Step_Result::skipped( 'injection_suspected' );
				}
				$want = (string) ( $c['item']['search_intent'] ?? '' );
				$got  = (string) ( $data['search_intent'] ?? '' );
				if ( '' !== $want && $got !== $want && in_array( $got, $built['vctx']['neighbour_intents'], true ) ) {
					$gen->record( $run_id, 'dropped', 'duplicate_topic', $cid );
					return Step_Result::skipped( 'duplicate_topic' );
				}
				$sections = array_values( (array) ( $data['sections'] ?? array() ) );
				$this->s['jobs']->enqueue_many(
					$run_id,
					(string) ( $job['stage'] ?? Execute_Stage::STAGE ),
					array( Section_Stage::job_item( $cid, $sections[0], 0, (int) ( $job['id'] ?? 0 ), 0, (int) ( $in['round'] ?? 1 ), $this->s['edit']->seconds( Stage_Registry::SECTION, 3500 ), array_values( (array) ( $in['feedback'] ?? array() ) ) ) )
				);
				return Step_Result::succeeded(
					array(
						'outline'   => $data,
						'archetype' => $built['archetype'],
						'link_map'  => $built['vctx']['links']->map(),
						'item'      => $c['item'],
						'used'      => $used,
						'prompt_id' => 'outline.v1',
					),
					Edit_Stage::usage( $res )
				);
			case Validation_Outcome::REPAIR:
			case Validation_Outcome::TRUNCATION_RETRY:
				$this->s['jobs']->stash_attempt( (int) ( $job['id'] ?? 0 ), (string) ( $job['lease_token'] ?? '' ), Attempts::stash( $kind, $out->errors(), $used ), $res instanceof Result ? (string) $res->raw_text : '' );
				return Step_Result::retry( 0, Validation_Outcome::REPAIR === $kind ? 'validation_failed' : 'truncated' );
			case Validation_Outcome::TRANSIENT:
				return Step_Result::error( $out->error() );
			default:
				if ( in_array( 'too_similar', array_column( $out->errors(), 'rule' ), true ) ) {
					$gen->record( $run_id, 'dropped', 'duplicate_topic', $cid );
					return Step_Result::skipped( 'duplicate_topic' );
				}
				$gen->record( $run_id, 'failed', 'validation_failed', $cid );
				return Step_Result::failed( 'validation_failed', 'The AI answer for this outline was not usable.' );
		}
	}

	/**
	 * Builds the request and the validator context.
	 *
	 * @param array        $job   Job.
	 * @param Step_Context $ctx   Context.
	 * @param array        $c     Item context.
	 * @param array        $state Attempt state.
	 * @return array{request:Request,vctx:array,archetype:string}
	 */
	public function build( array $job, Step_Context $ctx, array $c, array $state ): array {
		$gen     = $this->s['gen'];
		$in      = is_array( $job['input_json'] ?? null ) ? $job['input_json'] : array();
		$item    = $c['item'];
		$lang    = Generation_Inputs::site_language();
		$queries = array_values( array_filter( array_merge( array( (string) ( $item['primary_query'] ?? '' ) ), (array) ( $item['secondary_queries'] ?? array() ), (array) ( $c['candidate']['query_cluster'] ?? array() ) ) ) );
		$recent  = $this->s['suggestions']->recent_new_post_payloads( 20 );
		$fp      = Fingerprinter::for_item( $item + array( 'action' => 'new_post' ), $lang );
		$arch    = Archetype_Picker::pick( (string) ( $item['search_intent'] ?? '' ), array_column( $recent, 'archetype' ), (string) ( $fp['fp_topic'] ?? '' ) );
		$forbid  = Forbidden_Patterns::for_site( $gen->digests(), $recent );
		$nids    = array_map( 'intval', (array) ( $c['candidate']['neighbours'] ?? array() ) );
		$related = $gen->related( $nids, true );
		$links   = new Link_Target_Builder( $gen->digests() );
		$targets = $links->for( $item + array( 'lang' => $lang ), $gen->neighbour_pool( $c['candidate'], 0 ) );
		$trunc   = 'truncation_retry' === $state['next'] || in_array( 'truncation_retry', $state['used'], true );

		$sys          = $this->s['prompts']->system(
			'outline.v1',
			array(
				'language'  => $lang,
				'archetype' => $arch,
			)
		);
		$r            = new Request();
		$r->custom_id = 'j' . (int) ( $job['id'] ?? 0 );
		$r->stage     = 'outline';
		$r->tier      = Tiers::ANALYSIS;
		$r->system    = is_string( $sys ) ? $sys : '';
		$voice        = $gen->voice( 0 );
		if ( '' !== $voice ) {
			$r->prefix_blocks[] = array(
				'label'     => 'VOICE_PROFILE',
				'text'      => $voice,
				'untrusted' => false,
			);
		}
		$r->prefix_blocks[] = array(
			'label'     => 'SITE_FACTS',
			'text'      => (string) wp_json_encode( $gen->site_facts( $lang ) ),
			'untrusted' => false,
		);
		$r->user_blocks[]   = array(
			'label'     => 'OPPORTUNITY',
			'text'      => (string) wp_json_encode( Generation_Inputs::opportunity( $item, $c['evidence'] ) ),
			'untrusted' => true,
		);
		$r->user_blocks[]   = array(
			'label'     => 'METRICS',
			'text'      => (string) wp_json_encode( $gen->metrics( 0, $queries ) ),
			'untrusted' => true,
		);
		if ( array() !== $related ) {
			$r->user_blocks[] = array(
				'label'     => 'RELATED_POSTS',
				'text'      => (string) wp_json_encode( $related ),
				'untrusted' => true,
			);
		}
		if ( array() !== $targets ) {
			$r->user_blocks[] = array(
				'label'     => 'LINK_TARGETS',
				'text'      => (string) wp_json_encode( Link_Target_Builder::for_prompt( $targets ) ),
				'untrusted' => false,
			);
		}
		$r->user_blocks[] = array(
			'label'     => 'FORBIDDEN_PATTERNS',
			'text'      => (string) wp_json_encode( $forbid ),
			'untrusted' => true,
		);
		$feedback         = array_values( array_map( 'strval', (array) ( $in['feedback'] ?? array() ) ) );
		if ( array() !== $feedback ) {
			$r->user_blocks[] = array(
				'label'     => 'EDITOR_FEEDBACK',
				'text'      => Edit_Stage::FEEDBACK_HEAD . "\n- " . implode( "\n- ", array_slice( $feedback, 0, 8 ) ),
				'untrusted' => true,
			);
		}
		$r->user_blocks[]     = array(
			'label'     => 'INSTRUCTION',
			'text'      => $this->s['prompts']->user_instruction( 'outline.v1' ) . ( $trunc ? "\n" . self::TRUNC_ADD : '' ),
			'untrusted' => false,
		);
		$r->json_schema       = Stage_Registry::schema( Stage_Registry::OUTLINE );
		$r->schema_name       = 'bbai_outline_v1';
		$r->temperature       = 0.5;
		$r->max_output_tokens = (int) ( Stage_Registry::budget( 'outline' )['max_output_tokens'] ?? 3000 );
		$r->run_id            = $ctx->run_id();
		$r->job_id            = (int) ( $job['id'] ?? 0 );
		$r->purpose_kind      = array() !== $feedback ? 'regenerate' : '';
		$r->run_state         = array( 'trigger_type' => (string) ( $ctx->run()['trigger_type'] ?? '' ) );
		$r->attempt           = max( 1, (int) ( $job['attempts'] ?? 1 ) );
		if ( 'repair' === $state['next'] ) {
			$r = Repair::request( $r, $state['errors'], $this->s['prompts']->user_instruction( Prompt_Store::REPAIR ) );
		}
		$heads = array();
		$ints  = array();
		foreach ( $related as $rp ) {
			$heads[ (int) $rp['id'] ] = (array) ( $rp['headings'] ?? array() );
			$ints[]                   = (string) ( $rp['search_intent'] ?? '' );
		}
		return array(
			'request'   => $r,
			'archetype' => $arch,
			'vctx'      => array(
				'queries'            => array_map( array( Generation_Inputs::class, 'norm' ), $queries ),
				'links'              => $links,
				'neighbour_headings' => $heads,
				'neighbour_intents'  => array_values( array_filter( $ints ) ),
				'evidence'           => $c['evidence'],
				'allowed'            => $gen->allowed_numbers( $c['candidate'], $c['evidence'], 0 ),
			),
		);
	}

	/**
	 * Semantic check (PIP-130, PIP-131).
	 *
	 * @param array $json Schema-valid answer.
	 * @param array $vctx Validator context (`outline` => context).
	 * @return array{data:array,errors:array}
	 */
	public static function semantic( array $json, array $vctx ): array {
		return array(
			'data'   => $json,
			'errors' => self::errors( $json, (array) ( $vctx['outline'] ?? $vctx ) ),
		);
	}

	/**
	 * Error list.
	 *
	 * @param array $json Answer.
	 * @param array $ctx  Context.
	 * @return array
	 */
	public static function errors( array $json, array $ctx ): array {
		$e     = array();
		$secs  = array_values( (array) ( $json['sections'] ?? array() ) );
		$ids   = array();
		$total = 0;
		$known = (array) ( $ctx['queries'] ?? array() );
		if ( array() === $secs ) {
			$e[] = Validator::error( '$.sections', 'min_items', '0' );
		}
		foreach ( $secs as $i => $s ) {
			$sid = (string) $s['id'];
			if ( '' === $sid || isset( $ids[ $sid ] ) ) {
				$e[] = Validator::error( '$.sections[' . $i . '].id', 'duplicate', $sid );
			}
			$ids[ $sid ] = true;
			$total      += (int) $s['target_words'];
			foreach ( (array) $s['queries_covered'] as $q ) {
				if ( array() !== $known && ! in_array( Generation_Inputs::norm( (string) $q ), $known, true ) ) {
					$e[] = Validator::error( '$.sections[' . $i . '].queries_covered', 'unknown_query', (string) $q );
				}
			}
		}
		if ( $total < self::MIN_WORDS || $total > self::MAX_WORDS ) {
			$e[] = Validator::error( '$.sections', 'target_words', (string) $total );
		}
		$nids  = array();
		$needs = (array) ( $json['needs_user_input'] ?? array() );
		foreach ( $needs as $i => $n ) {
			$nid = (string) $n['id'];
			if ( isset( $nids[ $nid ] ) ) {
				$e[] = Validator::error( '$.needs_user_input[' . $i . '].id', 'duplicate', $nid );
			}
			$nids[ $nid ] = true;
			if ( '' !== (string) $n['section_id'] && ! isset( $ids[ (string) $n['section_id'] ] ) ) {
				$e[] = Validator::error( '$.needs_user_input[' . $i . '].section_id', 'unknown_section', (string) $n['section_id'] );
			}
		}
		if ( array() === $needs ) {
			$e[] = Validator::error( '$.needs_user_input', 'min_items', '0' );
		}
		$links = $ctx['links'] ?? null;
		foreach ( (array) ( $json['internal_link_plan'] ?? array() ) as $i => $l ) {
			if ( $links instanceof Link_Target_Builder && 0 === $links->post_id( (string) $l['link_id'] ) ) {
				$e[] = Validator::error( '$.internal_link_plan[' . $i . '].link_id', 'unknown_link', (string) $l['link_id'] );
			}
		}
		foreach ( self::META_RANGES as $field => $range ) {
			$len = mb_strlen( (string) ( $json[ $field ] ?? '' ) );
			if ( $len < $range[0] || $len > $range[1] ) {
				$e[] = Validator::error( '$.' . $field, 'meta_range', (string) $len );
			}
		}
		$slug = (string) ( $json['slug'] ?? '' );
		if ( sanitize_title( $slug ) !== $slug ) {
			$e[] = Validator::error( '$.slug', 'slug', $slug );
		}
		$sim = self::similar_to( $secs, (array) ( $ctx['neighbour_headings'] ?? array() ) );
		$dif = (string) ( $json['differentiation'] ?? '' );
		if ( array() !== $sim || mb_strlen( $dif ) < self::MIN_DIFF || self::generic( $dif ) ) {
			$e[] = Validator::error( '$.differentiation', 'too_similar', 'outline too similar to existing posts: ' . implode( ',', $sim ) );
		}
		return array_merge( $e, Edit_Validator::reasoning_errors( (array) ( $json['reasoning'] ?? array() ), $ctx, 'what_it_adds' ) );
	}

	/**
	 * Neighbour ids whose headings are on average too similar (token Jaccard > 0.55).
	 *
	 * @param array[] $secs  Outline sections.
	 * @param array   $heads post_id => headings.
	 * @return int[]
	 */
	public static function similar_to( array $secs, array $heads ): array {
		$mine = array();
		foreach ( $secs as $s ) {
			$mine[] = self::tokens( (string) $s['heading'] . ' ' . implode( ' ', (array) ( $s['key_points'] ?? array() ) ) );
		}
		$out = array();
		foreach ( $heads as $pid => $list ) {
			if ( array() === $list || array() === $mine ) {
				continue;
			}
			$sum = 0.0;
			foreach ( $mine as $m ) {
				$best = 0.0;
				foreach ( $list as $h ) {
					$best = max( $best, self::jaccard( $m, self::tokens( (string) $h ) ) );
				}
				$sum += $best;
			}
			if ( $sum / count( $mine ) > self::SIMILAR ) {
				$out[] = (int) $pid;
			}
		}
		return $out;
	}

	/**
	 * Contains a generic phrase.
	 *
	 * @param string $s Text.
	 * @return bool
	 */
	private static function generic( string $s ): bool {
		foreach ( self::GENERIC as $g ) {
			if ( false !== stripos( $s, $g ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Token set.
	 *
	 * @param string $s Text.
	 * @return string[]
	 */
	public static function tokens( string $s ): array {
		return array_values( array_unique( (array) preg_split( '/[^\p{L}\p{N}]+/u', mb_strtolower( $s ), -1, PREG_SPLIT_NO_EMPTY ) ) );
	}

	/**
	 * Jaccard of two sets.
	 *
	 * @param array $a Set.
	 * @param array $b Set.
	 * @return float
	 */
	public static function jaccard( array $a, array $b ): float {
		$u = count( array_unique( array_merge( $a, $b ) ) );
		return 0 === $u ? 0.0 : count( array_intersect( $a, $b ) ) / $u;
	}
}
