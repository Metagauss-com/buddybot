<?php
/**
 * Approved new_post suggestions become drafts (SRS 07 SUG-060, SUG-031, SUG-141, SUG-143; WP-16a).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Apply;

use BuddyBot\Advisor\Authoring\AuthorResolver;
use BuddyBot\Advisor\Authoring\DisclosureMeta;
use BuddyBot\Advisor\Contracts\Logger;
use BuddyBot\Advisor\Images\ImageBrief;
use BuddyBot\Advisor\Jobs\Lock;
use BuddyBot\Advisor\Ops\OpExecutor;
use BuddyBot\Advisor\Pipeline\Eligibility;
use BuddyBot\Advisor\Seo\OpExecutors;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;
use BuddyBot\Advisor\Suggestions\ReasoningSchema;
use BuddyBot\Advisor\Suggestions\SensitiveTopicRules;
use BuddyBot\Advisor\Suggestions\Suggestion;
use BuddyBot\Advisor\Suggestions\SuggestionStateMachine;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Container id `apply.newpost`, called only by ApplyService (explicit admin approval). Always a
 * draft, always an existing author, no media, no new categories, no SEO meta (WP-16b).
 */
final class NewPostCreator {

	public const LOCK = 'apply_newpost';

	public const DEFAULT_MAX_OPEN = 15;

	public const SEO_FIELDS = array( 'seo_title', 'meta_description', 'focus_keyphrase' );

	/**
	 * Suggestions.
	 *
	 * @var SuggestionRepository
	 */
	private SuggestionRepository $repo;

	/**
	 * State machine.
	 *
	 * @var SuggestionStateMachine
	 */
	private SuggestionStateMachine $machine;

	/**
	 * Lock.
	 *
	 * @var Lock
	 */
	private Lock $lock;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Author resolver.
	 *
	 * @var AuthorResolver
	 */
	private AuthorResolver $authors;

	/**
	 * Constructor.
	 *
	 * @param SuggestionRepository   $repo    Repository.
	 * @param SuggestionStateMachine $machine State machine.
	 * @param Lock                   $lock    Lock.
	 * @param Logger                 $logger  Logger.
	 * @param AuthorResolver|null    $authors Resolver.
	 */
	public function __construct( SuggestionRepository $repo, SuggestionStateMachine $machine, Lock $lock, Logger $logger, ?AuthorResolver $authors = null ) {
		$this->repo    = $repo;
		$this->machine = $machine;
		$this->lock    = $lock;
		$this->logger  = $logger;
		$this->authors = null === $authors ? new AuthorResolver( $logger ) : $authors;
	}

	/**
	 * Open AI drafts (SUG-061).
	 *
	 * @return int
	 */
	public static function open_ai_drafts(): int {
		return DisclosureMeta::open_ai_drafts();
	}

