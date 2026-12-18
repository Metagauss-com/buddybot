<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/AbilitiesTestCase.php';

use BuddyBot\Advisor\Abilities\Registrar;

/**
 * Permission sweep over abilities and the matching REST routes (WP-17d): anonymous, subscriber,
 * editor without a mapping, reviewer (mapped) and admin.
 *
 * @covers-req JOB-400
 * @covers-req JOB-403
 * @covers-req JOB-452
 */
class AbilitiesPermissionTest extends AbilitiesTestCase {

	const REST = array(
		'bbai/list-suggestions'   => '/suggestions',
		'bbai/get-run-status'     => '/runs/active',
		'bbai/get-opportunities'  => '/insights',
		'bbai/get-budget-status'  => '/budget',
	);

	private $sid;

	public function set_up() {
		parent::set_up();
		self::fire();
		list( , $this->sid ) = $this->simple(); // Post authored by the admin.
	}

	private function input( $id ) {
		return 'bbai/get-suggestion' === $id ? array( 'id' => $this->sid ) : null;
	}

	private function allowed( $id ) {
		$out = wp_get_ability( $id )->execute( $this->input( $id ) );
		if ( is_wp_error( $out ) ) {
			$this->assertSame( 'ability_invalid_permissions', $out->get_error_code(), $id );
			return false;
		}
		return true;
	}

	private function rest_status( $path ) {
		return $this->req( 'GET', $path )->get_status();
	}

	public function test_anonymous_and_subscriber_refused_everywhere() {
		foreach ( array( 0, self::factory()->user->create( array( 'role' => 'subscriber' ) ) ) as $user ) {
			wp_set_current_user( $user );
			foreach ( Registrar::IDS as $id ) {
				$this->assertFalse( $this->allowed( $id ), "user $user $id" );
			}
			foreach ( self::REST as $path ) {
				$this->assertSame( 0 === $user ? 401 : 403, $this->rest_status( $path ), "user $user $path" );
			}
			$this->assertSame( 0 === $user ? 401 : 403, $this->rest_status( '/suggestions/' . $this->sid ) );
		}
	}

	public function test_editor_without_mapping_refused() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		foreach ( Registrar::IDS as $id ) {
			$this->assertFalse( $this->allowed( $id ), $id );
		}
		foreach ( self::REST as $path ) {
			$this->assertSame( 403, $this->rest_status( $path ), $path );
		}
	}

	public function test_reviewer_needs_edit_post_on_target_and_manage_for_budget() {
		self::reviewer_mapping();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertTrue( $this->allowed( 'bbai/list-suggestions' ) );
		$this->assertTrue( $this->allowed( 'bbai/get-run-status' ) );
		$this->assertTrue( $this->allowed( 'bbai/get-opportunities' ) );
		$this->assertFalse( $this->allowed( 'bbai/get-suggestion' ), 'no edit_post on the admin post' );
		// GET /suggestions/{id} needs read_post only (WP-17a); the ability is stricter (edit_post too).
		$this->assertSame( 200, $this->rest_status( '/suggestions/' . $this->sid ) );
		$this->assertFalse( $this->allowed( 'bbai/get-budget-status' ), 'budget is bbai_manage, as GET /budget' );
		$this->assertSame( 403, $this->rest_status( '/budget' ) );
		// Own post: allowed.
		$mine = $this->simple( array( 'post_author' => get_current_user_id() ) )[1];
		$this->assertNotWPError( wp_get_ability( 'bbai/get-suggestion' )->execute( array( 'id' => $mine ) ) );
	}

	public function test_admin_gets_data() {
		foreach ( Registrar::IDS as $id ) {
			$this->assertTrue( $this->allowed( $id ), $id );
		}
		foreach ( self::REST as $path ) {
			$this->assertSame( 200, $this->rest_status( $path ), $path );
		}
	}
}
