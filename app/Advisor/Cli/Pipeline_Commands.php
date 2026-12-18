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
		\WP_CLI::log( (string) wp_json_encode( Candidate_Builder::instant( (int) ( $assoc_args['limit'] ?? 10 ) ) ) );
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
}
