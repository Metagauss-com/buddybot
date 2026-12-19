<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/RestTestCase.php';

use BuddyBot\Advisor\Rest\Schema;
use BuddyBot\Advisor\Tests\Doubles\ApplyKit;

/**
 * Suggestion routes (SRS 08 5.2; 07 SUG-050..054, 080..106, 160).
 *
 * @covers-req JOB-302
 * @covers-req JOB-412
 * @covers-req JOB-415
 * @covers-req SUG-050
 * @covers-req SUG-054
 * @covers-req SUG-100
 * @covers-req SUG-160
 */
class SuggestionsControllerTest extends RestTestCase {

	public function test_list_filters_paging_and_fields() {
		list( $pid, $a ) = $this->simple();
		list( , $b )     = $this->simple();
		list( , $c )     = $this->simple();
		$res             = $this->req( 'GET', '/suggestions', null, false, array( 'per_page' => 2, 'orderby' => 'id', 'order' => 'asc' ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( '3', $res->get_headers()['X-WP-Total'] );
		$this->assertSame( '2', $res->get_headers()['X-WP-TotalPages'] );
		$items = $res->get_data();
		$this->assertSame( array( $a, $b ), array_column( $items, 'id' ) );
		$this->assertArrayNotHasKey( 'payload', $items[0] );
		$this->assertSame( array_keys( Schema::get( 'SuggestionSummary' )['properties'] ), array_keys( $items[0] ) );
		$page2 = $this->req( 'GET', '/suggestions', null, false, array( 'per_page' => 2, 'page' => 2, 'orderby' => 'id', 'order' => 'asc' ) )->get_data();
		$this->assertSame( array( $c ), array_column( $page2, 'id' ) );
		$by_post = $this->req( 'GET', '/suggestions', null, false, array( 'post_id' => $pid ) )->get_data();
		$this->assertSame( array( $a ), array_column( $by_post, 'id' ) );
		$this->assertSame( array(), $this->req( 'GET', '/suggestions', null, false, array( 'status' => array( 'applied' ) ) )->get_data() );
		$this->assertCount( 3, $this->req( 'GET', '/suggestions', null, false, array( 'type' => array( 'edit_existing' ) ) )->get_data() );
		$fields = $this->req( 'GET', '/suggestions', null, false, array( '_fields' => 'id,status' ) )->get_data();
		$this->assertSame( array( 'id', 'status' ), array_keys( $fields[0] ) );
		$title = $this->repo->find( $b )['title'];
		$found = $this->req( 'GET', '/suggestions', null, false, array( 'search' => $title ) )->get_data();
		$this->assertContains( $b, array_column( $found, 'id' ) );
	}

	/**
	 * Rewrites a row's evidence as rows made before WP-QA-d7b stored it: key and text only.
	 */
	private function plain_evidence( int $id ): void {
		$rows = array();
		foreach ( $this->repo->find( $id )['evidence'] as $rec ) {
			$rows[] = array( 'key' => $rec['key'], 'text' => $rec['text'] );
		}
		$this->repo->set_fields( $id, array( 'evidence' => $rows ) );
	}

	private function with_extras( int $id, array $extra ): void {
		$rows = $this->repo->find( $id )['evidence'];
		$rows[0] = $extra + $rows[0];
		$this->repo->set_fields( $id, array( 'evidence' => $rows ) );
	}

	public function test_list_rows_primary_query_and_impressions_null_for_old_rows() {
		list( , $old ) = $this->simple();
		list( , $new ) = $this->simple();
		$this->plain_evidence( $old );
		$this->with_extras(
			$new,
			array(
				'primary_query' => 'widget care',
				'metrics'       => array( 'impressions' => 900, 'clicks' => 9, 'position' => 12.4, 'ctr' => 0.01 ),
			)
		);
		$items = array_column( $this->req( 'GET', '/suggestions', null, false )->get_data(), null, 'id' );
		$this->assertNull( $items[ $old ]['primary_query'] );
		$this->assertNull( $items[ $old ]['impressions'] );
		$this->assertSame( 'widget care', $items[ $new ]['primary_query'] );
		$this->assertSame( 900, $items[ $new ]['impressions'] );
		$this->assertArrayNotHasKey( 'evidence', $items[ $new ], 'the evidence column is only read, never listed' );
		$this->assertTrue( rest_validate_value_from_schema( $items[ $new ], Schema::get( 'SuggestionSummary' ), 'row' ) );
	}

	public function test_detail_permalink_and_evidence_shape() {
		list( $pid, $old ) = $this->simple();
		list( , $new )     = $this->simple();
		$this->plain_evidence( $old );
		$this->with_extras(
			$new,
			array(
				'primary_query' => 'widget care',
				'metrics'       => array( 'impressions' => 900, 'clicks' => 9, 'position' => 12.4, 'ctr' => 0.01 ),
			)
		);
		$d = $this->req( 'GET', '/suggestions/' . $old, null, false )->get_data();
		$this->assertSame( get_permalink( $pid ), $d['post_permalink'] );
		$this->assertNull( $d['evidence']['metrics'], 'old rows have no metrics' );
		$this->assertNull( $d['evidence']['trend'], 'no daily series is stored' );
		$this->assertSame( array( 'key', 'text' ), array_keys( $d['evidence']['lines'][0] ) );
		$n = $this->req( 'GET', '/suggestions/' . $new, null, false )->get_data();
		$this->assertSame( array( 'impressions' => 900, 'clicks' => 9, 'position' => 12.4, 'ctr' => 0.01 ), $n['evidence']['metrics'] );
		$this->assertTrue( rest_validate_value_from_schema( $n, Schema::get( 'Suggestion' ), 'suggestion' ) );
		$task = ApplyKit::plain( 'new_post' );
		$t    = $this->req( 'GET', '/suggestions/' . $task, null, false )->get_data();
		$this->assertNull( $t['post_permalink'], 'new posts have no permalink yet' );
		$this->repo->set_fields( $old, array( 'evidence' => null ) );
		$this->assertNull( $this->req( 'GET', '/suggestions/' . $old, null, false )->get_data()['evidence'] );
	}

	public function test_new_fields_per_role_and_anonymous() {
		list( , $id ) = $this->simple();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->req( 'GET', '/suggestions', null, false )->get_status() );
		$this->assertSame( 403, $this->req( 'GET', '/suggestions/' . $id, null, false )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->req( 'GET', '/suggestions/' . $id, null, false )->get_status(), 'review cap defaults to manage' );
		add_filter(
			'bbai_capability',
			static function ( $cap, $context ) {
				return 'review' === $context ? 'edit_others_posts' : $cap;
			},
			10,
			2
		);
		$detail = $this->req( 'GET', '/suggestions/' . $id, null, false );
		$this->assertSame( 200, $detail->get_status() );
		$this->assertArrayHasKey( 'post_permalink', $detail->get_data() );
		$this->assertArrayHasKey( 'primary_query', $this->req( 'GET', '/suggestions', null, false )->get_data()[0] );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->req( 'GET', '/suggestions', null, false )->get_status() );
		$this->assertSame( 401, $this->req( 'GET', '/suggestions/' . $id, null, false )->get_status() );
	}

