<?php
/**
 * Provider connection test (SRS 05 AIP-080..082; 09 UIX-035).
 *
 * @package DPWAP\AIAdvisor
 */

namespace DPWAP\AIAdvisor\Providers;

use DPWAP\AIAdvisor\Storage\Options;
use DPWAP\AIAdvisor\Support\ErrorCatalogue;
use DPWAP\AIAdvisor\Support\Secret_Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Checks in order, stopping at the first fail (later checks skip): key_present, auth (model list,
 * no tokens), models_available, generate (optional, ledgered with purpose `test`), region_hint.
 * The result is cached 10 minutes in transient Options::CONN_TEST_PREFIX . provider and holds only
 * ids, statuses, codes and small data.
 */
final class Connection_Tester {

	public const CACHE_TTL      = 600;
	public const SCHEMA_NAME    = 'dpwap_conn_test_v1';
	public const GENERATE_MAX   = 32;
	public const GENERATE_SYS   = 'Reply with the JSON object requested.';
	public const GENERATE_USER  = 'Return ok true.';
	public const ORDER          = array( 'key_present', 'auth', 'models_available', 'generate', 'region_hint' );
	public const AUTH_FAIL_CODE = 'AI-AIP-002';

	/**
	 * Registry.
	 *
	 * @var Provider_Registry
	 */
	private Provider_Registry $registry;

	/**
	 * Secret store (status only; never get()).
	 *
	 * @var Secret_Store
	 */
	private Secret_Store $secrets;

	/**
	 * Transport (adapters send through it; kept for the 05 signature).
	 *
	 * @var Transport
	 */
	private Transport $transport;

	/**
	 * Catalogue.
	 *
	 * @var Catalogue
	 */
	private Catalogue $catalogue;

	/**
	 * Clock: fn(): int.
	 *
	 * @var callable
	 */
	private $now;

	/**
	 * Constructor.
	 *
	 * @param Provider_Registry $registry  Registry.
	 * @param Secret_Store      $secrets   Secret store.
	 * @param Transport         $transport Transport.
	 * @param Catalogue         $catalogue Catalogue.
	 * @param callable|null     $now       fn(): int.
	 */
	public function __construct( Provider_Registry $registry, Secret_Store $secrets, Transport $transport, Catalogue $catalogue, ?callable $now = null ) {
		$this->registry  = $registry;
		$this->secrets   = $secrets;
		$this->transport = $transport;
		$this->catalogue = $catalogue;
		$this->now       = null === $now ? 'time' : $now;
	}

