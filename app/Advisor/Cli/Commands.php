<?php
/**
 * WP-CLI commands `wp bbai status|install`, `secrets status|rotate`, `i18n-check`, `log tail|prune` and `health` (purge lives in Uninstaller, ARC-143).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Cli;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Health\HealthCheck;
use BuddyBot\Advisor\Logging\LogPruner;
use BuddyBot\Advisor\Providers\Batch_Handle;
use BuddyBot\Advisor\Providers\Budget_Guard;
use BuddyBot\Advisor\Providers\Catalogue;
use BuddyBot\Advisor\Providers\Connection_Check;
use BuddyBot\Advisor\Providers\Connection_Tester;
use BuddyBot\Advisor\Providers\Estimator;
use BuddyBot\Advisor\Providers\Ledger_Writer;
use BuddyBot\Advisor\Providers\Provider_Ids;
use BuddyBot\Advisor\Providers\Run_Estimate;
use BuddyBot\Advisor\Providers\Run_Plan;
use BuddyBot\Advisor\Storage\Repository\LedgerRepository;
use BuddyBot\Advisor\Storage\Repository\RunRepository;
use BuddyBot\Advisor\Loader;
use BuddyBot\Advisor\Rest\AiConnectionsController;
use BuddyBot\Advisor\Rest\GoogleConnectionsController;
use BuddyBot\Advisor\Google\Csv_Importer;
use BuddyBot\Advisor\Google\Sitekit_Source;
use BuddyBot\Advisor\Google\Source_Manager;
use BuddyBot\Advisor\Google\Source_Status;
use BuddyBot\Advisor\Google\Window;
use BuddyBot\Advisor\Jobs\Step_Context;
use BuddyBot\Advisor\Logging\DebugWindow;
use BuddyBot\Advisor\Pipeline\Detectors\Detector_Context;
use BuddyBot\Advisor\Pipeline\Eligibility;
use BuddyBot\Advisor\Pipeline\Language;
use BuddyBot\Advisor\Pipeline\Stages\Voice_Stage;
use BuddyBot\Advisor\Providers\Prompt_Renderer;
use BuddyBot\Advisor\Signals\Window_Aggregator;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\LogRepository;
use BuddyBot\Advisor\Storage\Schema;
use BuddyBot\Advisor\Support\ErrorCatalogue;
use BuddyBot\Advisor\Support\I18nGuard;
use BuddyBot\Advisor\Support\Redactor;
use BuddyBot\Advisor\Support\Secret_Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Module status and install. No direct SQL here (NFR-052).
 */
final class Commands {

