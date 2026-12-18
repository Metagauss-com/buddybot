<?php
/**
 * Catalogue model entry (SRS 05 section 1 and 9.1; A-06-7).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One model. Prices are integer micro-units per 1M tokens; null = unknown.
 */
final class Model_Info {

	/**
	 * Model id.
	 *
	 * @var string
	 */
	public string $id = '';

	/**
	 * Provider id.
	 *
	 * @var string
	 */
	public string $provider = '';

	/**
	 * Label (model name, not translated).
	 *
	 * @var string
	 */
	public string $label = '';

	/**
	 * Tier hint: cheap|low|mid|strong|premium.
	 *
	 * @var string
	 */
	public string $tier_hint = 'mid';

	/**
	 * Input price.
	 *
	 * @var int|null
	 */
	public ?int $price_in_micros = null;

	/**
	 * Output price.
	 *
	 * @var int|null
	 */
	public ?int $price_out_micros = null;

	/**
	 * Cached input price.
	 *
	 * @var int|null
	 */
	public ?int $price_cached_micros = null;

	/**
	 * Cache write (5 min) price.
	 *
	 * @var int|null
	 */
	public ?int $price_cache_write_micros = null;

	/**
	 * Batch input price.
	 *
	 * @var int|null
	 */
	public ?int $price_batch_in_micros = null;

	/**
	 * Batch output price.
	 *
	 * @var int|null
	 */
	public ?int $price_batch_out_micros = null;

	/**
	 * Steps: array( array( 'over_tokens' => int, 'price_in' => int, 'price_out' => int ) ).
	 *
	 * @var array
	 */
	public array $price_steps = array();

	/**
	 * Context tokens.
	 *
	 * @var int
	 */
	public int $context = 0;

	/**
	 * Max output tokens.
	 *
	 * @var int
	 */
	public int $max_output = 0;

	/**
	 * Y-m-d or null.
	 *
	 * @var string|null
	 */
	public ?string $deprecated_after = null;

	/**
	 * Y-m-d or null.
	 *
	 * @var string|null
	 */
	public ?string $retire_not_before = null;

	/**
	 * Native schema support.
	 *
	 * @var bool
	 */
	public bool $supports_schema = false;

	/**
	 * Model rejects temperature.
	 *
	 * @var bool
	 */
	public bool $no_temperature = false;

	/**
	 * Reasoning model (+50% output allowance, AIP-122).
	 *
	 * @var bool
	 */
	public bool $reasoning = false;

	/**
	 * False for synthetic entries (AIP-090).
	 *
	 * @var bool
	 */
	public bool $price_known = true;

	/**
	 * Unit: usd_micros|credit_micros (AIP-152).
	 *
	 * @var string
	 */
	public string $unit = 'usd_micros';

	/**
	 * Offered in the UI.
	 *
	 * @var bool
	 */
	public bool $ui_offered = true;

	private const PRICE_KEYS = array(
		'price_in'             => 'price_in_micros',
		'price_out'            => 'price_out_micros',
		'price_cached_in'      => 'price_cached_micros',
		'price_cache_write_5m' => 'price_cache_write_micros',
		'price_batch_in'       => 'price_batch_in_micros',
		'price_batch_out'      => 'price_batch_out_micros',
	);

	/**
	 * Generation-config field that carries the JSON schema (Gemini; null = adapter default), WP-08.
	 *
	 * @var string|null
	 */
	public ?string $schema_field = null;

	/**
	 * Builds from a catalogue JSON row.
	 *
	 * @param array $row Row.
	 * @return self
	 */
	public static function from_array( array $row ): self {
		$m             = new self();
		$m->id         = (string) ( $row['id'] ?? '' );
		$m->provider   = (string) ( $row['provider'] ?? '' );
		$m->label      = (string) ( $row['label'] ?? $m->id );
		$m->tier_hint  = in_array( $row['tier_hint'] ?? '', Tiers::HINTS, true ) ? (string) $row['tier_hint'] : 'mid';
		$m->context    = (int) ( $row['context'] ?? 0 );
		$m->max_output = (int) ( $row['max_output'] ?? 0 );
		foreach ( self::PRICE_KEYS as $json => $prop ) {
			$m->$prop = isset( $row[ $json ] ) && is_numeric( $row[ $json ] ) ? max( 0, (int) $row[ $json ] ) : null;
		}
		foreach ( (array) ( $row['price_steps'] ?? array() ) as $step ) {
			if ( is_array( $step ) && isset( $step['over_tokens'], $step['price_in'], $step['price_out'] ) ) {
				$m->price_steps[] = array(
					'over_tokens' => (int) $step['over_tokens'],
					'price_in'    => (int) $step['price_in'],
					'price_out'   => (int) $step['price_out'],
				);
			}
		}
		usort(
			$m->price_steps,
			static function ( $a, $b ) {
				return $a['over_tokens'] <=> $b['over_tokens'];
			}
		);
		$m->deprecated_after  = self::date_or_null( $row['deprecated_after'] ?? null );
		$m->retire_not_before = self::date_or_null( $row['retire_not_before'] ?? null );
		$m->supports_schema   = ! empty( $row['supports_schema'] );
		$m->no_temperature    = ! empty( $row['no_temperature'] );
		$m->reasoning         = ! empty( $row['reasoning'] );
		$m->ui_offered        = ! array_key_exists( 'ui_offered', $row ) || ! empty( $row['ui_offered'] );
		$m->schema_field      = isset( $row['schema_field'] ) && is_string( $row['schema_field'] ) && 1 === preg_match( '/^[A-Za-z]{1,40}$/', $row['schema_field'] ) ? $row['schema_field'] : null;
		$m->unit              = 'credit_micros' === ( $row['unit'] ?? '' ) ? 'credit_micros' : 'usd_micros';
		$known                = array_key_exists( 'price_known', $row ) ? (bool) $row['price_known'] : true;
		$m->price_known       = $known && null !== $m->price_in_micros && null !== $m->price_out_micros;
		return $m;
	}

	/**
	 * Synthetic entry for an unknown model id (AIP-090): no prices, price_known false.
	 *
	 * @param string $provider Provider.
	 * @param string $id       Model id.
	 * @return self
	 */
	public static function synthetic( string $provider, string $id ): self {
		$m              = self::from_array(
			array(
				'id'       => $id,
				'provider' => $provider,
			)
		);
		$m->price_known = false;
		return $m;
	}

	/**
	 * Catalogue JSON row form.
	 *
	 * @return array
	 */
	public function to_array(): array {
		$out = array(
			'id'        => $this->id,
			'provider'  => $this->provider,
			'label'     => $this->label,
			'tier_hint' => $this->tier_hint,
		);
		foreach ( self::PRICE_KEYS as $json => $prop ) {
			$out[ $json ] = $this->$prop;
		}
		return $out + array(
			'price_steps'       => $this->price_steps,
			'context'           => $this->context,
			'max_output'        => $this->max_output,
			'deprecated_after'  => $this->deprecated_after,
			'retire_not_before' => $this->retire_not_before,
			'supports_schema'   => $this->supports_schema,
			'no_temperature'    => $this->no_temperature,
			'reasoning'         => $this->reasoning,
			'price_known'       => $this->price_known,
			'unit'              => $this->unit,
			'ui_offered'        => $this->ui_offered,
		);
	}

	/**
	 * Y-m-d string or null.
	 *
	 * @param mixed $v Value.
	 * @return string|null
	 */
	private static function date_or_null( $v ): ?string {
		return is_string( $v ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $v ) ? $v : null;
	}
}
