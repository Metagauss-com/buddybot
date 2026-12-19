<?php
/**
 * WP-CLI `wp bbai candidates run|instant`, `wp bbai pipeline plan <run_id>`, `wp bbai fingerprint` (WP-13b).
 *
 * All read-only: nothing here calls a provider or writes a row.
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Cli;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Pipeline\Candidate_Builder;
use BuddyBot\Advisor\Pipeline\Fingerprinter;
use BuddyBot\Advisor\Pipeline\Plan_Items;
use BuddyBot\Advisor\Pipeline\Block_Index;
use BuddyBot\Advisor\Pipeline\Op_Applier_Preview;
use BuddyBot\Advisor\Pipeline\Post_Blocks;
use BuddyBot\Advisor\Pipeline\Verify_Checks;
use BuddyBot\Advisor\Pipeline\Stages\Digest_Stage;
use BuddyBot\Advisor\Rest\StatusController;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pipeline part 2 commands.
 */
final class Pipeline_Commands {

	/**
	 * `wp bbai candidates run [--post=<id>] [--json]`: builds candidates now without storing them.
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	public static function candidates_run( array $args, array $assoc_args ): void {
		unset( $args );
		$out = self::candidates_data( (int) ( $assoc_args['post'] ?? 0 ) );
		// WP-CLI turns `--json` into `--format=json`.
		if ( isset( $assoc_args['json'] ) || 'json' === ( $assoc_args['format'] ?? '' ) ) {
			\WP_CLI::log( (string) wp_json_encode( $out ) );
			return;
		}
		foreach ( $out['candidates'] as $c ) {
			\WP_CLI::log( sprintf( '%s %s post=%d score=%s query=%s', $c['candidate_id'], $c['kind'], (int) $c['post_id'], (string) $c['score'], (string) $c['primary_query'] ) );
		}
		\WP_CLI::log( sprintf( '%d candidates', count( $out['candidates'] ) ) );
	}

	/**
	 * Candidates body (testable).
	 *
	 * @param int $post_id Scope to one post (0 = whole site).
	 * @return array{candidates: array, stats: array}
	 */
	public static function candidates_data( int $post_id ): array {
		$run = array(
			'id'          => 0,
			'created_gmt' => gmdate( 'Y-m-d H:i:s' ),
			'scope_json'  => $post_id > 0 ? array( 'post_id' => $post_id ) : array(),
		);
		$res = Bootstrap::container()->get( 'pipeline.candidates' )->build( $run, '' );
		return array(
			'candidates' => $res['candidates'],
			'stats'      => $res['stats'],
		);
	}

	/**
	 * `wp bbai candidates instant [--limit=<n>]`: PHP-only insight lists (PIP-204).
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	public static function candidates_instant( array $args, array $assoc_args ): void {
		unset( $args );
		\WP_CLI::log( (string) wp_json_encode( self::instant_data( (int) ( $assoc_args['limit'] ?? 10 ) ) ) );
	}

	/**
	 * The instant lists with the same plan gate as REST: a plan without the detector feature gets an
	 * empty list and `locked` true (Entitlements::can(), never a premium class).
	 *
	 * @param int $limit Rows per list.
	 * @return array
	 */
	public static function instant_data( int $limit ): array {
		$gated = StatusController::gate_lists( Candidate_Builder::instant( $limit ) );
		return $gated['lists'] + array( 'locked' => $gated['locked'] );
	}

	/**
	 * `wp bbai pipeline plan <run_id>`: the stored plan of a run.
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	public static function plan( array $args, array $assoc_args ): void {
		unset( $assoc_args );
		\WP_CLI::log( (string) wp_json_encode( self::plan_data( (int) ( $args[0] ?? 0 ) ) ) );
	}

	/**
	 * Plan body (testable).
	 *
	 * @param int $run_id Run.
	 * @return array
	 */
	public static function plan_data( int $run_id ): array {
		$runs = Bootstrap::container()->get( 'repo.runs' );
		$run  = $runs->find( $run_id );
		if ( ! is_array( $run ) ) {
			return array(
				'run_id' => $run_id,
				'error'  => 'not_found',
			);
		}
		$plan = (array) ( $run['stats_json']['plan'] ?? array() );
		return array(
			'run_id'        => $run_id,
			'status'        => (string) $run['status'],
			'admin_summary' => (string) ( $plan['admin_summary'] ?? '' ),
			'items'         => ( new Plan_Items( $runs ) )->for_run( $run_id ),
			'skipped'       => (array) ( $plan['skipped'] ?? array() ),
		);
	}

	/**
	 * `wp bbai fingerprint <post_id> --type=<action> --query=<q> [--title=<t>] [--change-kind=<k>] [--lang=<l>]`.
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	public static function fingerprint( array $args, array $assoc_args ): void {
		\WP_CLI::log( (string) wp_json_encode( self::fingerprint_data( (int) ( $args[0] ?? 0 ), $assoc_args ) ) );
	}

	/**
	 * Fingerprint body (testable).
	 *
	 * @param int   $post_id    Target post (0 for a new post).
	 * @param array $assoc_args Flags.
	 * @return array
	 */
	public static function fingerprint_data( int $post_id, array $assoc_args ): array {
		$item = array(
			'action'         => sanitize_key( (string) ( $assoc_args['type'] ?? 'edit' ) ),
			'target_post_id' => $post_id,
			'primary_query'  => sanitize_text_field( (string) ( $assoc_args['query'] ?? '' ) ),
			'working_title'  => sanitize_text_field( (string) ( $assoc_args['title'] ?? '' ) ),
			'change_kind'    => sanitize_key( (string) ( $assoc_args['change-kind'] ?? '' ) ),
		);
		return Fingerprinter::for_item( $item, (string) ( $assoc_args['lang'] ?? '' ) );
	}

