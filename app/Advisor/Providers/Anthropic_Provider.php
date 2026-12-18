<?php
/**
 * Anthropic Messages API adapter (SRS 05 sections 2.1, 3, 4.3; AIP-004, AIP-031..034, AIP-160).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

use BuddyBot\Advisor\Providers\Batch\Anthropic_Batch;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * POST /v1/messages with output_config.format json_schema. The anthropic-version value comes from
 * the catalogue (provider_meta.anthropic.version). Version 2026-10-21 rejects temperature, top_p and
 * top_k with a 400, so no sampling parameter is ever sent. Stateless; no tools, citations or files.
 */
final class Anthropic_Provider extends Http_Adapter {

	public const BASE_URL = 'https://api.anthropic.com';

	public const FINISH = array(
		'end_turn'      => 'complete',
		'stop_sequence' => 'complete',
		'max_tokens'    => 'truncated',
		'refusal'       => 'refusal',
	);

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return Provider_Ids::ANTHROPIC;
	}

	/**
	 * Brand name (not translated).
	 *
	 * @return string
	 */
	public function label(): string {
		return 'Anthropic';
	}

	/**
	 * Messages endpoint.
	 *
	 * @return string
	 */
	protected function endpoint(): string {
		return self::BASE_URL . '/v1/messages';
	}

	/**
	 * Model list (first page, up to 1000 ids).
	 *
	 * @return string
	 */
	protected function models_endpoint(): string {
		return self::BASE_URL . '/v1/models?limit=1000';
	}

	/**
	 * Pinned API version from the catalogue.
	 *
	 * @return string
	 */
	public function api_version(): string {
		$meta = $this->catalogue->provider_meta( $this->id() );
		return isset( $meta['version'] ) && is_string( $meta['version'] ) ? $meta['version'] : '';
	}

	/**
	 * Headers.
	 *
	 * @param string $key API key.
	 * @return array<string,string>
	 */
	protected function headers( string $key ): array {
		return array(
			'x-api-key'         => $key,
			'anthropic-version' => $this->api_version(),
			'content-type'      => 'application/json',
		);
	}

	/**
	 * Body: model, max_tokens, system, messages, output_config.
	 *
	 * @param Request    $r      Request.
	 * @param Model_Info $m      Model.
	 * @param array      $text   Rendered text.
	 * @param array|null $schema Compiled schema.
	 * @return array
	 */
	protected function body( Request $r, Model_Info $m, array $text, ?array $schema ): array {
		$body   = array(
			'model'      => $m->id,
			'max_tokens' => $r->max_output_tokens,
		);
		$system = array();
		foreach ( array( $text['system'], $text['prefix'] ) as $part ) {
			if ( '' === $part ) {
				continue;
			}
			$block = array(
				'type' => 'text',
				'text' => $part,
			);
			if ( $r->cache_prefix ) {
				$block['cache_control'] = array( 'type' => 'ephemeral' );
			}
			$system[] = $block;
		}
		if ( array() !== $system ) {
			$body['system'] = $system;
		}
		$body['messages'] = array(
			array(
				'role'    => 'user',
				'content' => array(
					array(
						'type' => 'text',
						'text' => $text['user'],
					),
				),
			),
		);
		if ( null !== $schema ) {
			$body['output_config'] = array(
				'format' => array(
					'type'   => 'json_schema',
					'schema' => $schema,
				),
			);
		}
		return $body;
	}

	/**
	 * Parses a Messages response.
	 *
	 * @param array      $data     Decoded body.
	 * @param array      $response Response.
	 * @param Model_Info $m        Requested model.
	 * @return Result
	 */
	protected function parse( array $data, array $response, Model_Info $m ): Result {
		$text = '';
		foreach ( (array) ( $data['content'] ?? array() ) as $block ) {
			if ( is_array( $block ) && 'text' === ( $block['type'] ?? '' ) && isset( $block['text'] ) && is_string( $block['text'] ) ) {
				$text = $block['text'];
				break;
			}
		}
		$stop  = is_string( $data['stop_reason'] ?? null ) ? $data['stop_reason'] : '';
		$u     = is_array( $data['usage'] ?? null ) ? $data['usage'] : array();
		$usage = Usage::from_array(
			array(
				'input'       => (int) ( $u['input_tokens'] ?? 0 ),
				'cached_read' => (int) ( $u['cache_read_input_tokens'] ?? 0 ),
				'cache_write' => (int) ( $u['cache_creation_input_tokens'] ?? 0 ),
				'output'      => (int) ( $u['output_tokens'] ?? 0 ),
			)
		);
		$model = is_string( $data['model'] ?? null ) ? $data['model'] : $m->id;
		return $this->result( $text, self::FINISH[ $stop ] ?? 'other', $usage, $model, self::header( $response, 'request-id' ) );
	}

	/**
	 * Capabilities: batch supported (WP-08, digest stage only).
	 *
	 * @return Capabilities
	 */
	public function capabilities(): Capabilities {
		$c        = parent::capabilities();
		$c->batch = true;
		return $c;
	}

	/**
	 * The sync Messages body for a request (no network). WP-08: batch params reuse it.
	 *
	 * @param Request    $r Request.
	 * @param Model_Info $m Model.
	 * @return array|\WP_Error
	 */
	public function build_params( Request $r, Model_Info $m ) {
		return $this->prepare( $r, $m );
	}

	/**
	 * Submits a Message Batch (AIP-143).
	 *
	 * @param array $requests Request[].
	 * @return Batch_Handle|\WP_Error
	 */
	public function submit_batch( array $requests ) {
		return $this->safe_call(
			function () use ( $requests ) {
				return $this->batch()->submit( $requests );
			}
		);
	}

	/**
	 * Polls a batch (JOB-122).
	 *
	 * @param Batch_Handle $handle Handle.
	 * @return Batch_Status|\WP_Error
	 */
	public function poll_batch( Batch_Handle $handle ) {
		return $this->safe_call(
			function () use ( $handle ) {
				return $this->batch()->poll( $handle );
			}
		);
	}

	/**
	 * Fetches and settles batch results (JOB-125).
	 *
	 * @param Batch_Handle $handle Handle.
	 * @return array|\WP_Error
	 */
	public function fetch_batch_results( Batch_Handle $handle ) {
		return $this->safe_call(
			function () use ( $handle ) {
				return $this->batch()->fetch( $handle );
			}
		);
	}

	/**
	 * Clock for the batch abandon rule (null = time()).
	 *
	 * @var callable|null
	 */
	private $batch_clock = null;

	/**
	 * Test seam: clock for the 48 h abandon rule.
	 *
	 * @internal tests only.
	 * @param callable $now fn(): int.
	 * @return void
	 */
	public function set_batch_clock( callable $now ): void {
		$this->batch_clock = $now;
	}

	/**
	 * Batch helper over this adapter's key-bearing sender and parser (the key never leaves send()).
	 *
	 * @return Anthropic_Batch
	 */
	private function batch(): Anthropic_Batch {
		return new Anthropic_Batch(
			$this,
			$this->guard,
			$this->ledger,
			$this->catalogue,
			function ( string $method, string $url, ?string $body, int $timeout, bool $jsonl = false ) {
				$classify = ! $jsonl ? null : function ( array $response, string $provider ) {
					// Results are JSONL, not one JSON document: any 2xx body is accepted here.
					$status = (int) ( $response['status'] ?? 0 );
					return $status >= 200 && $status < 300 ? null : $this->classify( $response, $provider );
				};
				return $this->send( $method, $url, $body, $timeout, $classify );
			},
			function ( array $message, array $response, Model_Info $m ) {
				return $this->parse( $message, $response, $m );
			},
			$this->batch_clock
		);
	}

	/**
	 * Error classification (R2 4.1; platform.claude.com/docs/en/api/errors).
	 *
	 * @param array  $response Response.
	 * @param string $provider Provider id.
	 * @return \WP_Error|null
	 */
	public function classify( array $response, string $provider ): ?\WP_Error {
		unset( $provider );
		$status = (int) ( $response['status'] ?? 0 );
		if ( $status >= 200 && $status < 300 ) {
			return self::body_is_json( $response ) ? null : $this->bad_response( $response );
		}
		$err  = self::error_object( $response );
		$type = is_string( $err['type'] ?? null ) ? $err['type'] : '';
		$code = is_string( $err['details']['error_code'] ?? null ) ? $err['details']['error_code'] : '';
		$msg  = strtolower( is_string( $err['message'] ?? null ) ? $err['message'] : '' );
		if ( 429 === $status ) {
			if ( 'enforced_spend_limit_reached' === $code || ! self::has_retry_after( $response ) ) {
				return $this->refine( $response, Errors::SPEND_CAP, '' !== $code ? $code : $type, array( 'retry_after' => null ) );
			}
			return $this->refine( $response, Errors::RATE_LIMIT, $type );
		}
		if ( 400 === $status ) {
			if ( false !== strpos( $msg, 'anthropic-version' ) ) {
				return $this->refine( $response, Errors::BAD_REQUEST, 'bad_version' );
			}
			if ( false !== strpos( $msg, 'prompt is too long' ) || false !== strpos( $msg, 'context' ) ) {
				return $this->refine( $response, Errors::CONTEXT_TOO_LONG, $type );
			}
			if ( false !== strpos( $msg, 'spend limit' ) ) {
				return $this->refine( $response, Errors::SPEND_CAP, '' !== $code ? $code : $type );
			}
			return $this->refine( $response, Errors::BAD_REQUEST, '' !== $code ? $code : $type );
		}
		if ( 404 === $status ) {
			return $this->refine( $response, Errors::MODEL_UNAVAILABLE, $type );
		}
		if ( in_array( $status, array( 500, 502, 503, 504, 529 ), true ) ) {
			return $this->refine( $response, Errors::OVERLOADED, $type );
		}
		$generic = Errors::from_http( $status, (string) ( $response['body'] ?? '' ), (array) ( $response['headers'] ?? array() ), $this->id() );
		return $this->refine( $response, (string) $generic->get_error_code(), $type );
	}
}
