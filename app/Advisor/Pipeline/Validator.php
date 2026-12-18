<?php
/**
 * Validation pipeline for every stage (SRS 06 2.3, PIP-020..024).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

use BuddyBot\Advisor\Providers\Errors;
use BuddyBot\Advisor\Providers\Result;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Order: finish reason (truncated -> truncation rule, refusal/filtered -> fail, no retry); JSON
 * present; Schema_Validator; stage semantic check; sanitise (wp_strip_all_tags on every string;
 * 13a stages have no HTML fields). Context keys: `repaired` (a repair was already sent: a new
 * failure is final), `truncation_retried`, plus whatever the semantic callable reads.
 */
final class Validator {

	public const FAILED_CODE = 'dpwap_ai_validation_failed';

	/**
	 * Semantic checks: stage => fn( array $data, array $ctx ): array{data:array,errors:array}.
	 *
	 * @var array<string,callable>
	 */
	private array $semantic = array();

	/**
	 * Registers a stage semantic check.
	 *
	 * @param string   $stage Job stage.
	 * @param callable $check Check.
	 * @return void
	 */
	public function register_semantic( string $stage, callable $check ): void {
		$this->semantic[ $stage ] = $check;
	}

	/**
	 * Verdict for one provider answer.
	 *
	 * @param string $stage  Job stage (digest, profile).
	 * @param mixed  $result Result|\WP_Error.
	 * @param array  $ctx    Context.
	 * @return Validation_Outcome
	 */
	public function check( string $stage, $result, array $ctx = array() ): Validation_Outcome {
		$repaired = ! empty( $ctx['repaired'] );
		if ( $result instanceof \WP_Error ) {
			$code = (string) $result->get_error_code();
			if ( Errors::TRUNCATED === $code ) {
				return empty( $ctx['truncation_retried'] ) ? Validation_Outcome::truncation_retry() : Validation_Outcome::fail( Errors::TRUNCATED );
			}
			if ( Errors::REFUSAL === $code || Errors::FILTERED === $code ) {
				return Validation_Outcome::fail( $code );
			}
			if ( Errors::JSON_INVALID === $code ) {
				return $this->invalid( array( self::error( '$', 'json', '' ) ), $repaired );
			}
			return Validation_Outcome::transient( $result );
		}
		if ( ! $result instanceof Result ) {
			return Validation_Outcome::fail( Errors::INTERNAL );
		}
		if ( 'truncated' === $result->finish_reason ) {
			return empty( $ctx['truncation_retried'] ) ? Validation_Outcome::truncation_retry() : Validation_Outcome::fail( Errors::TRUNCATED );
		}
		if ( in_array( $result->finish_reason, array( 'refusal', 'filtered' ), true ) ) {
			return Validation_Outcome::fail( 'refusal' === $result->finish_reason ? Errors::REFUSAL : Errors::FILTERED );
		}
		if ( ! is_array( $result->json ) ) {
			return $this->invalid( array( self::error( '$', 'json', '' ) ), $repaired );
		}
		$v = Schema_Validator::validate( Stage_Registry::schema( $stage ), $result->json );
		if ( ! $v['ok'] ) {
			return $this->invalid( $v['errors'], $repaired );
		}
		$data = (array) $v['data'];
		if ( isset( $this->semantic[ $stage ] ) ) {
			$sem    = (array) call_user_func( $this->semantic[ $stage ], $data, $ctx );
			$data   = isset( $sem['data'] ) && is_array( $sem['data'] ) ? $sem['data'] : $data;
			$errors = isset( $sem['errors'] ) && is_array( $sem['errors'] ) ? $sem['errors'] : array();
			if ( array() !== $errors ) {
				return $this->invalid( $errors, $repaired );
			}
		}
		return Validation_Outcome::accept( self::sanitise( $data ) );
	}

	/**
	 * Repair once, then fail.
	 *
	 * @param array $errors   Errors.
	 * @param bool  $repaired A repair was already sent.
	 * @return Validation_Outcome
	 */
	private function invalid( array $errors, bool $repaired ): Validation_Outcome {
		return $repaired ? Validation_Outcome::fail( self::FAILED_CODE, $errors ) : Validation_Outcome::repair( $errors );
	}

	/**
	 * Error row.
	 *
	 * @param string $path  Path.
	 * @param string $rule  Rule.
	 * @param string $value Offending value.
	 * @return array
	 */
	public static function error( string $path, string $rule, string $value ): array {
		return array(
			'path'  => $path,
			'rule'  => $rule,
			'value' => mb_substr( $value, 0, 80 ),
		);
	}

	/**
	 * Strips tags from every string (plain-text fields).
	 *
	 * @param mixed $v Value.
	 * @return mixed
	 */
	public static function sanitise( $v ) {
		if ( is_string( $v ) ) {
			return trim( wp_strip_all_tags( $v ) );
		}
		if ( is_array( $v ) ) {
			foreach ( $v as $k => $item ) {
				$v[ $k ] = self::sanitise( $item );
			}
		}
		return $v;
	}
}
