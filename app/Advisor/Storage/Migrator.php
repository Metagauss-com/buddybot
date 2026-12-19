<?php
/**
 * Lazy install, versioned upgrade, safe mode and read-only downgrade (SRS 03 DAT-100..107).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Storage;

use BuddyBot\Advisor\Loader;
use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Installs and upgrades the module schema. No direct SQL here (NFR-052).
 *
 * First install happens only through ensure() (consent save, CLI, tests; D-067 / A-03-4).
 * maybe_upgrade() on admin_init only upgrades or repairs an existing install.
 */
final class Migrator {

	public const LOCK_NAME = 'migrate';
	public const LOCK_TTL  = 120;

	/**
	 * Target version override.
	 *
	 * @internal tests only.
	 * @var int|null
	 */
	private static ?int $target_override = null;

	/**
	 * Step callables by version.
	 *
	 * @internal tests only.
	 * @var array<int,callable>
	 */
	private static array $step_overrides = array();

	/**
	 * Explicit install/upgrade. Returns true when the schema is at the target version.
	 *
	 * @return bool
	 */
	public static function ensure(): bool {
		$installed = self::installed_version();
		$target    = self::target();
		if ( $installed > $target ) {
			return false; // Downgrade: read-only, write nothing (DAT-104).
		}

		$lock = self::acquire_lock();
		if ( '' === $lock ) {
			return false;
		}

		$step = 0;
		try {
			Schema::install();
			$missing = Schema::missing_tables();
			if ( array() !== $missing ) {
				self::record_error( 'tables_missing', 0, 'Missing: ' . implode( ',', $missing ) );
				return false;
			}
			for ( $step = $installed + 1; $step <= $target; $step++ ) {
				self::run_step( $step );
				update_option( Options::DB_VERSION, (string) $step, true );
			}
			if ( ! self::is_installed() ) {
				update_option( Options::DB_VERSION, (string) $target, true );
			}
			if ( false !== get_option( Options::LAST_ERROR, false ) ) {
				delete_option( Options::LAST_ERROR );
			}
			return true;
		} catch ( \Throwable $e ) {
			self::record_error( 'migration_failed', $step, get_class( $e ) . ': ' . $e->getMessage() );
			return false;
		} finally {
			self::release_lock();
		}
	}

	/**
	 * Hooked on admin_init (admin context only). Never creates the first install (ARC-171, TST-048).
	 *
	 * @return void
	 */
	public static function maybe_upgrade(): void {
		if ( ! Loader::is_enabled() ) { // Kill switch re-check at run time (WP-21d, F-04).
			return;
		}
		if ( ! self::is_installed() ) {
			return;
		}
		$installed = self::installed_version();
		$target    = self::target();
		if ( $installed > $target ) {
			return;
		}
		if ( $installed < $target ) {
			self::ensure();
			return;
		}
		if ( false !== get_transient( Options::TRANSIENT_SCHEMA_CHECKED ) ) {
			return;
		}
		set_transient( Options::TRANSIENT_SCHEMA_CHECKED, '1', HOUR_IN_SECONDS );
		if ( array() !== Schema::missing_tables() || self::is_safe_mode() ) {
			self::ensure();
		}
	}

	/**
	 * Installed schema version (0 when not installed).
	 *
	 * @return int
	 */
	public static function installed_version(): int {
		return (int) get_option( Options::DB_VERSION, 0 );
	}

	/**
	 * Whether the version option exists (any value, including '0').
	 *
	 * @return bool
	 */
	public static function is_installed(): bool {
		return false !== get_option( Options::DB_VERSION, false );
	}

	/**
	 * Safe mode: the last install/upgrade failed (DAT-102).
	 *
	 * @return bool
	 */
	public static function is_safe_mode(): bool {
		return ! empty( get_option( Options::LAST_ERROR, '' ) );
	}

	/**
	 * Read-only: newer schema than this code (DAT-104) or safe mode.
	 *
	 * @return bool
	 */
	public static function is_read_only(): bool {
		return self::installed_version() > self::target() || self::is_safe_mode();
	}

