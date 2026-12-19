<?php
/**
 * BuddyBot module bootstrap (PHP 7.4+, loaded only after the gate passes).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Defines module constants, builds the container and wires the request context.
 */
final class Bootstrap {

	public const VERSION = '2.0.0';

	public const REPOSITORIES = array(
		'page_map'    => Storage\Repository\PageMapRepository::class,
		'snapshots'   => Storage\Repository\SnapshotRepository::class,
		'digests'     => Storage\Repository\DigestRepository::class,
		'suggestions' => Storage\Repository\SuggestionRepository::class,
		'discards'    => Storage\Repository\DiscardRepository::class,
		'runs'        => Storage\Repository\RunRepository::class,
		'jobs'        => Storage\Repository\JobRepository::class,
		'ledger'      => Storage\Repository\LedgerRepository::class,
		'notices'     => Storage\Repository\NoticeRepository::class,
		'log'         => Storage\Repository\LogRepository::class,
	);

	/**
	 * Service container.
	 *
	 * @var Container|null
	 */
	private static ?Container $container = null;

	/**
	 * Request context given by the Loader.
	 *
	 * @var string
	 */
	private static string $context = '';

	/**
	 * Boots the module once per request.
	 *
	 * @param string $context One of admin, ajax, rest, cron, cli, front.
	 * @return void
	 */
	public static function run( string $context ): void {
		if ( null !== self::$container ) {
			return;
		}

		defined( 'BBAI_LOADED' ) || define( 'BBAI_LOADED', true );
		defined( 'BBAI_VERSION' ) || define( 'BBAI_VERSION', self::VERSION );
		defined( 'BBAI_DIR' ) || define( 'BBAI_DIR', __DIR__ );

		defined( 'BBAI_SCHEMA_VERSION' ) || define( 'BBAI_SCHEMA_VERSION', Storage\Schema::VERSION );

		self::$context   = $context;
		self::$container = new Container();
		self::$container->set( 'clock', fn() => Support\Clock::class );
		self::$container->set( 'cache', fn() => Support\Cache::class );
		self::$container->set( 'migrator', fn() => Storage\Migrator::class );
		foreach ( self::REPOSITORIES as $name => $class ) {
			self::$container->set( 'repo.' . $name, fn() => new $class() );
		}
		self::$container->set( 'encryption', fn() => Support\Encryption::class );
		self::$container->set( 'redactor', fn() => new Support\Redactor() );
		self::$container->set( 'secrets', fn( $c ) => new Support\Secret_Store( $c->get( 'redactor' ) ) );
		self::$container->set( 'consent', fn() => Http\ConsentGate::class );
		self::$container->set( 'http', fn( $c ) => new Http\Client( $c->get( 'redactor' ) ) );
		self::$container->set( 'pii', fn() => Support\PiiFilter::class );
		self::$container->set( 'logger', fn( $c ) => new Logging\Logger( $c->get( 'redactor' ), array( new Logging\DbSink( $c->get( 'repo.log' ) ), new Logging\FileSink() ), new Logging\DebugWindow() ) );
		self::$container->set( 'catalogue', fn() => Support\ErrorCatalogue::class );
		self::$container->set( 'health', fn() => new Health\HealthCheck( Health\HealthCheck::default_checks() ) );
		self::$container->set( 'bundle', fn( $c ) => new Diagnostics\BundleBuilder( $c->get( 'redactor' ), $c->get( 'health' ), $c->get( 'repo.log' ), self::repositories( $c ) ) );
		// Providers and budget (WP-06): lazy; a front-end request constructs none of these.
		self::$container->set( 'catalogue.models', fn() => new Providers\Catalogue() );
		self::$container->set( 'cost', fn() => Providers\Cost_Calculator::class );
		self::$container->set( 'budget', fn( $c ) => new Providers\Budget_Guard( $c->get( 'repo.ledger' ), $c->get( 'catalogue.models' ) ) );
		self::$container->set( 'ledger.writer', fn( $c ) => new Providers\Ledger_Writer( $c->get( 'repo.ledger' ), $c->get( 'catalogue.models' ) ) );
		self::$container->set( 'circuit', fn() => new Providers\Circuit_Breaker() );
		self::$container->set( 'transport', fn( $c ) => new Providers\Transport( $c->get( 'http' ) ) );
		// Adapters (WP-07) take the optional lock, secret store and renderer after the six base arguments (A-07-1).
		self::$container->set( 'renderer', fn() => new Providers\Prompt_Renderer() );
		self::$container->set( 'providers', fn( $c ) => new Providers\Provider_Registry( $c->get( 'catalogue.models' ), fn( $class_name ) => new $class_name( $c->get( 'catalogue.models' ), $c->get( 'transport' ), $c->get( 'budget' ), $c->get( 'ledger.writer' ), $c->get( 'logger' ), $c->get( 'circuit' ), null, $c->get( 'secrets' ), $c->get( 'renderer' ) ) ) );
		self::$container->set( 'conn.tester', fn( $c ) => new Providers\Connection_Tester( $c->get( 'providers' ), $c->get( 'secrets' ), $c->get( 'transport' ), $c->get( 'catalogue.models' ) ) );
		self::$container->set( 'router', fn( $c ) => Providers\Single_Provider_Router::resolve( $c->get( 'providers' ) ) );
		// Google sources (WP-09): lazy; only the manager constructs sources.
		self::$container->set( 'google.transport', fn( $c ) => new Google\Google_Transport( $c->get( 'http' ), $c->get( 'logger' ) ) );
		self::$container->set( 'google.csv', fn() => new Google\Csv_Importer() );
		self::$container->set(
			'google.sources',
			fn( $c ) => new Google\Source_Manager(
				function ( $class_name, $id ) use ( $c ) {
					if ( 'service_account' === $id ) {
						return new Google\Service_Account_Source( $c->get( 'google.transport' ), $c->get( 'secrets' ) );
					}
					if ( 'csv' === $id ) {
						return new Google\Csv_Source( $c->get( 'repo.snapshots' ) );
					}
					return new $class_name();
				}
			)
		);
		// Fetch, mapping, pruning and signals (WP-10): lazy; a front-end request constructs none of these.
		self::$container->set( 'query_filter', fn() => new Google\Query_Filter() );
		self::$container->set( 'page_resolver', fn( $c ) => new Analytics\PageResolver( null, $c->get( 'logger' ) ) );
		self::$container->set( 'page_mapper', fn( $c ) => new Google\Page_Mapper( $c->get( 'repo.page_map' ), $c->get( 'page_resolver' ) ) );
		self::$container->set( 'snapshot_writer', fn( $c ) => new Analytics\SnapshotWriter( $c->get( 'repo.snapshots' ), $c->get( 'query_filter' ) ) );
		self::$container->set( 'fetch_job', fn( $c ) => new Google\Fetch_Job( $c->get( 'google.sources' ), $c->get( 'snapshot_writer' ), $c->get( 'page_mapper' ), $c->get( 'logger' ) ) );
		self::$container->set( 'pruner', fn( $c ) => new Storage\Pruner( $c->get( 'repo.snapshots' ), $c->get( 'repo.page_map' ), $c->get( 'logger' ) ) );
		self::$container->set( 'detectors', fn( $c ) => Pipeline\Detectors\Registry::defaults( $c->get( 'logger' ) ) );
		self::$container->set( 'signals', fn( $c ) => new Signals\Engine( $c->get( 'detectors' ), null, $c->get( 'logger' ) ) );
		self::$container->set( 'estimator', fn( $c ) => new Providers\Estimator( $c->get( 'catalogue.models' ), $c->get( 'budget' ), $c->get( 'repo.runs' ) ) );
		// Plans and entitlements (WP-11): lazy; no remote call; the licence client arrives with the SDK (WP-20).
		self::$container->set( 'plans', fn( $c ) => new Licensing\LimitConfig( null, $c->get( 'logger' ) ) );
		self::$container->set( 'plan.snapshot', fn() => new Licensing\SnapshotStore() );
		self::$container->set( 'usage', fn( $c ) => new Licensing\UsageRepository( $c->get( 'repo.suggestions' ), $c->get( 'repo.runs' ) ) );
		self::$container->set( 'capabilities.registry', fn() => new Licensing\Capability_Registry() );
		// WP-20a: the Freemius client only when the SDK loaded (Licensing\FreemiusSdk::init() below), else null (free path).
		self::$container->set( 'license.client', fn( $c ) => Licensing\FreemiusSdk::loaded() ? new Licensing\FreemiusClient( $c->get( 'logger' ) ) : null );
		self::$container->set( 'entitlements', fn( $c ) => new Licensing\Entitlements( $c->get( 'plan.snapshot' ), $c->get( 'plans' ), $c->get( 'usage' ), $c->get( 'capabilities.registry' ), array( new Licensing\FreemiusSource( $c->get( 'plan.snapshot' ), $c->get( 'license.client' ), $c->get( 'plans' ), $c->get( 'logger' ) ) ), $c->get( 'logger' ) ) );

		// Runner, cron and triggers (WP-12): lazy; a front-end request constructs none of these.
		self::$container->set( 'lock', fn() => new Jobs\Lock( new Storage\Repository\LockRepository() ) );
		self::$container->set( 'jobs.handlers', fn( $c ) => Jobs\Handler_Registry::defaults( new Jobs\Handlers\Collect_Handler( fn() => $c->get( 'fetch_job' ) ) ) );
		self::$container->set( 'jobs.queue', fn() => new Jobs\CronQueue() );
		self::$container->set( 'jobs.backoff', fn() => new Jobs\Backoff() );
		self::$container->set( 'jobs.host', fn( $c ) => new Jobs\HostProfile( $c->get( 'repo.jobs' ) ) );
		self::$container->set( 'jobs.exec', fn( $c ) => new Jobs\Exec_Mode( $c->get( 'jobs.host' ), $c->get( 'repo.jobs' ) ) );
		self::$container->set( 'jobs.batch', fn( $c ) => new Jobs\Batch_Driver( $c->get( 'repo.jobs' ), $c->get( 'repo.runs' ), $c->get( 'jobs.handlers' ), fn( $id ) => $c->get( 'providers' )->get( (string) $id ), $c->get( 'logger' ) ) );
		self::$container->set( 'jobs.throttle', fn( $c ) => new Jobs\Throttle_Gate( $c->get( 'entitlements' ), $c->get( 'repo.runs' ), $c->get( 'logger' ) ) );
		self::$container->set( 'jobs.advancer', fn( $c ) => new Jobs\StageAdvancer( $c->get( 'repo.runs' ), $c->get( 'repo.jobs' ), $c->get( 'jobs.handlers' ), $c->get( 'jobs.backoff' ) ) );
		self::$container->set( 'runner', array( self::class, 'make_runner' ) );
		self::$container->set( 'runs.factory', fn( $c ) => new Jobs\Run_Factory( $c->get( 'repo.runs' ), $c->get( 'jobs.throttle' ), $c->get( 'jobs.queue' ), $c->get( 'logger' ) ) );
		self::$container->set( 'cron', fn() => Jobs\Cron::class );
		self::$container->set(
			'runs.control',
			fn( $c ) => new Jobs\Run_Control(
				$c->get( 'repo.runs' ),
				$c->get( 'repo.jobs' ),
				$c->get( 'jobs.queue' ),
				$c->get( 'logger' ),
				Jobs\Run_Control::default_resume_check( $c->get( 'budget' ), $c->get( 'circuit' ) ),
				static function ( int $run_id ) use ( $c ): int {
					$n = 0;
					foreach ( $c->get( 'repo.suggestions' )->search(
						array(
							'run_id' => $run_id,
							'status' => array( 'proposed', 'needs_input' ),
						),
						'id',
						'ASC',
						500,
						0
					) as $row ) {
						$n += is_wp_error( $c->get( 'suggestions.machine' )->transition( (int) $row['id'], 'expire', array( 'user_id' => get_current_user_id() ) ) ) ? 0 : 1;
					}
					return $n;
				},
				static fn( array $run ): int => ( new Jobs\Run_Finalizer( $c->get( 'repo.jobs' ), $c->get( 'jobs.handlers' ), $c->get( 'runner' ), $c->get( 'logger' ) ) )->run( $run ) // WP-21a H-02.
			)
		); // WP-17b.
		self::$container->set( 'cron.health', fn( $c ) => new Jobs\Cron_Health( $c->get( 'repo.runs' ) ) );
		self::$container->set(
			'daily',
			fn( $c ) => new Jobs\Daily_Dispatcher(
				$c->get( 'repo.runs' ),
				$c->get( 'repo.jobs' ),
				$c->get( 'lock' ),
				$c->get( 'runs.factory' ),
				$c->get( 'runner' ),
				$c->get( 'jobs.host' ),
				$c->get( 'logger' ),
				array(
					'pruner'     => fn() => $c->get( 'pruner' ),
					'log_pruner' => fn() => new Logging\LogPruner( $c->get( 'repo.log' ) ),
					'ledger'     => fn() => $c->get( 'ledger.writer' ),
					'queue'      => $c->get( 'jobs.queue' ),
				)
			)
		);
		self::$container->set( 'triggers', fn( $c ) => new Triggers\Dispatcher( $c->get( 'runs.factory' ), fn() => $c->get( 'daily' ) ) );

		// Pipeline part 1 (WP-13a): lazy; filters below construct nothing until a runner or CLI asks.
		self::$container->set( 'pipeline.registry', fn( $c ) => new Pipeline\Stage_Registry( $c->get( 'jobs.exec' ), $c->get( 'jobs.host' ) ) );
		self::$container->set( 'pipeline.validator', fn() => new Pipeline\Validator() );
		self::$container->set( 'pipeline.prompts', fn() => new Pipeline\Prompt_Store() );
		self::$container->set( 'pipeline.factory', fn( $c ) => new Pipeline\Job_Factory( $c->get( 'repo.jobs' ) ) );
		self::$container->set( 'pipeline.collector', fn( $c ) => new Pipeline\Collector( $c->get( 'repo.digests' ), $c->get( 'repo.runs' ) ) );
		self::$container->set( 'pipeline.orchestrator', fn( $c ) => new Pipeline\Orchestrator( $c->get( 'pipeline.collector' ), $c->get( 'repo.runs' ), $c->get( 'logger' ), fn() => array( $c->get( 'pipeline.digest' ), $c->get( 'pipeline.voice_stage' ), $c->get( 'pipeline.candidates_stage' ), $c->get( 'pipeline.plan' ), $c->get( 'pipeline.execute' ), $c->get( 'pipeline.verify' ), $c->get( 'pipeline.finalize' ) ), fn( $run ) => $c->get( 'regenerate' )->seed( $run ) ) );
		self::$container->set( 'pipeline.router', fn( $c ) => fn( string $tier ) => $c->get( 'router' )->for_tier( $tier ) );
		self::$container->set( 'pipeline.digest', fn( $c ) => new Pipeline\Stages\Digest_Stage( $c->get( 'repo.digests' ), $c->get( 'repo.jobs' ), $c->get( 'pipeline.validator' ), $c->get( 'pipeline.prompts' ), $c->get( 'pipeline.factory' ), $c->get( 'pipeline.orchestrator' ), $c->get( 'pipeline.registry' ), $c->get( 'pipeline.router' ) ) );
		self::$container->set( 'pipeline.voice', fn( $c ) => new Pipeline\Voice_Profile( $c->get( 'repo.digests' ) ) );
		self::$container->set( 'pipeline.sampler', fn( $c ) => new Pipeline\Voice_Sampler( $c->get( 'repo.digests' ), $c->get( 'repo.snapshots' ) ) );
		self::$container->set( 'pipeline.voice_stage', fn( $c ) => new Pipeline\Stages\Voice_Stage( $c->get( 'repo.jobs' ), $c->get( 'pipeline.validator' ), $c->get( 'pipeline.prompts' ), $c->get( 'pipeline.factory' ), $c->get( 'pipeline.orchestrator' ), $c->get( 'pipeline.registry' ), $c->get( 'pipeline.voice' ), $c->get( 'pipeline.sampler' ), $c->get( 'pipeline.router' ) ) );
		// WP-13b: candidates, related posts, fingerprints, discard memory and the plan stage.
		self::$container->set( 'pipeline.fingerprinter', fn() => Pipeline\Fingerprinter::class );
		self::$container->set( 'pipeline.related', fn( $c ) => new Pipeline\Related_Finder( $c->get( 'repo.digests' ) ) );
		self::$container->set( 'pipeline.discards', fn( $c ) => new Pipeline\Discard_Matcher( $c->get( 'repo.discards' ) ) );
		self::$container->set( 'pipeline.candidates', fn( $c ) => new Pipeline\Candidate_Builder( $c->get( 'detectors' ), $c->get( 'repo.digests' ), $c->get( 'repo.suggestions' ), $c->get( 'repo.discards' ), $c->get( 'entitlements' ) ) );
		self::$container->set( 'pipeline.candidates_stage', fn( $c ) => new Pipeline\Stages\Candidates_Stage( $c->get( 'repo.jobs' ), $c->get( 'pipeline.factory' ), $c->get( 'pipeline.orchestrator' ), fn() => $c->get( 'pipeline.candidates' ) ) );
		self::$container->set( 'pipeline.plan', fn( $c ) => new Pipeline\Stages\Plan_Stage( $c->get( 'repo.jobs' ), $c->get( 'pipeline.validator' ), $c->get( 'pipeline.prompts' ), $c->get( 'pipeline.factory' ), $c->get( 'pipeline.orchestrator' ), $c->get( 'pipeline.registry' ), $c->get( 'pipeline.voice' ), $c->get( 'repo.runs' ), $c->get( 'repo.discards' ), $c->get( 'repo.suggestions' ), $c->get( 'repo.digests' ), $c->get( 'pipeline.router' ) ) );
		// WP-14: generation (edit, outline-first new posts), verify and suggestion rows.
		self::$container->set( 'pipeline.gen', fn( $c ) => new Pipeline\Generation_Inputs( $c->get( 'repo.runs' ), $c->get( 'repo.digests' ), $c->get( 'pipeline.voice' ) ) );
		self::$container->set( 'pipeline.links', fn( $c ) => new Pipeline\Link_Target_Builder( $c->get( 'repo.digests' ) ) );
		self::$container->set( 'pipeline.reasoning', fn() => Pipeline\Reasoning_Composer::class );
		self::$container->set( 'pipeline.edit', fn( $c ) => new Pipeline\Stages\Edit_Stage( $c->get( 'repo.jobs' ), $c->get( 'pipeline.validator' ), $c->get( 'pipeline.prompts' ), $c->get( 'pipeline.factory' ), $c->get( 'pipeline.orchestrator' ), $c->get( 'pipeline.registry' ), $c->get( 'pipeline.gen' ), $c->get( 'pipeline.router' ) ) );
		self::$container->set( 'pipeline.newpost', fn( $c ) => new Pipeline\Stages\Outline_Stage( $c->get( 'repo.jobs' ), $c->get( 'pipeline.validator' ), $c->get( 'pipeline.prompts' ), $c->get( 'pipeline.factory' ), $c->get( 'pipeline.edit' ), $c->get( 'pipeline.gen' ), $c->get( 'repo.suggestions' ), $c->get( 'pipeline.router' ) ) );
		self::$container->set( 'pipeline.section', fn( $c ) => new Pipeline\Stages\Section_Stage( $c->get( 'repo.jobs' ), $c->get( 'pipeline.validator' ), $c->get( 'pipeline.prompts' ), $c->get( 'pipeline.edit' ), $c->get( 'pipeline.gen' ), $c->get( 'pipeline.router' ) ) );
		self::$container->set( 'pipeline.execute', fn( $c ) => self::execute_stage( $c ) );
		self::$container->set( 'pipeline.verify', fn( $c ) => new Pipeline\Stages\Verify_Stage( $c->get( 'repo.jobs' ), $c->get( 'pipeline.validator' ), $c->get( 'pipeline.prompts' ), $c->get( 'pipeline.orchestrator' ), $c->get( 'pipeline.gen' ), $c->get( 'pipeline.execute' ), $c->get( 'pipeline.edit' ), $c->get( 'pipeline.newpost' ), $c->get( 'repo.suggestions' ), $c->get( 'pipeline.router' ) ) );
		self::$container->set( 'pipeline.finalize', fn( $c ) => new Pipeline\Stages\Finalize_Stage( $c->get( 'repo.jobs' ), $c->get( 'repo.suggestions' ), $c->get( 'pipeline.discards' ), $c->get( 'pipeline.gen' ), $c->get( 'jobs.throttle' ) ) );
		add_action( 'bbai_run_completed', array( self::class, 'on_run_completed' ) );
		// WP-15a: suggestion state machine, in-memory ops engine, discards and daily upkeep (lazy).
		self::$container->set( 'suggestions.machine', fn( $c ) => new Suggestions\SuggestionStateMachine( $c->get( 'repo.suggestions' ), $c->get( 'logger' ) ) );
		self::$container->set( 'ops.executor', fn() => new Ops\OpExecutor() );
		self::$container->set( 'discards', fn( $c ) => new Discards\DiscardService( $c->get( 'repo.suggestions' ), $c->get( 'repo.discards' ), $c->get( 'suggestions.machine' ), $c->get( 'logger' ) ) );
		self::$container->set( 'suggestions.upkeep', fn( $c ) => new Suggestions\Upkeep_Tasks( $c->get( 'repo.suggestions' ), $c->get( 'suggestions.machine' ), $c->get( 'logger' ) ) );
		// WP-15b: approval-only apply, undo and admin regenerate (lazy). WP-16a: apply.newpost (drafts only), authoring.*.
		self::$container->set( 'apply', fn( $c ) => new Apply\ApplyService( $c->get( 'repo.suggestions' ), $c->get( 'suggestions.machine' ), $c->get( 'ops.executor' ), $c->get( 'lock' ), $c->get( 'logger' ), fn() => $c->has( 'apply.newpost' ) ? $c->get( 'apply.newpost' ) : null ) );
		self::$container->set( 'authoring.resolver', fn( $c ) => new Authoring\AuthorResolver( $c->get( 'logger' ) ) );
		self::$container->set( 'authoring.disclosure', fn() => Authoring\DisclosureMeta::class );
		self::$container->set( 'apply.newpost', fn( $c ) => new Apply\NewPostCreator( $c->get( 'repo.suggestions' ), $c->get( 'suggestions.machine' ), $c->get( 'lock' ), $c->get( 'logger' ), $c->get( 'authoring.resolver' ) ) );
		self::$container->set( 'seo.registry', fn( $c ) => new Seo\SeoRegistry( $c->get( 'logger' ) ) ); // WP-16b.
		self::$container->set( 'seo.alt', fn() => Images\AltTextOp::class );
		// WP-16c: outcome measurement (no AI call), plan summary, cache purge listener, decision history.
		self::$container->set( 'outcomes.measurer', fn( $c ) => new Outcomes\OutcomeMeasurer( $c->get( 'repo.suggestions' ), $c->get( 'repo.snapshots' ), $c->get( 'logger' ) ) );
		self::$container->set( 'outcomes.summary', fn( $c ) => new Outcomes\OutcomeSummary( $c->get( 'repo.suggestions' ) ) );
		self::$container->set( 'reports.export', fn( $c ) => new Suggestions\ExportQuery( $c->get( 'repo.suggestions' ), $c->get( 'repo.ledger' ) ) ); // WP-17c.
		self::$container->set( 'quarantine', fn( $c ) => new Quarantine\QuarantineService( $c->get( 'logger' ) ) ); // WP-17c.
		self::$container->set( 'notifications', fn( $c ) => new Notifications\NoticeService( $c->get( 'repo.notices' ), $c->get( 'lock' ), fn() => $c->get( 'apply' ), fn( $sid ) => $c->get( 'repo.suggestions' )->find( (int) $sid ) ) ); // WP-17e; D-122.
		self::$container->set( 'email.mailer', fn( $c ) => new Notifications\Mailer( $c->get( 'logger' ) ) ); // WP-17f.
		self::$container->set( 'email.recipients', fn( $c ) => new Notifications\Email\Recipients( fn() => $c->get( 'entitlements' )->limit( Notifications\Email\Recipients::PLAN_KEY ) ) ); // WP-17f.
		self::$container->set( 'email.digest', fn( $c ) => new Notifications\Email\DigestBuilder( $c->get( 'repo.suggestions' ), $c->get( 'repo.notices' ) ) ); // WP-17f.
		self::$container->set( 'email.critical', fn( $c ) => new Notifications\Email\CriticalMailer( $c->get( 'email.recipients' ), $c->get( 'email.mailer' ), $c->get( 'repo.notices' ), $c->get( 'logger' ) ) ); // WP-17f.
		self::$container->set( 'cache.purger', fn( $c ) => new Cache\CachePurger( $c->get( 'logger' ) ) );
		self::$container->set( 'ops.post_type_rules', fn() => Ops\PostTypeRules::class ); // WP-16d: static rule source.
		self::$container->set( 'suggestions.sensitive', fn() => Suggestions\SensitiveTopicRules::class );
		self::$container->set( 'apply.rate_note', fn( $c ) => new Apply\ApplyRateNote( $c->get( 'repo.suggestions' ) ) );
		self::$container->set( 'history', fn( $c ) => new Suggestions\HistoryQuery( $c->get( 'repo.suggestions' ), fn() => (int) $c->get( 'entitlements' )->limit( 'history_retention_days' ) ) );
		self::$container->set( 'undo', fn( $c ) => new Apply\UndoService( $c->get( 'repo.suggestions' ), $c->get( 'suggestions.machine' ), $c->get( 'lock' ), $c->get( 'logger' ) ) );
		self::$container->set(
			'regenerate',
			fn( $c ) => new Jobs\RegenerateJob(
				$c->get( 'repo.suggestions' ),
				$c->get( 'repo.runs' ),
				$c->get( 'repo.jobs' ),
				$c->get( 'suggestions.machine' ),
				$c->get( 'logger' ),
				static function ( string $id ) use ( $c ) {
					$map = array(
						'discards'     => 'discards',
						'factory'      => 'runs.factory',
						'edit'         => 'pipeline.edit',
						'entitlements' => 'entitlements',
					);
					return isset( $map[ $id ] ) ? $c->get( $map[ $id ] ) : null;
				}
			)
		);
		add_action( 'bbai_suggestion_ready', array( self::class, 'on_suggestion_ready' ) );
		self::$container->set( 'pipeline.dirty', fn( $c ) => new Pipeline\Dirty_Processor( $c->get( 'repo.digests' ), $c->get( 'repo.runs' ), $c->get( 'pipeline.digest' ), fn() => $c->get( 'runs.factory' ), $c->get( 'logger' ) ) );

		// Every context (REST requests report 'front' at plugins_loaded). Cheap: no query.
		Support\Capabilities::register();
		add_filter( 'bbai_op_executors', array( Seo\OpExecutors::class, 'register' ) ); // WP-16b: title/SEO/alt executors.
		Logging\EventListener::register();
		Notifications\Center::register(); // WP-17e: notice listeners, daily watch/prune tasks, /status unread seam.
		Notifications\Email\Scheduler::register(); // WP-17f: hourly bbai_digest tick, critical email listener.
		// WP-20a: plan refresh listeners (SDK events, daily `license` task, toast source), then the SDK itself
		// (after the gate, module enabled, every request type; no request to Freemius before opt-in).
		Licensing\Refresh::register();
		Licensing\FreemiusSdk::init();
		Licensing\Premium_Gate::load(); // WP-20b: premium-only code, present in the premium zip only.
		add_filter( 'bbai_health_checks', array( self::class, 'provider_health_checks' ) );
		add_action( 'rest_api_init', array( Rest\ConsentController::class, 'register_routes' ) );
		add_action( 'rest_api_init', array( Rest\AiConnectionsController::class, 'register_routes' ) );
		add_action( 'rest_api_init', array( Rest\GoogleConnectionsController::class, 'register_routes' ) );
		add_action( 'rest_api_init', array( Rest\RunnerController::class, 'register_routes' ) );
		add_action( 'rest_api_init', array( Rest\VoiceController::class, 'register_routes' ) );
		add_action( 'rest_api_init', array( Rest\SuggestionsController::class, 'register_routes' ) ); // WP-17a.
		add_action( 'rest_api_init', array( Rest\RunsController::class, 'register_routes' ) ); // WP-17b.
		add_action( 'rest_api_init', array( Rest\SettingsController::class, 'register_routes' ) ); // WP-17b.
		add_action( 'rest_api_init', array( Rest\StatusController::class, 'register_routes' ) ); // WP-17b.
		add_action( 'rest_api_init', array( Rest\LogsController::class, 'register_routes' ) ); // WP-17c.
		add_action( 'rest_api_init', array( Rest\DiagnosticsController::class, 'register_routes' ) ); // WP-17c.
		add_action( 'rest_api_init', array( Rest\ReportsController::class, 'register_routes' ) ); // WP-17c.
		add_action( 'rest_api_init', array( Rest\DiscardsController::class, 'register_routes' ) ); // WP-17c.
		add_action( 'rest_api_init', array( Rest\NoticesController::class, 'register_routes' ) ); // WP-17e.
		add_action( 'rest_api_init', array( Rest\NotificationPrefsController::class, 'register_routes' ) ); // WP-17f.
		Abilities\Registrar::hook(); // WP-17d: read-only abilities, WP 6.9+ only (silent otherwise).
		add_filter( 'rest_request_before_callbacks', array( Rest\BaseController::class, 'permission_first' ), 10, 3 ); // WP-17a: 401/403 before 400 on bbai/v1.
		// WP-12: cron handlers and post hooks in every context (JOB-200/201); nothing is constructed here.
		Jobs\Cron::register_handlers();
		Triggers\PostHooks::register();
		// WP-15a: stale watcher and daily upkeep tasks; callbacks check the install flag and resolve services lazily.
		Suggestions\Stale_Watcher::register();
		add_filter( 'bbai_daily_tasks', array( Suggestions\Upkeep_Tasks::class, 'add_tasks' ) );
		add_filter( 'bbai_daily_tasks', array( Outcomes\OutcomeMeasurer::class, 'add_task' ) ); // WP-16c.
		add_action( 'bbai_purge_post_cache', array( Cache\CachePurger::class, 'on_purge' ), 10, 2 ); // WP-16c (SUG-172).
		// WP-16a: register the two post meta keys (no query).
		add_action( 'init', array( Authoring\DisclosureMeta::class, 'register' ) );
		// WP-13a seams (every context: REST saves boot as 'front'); callbacks resolve services lazily.
		add_filter( 'bbai_post_eligible', array( Pipeline\Eligibility::class, 'filter' ), 10, 2 );
		add_filter( 'bbai_step_handlers', array( self::class, 'pipeline_handlers' ) );
		add_filter( 'bbai_dirty_processor', array( self::class, 'dirty_processor' ) );
		// REST requests boot as 'front'; mapping invalidation joins only once REST is serving (block editor saves).
		add_action( 'rest_api_init', array( Google\Page_Mapper::class, 'register_invalidation_hooks' ) );
		add_filter( 'bbai_providers', array( self::class, 'register_providers' ) );
		add_filter( 'bbai_model_catalogue', array( Providers\OpenAI_Compatible_Provider::class, 'add_price_rows' ) );

		// Context wiring is added by later work packages, see SRS 02 section 3.3.
		switch ( $context ) {
			case 'admin':
				add_action( 'admin_init', array( Support\Legacy_1x::class, 'unschedule' ) ); // WP-21d: old 1.x cron hook has no handler.
				add_action( 'admin_init', array( Storage\Migrator::class, 'maybe_upgrade' ) );
				add_action( 'admin_init', array( Jobs\Cron::class, 'admin_upkeep' ), 20 );
				add_action( 'admin_init', array( Jobs\Piggyback::class, 'maybe_register' ), 30, 0 );
				Support\Privacy::register();
				add_action( 'init', array( Google\Page_Mapper::class, 'register_invalidation_hooks' ) );
				add_filter( 'display_post_states', array( Authoring\DisclosureMeta::class, 'post_states' ), 10, 2 );
				Admin\Menu::register(); // WP-18a: menu, page frame, assets, admin bar bell.
				break;
			case 'ajax':
				Support\Privacy::register();
				break;
			case 'cli':
				add_action( 'init', array( Google\Page_Mapper::class, 'register_invalidation_hooks' ) );
				self::register_cli_commands();
				break;
			case 'front':
				// Opt-in search/404 logging (GOO-077): no hook unless enabled; no query to find out.
				Google\Search_Logger::register();
				// WP-16a: AI note only when enabled (autoload cache read, no query).
				Authoring\DisclosureFilter::register();
				break;
			case 'rest':
			case 'cron':
				// Post edits through REST or scheduled publishing mark mapped URLs for recheck (DAT-086).
				add_action( 'init', array( Google\Page_Mapper::class, 'register_invalidation_hooks' ) );
				break;
			default:
				break;
		}
	}

