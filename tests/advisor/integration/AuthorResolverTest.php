<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/SuggestionsTestCase.php';

use BuddyBot\Advisor\Authoring\AuthorResolver;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Suggestions\Suggestion;
use BuddyBot\Advisor\Tests\Doubles\ApplyKit;

/**
 * Author for new posts (WP-16a).
 *
 * @covers-req SUG-120
 * @covers-req SUG-121
 * @covers-req SUG-122
 */
class AuthorResolverTest extends SuggestionsTestCase {

	public function tear_down() {
		delete_option( Options::SETTINGS );
		parent::tear_down();
	}

	private function set( array $authorship ) {
		update_option( Options::SETTINGS, array( Options::SET_AUTHORSHIP => $authorship ) );
	}

	private function sugg( array $post = array() ) {
		$id = ApplyKit::plain( 'new_post', array( 'payload' => array( 'post' => $post + array( 'title' => 'T' ) ) ) );
		return Suggestion::from_row( $this->repo->find( $id ) );
	}

	public function test_sanitize_ints_and_unknown_mode() {
		$s = AuthorResolver::sanitize(
			array(
				'mode'         => 'everyone',
				'user_ids'     => array( '3', 'x', -1, 4 ),
				'category_map' => array(
					'5' => '7',
					'a' => 2,
				),
			)
		);
		$this->assertSame( 'approver', $s['mode'] );
		$this->assertSame( array( 3, 4 ), $s['user_ids'] );
		$this->assertSame( array( 5 => 7 ), $s['category_map'] );
		$this->assertSame( 'approver', AuthorResolver::setting()['mode'] );
	}

	public function test_deleted_user_and_subscriber_skipped_with_set_003() {
		$approver = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$sub      = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$gone     = self::factory()->user->create( array( 'role' => 'author' ) );
		$author   = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_delete_user( $gone );
		$this->set(
			array(
				'mode'     => 'round_robin',
				'user_ids' => array( $gone, $sub, $author ),
			)
		);
		$r   = new AuthorResolver( $this->log );
		$out = $r->resolve( $this->sugg(), $approver );
		$this->assertSame( $author, $out['user_id'] );
		$this->assertCount( 2, $out['warnings'] );
		$codes = array_column( array_column( $this->warnings(), 2 ), 'code' );
		$this->assertSame( array( 'AI-SET-003', 'AI-SET-003' ), $codes );
	}

	public function test_all_invalid_falls_back_to_approver() {
		$approver = self::factory()->user->create( array( 'role' => 'editor' ) );
		$sub      = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->set(
			array(
				'mode'     => 'single',
				'user_ids' => array( $sub ),
			)
		);
		$out = ( new AuthorResolver( $this->log ) )->resolve( $this->sugg(), $approver );
		$this->assertSame( $approver, $out['user_id'] );
		$this->set(
			array(
				'mode'             => 'per_category',
				'category_map'     => array( 99 => $sub ),
				'fallback_user_id' => 0,
			)
		);
		$this->assertSame( $approver, ( new AuthorResolver() )->resolve( $this->sugg( array( 'category_term_ids' => array( 99 ) ) ), $approver )['user_id'] );
	}

	public function test_cursor_advances_only_on_advance() {
		$a = self::factory()->user->create( array( 'role' => 'author' ) );
		$b = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->set(
			array(
				'mode'     => 'round_robin',
				'user_ids' => array( $a, $b ),
			)
		);
		$r = new AuthorResolver();
		$this->assertSame( $a, $r->resolve( $this->sugg(), 1 )['user_id'] );
		$this->assertSame( $a, $r->resolve( $this->sugg(), 1 )['user_id'] );
		$r->advance();
		$this->assertSame( $b, $r->resolve( $this->sugg(), 1 )['user_id'] );
		$r->advance();
		$this->assertSame( $a, $r->resolve( $this->sugg(), 1 )['user_id'] );
	}

	public function test_cli_authorship_show_lists_mode_and_valid_ids_only() {
		$a   = self::factory()->user->create( array( 'role' => 'author' ) );
		$sub = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->set(
			array(
				'mode'     => 'round_robin',
				'user_ids' => array( $a, $sub ),
			)
		);
		$this->assertSame( array( 'mode: round_robin', 'valid_user_ids: ' . $a ), \BuddyBot\Advisor\Cli\Suggestion_Commands::authorship_data() );
	}
}
