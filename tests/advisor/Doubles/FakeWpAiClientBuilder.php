<?php
namespace BuddyBot\Advisor\Tests\Doubles;

require_once __DIR__ . '/NullLogger.php';

use BuddyBot\Advisor\Providers\Budget_Guard;
use BuddyBot\Advisor\Providers\Budget_Lock;
use BuddyBot\Advisor\Providers\Catalogue;
use BuddyBot\Advisor\Providers\Circuit_Breaker;
use BuddyBot\Advisor\Providers\Ledger_Writer;
use BuddyBot\Advisor\Providers\Prompt_Renderer;
use BuddyBot\Advisor\Providers\Transport;
use BuddyBot\Advisor\Providers\WP_Client_Provider;
use BuddyBot\Advisor\Http\Client;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\LedgerRepository;

/**
 * Fake of core's WP_AI_Client_Prompt_Builder (WP 7.x method names, dev-site core 7.2). Records every
 * method call; the generating call returns a fake GenerativeAiResult or a WP_Error from the spec:
 * array( supported, prevented, result => { text, finish, prompt, completion, thought, model, provider, id } | error => { code, message } ).
 */
final class FakeWpAiClientBuilder {

	/** @var array[] Shared log: array( method, args ) of every builder created by one factory. */
	public $log;

	/** @var array */
	private $spec;

	public function __construct( array $spec, array &$log, string $prompt ) {
		$this->spec  = $spec;
		$this->log   = &$log;
		$this->log[] = array( 'wp_ai_client_prompt', array( $prompt ) );
	}

	public function __call( $name, $args ) {
		$this->log[] = array( $name, $args );
		if ( 'is_supported_for_text_generation' === $name ) {
			return ! empty( $this->spec['supported'] );
		}
		if ( 'generate_text_result' === $name ) {
			if ( ! empty( $this->spec['prevented'] ) ) {
				return new \WP_Error( 'prompt_prevented', 'Prompt execution was prevented by a filter.', array( 'status' => 503 ) );
			}
			if ( isset( $this->spec['error'] ) ) {
				return new \WP_Error( (string) $this->spec['error']['code'], (string) ( $this->spec['error']['message'] ?? '' ) );
			}
			if ( isset( $this->spec['throw'] ) ) {
				throw new \RuntimeException( (string) $this->spec['throw'] );
			}
			return new FakeAiResult( (array) ( $this->spec['result'] ?? array() ) );
		}
		return $this;
	}

	/**
	 * Builds a WP_Client_Provider over a fake builder factory.
	 *
	 * @param array $spec    wp_client fixture block.
	 * @param array $options configured (bool), log (by ref holder object), catalogue.
	 * @return array array( WP_Client_Provider, FakeLog )
	 */
	public static function provider( array $spec, array $options = array() ) {
		$holder = new FakeLog();
		$opt    = get_option( Options::PROVIDER_SETTINGS, array() );
		$opt    = is_array( $opt ) ? $opt : array();
		$opt['wp_client'] = array( 'enabled' => (bool) ( $options['configured'] ?? true ) );
		update_option( Options::PROVIDER_SETTINGS, $opt, false );
		$catalogue = $options['catalogue'] ?? new Catalogue();
		$repo      = new LedgerRepository();
		$factory   = array_key_exists( 'factory', $options ) ? $options['factory'] : function ( $prompt ) use ( $spec, $holder ) {
			return new FakeWpAiClientBuilder( $spec, $holder->calls, (string) $prompt );
		};
		$p         = new WP_Client_Provider(
			$catalogue,
			new Transport(
				new Client(
					null,
					function () {
						throw new \LogicException( 'WP client must not use Http\Client.' );
					}
				),
				function () {
				}
			),
			new Budget_Guard( $repo, $catalogue ),
			new Ledger_Writer( $repo, $catalogue ),
			$options['logger'] ?? new NullLogger(),
			new Circuit_Breaker(),
			new Budget_Lock(
				function () {
				}
			),
			null,
			new Prompt_Renderer( $options['ids'] ?? null ),
			$factory
		);
		return array( $p, $holder );
	}
}

/**
 * Call log holder.
 */
final class FakeLog {
	/** @var array[] */
	public $calls = array();

	/**
	 * Method names in order.
	 *
	 * @return string[]
	 */
	public function names() {
		return array_map(
			function ( $c ) {
				return $c[0];
			},
			$this->calls
		);
	}
}

/**
 * Fake GenerativeAiResult (toText, getCandidates, getTokenUsage, getModelMetadata, getProviderMetadata, getId).
 */
final class FakeAiResult {
	/** @var array */
	private $r;

	public function __construct( array $r ) {
		$this->r = $r;
	}

	public function toText() {
		return (string) ( $this->r['text'] ?? '' );
	}

	public function getCandidates() {
		return array( new FakeAiValue( $this->r['finish'] ?? 'stop' ) );
	}

	public function getTokenUsage() {
		return new FakeAiValue( $this->r );
	}

	public function getModelMetadata() {
		return new FakeAiValue( $this->r['model'] ?? '' );
	}

	public function getProviderMetadata() {
		return new FakeAiValue( $this->r['provider'] ?? '' );
	}

	public function getId() {
		return (string) ( $this->r['id'] ?? '' );
	}
}

/**
 * Small value double for candidates, token usage and metadata.
 */
final class FakeAiValue {
	/** @var mixed */
	private $v;

	public function __construct( $v ) {
		$this->v = $v;
	}

	public function getFinishReason() {
		return (string) $this->v;
	}

	public function getId() {
		return (string) $this->v;
	}

	public function getPromptTokens() {
		return (int) ( $this->v['prompt'] ?? 0 );
	}

	public function getCompletionTokens() {
		return (int) ( $this->v['completion'] ?? 0 );
	}

	public function getThoughtTokens() {
		return isset( $this->v['thought'] ) ? (int) $this->v['thought'] : null;
	}
}