	/**
	 * Shows module state, schema version, tables and secret presence (never values). Creates nothing.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table or json.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	public static function status( array $args, array $assoc_args ): void {
		$data = self::status_data();
		if ( isset( $assoc_args['format'] ) && 'json' === $assoc_args['format'] ) {
			\WP_CLI::line( (string) wp_json_encode( $data ) );
			return;
		}
		$rows = array();
		foreach ( $data as $key => $value ) {
			$rows[] = array(
				'key'   => $key,
				'value' => is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value ),
			);
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'key', 'value' ) );
	}

	/**
	 * Installs or upgrades the schema (Migrator::ensure()).
	 *
	 * @return void
	 */
	public static function install(): void {
		if ( Migrator::ensure() ) {
			/* translators: %d: schema version. */
			\WP_CLI::success( sprintf( __( 'AI Content Automator schema installed (version %d).', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), Migrator::installed_version() ) );
			return;
		}
		\WP_CLI::error( __( 'AI Content Automator schema was not installed (read-only, locked or failed; see status).', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
	}

	/**
	 * Prints the newest log rows (time, level, channel, code, message); never context or secrets.
	 *
	 * ## OPTIONS
	 *
	 * [--n=<n>]
	 * : Rows (1..200).
	 * ---
	 * default: 20
	 * ---
	 *
	 * [--level=<level>]
	 * : Minimum level: debug, info, warning or error.
	 * ---
	 * default: warning
	 * ---
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	public static function log_tail( array $args, array $assoc_args ): void {
		$rows = self::log_tail_data( (int) ( $assoc_args['n'] ?? 20 ), (string) ( $assoc_args['level'] ?? 'warning' ) );
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'time', 'level', 'channel', 'code', 'message' ) );
	}

	/**
	 * Runs the log pruner once and prints the count.
	 *
	 * @return void
	 */
	public static function log_prune(): void {
		if ( ! Migrator::is_installed() ) {
			\WP_CLI::error( __( 'AI Content Automator is not installed.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
		}
		$res = ( new LogPruner( new LogRepository() ) )->prune();
		/* translators: %d: number of deleted log rows. */
		\WP_CLI::success( sprintf( __( 'Deleted %d log rows.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), (int) $res['deleted'] ) . ( $res['done'] ? '' : ' ' . __( 'More remain; run it again.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) ) );
	}

	/**
	 * Runs every health check (no cache) and prints id, status and code.
	 *
	 * @return void
	 */
	public static function health(): void {
		\WP_CLI\Utils\format_items( 'table', self::health_data(), array( 'id', 'status', 'code' ) );
	}

	/**
	 * Redacted log rows for log tail (testable without WP-CLI).
	 *
	 * @param int    $n     Rows.
	 * @param string $level Minimum level name.
	 * @return array[]
	 */
	public static function log_tail_data( int $n, string $level ): array {
		if ( ! Migrator::is_installed() || array() !== Schema::missing_tables() ) {
			return array();
		}
		$min   = LogRepository::LEVELS[ $level ] ?? LogRepository::LEVELS['warning'];
		$names = array_flip( LogRepository::LEVELS );
		$red   = new Redactor();
		$out   = array();
		foreach ( ( new LogRepository() )->query( array( 'level' => $min ), max( 1, min( 200, $n ) ), 0 ) as $r ) {
			$out[] = array(
				'time'    => (string) $r['created_gmt'],
				'level'   => $names[ (int) $r['level'] ] ?? (string) $r['level'],
				'channel' => (string) $r['channel'],
				'code'    => (string) $r['code'],
				'message' => $red->redact_string( (string) $r['message'] ),
			);
		}
		return $out;
	}

	/**
	 * Health rows (testable without WP-CLI).
	 *
	 * @return array[]
	 */
	public static function health_data(): array {
		$out = array();
		foreach ( ( new HealthCheck( HealthCheck::default_checks() ) )->run( true ) as $r ) {
			$out[] = array(
				'id'     => $r->id,
				'status' => $r->status,
				'code'   => $r->code,
			);
		}
		return $out;
	}

	/**
	 * Status values (testable without WP-CLI). Reads only; never creates tables or options.
	 *
	 * @return array
	 */
	public static function status_data(): array {
		$missing = Schema::missing_tables();
		$counts  = array();
		$c       = Bootstrap::container();
		foreach ( Schema::NAMES as $name ) {
			if ( in_array( $name, $missing, true ) || null === $c ) {
				$counts[ $name ] = null;
				continue;
			}
			$counts[ $name ] = $c->get( 'repo.' . $name )->count_rows();
		}
		$consent = get_option( Options::CONSENT, false );
		$secrets = array();
		foreach ( Options::SECRET_OPTIONS as $name ) {
			$secrets[ $name ] = false !== get_option( $name, false ) ? 'yes' : 'no';
		}
		return array(
			'module'           => Loader::state(),
			'schema_target'    => defined( 'BBAI_SCHEMA_VERSION' ) ? (int) BBAI_SCHEMA_VERSION : Schema::VERSION,
			'schema_installed' => Migrator::installed_version(),
			'installed'        => Migrator::is_installed() ? 'yes' : 'no',
			'safe_mode'        => Migrator::is_safe_mode() ? 'yes' : 'no',
			'read_only'        => Migrator::is_read_only() ? 'yes' : 'no',
			'missing_tables'   => $missing,
			'rows'             => $counts,
			'delete_data_flag' => (string) get_option( Options::DELETE_DATA, '0' ),
			'consent'          => is_array( $consent ) ? sprintf( 'yes (version %d, %s)', (int) ( $consent['version'] ?? 0 ), (string) ( $consent['granted_gmt'] ?? '' ) ) : 'no',
			'secrets'          => $secrets,
		);
	}
	/**
	 * Lists secret ids and their status (never values or masked values).
	 *
	 * @return void
	 */
	public static function secrets_status(): void {
		$rows = array();
		foreach ( self::secrets_status_data() as $id => $status ) {
			$rows[] = array(
				'id'     => $id,
				'status' => $status,
			);
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'status' ) );
	}

	/**
	 * Re-encrypts every readable stored secret with the current key and method.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Skip the confirmation.
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	public static function secrets_rotate( array $args, array $assoc_args ): void {
		\WP_CLI::confirm( __( 'Re-encrypt all stored AI Content Automator secrets with the current key?', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $assoc_args );
		$rows = array();
		foreach ( self::store()->rotate() as $id => $result ) {
			$rows[] = array(
				'id'     => $id,
				'result' => $result,
			);
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'result' ) );
	}

	/**
	 * Checks every gettext call in the module for a literal 'buddybot-ai-custom-ai-assistant-and-chat-agent' text domain.
	 *
	 * @return void
	 */
	public static function i18n_check(): void {
		$violations = I18nGuard::scan( dirname( __DIR__ ) );
		foreach ( $violations as $v ) {
			\WP_CLI::line( sprintf( '%s:%d %s %s', $v['file'], $v['line'], $v['function'], $v['problem'] ) );
		}
		/* translators: %d: number of violations. */
		$summary = sprintf( _n( '%d violation', '%d violations', count( $violations ), 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), count( $violations ) );
		if ( array() !== $violations ) {
			\WP_CLI::error( $summary );
		}
		\WP_CLI::success( $summary );
	}

	/**
	 * Secret id => status (testable without WP-CLI).
	 *
	 * @return array<string,string>
	 */
	public static function secrets_status_data(): array {
		$store = self::store();
		$out   = array();
		foreach ( Secret_Store::IDS as $id ) {
			$out[ $id ] = $store->status( $id );
		}
		return $out;
	}

	/**
	 * Secret store from the container.
	 *
	 * @return Secret_Store
	 */
	private static function store(): Secret_Store {
		$c = Bootstrap::container();
		return null !== $c && $c->has( 'secrets' ) ? $c->get( 'secrets' ) : new Secret_Store();
	}

	/**
	 * Prints caps, spent and remaining per period (dollars, 2 decimals). Reads only.
	 *
	 * @return void
	 */
	public static function budget(): void {
		\WP_CLI\Utils\format_items( 'table', self::budget_data(), array( 'period', 'cap', 'spent', 'remaining' ) );
	}

	/**
	 * Budget rows (testable without WP-CLI).
	 *
	 * @return array[]
	 */
	public static function budget_data(): array {
		$s     = Budget_Guard::settings();
		$spent = array(
			'run'   => 0,
			'day'   => 0,
			'month' => 0,
		);
		if ( Migrator::is_installed() && ! in_array( 'ledger', Schema::missing_tables(), true ) ) {
			$spent = ( new Budget_Guard( new LedgerRepository(), new Catalogue() ) )->spent( 0, 'usd_micros' );
		}
		$out = array();
		foreach ( array( 'run', 'day', 'month' ) as $cap ) {
			$limit = $s[ $cap . '_cap_micros' ];
			$out[] = array(
				'period'    => $cap,
				'cap'       => self::dollars( $limit ),
				'spent'     => self::dollars( $spent[ $cap ] ),
				'remaining' => self::dollars( max( 0, $limit - $spent[ $cap ] ) ),
			);
		}
		return $out;
	}

	/**
	 * Dry-run estimate; no AI call.
	 *
	 * ## OPTIONS
	 *
	 * [--posts=<n>]
	 * : Posts to digest.
	 * ---
	 * default: 10
	 * ---
	 *
	 * [--provider=<id>]
	 * : Provider id (default: the active provider).
	 *
	 * [--profile=<p>]
	 * : balanced, economy or premium.
	 * ---
	 * default: balanced
	 * ---
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	public static function estimate( array $args, array $assoc_args ): void {
		unset( $args );
		$e = self::estimate_data( (int) ( $assoc_args['posts'] ?? 10 ), (string) ( $assoc_args['provider'] ?? '' ), (string) ( $assoc_args['profile'] ?? 'balanced' ) );
		\WP_CLI\Utils\format_items( 'table', array( $e ), array( 'low', 'expected', 'max', 'tokens_in', 'tokens_out', 'price_known' ) );
		if ( '' !== $e['banner'] ) {
			\WP_CLI::warning( $e['banner'] );
		}
	}

	/**
	 * Estimate row for a simple plan (testable without WP-CLI): digest every post, plan 10 % as candidates.
	 *
	 * @param int    $posts    Posts.
	 * @param string $provider Provider id.
	 * @param string $profile  Profile.
	 * @return array
	 */
	public static function estimate_data( int $posts, string $provider, string $profile ): array {
		$e = self::estimate_run( $posts, $provider, $profile );
		return array(
			'low'         => self::dollars( $e->low_micros ),
			'expected'    => self::dollars( $e->expected_micros ),
			'max'         => self::dollars( $e->max_micros ),
			'tokens_in'   => $e->tokens_in,
			'tokens_out'  => $e->tokens_out,
			'price_known' => $e->price_known ? 'yes' : 'no',
			'banner'      => $e->banner,
		);
	}

	/**
	 * Estimate for the simple plan of `wp bbai estimate` (shared with REST /estimate and dry runs, WP-17b):
	 * digest every post, plan 10 % as candidates, half of them edits. PHP only, no AI call.
	 *
	 * @param int    $posts    Posts.
	 * @param string $provider Provider id ('' = active).
	 * @param string $profile  Profile.
	 * @return Run_Estimate
	 */
	public static function estimate_run( int $posts, string $provider, string $profile ): Run_Estimate {
		$plan             = new Run_Plan();
		$plan->provider   = $provider;
		$plan->profile    = $profile;
		$plan->n_digest   = max( 0, $posts );
		$plan->candidates = (int) ceil( max( 0, $posts ) / 10 );
		$plan->edits      = (int) ceil( $plan->candidates / 2 );
		$cat              = new Catalogue();
		$runs             = Migrator::is_installed() && array() === Schema::missing_tables() ? new RunRepository() : null;
		return ( new Estimator( $cat, new Budget_Guard( new LedgerRepository(), $cat ), $runs ) )->run( $plan );
	}

	/**
	 * Voids stale reservations (Ledger_Writer::void_stale) and prints the count.
	 *
	 * @return void
	 */
	public static function ledger_void_stale(): void {
		self::require_ledger();
		/* translators: %d: number of ledger rows changed. */
		\WP_CLI::success( sprintf( __( 'Changed %d ledger rows.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), self::writer()->void_stale() ) );
	}

	/**
	 * Rolls up ledger rows older than 90 days and prints the count.
	 *
	 * @return void
	 */
	public static function ledger_rollup(): void {
		self::require_ledger();
		/* translators: %d: number of ledger rows rolled up. */
		\WP_CLI::success( sprintf( __( 'Rolled up %d ledger rows.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), self::writer()->rollup() ) );
	}

	/**
	 * Stops with an error when the ledger table is missing.
	 *
	 * @return void
	 */
	private static function require_ledger(): void {
		if ( ! Migrator::is_installed() || in_array( 'ledger', Schema::missing_tables(), true ) ) {
			\WP_CLI::error( __( 'The usage ledger table is not installed.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
		}
	}

	/**
	 * Ledger writer.
	 *
	 * @return Ledger_Writer
	 */
	private static function writer(): Ledger_Writer {
		return new Ledger_Writer( new LedgerRepository(), new Catalogue() );
	}

	/**
	 * Per provider: configured, source, last4, active, cached test result. No secret is printed.
	 *
	 * @return void
	 */
	public static function provider_status(): void {
		\WP_CLI\Utils\format_items( 'table', self::provider_status_data(), array( 'provider', 'configured', 'source', 'last4', 'active', 'last_test' ) );
	}

	/**
	 * Provider status rows (testable without WP-CLI).
	 *
	 * @return array[]
	 */
	public static function provider_status_data(): array {
		$c        = Bootstrap::container();
		$registry = $c->get( 'providers' );
		$tester   = $c->get( 'conn.tester' );
		$out      = array();
		foreach ( $registry->ids() as $id ) {
			if ( ! in_array( $id, AiConnectionsController::PROVIDERS, true ) ) {
				continue;
			}
			$conn   = AiConnectionsController::connection( $id );
			$cached = $tester->cached( $id );
			$last   = '-';
			if ( null !== $cached ) {
				$checks = array();
				foreach ( $cached['checks'] as $chk ) {
					$checks[] = Connection_Check::from_array( $chk );
				}
				$sum  = Connection_Tester::summary( $checks );
				$last = ( $sum['ok'] ? 'ok' : 'fail ' . $sum['code'] ) . ' @ ' . $cached['checked_gmt'];
			}
			$out[] = array(
				'provider'   => $id,
				'configured' => $conn['configured'] ? 'yes' : 'no',
				'source'     => $conn['source'],
				'last4'      => '' === ( $conn['last4'] ?? '' ) ? '-' : $conn['last4'],
				'active'     => $conn['active'] ? 'yes' : 'no',
				'last_test'  => $last,
			);
		}
		return $out;
	}

	/**
	 * Runs the connection test (real calls on a real site; owner-run only).
	 *
	 * ## OPTIONS
	 *
	 * <provider>
	 * : anthropic, openai, gemini, compat or wp_client.
	 *
	 * [--generate]
	 * : Also run the tiny paid generation check (ledgered as `test`).
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	public static function provider_test( array $args, array $assoc_args ): void {
		$rows = self::provider_test_data( (string) ( $args[0] ?? '' ), ! empty( $assoc_args['generate'] ) );
		if ( null === $rows ) {
			\WP_CLI::error( __( 'Unknown AI provider.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
			return;
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'check', 'status', 'code' ) );
	}

	/**
	 * Check rows (ids, statuses, codes only) or null for an unknown provider.
	 *
	 * @param string $provider Provider id.
	 * @param bool   $generate Generate check.
	 * @return array[]|null
	 */
	public static function provider_test_data( string $provider, bool $generate ): ?array {
		$c = Bootstrap::container();
		if ( null === $c->get( 'providers' )->get( $provider ) ) {
			return null;
		}
		$out = array();
		foreach ( $c->get( 'conn.tester' )->run( $provider, $generate ) as $chk ) {
			$out[] = array(
				'check'  => $chk->id,
				'status' => $chk->status,
				'code'   => '' === $chk->code ? '-' : $chk->code,
			);
		}
		return $out;
	}

	/**
	 * One status poll of an Anthropic message batch (real call; owner-run only on a real site).
	 *
	 * ## OPTIONS
	 *
	 * <batch_id>
	 * : Provider batch id.
	 *
	 * @param array $args Positional args.
	 * @return void
	 */
	public static function provider_batch_status( array $args ): void {
		$row = self::provider_batch_status_data( (string) ( $args[0] ?? '' ) );
		if ( isset( $row['error'] ) ) {
			\WP_CLI::error( (string) $row['error'] );
			return;
		}
		\WP_CLI\Utils\format_items( 'table', array( $row ), array( 'batch', 'state', 'counts' ) );
	}

	/**
	 * Batch status row (testable without WP-CLI): batch, state, counts; or error (catalogue code).
	 *
	 * @param string $batch_id Batch id.
	 * @return array
	 */
	public static function provider_batch_status_data( string $batch_id ): array {
		$p = Bootstrap::container()->get( 'providers' )->get( Provider_Ids::ANTHROPIC );
		if ( null === $p ) {
			return array( 'error' => ErrorCatalogue::for_code( 'not_configured' ) );
		}
		$h           = new Batch_Handle();
		$h->provider = Provider_Ids::ANTHROPIC;
		$h->id       = $batch_id;
		// Unknown submit time: the 48 h rule is the runner's job (WP-12); poll only.
		$h->submitted_gmt = gmdate( 'Y-m-d H:i:s' );
		$st               = $p->poll_batch( $h );
		if ( $st instanceof \WP_Error ) {
			return array( 'error' => ErrorCatalogue::for_code( (string) $st->get_error_code() ) );
		}
		$counts = array();
		foreach ( $st->counts as $k => $v ) {
			$counts[] = $k . '=' . (int) $v;
		}
		return array(
			'batch'  => substr( (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $batch_id ), 0, 128 ),
			'state'  => $st->state,
			'counts' => implode( ' ', $counts ),
		);
	}

	/**
	 * Integer micros as dollars with 2 decimals (display only).
	 *
	 * @param int $micros Micros.
	 * @return string
	 */
	private static function dollars( int $micros ): string {
		$cents = intdiv( $micros + 5000, 10000 );
		return sprintf( '$%d.%02d', intdiv( $cents, 100 ), $cents % 100 );
	}

	/**
	 * Google sources, active source per family and statuses (no secrets).
	 *
	 * @return void
	 */
	public static function google_status(): void {
		\WP_CLI\Utils\format_items( 'table', self::google_status_data(), array( 'source', 'state', 'active_for', 'code' ) );
	}

	/**
	 * Status rows (testable without WP-CLI). No network: sources report cached state only.
	 *
	 * @return array[]
	 */
	public static function google_status_data(): array {
		$m   = Bootstrap::container()->get( 'google.sources' );
		$map = Source_Manager::active_map();
		$out = array();
		foreach ( $m->ids() as $id ) {
			$src = $m->get( $id );
			if ( null === $src ) {
				continue;
			}
			$st    = 'sitekit' === $id && ! Sitekit_Source::installed() ? new Source_Status( 'sitekit', 'not_installed' ) : $src->status();
			$out[] = array(
				'source'     => $id,
				'state'      => $st->state,
				'active_for' => implode( ',', array_keys( $map, $id, true ) ),
				'code'       => '' === $st->message_code ? '-' : $st->message_code,
			);
		}
		return $out;
	}

	/**
	 * Runs a Google connection test (calls Google; owner-run only on a real site).
	 *
	 * ## OPTIONS
	 *
	 * <method>
	 * : sitekit or service_account.
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	public static function google_test( array $args, array $assoc_args ): void {
		unset( $assoc_args );
		$method = (string) ( $args[0] ?? '' );
		if ( ! in_array( $method, array( 'sitekit', 'service_account' ), true ) ) {
			\WP_CLI::error( __( 'Unknown Google connection method.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
			return;
		}
		$res  = GoogleConnectionsController::run_test( $method, get_current_user_id() );
		$rows = array();
		foreach ( $res['checks'] as $c ) {
			$rows[] = array(
				'check'  => $c['id'],
				'status' => $c['status'],
				'code'   => '' === $c['code'] ? '-' : $c['code'],
			);
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'check', 'status', 'code' ) );
	}

	/**
	 * Parses a Search Console export (preview), or writes it with --commit.
	 *
	 * ## OPTIONS
	 *
	 * <path>
	 * : ZIP or CSV file.
	 *
	 * [--start=<date>]
	 * : Range start (Y-m-d) when the export has no Filters.csv.
	 *
	 * [--end=<date>]
	 * : Range end (Y-m-d).
	 *
	 * [--commit]
	 * : Write snapshots.
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	public static function google_import_csv( array $args, array $assoc_args ): void {
		$res = self::google_import_csv_data( (string) ( $args[0] ?? '' ), (string) ( $assoc_args['start'] ?? '' ), (string) ( $assoc_args['end'] ?? '' ), ! empty( $assoc_args['commit'] ) );
		if ( $res instanceof \WP_Error ) {
			\WP_CLI::error( $res->get_error_code() . ' ' . (string) ( $res->get_error_data()['raw_code'] ?? '' ) );
			return;
		}
		\WP_CLI::log( (string) wp_json_encode( $res ) );
	}

	/**
	 * Import body (testable). Never prints file content beyond the 10-row preview.
	 *
	 * @param string $path   Path.
	 * @param string $start  Start.
	 * @param string $end    End.
	 * @param bool   $commit Commit.
	 * @return array|\WP_Error
	 */
	public static function google_import_csv_data( string $path, string $start, string $end, bool $commit ) {
		$range = '' === $start && '' === $end ? null : Window::try_make( $start, $end );
		if ( ( '' !== $start || '' !== $end ) && null === $range ) {
			return new \WP_Error( 'bbai_invalid_param', __( 'Invalid date range.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), array( 'raw_code' => 'range' ) );
		}
		$imp = new Csv_Importer( 'is_readable' );
		$res = $imp->parse_upload(
			array(
				'name'     => basename( $path ),
				'tmp_name' => $path,
				'size'     => is_readable( $path ) ? (int) filesize( $path ) : 0,
				'error'    => 0,
			),
			$range
		);
		if ( $res instanceof \WP_Error ) {
			return $res;
		}
		$out = array(
			'rows'     => count( $res['rows'] ),
			'period'   => $res['period'],
			'counts'   => $res['counts'],
			'mapped'   => $res['mapped'],
			'unmapped' => $res['unmapped'],
		);
		if ( $commit ) {
			$out['written'] = Csv_Importer::commit( $res['rows'], $res['period'] );
		} else {
			$out['preview'] = $res['preview'];
		}
		return $out;
	}

	/**
	 * Lists the fetch units still needed (WP-10; no network).
	 *
	 * @return void
	 */
	public static function fetch_plan(): void {
		\WP_CLI\Utils\format_items( 'table', self::fetch_plan_data(), array( 'key', 'source_family', 'shape', 'week_start', 'week_end' ) );
	}

	/**
	 * Plan rows (testable).
	 *
	 * @return array[]
	 */
	public static function fetch_plan_data(): array {
		$out = array();
		foreach ( Bootstrap::container()->get( 'fetch_job' )->plan() as $u ) {
			$out[] = array_intersect_key( $u, array_flip( array( 'key', 'source_family', 'shape', 'week_start', 'week_end' ) ) );
		}
		return $out;
	}

	/**
	 * Runs one fetch step (calls Google when a real source is configured; owner-run only).
	 *
	 * ## OPTIONS
	 *
	 * [--budget=<seconds>]
	 * : Step budget in seconds (default 20).
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	public static function fetch_step( array $args, array $assoc_args ): void {
		unset( $args );
		$res = self::fetch_step_data( (float) ( $assoc_args['budget'] ?? 20 ) );
		if ( $res instanceof \WP_Error ) {
			\WP_CLI::error( $res->get_error_code() );
			return;
		}
		\WP_CLI::log( (string) wp_json_encode( $res ) );
	}

	/**
	 * Step body (testable): status and counts only.
	 *
	 * @param float $budget Seconds.
	 * @return array|\WP_Error
	 */
	public static function fetch_step_data( float $budget ) {
		return Bootstrap::container()->get( 'fetch_job' )->step( max( 1.0, min( 120.0, $budget ) ) );
	}

	/**
	 * Clears the fetch state (weeks are re-planned; snapshots stay).
	 *
	 * @return void
	 */
	public static function fetch_reset(): void {
		Bootstrap::container()->get( 'fetch_job' )->reset();
		\WP_CLI::success( __( 'Fetch state cleared.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) );
	}

	/**
	 * Resolves one URL to a post, or re-resolves due rows with `recheck`.
	 *
	 * ## OPTIONS
	 *
	 * <url>
	 * : A URL of this site, or `recheck`.
	 *
	 * [--limit=<n>]
	 * : Rows for recheck (default 200).
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	public static function map( array $args, array $assoc_args ): void {
		$what = (string) ( $args[0] ?? '' );
		if ( 'recheck' === $what ) {
			/* translators: %d: number of URLs. */
			\WP_CLI::success( sprintf( __( '%d URLs re-resolved.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), self::map_recheck_data( (int) ( $assoc_args['limit'] ?? 200 ) ) ) );
			return;
		}
		\WP_CLI\Utils\format_items( 'table', array( self::map_data( $what ) ), array( 'status', 'resolver', 'post_id' ) );
	}

	/**
	 * One mapping (testable).
	 *
	 * @param string $url URL.
	 * @return array{status:string,resolver:string,post_id:int}
	 */
	public static function map_data( string $url ): array {
		$row = Bootstrap::container()->get( 'page_mapper' )->resolve( $url );
		return array(
			'status'   => (string) ( $row['status'] ?? '' ),
			'resolver' => (string) ( $row['resolver'] ?? '' ),
			'post_id'  => (int) ( $row['post_id'] ?? 0 ),
		);
	}

	/**
	 * Recheck body (testable).
	 *
	 * @param int $limit Rows.
	 * @return int
	 */
	public static function map_recheck_data( int $limit ): int {
		return Bootstrap::container()->get( 'page_mapper' )->recheck( max( 1, min( 1000, $limit ) ) );
	}

	/**
	 * Runs the snapshot and page-map pruner within a budget.
	 *
	 * ## OPTIONS
	 *
	 * [--budget=<seconds>]
	 * : Budget in seconds (default 20).
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	public static function prune( array $args, array $assoc_args ): void {
		unset( $args );
		\WP_CLI::log( (string) wp_json_encode( self::prune_data( (float) ( $assoc_args['budget'] ?? 20 ) ) ) );
	}

	/**
	 * Prune body (testable).
	 *
	 * @param float $budget Seconds.
	 * @return array
	 */
	public static function prune_data( float $budget ): array {
		return Bootstrap::container()->get( 'pruner' )->prune( max( 1.0, min( 120.0, $budget ) ) );
	}

	/**
	 * Computes signals and prints ids and counts only (no query text). Always a dry run in WP-10.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Compute only (the default; nothing is stored).
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	public static function signals_run( array $args, array $assoc_args ): void {
		unset( $args, $assoc_args );
		\WP_CLI::log( (string) wp_json_encode( self::signals_run_data() ) );
	}

	/**
	 * Signals body (testable): counts per id and skipped reasons.
	 *
	 * @return array{counts:array,skipped:array,signals:int}
	 */
	public static function signals_run_data(): array {
		$c   = Bootstrap::container();
		$ctx = new Detector_Context( new Window_Aggregator( $c->get( 'repo.snapshots' ), $c->get( 'repo.page_map' ) ), null, $c->get( 'page_mapper' ) );
		$res = $c->get( 'signals' )->run( $ctx );
		return array(
			'counts'  => $res['stats']['counts'],
			'skipped' => $res['skipped'],
			'signals' => $res['stats']['signals'],
		);
	}

	/**
	 * `wp bbai plan status`: effective plan (no licence id, key or hash).
	 *
	 * @return void
	 */
	public static function plan(): void {
		\WP_CLI::log( (string) wp_json_encode( self::plan_data() ) );
	}

	/**
	 * Plan body (testable).
	 *
	 * @return array
	 */
	public static function plan_data(): array {
		$s = Bootstrap::container()->get( 'entitlements' )->snapshot();
		return array(
			'plan'           => $s['plan'],
			'label'          => $s['label'],
			'source'         => $s['source'],
			'is_trial'       => $s['is_trial'],
			'trial_ends_gmt' => $s['trial_ends_gmt'],
			'refresh_due'    => $s['refresh_due'],
			'in_grace'       => $s['in_grace'],
		);
	}

	/**
	 * `wp bbai plan limits [--plan=<key>]`.
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Named.
	 * @return void
	 */
	public static function plan_limits( array $args, array $assoc_args ): void {
		unset( $args );
		$data = self::plan_limits_data( isset( $assoc_args['plan'] ) ? (string) $assoc_args['plan'] : '' );
		if ( null === $data ) {
			\WP_CLI::error( 'Unknown plan.' );
		}
		\WP_CLI::log( (string) wp_json_encode( $data ) );
	}

	/**
	 * Limits body: the given plan, or the effective one.
	 *
	 * @param string $plan Plan key or ''.
	 * @return array|null
	 */
	public static function plan_limits_data( string $plan ): ?array {
		$c    = Bootstrap::container();
		$plan = '' === $plan ? $c->get( 'entitlements' )->plan_key() : $plan;
		$p    = $c->get( 'plans' )->plan( $plan );
		return null === $p ? null : array(
			'plan'     => $plan,
			'limits'   => $p['limits'],
			'features' => $p['features'],
		);
	}

	/**
	 * `wp bbai plan usage`.
	 *
	 * @return void
	 */
	public static function plan_usage(): void {
		\WP_CLI::log( (string) wp_json_encode( self::plan_usage_data() ) );
	}

	/**
	 * Usage body.
	 *
	 * @return array
	 */
	public static function plan_usage_data(): array {
		return Bootstrap::container()->get( 'entitlements' )->snapshot()['usage'];
	}

	/**
	 * `wp bbai plan reserve --meter=suggestions --requested=<n> [--new-posts=<n>] --dry-run`: prints
	 * the decision; stores nothing (reservations live in memory only).
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Named.
	 * @return void
	 */
	public static function plan_reserve( array $args, array $assoc_args ): void {
		unset( $args );
		if ( empty( $assoc_args['dry-run'] ) ) {
			\WP_CLI::error( 'Only --dry-run is supported.' );
		}
		\WP_CLI::log( (string) wp_json_encode( self::plan_reserve_data( (string) ( $assoc_args['meter'] ?? 'suggestions' ), (int) ( $assoc_args['requested'] ?? 0 ), (int) ( $assoc_args['new-posts'] ?? 0 ) ) ) );
	}

	/**
	 * Reserve body (dry run).
	 *
	 * @param string $meter     Meter.
	 * @param int    $requested Units.
	 * @param int    $new_posts New posts among them.
	 * @return array
	 */
	public static function plan_reserve_data( string $meter, int $requested, int $new_posts ): array {
		$e = Bootstrap::container()->get( 'entitlements' );
		$d = $e->reserve( $meter, $requested, array( 'new_posts' => $new_posts ) );
		$e->release( $d );
		return $d->to_array();
	}

	/**
	 * `wp bbai plan refresh`.
	 *
	 * @return void
	 */
	public static function plan_refresh(): void {
		\WP_CLI::log( self::plan_refresh_data() );
	}

	/**
	 * Refresh body.
	 *
	 * @return string
	 */
	public static function plan_refresh_data(): string {
		$c = Bootstrap::container();
		if ( null === $c->get( 'license.client' ) ) {
			return 'license client unavailable';
		}
		$c->get( 'entitlements' )->refresh();
		return 'plan: ' . $c->get( 'entitlements' )->plan_key();
	}

	/**
	 * `wp bbai pipeline digest <post_id> [--dry-run]`: queues a post-mode run, or with --dry-run
	 * renders the digest request without a provider call.
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Named.
	 * @return void
	 */
	public static function pipeline_digest( array $args, array $assoc_args ): void {
		$out = self::pipeline_digest_data( (int) ( $args[0] ?? 0 ), isset( $assoc_args['dry-run'] ) );
		\WP_CLI::log( (string) wp_json_encode( $out ) );
	}

	/**
	 * Pipeline digest body (testable). Prompt text only while the debug window allows it.
	 *
	 * @param int  $post_id Post id.
	 * @param bool $dry_run Render only.
	 * @return array
	 */
	public static function pipeline_digest_data( int $post_id, bool $dry_run ): array {
		$c = Bootstrap::container();
		if ( ! Eligibility::allowed( $post_id ) ) {
			return array(
				'post_id' => $post_id,
				'error'   => 'not_eligible',
				'reason'  => Eligibility::reason( $post_id ),
			);
		}
		if ( ! $dry_run ) {
			$run = $c->get( 'runs.factory' )->create( 'manual', 'post', array( 'post_id' => $post_id ) );
			return is_array( $run ) ? array(
				'post_id' => $post_id,
				'run_id'  => (int) $run['id'],
			) : array(
				'post_id' => $post_id,
				'error'   => $run instanceof \WP_Error ? $run->get_error_code() : 'run_failed',
			);
		}
		$stage = $c->get( 'pipeline.digest' );
		$in    = $stage->input( get_post( $post_id ) );
		$ctx   = new Step_Context(
			array(
				'id'           => 0,
				'trigger_type' => 'manual',
			),
			'cli',
			microtime( true ) + 60,
			30,
			$c->get( 'logger' )
		);
		$req   = $stage->request(
			array(
				'id'       => 0,
				'attempts' => 1,
			),
			$ctx,
			$in,
			array(
				'next'   => '',
				'errors' => array(),
				'used'   => array(),
			)
		);
		$text  = ( new Prompt_Renderer() )->render( $req );
		if ( $text instanceof \WP_Error ) {
			return array(
				'post_id' => $post_id,
				'error'   => $text->get_error_code(),
			);
		}
		$out = array(
			'post_id'           => $post_id,
			'input_hash'        => $in['input_hash'],
			'partial_text'      => (bool) $in['inputs']['partial_text'],
			'labels'            => array_column( $req->user_blocks, 'label' ),
			'system_chars'      => mb_strlen( $text['system'] ),
			'user_chars'        => mb_strlen( $text['user'] ),
			'max_output_tokens' => $req->max_output_tokens,
		);
		if ( DebugWindow::prompt_text_allowed() ) {
			$out['system'] = $text['system'];
			$out['user']   = $text['user'];
		}
		return $out;
	}

	/**
	 * `wp bbai voice show [<lang>]`.
	 *
	 * @param array $args Positional.
	 * @return void
	 */
	public static function voice_show( array $args ): void {
		\WP_CLI::log( (string) wp_json_encode( self::voice_show_data( (string) ( $args[0] ?? 'default' ) ) ) );
	}

	/**
	 * Voice profile body (testable).
	 *
	 * @param string $lang Language key.
	 * @return array
	 */
	public static function voice_show_data( string $lang ): array {
		$v   = Bootstrap::container()->get( 'pipeline.voice' );
		$rec = $v->get( $lang );
		if ( null === $rec ) {
			return array(
				'language' => Language::key( $lang ),
				'profile'  => null,
			);
		}
		return array(
			'language'      => Language::key( $lang ),
			'version'       => (int) ( $rec['version'] ?? 0 ),
			'source'        => (string) ( $rec['source'] ?? '' ),
			'detected_gmt'  => (string) ( $rec['detected_gmt'] ?? '' ),
			'locked_fields' => (array) ( $rec['locked_fields'] ?? array() ),
			'needs_refresh' => $v->needs_refresh( $lang ),
			'render'        => $v->render( $lang ),
		);
	}

	/**
	 * `wp bbai voice sample [<lang>]`: sample post ids and stats; no provider call.
	 *
	 * @param array $args Positional.
	 * @return void
	 */
	public static function voice_sample( array $args ): void {
		\WP_CLI::log( (string) wp_json_encode( self::voice_sample_data( (string) ( $args[0] ?? 'default' ) ) ) );
	}

	/**
	 * Voice sample body (testable).
	 *
	 * @param string $lang Language key.
	 * @return array
	 */
	public static function voice_sample_data( string $lang ): array {
		$s = Bootstrap::container()->get( 'pipeline.sampler' )->pick( $lang );
		if ( count( $s['post_ids'] ) < Voice_Stage::MIN_POSTS ) {
			return array(
				'language' => Language::key( $lang ),
				'message'  => 'not enough posts',
				'post_ids' => $s['post_ids'],
			);
		}
		return array(
			'language' => Language::key( $lang ),
			'post_ids' => $s['post_ids'],
			'stats'    => $s['stats'],
			'medians'  => $s['medians'],
		);
	}
}
