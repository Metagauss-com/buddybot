<?php
/**
 * Stage ids, versions, schemas and token budgets (SRS 06 PIP-005, 2.5; DAT-032).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

use BuddyBot\Advisor\Jobs\Exec_Mode;
use BuddyBot\Advisor\Jobs\HostProfile;
use BuddyBot\Advisor\Providers\Tiers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Job stage ids are the JobRepository ids (`digest`, `profile`); the provider request stage of
 * `profile` is `voice` (A-13a-3). A version bump changes input_hash and re-runs only that stage.
 */
final class Stage_Registry {

	public const DIGEST  = 'digest';
	public const PROFILE = 'profile';
	public const PLAN    = 'plan';
	public const EDIT    = 'generate';
	public const OUTLINE = 'outline';
	public const SECTION = 'section';
	public const VERIFY  = 'verify';

	public const STAGES = array(
		'digest'   => array(
			'schema'         => 'bbai_digest_v1',
			'schema_version' => 1,
			'prompt_id'      => 'digest.v1',
			'prompt_version' => 1,
			'request_stage'  => 'digest',
		),
		'profile'  => array(
			'schema'         => 'bbai_voice_v1',
			'schema_version' => 1,
			'prompt_id'      => 'voice.v1',
			'prompt_version' => 1,
			'request_stage'  => 'voice',
		),
		'plan'     => array(
			'schema'         => 'bbai_plan_v1',
			'schema_version' => 1,
			'prompt_id'      => 'plan.v1',
			'prompt_version' => 1,
			'request_stage'  => 'plan',
		),
		'generate' => array(
			'schema'         => 'bbai_edit_v1',
			'schema_version' => 1,
			'prompt_id'      => 'edit.v1',
			'prompt_version' => 1,
			'request_stage'  => 'generate',
			'budget'         => 'edit',
			'temperature'    => 0.2,
		),
		'outline'  => array(
			'schema'         => 'bbai_outline_v1',
			'schema_version' => 1,
			'prompt_id'      => 'outline.v1',
			'prompt_version' => 1,
			'request_stage'  => 'outline',
			'budget'         => 'outline',
			'temperature'    => 0.5,
		),
		'section'  => array(
			'schema'         => 'bbai_section_v1',
			'schema_version' => 1,
			'prompt_id'      => 'section.v1',
			'prompt_version' => 1,
			'request_stage'  => 'section',
			'budget'         => 'section',
			'temperature'    => 0.6,
		),
		'verify'   => array(
			'schema'         => 'bbai_verify_v1',
			'schema_version' => 1,
			'prompt_id'      => 'verify.v1',
			'prompt_version' => 1,
			'request_stage'  => 'verify',
			'budget'         => 'verify',
			'temperature'    => 0.2,
		),
	);

	/**
	 * SRS 06 2.5 defaults (request stage => row).
	 */
	public const BUDGETS = array(
		'digest'  => array(
			'input_target'      => 1500,
			'input_cap'         => 3000,
			'max_output_tokens' => 700,
			'truncation'        => 'shrink_summary',
		),
		'voice'   => array(
			'input_target'      => 12000,
			'input_cap'         => 20000,
			'max_output_tokens' => 1800,
			'truncation'        => 'shrink_terms',
		),
		'plan'    => array(
			'input_target'      => 6000,
			'input_cap'         => 24000,
			'max_output_tokens' => 7000,
			'truncation'        => 'halve_candidates',
		),
		'edit'    => array(
			'input_target'      => 4500,
			'input_cap'         => 14000,
			'max_output_tokens' => 4000,
			'truncation'        => 'reduce_ops',
		),
		'outline' => array(
			'input_target'      => 3000,
			'input_cap'         => 7000,
			'max_output_tokens' => 3000,
			'truncation'        => 'cap_sections',
		),
		'section' => array(
			'input_target'      => 3500,
			'input_cap'         => 8000,
			'max_output_tokens' => 2500,
			'truncation'        => 'halve_words',
		),
		'verify'  => array(
			'input_target'      => 6000,
			'input_cap'         => 14000,
			'max_output_tokens' => 1500,
			'truncation'        => 'drop_detail',
		),
	);

	public const DIGEST_TRUNCATION_TOKENS = 1000;

	/**
	 * Parsed schemas by name.
	 *
	 * @var array<string,array>
	 */
	private static array $schemas = array();

	/**
	 * Exec mode (throughput math of WP-12), or null.
	 *
	 * @var Exec_Mode|null
	 */
	private ?Exec_Mode $exec;

