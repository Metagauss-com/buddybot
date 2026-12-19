<?php
/**
 * WP-CLI commands `wp bbai demo seed [--reset]` and `wp bbai demo clear` (WP-QA-b, D-138).
 *
 * Fills a LOCAL screenshot site with believable dummy data for the visual QA runner. Refuses to run
 * unless the environment type is local or development AND the constant BBAI_DEMO is true. Makes no
 * AI, Google, mail or licence request. Every row it writes is tagged and listed in the manifest
 * option, and `clear` removes only those rows and restores the options it changed.
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Cli;

use BuddyBot\Advisor\Pipeline\Block_Index;
use BuddyBot\Advisor\Pipeline\Discard_Matcher;
use BuddyBot\Advisor\Pipeline\Evidence;
use BuddyBot\Advisor\Pipeline\Generation_Inputs;
use BuddyBot\Advisor\Pipeline\Stages\Finalize_Stage;
use BuddyBot\Advisor\Pipeline\Voice_Profile;
use BuddyBot\Advisor\Google\Fetch_Job;
use BuddyBot\Advisor\Rest\StatusController;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\DigestRepository;
use BuddyBot\Advisor\Storage\Repository\DiscardRepository;
use BuddyBot\Advisor\Storage\Repository\JobRepository;
use BuddyBot\Advisor\Storage\Repository\LedgerRepository;
use BuddyBot\Advisor\Storage\Repository\LogRepository;
use BuddyBot\Advisor\Storage\Repository\NoticeRepository;
use BuddyBot\Advisor\Storage\Repository\RunRepository;
use BuddyBot\Advisor\Storage\Repository\SnapshotRepository;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;
use BuddyBot\Advisor\Suggestions\SensitiveTopicRules;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\Secret_Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Guarded demo data seed (QA only).
 */
final class DemoCommand {

	/** Manifest option: what the seed created and the option values it replaced. */
	public const MANIFEST = 'bbai_demo_seed';

	/** Tag on every seeded row (key prefixes, context/extra markers, post meta). */
	public const TAG = 'demo';

	/** Post meta that marks seeded posts and attachments. */
	public const POST_META = '_bbai_demo';

	/** Fixed post ids tried first (import_id), so screenshots stay comparable between seeds. */
	public const FIRST_POST_ID = 9001;

	/** Fake provider key (never a real key; no request is ever made with it). */
	private const FAKE_KEY = 'demo-not-a-real-key-0000';

	/** Options the seed may change (restored by clear). */
	private const OPTIONS = array( Options::CONSENT, Options::PROVIDER_SETTINGS, Options::GOOGLE_SOURCES, Options::BUDGET, Options::SETTINGS );

	/**
	 * Test seam: null = real environment check; true/false = forced answer.
	 *
	 * @var bool|null
	 */
	public static $allow = null;

	/**
	 * Fills the site with demo data.
	 *
	 * ## OPTIONS
	 *
	 * [--reset]
	 * : Clear an earlier seed first, then seed again.
	 *
	 * [--user=<id>]
	 * : Admin user who owns notices and decisions (default: the first administrator).
	 *
	 * [--format=<format>]
	 * : table or json (json prints the manifest ids, used by tests/visual/shots.mjs).
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	public static function seed( array $args, array $assoc_args ): void {
		$why = self::refusal();
		if ( '' !== $why ) {
			\WP_CLI::error( $why );
		}
		$manifest = self::seed_data( ! empty( $assoc_args['reset'] ), (int) ( $assoc_args['user'] ?? 0 ) );
		if ( isset( $assoc_args['format'] ) && 'json' === $assoc_args['format'] ) {
			\WP_CLI::line( (string) wp_json_encode( self::public_manifest( $manifest ) ) );
			return;
		}
		$rows = array();
		foreach ( $manifest['ids'] as $kind => $ids ) {
			$rows[] = array(
				'kind'  => $kind,
				'count' => count( $ids ),
			);
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'kind', 'count' ) );
		/* translators: %s: seed id. */
		\WP_CLI::success( sprintf( __( 'Demo data ready (seed %s).', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $manifest['seed'] ) );
	}

