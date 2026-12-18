<?php
/**
 * Outcome of one handled job (SRS 08 JOB-100; A-12-5).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Jobs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Immutable; built only through the named constructors.
 */
final class Step_Result {

	public const SUCCEEDED      = 'succeeded';
	public const RETRY          = 'retry';
	public const FAILED         = 'failed';
	public const SKIPPED        = 'skipped';
	public const SPAWN          = 'spawn';
	public const AWAITING_BATCH = 'awaiting_batch';
	public const ERROR          = 'error';

	/**
	 * Kind.
	 *
	 * @var string
	 */
	private string $kind;

	/**
	 * Fields.
	 *
	 * @var array
	 */
	private array $f;

	/**
	 * Constructor.
	 *
	 * @param string $kind Kind.
	 * @param array  $f    Fields.
	 */
	private function __construct( string $kind, array $f ) {
		$this->kind = $kind;
		$this->f    = $f + array(
			'output'     => array(),
			'usage'      => array(),
			'delay_hint' => 0,
			'code'       => '',
			'message'    => '',
			'response'   => array(),
			'stage'      => '',
			'items'      => array(),
			'batch_ref'  => '',
			'data'       => array(),
		);
	}

	/**
	 * Done.
	 *
	 * @param array $output Output stored in jobs.output_json.
	 * @param array $usage  tokens_in, tokens_out, cost_micros.
	 * @return self
	 */
	public static function succeeded( array $output, array $usage = array() ): self {
		return new self(
			self::SUCCEEDED,
			array(
				'output' => $output,
				'usage'  => $usage,
			)
		);
	}

	/**
	 * Retry later.
	 *
	 * @param int    $delay_hint Seconds (0 = backoff decides).
	 * @param string $code       Error code.
	 * @param array  $response   Response facts (status, retry_after) for the backoff filter.
	 * @return self
	 */
	public static function retry( int $delay_hint, string $code, array $response = array() ): self {
		return new self(
			self::RETRY,
			array(
				'delay_hint' => max( 0, $delay_hint ),
				'code'       => $code,
				'response'   => $response,
			)
		);
	}

	/**
	 * Permanent failure of this job (siblings continue, JOB-105).
	 *
	 * @param string $code    Code.
	 * @param string $message Message (no secrets, no prompt text).
	 * @return self
	 */
	public static function failed( string $code, string $message ): self {
		return new self(
			self::FAILED,
			array(
				'code'    => $code,
				'message' => $message,
			)
		);
	}

	/**
	 * Skipped.
	 *
	 * @param string $reason Reason.
	 * @return self
	 */
	public static function skipped( string $reason ): self {
		return new self( self::SKIPPED, array( 'code' => $reason ) );
	}

	/**
	 * Done and new jobs for a stage.
	 *
	 * @param string $stage Stage.
	 * @param array  $items Items for enqueue_many().
	 * @return self
	 */
	public static function spawn( string $stage, array $items ): self {
		return new self(
			self::SPAWN,
			array(
				'stage' => $stage,
				'items' => $items,
			)
		);
	}

	/**
	 * Job waits for a provider batch.
	 *
	 * @param string $batch_ref Batch id.
	 * @return self
	 */
	public static function awaiting_batch( string $batch_ref ): self {
		return new self( self::AWAITING_BATCH, array( 'batch_ref' => $batch_ref ) );
	}

	/**
	 * Provider or handler error; the runner maps the code (rate limit, auth, budget, ...).
	 *
	 * @param \WP_Error $e Error.
	 * @return self
	 */
	public static function error( \WP_Error $e ): self {
		$data = $e->get_error_data();
		return new self(
			self::ERROR,
			array(
				'code'    => (string) $e->get_error_code(),
				'message' => (string) $e->get_error_message(),
				'data'    => is_array( $data ) ? $data : array(),
			)
		);
	}

	/**
	 * Kind.
	 *
	 * @return string
	 */
	public function kind(): string {
		return $this->kind;
	}

	/**
	 * Output.
	 *
	 * @return array
	 */
	public function output(): array {
		return $this->f['output'];
	}

	/**
	 * Usage.
	 *
	 * @return array
	 */
	public function usage(): array {
		return $this->f['usage'];
	}

	/**
	 * Delay hint.
	 *
	 * @return int
	 */
	public function delay_hint(): int {
		return (int) $this->f['delay_hint'];
	}

	/**
	 * Code.
	 *
	 * @return string
	 */
	public function code(): string {
		return (string) $this->f['code'];
	}

	/**
	 * Message.
	 *
	 * @return string
	 */
	public function message(): string {
		return (string) $this->f['message'];
	}

	/**
	 * Response facts.
	 *
	 * @return array
	 */
	public function response(): array {
		return $this->f['response'];
	}

	/**
	 * Spawn stage.
	 *
	 * @return string
	 */
	public function stage(): string {
		return (string) $this->f['stage'];
	}

	/**
	 * Spawn items.
	 *
	 * @return array
	 */
	public function items(): array {
		return $this->f['items'];
	}

	/**
	 * Batch reference.
	 *
	 * @return string
	 */
	public function batch_ref(): string {
		return (string) $this->f['batch_ref'];
	}

	/**
	 * Error data.
	 *
	 * @return array
	 */
	public function data(): array {
		return $this->f['data'];
	}

	/**
	 * Array view.
	 *
	 * @return array
	 */
	public function to_array(): array {
		return array( 'kind' => $this->kind ) + $this->f;
	}
}
