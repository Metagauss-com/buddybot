<?php
/**
 * AI Content Automator module bootstrap (PHP 7.4+, loaded only after the gate passes).
 *
 * @package DPWAP\AIAdvisor
 */

namespace DPWAP\AIAdvisor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Defines module constants, builds the container and wires the request context.
 */
final class Bootstrap {

	public const VERSION = '1.0.0-dev';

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

		defined( 'DPWAP_AI_LOADED' ) || define( 'DPWAP_AI_LOADED', true );
		defined( 'DPWAP_AI_VERSION' ) || define( 'DPWAP_AI_VERSION', self::VERSION );
		defined( 'DPWAP_AI_DIR' ) || define( 'DPWAP_AI_DIR', __DIR__ );

		defined( 'DPWAP_AI_SCHEMA_VERSION' ) || define( 'DPWAP_AI_SCHEMA_VERSION', Storage\Schema::VERSION );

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

		// Every context (REST requests report 'front' at plugins_loaded). Cheap: no query.
		Support\Capabilities::register();
		Logging\EventListener::register();
		add_action( 'rest_api_init', array( Rest\ConsentController::class, 'register_routes' ) );

		// Context wiring is added by later work packages, see SRS 02 section 3.3.
		switch ( $context ) {
			case 'admin':
				add_action( 'admin_init', array( Storage\Migrator::class, 'maybe_upgrade' ) );
				Support\Privacy::register();
				break;
			case 'ajax':
				Support\Privacy::register();
				break;
			case 'cli':
				if ( class_exists( '\WP_CLI' ) ) {
					\WP_CLI::add_command( 'dpwap-ai status', array( Cli\Commands::class, 'status' ) );
					\WP_CLI::add_command( 'dpwap-ai install', array( Cli\Commands::class, 'install' ) );
					\WP_CLI::add_command( 'dpwap-ai secrets status', array( Cli\Commands::class, 'secrets_status' ) );
					\WP_CLI::add_command( 'dpwap-ai secrets rotate', array( Cli\Commands::class, 'secrets_rotate' ) );
					\WP_CLI::add_command( 'dpwap-ai i18n-check', array( Cli\Commands::class, 'i18n_check' ) );
					\WP_CLI::add_command( 'dpwap-ai log tail', array( Cli\Commands::class, 'log_tail' ) );
					\WP_CLI::add_command( 'dpwap-ai log prune', array( Cli\Commands::class, 'log_prune' ) );
					\WP_CLI::add_command( 'dpwap-ai health', array( Cli\Commands::class, 'health' ) );
				}
				break;
			case 'rest':
			case 'cron':
			case 'front':
			default:
				break;
		}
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
}
