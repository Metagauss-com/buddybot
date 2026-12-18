<?php
/**
 * Shared base of the HTTP JSON adapters (SRS 05 sections 2, 3, 4.3; AIP-004, AIP-031..034, AIP-160).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

use BuddyBot\Advisor\Contracts\Logger;
use BuddyBot\Advisor\Http\ConsentGate;
use BuddyBot\Advisor\Support\Redactor;
use BuddyBot\Advisor\Support\Secret_Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the prompt, builds the body (subclass), adds the key header, sends through Transport and
 * parses (subclass). The key is read only in send_json()/fetch_model_ids(), registered with the
 * Redactor at once and never stored on the object, logged, or put into an error or Result.
 */
abstract class Http_Adapter extends Provider_Base {

	public const JSON_DEPTH   = 32;
	public const TEST_TIMEOUT = 30;

	/**
	 * Secret store.
	 *
	 * @var Secret_Store
	 */
	protected Secret_Store $secrets;

	/**
	 * Prompt renderer.
	 *
	 * @var Prompt_Renderer
	 */
	protected Prompt_Renderer $renderer;

	/**
	 * Constructor (Provider_Registry factory; extra dependencies are optional, A-07-1).
	 *
	 * @param Catalogue            $catalogue Catalogue.
	 * @param Transport            $transport Transport.
	 * @param Budget_Guard         $guard     Budget guard.
	 * @param Ledger_Writer        $ledger    Ledger writer.
	 * @param Logger               $logger    Logger.
	 * @param Circuit_Breaker      $breaker   Circuit breaker.
	 * @param Budget_Lock|null     $lock      Budget lock.
	 * @param Secret_Store|null    $secrets   Secret store.
	 * @param Prompt_Renderer|null $renderer  Renderer.
	 */
	public function __construct( Catalogue $catalogue, Transport $transport, Budget_Guard $guard, Ledger_Writer $ledger, Logger $logger, Circuit_Breaker $breaker, ?Budget_Lock $lock = null, ?Secret_Store $secrets = null, ?Prompt_Renderer $renderer = null ) {
		parent::__construct( $catalogue, $transport, $guard, $ledger, $logger, $breaker, $lock );
		$this->secrets  = null === $secrets ? new Secret_Store() : $secrets;
		$this->renderer = null === $renderer ? new Prompt_Renderer() : $renderer;
	}

	/**
	 * Request body (key order fixed; golden tests).
	 *
	 * @param Request    $r      Request.
	 * @param Model_Info $m      Model.
	 * @param array      $text   Rendered system/prefix/user.
	 * @param array|null $schema Compiled schema or null.
	 * @return array
	 */
	abstract protected function body( Request $r, Model_Info $m, array $text, ?array $schema ): array;

	/**
	 * Auth and version headers for a key.
	 *
	 * @param string $key API key.
	 * @return array<string,string>
	 */
	abstract protected function headers( string $key ): array;

	/**
	 * Parses a 2xx response.
	 *
	 * @param array      $data     Decoded body.
	 * @param array      $response array{status,headers,body}.
	 * @param Model_Info $m        Requested model.
	 * @return Result
	 */
	abstract protected function parse( array $data, array $response, Model_Info $m ): Result;

	/**
	 * Provider-specific error classification for Transport::send().
	 *
	 * @param array  $response array{status,headers,body}.
	 * @param string $provider Provider id.
	 * @return \WP_Error|null
	 */
	abstract public function classify( array $response, string $provider ): ?\WP_Error;

	/**
	 * Generation endpoint URL.
	 *
	 * @return string
	 */
	abstract protected function endpoint(): string;

	/**
	 * Model list URL (connection test).
	 *
	 * @return string
	 */
	abstract protected function models_endpoint(): string;

