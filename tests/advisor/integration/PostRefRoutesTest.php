<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/RestTestCase.php';

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Rest\PostRef;
use BuddyBot\Advisor\Rest\Schema;
use BuddyBot\Advisor\Rest\StatusController;
use BuddyBot\Advisor\Support\Clock;

/**
 * H-21 (WP-19d): rows that name a post carry `post_title` (read_post) and `edit_link`
 * (edit_post) for the current user; the shared insights cache never holds either.
 */
class PostRefRoutesTest extends RestTestCase {

	private $pub;
	private $priv;
	private $n = 0;

	public function set_up() {
		parent::set_up();
		delete_transient( StatusController::INSIGHTS_KEY );
		$this->pub  = self::factory()->post->create(
			array(
				'post_title'  => 'Public <b>widgets</b>',
				'post_author' => $this->admin,
			)
		);
		$this->priv = self::factory()->post->create(
			array(
				'post_title'  => 'Secret plans',
				'post_status' => 'private',
				'post_author' => $this->admin,
			)
		);
		add_filter( 'bbai_capability', array( self::class, 'review_read' ), 10, 2 );
	}

	/** @var mixed Entitlements service to put back after a test that swapped it. */
	private $restore_ent = null;

	public function tear_down() {
		if ( null !== $this->restore_ent ) {
			$orig = $this->restore_ent;
			\BuddyBot\Advisor\Bootstrap::container()->set( 'entitlements', fn() => $orig );
			$this->restore_ent = null;
		}
		delete_transient( StatusController::INSIGHTS_KEY );
		wp_set_current_user( $this->admin );
		parent::tear_down();
	}

	public static function review_read( $v, $ctx ) {
		return 'review' === $ctx ? 'read' : $v;
	}

	private function row( $pid ) {
		++$this->n;
		return $this->repo->insert(
			array(
				'run_id'        => 1,
				'plan_item_key' => 'p' . $this->n,
				'type'          => 'edit_existing',
				'status'        => 'applied',
				'post_id'       => $pid,
				'decided_by'    => $this->admin,
				'decided_gmt'   => Clock::now_gmt( -DAY_IN_SECONDS ),
				'outcome_json'  => array(
					'verdict'      => 'improved',
					'change_kind'  => 'title_meta',
					'measured_gmt' => Clock::now_gmt(),
				),
			)
		);
	}

	/**
	 * Users and what they may see: [user id, sees private title, edits public, edits private].
	 */
	private function users() {
		$f = self::factory()->user;
		return array(
			'administrator'   => array( $this->admin, true, true, true ),
			'editor'          => array( $f->create( array( 'role' => 'editor' ) ), true, true, true ),
			'author, not own' => array( $f->create( array( 'role' => 'author' ) ), false, false, false ),
			'reviewer only'   => array( $f->create( array( 'role' => 'subscriber' ) ), false, false, false ),
		);
	}

	private function check( $label, array $row, $pid, $sees_priv, $edits ) {
		$title = $pid === $this->pub ? 'Public widgets' : ( $sees_priv ? 'Private: Secret plans' : '' );
		$this->assertSame( $title, $row['post_title'], $label . ' title' );
		if ( $edits ) {
			$this->assertIsString( $row['edit_link'], $label . ' link' );
			$this->assertStringContainsString( 'post=' . $pid . '&action=edit', $row['edit_link'], $label . ' raw link' );
		} else {
			$this->assertNull( $row['edit_link'], $label . ' link' );
		}
	}

	public function test_outcomes_and_history_rows_per_capability() {
		$a = $this->row( $this->pub );
		$b = $this->row( $this->priv );
		foreach ( $this->users() as $label => $u ) {
			wp_set_current_user( $u[0] );
			$out = $this->req( 'GET', '/outcomes', null, false );
			$this->assertSame( 200, $out->get_status(), $label );
			$rows = array_column( $out->get_data()['rows'], null, 'suggestion_id' );
			$this->assertSame( $this->pub, $rows[ $a ]['post_id'] );
			$this->check( $label . ' outcomes pub', $rows[ $a ], $this->pub, $u[1], $u[2] );
			if ( $u[1] ) {
				$this->check( $label . ' outcomes priv', $rows[ $b ], $this->priv, true, $u[3] );
			} else {
				$this->assertArrayNotHasKey( $b, $rows, $label . ' outcomes drops unreadable rows (F-12)' );
			}
			$his = array_column( $this->req( 'GET', '/history', null, false )->get_data(), null, 'id' );
			$this->check( $label . ' history pub', $his[ $a ], $this->pub, $u[1], $u[2] );
			if ( $u[1] ) {
				$this->check( $label . ' history priv', $his[ $b ], $this->priv, true, $u[3] );
			} else {
				$this->assertArrayNotHasKey( $b, $his, $label . ' history drops unreadable rows (F-12)' );
			}
			foreach ( array( 'OutcomeRow' => $rows[ $a ], 'HistoryRow' => $his[ $a ] ) as $name => $r ) {
				$this->assertTrue( rest_validate_value_from_schema( $r, Schema::get( $name ) ), $label . ' ' . $name );
				$this->assertSame( array(), array_diff( array_keys( $r ), array_keys( Schema::get( $name )['properties'] ) ), $name . ' keys' );
			}
		}
	}

