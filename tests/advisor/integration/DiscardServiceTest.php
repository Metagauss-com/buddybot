<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/SuggestionsTestCase.php';

use BuddyBot\Advisor\Discards\DiscardService;
use BuddyBot\Advisor\Pipeline\Discard_Matcher;
use BuddyBot\Advisor\Pipeline\Language;
use BuddyBot\Advisor\Tests\Doubles\ApplyKit;

/**
 * @covers-req TST-031
 * @covers-req AC-07-F
 * @covers-req SUG-081
 * @covers-req SUG-083
 * @covers-req SUG-102
 * @covers-req SUG-104
 * @covers-req SUG-105
 * @covers-req SUG-152
 * @covers-req SUG-177
 */
class DiscardServiceTest extends SuggestionsTestCase {

	/** @var DiscardService */
	private $svc;

	/** @var int */
	private $pid;

	public function set_up() {
		parent::set_up();
		$this->svc = new DiscardService( $this->repo, $this->discards, $this->machine, $this->log );
		$this->pid = ApplyKit::post( 'block' );
	}

	private function row( array $opt = array() ) {
		static $topics = array( 'garden hose repair', 'kitchen knife sharpening', 'bicycle chain cleaning', 'window frame painting', 'laptop battery storage', 'coffee grinder upkeep', 'boot leather oiling', 'piano key polishing' );
		static $n      = 0;
		$t             = $topics[ $n++ % count( $topics ) ] . ' ' . $n;
		$opt          += array(
			'query' => $t,
			'title' => ucfirst( $t ) . ' guide',
		);
		return ApplyKit::insert( $this->pid, array( ApplyKit::op( 'replace_block', ApplyKit::leaf( $this->pid, '1' ), '<p>Rewritten intro text.</p>' ) ), $opt );
	}