	public function test_list_reads_evidence_in_the_same_query() {
		list( , $id ) = $this->simple();
		$this->req( 'GET', '/suggestions', null, false );
		$sql = array();
		$cb  = static function ( $q ) use ( &$sql ) {
			$sql[] = $q;
			return $q;
		};
		add_filter( 'query', $cb );
		$this->req( 'GET', '/suggestions', null, false );
		remove_filter( 'query', $cb );
		$pages = array_filter( $sql, static fn( $q ) => false !== strpos( $q, 'ORDER BY' ) && false !== strpos( $q, 'bbai_suggestions' ) );
		$this->assertCount( 1, $pages, 'one page query, evidence is a column of it' );
		$this->assertSame( $id, (int) $this->req( 'GET', '/suggestions', null, false )->get_data()[0]['id'] );
	}

	public function test_every_route_has_a_known_schema() {
		foreach ( \BuddyBot\Advisor\Rest\SuggestionsController::ROUTES as $key => $r ) {
			$this->assertContains( $r[7], Schema::names(), $key );
			$this->assertNotSame( array(), Schema::get( $r[7] )['properties'], $key );
		}
		$res = rest_do_request( new \WP_REST_Request( 'OPTIONS', '/bbai/v1/suggestions' ) );
		$this->assertSame( 'bbai_suggestion_summary', $res->get_data()['schema']['title'] );
	}