	/**
	 * Creates the draft.
	 *
	 * @param array $row     Suggestion row.
	 * @param array $inputs  Needs-input values saved in the same call.
	 * @param int   $user_id Approving user (must be the current user).
	 * @return array|\WP_Error {status, post_id, edit_url, author_id, warnings, seo_pending}
	 */
	public function create( array $row, array $inputs, int $user_id ) {
		$id     = (int) $row['id'];
		$denied = ApplyService::denied( $user_id, 0 );
		if ( null !== $denied ) {
			$this->refused( $id, $user_id );
			return $denied;
		}
		if ( 'applied' === (string) $row['status'] ) {
			return $this->already( $row );
		}
		$s = Suggestion::from_row( $row );
		if ( 'new_post' !== $s->type() ) {
			return SuggestionStateMachine::error( 'invalid_transition', array( 'id' => $id ) );
		}
		if ( 'needs_input' === $s->status() || ( 'proposed' === $s->status() && array() !== $inputs ) ) {
			$saved = $this->machine->save_inputs( $id, $inputs, $user_id );
			if ( $saved instanceof \WP_Error ) {
				return $saved;
			}
			$row = $saved;
			$s   = Suggestion::from_row( $row );
		}
		if ( 'needs_input' === $s->status() || array() !== $s->required_inputs_missing() ) {
			return SuggestionStateMachine::error( 'missing_input', array( 'id' => $id ) );
		}
		if ( 'proposed' !== $s->status() ) {
			return SuggestionStateMachine::error(
				'invalid_transition',
				array(
					'id'     => $id,
					'status' => $s->status(),
				)
			);
		}
		if ( ! ReasoningSchema::valid( $row['reasoning'] ?? null, is_array( $row['evidence'] ?? null ) ? $row['evidence'] : null ) ) {
			return SuggestionStateMachine::error( 'reasoning_invalid', array( 'id' => $id ) );
		}
		$in = self::fields( $s );
		if ( 'product' === $in['post_type'] || ! in_array( $in['post_type'], Eligibility::post_types(), true ) || ! post_type_exists( $in['post_type'] ) ) {
			return SuggestionStateMachine::error(
				'post_unavailable',
				array(
					'id'     => $id,
					'reason' => 'post_type',
				)
			);
		}
		if ( ! SensitiveTopicRules::new_post_allowed( (string) ( $s->payload()['sensitive_topic'] ?? 'none' ) ) ) { // WP-16d second line (SUG-178).
			return SuggestionStateMachine::error(
				'post_unavailable',
				array(
					'id'     => $id,
					'reason' => 'sensitive_topic',
				)
			);
		}
		$type_obj = get_post_type_object( $in['post_type'] );
		if ( ! $type_obj || ! current_user_can( $type_obj->cap->create_posts ) ) {
			$this->refused( $id, $user_id );
			return SuggestionStateMachine::error(
				'apply_forbidden',
				array(
					'status'  => 403,
					'post_id' => 0,
				)
			);
		}
		$content = self::fill( $in['content_markup'], OpExecutor::inputs_for( $s ) );
		if ( false !== strpos( $content, '[[NEEDS:' ) || false !== strpos( $content, '[[INPUT:' ) ) {
			return SuggestionStateMachine::error( 'missing_input', array( 'id' => $id ) );
		}
		if ( 1 === preg_match( '/<\s*(svg|canvas)\b/i', $content ) || '' === trim( $content ) ) {
			return SuggestionStateMachine::error( 'disallowed_markup', array( 'id' => $id ) );
		}
		$handle = $this->lock->try_acquire( self::LOCK, ApplyService::LOCK_TTL );
		if ( null === $handle ) {
			return SuggestionStateMachine::error(
				'apply_locked',
				array(
					'id'     => $id,
					'status' => 409,
				)
			);
		}
		try {
			$acc = $this->machine->transition( $id, 'accept', array( 'user_id' => $user_id ) );
			if ( $acc instanceof \WP_Error ) {
				$now = $this->repo->find( $id );
				return is_array( $now ) && 'applied' === (string) $now['status'] ? $this->already( $now ) : $acc;
			}
			return $this->insert( Suggestion::from_row( $acc ), $in, $content, $user_id );
		} finally {
			$this->lock->release( $handle );
		}
	}

