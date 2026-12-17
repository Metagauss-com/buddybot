<?php
namespace DPWAP\AIAdvisor\Tests\Doubles;

require_once __DIR__ . '/NullLogger.php';

use DPWAP\AIAdvisor\Http\Client;
use DPWAP\AIAdvisor\Providers\Anthropic_Provider;
use DPWAP\AIAdvisor\Providers\Budget_Guard;
use DPWAP\AIAdvisor\Providers\Budget_Lock;
use DPWAP\AIAdvisor\Providers\Catalogue;
use DPWAP\AIAdvisor\Providers\Circuit_Breaker;
use DPWAP\AIAdvisor\Providers\Ledger_Writer;
use DPWAP\AIAdvisor\Providers\OpenAI_Provider;
use DPWAP\AIAdvisor\Providers\Prompt_Renderer;
use DPWAP\AIAdvisor\Providers\Transport;
use DPWAP\AIAdvisor\Storage\Repository\LedgerRepository;
use DPWAP\AIAdvisor\Support\Secret_Store;

/**
 * Builds real adapters over a replay transport (no network; NetworkGuard stays armed).
 * Each HTTP attempt returns the current item: array( 'http' => {status, headers, body} ) or
 * array( 'throw' => 'message' ). Records every URL and args for golden-body assertions.
 */
final class AdapterKit {

	public const KEYS = array(
		'anthropic' => 'sk-ant-TEST-000000000000000000000000000000000000',
		'openai'    => 'sk-TEST-0000000000000000000000000000000000000000',
	);

	/** @var array|null Item replayed for every attempt; a list replays in order (last repeats). */
	public $items = array();

	/** @var array[] array( url, args ) per attempt. */
	public $calls = array();

	/** @var NullLogger */
	public $logger;

	/** @var \DPWAP\AIAdvisor\Providers\Http_Adapter */
	public $provider;

	/** @var Transport */
	public $transport;

	/**
	 * @param string $id      anthropic|openai.
	 * @param array  $items   Replay items.
	 * @param array  $options configured (bool, default true), catalogue, ids (block ids fn), logger, now.
	 */
	public function __construct( $id, array $items = array(), array $options = array() ) {
		$this->items  = array_values( $items );
		$this->logger = $options['logger'] ?? new NullLogger();
		$secrets      = new Secret_Store();
		if ( $options['configured'] ?? true ) {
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
		$class           = 'anthropic' === $id ? Anthropic_Provider::class : OpenAI_Provider::class;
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
}