	/**
	 * Registers the `wp bbai ...` commands (CLI context only). Every name is a leaf or a group,
	 * never both (WP-CLI refuses a subcommand under a leaf); every callable is an autoloadable class.
	 *
	 * @return void
	 */
	public static function register_cli_commands() {
		if ( ! class_exists( '\WP_CLI' ) ) {
			return;
		}
		self::cli_command( 'bbai status', array( Cli\Commands::class, 'status' ) );
		self::cli_command( 'bbai install', array( Cli\Commands::class, 'install' ) );
		self::cli_command( 'bbai secrets status', array( Cli\Commands::class, 'secrets_status' ) );
		self::cli_command( 'bbai secrets rotate', array( Cli\Commands::class, 'secrets_rotate' ) );
		self::cli_command( 'bbai i18n-check', array( Cli\Commands::class, 'i18n_check' ) );
		self::cli_command( 'bbai log tail', array( Cli\Commands::class, 'log_tail' ) );
		self::cli_command( 'bbai log prune', array( Cli\Commands::class, 'log_prune' ) );
		self::cli_command( 'bbai health', array( Cli\Commands::class, 'health' ) );
		self::cli_command( 'bbai budget', array( Cli\Commands::class, 'budget' ) );
		self::cli_command( 'bbai estimate', array( Cli\Commands::class, 'estimate' ) );
		self::cli_command( 'bbai ledger void-stale', array( Cli\Commands::class, 'ledger_void_stale' ) );
		self::cli_command( 'bbai ledger rollup', array( Cli\Commands::class, 'ledger_rollup' ) );
		self::cli_command( 'bbai provider status', array( Cli\Commands::class, 'provider_status' ) );
		self::cli_command( 'bbai provider test', array( Cli\Commands::class, 'provider_test' ) );
		self::cli_command( 'bbai provider batch-status', array( Cli\Commands::class, 'provider_batch_status' ) );
		self::cli_command( 'bbai google status', array( Cli\Commands::class, 'google_status' ) );
		self::cli_command( 'bbai google test', array( Cli\Commands::class, 'google_test' ) );
		self::cli_command( 'bbai google import-csv', array( Cli\Commands::class, 'google_import_csv' ) );
		self::cli_command( 'bbai fetch plan', array( Cli\Commands::class, 'fetch_plan' ) );
		self::cli_command( 'bbai fetch step', array( Cli\Commands::class, 'fetch_step' ) );
		self::cli_command( 'bbai fetch reset', array( Cli\Commands::class, 'fetch_reset' ) );
		self::cli_command( 'bbai map', array( Cli\Commands::class, 'map' ) );
		self::cli_command( 'bbai prune', array( Cli\Commands::class, 'prune' ) );
		self::cli_command( 'bbai signals run', array( Cli\Commands::class, 'signals_run' ) );
		self::cli_command( 'bbai plan status', array( Cli\Commands::class, 'plan' ) );
		self::cli_command( 'bbai plan limits', array( Cli\Commands::class, 'plan_limits' ) );
		self::cli_command( 'bbai plan usage', array( Cli\Commands::class, 'plan_usage' ) );
		self::cli_command( 'bbai plan reserve', array( Cli\Commands::class, 'plan_reserve' ) );
		self::cli_command( 'bbai plan refresh', array( Cli\Commands::class, 'plan_refresh' ) );
		self::cli_command( 'bbai tick', array( Cli\Runner_Commands::class, 'tick' ) );
		self::cli_command( 'bbai cron status', array( Cli\Runner_Commands::class, 'cron_status' ) );
		self::cli_command( 'bbai cron reschedule', array( Cli\Runner_Commands::class, 'cron_reschedule' ) );
		self::cli_command( 'bbai lock list', array( Cli\Runner_Commands::class, 'lock_list' ) );
		self::cli_command( 'bbai circuit status', array( Cli\Runner_Commands::class, 'circuit_status' ) );
		self::cli_command( 'bbai circuit reset', array( Cli\Runner_Commands::class, 'circuit_reset' ) );
		self::cli_command( 'bbai pipeline digest', array( Cli\Commands::class, 'pipeline_digest' ) );
		self::cli_command( 'bbai pipeline plan', array( Cli\Pipeline_Commands::class, 'plan' ) );
		self::cli_command( 'bbai candidates run', array( Cli\Pipeline_Commands::class, 'candidates_run' ) );
		self::cli_command( 'bbai candidates instant', array( Cli\Pipeline_Commands::class, 'candidates_instant' ) );
		self::cli_command( 'bbai fingerprint', array( Cli\Pipeline_Commands::class, 'fingerprint' ) );
		self::cli_command( 'bbai generate show', array( Cli\Pipeline_Commands::class, 'generate_show' ) );
		self::cli_command( 'bbai verify checks', array( Cli\Pipeline_Commands::class, 'verify_checks' ) );
		self::cli_command( 'bbai blocks', array( Cli\Pipeline_Commands::class, 'blocks' ) );
		self::cli_command( 'bbai voice show', array( Cli\Commands::class, 'voice_show' ) );
		self::cli_command( 'bbai voice sample', array( Cli\Commands::class, 'voice_sample' ) );
		self::cli_command( 'bbai suggestion show', array( Cli\Suggestion_Commands::class, 'show' ) );
		self::cli_command( 'bbai suggestion transitions', array( Cli\Suggestion_Commands::class, 'transitions' ) );
		self::cli_command( 'bbai suggestion preview', array( Cli\Suggestion_Commands::class, 'preview' ) );
		self::cli_command( 'bbai authorship show', array( Cli\Suggestion_Commands::class, 'authorship_show' ) );
		self::cli_command( 'bbai seo status', array( Cli\Suggestion_Commands::class, 'seo_status' ) );
		self::cli_command( 'bbai outcome show', array( Cli\Suggestion_Commands::class, 'outcome_show' ) );
		self::cli_command( 'bbai history export', array( Cli\Suggestion_Commands::class, 'history_export' ) );
		self::cli_command( 'bbai demo seed', array( Cli\DemoCommand::class, 'seed' ) );
		self::cli_command( 'bbai demo clear', array( Cli\DemoCommand::class, 'clear' ) );
	}