	/**
	 * Insert and record (under the lock, row accepted).
	 *
	 * @param Suggestion $s       Suggestion.
	 * @param array      $in      Fields.
	 * @param string     $content Filled content.
	 * @param int        $user_id User.
	 * @return array|\WP_Error
	 */
	private function insert( Suggestion $s, array $in, string $content, int $user_id ) {
		$id       = $s->id();
		$author   = $this->authors->resolve( $s, $user_id );
		$warnings = $author['warnings'];
		foreach ( array( $in['requested_status'], (string) ( $in['input_status'] ?? '' ) ) as $req ) {
			if ( '' !== $req && ! in_array( $req, ApplyService::ALLOWED_NEW_STATUSES, true ) ) {
				$warnings[] = 'status_draft';
				$this->logger->info(
					'The new article was saved as a draft, never published.',
					array(
						'channel'       => 'apply',
						'code'          => 'AI-APL-020',
						'suggestion_id' => $id,
					)
				);
				break;
			}
		}
		$tax     = self::taxonomy( $in, $warnings );
		$postarr = array(
			'post_type'    => $in['post_type'],
			'post_status'  => ApplyService::ALLOWED_NEW_STATUSES[0],
			'post_author'  => $author['user_id'],
			'post_title'   => $in['working_title'],
			'post_excerpt' => $in['excerpt'],
			'post_content' => $content,
		) + $tax;
		$slug    = sanitize_title( $in['slug'] );
		if ( '' !== $slug && wp_unique_post_slug( $slug, 0, 'private', $in['post_type'], 0 ) === $slug ) {
			$postarr['post_name'] = $slug;
		}
		$force = static function ( $data ) {
			if ( is_array( $data ) ) {
				$data['post_status'] = ApplyService::ALLOWED_NEW_STATUSES[0];
			}
			return $data;
		};
		add_filter( 'wp_insert_post_data', $force, PHP_INT_MAX );
		try {
			$pid = wp_insert_post( wp_slash( $postarr ), true );
		} catch ( \Throwable $e ) {
			$pid = new \WP_Error( 'exception', get_class( $e ) );
		} finally {
			remove_filter( 'wp_insert_post_data', $force, PHP_INT_MAX );
		}
		if ( $pid instanceof \WP_Error || ! is_int( $pid ) || $pid <= 0 ) {
			$code = $pid instanceof \WP_Error ? sanitize_key( (string) $pid->get_error_code() ) : 'insert_failed';
			$this->machine->transition(
				$id,
				'apply_failed',
				array(
					'user_id' => $user_id,
					'set'     => array( 'last_error' => 'insert_failed' ),
				)
			);
			$this->logger->error(
				'The new article could not be created.',
				array(
					'channel'       => 'apply',
					'code'          => 'AI-APL-021',
					'suggestion_id' => $id,
					'error'         => $code,
				)
			);
			do_action( 'bbai_apply_failed', $s, 'insert_failed' );
			return SuggestionStateMachine::error(
				'insert_failed',
				array(
					'id'    => $id,
					'error' => $code,
				)
			);
		}
		$now = Clock::now_gmt();
		$ok  = DisclosureMeta::record(
			$pid,
			array(
				'type'           => 'new_post',
				'suggestion_id'  => $id,
				'run_id'         => $s->run_id(),
				'provider'       => (string) ( $s->to_array()['provider'] ?? '' ),
				'model'          => (string) ( $s->to_array()['model'] ?? '' ),
				'prompt_version' => (string) ( $s->to_array()['prompt_version'] ?? '' ),
				'approved_by'    => $user_id,
				'approved_gmt'   => $now,
				'scope'          => 'full',
				'ops_applied'    => 0,
			)
		);
		$ok  = ImageBrief::store( $pid, $in['image_briefs'] ) && $ok;
		if ( ! $ok ) {
			$warnings[] = 'meta_failed';
		}
		$this->authors->advance();
		$done = $this->machine->transition(
			$id,
			'apply_done',
			array(
				'user_id' => $user_id,
				'set'     => array(
					'created_post_id' => $pid,
					'decided_gmt'     => $now,
					'decided_by'      => $user_id,
					'applied_gmt'     => $now,
					'last_error'      => '',
				),
			)
		);
		if ( $done instanceof \WP_Error ) {
			$warnings[] = 'status_not_saved';
		}
		$seo = array();
		foreach ( self::SEO_FIELDS as $f ) {
			if ( '' !== trim( (string) ( $in['post'][ $f ] ?? '' ) ) ) {
				$seo[] = $f;
			}
		}
		$wrote = OpExecutors::new_post( $pid, (array) ( $in['post'] ?? array() ), $seo ); // WP-16b: via the active adapter.
		$seo   = $wrote['pending'];
		if ( array() !== $wrote['failed'] ) {
			$warnings[] = 'seo_failed'; // Post kept (SUG-060 step 8).
		}
		$this->audit( $id, $pid, $user_id );
		do_action( 'bbai_after_new_post', Suggestion::from_row( $this->repo->find( $id ) ?? $s->to_array() ), $pid );
		return array(
			'status'      => 'applied',
			'post_id'     => $pid,
			'edit_url'    => admin_url( 'post.php?post=' . $pid . '&action=edit' ),
			'author_id'   => (int) $author['user_id'],
			'warnings'    => array_values( array_unique( $warnings ) ),
			'seo_pending' => $seo,
		);
	}

	/**
	 * Payload fields (WP-14 Newpost_Assembler shape under payload.post).
	 *
	 * @param Suggestion $s Suggestion.
	 * @return array
	 */
	private static function fields( Suggestion $s ): array {
		$p      = $s->payload();
		$post   = is_array( $p['post'] ?? null ) ? $p['post'] : array();
		$inputs = $s->input_values();
		$briefs = $post['image_briefs'] ?? ( $p['image_briefs'] ?? ( $p['image_note'] ?? array() ) );
		$title  = (string) ( $post['working_title'] ?? ( $post['title'] ?? '' ) );
		return array(
			'post'              => $post,
			'post_type'         => sanitize_key( (string) ( $post['post_type'] ?? 'post' ) ),
			'content_markup'    => (string) ( $post['content_markup'] ?? ( $post['blocks_html'] ?? '' ) ),
			'working_title'     => sanitize_text_field( '' !== $title ? $title : $s->title() ),
			'slug'              => (string) ( $post['slug'] ?? '' ),
			'excerpt'           => sanitize_textarea_field( (string) ( $post['excerpt'] ?? '' ) ),
			'category_term_ids' => array_values( array_filter( array_map( 'intval', (array) ( $post['category_term_ids'] ?? array() ) ) ) ),
			'tag_names'         => array_values( array_filter( array_map( 'sanitize_text_field', array_filter( (array) ( $post['tag_names'] ?? array() ), 'is_scalar' ) ) ) ),
			'image_briefs'      => is_array( $briefs ) ? $briefs : array(),
			'requested_status'  => sanitize_key( (string) ( $post['status'] ?? '' ) ),
			'input_status'      => is_scalar( $inputs['post_status'] ?? null ) ? sanitize_key( (string) $inputs['post_status'] ) : '',
		);
	}

