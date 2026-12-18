<?php
/**
 * WordPress AI Client adapter (SRS 05 section 2.5; AIP-020..023, AIP-122, AIP-160; D-024).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

use BuddyBot\Advisor\Contracts\Logger;
use BuddyBot\Advisor\Http\ConsentGate;
use BuddyBot\Advisor\Http\ConsentRequired;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Support\Secret_Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Optional adapter over core's wp_ai_client_prompt() (WordPress 7.0+). Core does the HTTP, so this
 * class asserts consent itself before building a prompt. It never imports core AI Client classes
 * (the module loads on WP 6.6, A-08-4); every builder call goes through is_callable(). It never
 * calls web search, function declarations, files, history or abilities. Admin opt-in only (D-024).
 */
final class WP_Client_Provider extends Provider_Base {

	public const PREVENTED_CODE = 'prompt_prevented';
	public const MAX_TIMEOUT    = 120;
	public const PROBE_TEXT     = 'ping';

	/**
	 * Builder factory: fn( string $prompt ): object.
	 *
	 * @var callable|string|null
	 */
	private $builder;

	/**
	 * Renderer.
	 *
	 * @var Prompt_Renderer
	 */
	private Prompt_Renderer $renderer;

	/**
	 * Constructor (Provider_Registry factory; same argument order as Http_Adapter, then the builder).
	 *
	 * @param Catalogue            $catalogue Catalogue.
	 * @param Transport            $transport Transport (unused: core does the HTTP).
	 * @param Budget_Guard         $guard     Budget guard.
	 * @param Ledger_Writer        $ledger    Ledger writer.
	 * @param Logger               $logger    Logger.
	 * @param Circuit_Breaker      $breaker   Circuit breaker.
	 * @param Budget_Lock|null     $lock      Budget lock.
	 * @param Secret_Store|null    $secrets   Unused (no key).
	 * @param Prompt_Renderer|null $renderer  Renderer.
	 * @param callable|null        $builder   Builder factory; default filter dpwap_ai_wp_client_builder ('wp_ai_client_prompt').
	 */
	public function __construct( Catalogue $catalogue, Transport $transport, Budget_Guard $guard, Ledger_Writer $ledger, Logger $logger, Circuit_Breaker $breaker, ?Budget_Lock $lock = null, ?Secret_Store $secrets = null, ?Prompt_Renderer $renderer = null, ?callable $builder = null ) {
		parent::__construct( $catalogue, $transport, $guard, $ledger, $logger, $breaker, $lock );
		unset( $secrets );
		$this->renderer = null === $renderer ? new Prompt_Renderer() : $renderer;
		$this->builder  = $builder;
	}

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return Provider_Ids::WP_CLIENT;
	}

	/**
	 * Label (product name, not translated).
	 *
	 * @return string
	 */
	public function label(): string {
		return 'WordPress AI Connectors';
	}

	/**
	 * Capabilities: no schema guarantee (AIP-022), no cache, no batch, model chosen by WordPress.
	 *
	 * @return Capabilities
	 */
	public function capabilities(): Capabilities {
		return Capabilities::from_array(
			array(
				'json_schema'          => false,
				'tool_schema'          => false,
				'prompt_cache'         => false,
				'batch'                => false,
				'token_count_endpoint' => false,
				'max_context'          => 0,
				'max_output'           => 0,
				'pins_model'           => false,
			)
		);
	}

	/**
	 * Enabled by the admin, factory present and core reports text generation support (no API call).
	 *
	 * @return bool
	 */
	public function is_configured(): bool {
		$all = get_option( Options::PROVIDER_SETTINGS, array() );
		if ( ! is_array( $all ) || true !== ( $all['wp_client']['enabled'] ?? null ) ) {
			return false;
		}
		$factory = $this->factory();
		if ( null === $factory ) {
			return false;
		}
		try {
			$b = call_user_func( $factory, self::PROBE_TEXT );
			return is_object( $b ) && is_callable( array( $b, 'is_supported_for_text_generation' ) ) && true === $b->is_supported_for_text_generation();
		} catch ( \Throwable $e ) {
			unset( $e );
			return false;
		}
	}

	/**
	 * First preferred catalogue model for the tier (estimates use it; AIP-023).
	 *
	 * @param string       $tier    Tier.
	 * @param Request|null $request Request.
	 * @return Model_Info|null
	 */
	public function resolve_model( string $tier, ?Request $request = null ): ?Model_Info {
		$pref = $this->preferred( $tier, $request );
		return array() === $pref ? null : $pref[0];
	}

	/**
	 * Catalogue models in the preference list (triage..draft).
	 *
	 * @return Model_Info[]
	 */
	public function list_models(): array {
		$out = array();
		foreach ( Tiers::ALL as $tier ) {
			foreach ( $this->preferred( $tier ) as $m ) {
				$out[ $m->provider . '|' . $m->id ] = $m;
			}
		}
		return array_values( $out );
	}

	/**
	 * Configured or not_configured; never generates.
	 *
	 * @return true|\WP_Error
	 */
	public function test_connection() {
		return $this->is_configured() ? true : Errors::make( Errors::NOT_CONFIGURED, $this->id() );
	}

	/**
	 * One prompt through core: consent first, allowed builder methods only, timeout filter scoped.
	 *
	 * @param Request    $r Request.
	 * @param Model_Info $m First preferred model.
	 * @return Result|\WP_Error
	 */
	protected function do_complete( Request $r, Model_Info $m ) {
		$id      = $this->id();
		$consent = ConsentGate::record();
		try {
			ConsentGate::assert( $id, null === $consent ? array() : $consent['scopes'], null === $consent ? '' : $consent['payload_level'] );
		} catch ( ConsentRequired $e ) {
			return Errors::make( Errors::NOT_CONSENTED, $id, array( 'raw_code' => $e->reason ) );
		}
		$factory = $this->factory();
		if ( null === $factory ) {
			return Errors::make( Errors::NOT_CONFIGURED, $id );
		}
		$text = $this->renderer->render( $r );
		if ( $text instanceof \WP_Error ) {
			$data             = (array) $text->get_error_data();
			$data['provider'] = $id;
			return new \WP_Error( $text->get_error_code(), $text->get_error_message(), $data );
		}
		$schema = null;
		if ( array() !== $r->json_schema ) {
			$schema = Schema_Compiler::for_provider( $r->json_schema, $id );
			if ( $schema instanceof \WP_Error ) {
				return $schema;
			}
		}
		$system = trim( $text['system'] . "\n\n" . $text['prefix'] );
		if ( null !== $schema ) {
			$system = trim( $system . "\n\n" . OpenAI_Compatible_Provider::SCHEMA_PREFIX . wp_json_encode( $schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
		}
		$b = call_user_func( $factory, $text['user'] );
		if ( ! is_object( $b ) ) {
			return Errors::make( Errors::NOT_CONFIGURED, $id, array( 'raw_code' => 'no_builder' ) );
		}
		$b = $this->call( $b, 'using_system_instruction', array( $system ) );
		$b = $this->call( $b, 'using_max_tokens', array( $r->max_output_tokens ) );
		if ( ! $m->no_temperature ) {
			$b = $this->call( $b, 'using_temperature', array( $r->temperature ) );
		}
		$ids = array_map(
			static function ( Model_Info $x ) {
				return $x->id;
			},
			$this->preferred( $r->tier, $r )
		);
		if ( array() !== $ids ) {
			$b = $this->call( $b, 'using_model_preference', $ids );
		}
		if ( null !== $schema ) {
			$b = $this->call( $b, 'as_json_response', array( $schema ) );
		}
		if ( ! is_callable( array( $b, 'generate_text_result' ) ) ) {
			return Errors::make( Errors::NOT_CONFIGURED, $id, array( 'raw_code' => 'no_generate' ) );
		}
		$timeout = static function () use ( $r ) {
			return min( self::MAX_TIMEOUT, max( 1, $r->timeout ) );
		};
		add_filter( 'wp_ai_client_default_request_timeout', $timeout );
		try {
			$out = $b->generate_text_result();
		} finally {
			remove_filter( 'wp_ai_client_default_request_timeout', $timeout );
		}
		if ( $out instanceof \WP_Error ) {
			$code = substr( (string) preg_replace( '/[^A-Za-z0-9_.:\-]/', '', (string) $out->get_error_code() ), 0, 100 );
			return Errors::make( self::PREVENTED_CODE === $code ? Errors::BLOCKED : Errors::BAD_REQUEST, $id, array( 'raw_code' => $code ) );
		}
		if ( ! is_object( $out ) ) {
			return Errors::make( Errors::INTERNAL, $id, array( 'raw_code' => 'bad_core_result' ) );
		}
		return $this->map_result( $out, $r );
	}

	/**
	 * Maps a GenerativeAiResult; enforces the AIP-020 allow-list after the call.
	 *
	 * @param object  $out Result object.
	 * @param Request $r   Request.
	 * @return Result|\WP_Error
	 */
	private function map_result( $out, Request $r ) {
		$id    = $this->id();
		$text  = is_callable( array( $out, 'toText' ) ) ? (string) $out->toText() : '';
		$tu    = is_callable( array( $out, 'getTokenUsage' ) ) ? $out->getTokenUsage() : null;
		$think = is_object( $tu ) && is_callable( array( $tu, 'getThoughtTokens' ) ) ? (int) $tu->getThoughtTokens() : 0;
		$usage = Usage::from_array(
			array(
				'input'     => is_object( $tu ) && is_callable( array( $tu, 'getPromptTokens' ) ) ? (int) $tu->getPromptTokens() : 0,
				'output'    => ( is_object( $tu ) && is_callable( array( $tu, 'getCompletionTokens' ) ) ? (int) $tu->getCompletionTokens() : 0 ) + $think,
				'reasoning' => $think,
			)
		);
		$model = self::meta_id( $out, 'getModelMetadata' );
		$up    = self::meta_id( $out, 'getProviderMetadata' );
		if ( ! in_array( $model, $this->allowed_ids( $r->tier ), true ) ) {
			return Errors::make(
				Errors::MODEL_NOT_ALLOWED,
				$id,
				array(
					'raw_code' => substr( (string) preg_replace( '/[^A-Za-z0-9_.:\/-]/', '', $model ), 0, 100 ),
					'usage'    => $usage->to_array(),
				)
			);
		}
		$finish = 'other';
		$cands  = is_callable( array( $out, 'getCandidates' ) ) ? (array) $out->getCandidates() : array();
		if ( isset( $cands[0] ) && is_object( $cands[0] ) && is_callable( array( $cands[0], 'getFinishReason' ) ) ) {
			$map    = array(
				'stop'           => 'complete',
				'length'         => 'truncated',
				'content_filter' => 'filtered',
			);
			$finish = $map[ (string) $cands[0]->getFinishReason() ] ?? 'other';
		}
		$res                            = new Result();
		$res->raw_text                  = $text;
		$res->finish_reason             = 'complete' === $finish && '' === trim( $text ) ? 'other' : $finish;
		$res->json                      = 'complete' === $res->finish_reason ? Http_Adapter::json_from_text( $text ) : null;
		$res->usage                     = $usage;
		$res->model                     = substr( $model, 0, 128 );
		$res->provider                  = $id;
		$res->cost_estimated            = true;
		$res->request_id                = is_callable( array( $out, 'getId' ) ) ? substr( (string) preg_replace( '/[^A-Za-z0-9._:\-]/', '', (string) $out->getId() ), 0, 100 ) : '';
		$res->meta['upstream_provider'] = substr( sanitize_key( $up ), 0, 40 );
		return $res;
	}

	/**
	 * Id of a metadata object (getModelMetadata / getProviderMetadata).
	 *
	 * @param object $out    Result.
	 * @param string $method Method.
	 * @return string
	 */
	private static function meta_id( $out, string $method ): string {
		$meta = is_callable( array( $out, $method ) ) ? $out->$method() : null;
		return is_object( $meta ) && is_callable( array( $meta, 'getId' ) ) ? (string) $meta->getId() : '';
	}

	/**
	 * Calls one allowed builder method when it exists; returns the builder.
	 *
	 * @param object $b      Builder.
	 * @param string $method Method.
	 * @param array  $args   Args.
	 * @return object
	 */
	private function call( $b, string $method, array $args ) {
		if ( ! is_callable( array( $b, $method ) ) ) {
			return $b;
		}
		$next = call_user_func_array( array( $b, $method ), $args );
		return is_object( $next ) && ! $next instanceof \WP_Error ? $next : $b;
	}

	/**
	 * Catalogue tier models of every catalogue provider, in provider order (AIP-020).
	 *
	 * @param string       $tier    Tier.
	 * @param Request|null $request Request (profile).
	 * @return Model_Info[]
	 */
	private function preferred( string $tier, ?Request $request = null ): array {
		$profile = null === $request ? '' : (string) ( $request->run_state['profile'] ?? '' );
		$out     = array();
		$seen    = array();
		foreach ( $this->catalogue->models() as $row ) {
			if ( isset( $seen[ $row->provider ] ) ) {
				continue;
			}
			$seen[ $row->provider ] = true;
			$m                      = $this->catalogue->resolve( $row->provider, $tier, $profile );
			if ( null !== $m && $m->price_known ) {
				$out[] = $m;
			}
		}
		return $out;
	}

	/**
	 * Allowed answering model ids for a tier.
	 *
	 * @param string $tier Tier.
	 * @return string[]
	 */
	private function allowed_ids( string $tier ): array {
		return array_map(
			static function ( Model_Info $m ) {
				return $m->id;
			},
			$this->preferred( $tier )
		);
	}

	/**
	 * Builder factory or null when core's function is missing (WP < 7.0).
	 *
	 * @return callable|null
	 */
	private function factory(): ?callable {
		$f = null === $this->builder ? apply_filters( 'dpwap_ai_wp_client_builder', 'wp_ai_client_prompt' ) : $this->builder;
		if ( is_string( $f ) && ! function_exists( $f ) ) {
			return null;
		}
		return is_callable( $f ) ? $f : null;
	}
}
