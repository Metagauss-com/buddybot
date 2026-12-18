<?php
namespace BuddyBot\Advisor\Tests\Doubles;

require_once __DIR__ . '/NullLogger.php';

use BuddyBot\Advisor\Http\Client;
use BuddyBot\Advisor\Providers\Anthropic_Provider;
use BuddyBot\Advisor\Providers\Budget_Guard;
use BuddyBot\Advisor\Providers\Budget_Lock;
use BuddyBot\Advisor\Providers\Catalogue;
use BuddyBot\Advisor\Providers\Circuit_Breaker;
use BuddyBot\Advisor\Providers\Gemini_Provider;
use BuddyBot\Advisor\Providers\OpenAI_Compatible_Provider;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Providers\Ledger_Writer;
use BuddyBot\Advisor\Providers\OpenAI_Provider;
use BuddyBot\Advisor\Providers\Prompt_Renderer;
use BuddyBot\Advisor\Providers\Transport;
use BuddyBot\Advisor\Storage\Repository\LedgerRepository;
use BuddyBot\Advisor\Support\Secret_Store;

/**
 * Builds real adapters over a replay transport (no network; NetworkGuard stays armed).
 * Each HTTP attempt returns the current item: array( 'http' => {status, headers, body} ) or
 * array( 'throw' => 'message' ). Records every URL and args for golden-body assertions.
 */
final class AdapterKit {

	public const KEYS = array(
		'anthropic' => 'sk-ant-TEST-000000000000000000000000000000000000',
		'openai'    => 'sk-TEST-0000000000000000000000000000000000000000',
		'gemini'    => 'AIzaTEST00000000000000000000000000000',
		'compat'    => 'sk-TEST-compat-00000000000000000000000000000000',
	);

	/** WP-08: compat test settings (public IP literal: no DNS lookup and passes wp_http_validate_url (WP 7.2 refuses TEST-NET); never contacted, replay transport only). */
	public const COMPAT = array(
		'base_url'         => 'https://8.8.8.8/v1',
		'local_server'     => false,
		'schema_mode'      => 'json_schema',
		'label'            => 'Test Compat',
		'terms_url'        => '',
		'extra_headers'    => array(),
		'max_tokens_param' => 'max_tokens',
	);

	public const CLASSES = array(
		'anthropic' => Anthropic_Provider::class,
		'openai'    => OpenAI_Provider::class,
		'gemini'    => Gemini_Provider::class,
		'compat'    => OpenAI_Compatible_Provider::class,
	);

	/** @var array|null Item replayed for every attempt; a list replays in order (last repeats). */
	public $items = array();

	/** @var array[] array( url, args ) per attempt. */
	public $calls = array();

	/** @var NullLogger */
	public $logger;

	/** @var \BuddyBot\Advisor\Providers\Http_Adapter */
	public $provider;

	/** @var Transport */
	public $transport;

	/**
	 * @param string $id      anthropic|openai|gemini|compat.
	 * @param array  $items   Replay items.
	 * @param array  $options configured (bool, default true), catalogue, ids (block ids fn), logger, now, compat (settings override), keyless.
	 */
	public function __construct( $id, array $items = array(), array $options = array() ) {
		$this->items  = array_values( $items );
		$this->logger = $options['logger'] ?? new NullLogger();
		$secrets      = new Secret_Store();
		if ( 'compat' === $id ) {
			$all           = get_option( Options::PROVIDER_SETTINGS, array() );
			$all           = is_array( $all ) ? $all : array();
			$all['compat'] = array_merge( self::COMPAT, (array) ( $options['compat'] ?? array() ) );
			update_option( Options::PROVIDER_SETTINGS, $all, false );
			$tm           = get_option( Options::TIER_MODELS, array() );
			$tm           = is_array( $tm ) ? $tm : array();
			$tm['compat'] = array(
				'triage'   => 'test-compat-model',
				'analysis' => 'test-compat-model',
				'draft'    => 'test-compat-model',
			);
			update_option( Options::TIER_MODELS, $tm, false );
		}
		if ( ( $options['configured'] ?? true ) && empty( $options['keyless'] ) ) {
			$secrets->set( 'provider:' . $id, self::KEYS[ $id ] );
		} else {
			$secrets->delete( 'provider:' . $id );
		}
		$now             = $options['now'] ?? null;
		$catalogue       = $options['catalogue'] ?? new Catalogue();
		$repo            = new LedgerRepository();
		$client          = new Client( null, array( $this, 'replay' ) );
		$this->transport = new Transport(
			$client,
			function () {
			},
			function () {
				return 0.0;
			}
		);
		$renderer        = new Prompt_Renderer( $options['ids'] ?? null );
		$class           = self::CLASSES[ $id ];
		$this->provider  = new $class(
			$catalogue,
			$this->transport,
			new Budget_Guard( $repo, $catalogue, $now ),
			new Ledger_Writer( $repo, $catalogue, $now ),
			$this->logger,
			new Circuit_Breaker( $now ),
			new Budget_Lock(
				function () {
				}
			),
			$secrets,
			$renderer
		);
	}