	/**
	 * Removes only the demo rows and restores the options the seed changed.
	 *
	 * @return void
	 */
	public static function clear(): void {
		$why = self::refusal();
		if ( '' !== $why ) {
			\WP_CLI::error( $why );
		}
		$n = self::clear_data();
		/* translators: %d: number of removed rows. */
		\WP_CLI::success( sprintf( __( 'Removed %d demo rows.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $n ) );
	}

	/**
	 * Why the command may not run here ('' = allowed).
	 *
	 * @return string
	 */
	public static function refusal(): string {
		if ( null !== self::$allow ) {
			return self::$allow ? '' : __( 'Demo data is only for local QA sites (needs a local environment and BBAI_DEMO).', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
		}
		$env = function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'production';
		if ( ! in_array( $env, array( 'local', 'development' ), true ) || ! defined( 'BBAI_DEMO' ) || true !== constant( 'BBAI_DEMO' ) ) {
			return __( 'Demo data is only for local QA sites (needs a local environment and BBAI_DEMO).', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
		}
		if ( ! Migrator::is_installed() ) {
			return __( 'AI Content Automator is not installed.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
		}
		return '';
	}

	/**
	 * Manifest of the current seed, or null.
	 *
	 * @return array|null
	 */
	public static function manifest(): ?array {
		$m = get_option( self::MANIFEST, null );
		return is_array( $m ) && isset( $m['ids'] ) ? $m : null;
	}

	/**
	 * Seeds (idempotent: an existing seed is returned unchanged unless $reset).
	 *
	 * @param bool $reset   Clear first.
	 * @param int  $user_id Owner (0 = first administrator).
	 * @return array Manifest.
	 * @throws \RuntimeException When refused.
	 */
	public static function seed_data( bool $reset = false, int $user_id = 0 ): array {
		if ( '' !== self::refusal() ) {
			throw new \RuntimeException( 'refused' );
		}
		$old = self::manifest();
		if ( null !== $old && ! $reset ) {
			return $old;
		}
		if ( null !== $old ) {
			self::clear_data();
		}
		$user = $user_id > 0 ? $user_id : self::first_admin();
		$m    = array(
			'seed'    => self::TAG . '-' . gmdate( 'Ymd', Clock::now() ),
			'user_id' => $user,
			'options' => array(),
			'secrets' => array(),
			'keys'    => array(),
			'ids'     => array(
				'posts'       => array(),
				'runs'        => array(),
				'jobs'        => array(),
				'ledger'      => array(),
				'suggestions' => array(),
				'notices'     => array(),
				'logs'        => array(),
				'snapshots'   => array(),
			),
		);
		foreach ( self::OPTIONS as $opt ) {
			$m['options'][ $opt ] = get_option( $opt, null );
		}
		// Written early so a failed seed can still be cleared.
		update_option( self::MANIFEST, $m, false );
		$prev = wp_get_current_user()->ID;
		wp_set_current_user( $user );
		try {
			$m = self::settings( $m );
			$m = self::posts( $m );
			$m = self::snapshots( $m );
			$m = self::runs( $m );
			$m = self::suggestions( $m );
			$m = self::notices( $m );
			$m = self::logs( $m );
		} finally {
			update_option( self::MANIFEST, $m, false );
			wp_set_current_user( $prev );
			delete_transient( StatusController::INSIGHTS_KEY );
		}
		return $m;
	}

	/**
	 * Removes the seeded rows (each row re-checked for its demo tag) and restores options.
	 *
	 * @return int Rows removed.
	 */
	public static function clear_data(): int {
		$m = self::manifest();
		if ( null === $m ) {
			return 0;
		}
		$ids = $m['ids'];
		$n   = 0;

		$sug  = new SuggestionRepository();
		$keep = array();
		foreach ( (array) $ids['suggestions'] as $id ) {
			$r = $sug->find( (int) $id );
			if ( null !== $r && 0 === strpos( (string) $r['plan_item_key'], self::TAG . '-' ) ) {
				$keep[] = (int) $id;
			}
		}
		$n += $sug->delete_by_ids( $keep );

		$jobs = new JobRepository();
		$runs = new RunRepository();
		$keep = array();
		foreach ( (array) $ids['runs'] as $id ) {
			$r = $runs->find( (int) $id );
			if ( null !== $r && ( 0 === strpos( (string) $r['idempotency_key'], self::TAG . ':' ) || ( is_array( $r['settings_json'] ) && ! empty( $r['settings_json'][ self::TAG ] ) ) ) ) {
				$keep[] = (int) $id;
				foreach ( JobRepository::STAGES as $stage ) {
					$n += $jobs->delete_by_ids( array_map( 'intval', array_column( $jobs->in_stage( (int) $id, $stage ), 'id' ) ) );
				}
			}
		}
		$n += $runs->delete_by_ids( $keep );

		$ledger = new LedgerRepository();
		$keep   = array();
		foreach ( (array) $ids['ledger'] as $id ) {
			$r = $ledger->find( (int) $id );
			if ( null !== $r && 0 === strpos( (string) $r['request_id'], self::TAG . '-' ) ) {
				$keep[] = (int) $id;
			}
		}
		$n += $ledger->delete_ids( $keep );

		$notices = new NoticeRepository();
		$keep    = array();
		foreach ( (array) $ids['notices'] as $id ) {
			$r = $notices->find( (int) $id );
			if ( null !== $r && 0 === strpos( (string) $r['dedupe_key'], self::TAG . ':' ) ) {
				$keep[] = (int) $id;
			}
		}
		$n += $notices->delete_by_ids( $keep );

		$logs = new LogRepository();
		$keep = array();
		foreach ( (array) $ids['logs'] as $id ) {
			$r = $logs->find( (int) $id );
			if ( null !== $r && is_array( $r['context'] ) && ! empty( $r['context'][ self::TAG ] ) ) {
				$keep[] = (int) $id;
			}
		}
		$n += $logs->delete_by_ids( $keep );

		$snaps = new SnapshotRepository();
		$keep  = array();
		foreach ( (array) $ids['snapshots'] as $id ) {
			$r = $snaps->find( (int) $id );
			if ( null !== $r && is_array( $r['extra'] ) && ! empty( $r['extra'][ self::TAG ] ) ) {
				$keep[] = (int) $id;
			}
		}
		$n += $snaps->delete_by_ids( $keep );

		$digests = new DigestRepository();
		foreach ( (array) $ids['posts'] as $id ) {
			if ( '1' === (string) get_post_meta( (int) $id, self::POST_META, true ) ) {
				$digests->delete( (int) $id );
				if ( wp_delete_post( (int) $id, true ) ) {
					++$n;
				}
			}
		}

		$store = new Secret_Store();
		foreach ( (array) ( $m['secrets'] ?? array() ) as $secret ) {
			$store->delete( (string) $secret );
		}
		foreach ( (array) ( $m['options'] ?? array() ) as $opt => $value ) {
			if ( in_array( $opt, self::OPTIONS, true ) ) {
				if ( null === $value ) {
					delete_option( $opt );
				} else {
					update_option( $opt, $value, false );
				}
			}
		}
		delete_option( self::MANIFEST );
		delete_transient( StatusController::INSIGHTS_KEY );
		return $n;
	}

	/**
	 * Manifest fields the screenshot runner needs (ids by key, no option values).
	 *
	 * @param array $m Manifest.
	 * @return array
	 */
	public static function public_manifest( array $m ): array {
		return array(
			'seed'   => $m['seed'],
			'keys'   => $m['keys'],
			'counts' => array_map( 'count', $m['ids'] ),
		);
	}

	// ---- parts ------------------------------------------------------------------------------

	/**
	 * Consent, connections (fake status), budget caps and a finished setup.
	 *
	 * @param array $m Manifest.
	 * @return array
	 */
	private static function settings( array $m ): array {
		update_option(
			Options::CONSENT,
			array(
				'version'       => 1,
				'granted_gmt'   => Clock::now_gmt( -40 * DAY_IN_SECONDS ),
				'granted_by'    => (int) $m['user_id'],
				'providers'     => array( 'anthropic', 'google_gsc' ),
				'scopes'        => array( 'titles', 'excerpts', 'bodies', 'urls', 'gsc' ),
				'payload_level' => 'full_content',
			),
			false
		);
		$store = new Secret_Store();
		if ( 'missing' === $store->status( 'provider:anthropic' ) && $store->set( 'provider:anthropic', self::FAKE_KEY )->ok ) {
			$m['secrets'][] = 'provider:anthropic';
		}
		$ps           = get_option( Options::PROVIDER_SETTINGS, array() );
		$ps           = is_array( $ps ) ? $ps : array();
		$ps['active'] = 'anthropic';
		update_option( Options::PROVIDER_SETTINGS, $ps, false );
		update_option( Options::GOOGLE_SOURCES, array( 'gsc' => 'csv' ), false );
		$budget                     = get_option( Options::BUDGET, array() );
		$budget                     = is_array( $budget ) ? $budget : array();
		$budget['month_cap_micros'] = 25000000;
		$budget['day_cap_micros']   = 3000000;
		$budget['run_cap_micros']   = 2000000;
		update_option( Options::BUDGET, $budget, false );
		$all = get_option( Options::SETTINGS, array() );
		$all = is_array( $all ) ? $all : array();
		$ob  = is_array( $all['onboarding'] ?? null ) ? $all['onboarding'] : array();
		foreach ( array( 'voice', 'budget', 'estimate', 'finish' ) as $task ) {
			$ob[ $task ] = Clock::now_gmt( -30 * DAY_IN_SECONDS );
		}
		$all['onboarding'] = $ob;
		update_option( Options::SETTINGS, $all, false );
		return $m;
	}

	/**
	 * Twelve published posts of a fictional garden-tools shop blog (plus one image attachment).
	 *
	 * @param array $m Manifest.
	 * @return array
	 */
	private static function posts( array $m ): array {
		$day = 0;
		foreach ( self::post_texts() as $i => $p ) {
			$body = '';
			foreach ( $p[2] as $j => $para ) {
				if ( 1 === $j ) {
					$body .= "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">" . esc_html( $p[1] ) . "</h2>\n<!-- /wp:heading -->\n\n";
				}
				$body .= "<!-- wp:paragraph -->\n<p>" . esc_html( $para ) . "</p>\n<!-- /wp:paragraph -->\n\n";
			}
			$day += 9;
			$id   = wp_insert_post(
				array(
					'import_id'     => self::FIRST_POST_ID + $i,
					'post_type'     => 'post',
					'post_status'   => 'publish',
					'post_title'    => $p[0],
					'post_name'     => self::TAG . '-' . sanitize_title( $p[0] ),
					'post_content'  => trim( $body ),
					'post_excerpt'  => $p[2][0],
					'post_date_gmt' => Clock::now_gmt( -( 120 - $day ) * DAY_IN_SECONDS ),
					'meta_input'    => array( self::POST_META => '1' ),
				),
				true
			);
			if ( is_wp_error( $id ) ) {
				continue;
			}
			$m['ids']['posts'][]      = (int) $id;
			$m['keys'][ 'post' . $i ] = (int) $id;
		}
		// One image attachment (no file) for the alt-text suggestion.
		$att = wp_insert_attachment(
			array(
				'post_title'     => 'Pruning saw on a workbench',
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'inherit',
				'guid'           => home_url( '/wp-content/uploads/demo-pruning-saw.jpg' ),
				'meta_input'     => array( self::POST_META => '1' ),
			),
			false,
			(int) ( $m['keys']['post2'] ?? 0 )
		);
		if ( ! is_wp_error( $att ) && $att > 0 ) {
			$m['ids']['posts'][]     = (int) $att;
			$m['keys']['attachment'] = (int) $att;
		}
		Block_Index::reset();
		return $m;
	}

	/**
	 * Thirteen weeks of CSV search data: two posts losing clicks, two posts sharing a query.
	 *
	 * @param array $m Manifest.
	 * @return array
	 */
	private static function snapshots( array $m ): array {
		$end  = strtotime( Fetch_Job::last_week_end( gmdate( 'Y-m-d', Clock::now() ) ) . ' 00:00:00 UTC' );
		$rows = array();
		$qs   = self::queries();
		foreach ( $m['ids']['posts'] as $n => $pid ) {
			if ( ! isset( $m['keys'][ 'post' . $n ] ) ) {
				continue;
			}
			for ( $w = 0; $w < 13; $w++ ) {
				$to     = gmdate( 'Y-m-d', $end - $w * 7 * DAY_IN_SECONDS );
				$from   = gmdate( 'Y-m-d', $end - ( $w * 7 + 6 ) * DAY_IN_SECONDS );
				$base   = 40 + ( ( $n * 37 ) % 90 );
				$clicks = $base + ( $w % 3 ) * 4;
				// Posts 0 and 3 lost traffic over the last four weeks.
				if ( in_array( $n, array( 0, 3 ), true ) && $w < 4 ) {
					$clicks = (int) round( $clicks * 0.45 );
				}
				$impr   = $clicks * 22 + $n * 15;
				$rows[] = self::snap( $from, $to, $pid, 'page', '', $clicks, $impr, 8.0 + ( $n % 9 ) * 1.3 );
				$q      = $qs[ $n % count( $qs ) ];
				$rows[] = self::snap( $from, $to, $pid, 'query', $q, (int) round( $clicks / 3 ), (int) round( $impr / 2 ), 11.0 + ( $n % 7 ) );
				// Posts 4 and 5 compete for the same query.
				if ( in_array( $n, array( 4, 5 ), true ) ) {
					$rows[] = self::snap( $from, $to, $pid, 'query', 'best pruning saw for small gardens', 6 + $n, 210 + $n * 20, 13.5 );
				}
			}
		}
		$repo = new SnapshotRepository();
		$repo->upsert_many( $rows );
		$from = gmdate( 'Y-m-d', $end - 97 * DAY_IN_SECONDS );
		foreach ( $repo->rows_for_source( 'csv', $from, gmdate( 'Y-m-d', $end ) ) as $r ) {
			if ( is_array( $r['extra'] ) && ! empty( $r['extra'][ self::TAG ] ) ) {
				$m['ids']['snapshots'][] = (int) $r['id'];
			}
		}
		return $m;
	}

	/**
	 * One snapshot row.
	 *
	 * @param string $from     Period start.
	 * @param string $to       Period end.
	 * @param int    $pid      Post id.
	 * @param string $kind     page|query.
	 * @param string $query    Query.
	 * @param int    $clicks   Clicks.
	 * @param int    $impr     Impressions.
	 * @param float  $position Position.
	 * @return array
	 */
	private static function snap( string $from, string $to, int $pid, string $kind, string $query, int $clicks, int $impr, float $position ): array {
		return array(
			'source'       => 'csv',
			'period_type'  => 'week',
			'period_start' => $from,
			'period_end'   => $to,
			'page_id'      => $pid,
			'post_id'      => $pid,
			'query_hash'   => '' === $query ? '' : sha1( $query ),
			'query'        => $query,
			'row_kind'     => $kind,
			'clicks'       => $clicks,
			'impressions'  => max( 1, $impr ),
			'ctr'          => $impr > 0 ? $clicks / $impr : 0,
			'position'     => $position,
			'extra'        => array( self::TAG => true ),
			'fetched_gmt'  => Clock::now_gmt(),
		);
	}

	/**
	 * One finished run and one failed run with stage history, and a month of ledger spend.
	 *
	 * @param array $m Manifest.
	 * @return array
	 */
	private static function runs( array $m ): array {
		$runs   = new RunRepository();
		$jobs   = new JobRepository();
		$ledger = new LedgerRepository();
		$posts  = array_values( array_filter( $m['keys'], 'is_int' ) );
		// Today's daily refresh run, finished, so the daily task does not start a real one on the
		// seeded site (same idempotency key; an existing non-demo row is left alone).
		$today = Clock::now_gmt( -2 * HOUR_IN_SECONDS );
		$fresh = $runs->create(
			array(
				'idempotency_key' => 'refresh:' . gmdate( 'Y-m-d', Clock::now() ),
				'trigger_type'    => 'daily',
				'mode'            => 'refresh',
				'status'          => 'completed',
				'stage'           => 'finalize',
				'settings_json'   => array( self::TAG => true ),
				'created_gmt'     => $today,
				'started_gmt'     => $today,
				'finished_gmt'    => $today,
			)
		);
		if ( is_array( $fresh['settings_json'] ?? null ) && ! empty( $fresh['settings_json'][ self::TAG ] ) ) {
			$m['ids']['runs'][] = (int) $fresh['id'];
		}
		$specs = array(
			'done'   => array( 'completed', 3, '', '' ),
			'failed' => array( 'failed', 1, 'provider_unavailable', 'The AI provider did not answer after 4 tries (HTTP 529, overloaded). Nothing was changed on your site.' ),
		);
		foreach ( $specs as $key => $s ) {
			$start                      = Clock::now_gmt( -$s[1] * DAY_IN_SECONDS );
			$run                        = $runs->create(
				array(
					'idempotency_key'   => self::TAG . ':' . $key,
					'trigger_type'      => 'done' === $key ? 'manual' : 'daily',
					'mode'              => 'analysis',
					'status'            => 'running',
					'stage'             => 'collect',
					'budget_cap_micros' => 2000000,
					'created_by'        => (int) $m['user_id'],
					'created_gmt'       => $start,
					'started_gmt'       => $start,
				)
			);
			$rid                        = (int) $run['id'];
			$m['ids']['runs'][]         = $rid;
			$m['keys'][ 'run_' . $key ] = $rid;
			$stages                     = 'done' === $key ? JobRepository::STAGES : array( 'collect', 'digest', 'profile', 'candidates', 'plan', 'execute' );
			$total                      = 0;
			$failed                     = 0;
			foreach ( $stages as $si => $stage ) {
				$items = array();
				$many  = in_array( $stage, array( 'digest', 'execute', 'verify' ), true ) ? 6 : 1;
				for ( $k = 0; $k < $many; $k++ ) {
					$items[] = array(
						'item_type' => $many > 1 ? 'post' : 'site',
						'item_id'   => $many > 1 ? (int) ( $posts[ $k ] ?? 0 ) : 0,
						'item_key'  => self::TAG . '-' . $stage . '-' . $k,
						'priority'  => 100 - $si,
					);
				}
				$jobs->enqueue_many( $rid, $stage, $items );
				$total += count( $items );
				$job    = $jobs->claim( $rid, 60 );
				while ( null !== $job ) {
					$bad = 'failed' === $key && 'execute' === $stage && (int) substr( (string) $job['item_key'], -1 ) < 2;
					if ( $bad ) {
						$jobs->fail( (int) $job['id'], (string) $job['lease_token'], 'provider_unavailable', 'HTTP 529 overloaded (demo).' );
						++$failed;
					} else {
						$jobs->complete(
							(int) $job['id'],
							(string) $job['lease_token'],
							array(
								'provider'    => 'anthropic',
								'model'       => 'claude-demo',
								'tokens_in'   => 1800 + $si * 120,
								'tokens_out'  => 420 + $si * 40,
								'cost_micros' => 9000 + $si * 1500,
							)
						);
					}
					$job = $jobs->claim( $rid, 60 );
				}
			}
			foreach ( $stages as $stage ) {
				foreach ( $jobs->in_stage( $rid, $stage ) as $j ) {
					$m['ids']['jobs'][] = (int) $j['id'];
				}
			}
			$runs->set_progress( $rid, $total, $total - $failed, $failed );
			$runs->merge_stats(
				$rid,
				array(
					'posts_seen'  => 12,
					'suggestions' => 'done' === $key ? 14 : 0,
				)
			);
			$runs->transition(
				$rid,
				'running',
				$s[0],
				array(
					'stage'         => 'done' === $key ? 'finalize' : 'execute',
					'error_code'    => $s[2],
					'error_message' => $s[3],
					'spent_micros'  => 'done' === $key ? 412000 : 96000,
					'tokens_in'     => 'done' === $key ? 61200 : 14100,
					'tokens_out'    => 'done' === $key ? 15800 : 3100,
					'finished_gmt'  => Clock::now_gmt( -$s[1] * DAY_IN_SECONDS + 1260 ),
				)
			);
		}
		// A month of spend: one or two calls per day since the first of the month.
		$today = (int) gmdate( 'j', Clock::now() );
		$month = gmdate( 'Y-m-', Clock::now() );
		$purp  = array( 'digest', 'plan', 'execute', 'verify', 'profile' );
		for ( $d = 1; $d <= $today; $d++ ) {
			for ( $k = 0; $k < 1 + ( $d % 2 ); $k++ ) {
				$id = $ledger->reserve(
					array(
						'run_id'      => 0 === $d % 3 ? (int) $m['keys']['run_done'] : 0,
						'job_id'      => null,
						'usage_date'  => $month . sprintf( '%02d', $d ),
						'provider'    => 0 === ( $d + $k ) % 4 ? 'openai' : 'anthropic',
						'model'       => 0 === ( $d + $k ) % 4 ? 'gpt-demo-mini' : 'claude-demo',
						'tier'        => 0 === $k ? 'standard' : 'economy',
						'purpose'     => $purp[ ( $d + $k ) % count( $purp ) ],
						'created_gmt' => $month . sprintf( '%02d', $d ) . ' 0' . ( 3 + $k ) . ':15:00',
					)
				);
				if ( $id > 0 ) {
					$ledger->settle(
						$id,
						array(
							'tokens_in'   => 4000 + $d * 310,
							'tokens_out'  => 900 + $d * 45,
							'cost_micros' => 180000 + ( $d * 53000 ) % 610000,
							'request_id'  => self::TAG . '-' . $d . '-' . $k,
							'http_status' => 200,
							'status'      => 'settled',
						)
					);
					$m['ids']['ledger'][] = $id;
				}
			}
		}
		return $m;
	}

	/**
	 * Fourteen suggestions across statuses and kinds, with outcomes and history rows.
	 *
	 * @param array $m Manifest.
	 * @return array
	 */
	private static function suggestions( array $m ): array {
		$repo      = new SuggestionRepository();
		$digests   = new DigestRepository();
		$finalizer = new Finalize_Stage( new JobRepository(), $repo, new Discard_Matcher( new DiscardRepository() ), new Generation_Inputs( new RunRepository(), $digests, new Voice_Profile( $digests ) ) );
		$run       = (int) $m['keys']['run_done'];
		$uid       = (int) $m['user_id'];
		$ago       = static function ( int $days ): string {
			return Clock::now_gmt( -$days * DAY_IN_SECONDS );
		};
		$specs     = self::suggestion_specs( $m );
		foreach ( $specs as $key => $s ) {
			$row = 'edit' === $s['kind'] ? self::edit_row( $finalizer, $run, $key, $s ) : self::plain_row( $run, $key, $s );
			if ( ! is_array( $row ) ) {
				continue;
			}
			if ( ! empty( $s['sensitive'] ) ) {
				$row = SensitiveTopicRules::apply( $row, 'health' );
			}
			$row = array_merge(
				$row,
				array(
					'plan_item_key' => self::TAG . '-' . $key,
					'run_id'        => $run,
					'created_gmt'   => $ago( $s['age'] ),
					'updated_gmt'   => $ago( max( 0, $s['age'] - 1 ) ),
					'ready_gmt'     => $ago( $s['age'] ),
				),
				$s['set'] ?? array()
			);
			if ( ! empty( $s['decided'] ) ) {
				$row['decided_gmt'] = $ago( $s['decided'] );
				$row['decided_by']  = $uid;
			}
			if ( isset( $s['verdict'] ) ) {
				$row['outcome_json'] = self::outcome( $s['verdict'], $ago( 1 ) );
			}
			$id = $repo->insert( $row );
			if ( $id > 0 ) {
				$m['ids']['suggestions'][]         = $id;
				$m['keys'][ 'suggestion_' . $key ] = $id;
			}
		}
		return $m;
	}

	/**
	 * Suggestion definitions (key => spec).
	 *
	 * @param array $m Manifest.
	 * @return array
	 */
	private static function suggestion_specs( array $m ): array {
		$p    = static function ( int $n ) use ( $m ): int {
			return (int) ( $m['keys'][ 'post' . $n ] ?? 0 );
		};
		$long = 'Rewrite the opening of the beginner pruning guide so it answers the question readers type into search first, explains when to prune fruit trees versus flowering shrubs in plain words, and moves the long history of pruning tools further down the page where it no longer pushes the answer below the fold';
		return array(
			'long'        => array(
				'kind'  => 'edit',
				'post'  => $p( 0 ),
				'title' => $long,
				'why'   => str_repeat( 'Clicks on this guide fell by more than half over the last four weeks while impressions stayed level, which usually means the page still shows up in search but the snippet and the first paragraph no longer convince people to open it. ', 3 ) . 'Competing pages answer the timing question in their first sentence [E1].',
				'ops'   => array( array( 'replace_block', 0, 'Prune most fruit trees in late winter, before buds open, and flowering shrubs right after they bloom. This guide shows the cuts step by step.' ), array( 'insert_after', 1, 'If you only remember one rule: cut back to a healthy bud, at a slight angle, and never leave a stub.' ) ),
				'age'   => 2,
			),
			'meta'        => array(
				'kind'  => 'edit',
				'post'  => $p( 1 ),
				'title' => 'Sharper excerpt for the hedge trimmer comparison',
				'why'   => 'The search snippet reuses an old excerpt that mentions a discontinued model [E1].',
				'ops'   => array( array( 'meta', 'excerpt', 'We compared six cordless hedge trimmers on weight, battery life and cut quality. Here is the one we would buy.' ) ),
				'age'   => 3,
			),
			'new_post'    => array(
				'kind'    => 'new_post',
				'title'   => 'How to store garden tools over winter',
				'age'     => 20,
				'set'     => array(
					'status'          => 'applied',
					'applied_gmt'     => Clock::now_gmt( -18 * DAY_IN_SECONDS ),
					'created_post_id' => $p( 11 ),
				),
				'decided' => 18,
				'verdict' => 'declined',
			),
			'input'       => array(
				'kind'  => 'edit',
				'post'  => $p( 2 ),
				'title' => 'Add your own test results to the pruning saw review',
				'why'   => 'Readers search for real-world cutting times, which the review does not give yet [E1].',
				'ops'   => array( array( 'insert_after', 0, 'In our test the saw cut a 5 cm branch in [[INPUT:n1]] seconds.' ) ),
				'needs' => array(
					array(
						'id'     => 'n1',
						'kind'   => 'number',
						'prompt' => 'How many seconds did the 5 cm cut take in your test?',
						'why'    => 'Only you know your own measurement.',
					),
				),
				'age'   => 1,
			),
			'sensitive'   => array(
				'kind'      => 'edit',
				'post'      => $p( 6 ),
				'title'     => 'Update the safety advice on garden chemicals',
				'why'       => 'The page ranks for questions about skin contact with plant sprays [E1].',
				'ops'       => array( array( 'replace_block', 0, 'Wear gloves when you mix sprays, and wash skin with water for 15 minutes after contact.' ) ),
				'sensitive' => true,
				'age'       => 1,
			),
			'task'        => array(
				'kind'  => 'manual_task',
				'post'  => $p( 7 ),
				'title' => 'Replace the blurry hero image on the compost guide',
				'age'   => 4,
			),
			'alt'         => array(
				'kind'       => 'media_alt',
				'post'       => $p( 2 ),
				'attachment' => (int) ( $m['keys']['attachment'] ?? 0 ),
				'title'      => 'Describe the pruning saw photo for screen readers',
				'age'        => 2,
			),
			'stale'       => array(
				'kind'  => 'edit',
				'post'  => $p( 8 ),
				'title' => 'Refresh the lawn mower buying checklist',
				'why'   => 'The checklist still lists last year\'s prices [E1].',
				'ops'   => array( array( 'replace_block', 0, 'Use this checklist before you buy: deck width, grass box size, battery or petrol, and noise.' ) ),
				'set'   => array(
					'status'        => 'stale',
					'needs_recheck' => 1,
				),
				'age'   => 12,
			),
			'applied'     => array(
				'kind'    => 'edit',
				'post'    => $p( 3 ),
				'title'   => 'Answer the watering question first',
				'why'     => 'Readers ask how often to water new trees [E1].',
				'ops'     => array( array( 'replace_block', 0, 'Water a newly planted tree deeply once a week for its first summer.' ) ),
				'set'     => array(
					'status'      => 'applied',
					'applied_gmt' => Clock::now_gmt( -28 * DAY_IN_SECONDS ),
					'ops_applied' => 1,
				),
				'decided' => 28,
				'verdict' => 'improved',
				'age'     => 30,
			),
			'partial'     => array(
				'kind'    => 'edit',
				'post'    => $p( 4 ),
				'title'   => 'Tighten the secateurs guide intro and add a tip',
				'why'     => 'The guide competes with a newer post for the same query [E1].',
				'ops'     => array( array( 'replace_block', 0, 'Bypass secateurs make clean cuts on living stems; anvil secateurs suit dead wood.' ), array( 'insert_after', 1, 'Oil the pivot once a month.' ) ),
				'set'     => array(
					'status'      => 'applied',
					'applied_gmt' => Clock::now_gmt( -25 * DAY_IN_SECONDS ),
					'ops_applied' => 1,
				),
				'decided' => 25,
				'verdict' => 'flat',
				'age'     => 27,
			),
			'task_done'   => array(
				'kind'    => 'manual_task',
				'post'    => $p( 9 ),
				'title'   => 'Add a table of tool sizes to the raised bed guide',
				'set'     => array(
					'status'      => 'applied',
					'applied_gmt' => Clock::now_gmt( -21 * DAY_IN_SECONDS ),
				),
				'decided' => 21,
				'verdict' => 'insufficient_data',
				'age'     => 22,
			),
			'undone'      => array(
				'kind'    => 'edit',
				'post'    => $p( 5 ),
				'title'   => 'Shorter intro for the wheelbarrow review',
				'why'     => 'The intro repeats the title [E1].',
				'ops'     => array( array( 'replace_block', 0, 'Our pick carries 100 litres and still fits through a narrow gate.' ) ),
				'set'     => array(
					'status'      => 'applied',
					'applied_gmt' => Clock::now_gmt( -9 * DAY_IN_SECONDS ),
					'undone_gmt'  => Clock::now_gmt( -8 * DAY_IN_SECONDS ),
					'ops_applied' => 1,
				),
				'decided' => 8,
				'age'     => 10,
			),
			'discarded'   => array(
				'kind'    => 'edit',
				'post'    => $p( 10 ),
				'title'   => 'Rename the seed starting guide',
				'why'     => 'The title does not use the words people search for [E1].',
				'ops'     => array( array( 'meta', 'excerpt', 'Start seeds indoors six weeks before the last frost.' ) ),
				'set'     => array(
					'status'         => 'discarded_idea',
					'discard_mode'   => 'idea',
					'discard_reason' => 'not_relevant',
				),
				'decided' => 6,
				'age'     => 7,
			),
			'regenerated' => array(
				'kind'    => 'edit',
				'post'    => $p( 1 ),
				'title'   => 'Clearer comparison table for hedge trimmers',
				'why'     => 'The table is hard to read on phones [E1].',
				'ops'     => array( array( 'replace_block', 0, 'See the table below for weight, battery life and price at a glance.' ) ),
				'set'     => array( 'status' => 'superseded' ),
				'decided' => 5,
				'age'     => 6,
			),
		);
	}

	/**
	 * Edit row built by the real Finalize_Stage::row() from a canned draft (no AI call).
	 *
	 * @param Finalize_Stage $stage Stage.
	 * @param int            $run   Run id.
	 * @param string         $key   Spec key.
	 * @param array          $s     Spec.
	 * @return array|null
	 */
	private static function edit_row( Finalize_Stage $stage, int $run, string $key, array $s ): ?array {
		$post = get_post( (int) $s['post'] );
		if ( ! $post instanceof \WP_Post ) {
			return null;
		}
		$leaves = array_values(
			array_filter(
				Block_Index::build( $post ),
				static function ( $l ) {
					return 'core/paragraph' === ( $l['name'] ?? '' );
				}
			)
		);
		$ops    = array();
		foreach ( $s['ops'] as $o ) {
			if ( 'meta' === $o[0] ) {
				$ops[] = self::op(
					'update_meta',
					null,
					'',
					array(
						'meta_field' => $o[1],
						'new_value'  => $o[2],
					)
				);
				continue;
			}
			$leaf  = $leaves[ min( (int) $o[1], count( $leaves ) - 1 ) ] ?? null;
			$ops[] = self::op( $o[0], $leaf, "<!-- wp:paragraph -->\n<p>" . esc_html( $o[2] ) . "</p>\n<!-- /wp:paragraph -->" );
		}
		$c     = array(
			'item'      => array(
				'candidate_id'    => self::TAG . '-' . $key,
				'action'          => 'edit',
				'target_post_id'  => (int) $s['post'],
				'primary_query'   => self::queries()[ strlen( $key ) % count( self::queries() ) ],
				'working_title'   => $s['title'],
				'change_kind'     => 'rewrite_intro',
				'expected_impact' => 'medium',
			),
			'evidence'  => array(
				array(
					'key'  => 'E1',
					'text' => 'Average position 12.4 with 2,310 impressions and 41 clicks in the last 28 days (demo data).',
				),
			),
			'candidate' => array(
				'metrics' => array(
					'impr_w90' => 6930,
					'position' => 12.4,
					'ctr'      => 0.0177,
				),
			),
			'stats'     => array(),
		);
		$draft = array(
			'output_json' => array(
				'mode'   => 'full',
				'result' => array(
					'ops'              => $ops,
					'reasoning'        => array(
						'why_this_post'    => $s['why'],
						'what_changes'     => 'The first paragraph answers the main question directly; the rest of the post stays as it is.',
						'expected_benefit' => 'More searchers may open the page because the snippet answers their question.',
						'evidence_refs'    => array( 'E1' ),
						'risks'            => '',
					),
					'needs_user_input' => $s['needs'] ?? array(),
					'claims_to_verify' => array(),
					'change_summary'   => 'Intro rewrite.',
				),
			),
			'provider'    => 'anthropic',
			'model'       => 'claude-demo',
		);
		$ver   = array(
			'output_json' => array(
				'checks'  => array(),
				'verdict' => array( 'verdict' => 'pass' ),
				'route'   => array(
					'reason' => '',
					'flags'  => array(),
				),
			),
		);
		$row   = $stage->row( $run, $c, 'edit', $draft, $ver, 1 );
		if ( ! is_array( $row ) ) {
			return null;
		}
		$row['priority'] = 'long' === $key ? 90 : (int) $row['priority'];
		return $row;
	}

	/**
	 * Normalised op (Edit_Validator::normalise shape).
	 *
	 * @param string     $kind Op.
	 * @param array|null $leaf Target leaf.
	 * @param string     $html New HTML.
	 * @param array      $over Overrides.
	 * @return array
	 */
	private static function op( string $kind, ?array $leaf, string $html, array $over = array() ): array {
		return $over + array(
			'op'            => $kind,
			'block_index'   => null === $leaf ? -1 : 0,
			'path'          => null === $leaf ? '' : (string) $leaf['path'],
			'hash'          => null === $leaf ? '' : (string) $leaf['hash'],
			'block_name'    => null === $leaf ? '' : (string) $leaf['name'],
			'new_html'      => $html,
			'markup'        => '',
			'meta_field'    => 'none',
			'new_value'     => '',
			'op_reason'     => 'Answers the reader\'s question sooner.',
			'evidence_refs' => array( 'E1' ),
		);
	}

	/**
	 * New post, manual task or alt-text row as the pipeline stores it.
	 *
	 * @param int    $run Run id.
	 * @param string $key Spec key.
	 * @param array  $s   Spec.
	 * @return array
	 */
	private static function plain_row( int $run, string $key, array $s ): array {
		$note = array(
			'why_this_post'    => 'Search data shows steady interest in this topic on the demo site.',
			'what_changes'     => 'manual_task' === $s['kind'] ? 'A change the plugin cannot make by itself.' : ( 'media_alt' === $s['kind'] ? 'A short, plain description of the image.' : 'A new guide that answers a common question.' ),
			'expected_benefit' => 'May help readers and search engines understand the page.',
			'evidence'         => array(
				array(
					'key'  => 'E1',
					'text' => 'Query "store garden tools winter" with 940 impressions and no matching post (demo data).',
				),
			),
			'risks'            => '',
		);
		if ( 'new_post' === $s['kind'] ) {
			$payload = array(
				'post'     => array(
					'title'       => $s['title'],
					'slug'        => 'store-garden-tools-winter',
					'excerpt'     => 'Clean, dry and oil your tools before you put them away for winter.',
					'blocks_html' => "<!-- wp:paragraph -->\n<p>Clean, dry and oil every tool before winter. Rust starts in damp sheds.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Clean first</h2>\n<!-- /wp:heading -->\n\n<!-- wp:paragraph -->\n<p>Scrub soil off with a stiff brush and dry the metal parts.</p>\n<!-- /wp:paragraph -->",
					'status'      => 'draft',
				),
				'headings' => array( 'Clean first', 'Oil the blades', 'Hang, do not stack' ),
				'intro'    => 'Clean, dry and oil every tool before winter.',
			);
		} elseif ( 'manual_task' === $s['kind'] ) {
			$payload = array(
				'why_not_automated' => 'Images are never replaced automatically.',
				'steps'             => array(
					array( 'text' => 'Open the post in the editor.' ),
					array(
						'text'    => 'Replace the first image with a sharp photo of a finished compost heap.',
						'heading' => 'What goes in the heap',
					),
					array(
						'text'      => 'Use this alt text:',
						'copy_text' => 'Finished dark compost in a wooden bin',
					),
				),
			);
		} else {
			$payload = array(
				'ops' => array(
					array(
						'op'            => 'update_image_alt',
						'attachment_id' => (int) ( $s['attachment'] ?? 0 ),
						'new_value'     => 'Pruning saw with a curved blade resting on a wooden workbench',
						'op_reason'     => 'The image has no alt text.',
					),
				),
			);
		}
		return array(
			'run_id'      => $run,
			'post_id'     => 'new_post' === $s['kind'] ? 0 : (int) ( $s['post'] ?? 0 ),
			'type'        => $s['kind'],
			'status'      => 'proposed',
			'priority'    => 50,
			'title'       => $s['title'],
			'reasoning'   => (string) wp_json_encode( $note ),
			'evidence'    => Evidence::with_extras(
				$note['evidence'],
				array(
					'metrics' => array(
						'impr_w90' => 940,
						'ctr'      => 0,
					),
				),
				array( 'primary_query' => 'store garden tools winter' )
			),
			'payload'     => $payload,
			'ops_total'   => 'media_alt' === $s['kind'] ? 1 : 0,
			'fp_exact'    => sha1( self::TAG . $key ),
			'fp_topic'    => sha1( self::TAG . 'topic' . $key ),
			'simhash'     => '0123456789abcdef',
			'provider'    => 'anthropic',
			'model'       => 'claude-demo',
			'cost_micros' => 24000,
		);
	}

	/**
	 * Outcome record in the OutcomeMeasurer shape.
	 *
	 * @param string $verdict  Verdict.
	 * @param string $measured Measured GMT.
	 * @return array
	 */
	private static function outcome( string $verdict, string $measured ): array {
		$after = array(
			'improved'          => array( 96, 2400, 7.1 ),
			'flat'              => array( 60, 2210, 11.8 ),
			'declined'          => array( 22, 1300, 15.2 ),
			'insufficient_data' => array( 3, 90, 0 ),
		)[ $verdict ];
		return array(
			'window_days'    => 28,
			'change_kind'    => 'rewrite_intro',
			'before'         => array(
				'clicks'      => 58,
				'impressions' => 2150,
				'ctr'         => 0.027,
				'position'    => 12.1,
			),
			'after'          => array(
				'clicks'      => $after[0],
				'impressions' => $after[1],
				'ctr'         => $after[1] > 0 ? round( $after[0] / $after[1], 4 ) : 0.0,
				'position'    => $after[2],
			),
			'queries'        => array(),
			'site_trend_pct' => 2.5,
			'confounders'    => array(),
			'verdict'        => $verdict,
			'measured_gmt'   => $measured,
		);
	}

	/**
	 * Eight notices for the owner (four unread, one critical).
	 *
	 * @param array $m Manifest.
	 * @return array
	 */
	private static function notices( array $m ): array {
		$repo = new NoticeRepository();
		$uid  = (int) $m['user_id'];
		$list = array(
			array( 'review_ready', 'info', 'Six suggestions are ready for review', 'The daily run finished and found six changes worth a look.', false, 0 ),
			array( 'run_failed', 'error', 'The daily run stopped: the AI provider did not answer', 'The provider was overloaded after four tries. Nothing was changed on your site. Retry the failed items when you are ready.', false, 1 ),
			array( 'budget_warning', 'warning', 'You have used 80% of this month\'s AI budget', 'Spending is on track to reach the monthly cap before the month ends.', false, 2 ),
			array( 'manual_task', 'info', 'A task needs you: replace the hero image on the compost guide', 'BuddyBot cannot replace images by itself.', false, 4 ),
			array( 'outcomes_ready', 'success', 'Results are in for three applied changes', 'One improved, one stayed flat and one has too little data yet.', true, 5 ),
			array( 'stale_suggestions', 'warning', 'One suggestion is out of date', 'The post changed after the suggestion was made.', true, 7 ),
			array( 'run_completed', 'success', 'Run finished: 14 suggestions', 'The manual run finished in 21 minutes.', true, 3 ),
			array( 'update_notes', 'info', 'What is new in BuddyBot 2.0', 'Guided tours, the review workspace and results.', true, 12 ),
		);
		foreach ( $list as $i => $n ) {
			$id = $repo->insert_or_merge(
				array(
					'user_id'     => $uid,
					'type'        => $n[0],
					'level'       => $n[1],
					'code'        => $n[0],
					'dedupe_key'  => self::TAG . ':' . $i,
					'title'       => $n[2],
					'body'        => $n[3],
					'run_id'      => 'run_failed' === $n[0] ? (int) ( $m['keys']['run_failed'] ?? 0 ) : 0,
					'created_gmt' => Clock::now_gmt( -$n[5] * DAY_IN_SECONDS - 3600 ),
					'updated_gmt' => Clock::now_gmt( -$n[5] * DAY_IN_SECONDS - 3600 ),
					'read_gmt'    => $n[4] ? Clock::now_gmt( -$n[5] * DAY_IN_SECONDS ) : null,
				)
			);
			if ( $id > 0 ) {
				$m['ids']['notices'][] = $id;
			}
		}
		return $m;
	}

	/**
	 * Log rows at every severity, one with a very long message.
	 *
	 * @param array $m Manifest.
	 * @return array
	 */
	private static function logs( array $m ): array {
		$repo = new LogRepository();
		$long = 'Google Search Console import skipped 1,204 rows because their page addresses could not be matched to a post on this site; most of them point to tag archives, paginated category pages and an old /shop/ section that now redirects to the home page, which is expected after the site move in spring and needs no action unless you want those pages measured too.';
		$list = array(
			array( 'debug', 'runner', 'tick', 'Runner tick: 3 jobs claimed, 0 left in this slice.' ),
			array( 'info', 'pipeline', 'stage_done', 'Stage digest finished for 12 posts.' ),
			array( 'info', 'google', 'csv_import', 'CSV import stored 13 weeks of search data.' ),
			array( 'warning', 'google', 'unmapped_rows', $long ),
			array( 'warning', 'provider', 'rate_limited', 'The AI provider asked us to slow down; the next call waits 20 seconds.' ),
			array( 'error', 'provider', 'provider_unavailable', 'The AI provider did not answer after 4 tries (HTTP 529).' ),
			array( 'error', 'apply', 'apply_conflict', 'A suggestion could not be applied because the post changed after it was made.' ),
			array( 'critical', 'runner', 'run_failed', 'The daily run stopped and needs attention.' ),
		);
		foreach ( $list as $i => $l ) {
			$id = $repo->insert(
				array(
					'created_gmt' => Clock::now_gmt( -( count( $list ) - $i ) * 5400 ),
					'level'       => LogRepository::LEVELS[ $l[0] ],
					'channel'     => $l[1],
					'code'        => $l[2],
					'message'     => $l[3],
					'context'     => array( self::TAG => true ),
					'run_id'      => in_array( $l[0], array( 'error', 'critical' ), true ) ? (int) ( $m['keys']['run_failed'] ?? 0 ) : 0,
					'request_id'  => substr( self::TAG . sprintf( '%08d', $i ), 0, 12 ),
				)
			);
			if ( $id > 0 ) {
				$m['ids']['logs'][] = $id;
			}
		}
		return $m;
	}

	// ---- data -------------------------------------------------------------------------------

	/**
	 * First administrator.
	 *
	 * @return int
	 */
	private static function first_admin(): int {
		$u = get_users(
			array(
				'role'    => 'administrator',
				'orderby' => 'ID',
				'number'  => 1,
				'fields'  => 'ID',
			)
		);
		return (int) ( $u[0] ?? 1 );
	}

	/**
	 * Search queries of the fictional site.
	 *
	 * @return string[]
	 */
	private static function queries(): array {
		return array( 'when to prune fruit trees', 'cordless hedge trimmer review', 'pruning saw test', 'how often water new tree', 'bypass vs anvil secateurs', 'best wheelbarrow narrow gate', 'garden spray skin contact', 'compost heap guide' );
	}

	/**
	 * Twelve fictional posts: [title, heading, paragraphs].
	 *
	 * @return array[]
	 */
	private static function post_texts(): array {
		return array(
			array( 'A beginner\'s guide to pruning', 'When to prune', array( 'Pruning keeps plants healthy and shapes how they grow.', 'Most fruit trees are pruned in late winter.', 'Flowering shrubs are pruned after they bloom.' ) ),
			array( 'Six cordless hedge trimmers compared', 'How we tested', array( 'We tested six cordless hedge trimmers on a long privet hedge.', 'Each trimmer cut the same hedge on a full battery.', 'Weight mattered more than blade length.' ) ),
			array( 'Pruning saw review: the curved blade we keep using', 'First impressions', array( 'A good pruning saw cuts on the pull stroke and does not bind.', 'The curved blade bites quickly into green wood.', 'The grip stays comfortable after an hour of work.' ) ),
			array( 'Watering new trees in their first summer', 'How much water', array( 'New trees need deep, slow watering while the roots settle.', 'A slow drip for an hour beats a quick spray.', 'Check the soil a hand deep before you water again.' ) ),
			array( 'Bypass or anvil secateurs?', 'The short answer', array( 'Secateurs come in two main designs.', 'Bypass blades slide past each other like scissors.', 'Anvil blades press against a flat edge.' ) ),
			array( 'The wheelbarrow that fits through a narrow gate', 'Why size matters', array( 'Most wheelbarrows are too wide for side gates.', 'We measured twelve models at the widest point.', 'Two of them fit through a 70 cm gate.' ) ),
			array( 'Using garden sprays safely', 'Before you spray', array( 'Read the label of every spray before you use it.', 'Mix sprays outside and keep children and pets away.', 'Store sprays in the original bottle.' ) ),
			array( 'Compost heap guide for small gardens', 'What goes in the heap', array( 'A compost heap turns kitchen and garden waste into soil.', 'Mix green and brown material in equal parts.', 'Turn the heap every two weeks.' ) ),
			array( 'Lawn mower buying checklist', 'The checklist', array( 'Buying a mower is easier with a short checklist.', 'Measure your lawn before you compare deck widths.', 'Battery mowers are quieter than petrol mowers.' ) ),
			array( 'Raised bed tools you actually need', 'The short list', array( 'Raised beds need fewer tools than a full garden.', 'A hand trowel and a hand fork do most of the work.', 'A narrow hoe reaches between rows.' ) ),
			array( 'Starting seeds indoors', 'Timing', array( 'Starting seeds indoors gives plants a head start.', 'Sow six weeks before the last frost.', 'Move seedlings outside slowly over a week.' ) ),
			array( 'How to store garden tools over winter', 'Clean first', array( 'Clean, dry and oil every tool before winter.', 'Scrub soil off with a stiff brush.', 'Hang tools instead of stacking them.' ) ),
		);
	}
}