	/**
	 * Registers one `wp bbai ...` command and, where WP-CLI supports it, a run-time kill switch check
	 * before it runs (WP-21d, F-04): a filter added after load still stops the command.
	 *
	 * @param string $name     Full command name.
	 * @param mixed  $handler Command handler.
	 * @return void
	 */
	private static function cli_command( string $name, $handler ): void {
		\WP_CLI::add_command( $name, $handler );
		if ( method_exists( '\WP_CLI', 'add_hook' ) ) {
			\WP_CLI::add_hook( 'before_invoke:' . $name, array( self::class, 'cli_kill_switch' ) );
		}
	}

	/**
	 * `before_invoke` hook of every `wp bbai ...` command except purge: stops when BuddyBot is switched off.
	 *
	 * @return void
	 */
	public static function cli_kill_switch(): void {
		if ( ! Loader::is_enabled() ) {
			\WP_CLI::error( 'BuddyBot is switched off (BBAI_DISABLE, the bbai_enabled filter or the module option), so this command does not run. wp bbai purge still works.' );
		}
	}

	/**
	 * Registers the WP-07/WP-08 adapters (lazy class strings; nothing is constructed here).
	 *
	 * @param mixed $providers id => class.
	 * @return mixed
	 */
	public static function register_providers( $providers ) {
		if ( ! is_array( $providers ) ) {
			return $providers;
		}
		$providers += array(
			Providers\Provider_Ids::ANTHROPIC => Providers\Anthropic_Provider::class,
			Providers\Provider_Ids::OPENAI    => Providers\OpenAI_Provider::class,
			Providers\Provider_Ids::GEMINI    => Providers\Gemini_Provider::class,
			Providers\Provider_Ids::COMPAT    => Providers\OpenAI_Compatible_Provider::class,
		);
		// WP-08: the WordPress AI Client adapter only where core provides it (WP 7.0+, A-08-4).
		if ( function_exists( 'wp_ai_client_prompt' ) ) {
			$providers += array( Providers\Provider_Ids::WP_CLIENT => Providers\WP_Client_Provider::class );
		}
		// WP-08: the hosted seam only when wp-config enables it (AIP-150).
		if ( defined( 'BBAI_HOSTED_ENABLED' ) && true === constant( 'BBAI_HOSTED_ENABLED' ) ) {
			$providers += array( Providers\Provider_Ids::HOSTED => Providers\Hosted_Provider::class );
		}
		return $providers;
	}