	/**
	 * Class name of the data step for a version.
	 *
	 * @param int $n Version.
	 * @return string
	 */
	public static function step_class( int $n ): string {
		return 'BuddyBot\\Advisor\\Storage\\Migrations\\Migration_' . str_pad( (string) $n, 4, '0', STR_PAD_LEFT );
	}

	/**
	 * Overrides the target version and step callables.
	 *
	 * @internal tests only.
	 * @param int|null $target Target version, or null for Schema::VERSION.
	 * @param array    $steps  Version => callable.
	 * @return void
	 */
	public static function override_for_tests( ?int $target, array $steps = array() ): void {
		self::$target_override = $target;
		self::$step_overrides  = $steps;
	}

	/**
	 * Target schema version.
	 *
	 * @return int
	 */
	private static function target(): int {
		return null === self::$target_override ? Schema::VERSION : self::$target_override;
	}

	/**
	 * Runs one data step.
	 *
	 * @param int $n Version.
	 * @return void
	 * @throws \RuntimeException When the step class is missing.
	 */
	private static function run_step( int $n ): void {
		if ( isset( self::$step_overrides[ $n ] ) ) {
			call_user_func( self::$step_overrides[ $n ] );
			return;
		}
		$class = self::step_class( $n );
		if ( ! class_exists( $class ) ) {
			throw new \RuntimeException( 'Migration step class missing.' );
		}
		call_user_func( array( $class, 'up' ) );
	}

	/**
	 * Stores the failure (safe mode flag).
	 *
	 * @param string $code    Error code.
	 * @param int    $step    Failing step (0 = dbDelta/post-check).
	 * @param string $message Message.
	 * @return void
	 */
	private static function record_error( string $code, int $step, string $message ): void {
		update_option(
			Options::LAST_ERROR,
			array(
				'code'    => $code,
				'step'    => $step,
				'gmt'     => Clock::now_gmt(),
				'message' => substr( $message, 0, 300 ),
			),
			false
		);
		try {
			$c = \BuddyBot\Advisor\Bootstrap::container();
			if ( null !== $c && $c->has( 'logger' ) ) {
				$c->get( 'logger' )->error(
					'Schema step failed',
					array(
						'channel' => 'storage',
						'code'    => \BuddyBot\Advisor\Support\ErrorCatalogue::for_code( $code ),
						'step'    => $step,
						'detail'  => $message,
					)
				);
			}
		} catch ( \Throwable $e ) {
			unset( $e ); // Logging never changes the migration result.
		}
	}

	/**
	 * Takes the migrate lock (add_option is atomic on the unique option_name).
	 * Stale locks (expired over 10 s ago) are taken over once.
	 *
	 * @return string Owner token, or '' when another request holds the lock.
	 */
	private static function acquire_lock(): string {
		$name  = Options::LOCK_PREFIX . self::LOCK_NAME;
		$owner = bin2hex( random_bytes( 16 ) );
		$value = wp_json_encode(
			array(
				'owner'   => $owner,
				'expires' => Clock::now() + self::LOCK_TTL,
				'pid'     => getmypid(),
				'host'    => php_uname( 'n' ),
			)
		);
		for ( $try = 0; $try < 2; $try++ ) {
			if ( add_option( $name, $value, '', false ) ) {
				return $owner;
			}
			if ( $try > 0 ) {
				break;
			}
			wp_cache_delete( $name, 'options' );
			$held = json_decode( (string) get_option( $name, '' ), true );
			if ( is_array( $held ) && isset( $held['expires'] ) && (int) $held['expires'] >= Clock::now() - 10 ) {
				return '';
			}
			delete_option( $name );
		}
		return '';
	}

	/**
	 * Releases the migrate lock.
	 *
	 * @return void
	 */
	private static function release_lock(): void {
		delete_option( Options::LOCK_PREFIX . self::LOCK_NAME );
	}
}