	public function test_show_matches_schema() {
		list( , $id ) = $this->simple();
		$res          = $this->req( 'GET', '/suggestions/' . $id, null, false );
		$this->assertSame( 200, $res->get_status() );
		$data   = $res->get_data();
		$schema = Schema::get( 'Suggestion' );
		$this->assertSame( array_keys( $schema['properties'] ), array_keys( $data ) );
		$this->assertTrue( rest_validate_value_from_schema( $data, $schema, 'suggestion' ) );
		$this->assertSame( $this->hash( $id ), $data['base_hash'] );
		$this->assertSame( 404, $this->req( 'GET', '/suggestions/999999', null, false )->get_status() );
		$this->assertSame( 'bbai_not_found', $this->code( $this->req( 'GET', '/suggestions/999999', null, false ) ) );
	}

	public function test_preview_and_stale() {
		list( $pid, $id ) = $this->simple();
		$res              = $this->req( 'GET', '/suggestions/' . $id . '/preview', null, false, array( 'format' => 'html' ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertArrayHasKey( 'rate_note', $res->get_data() );
		$this->assertNotSame( '', $res->get_data()['diff'] );
		$post = get_post( $pid );
		wp_update_post(
			array(
				'ID'           => $pid,
				'post_content' => str_replace( 'every week', 'each week', $post->post_content ),
			)
		);
		$res = $this->req( 'GET', '/suggestions/' . $id . '/preview', null, false );
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'bbai_stale_suggestion', $this->code( $res ) );
	}

	public function test_apply_happy_path_ignores_body_post_id() {
		list( $pid, $id ) = $this->simple();
		$other            = ApplyKit::post( 'block' );
		$before_other     = get_post( $other )->post_content;
		$revs             = count( wp_get_post_revisions( $pid ) );
		$res              = $this->req(
			'POST',
			'/suggestions/' . $id . '/apply',
			array(
				'base_hash'  => $this->hash( $id ),
				'accept_ops' => array( 0 ),
				'post_id'    => $other,
			)
		);
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$data = $res->get_data();
		$this->assertSame( array_keys( Schema::get( 'ApplyResult' )['properties'] ), array_keys( $data ) );
		$this->assertSame( 'applied', $data['status'] );
		$this->assertSame( $pid, $data['post_id'] );
		$this->assertGreaterThan( 0, $data['revision_id'] );
		$this->assertStringContainsString( 'revision.php?revision=' . $data['revision_id'], $data['revisions_link'] );
		$this->assertGreaterThan( $revs, count( wp_get_post_revisions( $pid ) ) );
		$this->assertStringContainsString( 'soft dry cloth', get_post( $pid )->post_content );
		$this->assertSame( $before_other, get_post( $other )->post_content );
		$this->assertSame( 'applied', $this->repo->find( $id )['status'] );
	}

	public function test_apply_refusals() {
		list( , $id ) = $this->simple();
		$res          = $this->req( 'POST', '/suggestions/' . $id . '/apply', array( 'base_hash' => str_repeat( 'a', 64 ), 'accept_ops' => array( 'op1' ) ) );
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'bbai_stale_suggestion', $this->code( $res ) );
		$res = $this->req( 'POST', '/suggestions/' . $id . '/apply', array( 'base_hash' => $this->hash( $id ), 'accept_ops' => array() ) );
		$this->assertSame( 422, $res->get_status() );
		$this->assertSame( 'bbai_no_op_accepted', $this->code( $res ) );
		$res = $this->req( 'POST', '/suggestions/' . $id . '/apply', array( 'base_hash' => $this->hash( $id ), 'accept_ops' => array( 'op9' ) ) );
		$this->assertSame( 400, $res->get_status() );
		$res = $this->req( 'POST', '/suggestions/' . $id . '/apply', array( 'base_hash' => $this->hash( $id ), 'accept_ops' => array( 'op1' ), 'surprise' => 1 ) );
		$this->assertSame( 400, $res->get_status() );

		$pid   = ApplyKit::post( 'block' );
		$needs = array(
			array(
				'id'     => 'n1',
				'kind'   => 'number',
				'prompt' => 'How many widgets did you test?',
			),
		);
		$nid   = ApplyKit::insert( $pid, array( ApplyKit::op( 'replace_block', ApplyKit::leaf( $pid, '1' ), '<p>We tested [[INPUT:n1]] widgets.</p>' ) ), array( 'needs' => $needs ) );
		$res   = $this->req( 'POST', '/suggestions/' . $nid . '/apply', array( 'base_hash' => $this->hash( $nid ), 'accept_ops' => array( 'op1' ) ) );
		$this->assertSame( 422, $res->get_status() );
		$this->assertSame( 'bbai_missing_input', $this->code( $res ) );
		$this->assertSame( 'needs_input', $this->repo->find( $nid )['status'] );
	}