	/**
	 * Capabilities (05 section 1).
	 *
	 * @return Capabilities
	 */
	public function capabilities(): Capabilities {
		$max_context = 0;
		$max_output  = 0;
		$m           = $this->resolve_model( Tiers::ANALYSIS );
		$models      = null === $m ? $this->list_models() : array( $m );
		foreach ( $models as $row ) {
			$max_context = max( $max_context, $row->context );
			$max_output  = max( $max_output, $row->max_output );
		}
		return Capabilities::from_array(
			array(
				'json_schema'          => true,
				'tool_schema'          => false,
				'prompt_cache'         => true,
				'batch'                => false,
				'token_count_endpoint' => false,
				'max_context'          => $max_context,
				'max_output'           => $max_output,
				'pins_model'           => true,
			)
		);
	}

	/**
	 * Key stored or defined; never reads the key, never calls the network.
	 *
	 * @return bool
	 */
	public function is_configured(): bool {
		return in_array( $this->secrets->status( 'provider:' . $this->id() ), array( 'constant', 'stored' ), true );
	}

	/**
	 * Adapter call (Provider_Base settles cost and ledger).
	 *
	 * @param Request    $r Request.
	 * @param Model_Info $m Model.
	 * @return Result|\WP_Error
	 */
	protected function do_complete( Request $r, Model_Info $m ) {
		$id   = $this->id();
		$body = $this->prepare( $r, $m );
		if ( $body instanceof \WP_Error ) {
			return $body;
		}
		$json = wp_json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $json ) ) {
			return Errors::make( Errors::ENCODE_FAILED, $id, array( 'raw_code' => 'json_encode' ) );
		}
		if ( $m->context > 0 && strlen( $json ) > $m->context * 3 ) {
			return Errors::make( Errors::CONTEXT_TOO_LONG, $id, array( 'raw_code' => 'request_too_large' ) );
		}
		$url = $this->endpoint_for( $m );
		if ( $url instanceof \WP_Error ) {
			return $url;
		}
		$response = $this->send( 'POST', $url, $json, $r->timeout );
		if ( $response instanceof \WP_Error ) {
			return $response;
		}
		$data = json_decode( (string) $response['body'], true, self::JSON_DEPTH );
		if ( ! is_array( $data ) ) {
			return $this->bad_response( $response );
		}
		$result = $this->parse( $data, $response, $m );
		if ( '' === $result->model ) {
			$result->model = $m->id;
		}
		$result->provider = $id;
		return $result;
	}

	/**
	 * Rendered and compiled request body (no network), WP-08: shared by the sync path and batches.
	 *
	 * @param Request    $r Request.
	 * @param Model_Info $m Model.
	 * @return array|\WP_Error
	 */
	protected function prepare( Request $r, Model_Info $m ) {
		$text = $this->renderer->render( $r );
		if ( $text instanceof \WP_Error ) {
			return $this->with_provider( $text );
		}
		$schema = null;
		if ( array() !== $r->json_schema ) {
			$schema = Schema_Compiler::for_provider( $r->json_schema, $this->id() );
			if ( $schema instanceof \WP_Error ) {
				return $schema;
			}
		}
		return $this->body( $r, $m, $text, $schema );
	}

	/**
	 * Generation URL for a model (WP-08: Gemini puts the model in the path).
	 *
	 * @param Model_Info $m Model.
	 * @return string|\WP_Error
	 */
	protected function endpoint_for( Model_Info $m ) {
		unset( $m );
		return $this->endpoint();
	}

	/**
	 * Whether a stored key is required to send (WP-08: compat local servers need none).
	 *
	 * @return bool
	 */
	protected function key_required(): bool {
		return true;
	}

	/**
	 * Ids from a decoded model-list body (default: OpenAI/Anthropic `data[].id`).
	 *
	 * @param array $data Decoded body.
	 * @return array{ids:string[],partial:bool}|null Null when the shape is wrong.
	 */
	protected function model_ids_from( array $data ): ?array {
		if ( ! isset( $data['data'] ) || ! is_array( $data['data'] ) ) {
			return null;
		}
		$ids = array();
		foreach ( $data['data'] as $row ) {
			if ( is_array( $row ) && isset( $row['id'] ) && is_string( $row['id'] ) ) {
				$ids[] = substr( $row['id'], 0, 128 );
			}
		}
		return array(
			'ids'     => $ids,
			'partial' => ! empty( $data['has_more'] ),
		);
	}

	/**
	 * Model ids from the provider's model list (first page only, A-07-11). Needs consent.
	 *
	 * @param int $timeout Timeout seconds.
	 * @return array{ids:string[],partial:bool,latency_ms:int}|\WP_Error
	 */
	public function fetch_model_ids( int $timeout = self::TEST_TIMEOUT ) {
		$start    = microtime( true );
		$response = $this->send( 'GET', $this->models_endpoint(), null, $timeout );
		$ms       = (int) round( ( microtime( true ) - $start ) * 1000 );
		if ( $response instanceof \WP_Error ) {
			return $response;
		}
		$data = json_decode( (string) $response['body'], true, self::JSON_DEPTH );
		$list = is_array( $data ) ? $this->model_ids_from( $data ) : null;
		if ( null === $list ) {
			return $this->bad_response( $response );
		}
		return array(
			'ids'        => $list['ids'],
			'partial'    => $list['partial'],
			'latency_ms' => $ms,
		);
	}

	/**
	 * Cheap check: key present and the model list answers (no tokens billed).
	 *
	 * @return true|\WP_Error
	 */
	public function test_connection() {
		if ( ! $this->is_configured() ) {
			return Errors::make( Errors::NOT_CONFIGURED, $this->id() );
		}
		$r = $this->fetch_model_ids();
		return $r instanceof \WP_Error ? $r : true;
	}

	/**
	 * Sends with the key header. The key lives only in this call frame (subclasses call it, never store the key).
	 *
	 * @param string        $method  GET|POST.
	 * @param string        $url     URL.
	 * @param string|null   $body    JSON body.
	 * @param int           $timeout  Timeout.
	 * @param callable|null $classify Classifier (default: this adapter's classify()).
	 * @return array|\WP_Error
	 */
	protected function send( string $method, string $url, ?string $body, int $timeout, ?callable $classify = null ) {
		$id  = $this->id();
		$key = $this->secrets->get( 'provider:' . $id );
		if ( null === $key || '' === $key ) {
			if ( $this->key_required() ) {
				return Errors::make( Errors::NOT_CONFIGURED, $id );
			}
			$key = '';
		} else {
			Redactor::add_secret( $key );
		}
		$args = array(
			'headers' => $this->headers( $key ),
			'timeout' => $timeout,
		);
		unset( $key );
		if ( null !== $body ) {
			$args['body'] = $body;
		}
		return $this->transport->send( $id, $method, $url, $args, $this->purpose(), null === $classify ? array( $this, 'classify' ) : $classify );
	}

	/**
	 * Consent scopes and payload level for Http\Client (A-07-6: Request carries none, so the
	 * consent record's own values are passed; WP-13 narrows per stage).
	 *
	 * @return array
	 */
	protected function purpose(): array {
		$c = ConsentGate::record();
		return array(
			'scopes'        => null === $c ? array() : $c['scopes'],
			'payload_level' => null === $c ? '' : $c['payload_level'],
		);
	}

	/**
	 * Builds a refined error from a non-2xx response: generic data from Errors::from_http(),
	 * code and raw_code replaced.
	 *
	 * @param array  $response Response.
	 * @param string $code     Errors constant.
	 * @param string $raw_code Provider error type/code.
	 * @param array  $extra    Extra data.
	 * @return \WP_Error
	 */
	protected function refine( array $response, string $code, string $raw_code, array $extra = array() ): \WP_Error {
		$base = Errors::from_http( (int) $response['status'], (string) $response['body'], (array) $response['headers'], $this->id() );
		$data = (array) $base->get_error_data();
		unset( $data['retryable'] );
		if ( '' !== $raw_code ) {
			$data['raw_code'] = substr( (string) preg_replace( '/[^A-Za-z0-9_.:\-]/', '', $raw_code ), 0, 100 );
		}
		return Errors::make( $code, $this->id(), array_merge( $data, $extra ) );
	}

	/**
	 * 2xx body that is not JSON (provider or proxy fault, A-07-10).
	 *
	 * @param array $response Response.
	 * @return \WP_Error
	 */
	protected function bad_response( array $response ): \WP_Error {
		return $this->refine( array_merge( $response, array( 'body' => '' ) ), Errors::BAD_REQUEST, 'bad_response' );
	}

	/**
	 * Whether a 2xx body is JSON (used by classify()).
	 *
	 * @param array $response Response.
	 * @return bool
	 */
	protected static function body_is_json( array $response ): bool {
		return is_array( json_decode( (string) ( $response['body'] ?? '' ), true, self::JSON_DEPTH ) );
	}

	/**
	 * Decoded error object of an error body.
	 *
	 * @param array $response Response.
	 * @return array
	 */
	protected static function error_object( array $response ): array {
		$d = json_decode( (string) ( $response['body'] ?? '' ), true, self::JSON_DEPTH );
		return is_array( $d ) && isset( $d['error'] ) && is_array( $d['error'] ) ? $d['error'] : array();
	}

	/**
	 * Retry-After header present.
	 *
	 * @param array $response Response.
	 * @return bool
	 */
	protected static function has_retry_after( array $response ): bool {
		$h = array_change_key_case( (array) ( $response['headers'] ?? array() ), CASE_LOWER );
		return isset( $h['retry-after'] ) && '' !== ( is_array( $h['retry-after'] ) ? (string) reset( $h['retry-after'] ) : (string) $h['retry-after'] );
	}

	/**
	 * Header value (lower-cased name), cut to 100 safe chars.
	 *
	 * @param array  $response Response.
	 * @param string $name     Header name.
	 * @return string
	 */
	protected static function header( array $response, string $name ): string {
		$h = array_change_key_case( (array) ( $response['headers'] ?? array() ), CASE_LOWER );
		$v = $h[ $name ] ?? '';
		$v = is_array( $v ) ? (string) reset( $v ) : (string) $v;
		return substr( (string) preg_replace( '/[^A-Za-z0-9._:\-]/', '', $v ), 0, 100 );
	}

	/**
	 * AIP-031: JSON object from model text, after stripping ONE leading/trailing fenced block.
	 *
	 * @param string $text Model text.
	 * @return array|null
	 */
	public static function json_from_text( string $text ): ?array {
		$t = trim( $text );
		if ( 1 === preg_match( '/^```[A-Za-z]*\s*\n(.*)\n```$/s', $t, $m ) ) {
			$t = $m[1];
		}
		$d = json_decode( $t, true, self::JSON_DEPTH );
		return is_array( $d ) ? $d : null;
	}

	/**
	 * Result with text, finish reason and json (json only when complete, AIP-031/032).
	 *
	 * @param string $text   Text.
	 * @param string $finish Normalised finish reason.
	 * @param Usage  $usage  Usage.
	 * @param string $model  Answering model.
	 * @param string $req_id Request id.
	 * @return Result
	 */
	protected function result( string $text, string $finish, Usage $usage, string $model, string $req_id ): Result {
		$r                = new Result();
		$r->raw_text      = $text;
		$r->finish_reason = Result::normalise_finish( $finish );
		if ( 'complete' === $r->finish_reason && '' === trim( $text ) ) {
			$r->finish_reason = 'other';
		}
		$r->json       = 'complete' === $r->finish_reason ? self::json_from_text( $text ) : null;
		$r->usage      = $usage;
		$r->model      = substr( $model, 0, 128 );
		$r->request_id = $req_id;
		return $r;
	}

	/**
	 * Sets this provider on an error from a provider-neutral helper.
	 *
	 * @param \WP_Error $e Error.
	 * @return \WP_Error
	 */
	private function with_provider( \WP_Error $e ): \WP_Error {
		$data             = (array) $e->get_error_data();
		$data['provider'] = $this->id();
		return new \WP_Error( $e->get_error_code(), $e->get_error_message(), $data );
	}
}
