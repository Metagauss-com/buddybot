<?php
/**
 * Verdict of the validation pipeline (SRS 06 2.3).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Immutable; built through the named constructors.
 */
final class Validation_Outcome {

	public const ACCEPT           = 'accept';
	public const REPAIR           = 'repair';
	public const TRUNCATION_RETRY = 'truncation_retry';
	public const FAIL             = 'fail';
	public const TRANSIENT        = 'transient';

	/**
	 * Kind.
	 *
	 * @var string
	 */
	private string $kind;

	/**
	 * Accepted data.
	 *
	 * @var array
	 */
	private array $data;

	/**
	 * Errors {path, rule, value}.
	 *
	 * @var array
	 */
	private array $errors;

	/**
	 * Failure code.
	 *
	 * @var string
	 */
	private string $code;

	/**
	 * Transient provider error.
	 *
	 * @var \WP_Error|null
	 */
	private ?\WP_Error $error;

	/**
	 * Constructor.
	 *
	 * @param string         $kind   Kind.
	 * @param array          $data   Data.
	 * @param array          $errors Errors.
	 * @param string         $code   Code.
	 * @param \WP_Error|null $error  Error.
	 */
	private function __construct( string $kind, array $data, array $errors, string $code, ?\WP_Error $error ) {
		$this->kind   = $kind;
		$this->data   = $data;
		$this->errors = $errors;
		$this->code   = $code;
		$this->error  = $error;
	}

	/**
	 * Valid output.
	 *
	 * @param array $data Normalised, sanitised data.
	 * @return self
	 */
	public static function accept( array $data ): self {
		return new self( self::ACCEPT, $data, array(), '', null );
	}

	/**
	 * One repair call is due.
	 *
	 * @param array $errors Errors.
	 * @return self
	 */
	public static function repair( array $errors ): self {
		return new self( self::REPAIR, array(), $errors, 'validation_failed', null );
	}

	/**
	 * One shrink retry is due (PIP-022).
	 *
	 * @return self
	 */
	public static function truncation_retry(): self {
		return new self( self::TRUNCATION_RETRY, array(), array(), 'truncated', null );
	}

	/**
	 * Final failure.
	 *
	 * @param string $code   Code.
	 * @param array  $errors Errors.
	 * @return self
	 */
	public static function fail( string $code, array $errors = array() ): self {
		return new self( self::FAIL, array(), $errors, $code, null );
	}

	/**
	 * Provider error handed to the runner unchanged.
	 *
	 * @param \WP_Error $e Error.
	 * @return self
	 */
	public static function transient( \WP_Error $e ): self {
		return new self( self::TRANSIENT, array(), array(), (string) $e->get_error_code(), $e );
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
	 * Data.
	 *
	 * @return array
	 */
	public function data(): array {
		return $this->data;
	}

	/**
	 * Errors.
	 *
	 * @return array
	 */
	public function errors(): array {
		return $this->errors;
	}

	/**
	 * Code.
	 *
	 * @return string
	 */
	public function code(): string {
		return $this->code;
	}

	/**
	 * Transient error.
	 *
	 * @return \WP_Error|null
	 */
	public function error(): ?\WP_Error {
		return $this->error;
	}

	/**
	 * Array view.
	 *
	 * @return array
	 */
	public function to_array(): array {
		return array(
			'kind'   => $this->kind,
			'data'   => $this->data,
			'errors' => $this->errors,
			'code'   => $this->code,
		);
	}
}