	public function test_patch_saves_inputs_and_decisions() {
		$pid   = ApplyKit::post( 'block' );
		$needs = array(
			array(
				'id'     => 'n1',
				'kind'   => 'number',
				'prompt' => 'How many widgets did you test?',
			),
		);
		$id    = ApplyKit::insert( $pid, array( ApplyKit::op( 'replace_block', ApplyKit::leaf( $pid, '1' ), '<p>We tested [[INPUT:n1]] widgets.</p>' ) ), array( 'needs' => $needs ) );
		$res   = $this->req(
			'PATCH',
			'/suggestions/' . $id,
			array(
				'op_decisions' => array(
					array(
						'index'    => 0,
						'decision' => 'accept',
					),
				),
				'input_values' => array( 'n1' => '12' ),
			)
		);
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertSame( 'proposed', $res->get_data()['status'] );
		$this->assertSame( array( 'n1' => '12' ), $res->get_data()['input_values'] );
		$this->assertSame( 'accept', $res->get_data()['op_decisions'][0]['decision'] );
		$this->assertSame( 400, $this->req( 'PATCH', '/suggestions/' . $id, array( 'nope' => 1 ) )->get_status() );
		$this->assertSame( 400, $this->req( 'PATCH', '/suggestions/' . $id, array( 'op_decisions' => array( array( 'index' => 5, 'decision' => 'accept' ) ) ) )->get_status() );
	}

	public function test_new_post_apply_returns_draft() {
		$id  = ApplyKit::plain(
			'new_post',
			array(
				'payload' => array(
					'post' => array(
						'title'       => 'Storing widgets',
						'blocks_html' => "<!-- wp:paragraph -->\n<p>Keep widgets dry.</p>\n<!-- /wp:paragraph -->",
						'slug'        => 'storing-widgets',
						'excerpt'     => 'How to store widgets.',
						'status'      => 'draft',
					),
				),
			)
		);
		$res = $this->req( 'POST', '/suggestions/' . $id . '/apply', array( 'base_hash' => $this->hash( $id ), 'accept_ops' => array(), 'publish_status' => 'pending' ) );
		$this->assertSame( 400, $res->get_status() );
		$res = $this->req( 'POST', '/suggestions/' . $id . '/apply', array( 'base_hash' => $this->hash( $id ), 'accept_ops' => array(), 'publish_status' => 'draft' ) );
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$data = $res->get_data();
		$this->assertSame( 'draft', get_post( $data['post_id'] )->post_status );
		$this->assertSame( $data['post_id'], $data['new_post']['post_id'] );
		$this->assertSame( $this->admin, $data['new_post']['author_id'] );
		$this->assertStringContainsString( 'action=edit', $data['new_post']['edit_url'] );
	}