	/**
	 * Adds the WP-06 health checks (budget, catalogue) and the WP-07 passive `ai_key` check through `bbai_health_checks`.
	 *
	 * @param mixed $checks Checks.
	 * @return mixed
	 */
	public static function provider_health_checks( $checks ) {
		if ( ! is_array( $checks ) ) {
			return $checks;
		}
		$checks[] = new Providers\Health\Budget_Check();
		$checks[] = new Providers\Health\Catalogue_Check();
		$checks[] = new Providers\Health\Ai_Key_Check();
		$checks[] = new Health\Checks\GoogleCheck();
		$checks[] = new Health\Checks\SitekitCheck();
		// WP-12: the cron check reads the last daily run; loopback infers trouble from staleness (no HTTP).
		foreach ( $checks as $i => $check ) {
			if ( $check instanceof Health\Checks\CronCheck ) {
				$checks[ $i ] = new Health\Checks\CronCheck( array( Jobs\Runner_State::class, 'last_daily_ts' ) );
			}
		}
		$c        = self::$container;
		$checks[] = new Jobs\Health\Loopback_Check( null !== $c ? $c->get( 'cron.health' ) : null );
		return $checks;
	}

	/**
	 * Filter bbai_step_handlers: the pipeline orchestrator registers collect, digest and profile.
	 *
	 * @param mixed $registry Handler_Registry.
	 * @return mixed
	 */
	public static function pipeline_handlers( $registry ) {
		return null === self::$container ? $registry : self::$container->get( 'pipeline.orchestrator' )->filter_handlers( $registry );
	}

