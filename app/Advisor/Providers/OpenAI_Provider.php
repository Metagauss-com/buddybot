<?php
/**
 * OpenAI Responses API adapter (SRS 05 sections 2.2, 3, 4.3; AIP-004, AIP-031..034, AIP-160; D-027).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * POST /v1/responses with text.format json_schema strict. Stateless only: store false, never a
 * previous response id or conversation. No tools, no background mode, no streaming.
 */
final class OpenAI_Provider extends Http_Adapter {

	public const BASE_URL = 'https://api.openai.com';

	/**
	 * 429 error codes that mean credit, quota or spend limit (developers.openai.com error codes, 2026-12-17).
	 */
	public const SPEND_CODES = array( 'insufficient_quota', 'credit_balance_exhausted', 'organization_spend_limit_exceeded', 'project_spend_limit_exceeded', 'api_key_spend_limit_exceeded', 'organization_usage_limit_exceeded' );

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return Provider_Ids::OPENAI;
	}

	/**
	 * Brand name (not translated).
	 *
	 * @return string
	 */
	public function label(): string {
		return 'OpenAI';
	}

	/**
	 * Responses endpoint.
	 *
	 * @return string
	 */
	protected function endpoint(): string {
		return self::BASE_URL . '/v1/responses';
	}

	/**
	 * Model list.
	 *
	 * @return string
	 */
	protected function models_endpoint(): string {
		return self::BASE_URL . '/v1/models';
	}

	/**
	 * Headers.
	 *
	 * @param string $key API key.
	 * @return array<string,string>
	 */
	protected function headers( string $key ): array {
		return array(
			'Authorization' => 'Bearer ' . $key,
			'content-type'  => 'application/json',
		);
	}

	/**
	 * Body: model, instructions, input, max_output_tokens, temperature?, store, prompt_cache_key?, text.
	 *
	 * @param Request    $r      Request.
	 * @param Model_Info $m      Model.
	 * @param array      $text   Rendered text.
	 * @param array|null $schema Compiled schema.
	 * @return array
	 */
	protected function body( Request $r, Model_Info $m, array $text, ?array $schema ): array {
		$body         = array( 'model' => $m->id );
		$instructions = trim( $text['system'] . "\n\n" . $text['prefix'] );
		if ( '' !== $instructions ) {
			$body['instructions'] = $instructions;
		}
		$body['input']             = array(
			array(
				'role'    => 'user',
				'content' => array(
					array(
						'type' => 'input_text',
						'text' => $text['user'],
					),
				),
			),
		);
		$body['max_output_tokens'] = $r->max_output_tokens;
		if ( ! $m->no_temperature ) {
			$body['temperature'] = $r->temperature;
		}
		$body['store'] = false;
		if ( $r->cache_prefix ) {
			$body['prompt_cache_key'] = substr( 'dpwap-ai-' . $r->stage . '-' . $r->schema_name, 0, 64 );
		}
		if ( null !== $schema ) {
			$body['text'] = array(
				'format' => array(
					'type'   => 'json_schema',
					'name'   => $r->schema_name,
					'schema' => $schema,
					'strict' => true,
				),
			);
		}
		return $body;
	}

	/**
	 * Parses a Responses object.
	 *
	 * @param array      $data     Decoded body.
	 * @param array      $response Response.
	 * @param Model_Info $m        Requested model.
	 * @return Result
	 */
	protected function parse( array $data, array $response, Model_Info $m ): Result {
		$text    = '';
		$refusal = null;
		foreach ( (array) ( $data['output'] ?? array() ) as $item ) {
			if ( ! is_array( $item ) || 'message' !== ( $item['type'] ?? '' ) ) {
				continue;
			}
			foreach ( (array) ( $item['content'] ?? array() ) as $c ) {
				if ( ! is_array( $c ) ) {
					continue;
				}
				if ( 'output_text' === ( $c['type'] ?? '' ) && is_string( $c['text'] ?? null ) && '' === $text ) {
					$text = $c['text'];
				} elseif ( 'refusal' === ( $c['type'] ?? '' ) && null === $refusal ) {
					$refusal = is_string( $c['refusal'] ?? null ) ? $c['refusal'] : '';
				}
			}
		}
		$status = is_string( $data['status'] ?? null ) ? $data['status'] : '';
		$reason = is_string( $data['incomplete_details']['reason'] ?? null ) ? $data['incomplete_details']['reason'] : '';
		if ( null !== $refusal ) {
			$finish = 'refusal';
			$text   = $refusal;
		} elseif ( 'completed' === $status ) {
			$finish = 'complete';
		} elseif ( 'incomplete' === $status && 'max_output_tokens' === $reason ) {
			$finish = 'truncated';
		} elseif ( 'incomplete' === $status && 'content_filter' === $reason ) {
			$finish = 'filtered';
		} else {
			$finish = 'other';
		}
		$u      = is_array( $data['usage'] ?? null ) ? $data['usage'] : array();
		$cached = (int) ( $u['input_tokens_details']['cached_tokens'] ?? 0 );
		$usage  = Usage::from_array(
			array(
				// A-06-8: input_tokens includes cached tokens; Usage::$input is the uncached part.
				'input'       => max( 0, (int) ( $u['input_tokens'] ?? 0 ) - $cached ),
				'cached_read' => $cached,
				'output'      => (int) ( $u['output_tokens'] ?? 0 ),
				'reasoning'   => (int) ( $u['output_tokens_details']['reasoning_tokens'] ?? 0 ),
			)
		);
		$model  = is_string( $data['model'] ?? null ) ? $data['model'] : $m->id;
		return $this->result( $text, $finish, $usage, $model, self::header( $response, 'x-request-id' ) );
	}

	/**
	 * Error classification (developers.openai.com/api/docs/guides/error-codes).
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
		$code = is_string( $err['code'] ?? null ) ? $err['code'] : '';
		$type = is_string( $err['type'] ?? null ) ? $err['type'] : '';
		$raw  = '' !== $code ? $code : $type;
		if ( 429 === $status ) {
			if ( in_array( $code, self::SPEND_CODES, true ) || 'insufficient_quota' === $type ) {
				return $this->refine( $response, Errors::SPEND_CAP, $raw, array( 'retry_after' => null ) );
			}
			return $this->refine( $response, Errors::RATE_LIMIT, $raw );
		}
		if ( 'context_length_exceeded' === $code ) {
			return $this->refine( $response, Errors::CONTEXT_TOO_LONG, $raw );
		}
		if ( 'model_not_found' === $code || 404 === $status ) {
			return $this->refine( $response, Errors::MODEL_UNAVAILABLE, $raw );
		}
		if ( in_array( $status, array( 500, 502, 503, 504 ), true ) ) {
			return $this->refine( $response, Errors::OVERLOADED, $raw );
		}
		$generic = Errors::from_http( $status, (string) ( $response['body'] ?? '' ), (array) ( $response['headers'] ?? array() ), $this->id() );
		return $this->refine( $response, (string) $generic->get_error_code(), $raw );
	}
}