	public function test_discard_confirm_and_undo_discard_rules() {
		list( , $id ) = $this->simple();
		$res          = $this->req( 'POST', '/suggestions/' . $id . '/discard', array( 'mode' => 'permanent', 'reason_code' => 'other' ) );
		$this->assertSame( 428, $res->get_status() );
		$this->assertSame( 'bbai_confirm_required', $this->code( $res ) );
		$this->assertSame( 'proposed', $this->repo->find( $id )['status'] );
		$res = $this->req( 'POST', '/suggestions/' . $id . '/discard', array( 'mode' => 'idea', 'reason_code' => 'not_relevant', 'note' => 'Not now.' ) );
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$token = $res->get_data()['undo_token'];
		$this->assertSame( 'discarded_idea', $res->get_data()['suggestion']['status'] );
		$other = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $other );
		}
		wp_set_current_user( $other );
		$res = $this->req( 'POST', '/suggestions/' . $id . '/undo-discard', array( 'token' => $token ) );
		$this->assertSame( 403, $res->get_status() );
		wp_set_current_user( $this->admin );
		$this->clock->advance( 11 );
		$res = $this->req( 'POST', '/suggestions/' . $id . '/undo-discard', array( 'token' => $token ) );
		$this->assertSame( 410, $res->get_status() );
		$this->assertSame( 'bbai_undo_expired', $this->code( $res ) );

		list( , $id2 ) = $this->simple( array(), array( 'query' => 'seal cleaning schedule', 'title' => 'Seal cleaning' ) );
		$res           = $this->req( 'POST', '/suggestions/' . $id2 . '/discard', array( 'mode' => 'idea' ) );
		$res           = $this->req( 'POST', '/suggestions/' . $id2 . '/undo-discard', array( 'token' => $res->get_data()['undo_token'] ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'proposed', $res->get_data()['status'] );
	}

	public function test_bulk_discard() {
		$this->assertSame( 400, $this->req( 'POST', '/suggestions/bulk-discard', array( 'ids' => range( 1, 51 ), 'mode' => 'idea' ) )->get_status() );
		list( , $a ) = $this->simple();
		list( , $b ) = $this->simple();
		$this->assertSame( 428, $this->req( 'POST', '/suggestions/bulk-discard', array( 'ids' => array( $a, $b ), 'mode' => 'permanent' ) )->get_status() );
		$res = $this->req( 'POST', '/suggestions/bulk-discard', array( 'ids' => array( $a, $b, 999999 ), 'mode' => 'idea', 'reason_code' => 'other' ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( array( $a, $b ), array_column( $res->get_data()['done'], 'id' ) );
		$this->assertSame( array( 999999 ), array_column( $res->get_data()['failed'], 'id' ) );
		$this->assertSame( 'discarded_idea', $this->repo->find( $a )['status'] );
	}

	public function test_undo_needs_confirm_and_refuses_after_edit() {
		list( $pid, $id ) = $this->simple();
		$this->assertSame( 200, $this->req( 'POST', '/suggestions/' . $id . '/apply', array( 'base_hash' => $this->hash( $id ), 'accept_ops' => array( 'op1' ) ) )->get_status() );
		$this->assertSame( 428, $this->req( 'POST', '/suggestions/' . $id . '/undo', array() )->get_status() );
		$show = $this->req( 'GET', '/suggestions/' . $id, null, false )->get_data();
		$this->assertTrue( $show['can_undo']['ok'] );
		wp_update_post(
			array(
				'ID'           => $pid,
				'post_content' => get_post( $pid )->post_content . "\n<!-- wp:paragraph -->\n<p>Human edit.</p>\n<!-- /wp:paragraph -->",
			)
		);
		$res = $this->req( 'POST', '/suggestions/' . $id . '/undo', array( 'confirm' => true ) );
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'bbai_post_changed_since_apply', $this->code( $res ) );
		$this->assertArrayHasKey( 'revisions_link', $res->get_data()['data'] );
	}

	public function test_undo_happy_path() {
		list( $pid, $id ) = $this->simple();
		$before           = get_post( $pid )->post_content;
		$this->req( 'POST', '/suggestions/' . $id . '/apply', array( 'base_hash' => $this->hash( $id ), 'accept_ops' => array( 'op1' ) ) );
		$res = $this->req( 'POST', '/suggestions/' . $id . '/undo', array( 'confirm' => true ) );
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertSame( $before, get_post( $pid )->post_content );
	}

	public function test_regenerate_limits_and_refine() {
		list( , $id ) = $this->simple( array(), array( 'over' => array( 'regen_count' => 9 ) ) );
		$res          = $this->req( 'POST', '/suggestions/' . $id . '/regenerate', array( 'reasons' => array( 'wrong_tone' ), 'note' => 'Shorter.' ) );
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'bbai_regen_limit', $this->code( $res ) );
		$this->assertSame( 400, $this->req( 'POST', '/suggestions/' . $id . '/regenerate', array( 'note' => str_repeat( 'x', 301 ) ) )->get_status() );
		$this->assertSame( 400, $this->req( 'POST', '/suggestions/' . $id . '/regenerate', array( 'reasons' => array( 'bogus' ) ) )->get_status() );
		add_filter(
			'bbai_rest_rate_limit',
			static function ( $limit, $route ) {
				return 'sugg_regenerate' === $route ? array( 3, 3600 ) : $limit;
			},
			10,
			2
		);
		$res = $this->req( 'POST', '/suggestions/' . $id . '/regenerate', array() );
		$this->assertSame( 429, $res->get_status() );
		$this->assertSame( 'bbai_rate_limited', $this->code( $res ) );
		$res = $this->req( 'POST', '/suggestions/' . $id . '/refine', array() );
		$this->assertSame( 501, $res->get_status() );
		$this->assertSame( 'bbai_not_available', $this->code( $res ) );
	}

	/**
	 * D-132: `can_edit` separates "cannot edit" from "nothing saved" (input_values null in both).
	 */
	public function test_can_edit_per_role() {
		list( , $id ) = $this->simple();
		$admin        = get_current_user_id();
		$item         = $this->req( 'GET', '/suggestions/' . $id, null, false )->get_data();
		$this->assertTrue( $item['can_edit'], 'admin' );
		$this->assertNull( $item['input_values'] );
		$this->assertTrue( $this->req( 'GET', '/suggestions/' . $id . '/preview', null, false )->get_data()['can_edit'] );
		$cap = static function ( $v, $ctx ) {
			return 'review' === $ctx ? 'read' : $v;
		};
		add_filter( 'bbai_capability', $cap, 10, 2 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$res = $this->req( 'GET', '/suggestions/' . $id, null, false );
		$this->assertSame( 200, $res->get_status(), 'reviewer reads' );
		$this->assertFalse( $res->get_data()['can_edit'], 'reviewer without edit rights' );
		$this->assertNull( $res->get_data()['input_values'] );
		$this->assertSame( 403, $this->req( 'GET', '/suggestions/' . $id . '/preview', null, false )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$res = $this->req( 'GET', '/suggestions/' . $id, null, false );
		$this->assertTrue( $res->get_data()['can_edit'], 'editor' );
		$this->assertTrue( $this->req( 'GET', '/suggestions/' . $id . '/preview', null, false )->get_data()['can_edit'] );
		wp_set_current_user( 0 );
		$res = $this->req( 'GET', '/suggestions/' . $id, null, false );
		$this->assertContains( $res->get_status(), array( 401, 403 ), 'anonymous' );
		$this->assertArrayNotHasKey( 'can_edit', (array) $res->get_data() );
		remove_filter( 'bbai_capability', $cap, 10 );
		wp_set_current_user( $admin );
	}

	public function test_task_done() {
		$id = ApplyKit::plain(
			'manual_task',
			array(
				'payload' => array(
					'steps' => array(
						array(
							'n'       => 1,
							'heading' => 'Edit the intro',
						),
					),
				),
			)
		);
		$this->assertSame( 400, $this->req( 'POST', '/suggestions/' . $id . '/task-done', array( 'done' => false ) )->get_status() );
		$res = $this->req( 'POST', '/suggestions/' . $id . '/task-done', array( 'done' => true ) );
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertSame( 'applied', $res->get_data()['status'] );
		$this->assertSame( 'Edit the intro', $res->get_data()['steps'][0]['heading'] );
	}
}