	public function test_insights_rows_per_capability_and_cache_holds_no_titles() {
		// The competing list is plan gated (H-03): this test is about post titles, so give it a plan that has the feature.
		$orig = \BuddyBot\Advisor\Bootstrap::container()->get( 'entitlements' );
		\BuddyBot\Advisor\Bootstrap::container()->set( 'entitlements', fn() => new \BuddyBot\Advisor\Tests\Doubles\FakeEntitlement() );
		$this->restore_ent = $orig;
		$cached = array(
			'lists'         => array(
				'close_to_page_one'         => array(
					array(
						'post_id'     => $this->pub,
						'query'       => 'q',
						'position'    => 12.0,
						'impressions' => 9,
					),
					array(
						'post_id'     => $this->priv,
						'query'       => 'q2',
						'position'    => 14.0,
						'impressions' => 3,
					),
				),
				'losing_traffic'            => array(),
				'competing_pages'           => array(
					array(
						'query'    => 'q',
						'post_ids' => array( $this->pub, $this->priv ),
					),
				),
				'unmapped_with_impressions' => array( array( 'impressions' => 4 ) ),
			),
			'kpis'          => array( 'clicks_w0' => 0 ),
			'generated_gmt' => Clock::now_gmt(),
		);
		set_transient( StatusController::INSIGHTS_KEY, $cached, 60 );
		foreach ( $this->users() as $label => $u ) {
			wp_set_current_user( $u[0] );
			$res = $this->req( 'GET', '/insights', null, false );
			$this->assertSame( 200, $res->get_status(), $label );
			$l = $res->get_data()['lists'];
			$this->check( $label . ' close pub', $l['close_to_page_one'][0], $this->pub, $u[1], $u[2] );
			$this->check( $label . ' close priv', $l['close_to_page_one'][1], $this->priv, $u[1], $u[3] );
			$comp = $l['competing_pages'][0];
			$this->check( $label . ' competing', $comp, $this->pub, $u[1], $u[2] );
			$this->check(
				$label . ' related',
				array(
					'post_title' => $comp['related_post_title'],
					'edit_link'  => $comp['related_edit_link'],
				),
				$this->priv,
				$u[1],
				$u[3]
			);
			$this->assertArrayNotHasKey( 'post_title', $l['unmapped_with_impressions'][0], 'rows without a post stay as they are' );
			$this->assertTrue( rest_validate_value_from_schema( $comp, Schema::get( 'InsightRow' ) ), $label );
		}
		$this->assertSame( $cached, get_transient( StatusController::INSIGHTS_KEY ), 'cache untouched' );
		$json = wp_json_encode( get_transient( StatusController::INSIGHTS_KEY ) );
		$this->assertStringNotContainsString( 'post_title', $json );
		$this->assertStringNotContainsString( 'edit_link', $json );

		delete_transient( StatusController::INSIGHTS_KEY );
		wp_set_current_user( $this->admin );
		$this->assertSame( 200, $this->req( 'GET', '/insights', null, false )->get_status() );
		$fresh = wp_json_encode( get_transient( StatusController::INSIGHTS_KEY ) );
		$this->assertStringNotContainsString( 'post_title', $fresh, 'a fresh cache write holds no titles' );
		$this->assertStringNotContainsString( 'edit_link', $fresh );
	}

	public function test_discard_rows_carry_edit_link_per_capability() {
		list( $pid, $id ) = $this->simple();
		$this->assertIsArray( Bootstrap::container()->get( 'discards' )->discard( $id, 'idea', array( 'code' => 'not_relevant', 'note' => '' ), $this->admin ) );
		wp_set_current_user( $this->admin );
		$cap = static function ( $v, $ctx ) {
			return 'manage' === $ctx ? 'read' : $v;
		};
		foreach ( $this->users() as $label => $u ) {
			wp_set_current_user( $u[0] );
			add_filter( 'bbai_capability', $cap, 10, 2 );
			$res = $this->req( 'GET', '/discards', null, false );
			remove_filter( 'bbai_capability', $cap, 10 );
			$this->assertSame( 200, $res->get_status(), $label );
			$row  = $res->get_data()[0];
			$edit = current_user_can( 'edit_post', $pid );
			$this->assertSame( $edit ? get_edit_post_link( $pid, 'raw' ) : null, $row['edit_link'], $label );
			$this->assertTrue( rest_validate_value_from_schema( $row, Schema::get( 'DiscardRow' ) ), $label );
		}
	}

	public function test_helper_blank_for_missing_post_and_logged_out() {
		$this->assertSame(
			array(
				'post_title' => '',
				'edit_link'  => null,
			),
			PostRef::for( 0 )
		);
		$this->assertSame( '', PostRef::for( 999999 )['post_title'] );
		wp_set_current_user( 0 );
		$this->assertSame( '', PostRef::for( $this->pub )['post_title'], 'read_post needs a logged-in reader' );
		$this->assertSame( '', PostRef::for( $this->priv )['post_title'] );
		$this->assertNull( PostRef::for( $this->pub )['edit_link'] );
	}
}