	/**
	 * Host profile (slice time budget cap), or null.
	 *
	 * @var HostProfile|null
	 */
	private ?HostProfile $host;

	/**
	 * Constructor.
	 *
	 * @param Exec_Mode|null   $exec Exec mode for expected_seconds().
	 * @param HostProfile|null $host Host profile; caps expected_seconds below one slice.
	 */
	public function __construct( ?Exec_Mode $exec = null, ?HostProfile $host = null ) {
		$this->exec = $exec;
		$this->host = $host;
	}

	/**
	 * Row of a job stage.
	 *
	 * @param string $stage Job stage.
	 * @return array
	 */
	public static function get( string $stage ): array {
		return self::STAGES[ $stage ] ?? array();
	}

	/**
	 * Provider tier of a job stage.
	 *
	 * @param string $stage Job stage.
	 * @return string
	 */
	public static function tier( string $stage ): string {
		return Tiers::for_stage( (string) ( self::STAGES[ $stage ]['request_stage'] ?? $stage ) );
	}

	/**
	 * Digest version stored in digests.digest_version (DAT-032).
	 *
	 * @return string
	 */
	public static function digest_version(): string {
		return self::STAGES['digest']['prompt_version'] . '.' . self::STAGES['digest']['schema_version'];
	}

	/**
	 * Budgets through filter bbai_stage_budgets (invalid values fall back per key).
	 *
	 * @return array
	 */
	public static function budgets(): array {
		$f   = apply_filters( 'bbai_stage_budgets', self::BUDGETS );
		$out = self::BUDGETS;
		if ( ! is_array( $f ) ) {
			return $out;
		}
		foreach ( $out as $stage => $row ) {
			foreach ( $row as $key => $default ) {
				$v = $f[ $stage ][ $key ] ?? null;
				if ( is_int( $default ) && is_numeric( $v ) && (int) $v > 0 ) {
					$out[ $stage ][ $key ] = (int) $v;
				} elseif ( is_string( $default ) && is_string( $v ) && '' !== $v ) {
					$out[ $stage ][ $key ] = $v;
				}
			}
		}
		return $out;
	}

	/**
	 * Budget row of a request stage.
	 *
	 * @param string $request_stage Request stage (digest, voice, ...).
	 * @return array
	 */
	public static function budget( string $request_stage ): array {
		return self::budgets()[ $request_stage ] ?? array();
	}

	/**
	 * Budget key of a registry stage (`generate` uses the `edit` row).
	 *
	 * @param string $stage Registry stage.
	 * @return string
	 */
	public static function budget_key( string $stage ): string {
		return (string) ( self::STAGES[ $stage ]['budget'] ?? self::STAGES[ $stage ]['request_stage'] ?? $stage );
	}

	/**
	 * JSON schema of a job stage (Schemas/<name>.v<N>.json).
	 *
	 * @param string $stage Job stage.
	 * @return array
	 */
	public static function schema( string $stage ): array {
		$row = self::get( $stage );
		if ( array() === $row ) {
			return array();
		}
		$key = $row['schema'] . '.v' . $row['schema_version'];
		if ( ! isset( self::$schemas[ $key ] ) ) {
			$file                  = __DIR__ . '/Schemas/' . $key . '.json';
			$raw                   = is_readable( $file ) ? file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- module-local schema file, never a URL
			$json                  = json_decode( (string) $raw, true );
			self::$schemas[ $key ] = is_array( $json ) ? $json : array();
		}
		return self::$schemas[ $key ];
	}

	/**
	 * Predicted seconds for one call of a job stage (WP-12 Exec_Mode throughput, plus input size).
	 *
	 * @param string $stage        Job stage.
	 * @param int    $input_tokens Estimated input tokens.
	 * @param string $provider     Provider id ('' = unknown).
	 * @param string $model        Model id ('' = unknown).
	 * @return int
	 */
	public function expected_seconds( string $stage, int $input_tokens, string $provider = '', string $model = '' ): int {
		$b   = self::budget( self::budget_key( $stage ) );
		$out = (int) ( $b['max_output_tokens'] ?? 1000 );
		$s   = null === $this->exec ? (int) ceil( 3 + $out / 60 ) : $this->exec->expected_seconds( $provider, $model, $out );
		$s   = max( 1, $s + intdiv( max( 0, $input_tokens ), 4000 ) );
		// The runner skips a job whose expected time exceeds the slice; cap it so a model call
		// always fits one slice (the call itself is bounded by the provider timeout).
		return null === $this->host ? $s : min( $s, max( 1, (int) floor( $this->host->time_budget() ) - 1 ) );
	}
}
