<?php
/**
 * Google Gemini generateContent adapter (SRS 05 section 2.3; AIP-004, AIP-031..034, AIP-122, AIP-160).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * POST /v1beta/models/{model}:generateContent. The key goes only in the x-goog-api-key header,
 * never in the URL. Implicit caching only (no cachedContent objects); no tools, no grounding,
 * no files; thought parts never reach raw_text. Batch is not supported in v1 (A-08-6).
 */
final class Gemini_Provider extends Http_Adapter {

	public const BASE_URL       = 'https://generativelanguage.googleapis.com';
	public const MODEL_PATTERN  = '/^[A-Za-z0-9._-]{1,128}$/';
	public const DEFAULT_FIELD  = 'responseJsonSchema';
	public const FINISH         = array(
		'STOP'               => 'complete',
		'MAX_TOKENS'         => 'truncated',
		'SAFETY'             => 'filtered',
		'RECITATION'         => 'filtered',
		'PROHIBITED_CONTENT' => 'filtered',
		'BLOCKLIST'          => 'filtered',
		'SPII'               => 'filtered',
	);
	public const FREE_TIER_NOTE = 'gemini_free_tier';

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return Provider_Ids::GEMINI;
	}

	/**
	 * Brand name (not translated).
	 *
	 * @return string
	 */
	public function label(): string {
		return 'Google Gemini';
	}

	/**
	 * Not used directly (the model is part of the path); see endpoint_for().
	 *
	 * @return string
	 */
	protected function endpoint(): string {
		return self::BASE_URL . '/v1beta/models';
	}

	/**
	 * Generation URL; the model id is validated before it enters the path.
	 *
	 * @param Model_Info $m Model.
	 * @return string|\WP_Error
	 */
	protected function endpoint_for( Model_Info $m ) {
		if ( 1 !== preg_match( self::MODEL_PATTERN, $m->id ) || false !== strpos( $m->id, '..' ) ) {
			return Errors::make( Errors::BAD_REQUEST, $this->id(), array( 'raw_code' => 'bad_model_id' ) );
		}
		return self::BASE_URL . '/v1beta/models/' . rawurlencode( $m->id ) . ':generateContent';
	}

	/**
	 * Model list.
	 *
	 * @return string
	 */
	protected function models_endpoint(): string {
		return self::BASE_URL . '/v1beta/models?pageSize=1000';
	}

	/**
	 * Headers (key only here).
	 *
	 * @param string $key API key.
	 * @return array<string,string>
	 */
	protected function headers( string $key ): array {
		return array(
			'x-goog-api-key' => $key,
			'content-type'   => 'application/json',
		);
	}

	/**
	 * Capabilities: implicit cache only, no batch in v1.
	 *
	 * @return Capabilities
	 */
	public function capabilities(): Capabilities {
		$c        = parent::capabilities();
		$c->batch = false;
		return $c;
	}

	/**
	 * Static free-tier note for the connection screen (R2 6.3; no detection, no network).
	 *
	 * @return string
	 */
	public static function free_tier_warning(): string {
		return __( 'Google may use prompts sent with a free-tier Gemini key to improve its products. Use a key from a billed project for site content.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
	}

	/**
	 * Body: systemInstruction, contents, generationConfig (fixed key order).
	 *
	 * @param Request    $r      Request.
	 * @param Model_Info $m      Model.
	 * @param array      $text   Rendered text.
	 * @param array|null $schema Compiled schema.
	 * @return array
	 */
	protected function body( Request $r, Model_Info $m, array $text, ?array $schema ): array {
		$body   = array();
		$system = trim( $text['system'] . "\n\n" . $text['prefix'] );
		if ( '' !== $system ) {
			$body['systemInstruction'] = array( 'parts' => array( array( 'text' => $system ) ) );
		}
		$body['contents'] = array(
			array(
				'role'  => 'user',
				'parts' => array( array( 'text' => $text['user'] ) ),
			),
		);
		$config           = array();
		if ( null !== $schema ) {
			$config['responseMimeType'] = 'application/json';
			$config[ null === $m->schema_field ? self::DEFAULT_FIELD : $m->schema_field ] = $schema;
		}
		$config['maxOutputTokens'] = $r->max_output_tokens;
		if ( ! $m->no_temperature ) {
			$config['temperature'] = $r->temperature;
		}
		$body['generationConfig'] = $config;
		return $body;
	}

	/**
	 * Parses a GenerateContentResponse.
	 *
	 * @param array      $data     Decoded body.
	 * @param array      $response Response.
	 * @param Model_Info $m        Requested model.
	 * @return Result
	 */
	protected function parse( array $data, array $response, Model_Info $m ): Result {
		$u      = is_array( $data['usageMetadata'] ?? null ) ? $data['usageMetadata'] : array();
		$cached = (int) ( $u['cachedContentTokenCount'] ?? 0 );
		$think  = (int) ( $u['thoughtsTokenCount'] ?? 0 );
		$usage  = Usage::from_array(
			array(
				// promptTokenCount includes cached tokens; Usage::$input is the uncached part.
				'input'       => max( 0, (int) ( $u['promptTokenCount'] ?? 0 ) - $cached ),
				'cached_read' => $cached,
				// AIP-122: thinking tokens are billed as output.
				'output'      => (int) ( $u['candidatesTokenCount'] ?? 0 ) + $think,
				'reasoning'   => $think,
			)
		);
		$model  = is_string( $data['modelVersion'] ?? null ) ? $data['modelVersion'] : $m->id;
		$req_id = self::header( $response, 'x-goog-request-id' );
		if ( '' === $req_id && is_string( $data['responseId'] ?? null ) ) {
			$req_id = substr( (string) preg_replace( '/[^A-Za-z0-9._:\-]/', '', $data['responseId'] ), 0, 100 );
		}
		$cands = is_array( $data['candidates'] ?? null ) ? $data['candidates'] : array();
		if ( array() === $cands || ! is_array( $cands[0] ?? null ) ) {
			$finish = isset( $data['promptFeedback']['blockReason'] ) ? 'filtered' : 'other';
			return $this->result( '', $finish, $usage, $model, $req_id );
		}
		$text = '';
		foreach ( (array) ( $cands[0]['content']['parts'] ?? array() ) as $part ) {
			if ( is_array( $part ) && empty( $part['thought'] ) && isset( $part['text'] ) && is_string( $part['text'] ) ) {
				$text .= $part['text'];
			}
		}
		$reason = is_string( $cands[0]['finishReason'] ?? null ) ? $cands[0]['finishReason'] : '';
		return $this->result( $text, self::FINISH[ $reason ] ?? 'other', $usage, $model, $req_id );
	}

	/**
	 * Model list shape: models[].name = "models/<id>".
	 *
	 * @param array $data Decoded body.
	 * @return array{ids:string[],partial:bool}|null
	 */
	protected function model_ids_from( array $data ): ?array {
		if ( ! isset( $data['models'] ) || ! is_array( $data['models'] ) ) {
			return null;
		}
		$ids = array();
		foreach ( $data['models'] as $row ) {
			if ( is_array( $row ) && isset( $row['name'] ) && is_string( $row['name'] ) ) {
				$name  = 0 === strpos( $row['name'], 'models/' ) ? substr( $row['name'], 7 ) : $row['name'];
				$ids[] = substr( $name, 0, 128 );
			}
		}
		return array(
			'ids'     => $ids,
			'partial' => ! empty( $data['nextPageToken'] ),
		);
	}

	/**
	 * Error classification (Gemini API errors; google.rpc status strings).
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
		$err    = self::error_object( $response );
		$rpc    = is_string( $err['status'] ?? null ) ? $err['status'] : '';
		$reason = '';
		$delay  = null;
		foreach ( (array) ( $err['details'] ?? array() ) as $d ) {
			if ( ! is_array( $d ) ) {
				continue;
			}
			if ( '' === $reason && is_string( $d['reason'] ?? null ) ) {
				$reason = $d['reason'];
			}
			if ( null === $delay && is_string( $d['retryDelay'] ?? null ) && 1 === preg_match( '/^(\d+)(?:\.\d+)?s$/', $d['retryDelay'], $mm ) ) {
				$delay = (int) $mm[1];
			}
		}
		$raw = '' !== $reason ? $reason : $rpc;
		$msg = strtolower( is_string( $err['message'] ?? null ) ? $err['message'] : '' );
		if ( 'API_KEY_INVALID' === $reason || 401 === $status || 403 === $status || 'PERMISSION_DENIED' === $rpc || 'UNAUTHENTICATED' === $rpc ) {
			return $this->refine( $response, Errors::AUTH, $raw );
		}
		if ( 402 === $status ) {
			return $this->refine( $response, Errors::SPEND_CAP, $raw, array( 'retry_after' => null ) );
		}
		if ( 429 === $status || 'RESOURCE_EXHAUSTED' === $rpc ) {
			$extra = self::has_retry_after( $response ) || null === $delay ? array() : array( 'retry_after' => $delay );
			return $this->refine( $response, Errors::RATE_LIMIT, $raw, $extra );
		}
		if ( 404 === $status ) {
			return $this->refine( $response, Errors::MODEL_UNAVAILABLE, $raw );
		}
		if ( in_array( $status, array( 500, 502, 503, 504 ), true ) ) {
			return $this->refine( $response, Errors::OVERLOADED, $raw );
		}
		if ( 400 === $status && ( false !== strpos( $msg, 'token count' ) || false !== strpos( $msg, 'too long' ) ) ) {
			return $this->refine( $response, Errors::CONTEXT_TOO_LONG, $raw );
		}
		$generic = Errors::from_http( $status, (string) ( $response['body'] ?? '' ), (array) ( $response['headers'] ?? array() ), $this->id() );
		return $this->refine( $response, (string) $generic->get_error_code(), $raw );
	}
}
