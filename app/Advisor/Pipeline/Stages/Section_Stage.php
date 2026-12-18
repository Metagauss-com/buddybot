<?php
/**
 * New-post sections, one per call, then assembly (SRS 06b 3.2, PIP-140..144; WP-14).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline\Stages;

use BuddyBot\Advisor\Jobs\Step_Context;
use BuddyBot\Advisor\Jobs\Step_Result;
use BuddyBot\Advisor\Pipeline\Attempts;
use BuddyBot\Advisor\Pipeline\Generation_Inputs;
use BuddyBot\Advisor\Pipeline\Html_To_Blocks;
use BuddyBot\Advisor\Pipeline\Job_Factory;
use BuddyBot\Advisor\Pipeline\Link_Target_Builder;
use BuddyBot\Advisor\Pipeline\Newpost_Assembler;
use BuddyBot\Advisor\Pipeline\Number_Guard;
use BuddyBot\Advisor\Pipeline\Prompt_Store;
use BuddyBot\Advisor\Pipeline\Repair;
use BuddyBot\Advisor\Pipeline\Stage_Registry;
use BuddyBot\Advisor\Pipeline\Text_Extractor;
use BuddyBot\Advisor\Pipeline\Validation_Outcome;
use BuddyBot\Advisor\Pipeline\Validator;
use BuddyBot\Advisor\Providers\Request;
use BuddyBot\Advisor\Providers\Result;
use BuddyBot\Advisor\Providers\Tiers;
use BuddyBot\Advisor\Storage\Repository\JobRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Worker for execute items of type `section` (tier DRAFT). Each job carries the outline job id
 * and the previous section job id; its output holds every section so far, so a retry regenerates
 * only the failed section (PIP-144). After the last section it assembles and enqueues verify.
 * A failed section fails the whole new post: no partial payload is ever stored.
 */
final class Section_Stage {

	public const ITEM      = 'section';
	public const TAIL      = 60;
	public const OPENING   = 12;
	public const MIN_SHARE = 0.5;
	public const MAX_SHARE = 1.6;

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
	 * @param JobRepository     $jobs      Jobs.
	 * @param Validator         $validator Validator.
	 * @param Prompt_Store      $prompts   Prompts.
	 * @param Edit_Stage        $edit      Edit worker (verify enqueue, seconds).
	 * @param Generation_Inputs $gen       Inputs.
	 * @param callable          $router    Router.
	 */
	public function __construct( JobRepository $jobs, Validator $validator, Prompt_Store $prompts, Edit_Stage $edit, Generation_Inputs $gen, callable $router ) {
		$this->s      = array(
			'jobs'      => $jobs,
			'validator' => $validator,
			'prompts'   => $prompts,
			'edit'      => $edit,
			'gen'       => $gen,
		);
		$this->router = $router;
		$validator->register_semantic( Stage_Registry::SECTION, array( self::class, 'semantic' ) );
	}

