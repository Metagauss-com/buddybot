<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;
use BuddyBot\Advisor\Suggestions\SuggestionStateMachine;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * SUG-081 table: every (from, action) pair is either the SRS target or refused.
 *
 * @covers-req SUG-080
 * @covers-req SUG-081
 * @covers-req SUG-082
 * @covers-req AC-07-E
 */
class SuggestionStateMachineTest extends TestCase {

	/** Expected SUG-081 targets (default target per pair). */
	const EXPECTED = array(
		'proposed|save_inputs'                  => 'proposed',
		'needs_input|save_inputs'               => 'proposed',
		'proposed|accept'                       => 'accepted',
		'accepted|apply_done'                   => 'applied',
		'accepted|apply_failed'                 => 'proposed',
		'accepted|unstick'                      => 'proposed',
		'proposed|regenerate'                   => 'regenerate_requested',
		'needs_input|regenerate'                => 'regenerate_requested',
		'stale|regenerate'                      => 'regenerate_requested',
		'expired|regenerate'                    => 'regenerate_requested',
		'proposed|discard_idea'                 => 'discarded_idea',
		'needs_input|discard_idea'              => 'discarded_idea',
		'stale|discard_idea'                    => 'discarded_idea',
		'expired|discard_idea'                  => 'discarded_idea',
		'proposed|discard_permanent'            => 'discarded_permanent',
		'needs_input|discard_permanent'         => 'discarded_permanent',
		'stale|discard_permanent'               => 'discarded_permanent',
		'expired|discard_permanent'             => 'discarded_permanent',
		'regenerate_requested|regen_done'       => 'superseded',
		'regenerate_requested|regen_failed'     => 'proposed',
		'regenerate_requested|restore'          => 'proposed',
		'proposed|expire'                       => 'expired',
		'needs_input|expire'                    => 'expired',
		'proposed|stale'                        => 'stale',
		'applied|undo'                          => 'applied',
		'discarded_idea|restore'                => 'proposed',
		'discarded_permanent|restore'           => 'proposed',
		'proposed|fail'                         => 'failed',
		'needs_input|fail'                      => 'failed',
		'stale|fail'                            => 'failed',
		'expired|fail'                          => 'failed',
		'proposed|task_done'                    => 'applied',
	);

	public function pairs() {
		$out = array();
		foreach ( SuggestionRepository::STATUSES as $from ) {
			foreach ( array_keys( SuggestionStateMachine::AUDIT ) as $action ) {
				$out[ $from . '|' . $action ] = array( $from, $action );
			}
		}
		return $out;
	}

	/**
	 * @dataProvider pairs
	 */
	public function test_every_pair( $from, $action ) {
		$key = $from . '|' . $action;
		$this->assertSame( self::EXPECTED[ $key ] ?? null, SuggestionStateMachine::allowed( $from, $action ), $key );
	}

	public function test_targets_are_statuses_and_final_states_are_closed() {
		foreach ( SuggestionStateMachine::TRANSITIONS as $from => $actions ) {
			$this->assertContains( $from, SuggestionRepository::STATUSES );
			foreach ( $actions as $action => $targets ) {
				$this->assertArrayHasKey( $action, SuggestionStateMachine::AUDIT );
				foreach ( $targets as $t ) {
					$this->assertContains( $t, SuggestionRepository::STATUSES );
				}
			}
		}
		foreach ( array( 'superseded', 'failed' ) as $final ) {
			$this->assertArrayNotHasKey( $final, SuggestionStateMachine::TRANSITIONS );
		}
		$this->assertNull( SuggestionStateMachine::allowed( 'needs_input', 'accept' ) );
	}

	public function test_one_audit_code_per_action() {
		$codes = array_values( SuggestionStateMachine::AUDIT );
		$this->assertSame( count( $codes ), count( array_unique( $codes ) ) );
		foreach ( $codes as $c ) {
			$this->assertMatchesRegularExpression( '/^AI-SUG-1\d\d$/', $c );
		}
	}
}
