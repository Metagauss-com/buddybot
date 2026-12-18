<?php
namespace BuddyBot\Advisor\Tests\Doubles;

use BuddyBot\Advisor\Contracts\Logger;
use BuddyBot\Advisor\Http\Client;
use BuddyBot\Advisor\Providers\Budget_Guard;
use BuddyBot\Advisor\Providers\Budget_Lock;
use BuddyBot\Advisor\Providers\Capabilities;
use BuddyBot\Advisor\Providers\Catalogue;
use BuddyBot\Advisor\Providers\Circuit_Breaker;
use BuddyBot\Advisor\Providers\Errors;
use BuddyBot\Advisor\Providers\Ledger_Writer;
use BuddyBot\Advisor\Providers\Model_Info;
use BuddyBot\Advisor\Providers\Provider_Base;
use BuddyBot\Advisor\Providers\Request;
use BuddyBot\Advisor\Providers\Result;
use BuddyBot\Advisor\Providers\Transport;
use BuddyBot\Advisor\Providers\Usage;
use BuddyBot\Advisor\Storage\Repository\LedgerRepository;

/**
 * Scripted provider double that goes through Provider_Base::complete() (consent, circuit,
 * budget, ledger, logging), so contract tests prove the real flow (TST-010).
 *
 * Queued items, in order:
 * - array( 'text' => ..., 'json' => ..., 'usage' => array(...), 'finish_reason' => ..., 'model' => ..., 'request_id' => ... )
 * - array( 'error' => 'dpwap_ai_rate_limit', 'usage' => array(...)|null, 'status' => 429 )
 * - array( 'http' => array( 'status', 'headers', 'body' ) ) or array( 'throw' => 'message' ): sent through the
 *   real Transport and Http\Client with a fake transport; the body is JSON { text, json, usage, finish_reason, model }.
 * An empty queue throws inside do_complete(); complete() turns that into dpwap_ai_internal.
 */
class FakeProvider extends Provider_Base {

	/** @var array */
	private $queue;

	/** @var array */
	private $calls = array();

	/** @var string */
	private $id;

	/** @var bool */
	private $configured;

	/** @var array|null Current HTTP fixture for the fake transport. */
	private $http = null;

	/** @var int HTTP attempts made through the real Transport. */
	public $http_calls = 0;

	/**
	 * @param array $queued  Queued responses.
	 * @param array $options id, configured, catalogue, guard, writer, logger, breaker, lock, now.
	 */
	public function __construct( array $queued = array(), array $options = array() ) {
		$this->queue      = array_values( $queued );
		$this->id         = $options['id'] ?? 'anthropic';
		$this->configured = $options['configured'] ?? true;
		$now              = $options['now'] ?? null;
		$catalogue        = $options['catalogue'] ?? new Catalogue();
		$repo             = $options['repo'] ?? new LedgerRepository();
		$client           = new Client(
			null,
			function ( $url, $args ) {
				unset( $url, $args );
				++$this->http_calls;
				$h = $this->http;
				if ( isset( $h['throw'] ) ) {
					return new \WP_Error( 'http_request_failed', (string) $h['throw'] );
				}
				return array(
					'response' => array( 'code' => (int) ( $h['status'] ?? 200 ) ),
					'headers'  => (array) ( $h['headers'] ?? array() ),
					'body'     => is_string( $h['body'] ?? '' ) ? (string) ( $h['body'] ?? '' ) : (string) wp_json_encode( $h['body'] ),
				);
			}
		);
		parent::__construct(
			$catalogue,
			new Transport(
				$client,
				function () {
				}
			),
			$options['guard'] ?? new Budget_Guard( $repo, $catalogue, $now ),
			$options['writer'] ?? new Ledger_Writer( $repo, $catalogue, $now ),
			$options['logger'] ?? new NullLogger(),
			$options['breaker'] ?? new Circuit_Breaker( $now ),
			$options['lock'] ?? new Budget_Lock(
				function () {
				}
			)
		);
	}

	public function queue( array $response ): void {
		$this->queue[] = $response;
	}

	/**
	 * Requests that reached the adapter (after consent, circuit and budget).
	 *
	 * @return Request[]
	 */
	public function calls(): array {
		return $this->calls;
	}

	public function id(): string {
		return $this->id;
	}

	public function label(): string {
		return 'Fake';
	}

	public function capabilities(): Capabilities {
		return Capabilities::from_array( array( 'json_schema' => true ) );
	}

	public function is_configured(): bool {
		return $this->configured;
	}

	public function test_connection() {
		return true;
	}

	protected function do_complete( Request $request, Model_Info $model ) {
		$this->calls[] = $request;
		if ( empty( $this->queue ) ) {
			throw new \UnderflowException( 'FakeProvider has no queued response.' );
		}
		$item = array_shift( $this->queue );
		if ( isset( $item['http'] ) || isset( $item['throw'] ) ) {
			$this->http = isset( $item['throw'] ) ? array( 'throw' => $item['throw'] ) : $item['http'];
			$resp       = $this->transport->send( $this->id, 'POST', 'https://127.0.0.1/fake/v1/complete', array( 'body' => wp_json_encode( array( 'model' => $model->id ) ) ), array( 'allow_local' => true ) );
			if ( $resp instanceof \WP_Error ) {
				return $resp;
			}
			$item = json_decode( $resp['body'], true );
			if ( ! is_array( $item ) ) {
				return Errors::make( Errors::JSON_INVALID, $this->id, array( 'raw_code' => 'body_not_json' ) );
			}
		}
		if ( isset( $item['error'] ) ) {
			return Errors::make(
				(string) $item['error'],
				$this->id,
				array(
					'usage'  => isset( $item['usage'] ) ? Usage::from_array( (array) $item['usage'] ) : null,
					'status' => $item['status'] ?? null,
				)
			);
		}
		return self::to_result( $item, $model );
	}

	/**
	 * Array -> Result adapter; maps finish reasons to the 6.1 errors the adapters will return.
	 *
	 * @param array      $item  Item.
	 * @param Model_Info $model Model.
	 * @return Result|\WP_Error
	 */
	public static function to_result( array $item, Model_Info $model ) {
		$raw    = (string) ( $item['finish_reason'] ?? 'complete' );
		$map    = array( 'end_turn' => 'complete', 'stop' => 'complete', 'max_tokens' => 'truncated', 'length' => 'truncated', 'content_filter' => 'filtered' );
		$finish = Result::normalise_finish( $map[ $raw ] ?? $raw );
		$usage  = isset( $item['usage'] ) ? Usage::from_array( (array) $item['usage'] ) : null;
		if ( 'truncated' === $finish || 'refusal' === $finish ) {
			return Errors::make( 'truncated' === $finish ? Errors::TRUNCATED : Errors::REFUSAL, $model->provider, array( 'usage' => $usage ) );
		}
		if ( array_key_exists( 'json', $item ) && ! is_array( $item['json'] ) ) {
			return Errors::make( Errors::JSON_INVALID, $model->provider, array( 'usage' => $usage ) );
		}
		$r                = new Result();
		$r->raw_text      = (string) ( $item['text'] ?? '' );
		$r->json          = isset( $item['json'] ) && is_array( $item['json'] ) ? $item['json'] : null;
		$r->finish_reason = $finish;
		$r->model         = (string) ( $item['model'] ?? '' );
		$r->request_id    = (string) ( $item['request_id'] ?? '' );
		$r->usage         = $usage;
		return $r;
	}
}
