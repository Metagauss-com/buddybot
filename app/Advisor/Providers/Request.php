<?php
/**
 * Normalised provider request (SRS 05 section 1).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One request. Pure value object: no I/O.
 */
final class Request {

	/**
	 * Job id or uuid; matches batch results.
	 *
	 * @var string
	 */
	public string $custom_id = '';

	/**
	 * Stage: digest|voice|plan|generate|section|outline|verify|refine.
	 *
	 * @var string
	 */
	public string $stage = '';

	/**
	 * Tier (Tiers::ALL).
	 *
	 * @var string
	 */
	public string $tier = Tiers::ANALYSIS;

	/**
	 * Stable instructions (cacheable prefix).
	 *
	 * @var string
	 */
	public string $system = '';

	/**
	 * Stable data blocks after system.
	 *
	 * @var array
	 */
	public array $prefix_blocks = array();

	/**
	 * Variable blocks: array( array( 'label' => ..., 'text' => ..., 'untrusted' => true ) ).
	 *
	 * @var array
	 */
	public array $user_blocks = array();

	/**
	 * Provider-safe JSON schema.
	 *
	 * @var array
	 */
	public array $json_schema = array();

	/**
	 * Schema name.
	 *
	 * @var string
	 */
	public string $schema_name = '';

	/**
	 * Max output tokens.
	 *
	 * @var int
	 */
	public int $max_output_tokens = 1000;

	/**
	 * Temperature.
	 *
	 * @var float
	 */
	public float $temperature = 0.2;

	/**
	 * Timeout in seconds (runner sets it from call_budget_s, JOB-120).
	 *
	 * @var int
	 */
	public int $timeout = 110;

	/**
	 * Run id.
	 *
	 * @var int
	 */
	public int $run_id = 0;

	/**
	 * Job id (0 = none, e.g. test calls).
	 *
	 * @var int
	 */
	public int $job_id = 0;

	/**
	 * Admin override only; pipeline code never sets this.
	 *
	 * @var string|null
	 */
	public ?string $model_override = null;

	/**
	 * Cache the prefix.
	 *
	 * @var bool
	 */
	public bool $cache_prefix = true;

	/**
	 * Caller-set purpose kind: repair|regenerate|test or '' (ledger purpose map).
	 *
	 * @var string
	 */
	public string $purpose_kind = '';

	/**
	 * Job attempt (ledger (job_id, attempt) uniqueness, PIP-023).
	 *
	 * @var int
	 */
	public int $attempt = 1;

	/**
	 * Run state the budget guard reads: downgraded (bool, runs.stats_json.downgraded), trigger_type, profile.
	 * Set by the runner (WP-12); never sent to a provider.
	 *
	 * @var array
	 */
	public array $run_state = array();

	/**
	 * Pure validation.
	 *
	 * @return \WP_Error|null
	 */
	public function validate(): ?\WP_Error {
		if ( ! in_array( $this->tier, Tiers::ALL, true ) ) {
			return Errors::make( Errors::BAD_REQUEST, '', array( 'raw_code' => 'bad_tier' ) );
		}
		if ( $this->max_output_tokens <= 0 ) {
			return Errors::make( Errors::BAD_REQUEST, '', array( 'raw_code' => 'bad_max_output_tokens' ) );
		}
		if ( array() !== $this->json_schema && '' === $this->schema_name ) {
			return Errors::make( Errors::BAD_REQUEST, '', array( 'raw_code' => 'missing_schema_name' ) );
		}
		return null;
	}

	/**
	 * Total characters of system, prefix and user blocks (token heuristic input).
	 *
	 * @return int
	 */
	public function chars(): int {
		$n = strlen( $this->system );
		foreach ( array_merge( $this->prefix_blocks, $this->user_blocks ) as $block ) {
			if ( is_array( $block ) && isset( $block['text'] ) && is_scalar( $block['text'] ) ) {
				$n += strlen( (string) $block['text'] );
			} elseif ( is_string( $block ) ) {
				$n += strlen( $block );
			}
		}
		return $n;
	}

	/**
	 * Builds a request from an array of public field values (unknown keys ignored).
	 *
	 * @param array $a Values.
	 * @return self
	 */
	public static function from_array( array $a ): self {
		$r = new self();
		foreach ( get_object_vars( $r ) as $k => $v ) {
			if ( ! array_key_exists( $k, $a ) ) {
				continue;
			}
			if ( 'model_override' === $k ) {
				$r->model_override = null === $a[ $k ] ? null : (string) $a[ $k ];
			} elseif ( is_int( $v ) ) {
				$r->$k = (int) $a[ $k ];
			} elseif ( is_float( $v ) ) {
				$r->$k = (float) $a[ $k ];
			} elseif ( is_bool( $v ) ) {
				$r->$k = (bool) $a[ $k ];
			} elseif ( is_array( $v ) ) {
				$r->$k = (array) $a[ $k ];
			} else {
				$r->$k = (string) $a[ $k ];
			}
		}
		return $r;
	}

	/**
	 * Array form.
	 *
	 * @return array
	 */
	public function to_array(): array {
		return get_object_vars( $this );
	}
}
