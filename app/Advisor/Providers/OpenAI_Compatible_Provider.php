<?php
/**
 * OpenAI-compatible Chat Completions adapter (SRS 05 section 2.4; AIP-010, AIP-011, AIP-114, AIP-121).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

use BuddyBot\Advisor\Http\Client;
use BuddyBot\Advisor\Storage\Options;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * POST {base_url}/chat/completions. Settings live in provider_settings.compat (A-08-2: extra header
 * values are not secrets; credential-like header names are refused). The Bearer key, when stored,
 * is set last and cannot be overridden. Local servers: only Http\Client::LOCAL_HOSTS over http
 * (A-08-3). Link-local / metadata / unspecified IP literals are refused even for local servers.
 * Schema mode steps down once per call on a 400 that names response_format/json_schema (AIP-010).
 */
final class OpenAI_Compatible_Provider extends Http_Adapter {

	public const MODES          = array( 'json_schema', 'json_object', 'prompt_only' );
	public const MAX_HEADERS    = 3;
	public const HEADER_NAME    = '/^[A-Za-z][A-Za-z0-9-]{0,40}$/';
	public const HEADER_DENY    = '/(auth|key|token|secret|cookie|session|host|content-length|transfer-encoding)/i';
	public const HEADER_MAX_LEN = 200;
	public const TOKEN_PARAMS   = array( 'max_tokens', 'max_completion_tokens' );
	public const SCHEMA_PREFIX  = "Return only a JSON object that matches this JSON Schema:\n";
	public const DOWNGRADE_CODE = 'schema_mode_rejected';
	public const DEFAULTS       = array(
		'base_url'         => '',
		'local_server'     => false,
		'schema_mode'      => 'json_schema',
		'label'            => '',
		'terms_url'        => '',
		'extra_headers'    => array(),
		'max_tokens_param' => 'max_tokens',
	);

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return Provider_Ids::COMPAT;
	}

	/**
	 * Admin-typed label (fallback "OpenAI-compatible"; brand-like, not translated).
	 *
	 * @return string
	 */
	public function label(): string {
		$l = self::settings()['label'];
		return '' === $l ? 'OpenAI-compatible' : $l;
	}

	/**
	 * Normalised provider_settings.compat.
	 *
	 * @return array
	 */
	public static function settings(): array {
		$all = get_option( Options::PROVIDER_SETTINGS, array() );
		$raw = is_array( $all ) && is_array( $all['compat'] ?? null ) ? $all['compat'] : array();
		$s   = array_merge( self::DEFAULTS, array_intersect_key( $raw, self::DEFAULTS ) );
		return array(
			'base_url'         => is_string( $s['base_url'] ) ? $s['base_url'] : '',
			'local_server'     => true === $s['local_server'],
			'schema_mode'      => in_array( $s['schema_mode'], self::MODES, true ) ? $s['schema_mode'] : 'json_schema',
			'label'            => is_string( $s['label'] ) ? substr( sanitize_text_field( $s['label'] ), 0, 60 ) : '',
			'terms_url'        => is_string( $s['terms_url'] ) ? $s['terms_url'] : '',
			'extra_headers'    => is_array( $s['extra_headers'] ) ? $s['extra_headers'] : array(),
			'max_tokens_param' => in_array( $s['max_tokens_param'], self::TOKEN_PARAMS, true ) ? $s['max_tokens_param'] : 'max_tokens',
		);
	}

	/**
	 * Base URL check (AIP-011). Runs on REST save and before every call; Http\Client stays the last guard.
	 *
	 * @param string $url          Base URL.
	 * @param bool   $local_server Local server flag.
	 * @return true|\WP_Error dpwap_ai_bad_request with raw_code = reason.
	 */
	public static function validate_base_url( string $url, bool $local_server ) {
		$reason = self::url_problem( $url, $local_server );
		return '' === $reason ? true : Errors::make( Errors::BAD_REQUEST, Provider_Ids::COMPAT, array( 'raw_code' => $reason ) );
	}

	/**
	 * Reason a base URL is refused, '' when fine.
	 *
	 * @param string $url          URL.
	 * @param bool   $local_server Local flag.
	 * @return string
	 */
	private static function url_problem( string $url, bool $local_server ): string {
		if ( '' === $url || strlen( $url ) > 300 ) {
			return 'base_url_missing';
		}
		$p = wp_parse_url( $url );
		if ( ! is_array( $p ) || empty( $p['scheme'] ) || empty( $p['host'] ) ) {
			return 'base_url_invalid';
		}
		if ( isset( $p['user'] ) || isset( $p['pass'] ) || isset( $p['query'] ) || isset( $p['fragment'] ) || false !== strpos( $url, '?' ) || false !== strpos( $url, '#' ) ) {
			return 'base_url_parts';
		}
		$scheme = strtolower( $p['scheme'] );
		$host   = strtolower( trim( $p['host'], '[]' ) );
		if ( self::blocked_ip( $host ) ) {
			return 'base_url_blocked_ip';
		}
		if ( $local_server && in_array( $host, Client::LOCAL_HOSTS, true ) ) {
			return in_array( $scheme, array( 'http', 'https' ), true ) ? '' : 'base_url_scheme';
		}
		if ( 'https' !== $scheme ) {
			return 'base_url_insecure';
		}
		return wp_http_validate_url( $url ) ? '' : 'base_url_unsafe';
	}

	/**
	 * IP literal in 169.254.0.0/16, 0.0.0.0/8, fe80::/10 or fd00::/8 (cloud metadata, unspecified, link-local, ULA).
	 *
	 * @param string $host Host.
	 * @return bool
	 */
	private static function blocked_ip( string $host ): bool {
		if ( false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return 0 === strpos( $host, '169.254.' ) || 0 === strpos( $host, '0.' );
		}
		if ( false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$bin = inet_pton( $host );
			if ( false === $bin ) {
				return true;
			}
			$b0 = ord( $bin[0] );
			$b1 = ord( $bin[1] );
			return 0xfd === $b0 || ( 0xfe === $b0 && 0x80 === ( $b1 & 0xc0 ) ) || str_repeat( "\0", 16 ) === $bin;
		}
		return false;
	}

	/**
	 * Valid extra headers or the name of the first bad one.
	 *
	 * @param mixed $headers Headers map.
	 * @return array|string Clean map, or the refused header name/reason.
	 */
	public static function clean_headers( $headers ) {
		if ( ! is_array( $headers ) ) {
			return 'extra_headers';
		}
		if ( count( $headers ) > self::MAX_HEADERS ) {
			return 'too_many';
		}
		$out = array();
		foreach ( $headers as $name => $value ) {
			if ( ! is_string( $name ) || 1 !== preg_match( self::HEADER_NAME, $name ) || 1 === preg_match( self::HEADER_DENY, $name ) ) {
				return is_string( $name ) ? substr( sanitize_key( $name ), 0, 40 ) : 'name';
			}
			if ( ! is_string( $value ) || strlen( $value ) > self::HEADER_MAX_LEN || 1 === preg_match( '/[\r\n\0]/', $value ) ) {
				return substr( sanitize_key( $name ), 0, 40 );
			}
			$out[ $name ] = $value;
		}
		return $out;
	}

	/**
	 * Configured: base URL set and (key stored/defined or local server). No network.
	 *
	 * @return bool
	 */
	public function is_configured(): bool {
		$s = self::settings();
		if ( '' === $s['base_url'] ) {
			return false;
		}
		return $s['local_server'] || parent::is_configured();
	}

	/**
	 * A local server needs no key.
	 *
	 * @return bool
	 */
	protected function key_required(): bool {
		return ! self::settings()['local_server'];
	}

	/**
	 * Capabilities: schema only in json_schema mode; no cache, no batch.
	 *
	 * @return Capabilities
	 */
	public function capabilities(): Capabilities {
		$c               = parent::capabilities();
		$c->json_schema  = 'json_schema' === self::settings()['schema_mode'];
		$c->prompt_cache = false;
		$c->batch        = false;
		return $c;
	}

	/**
	 * Data for the consent line (WP-18): host, label, terms URL.
	 *
	 * @return array{host:string,label:string,terms_url:string}
	 */
	public function consent_meta(): array {
		$s    = self::settings();
		$host = wp_parse_url( $s['base_url'], PHP_URL_HOST );
		return array(
			'host'      => is_string( $host ) ? strtolower( $host ) : '',
			'label'     => $this->label(),
			'terms_url' => $s['terms_url'],
		);
	}

	/**
	 * Chat completions URL.
	 *
	 * @return string
	 */
	protected function endpoint(): string {
		return rtrim( self::settings()['base_url'], '/' ) . '/chat/completions';
	}

	/**
	 * Model list URL.
	 *
	 * @return string
	 */
	protected function models_endpoint(): string {
		return rtrim( self::settings()['base_url'], '/' ) . '/models';
	}

	/**
	 * Local servers may use http on LOCAL_HOSTS only (Http\Client enforces the host list).
	 *
	 * @return array
	 */
	protected function purpose(): array {
		$p = parent::purpose();
		if ( self::settings()['local_server'] ) {
			$p['allow_local'] = true;
		}
		return $p;
	}

	/**
	 * Headers: content type, extra headers, then Bearer (cannot be overridden).
	 *
	 * @param string $key API key ('' for a keyless local server).
	 * @return array<string,string>
	 */
	protected function headers( string $key ): array {
		$h     = array( 'content-type' => 'application/json' );
		$extra = self::clean_headers( self::settings()['extra_headers'] );
		if ( is_array( $extra ) ) {
			foreach ( $extra as $name => $value ) {
				$h[ $name ] = $value;
			}
		}
		if ( '' !== $key ) {
			$h['Authorization'] = 'Bearer ' . $key;
		}
		return $h;
	}

	/**
	 * Validates the URL, sends; on a schema-mode 400 steps the mode down once, saves it, retries once.
	 *
	 * @param Request    $r Request.
	 * @param Model_Info $m Model.
	 * @return Result|\WP_Error
	 */
	protected function do_complete( Request $r, Model_Info $m ) {
		$s  = self::settings();
		$ok = self::validate_base_url( $s['base_url'], $s['local_server'] );
		if ( $ok instanceof \WP_Error ) {
			return $ok;
		}
		$out = parent::do_complete( $r, $m );
		if ( ! $out instanceof \WP_Error || array() === $r->json_schema || ! self::is_schema_rejection( $out ) ) {
			return $out;
		}
		$from = $s['schema_mode'];
		$i    = array_search( $from, self::MODES, true );
		$next = false === $i ? null : ( self::MODES[ $i + 1 ] ?? null );
		if ( null === $next ) {
			return $out;
		}
		$all                   = get_option( Options::PROVIDER_SETTINGS, array() );
		$all                   = is_array( $all ) ? $all : array();
		$compat                = is_array( $all['compat'] ?? null ) ? $all['compat'] : array();
		$compat['schema_mode'] = $next;
		$all['compat']         = $compat;
		update_option( Options::PROVIDER_SETTINGS, $all, false );
		Provider_Log::write(
			'info',
			'Schema mode stepped down for the OpenAI-compatible service.',
			array(
				'provider' => $this->id(),
				'from'     => $from,
				'to'       => $next,
			),
			$this->logger
		);
		return parent::do_complete( $r, $m );
	}

	/**
	 * Error is the AIP-010 schema rejection.
	 *
	 * @param \WP_Error $e Error.
	 * @return bool
	 */
	private static function is_schema_rejection( \WP_Error $e ): bool {
		$data = (array) $e->get_error_data();
		return Errors::BAD_REQUEST === $e->get_error_code() && self::DOWNGRADE_CODE === ( $data['raw_code'] ?? '' );
	}

	/**
	 * Body per schema mode (fixed key order).
	 *
	 * @param Request    $r      Request.
	 * @param Model_Info $m      Model.
	 * @param array      $text   Rendered text.
	 * @param array|null $schema Compiled schema.
	 * @return array
	 */
	protected function body( Request $r, Model_Info $m, array $text, ?array $schema ): array {
		$s      = self::settings();
		$mode   = $s['schema_mode'];
		$system = trim( $text['system'] . "\n\n" . $text['prefix'] );
		if ( null !== $schema && 'json_schema' !== $mode ) {
			$system = trim( $system . "\n\n" . self::SCHEMA_PREFIX . wp_json_encode( $schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
		}
		$messages = array();
		if ( '' !== $system ) {
			$messages[] = array(
				'role'    => 'system',
				'content' => $system,
			);
		}
		$messages[]                     = array(
			'role'    => 'user',
			'content' => $text['user'],
		);
		$body                           = array(
			'model'    => $m->id,
			'messages' => $messages,
		);
		$body[ $s['max_tokens_param'] ] = $r->max_output_tokens;
		if ( ! $m->no_temperature ) {
			$body['temperature'] = $r->temperature;
		}
		if ( null !== $schema && 'json_schema' === $mode ) {
			$body['response_format'] = array(
				'type'        => 'json_schema',
				'json_schema' => array(
					'name'   => '' === $r->schema_name ? 'response' : $r->schema_name,
					'schema' => $schema,
					'strict' => true,
				),
			);
		} elseif ( null !== $schema && 'json_object' === $mode ) {
			$body['response_format'] = array( 'type' => 'json_object' );
		}
		return $body;
	}

	/**
	 * Parses a chat.completion object; missing usage -> usage null + meta usage_missing (AIP-121).
	 *
	 * @param array      $data     Decoded body.
	 * @param array      $response Response.
	 * @param Model_Info $m        Requested model.
	 * @return Result
	 */
	protected function parse( array $data, array $response, Model_Info $m ): Result {
		$choice = is_array( $data['choices'][0] ?? null ) ? $data['choices'][0] : array();
		$msg    = is_array( $choice['message'] ?? null ) ? $choice['message'] : array();
		$text   = is_string( $msg['content'] ?? null ) ? $msg['content'] : '';
		$reason = is_string( $choice['finish_reason'] ?? null ) ? $choice['finish_reason'] : '';
		$map    = array(
			'stop'           => 'complete',
			'length'         => 'truncated',
			'content_filter' => 'filtered',
		);
		$finish = $map[ $reason ] ?? 'other';
		if ( is_string( $msg['refusal'] ?? null ) && '' !== $msg['refusal'] ) {
			$finish = 'refusal';
			$text   = $msg['refusal'];
		}
		$u       = is_array( $data['usage'] ?? null ) ? $data['usage'] : null;
		$missing = null === $u || ! isset( $u['prompt_tokens'] );
		$cached  = $missing ? 0 : (int) ( $u['prompt_tokens_details']['cached_tokens'] ?? 0 );
		$usage   = Usage::from_array(
			$missing ? array() : array(
				'input'       => max( 0, (int) $u['prompt_tokens'] - $cached ),
				'cached_read' => $cached,
				'output'      => (int) ( $u['completion_tokens'] ?? 0 ),
				'reasoning'   => (int) ( $u['completion_tokens_details']['reasoning_tokens'] ?? 0 ),
			)
		);
		$model   = is_string( $data['model'] ?? null ) && '' !== $data['model'] ? $data['model'] : $m->id;
		$req_id  = self::header( $response, 'x-request-id' );
		if ( '' === $req_id && is_string( $data['id'] ?? null ) ) {
			$req_id = substr( (string) preg_replace( '/[^A-Za-z0-9._:\-]/', '', $data['id'] ), 0, 100 );
		}
		$result = $this->result( $text, $finish, $usage, $model, $req_id );
		if ( $missing ) {
			// WP-06 settle estimates output from the text and input from the reservation (AIP-121).
			$result->usage                 = null;
			$result->cost_estimated        = true;
			$result->meta['usage_missing'] = true;
		}
		return $result;
	}

	/**
	 * Error classification: generic table plus the AIP-010 schema rejection.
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
		if ( 400 === $status ) {
			$body = strtolower( (string) ( $response['body'] ?? '' ) );
			if ( false !== strpos( $body, 'response_format' ) || false !== strpos( $body, 'json_schema' ) ) {
				return $this->refine( $response, Errors::BAD_REQUEST, self::DOWNGRADE_CODE );
			}
			if ( 'context_length_exceeded' === $code ) {
				return $this->refine( $response, Errors::CONTEXT_TOO_LONG, $raw );
			}
		}
		if ( 429 === $status && in_array( $code, OpenAI_Provider::SPEND_CODES, true ) ) {
			return $this->refine( $response, Errors::SPEND_CAP, $raw, array( 'retry_after' => null ) );
		}
		$generic = Errors::from_http( $status, (string) ( $response['body'] ?? '' ), (array) ( $response['headers'] ?? array() ), $this->id() );
		return $this->refine( $response, (string) $generic->get_error_code(), $raw );
	}

	/**
	 * Admin-entered prices as catalogue rows through dpwap_ai_model_catalogue (A-08-11).
	 *
	 * @param array $catalogue Public catalogue.
	 * @return array
	 */
	public static function add_price_rows( $catalogue ) {
		if ( ! is_array( $catalogue ) ) {
			return $catalogue;
		}
		$all    = get_option( Options::PROVIDER_SETTINGS, array() );
		$prices = is_array( $all ) && is_array( $all['compat']['prices'] ?? null ) ? $all['compat']['prices'] : array();
		$models = get_option( Options::TIER_MODELS, array() );
		$ids    = is_array( $models ) && is_array( $models['compat'] ?? null ) ? array_unique( array_filter( $models['compat'], 'is_string' ) ) : array();
		if ( ! isset( $prices['in'], $prices['out'] ) || ! is_int( $prices['in'] ) || ! is_int( $prices['out'] ) || array() === $ids ) {
			return $catalogue;
		}
		$rows = is_array( $catalogue['models'] ?? null ) ? $catalogue['models'] : array();
		foreach ( $ids as $id ) {
			$rows[] = array(
				'id'          => $id,
				'provider'    => Provider_Ids::COMPAT,
				'label'       => $id,
				'price_in'    => max( 0, $prices['in'] ),
				'price_out'   => max( 0, $prices['out'] ),
				'price_known' => true,
				'notes'       => 'admin entered',
			);
		}
		$catalogue['models'] = $rows;
		return $catalogue;
	}
}