	/**
	 * Filter bbai_dirty_processor: the WP-13a Dirty_Processor unless another one is set.
	 *
	 * @param mixed $processor Callable or null.
	 * @return mixed
	 */
	public static function dirty_processor( $processor ) {
		if ( null !== $processor || null === self::$container ) {
			return $processor;
		}
		$c = self::$container;
		return static function ( float $budget ) use ( $c ) {
			return $c->get( 'pipeline.dirty' )->process( $budget );
		};
	}

	/**
	 * Builds the runner (WP-12) with its seams wired to the container.
	 *
	 * @param Container $c Container.
	 * @return Jobs\Runner
	 */
	public static function make_runner( Container $c ): Jobs\Runner {
		$r = new Jobs\Runner( $c->get( 'repo.runs' ), $c->get( 'repo.jobs' ), $c->get( 'lock' ), $c->get( 'jobs.handlers' ), $c->get( 'jobs.advancer' ), $c->get( 'jobs.backoff' ), $c->get( 'jobs.host' ), $c->get( 'jobs.exec' ), $c->get( 'jobs.batch' ), $c->get( 'circuit' ), $c->get( 'jobs.throttle' ), $c->get( 'jobs.queue' ), $c->get( 'logger' ) );
		$r->set_provider_lookup( fn( $id ) => $c->get( 'providers' )->get( (string) $id ) );
		$r->set_context_services( $c->get( 'entitlements' ), $c->get( 'providers' ) );
		return $r;
	}