	/**
	 * WP-09: replay-only kit (no adapter built) for non-AI callers such as Google_Transport.
	 *
	 * @param array $items Replay items.
	 * @return self
	 */
	public static function bare( array $items ) {
		$kit         = ( new \ReflectionClass( self::class ) )->newInstanceWithoutConstructor();
		$kit->items  = array_values( $items );
		$kit->calls  = array();
		$kit->logger = new NullLogger();
		return $kit;
	}

	/**
	 * Fake wp_remote_request.
	 *
	 * @param string $url  URL.
	 * @param array  $args Args.
	 * @return array|\WP_Error
	 */
	public function replay( $url, $args ) {
		$this->calls[] = array( $url, $args );
		$n             = count( $this->calls ) - 1;
		$item          = $this->items[ min( $n, count( $this->items ) - 1 ) ] ?? array( 'throw' => 'no replay item' );
		if ( isset( $item['throw'] ) ) {
			return new \WP_Error( 'http_request_failed', (string) $item['throw'] );
		}
		$h = $item['http'];
		return array(
			'response' => array( 'code' => (int) ( $h['status'] ?? 200 ) ),
			'headers'  => (array) ( $h['headers'] ?? array() ),
			'body'     => is_string( $h['body'] ?? '' ) ? (string) ( $h['body'] ?? '' ) : (string) wp_json_encode( $h['body'] ),
		);
	}

	/**
	 * Decoded JSON body of an attempt.
	 *
	 * @param int $i Attempt index.
	 * @return array
	 */
	public function body( $i = 0 ) {
		return json_decode( $this->calls[ $i ][1]['body'], true );
	}

	/**
	 * Fixture files of a provider.
	 *
	 * @param string $id Provider.
	 * @return string[]
	 */
	public static function fixtures( $id ) {
		return glob( dirname( __DIR__ ) . '/fixtures/ai/' . $id . '/*.json' );
	}

	/**
	 * Replay item of a fixture.
	 *
	 * @param array $fx Fixture.
	 * @return array
	 */
	public static function item( array $fx ) {
		return isset( $fx['throw'] ) ? array( 'throw' => $fx['throw'] ) : array( 'http' => $fx['http'] );
	}

	/**
	 * Replay items of a fixture: http_sequence (ordered multi-call, A-08-8) or the single item.
	 *
	 * @param array $fx Fixture.
	 * @return array[]
	 */
	public static function items( array $fx ) {
		if ( isset( $fx['http_sequence'] ) ) {
			$out = array();
			foreach ( $fx['http_sequence'] as $h ) {
				$out[] = isset( $h['throw'] ) ? array( 'throw' => $h['throw'] ) : array( 'http' => $h );
			}
			return $out;
		}
		return array( self::item( $fx ) );
	}

	/**
	 * Asserts method and URL suffix of each recorded call against an http_sequence (A-08-8).
	 *
	 * @param array $fx Fixture.
	 * @return string '' when every call matches, else the first mismatch.
	 */
	public function sequence_mismatch( array $fx ) {
		foreach ( (array) ( $fx['http_sequence'] ?? array() ) as $i => $h ) {
			if ( ! isset( $this->calls[ $i ] ) ) {
				return 'missing call ' . $i;
			}
			list( $url, $args ) = $this->calls[ $i ];
			if ( isset( $h['method'] ) && $h['method'] !== ( $args['method'] ?? '' ) ) {
				return 'method ' . $i;
			}
			if ( isset( $h['url_suffix'] ) && substr( $url, -strlen( $h['url_suffix'] ) ) !== $h['url_suffix'] ) {
				return 'url ' . $i . ' ' . $url;
			}
		}
		return '';
	}
}
