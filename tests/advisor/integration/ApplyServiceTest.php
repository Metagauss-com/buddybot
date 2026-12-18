<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/ApplyTestCase.php';

use BuddyBot\Advisor\Apply\ApplyService;
use BuddyBot\Advisor\Support\Hasher;
use BuddyBot\Advisor\Tests\Doubles\ApplyKit;

/**
 * Approval-only apply (SUG-050..055, TST-030, AC-07-C).
 *
 * @covers-req SUG-050
 * @covers-req SUG-051
 * @covers-req SUG-052
 * @covers-req SUG-053
 * @covers-req SUG-055
 * @covers-req TST-030
 * @covers-req AC-07-C
 */
class ApplyServiceTest extends ApplyTestCase {

	public function test_unchanged_published_and_draft_posts_applied_with_revisions() {
		foreach ( array( 'publish', 'draft' ) as $status ) {
			list( $pid, $id ) = $this->simple( array( 'post_status' => $status ) );
			$res              = $this->apply->apply( $id, array( 'op1' ), array(), $this->admin );
			$this->assertIsArray( $res, $status );
			$this->assertSame( 'applied', $res['status'] );
			$post = get_post( $pid );
			$this->assertSame( $status, $post->post_status );
			$this->assertStringContainsString( 'soft dry cloth', $post->post_content );
			$row = $this->repo->find( $id );
			$this->assertSame( 'applied', $row['status'] );
			$this->assertGreaterThan( 0, (int) $row['pre_apply_revision_id'] );
			$this->assertGreaterThan( 0, (int) $row['applied_revision_id'] );
			$this->assertNotSame( (int) $row['pre_apply_revision_id'], (int) $row['applied_revision_id'] );
			$this->assertSame( Hasher::sha256( $post->post_content ), $row['applied_hash'] );
			$this->assertSame( $this->admin, (int) $row['decided_by'] );
			$this->assertSame( 1, (int) $row['ops_applied'] );
			$this->assertSame( array( 'op1' ), $row['payload']['decisions']['accepted'] );
			$this->assertNotEmpty( $row['outcome_due_gmt'] );
			$this->assertStringContainsString( 'Check the seals', $row['undo_snapshot']['post_content'] );
			$this->assertSame( (int) $row['pre_apply_revision_id'], $res['pre_apply_revision_id'] );
		}
	}

	public function test_relocation_when_post_edited_elsewhere() {
		list( $pid, $id ) = $this->simple();
		$post             = get_post( $pid );
		wp_update_post(
			array(
				'ID'           => $pid,
				'post_content' => "<!-- wp:paragraph -->\n<p>A new first paragraph.</p>\n<!-- /wp:paragraph -->\n\n" . $post->post_content,
			)
		);
		$res = $this->apply->apply( $id, array( 'op1' ), array(), $this->admin );
		$this->assertIsArray( $res );
		$this->assertStringContainsString( 'A new first paragraph.', get_post( $pid )->post_content );
		$this->assertStringContainsString( 'soft dry cloth', get_post( $pid )->post_content );
		$this->assertContains( 'AI-APL-010', $this->errors( 'info' ) );
	}

	public function test_target_block_edited_is_conflict_and_nothing_written() {
		list( $pid, $id ) = $this->simple();
		$post             = get_post( $pid );
		$edited           = str_replace( 'every week', 'every single week', $post->post_content );
		wp_update_post(
			array(
				'ID'           => $pid,
				'post_content' => $edited,
			)
		);
		$revs = count( wp_get_post_revisions( $pid ) );
		$res  = $this->apply->apply( $id, array( 'op1' ), array(), $this->admin );
		$this->assertWPError( $res );
		$this->assertSame( 'AI-APL-009', $res->get_error_data()['catalogue'] );
		$this->assertSame( $edited, get_post( $pid )->post_content );
		$this->assertSame( $revs, count( wp_get_post_revisions( $pid ) ) );
		$row = $this->repo->find( $id );
		$this->assertSame( 'proposed', $row['status'] );
		$this->assertSame( 'conflict', $row['last_error'] );
	}

