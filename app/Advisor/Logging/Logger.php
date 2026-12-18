<?php
/**
 * Tiered, redacted, buffered logger (SRS 10 LOG-001..041).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Logging;

use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\LogRepository;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\ErrorCatalogue;
use BuddyBot\Advisor\Support\Redactor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The module logger. Never throws, never emits a PHP warning (LOG-021).
 */
final class Logger implements \BuddyBot\Advisor\Contracts\Logger {

	public const MAX_LINES_PER_REQUEST = 200;
	public const MAX_CONTEXT_BYTES     = 8192;
	public const STORED_LEVELS         = array( 'error', 'warning', 'info' );
	public const DEFAULT_LEVEL         = 'warning';

	private const ALIASES = array(
		'emergency' => 'error',
		'alert'     => 'error',
		'critical'  => 'error',
		'notice'    => 'info',
	);

	/**
	 * Request id shared by every logger instance of this request.
	 *
	 * @var string
	 */
	private static string $request_id = '';

	/**
	 * Redactor.
	 *
	 * @var Redactor
	 */
	private Redactor $redactor;

	/**
	 * Sinks.
	 *
	 * @var Sink[]
	 */
	private array $sinks;

	/**
	 * Debug window.
	 *
	 * @var DebugWindow
	 */
	private DebugWindow $debug;

	/**
	 * Clock returning a unix timestamp.
	 *
	 * @var callable
	 */
	private $now;

	/**
	 * Cached threshold (level number) or null.
	 *
	 * @var int|null
	 */
	private ?int $threshold = null;

	/**
	 * Debug window end the cached threshold relies on (0 = none).
	 *
	 * @var int
	 */
	private int $threshold_until = 0;

	/**
	 * Buffered records.
	 *
	 * @var array[]
	 */
	private array $buffer = array();

	/**
	 * Lines accepted this request.
	 *
	 * @var int
	 */
	private int $lines = 0;

	/**
	 * Whether the per-request cap line was written.
	 *
	 * @var bool
	 */
	private bool $capped = false;

	/**
	 * Constructor; hooks flush() on shutdown priority 99.
	 *
	 * @param Redactor      $redactor Redactor.
	 * @param Sink[]        $sinks    Sinks.
	 * @param DebugWindow   $debug    Debug window.
	 * @param callable|null $now      Returns a unix timestamp (tests).
	 */
	public function __construct( Redactor $redactor, array $sinks, DebugWindow $debug, ?callable $now = null ) {
		$this->redactor = $redactor;
		$this->sinks    = array_values(
			array_filter(
				$sinks,
				static function ( $s ) {
					return $s instanceof Sink;
				}
			)
		);
		$this->debug    = $debug;
		$this->now      = null === $now ? array( Clock::class, 'now' ) : $now;
		add_action( 'shutdown', array( $this, 'flush' ), 99 );
	}

	/**
	 * Random 8 hex per request (LOG-002).
	 *
	 * @return string
	 */
	public function request_id(): string {
		if ( '' === self::$request_id ) {
			try {
				self::$request_id = bin2hex( random_bytes( 4 ) );
			} catch ( \Throwable $e ) {
				self::$request_id = substr( md5( uniqid( '', true ) ), 0, 8 );
			}
		}
		return self::$request_id;
	}

	/**
	 * Logs an error.
	 *
	 * @param string|\Stringable $message Message.
	 * @param array              $context Context.
	 * @return void
	 */
	public function error( $message, array $context = array() ): void {
		$this->log( 'error', $message, $context );
	}

	/**
	 * Logs a warning.
	 *
	 * @param string|\Stringable $message Message.
	 * @param array              $context Context.
	 * @return void
	 */
	public function warning( $message, array $context = array() ): void {
		$this->log( 'warning', $message, $context );
	}

	/**
	 * Logs an info line.
	 *
	 * @param string|\Stringable $message Message.
	 * @param array              $context Context.
	 * @return void
	 */
	public function info( $message, array $context = array() ): void {
		$this->log( 'info', $message, $context );
	}

	/**
	 * Logs a debug line.
	 *
	 * @param string|\Stringable $message Message.
	 * @param array              $context Context.
	 * @return void
	 */
	public function debug( $message, array $context = array() ): void {
		$this->log( 'debug', $message, $context );
	}