	private function count_discards() {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $this->discards->table() );
	}

	public function test_each_mode_writes_scope_expiry_fps_and_transition() {
		$now = 1800000000;
		foreach ( array( 'regenerate' => array( 'variant', 'regenerate_requested', 90 ), 'idea' => array( 'idea', 'discarded_idea', 365 ), 'permanent' => array( 'permanent', 'discarded_permanent', null ) ) as $mode => $exp ) {
			$id  = $this->row();
			$src = $this->repo->find( $id );
			$res = $this->svc->discard( $id, $mode, array( 'code' => 'off_brand', 'note' => str_repeat( 'n', 300 ) . '<b>x</b>' ), 3 );
			$this->assertIsArray( $res, $mode );
			$d = $this->discards->find( $res['discard_id'] );
			$this->assertSame( $exp[0], $d['scope'] );
			$this->assertSame( null === $exp[2] ? null : gmdate( 'Y-m-d H:i:s', $now + $exp[2] * DAY_IN_SECONDS ), $d['expires_gmt'] );
			$this->assertSame( $src['fp_exact'], $d['fp_exact'] );
			$this->assertSame( $src['fp_topic'], $d['fp_topic'] );
			$this->assertSame( $src['simhash'], $d['simhash'] );
			$this->assertMatchesRegularExpression( '/^[a-z]{2}(-[A-Za-z]+)?\|\S/', $d['tokens'] );
			$this->assertSame( 'variant' === $exp[0], 40 === strlen( $d['fp_content'] ) );
			$this->assertSame( 200, mb_strlen( $d['reason_note'] ) );
			$this->assertSame( 'off_brand', $d['reason_code'] );
			$this->assertSame( $id, $d['suggestion_id'] );
			$this->assertSame( 3, $d['created_by'] );
			$s = $this->repo->find( $id );
			$this->assertSame( $exp[1], $s['status'] );
			$this->assertSame( $mode, $s['discard_mode'] );
			$this->assertSame( 'off_brand', $s['discard_reason'] );
			$this->assertSame( 3, $s['decided_by'] );
			$this->assertNotEmpty( $s['decided_gmt'] );
			$this->assertSame( gmdate( 'Y-m-d H:i:s', $now + 10 ), $res['undo_until'] );
		}
		$this->assertSame( 'other', $this->discards->find( $this->svc->discard( $this->row(), 'idea', array( 'code' => 'nonsense' ), 3 )['discard_id'] )['reason_code'] );
	}

	public function test_permanent_discard_blocks_the_same_fingerprint() {
		$id  = $this->row();
		$src = $this->repo->find( $id );
		$res = $this->svc->discard( $id, 'permanent', array( 'code' => 'not_relevant' ), 1 );
		$fp  = array(
			'fp_exact' => $src['fp_exact'],
			'fp_topic' => $src['fp_topic'],
			'tokens'   => '',
			'simhash'  => $src['simhash'],
		);
		$hit = ( new Discard_Matcher( $this->discards ) )->blocks( $fp, $this->pid, 'edit_existing', Language::of_post( $this->pid ) );
		$this->assertNotNull( $hit );
		$this->assertSame( $res['discard_id'], (int) $hit['id'] );
	}

	public function test_transaction_rolls_back_both_writes() {
		$id = $this->row();
		add_action(
			'bbai_suggestion_status_changed',
			static function () {
				throw new \RuntimeException( 'boom' );
			}
		);
		$res = $this->svc->discard( $id, 'idea', array( 'code' => 'other' ), 1 );
		$this->assertWPError( $res );
		$this->assertSame( 0, $this->count_discards() );
		$this->assertSame( 'proposed', $this->repo->find( $id )['status'] );
	}

	public function test_undo_within_ten_seconds_then_only_restore() {
		$id  = $this->row();
		$res = $this->svc->discard( $id, 'permanent', array( 'code' => 'other' ), 1 );
		$this->assertSame( 'bbai_undo_expired', $this->svc->undo( $id, 'wrong-token', 1 )->get_error_code() );
		$this->clock->advance( 10 );
		$back = $this->svc->undo( $id, $res['undo_token'], 1 );
		$this->assertIsArray( $back );
		$this->assertSame( 'proposed', $back['status'] );
		$this->assertSame( '', $back['discard_mode'] );
		$this->assertSame( 0, $this->count_discards() );
		$this->assertWPError( $this->svc->undo( $id, $res['undo_token'], 1 ) );

		$res = $this->svc->discard( $id, 'idea', array( 'code' => 'other' ), 1 );
		$this->clock->advance( 11 );
		$late = $this->svc->undo( $id, $res['undo_token'], 1 );
		$this->assertSame( 'bbai_undo_expired', $late->get_error_code() );
		$this->assertSame( 'AI-APL-022', $late->get_error_data()['catalogue'] );
		$this->assertSame( 1, $this->count_discards() );
		$this->assertSame( 'discarded_idea', $this->repo->find( $id )['status'] );
		$r = $this->svc->restore( $res['discard_id'], 1 );
		$this->assertSame( 'proposed', $r['suggestion']['status'] );
		$this->assertNotNull( $this->discards->find( $res['discard_id'] )['restored_gmt'] );
		$this->assertWPError( $this->svc->restore( $res['discard_id'], 1 ) );
	}

	/**
	 * D-109 (c): the undo token works only for the discarding user.
	 *
	 * @covers-req SUG-152
	 */
	public function test_undo_bound_to_discarding_user() {
		$id  = $this->row();
		$res = $this->svc->discard( $id, 'idea', array( 'code' => 'other' ), 1 );
		$no  = $this->svc->undo( $id, $res['undo_token'], 2 );
		$this->assertWPError( $no );
		$this->assertSame( 'bbai_forbidden', $no->get_error_code() );
		$this->assertSame( 'discarded_idea', $this->repo->find( $id )['status'] );
		$this->assertIsArray( $this->svc->undo( $id, $res['undo_token'], 1 ) );
		$this->assertSame( 'AI-SUG-013', \BuddyBot\Advisor\Support\ErrorCatalogue::for_code( 'unsupported_op' ) );
	}

	public function test_regenerate_undo_reverts_to_previous_status() {
		$id  = $this->row( array( 'needs' => array( array( 'id' => 'ex', 'kind' => 'text', 'prompt' => 'p', 'why' => 'w' ) ) ) );
		$this->assertSame( 'needs_input', $this->repo->find( $id )['status'] );
		$res = $this->svc->discard( $id, 'regenerate', array( 'code' => 'too_generic' ), 1 );
		$this->assertSame( 'regenerate_requested', $res['suggestion']['status'] );
		$this->assertSame( array( 'codes' => array( 'too_generic' ), 'note' => '' ), $res['suggestion']['regen_reasons'] );
		$this->assertSame( 'needs_input', $this->svc->undo( $id, $res['undo_token'], 1 )['status'] );
	}

	public function test_restore_past_ttl_gives_expired() {
		$id  = $this->row();
		$res = $this->svc->discard( $id, 'permanent', array( 'code' => 'other' ), 1 );
		$this->clock->advance( 46 * DAY_IN_SECONDS );
		$this->assertSame( 'expired', $this->svc->restore( $res['discard_id'], 1 )['suggestion']['status'] );
	}

	public function test_bulk_limits_and_clear_all() {
		$ids = array( $this->row(), $this->row() );
		$this->assertSame( 'bbai_invalid_param', $this->svc->bulk( range( 1, 51 ), 'idea', array(), 1 )->get_error_code() );
		$this->assertSame( 'bbai_invalid_param', $this->svc->bulk( $ids, 'permanent', array(), 1 )->get_error_code() );
		$this->assertSame( 'bbai_invalid_param', $this->svc->bulk( $ids, 'regenerate', array(), 1 )->get_error_code() );
		$this->assertSame( 0, $this->count_discards() );
		$out = $this->svc->bulk( array_merge( $ids, array( 999999 ) ), 'permanent', array( 'code' => 'off_brand' ), 1, 'DISCARD' );
		$this->assertCount( 2, $out['done'] );
		$this->assertSame( array( 999999 => 'bbai_not_found' ), $out['failed'] );
		$this->assertCount( 2, $this->svc->list_active( array(), 50, 0 ) );
		$this->assertCount( 2, $this->svc->list_active( array( 'scope' => 'permanent' ), 50, 0 ) );
		$this->assertSame( 'bbai_invalid_param', $this->svc->clear_all( 'clear', 1 )->get_error_code() );
		$this->assertSame( 2, $this->svc->clear_all( 'CLEAR', 1 ) );
		$this->assertCount( 0, $this->svc->list_active( array(), 50, 0 ) );
		$this->assertNotEmpty( array_filter( $this->audits(), static function ( $a ) { return 'AI-SUG-117' === $a['code']; } ) );
	}

	public function test_discard_from_illegal_state_refused_without_row() {
		$id = $this->row();
		$this->machine->transition( $id, 'accept', array( 'user_id' => 1 ) );
		$res = $this->svc->discard( $id, 'idea', array(), 1 );
		$this->assertSame( 'bbai_invalid_transition', $res->get_error_code() );
		$this->assertSame( 0, $this->count_discards() );
		$this->assertSame( 'bbai_invalid_param', $this->svc->discard( $id, 'bogus', array(), 1 )->get_error_code() );
	}
}