	/**
	 * `wp bbai generate show <run_id>`: generation stats and suggestion ids of a run (read only).
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	public static function generate_show( array $args, array $assoc_args ): void {
		unset( $assoc_args );
		\WP_CLI::log( (string) wp_json_encode( self::generate_data( (int) ( $args[0] ?? 0 ) ) ) );
	}

	/**
	 * Generation body (testable): ids, counts and reason codes only.
	 *
	 * @param int $run_id Run.
	 * @return array
	 */
	public static function generate_data( int $run_id ): array {
		$run = Bootstrap::container()->get( 'repo.runs' )->find( $run_id );
		if ( ! is_array( $run ) ) {
			return array(
				'run_id' => $run_id,
				'error'  => 'not_found',
			);
		}
		$rows = Bootstrap::container()->get( 'repo.suggestions' )->list( array( 'run_id' => $run_id ), 'id', 'asc', 200, 0 );
		return array(
			'run_id'         => $run_id,
			'status'         => (string) $run['status'],
			'generation'     => (array) ( $run['stats_json']['generation'] ?? array() ),
			'skipped'        => (array) ( $run['stats_json']['skipped'] ?? array() ),
			'suggestion_ids' => array_map( 'intval', array_column( $rows, 'id' ) ),
		);
	}

	/**
	 * `wp bbai verify checks <suggestion_id>`: re-runs the programmatic checks (read only, no model call).
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	public static function verify_checks( array $args, array $assoc_args ): void {
		unset( $assoc_args );
		\WP_CLI::log( (string) wp_json_encode( self::verify_data( (int) ( $args[0] ?? 0 ) ) ) );
	}

	/**
	 * Checks body (testable).
	 *
	 * @param int $id Suggestion id.
	 * @return array
	 */
	public static function verify_data( int $id ): array {
		$row = Bootstrap::container()->get( 'repo.suggestions' )->find( $id );
		if ( ! is_array( $row ) ) {
			return array(
				'suggestion_id' => $id,
				'error'         => 'not_found',
			);
		}
		$p   = is_array( $row['payload'] ?? null ) ? $row['payload'] : array();
		$pid = (int) $row['post_id'];
		if ( 'new_post' === $row['type'] ) {
			$a  = (array) ( $p['post'] ?? array() );
			$pl = array(
				'kind'             => 'new_post',
				'content'          => (string) ( $a['blocks_html'] ?? '' ),
				'changed'          => (string) ( $a['text'] ?? '' ),
				'seo_title'        => (string) ( $a['seo_title'] ?? '' ),
				'meta_description' => (string) ( $a['meta_description'] ?? '' ),
				'link_ids'         => array_values( (array) ( $a['link_ids'] ?? array() ) ),
				'inputs'           => array_column( (array) ( $a['needs_input'] ?? array() ), 'id' ),
				'headings'         => (array) ( $p['headings'] ?? array() ),
			);
		} else {
			$post = get_post( $pid );
			$prev = $post instanceof \WP_Post ? Op_Applier_Preview::apply( Block_Index::build( $post ), (array) ( $p['ops'] ?? array() ), $post ) : null;
			$html = implode( "\n", array_column( (array) ( $p['ops'] ?? array() ), 'new_html' ) );
			$pl   = array(
				'kind'         => 'edit',
				'content'      => is_array( $prev ) ? (string) $prev['content'] : '',
				'changed'      => wp_strip_all_tags( str_replace( '<', ' <', $html ) ),
				'changed_html' => $html,
				'link_ids'     => array_values( (array) ( $p['link_map'] ?? array() ) ),
				'inputs'       => array_column( (array) ( $row['needs_input'] ?? array() ), 'id' ),
			);
		}
		return array(
			'suggestion_id' => $id,
			'checks'        => Verify_Checks::run(
				$pl,
				array(
					'post_id' => $pid,
					'lang'    => (string) get_bloginfo( 'language' ),
				)
			),
		);
	}

	/**
	 * `wp bbai blocks <post_id>`: the POST_BLOCKS rendering sent to the model (no model call).
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	public static function blocks( array $args, array $assoc_args ): void {
		unset( $assoc_args );
		$post = get_post( (int) ( $args[0] ?? 0 ) );
		if ( ! $post instanceof \WP_Post ) {
			\WP_CLI::error( 'Post not found.' );
			return;
		}
		$r = Post_Blocks::render( $post, array(), Digest_Stage::payload_level() );
		\WP_CLI::log( 'mode=' . $r['mode'] . ' words=' . (int) $r['words'] );
		\WP_CLI::log( $r['text'] );
	}
}
