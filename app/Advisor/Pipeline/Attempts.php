<?php
/**
 * Repair / truncation bookkeeping on the job row (SRS 06 PIP-021..024; A-13a-5).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One provider call per step: a repair or truncation retry is stashed in
 * jobs.output_json = {pending: {next, errors}, used: [..]} and runs on the next step of the job.
 */
final class Attempts {

	public const MAX = 3;

	/**
	 * Pending state of a job.
	 *
	 * @param array $job Job row.
	 * @return array{next:string,errors:array,used:string[]}
	 */
	public static function state( array $job ): array {
		$out = is_array( $job['output_json'] ?? null ) ? $job['output_json'] : array();
		$p   = is_array( $out['pending'] ?? null ) ? $out['pending'] : array();
		$n   = (string) ( $p['next'] ?? '' );
		return array(
			'next'   => in_array( $n, array( 'repair', 'truncation_retry' ), true ) ? $n : '',
			'errors' => is_array( $p['errors'] ?? null ) ? $p['errors'] : array(),
			'used'   => is_array( $out['used'] ?? null ) ? array_values( array_map( 'strval', $out['used'] ) ) : array(),
		);
	}

	/**
	 * Actions used after the call of this step.
	 *
	 * @param array $state State.
	 * @return string[]
	 */
	public static function used_after( array $state ): array {
		$used = $state['used'];
		if ( '' !== $state['next'] ) {
			$used[] = $state['next'];
		}
		return $used;
	}

	/**
	 * Validator context flags.
	 *
	 * @param string[] $used Used actions.
	 * @return array
	 */
	public static function flags( array $used ): array {
		return array(
			'repaired'           => in_array( 'repair', $used, true ),
			'truncation_retried' => in_array( 'truncation_retry', $used, true ),
		);
	}

	/**
	 * Output to stash for the next step.
	 *
	 * @param string   $next   repair|truncation_retry.
	 * @param array    $errors Errors.
	 * @param string[] $used   Used actions.
	 * @return array
	 */
	public static function stash( string $next, array $errors, array $used ): array {
		return array(
			'pending' => array(
				'next'   => $next,
				'errors' => array_slice( $errors, 0, 10 ),
			),
			'used'    => $used,
		);
	}
}