	/**
	 * Category ids that exist in a taxonomy of the type (never created); tags by name (new ones only
	 * with allow_new_tags).
	 *
	 * @param array    $in       Fields.
	 * @param string[] $warnings Warnings (by reference).
	 * @return array post_category / tax_input.
	 */
	private static function taxonomy( array $in, array &$warnings ): array {
		$taxes = get_object_taxonomies( $in['post_type'] );
		$input = array();
		foreach ( $in['category_term_ids'] as $tid ) {
			$term = get_term( $tid );
			if ( $term instanceof \WP_Term && in_array( $term->taxonomy, $taxes, true ) && is_taxonomy_hierarchical( $term->taxonomy ) ) {
				$input[ $term->taxonomy ][] = (int) $term->term_id;
			} else {
				$warnings[] = 'category_dropped';
			}
		}
		if ( array() !== $in['tag_names'] && in_array( 'post_tag', $taxes, true ) ) {
			$allow = (bool) Settings::get( Options::SET_ALLOW_NEW_TAGS, false );
			foreach ( $in['tag_names'] as $name ) {
				if ( term_exists( $name, 'post_tag' ) || $allow ) {
					$input['post_tag'][] = $name;
				} else {
					$warnings[] = 'tag_manual';
				}
			}
		}
		$out = array();
		if ( isset( $input['category'] ) ) {
			$out['post_category'] = $input['category'];
			unset( $input['category'] );
		}
		if ( array() !== $input ) {
			$out['tax_input'] = $input;
		}
		return $out;
	}

	/**
	 * Token replacement through the one existing replacer (OpExecutor, WP-15a); never a second one.
	 *
	 * @param string $text   Markup.
	 * @param array  $inputs Inputs.
	 * @return string
	 */
	private static function fill( string $text, array $inputs ): string {
		$m = new \ReflectionMethod( OpExecutor::class, 'fill' );
		$m->setAccessible( true );
		return (string) $m->invoke( null, $text, $inputs );
	}

	/**
	 * Applied row: already_applied with the created post.
	 *
	 * @param array $row Row.
	 * @return \WP_Error
	 */
	private function already( array $row ): \WP_Error {
		return SuggestionStateMachine::error(
			'already_applied',
			array(
				'status' => 409,
				'id'     => (int) $row['id'],
				'result' => array(
					'status'  => 'applied',
					'post_id' => (int) ( $row['created_post_id'] ?? 0 ),
				),
			)
		);
	}

	/**
	 * Refusal line (ids only).
	 *
	 * @param int $id      Suggestion.
	 * @param int $user_id User.
	 * @return void
	 */
	private function refused( int $id, int $user_id ): void {
		$this->logger->warning(
			'Apply refused.',
			array(
				'channel'       => 'apply',
				'code'          => 'AI-APL-001',
				'suggestion_id' => $id,
				'user_id'       => $user_id,
			)
		);
	}

	/**
	 * Audit row (ids only).
	 *
	 * @param int $id      Suggestion.
	 * @param int $post_id Post.
	 * @param int $user_id User.
	 * @return void
	 */
	private function audit( int $id, int $post_id, int $user_id ): void {
		$ctx = array(
			'channel'       => 'apply',
			'code'          => ApplyService::AUDIT_APPLIED,
			'suggestion_id' => $id,
			'post_id'       => $post_id,
			'user_id'       => $user_id,
		);
		if ( method_exists( $this->logger, 'audit' ) ) {
			$this->logger->audit( 'New post draft created.', $ctx );
			return;
		}
		$this->logger->info( 'New post draft created.', $ctx );
	}
}