	/**
	 * Logs at a PSR-3 level.
	 *
	 * @param string             $level   Level.
	 * @param string|\Stringable $message Message.
	 * @param array              $context Context.
	 * @return void
	 */
	public function log( $level, $message, array $context = array() ): void {
		try {
			$level = self::normalize( (string) $level );
			if ( ! $this->is_enabled( $level ) ) {
				return;
			}
			$this->accept( $level, $message, $context );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Writes an info line whatever the threshold (debug window audit lines, clear event).
	 *
	 * @param string $message Message.
	 * @param array  $context Context.
	 * @return void
	 */
	public function audit( string $message, array $context = array() ): void {
		try {
			$this->accept( 'info', $message, $context );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Whether a level is written in this request.
	 *
	 * @param string $level Level.
	 * @return bool
	 */
	public function is_enabled( string $level ): bool {
		$level = self::normalize( $level );
		if ( ! isset( LogRepository::LEVELS[ $level ] ) ) {
			return false;
		}
		return LogRepository::LEVELS[ $level ] >= $this->threshold();
	}

	/**
	 * Forgets the cached threshold (debug window started or stopped).
	 *
	 * @return void
	 */
	public function reset_threshold(): void {
		$this->threshold       = null;
		$this->threshold_until = 0;
	}

	/**
	 * Writes the buffer through every sink, then fires bbai_log_written per record (LOG-023).
	 *
	 * @return void
	 */
	public function flush(): void {
		if ( array() === $this->buffer ) {
			return;
		}
		$records      = $this->buffer;
		$this->buffer = array();
		foreach ( $this->sinks as $sink ) {
			try {
				$sink->write( $records );
			} catch ( \Throwable $e ) {
				Failures::record( get_class( $sink ) );
			}
		}
		foreach ( $records as $record ) {
			try {
				do_action( 'bbai_log_written', $record );
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
	}

	/**
	 * Lines accepted this request.
	 *
	 * @internal tests.
	 * @return int
	 */
	public function lines_this_request(): int {
		return $this->lines;
	}

	/**
	 * Applies the cap, builds the record, buffers it and flushes on error.
	 *
	 * @param string             $level   Normalized level.
	 * @param string|\Stringable $message Message.
	 * @param array              $context Context.
	 * @return void
	 */
	private function accept( string $level, $message, array $context ): void {
		if ( $this->lines >= self::MAX_LINES_PER_REQUEST ) {
			if ( ! $this->capped ) {
				$this->capped   = true;
				$this->buffer[] = $this->record(
					'warning',
					'log volume exceeded',
					array(
						'code'    => 'AI-SYS-008',
						'channel' => 'runner',
					)
				);
			}
			if ( 'debug' === $level || 'info' === $level ) {
				return;
			}
		}
		++$this->lines;
		$this->buffer[] = $this->record( $level, $message, $context );
		if ( 'error' === $level ) {
			$this->flush();
		}
	}

	/**
	 * Builds one redacted record.
	 *
	 * @param string             $level   Level.
	 * @param string|\Stringable $message Message.
	 * @param array              $context Context.
	 * @return array
	 */
	private function record( string $level, $message, array $context ): array {
		$message = self::interpolate( is_string( $message ) ? $message : (string) $message, $context );
		$rctx    = '';
		if ( isset( $context['redact_context'] ) && 'gsc_query' === $context['redact_context'] ) {
			$rctx = 'gsc_query';
		}
		unset( $context['redact_context'], $context['request_id'] );

		$channel = isset( $context['channel'] ) ? (string) $context['channel'] : 'runner';
		if ( ! in_array( $channel, LogRepository::CHANNELS, true ) ) {
			$context['original_channel'] = $channel;
			$channel                     = 'runner';
		}
		$code = isset( $context['code'] ) && is_scalar( $context['code'] ) ? (string) $context['code'] : '';
		if ( ( 'warning' === $level || 'error' === $level ) && ! self::known_code( $code ) ) {
			if ( '' !== $code ) {
				$context['original_code'] = $code;
			}
			$code = ErrorCatalogue::UNKNOWN;
		}
		$run_id = isset( $context['run_id'] ) && is_numeric( $context['run_id'] ) ? max( 0, (int) $context['run_id'] ) : 0;
		$job_id = isset( $context['job_id'] ) && is_numeric( $context['job_id'] ) ? max( 0, (int) $context['job_id'] ) : 0;
		unset( $context['channel'], $context['code'], $context['run_id'], $context['job_id'] );

		if ( isset( $context['exception'] ) && $context['exception'] instanceof \Throwable ) {
			$e                    = $context['exception'];
			$file                 = (string) $e->getFile();
			$context['exception'] = array(
				'class'   => get_class( $e ),
				'message' => $this->redactor->redact_throwable( $e ),
				'file'    => defined( 'ABSPATH' ) && 0 === strpos( $file, ABSPATH ) ? substr( $file, strlen( ABSPATH ) ) : basename( $file ),
				'line'    => (int) $e->getLine(),
			);
		}

		$context = TextKeys::strip( $context ); // D-120: no prompt or post text is ever stored.
		$message = $this->redactor->redact_string( $message, $level, $rctx );
		$context = $this->redactor->redact( $context, $level, $rctx );
		$context = is_array( $context ) ? $context : array();
		$json    = wp_json_encode( $context );
		if ( false === $json ) {
			$context = array( '_unencodable' => true );
		} elseif ( strlen( $json ) > self::MAX_CONTEXT_BYTES ) {
			$context = array(
				'_truncated' => true,
				'_bytes'     => strlen( $json ),
				'_head'      => substr( $json, 0, 4000 ),
			);
		}

		return array(
			'created_gmt' => gmdate( 'Y-m-d H:i:s', (int) call_user_func( $this->now ) ),
			'level'       => LogRepository::LEVELS[ $level ],
			'channel'     => $channel,
			'code'        => $code,
			'message'     => $message,
			'context'     => array() === $context ? null : $context,
			'run_id'      => $run_id,
			'job_id'      => $job_id,
			'request_id'  => $this->request_id(),
		);
	}

	/**
	 * Threshold level number: debug while the window is active, else the stored level (read once per request).
	 *
	 * @return int
	 */
	private function threshold(): int {
		$now = (int) call_user_func( $this->now );
		if ( null !== $this->threshold && ( 0 === $this->threshold_until || $now < $this->threshold_until ) ) {
			return $this->threshold;
		}
		if ( $this->debug::active() ) {
			$this->threshold       = LogRepository::LEVELS['debug'];
			$this->threshold_until = $this->debug::until();
			return $this->threshold;
		}
		$stored                = get_option( Options::LOG_LEVEL, self::DEFAULT_LEVEL );
		$stored                = in_array( $stored, self::STORED_LEVELS, true ) ? $stored : self::DEFAULT_LEVEL;
		$this->threshold       = LogRepository::LEVELS[ $stored ];
		$this->threshold_until = 0;
		return $this->threshold;
	}

	/**
	 * PSR-3 level aliases; unknown levels become error.
	 *
	 * @param string $level Level.
	 * @return string
	 */
	private static function normalize( string $level ): string {
		$level = strtolower( $level );
		if ( isset( self::ALIASES[ $level ] ) ) {
			return self::ALIASES[ $level ];
		}
		return in_array( $level, array( 'debug', 'info', 'warning', 'error' ), true ) ? $level : 'error';
	}

	/**
	 * Catalogue code or mapped internal/REST code.
	 *
	 * @param string $code Code.
	 * @return bool
	 */
	private static function known_code( string $code ): bool {
		if ( '' === $code ) {
			return false;
		}
		return ErrorCatalogue::is_catalogue_code( $code ) ? ErrorCatalogue::exists( $code ) : ErrorCatalogue::is_mapped( $code );
	}

	/**
	 * PSR-3 section 1.2 interpolation: scalars, null and objects with __toString.
	 *
	 * @param string $message Message.
	 * @param array  $context Context.
	 * @return string
	 */
	private static function interpolate( string $message, array $context ): string {
		if ( false === strpos( $message, '{' ) ) {
			return $message;
		}
		$replace = array();
		foreach ( $context as $key => $val ) {
			if ( 'exception' === $key ) {
				continue;
			}
			if ( null === $val || is_scalar( $val ) ) {
				$replace[ '{' . $key . '}' ] = is_bool( $val ) ? ( $val ? 'true' : 'false' ) : (string) $val;
			} elseif ( is_object( $val ) && method_exists( $val, '__toString' ) ) {
				$replace[ '{' . $key . '}' ] = (string) $val;
			}
		}
		return strtr( $message, $replace );
	}
}
