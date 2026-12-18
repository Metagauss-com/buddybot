<?php
namespace BuddyBot\Advisor\Tests\Doubles;

use BuddyBot\Advisor\Contracts\StepHandler;
use BuddyBot\Advisor\Jobs\Step_Context;
use BuddyBot\Advisor\Jobs\Step_Result;
use BuddyBot\Advisor\Providers\Request;

/**
 * Scripted stage handler (dev only). Per item key a list of actions consumed one per handle():
 * 'ok' | array( 'retry', delay, code ) | array( 'fail', code ) | array( 'latency', seconds )
 * (advances the fake clock, then succeeds) | array( 'timeout', seconds ) (advances, then a
 * dpwap_ai_timeout error) | array( 'spawn', stage, items ) | array( 'error', code, data )
 * | array( 'fatal' ) (throws). Missing script = 'ok'. Side effects are written by natural key.
 */
class FakeStepHandler implements StepHandler {

	public $stage;
	public $script   = array();
	public $items    = array();
	public $expected = 1;
	public $batch    = false;
	public $split    = array();
	public $calls    = array();
	public $results  = array();
	public $effects  = array();
	public $clock;

	public function __construct( $stage, array $items = array(), $clock = null ) {
		$this->stage = $stage;
		$this->items = $items;
		$this->clock = $clock;
	}

	public function stage(): string {
		return $this->stage;
	}

	public function expected_seconds( array $job, Step_Context $ctx ): int {
		return $this->expected;
	}

	public function handle( array $job, Step_Context $ctx ): Step_Result {
		$key           = (string) $job['item_key'];
		$this->calls[] = $key;
		if ( null !== $ctx->batch_result() ) {
			$this->results[ $key ] = $ctx->batch_result();
			$res                   = $ctx->batch_result();
			if ( $res instanceof \WP_Error ) {
				return Step_Result::failed( 'batch_item', 'x' );
			}
			$this->effects[ $this->stage . ':' . $key ] = 1;
			return Step_Result::succeeded( array( 'batch' => 1 ) );
		}
		$act = isset( $this->script[ $key ] ) && array() !== $this->script[ $key ] ? array_shift( $this->script[ $key ] ) : 'ok';
		$act = (array) $act;
		switch ( $act[0] ) {
			case 'retry':
				return Step_Result::retry( (int) $act[1], (string) $act[2] );
			case 'fail':
				return Step_Result::failed( (string) $act[1], 'scripted' );
			case 'latency':
				$this->clock->advance( $act[1] );
				break;
			case 'timeout':
				$this->clock->advance( $act[1] );
				return Step_Result::error( new \WP_Error( 'dpwap_ai_timeout', 'timeout', array( 'provider' => 'anthropic' ) ) );
			case 'spawn':
				$this->effects[ $this->stage . ':' . $key ] = 1;
				return Step_Result::spawn( $act[1], $act[2] );
			case 'error':
				return Step_Result::error( new \WP_Error( $act[1], 'scripted', $act[2] ?? array() ) );
			case 'fatal':
				throw new \RuntimeException( 'scripted' );
		}
		$this->effects[ $this->stage . ':' . $key ] = 1;
		return Step_Result::succeeded( array( 'k' => $key ), array( 'tokens_in' => 10, 'tokens_out' => 5, 'cost_micros' => 7 ) );
	}

	public function split( array $job, Step_Context $ctx ): array {
		return $this->split;
	}

	public function next_items( array $run, string $cursor, int $limit ): array {
		$off  = '' === $cursor ? 0 : (int) $cursor;
		$page = array_slice( $this->items, $off, $limit );
		$next = $off + $limit < count( $this->items ) ? (string) ( $off + $limit ) : '';
		return array(
			'items'  => $page,
			'cursor' => $next,
		);
	}

	public function batch_request( array $job, Step_Context $ctx ): ?Request {
		if ( ! $this->batch ) {
			return null;
		}
		return Request::from_array(
			array(
				'stage'             => 'digest',
				'tier'              => 'triage',
				'system'            => 'Reply with the JSON object requested.',
				'user_blocks'       => array( array( 'label' => 'POST_TITLE', 'text' => 'Return ok true.' ) ),
				'json_schema'       => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'ok', 'note' ),
					'properties'           => array(
						'ok'   => array( 'type' => 'boolean' ),
						'note' => array( 'type' => 'string' ),
					),
				),
				'schema_name'       => 'dpwap_conn_test_v1',
				'max_output_tokens' => 400,
			)
		);
	}
}