	public function test_locked_post_refused() {
		list( $pid, $id ) = $this->simple();
		$other            = self::factory()->user->create(
			array(
				'role'         => 'editor',
				'display_name' => 'Lock Holder',
			)
		);
		update_post_meta( $pid, '_edit_lock', time() . ':' . $other );
		$res = $this->apply->apply( $id, array( 'op1' ), array(), $this->admin );
		$this->assertWPError( $res );
		$this->assertSame( 'AI-APL-004', $res->get_error_data()['catalogue'] );
		$this->assertSame( 'Lock Holder', $res->get_error_data()['holder'] );
		$this->assertSame( 'proposed', $this->repo->find( $id )['status'] );
	}

	public function test_builder_trash_and_type_refused() {
		$bid = ApplyKit::post( 'builder' );
		$bs  = ApplyKit::insert( $bid, array( ApplyKit::op( 'replace_block', ApplyKit::leaf( $bid, '0' ), '<p>New words.</p>' ) ) );
		$res = $this->apply->apply( $bs, array( 'op1' ), array(), $this->admin );
		$this->assertSame( 'AI-APL-003', $res->get_error_data()['catalogue'] );
		$this->assertSame( 'builder_managed', $res->get_error_data()['reason'] );
		$pid = ApplyKit::post( 'block' );
		$id  = ApplyKit::insert( $pid, array( ApplyKit::op( 'replace_block', ApplyKit::leaf( $pid, '1' ), '<p>New words.</p>' ) ) );
		$fn  = static function () {
			return array( 'page' );
		};
		add_filter( 'bbai_supported_post_types', $fn );
		$res = $this->apply->apply( $id, array( 'op1' ), array(), $this->admin );
		remove_filter( 'bbai_supported_post_types', $fn );
		$this->assertSame( 'post_type', $res->get_error_data()['reason'] );
		wp_trash_post( $pid );
		$res = $this->apply->apply( $id, array( 'op1' ), array(), $this->admin );
		$this->assertSame( 'trash', $res->get_error_data()['reason'] );
		$this->assertSame( 'proposed', $this->repo->find( $id )['status'] );
	}

	public function test_unsupported_seo_op_is_ignored_without_adapter() {
		$pid = ApplyKit::post( 'block' );
		$ops = array(
			ApplyKit::op( 'replace_block', ApplyKit::leaf( $pid, '1' ), '<p>New words.</p>' ),
			ApplyKit::op( 'update_seo_title', null, '', array( 'new_value' => 'Widget care' ) ),
		);
		$id     = ApplyKit::insert( $pid, $ops );
		$before = count( get_post_meta( $pid ) );
		$this->assertIsArray( $this->apply->apply( $id, array( 'op1', 'op2' ), array(), $this->admin ) ); // WP-16b SUG-113 e.
		$this->assertSame( array( 'op2' ), $this->repo->find( $id )['payload']['decisions']['rejected'] );
		$this->assertSame( array(), get_post_meta( $pid, '_yoast_wpseo_title' ) );
		$this->assertLessThanOrEqual( $before + 1, count( get_post_meta( $pid ) ) ); // Only _bbai_assisted may be new.
	}

	public function test_needs_input_filled_in_same_call() {
		$pid   = ApplyKit::post( 'block' );
		$ops   = array( ApplyKit::op( 'replace_block', ApplyKit::leaf( $pid, '1' ), '<p>We tested [[INPUT:n1]] widgets.</p>' ) );
		$needs = array(
			array(
				'id'     => 'n1',
				'kind'   => 'number',
				'prompt' => 'How many widgets did you test?',
			),
		);
		$id    = ApplyKit::insert( $pid, $ops, array( 'needs' => $needs ) );
		$this->assertSame( 'needs_input', $this->repo->find( $id )['status'] );
		$res = $this->apply->apply( $id, array( 'op1' ), array( 'n1' => '' ), $this->admin );
		$this->assertSame( 'AI-APL-006', $res->get_error_data()['catalogue'] );
		$res = $this->apply->apply( $id, array( 'op1' ), array( 'n1' => '12' ), $this->admin );
		$this->assertIsArray( $res );
		$this->assertStringContainsString( 'We tested 12 widgets.', get_post( $pid )->post_content );
	}