	/**
	 * Section job item.
	 *
	 * @param string   $cid         Candidate id.
	 * @param array    $section     Outline section.
	 * @param int      $index       Section index.
	 * @param int      $outline_job Outline job id.
	 * @param int      $prev_job    Previous section job id (0 = first).
	 * @param int      $round       Regeneration round.
	 * @param int      $seconds     Expected seconds.
	 * @param string[] $feedback    Editor feedback (regeneration).
	 * @return array
	 */
	public static function job_item( string $cid, array $section, int $index, int $outline_job, int $prev_job, int $round, int $seconds, array $feedback = array() ): array {
		$sid = (string) ( $section['id'] ?? '' );
		return array(
			'item_key'         => 'section:' . $cid . ':' . $sid . ( $round > 1 ? ':r' . $round : '' ),
			'item_type'        => self::ITEM,
			'item_id'          => 0,
			'input_json'       => array(
				'candidate_id' => $cid,
				'section_id'   => $sid,
				'index'        => $index,
				'outline_job'  => $outline_job,
				'prev_job'     => $prev_job,
				'round'        => $round,
				'feedback'     => $feedback,
			),
			'input_hash'       => Job_Factory::input_hash( Stage_Registry::SECTION, array( $cid, $section, $outline_job, $prev_job, $feedback ) ),
			'expected_seconds' => $seconds,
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
		$ojob   = $this->s['jobs']->find( (int) ( $in['outline_job'] ?? 0 ) );
		$prev   = (int) ( $in['prev_job'] ?? 0 ) > 0 ? $this->s['jobs']->find( (int) $in['prev_job'] ) : null;
		$c      = $gen->context( $run_id, $cid );
		$oout   = is_array( $ojob['output_json'] ?? null ) ? $ojob['output_json'] : array();
		$outln  = is_array( $oout['outline'] ?? null ) ? $oout['outline'] : null;
		$idx    = (int) ( $in['index'] ?? 0 );
		$secs   = array_values( (array) ( $outln['sections'] ?? array() ) );
		if ( null === $c || null === $outln || ! isset( $secs[ $idx ] ) ) {
			$gen->record( $run_id, 'failed', 'section_missing', $cid );
			return Step_Result::failed( 'internal', 'Outline not found.' );
		}
		$done     = is_array( $prev['output_json']['sections'] ?? null ) ? $prev['output_json']['sections'] : array();
		$links    = ( new Link_Target_Builder( $gen->digests() ) )->load( (array) ( $oout['link_map'] ?? array() ) );
		$state    = Attempts::state( $job );
		$used     = Attempts::used_after( $state );
		$provider = call_user_func( $this->router, Tiers::DRAFT );
		if ( null === $provider ) {
			return Step_Result::failed( 'no_provider', 'No AI provider is set up.' );
		}
		$built = $this->build( $job, $ctx, $c, $outln, $secs[ $idx ], $done, $links, $state );
		$res   = $provider->complete( $built['request'] );
		$out   = $this->s['validator']->check( Stage_Registry::SECTION, $res, Attempts::flags( $used ) + array( 'section' => $built['vctx'] ) );
		$kind  = $out->kind();
		if ( in_array( $kind, array( Validation_Outcome::REPAIR, Validation_Outcome::TRUNCATION_RETRY ), true ) && ( (int) ( $job['attempts'] ?? 1 ) >= Attempts::MAX || ( Validation_Outcome::TRUNCATION_RETRY === $kind && in_array( 'truncation_retry', $used, true ) ) ) ) {
			$kind = Validation_Outcome::FAIL;
		}
		switch ( $kind ) {
			case Validation_Outcome::ACCEPT:
				$data = $out->data();
				if ( ! empty( $data['injection_suspected'] ) ) {
					$gen->record( $run_id, 'dropped', 'injection_suspected', $cid );
					return Step_Result::skipped( 'injection_suspected' );
				}
				$conv   = Html_To_Blocks::convert( (string) hex2bin( (string) ( $data['_html'] ?? '' ) ), null, array( 'h2' ) );
				$done[] = array(
					'id'               => (string) $secs[ $idx ]['id'],
					'heading'          => (string) $secs[ $idx ]['heading'],
					'markup'           => is_array( $conv ) ? (string) $conv['markup'] : '',
					'clean'            => is_array( $conv ) ? (string) $conv['clean'] : '',
					'summary'          => (string) $data['summary_for_next'],
					'words'            => is_array( $conv ) ? count( Text_Extractor::words( (string) $conv['clean'] ) ) : 0,
					'needs_user_input' => array_values( (array) $data['needs_user_input'] ),
					'claims_to_verify' => array_values( (array) $data['claims_to_verify'] ),
				);
				$output = array(
					'sections'  => $done,
					'usage_sum' => Edit_Stage::usage( $res ),
				);
				if ( isset( $secs[ $idx + 1 ] ) ) {
					$this->s['jobs']->enqueue_many( $run_id, (string) ( $job['stage'] ?? Execute_Stage::STAGE ), array( self::job_item( $cid, $secs[ $idx + 1 ], $idx + 1, (int) $ojob['id'], (int) ( $job['id'] ?? 0 ), (int) ( $in['round'] ?? 1 ), (int) ( $job['expected_seconds'] ?? 20 ), array_values( (array) ( $in['feedback'] ?? array() ) ) ) ) );
				} else {
					$output['assembled'] = Newpost_Assembler::assemble( $outln, $done, $links );
					$output['outline']   = $outln;
					$output['archetype'] = (string) ( $oout['archetype'] ?? '' );
					$output['link_map']  = $links->map();
					$output['item']      = $c['item'];
					$claims              = array();
					foreach ( $done as $d ) {
						$claims = array_merge( $claims, (array) $d['claims_to_verify'] );
					}
					$output['claims'] = $claims;
					$this->s['edit']->enqueue_verify( $run_id, $cid, $in + array( 'post_id' => 0 ), (int) ( $job['id'] ?? 0 ), 'new_post' );
				}
				return Step_Result::succeeded( $output, Edit_Stage::usage( $res ) );
			case Validation_Outcome::REPAIR:
			case Validation_Outcome::TRUNCATION_RETRY:
				$this->s['jobs']->stash_attempt( (int) ( $job['id'] ?? 0 ), (string) ( $job['lease_token'] ?? '' ), Attempts::stash( $kind, $out->errors(), $used ), $res instanceof Result ? (string) $res->raw_text : '' );
				return Step_Result::retry( 0, Validation_Outcome::REPAIR === $kind ? 'validation_failed' : 'truncated' );
			case Validation_Outcome::TRANSIENT:
				return Step_Result::error( $out->error() );
			default:
				$gen->record( $run_id, 'failed', 'section_failed', $cid );
				return Step_Result::failed( 'validation_failed', 'A section of the new post was not usable; the new post was dropped.' );
		}
	}

	/**
	 * Builds the request and the validator context.
	 *
	 * @param array               $job     Job.
	 * @param Step_Context        $ctx     Context.
	 * @param array               $c       Item context.
	 * @param array               $outline Outline.
	 * @param array               $section Current section.
	 * @param array[]             $done    Earlier sections.
	 * @param Link_Target_Builder $links   Links.
	 * @param array               $state   Attempt state.
	 * @return array{request:Request,vctx:array}
	 */
	public function build( array $job, Step_Context $ctx, array $c, array $outline, array $section, array $done, Link_Target_Builder $links, array $state ): array {
		$gen   = $this->s['gen'];
		$in    = is_array( $job['input_json'] ?? null ) ? $job['input_json'] : array();
		$lang  = Generation_Inputs::site_language();
		$sid   = (string) $section['id'];
		$prevs = array();
		foreach ( $done as $i => $d ) {
			$row = array(
				'id'               => $d['id'],
				'heading'          => $d['heading'],
				'summary_for_next' => $d['summary'],
			);
			if ( count( $done ) - 1 === $i ) {
				$w                    = Text_Extractor::words( (string) $d['clean'] );
				$row['last_60_words'] = implode( ' ', array_slice( $w, -self::TAIL ) );
			}
			$prevs[] = $row;
		}
		$planned = array();
		foreach ( (array) ( $outline['internal_link_plan'] ?? array() ) as $l ) {
			if ( (string) $l['section_id'] === $sid ) {
				$planned[] = (string) $l['link_id'];
			}
		}
		$targets = array();
		$extra   = 0;
		foreach ( $links->map() as $lid => $pid ) {
			if ( in_array( $lid, $planned, true ) || $extra++ < 3 ) {
				$targets[] = array(
					'id'    => $lid,
					'title' => get_the_title( (int) $pid ),
				);
			}
		}
		$hints = array();
		foreach ( (array) ( $outline['needs_user_input'] ?? array() ) as $n ) {
			if ( (string) $n['section_id'] === $sid ) {
				$hints[] = $n;
			}
		}
		$related = $gen->related( (array) ( $c['candidate']['neighbours'] ?? array() ) );

		$sys          = $this->s['prompts']->system( 'section.v1', array( 'language' => $lang ) );
		$r            = new Request();
		$r->custom_id = 'j' . (int) ( $job['id'] ?? 0 );
		$r->stage     = 'section';
		$r->tier      = Tiers::DRAFT;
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
		$r->prefix_blocks[] = array(
			'label'     => 'OUTLINE',
			'text'      => (string) wp_json_encode( $outline ),
			'untrusted' => true,
		);
		foreach (
			array(
				'CURRENT_SECTION'   => $section,
				'PREVIOUS_SECTIONS' => $prevs,
				'RELATED_POSTS'     => $related,
				'OWNER_INPUT_HINTS' => $hints,
			) as $label => $data
		) {
			if ( array() !== $data ) {
				$r->user_blocks[] = array(
					'label'     => $label,
					'text'      => (string) wp_json_encode( $data ),
					'untrusted' => true,
				);
			}
		}
		if ( array() !== $targets ) {
			$r->user_blocks[] = array(
				'label'     => 'LINK_TARGETS',
				'text'      => (string) wp_json_encode( $targets ),
				'untrusted' => false,
			);
		}
		$feedback = array_values( array_map( 'strval', (array) ( $in['feedback'] ?? array() ) ) );
		if ( array() !== $feedback ) {
			$r->user_blocks[] = array(
				'label'     => 'EDITOR_FEEDBACK',
				'text'      => Edit_Stage::FEEDBACK_HEAD . "\n- " . implode( "\n- ", array_slice( $feedback, 0, 8 ) ),
				'untrusted' => true,
			);
		}
		$r->user_blocks[]     = array(
			'label'     => 'INSTRUCTION',
			'text'      => $this->s['prompts']->user_instruction( 'section.v1' ),
			'untrusted' => false,
		);
		$r->json_schema       = Stage_Registry::schema( Stage_Registry::SECTION );
		$r->schema_name       = 'bbai_section_v1';
		$r->temperature       = 0.6;
		$r->max_output_tokens = (int) ( Stage_Registry::budget( 'section' )['max_output_tokens'] ?? 2500 );
		$r->run_id            = $ctx->run_id();
		$r->job_id            = (int) ( $job['id'] ?? 0 );
		$r->purpose_kind      = array() !== $feedback ? 'regenerate' : '';
		$r->run_state         = array( 'trigger_type' => (string) ( $ctx->run()['trigger_type'] ?? '' ) );
		$r->attempt           = max( 1, (int) ( $job['attempts'] ?? 1 ) );
		if ( 'repair' === $state['next'] ) {
			$r = Repair::request( $r, $state['errors'], $this->s['prompts']->user_instruction( Prompt_Store::REPAIR ) );
		}
		$sources = array( (string) wp_json_encode( $outline ), (string) wp_json_encode( $related ) );
		foreach ( Generation_Inputs::evidence_text( $c['evidence'] ) as $ev ) {
			$sources[] = $ev['text'];
		}
		$last = end( $done );
		return array(
			'request' => $r,
			'vctx'    => array(
				'section_id'   => $sid,
				'heading'      => (string) $section['heading'],
				'target_words' => (int) $section['target_words'],
				'prev_opening' => is_array( $last ) ? self::opening( (string) $last['clean'] ) : '',
				'links'        => $links,
				'sources'      => $sources,
				'lang'         => $lang,
			),
		);
	}

	/**
	 * Semantic check (PIP-140); the HTML travels hex-encoded in `_html` (A-14-13).
	 *
	 * @param array $json Schema-valid answer.
	 * @param array $vctx Validator context (`section` => context).
	 * @return array{data:array,errors:array}
	 */
	public static function semantic( array $json, array $vctx ): array {
		$ctx           = (array) ( $vctx['section'] ?? $vctx );
		$json['_html'] = bin2hex( (string) ( $json['html'] ?? '' ) );
		return array(
			'data'   => $json,
			'errors' => self::errors( $json, $ctx ),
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
		$e    = array();
		$html = (string) ( $json['html'] ?? '' );
		$want = (string) ( $ctx['section_id'] ?? '' );
		if ( ! hash_equals( $want, (string) $json['section_id'] ) ) {
			$e[] = Validator::error( '$.section_id', 'section_id', (string) $json['section_id'] );
		}
		$conv = Html_To_Blocks::convert( $html, null, array( 'h2' ) );
		if ( is_wp_error( $conv ) ) {
			$e[] = Validator::error( '$.html', 'disallowed_markup', implode( ',', (array) ( $conv->get_error_data()['stripped'] ?? array() ) ) );
			return $e;
		}
		$text   = wp_strip_all_tags( str_replace( '<', ' <', (string) $conv['clean'] ) );
		$words  = count( Text_Extractor::words( $text ) );
		$target = max( 1, (int) ( $ctx['target_words'] ?? 1 ) );
		if ( $words < self::MIN_SHARE * $target || $words > self::MAX_SHARE * $target ) {
			$e[] = Validator::error( '$.html', 'word_count', 'measured ' . $words . ' words, target ' . $target );
		}
		$head = Generation_Inputs::norm( (string) ( $ctx['heading'] ?? '' ) );
		if ( preg_match_all( '/<h[3-6][^>]*>(.*?)<\/h[3-6]>/is', $html, $hm ) ) {
			foreach ( $hm[1] as $h ) {
				if ( hash_equals( $head, Generation_Inputs::norm( wp_strip_all_tags( $h ) ) ) ) {
					$e[] = Validator::error( '$.html', 'heading_repeat', $h );
				}
			}
		}
		$open = self::opening( $text );
		if ( '' !== $open && ( ( '' !== $head && 0 === strpos( $open, $head ) ) || hash_equals( (string) ( $ctx['prev_opening'] ?? '' ), $open ) ) ) {
			$e[] = Validator::error( '$.html', 'opening_repeat', $open );
		}
		$links = $ctx['links'] ?? null;
		if ( preg_match_all( '/data-link="([^"]*)"/', $html, $lm ) ) {
			foreach ( $lm[1] as $lid ) {
				if ( ! $links instanceof Link_Target_Builder || 0 === $links->post_id( $lid ) ) {
					$e[] = Validator::error( '$.html', 'unknown_link', $lid );
				}
			}
		}
		preg_match_all( '/\[\[INPUT:([A-Za-z0-9_-]+)\]\]/', $html, $tm );
		$tokens = array_values( array_unique( $tm[1] ) );
		$ids    = array_map( 'strval', array_column( (array) $json['needs_user_input'], 'id' ) );
		sort( $tokens );
		sort( $ids );
		if ( $tokens !== $ids ) {
			$e[] = Validator::error( '$.needs_user_input', 'input_tokens', implode( ',', array_diff( array_merge( $tokens, $ids ), array_intersect( $tokens, $ids ) ) ) );
		}
		$claims = strtolower( implode( ' ', array_column( (array) $json['claims_to_verify'], 'text' ) ) );
		$bad    = array();
		foreach ( Number_Guard::unknown( $text, (array) ( $ctx['sources'] ?? array() ), (string) ( $ctx['lang'] ?? 'en' ) ) as $u ) {
			if ( false === strpos( $claims, strtolower( $u['text'] ) ) ) {
				$bad[] = $u['text'];
			}
		}
		if ( count( $bad ) > Number_Guard::REPAIR_ABOVE ) {
			$e[] = Validator::error( '$.claims_to_verify', 'invented_numbers', implode( ', ', array_slice( $bad, 0, 5 ) ) );
		}
		return $e;
	}

	/**
	 * First twelve words, normalised.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function opening( string $text ): string {
		$w = preg_split( '/\s+/u', Generation_Inputs::norm( (string) preg_replace( '/[^\p{L}\p{N}\s]+/u', ' ', wp_strip_all_tags( str_replace( '<', ' <', $text ) ) ) ), -1, PREG_SPLIT_NO_EMPTY );
		return implode( ' ', array_slice( (array) $w, 0, self::OPENING ) );
	}
}