	/**
	 * Schema of the generate check.
	 *
	 * @return array
	 */
	public static function schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'ok', 'note' ),
			'properties'           => array(
				'ok'   => array( 'type' => 'boolean' ),
				'note' => array( 'type' => 'string' ),
			),
		);
	}

	/**
	 * Runs the checks and caches the result.
	 *
	 * @param string $provider_id Provider id.
	 * @param bool   $generate    Run the paid generate check.
	 * @return Connection_Check[]
	 */
	public function run( string $provider_id, bool $generate = false ): array {
		$provider = $this->registry->get( $provider_id );
		$checks   = array();
		$failed   = false;
		foreach ( self::ORDER as $id ) {
			if ( $failed ) {
				$checks[] = new Connection_Check( $id, 'skip' );
				continue;
			}
			$check    = null === $provider ? new Connection_Check( $id, 'fail', 'AI-AIP-001', array( 'raw_code' => 'no_provider' ) ) : $this->check( $id, $provider, $generate, $checks );
			$checks[] = $check;
			$failed   = 'fail' === $check->status;
		}
		set_transient(
			Options::CONN_TEST_PREFIX . $provider_id,
			array(
				'checked_gmt' => gmdate( 'Y-m-d H:i:s', (int) call_user_func( $this->now ) ),
				'checks'      => array_map(
					static function ( Connection_Check $c ) {
						return $c->to_array();
					},
					$checks
				),
			),
			self::CACHE_TTL
		);
		return $checks;
	}

	/**
	 * Last result while younger than CACHE_TTL.
	 *
	 * @param string $provider_id Provider id.
	 * @return array|null { checked_gmt, checks }
	 */
	public function cached( string $provider_id ): ?array {
		$v = get_transient( Options::CONN_TEST_PREFIX . $provider_id );
		if ( ! is_array( $v ) || ! isset( $v['checked_gmt'], $v['checks'] ) || ! is_array( $v['checks'] ) ) {
			return null;
		}
		$at = strtotime( (string) $v['checked_gmt'] . ' UTC' );
		if ( false === $at || (int) call_user_func( $this->now ) - $at >= self::CACHE_TTL ) {
			return null;
		}
		return $v;
	}

	/**
	 * Estimated cost of the generate check for the button label (AIP-082).
	 *
	 * @param string $provider_id Provider id.
	 * @return array{micros:int|null,unit:string,price_known:bool}
	 */
	public function test_cost( string $provider_id ): array {
		$m = $this->catalogue->resolve( $provider_id, Tiers::TRIAGE );
		if ( null === $m ) {
			return array(
				'micros'      => null,
				'unit'        => 'usd_micros',
				'price_known' => false,
			);
		}
		$chars = strlen( self::GENERATE_SYS . self::GENERATE_USER . (string) wp_json_encode( self::schema() ) ) + 120;
		$in    = Cost_Calculator::tokens_from_chars( $chars );
		if ( Provider_Ids::ANTHROPIC === $provider_id ) {
			$in = Cost_Calculator::anthropic_heuristic( $in );
		}
		$micros = Cost_Calculator::estimate( $m, $in, self::GENERATE_MAX );
		return array(
			'micros'      => $micros,
			'unit'        => $m->unit,
			'price_known' => null !== $micros,
		);
	}

	/**
	 * Overall summary for REST/CLI: ok, first failing code, latency, model.
	 *
	 * @param Connection_Check[] $checks Checks.
	 * @return array{ok:bool,code:string,latency_ms:int,model:string}
	 */
	public static function summary( array $checks ): array {
		$out = array(
			'ok'         => true,
			'code'       => '',
			'latency_ms' => 0,
			'model'      => '',
		);
		foreach ( $checks as $c ) {
			if ( 'fail' === $c->status && $out['ok'] ) {
				$out['ok']   = false;
				$out['code'] = $c->code;
			}
			if ( isset( $c->data['latency_ms'] ) ) {
				$out['latency_ms'] += (int) $c->data['latency_ms'];
			}
			if ( '' === $out['model'] && isset( $c->data['model'] ) && is_string( $c->data['model'] ) ) {
				$out['model'] = $c->data['model'];
			}
		}
		return $out;
	}

	/**
	 * One check.
	 *
	 * @param string                                $id       Check id.
	 * @param \DPWAP\AIAdvisor\Contracts\AiProvider $provider Provider.
	 * @param bool                                  $generate Generate requested.
	 * @param Connection_Check[]                    $done     Checks so far.
	 * @return Connection_Check
	 */
	private function check( string $id, $provider, bool $generate, array $done ): Connection_Check {
		switch ( $id ) {
			case 'key_present':
				return $this->key_present( $provider->id() );
			case 'auth':
				return $this->auth( $provider );
			case 'models_available':
				return $this->models_available( $provider, $done );
			case 'generate':
				return $generate ? $this->generate( $provider ) : new Connection_Check( 'generate', 'skip' );
			default:
				// Evaluation-tier note (R2 1.3): informational warn, no network.
				return Provider_Ids::ANTHROPIC === $provider->id() ? new Connection_Check( 'region_hint', 'warn', '', array( 'note' => 'evaluation_tier' ) ) : new Connection_Check( 'region_hint', 'skip' );
		}
	}

	/**
	 * Key present (status only).
	 *
	 * @param string $provider_id Provider id.
	 * @return Connection_Check
	 */
	private function key_present( string $provider_id ): Connection_Check {
		$status = $this->secrets->status( 'provider:' . $provider_id );
		if ( in_array( $status, array( 'constant', 'stored' ), true ) ) {
			return new Connection_Check( 'key_present', 'pass', '', array( 'source' => $status ) );
		}
		$code = 'cannot_encrypt' === $status ? ErrorCatalogue::for_code( 'cannot_encrypt' ) : 'AI-AIP-001';
		return new Connection_Check( 'key_present', 'fail', $code, array( 'source' => $status ) );
	}

	/**
	 * Auth through the model list (no tokens billed; consent required).
	 *
	 * @param \DPWAP\AIAdvisor\Contracts\AiProvider $provider Provider.
	 * @return Connection_Check
	 */
	private function auth( $provider ): Connection_Check {
		if ( $provider instanceof Http_Adapter ) {
			$r = $provider->fetch_model_ids( Http_Adapter::TEST_TIMEOUT );
		} else {
			$t = $provider->test_connection();
			$r = true === $t ? array(
				'ids'        => array(),
				'partial'    => true,
				'latency_ms' => 0,
			) : $t;
		}
		if ( $r instanceof \WP_Error ) {
			$data = (array) $r->get_error_data();
			return new Connection_Check(
				'auth',
				'fail',
				ErrorCatalogue::for_code( (string) $r->get_error_code() ),
				array(
					'error'    => (string) $r->get_error_code(),
					'raw_code' => substr( (string) ( $data['raw_code'] ?? '' ), 0, 100 ),
					'status'   => (int) ( $data['status'] ?? 0 ),
				)
			);
		}
		return new Connection_Check(
			'auth',
			'pass',
			'',
			array(
				'latency_ms' => (int) $r['latency_ms'],
				'count'      => count( $r['ids'] ),
				'ids'        => $r['ids'],
				'partial'    => (bool) $r['partial'],
			)
		);
	}

	/**
	 * Every mapped tier model is in the provider's list (page 1 only, A-07-11).
	 *
	 * @param \DPWAP\AIAdvisor\Contracts\AiProvider $provider Provider.
	 * @param Connection_Check[]                    $done     Checks so far.
	 * @return Connection_Check
	 */
	private function models_available( $provider, array $done ): Connection_Check {
		$auth = null;
		foreach ( $done as $c ) {
			if ( 'auth' === $c->id ) {
				$auth = $c;
			}
		}
		$ids     = null === $auth ? array() : (array) ( $auth->data['ids'] ?? array() );
		$partial = null === $auth || ! empty( $auth->data['partial'] );
		if ( null !== $auth ) {
			unset( $auth->data['ids'] );
		}
		if ( ! $provider instanceof Http_Adapter ) {
			return new Connection_Check( 'models_available', 'skip' );
		}
		$missing     = array();
		$replacement = array();
		$mapped      = array();
		foreach ( Tiers::ALL as $tier ) {
			$m = $this->catalogue->resolve( $provider->id(), $tier );
			if ( null === $m ) {
				continue;
			}
			$mapped[ $tier ] = $m->id;
			if ( in_array( $m->id, $ids, true ) || isset( $missing[ $m->id ] ) ) {
				continue;
			}
			$missing[ $m->id ]     = $tier;
			$replacement[ $m->id ] = $this->replacement( $provider->id(), $tier, $m, $ids );
		}
		if ( array() === $missing ) {
			return new Connection_Check( 'models_available', 'pass', '', array( 'models' => $mapped ) );
		}
		return new Connection_Check(
			'models_available',
			'warn',
			'AI-AIP-008',
			array(
				'models'      => $mapped,
				'missing'     => array_keys( $missing ),
				'replacement' => $replacement,
				'partial'     => $partial,
			)
		);
	}

	/**
	 * Replacement for a missing model: cheaper_in_tier, else a listed catalogue model with the same tier hint.
	 *
	 * @param string     $provider Provider.
	 * @param string     $tier     Tier.
	 * @param Model_Info $m        Missing model.
	 * @param string[]   $ids      Listed ids.
	 * @return string
	 */
	private function replacement( string $provider, string $tier, Model_Info $m, array $ids ): string {
		$c = $this->catalogue->cheaper_in_tier( $provider, $tier, $m->id );
		if ( null !== $c && in_array( $c->id, $ids, true ) ) {
			return $c->id;
		}
		foreach ( $this->catalogue->models( $provider ) as $row ) {
			if ( $row->id !== $m->id && $row->tier_hint === $m->tier_hint && in_array( $row->id, $ids, true ) ) {
				return $row->id;
			}
		}
		return null === $c ? '' : $c->id;
	}

	/**
	 * Tiny paid call through the normal complete() path (consent, budget, ledger purpose `test`).
	 *
	 * @param \DPWAP\AIAdvisor\Contracts\AiProvider $provider Provider.
	 * @return Connection_Check
	 */
	private function generate( $provider ): Connection_Check {
		$r                    = new Request();
		$r->stage             = 'connection_test';
		$r->tier              = Tiers::TRIAGE;
		$r->system            = self::GENERATE_SYS;
		$r->user_blocks       = array(
			array(
				'label'     => 'DATA',
				'text'      => self::GENERATE_USER,
				'untrusted' => false,
			),
		);
		$r->json_schema       = self::schema();
		$r->schema_name       = self::SCHEMA_NAME;
		$r->max_output_tokens = self::GENERATE_MAX;
		$r->purpose_kind      = 'test';
		$r->cache_prefix      = false;
		$r->timeout           = Http_Adapter::TEST_TIMEOUT;
		$out                  = $provider->complete( $r );
		if ( $out instanceof \WP_Error ) {
			$data = (array) $out->get_error_data();
			return new Connection_Check(
				'generate',
				'fail',
				ErrorCatalogue::for_code( (string) $out->get_error_code() ),
				array(
					'error'    => (string) $out->get_error_code(),
					'raw_code' => substr( (string) ( $data['raw_code'] ?? '' ), 0, 100 ),
				)
			);
		}
		$data = array(
			'model'         => $out->model,
			'latency_ms'    => $out->latency_ms,
			'cost_micros'   => $out->cost_micros,
			'finish_reason' => $out->finish_reason,
		);
		if ( is_array( $out->json ) && true === ( $out->json['ok'] ?? null ) ) {
			return new Connection_Check( 'generate', 'pass', '', $data );
		}
		return new Connection_Check( 'generate', 'fail', ErrorCatalogue::for_code( 'truncated' === $out->finish_reason ? 'truncated' : 'json_invalid' ), $data );
	}
}