	/**
	 * Repository instances by name.
	 *
	 * @param Container $c Container.
	 * @return array<string,object>
	 */
	private static function repositories( Container $c ): array {
		$out = array();
		foreach ( array_keys( self::REPOSITORIES ) as $name ) {
			$out[ $name ] = $c->get( 'repo.' . $name );
		}
		return $out;
	}

	/**
	 * The service container, or null before run().
	 *
	 * @return Container|null
	 */
	public static function container(): ?Container {
		return self::$container;
	}

	/**
	 * The request context given to run().
	 *
	 * @return string
	 */
	public static function context(): string {
		return self::$context;
	}

	/**
	 * Clears the static state.
	 *
	 * @internal tests only.
	 * @return void
	 */
	public static function reset_for_tests(): void {
		self::$container = null;
		self::$context   = '';
	}

	/**
	 * Execute dispatcher with the edit, outline and section workers (WP-14, A-14-1).
	 *
	 * @param Container $c Container.
	 * @return Pipeline\Stages\Execute_Stage
	 */
	public static function execute_stage( Container $c ): Pipeline\Stages\Execute_Stage {
		$x       = new Pipeline\Stages\Execute_Stage( $c->get( 'repo.jobs' ), $c->get( 'pipeline.gen' ), $c->get( 'pipeline.edit' ), $c->get( 'pipeline.router' ), $c->get( 'jobs.throttle' ) );
		$outline = $c->get( 'pipeline.newpost' );
		$x->add_worker( Pipeline\Stages\Section_Stage::ITEM, $c->get( 'pipeline.section' ) );
		$x->add_worker( Pipeline\Stages\Outline_Stage::ITEM, $outline, array( $outline, 'item' ) );
		return $x;
	}

	/**
	 * Run end for generation runs (WP-14): release the unused allowance, record dropped items.
	 *
	 * @param mixed $run Run row.
	 * @return void
	 */
	public static function on_run_completed( $run ): void {
		if ( is_array( $run ) && in_array( (string) ( $run['mode'] ?? '' ), array( 'analysis', 'post' ), true ) && null !== self::$container ) {
			self::$container->get( 'pipeline.finalize' )->on_run_completed( $run );
			if ( null !== Jobs\RegenerateJob::settings( $run ) ) {
				self::$container->get( 'regenerate' )->on_run_completed( $run );
			}
		}
	}

	/**
	 * A regenerated row supersedes its parent (WP-15b); other rows are ignored without building services.
	 *
	 * @param mixed $row Stored suggestion row.
	 * @return void
	 */
	public static function on_suggestion_ready( $row ): void {
		if ( is_array( $row ) && 'regenerate' === (string) ( $row['origin'] ?? '' ) && null !== self::$container ) {
			self::$container->get( 'regenerate' )->on_ready( $row );
		}
	}
}