	public function test_depends_on_missing() {
		$pid = ApplyKit::post( 'block' );
		$ops = array(
			ApplyKit::op( 'replace_block', ApplyKit::leaf( $pid, '1' ), '<p>One.</p>', array( 'id' => 'a' ) ),
			ApplyKit::op( 'insert_after', ApplyKit::leaf( $pid, '0' ), '<p>Two.</p>', array( 'id' => 'b', 'depends_on' => array( 'a' ) ) ),
		);
		$id  = ApplyKit::insert( $pid, $ops );
		$res = $this->apply->apply( $id, array( 'b' ), array(), $this->admin );
		$this->assertSame( 'AI-APL-007', $res->get_error_data()['catalogue'] );
		$this->assertIsArray( $this->apply->apply( $id, array( 'a', 'b' ), array(), $this->admin ) );
	}

	public function test_revisions_disabled_snapshot_only_and_undo_works() {
		add_filter( 'wp_revisions_to_keep', '__return_zero' );
		list( $pid, $id ) = $this->simple();
		$before           = get_post( $pid )->post_content;
		$res              = $this->apply->apply( $id, array( 'op1' ), array(), $this->admin );
		$this->assertIsArray( $res );
		$this->assertContains( 'revisions_disabled', $res['warnings'] );
		$this->assertSame( 0, $res['pre_apply_revision_id'] );
		$this->assertCount( 0, wp_get_post_revisions( $pid ) );
		$undo = $this->undo_service()->undo( $id, $this->admin );
		$this->assertIsArray( $undo );
		$this->assertSame( $before, get_post( $pid )->post_content );
		remove_filter( 'wp_revisions_to_keep', '__return_zero' );
	}

	public function test_before_apply_allowed_veto() {
		list( $pid, $id ) = $this->simple();
		$before           = get_post( $pid )->post_content;
		$veto             = static function () {
			return new \WP_Error( 'site_rule', 'Not today.' );
		};
		add_filter( 'bbai_before_apply_allowed', $veto );
		$res = $this->apply->apply( $id, array( 'op1' ), array(), $this->admin );
		remove_filter( 'bbai_before_apply_allowed', $veto );
		$this->assertSame( 'site_rule', $res->get_error_code() );
		$this->assertSame( $before, get_post( $pid )->post_content );
		$this->assertSame( 'proposed', $this->repo->find( $id )['status'] );
	}

	public function test_hooks_fire_and_excerpt_op() {
		$pid   = ApplyKit::post( 'block' );
		$ops   = array( ApplyKit::op( 'update_meta', null, '', array( 'meta_field' => 'excerpt', 'new_value' => 'How to care for widgets.' ) ) );
		$id    = ApplyKit::insert( $pid, $ops );
		$fired = array();
		foreach ( array( 'bbai_before_apply', 'bbai_after_apply', 'bbai_purge_post_cache' ) as $h ) {
			add_action(
				$h,
				static function () use ( $h, &$fired ) {
					$fired[] = $h;
				}
			);
		}
		$this->assertIsArray( $this->apply->apply( $id, array( 'op1' ), array(), $this->admin ) );
		$this->assertSame( 'How to care for widgets.', get_post( $pid )->post_excerpt );
		$this->assertSame( array( 'bbai_before_apply', 'bbai_purge_post_cache', 'bbai_after_apply' ), $fired );
	}

	public function test_excerpt_changed_since_base_is_stale() {
		$pid = ApplyKit::post( 'block' );
		$ops = array( ApplyKit::op( 'update_meta', null, '', array( 'meta_field' => 'excerpt', 'new_value' => 'New.', 'old_value' => '' ) ) );
		$id  = ApplyKit::insert( $pid, $ops );
		wp_update_post(
			array(
				'ID'           => $pid,
				'post_excerpt' => 'Human excerpt.',
			)
		);
		$res = $this->apply->apply( $id, array( 'op1' ), array(), $this->admin );
		$this->assertSame( 'AI-APL-008', $res->get_error_data()['catalogue'] );
		$this->assertSame( 'Human excerpt.', get_post( $pid )->post_excerpt );
		$this->assertSame( 'stale', $this->repo->find( $id )['status'] );
	}

	public function test_plain_wp14_row_merge_and_manual_task() {
		$keep   = ApplyKit::post( 'block' );
		$folded = ApplyKit::post( 'classic' );
		$fold_c = get_post( $folded )->post_content;
		$ops    = array( ApplyKit::op( 'replace_block', ApplyKit::leaf( $keep, '1' ), '<p>Merged words.</p>' ) );
		$id     = ApplyKit::insert(
			$keep,
			$ops,
			array(
				'action' => 'merge',
				'over'   => array( 'related_post_id' => $folded ),
			)
		);
		$this->assertSame( 'merge_redirect', $this->repo->find( $id )['type'] );
		$this->assertIsArray( $this->apply->apply( $id, array( 'op1' ), array(), $this->admin ) );
		$this->assertStringContainsString( 'Merged words.', get_post( $keep )->post_content );
		$this->assertSame( $fold_c, get_post( $folded )->post_content );
		$this->assertSame( 'publish', get_post( $folded )->post_status );

		$task  = ApplyKit::plain( 'manual_task' );
		$count = (int) wp_count_posts()->publish;
		$res   = $this->apply->apply( $task, array(), array(), $this->admin );
		$this->assertIsArray( $res );
		$this->assertSame( 'applied', $this->repo->find( $task )['status'] );
		$this->assertSame( $count, (int) wp_count_posts()->publish );
	}

	public function test_links_resolved_at_apply_and_invalid_target_plain_text() {
		$target = ApplyKit::post( 'nested' );
		$gone   = ApplyKit::post( 'duplicate' );
		$pid    = ApplyKit::post( 'block' );
		$ops    = array( ApplyKit::op( 'replace_block', ApplyKit::leaf( $pid, '1' ), '<p>Read <a data-link="L1">our seal guide</a> and <a data-link="L2">old notes</a>.</p>' ) );
		$id     = ApplyKit::insert( $pid, $ops );
		$row    = $this->repo->find( $id );
		$row['payload']['link_map'] = array(
			'L1' => $target,
			'L2' => $gone,
		);
		$this->repo->set_fields( $id, array( 'payload' => $row['payload'] ) );
		wp_update_post(
			array(
				'ID'          => $gone,
				'post_status' => 'draft',
			)
		);
		$hidden = ApplyKit::post( 'block' );
		update_post_meta( $hidden, '_yoast_wpseo_meta-robots-noindex', '1' );
		$row['payload']['link_map']['L3'] = $hidden;
		$row['payload']['ops'][0]['new_html'] = '<p>Read <a data-link="L1">our seal guide</a> and <a data-link="L2">old notes</a> or <a data-link="L3">hidden page</a>.</p>';
		$this->repo->set_fields( $id, array( 'payload' => $row['payload'] ) );
		$prev = $this->apply->preview( $id );
		$this->assertStringContainsString( 'href="' . esc_url( get_permalink( $target ) ) . '"', $prev['ops'][0]['after_markup'] );
		$this->assertStringContainsString( 'href="' . esc_url( get_permalink( $target ) ) . '"', $prev['after_content'] );
		$this->assertIsArray( $this->apply->apply( $id, array( 'op1' ), array(), $this->admin ) );
		$content = get_post( $pid )->post_content;
		$this->assertStringContainsString( '<a href="' . esc_url( get_permalink( $target ) ) . '" data-link="L1">our seal guide</a>', $content );
		$this->assertStringContainsString( ' and old notes or hidden page.', $content );
		$this->assertStringNotContainsString( 'data-link="L3"', $content );
		$this->assertStringNotContainsString( 'data-link="L2"', $content );
		$this->assertSame( $prev['after_content'], $content );
		$this->assertContains( 'AI-SUG-121', $this->errors( 'warning' ) );
	}

	public function test_update_array_never_carries_status_author_date_slug() {
		list( $pid, $id ) = $this->simple( array( 'post_status' => 'draft' ) );
		$before           = get_post( $pid );
		$seen             = array();
		$spy              = static function ( $data, $postarr ) use ( &$seen ) {
			$seen = array_keys( $postarr );
			return $data;
		};
		add_filter( 'wp_insert_post_data', $spy, 10, 2 );
		$this->apply->apply( $id, array( 'op1' ), array(), $this->admin );
		remove_filter( 'wp_insert_post_data', $spy, 10 );
		$after = get_post( $pid );
		foreach ( array( 'post_status', 'post_author', 'post_date', 'post_name' ) as $f ) {
			$this->assertSame( $before->$f, $after->$f, $f );
		}
		$this->assertNotEmpty( $seen );
		$this->assertSame( array( 'draft' ), ApplyService::ALLOWED_NEW_STATUSES );
	}
}
