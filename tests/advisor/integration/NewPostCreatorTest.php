<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/ApplyTestCase.php';

use BuddyBot\Advisor\Apply\ApplyService;
use BuddyBot\Advisor\Apply\NewPostCreator;
use BuddyBot\Advisor\Authoring\DisclosureMeta;
use BuddyBot\Advisor\Ops\OpExecutor;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Tests\Doubles\ApplyKit;

/**
 * Approved new posts become drafts with an existing author (WP-16a).
 *
 * @covers-req SUG-060
 * @covers-req SUG-031
 * @covers-req SUG-120
 * @covers-req SUG-141
 * @covers-req SUG-143
 * @covers-req TST-033
 * @covers-req AC-07-D
 */
class NewPostCreatorTest extends ApplyTestCase {

	/** @var NewPostCreator */
	private $creator;

	public function set_up() {
		parent::set_up();
		$this->creator = new NewPostCreator( $this->repo, $this->machine, $this->lock, $this->log );
		$creator       = $this->creator;
		$this->apply   = new ApplyService( $this->repo, $this->machine, new OpExecutor(), $this->lock, $this->log, fn() => $creator );
	}

	public function tear_down() {
		delete_option( Options::SETTINGS );
		parent::tear_down();
	}

	private function row( array $post = array(), array $over = array() ) {
		$post += array(
			'title'        => 'Storing widgets',
			'blocks_html'  => "<!-- wp:paragraph -->\n<p>Keep widgets dry.</p>\n<!-- /wp:paragraph -->",
			'slug'         => 'storing-widgets',
			'excerpt'      => 'How to store widgets.',
			'status'       => 'draft',
			'seo_title'    => 'Widget storage',
			'image_briefs' => array(
				array(
					'purpose'     => 'Show a shelf',
					'alt_text'    => str_repeat( 'a', 200 ),
					'format_hint' => 'photo',
					'placement'   => array( 'after_block_path' => array( '2', 'x' ) ),
				),
			),
		);
		return ApplyKit::plain(
			'new_post',
			$over + array(
				'payload'        => array( 'post' => $post ),
				'provider'       => 'openai',
				'model'          => 'gpt-x',
				'prompt_version' => 'outline.v1',
			)
		);
	}

	private function posts_count() {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" );
	}

	public function test_draft_created_with_meta_and_result() {
		$id  = $this->row();
		$res = $this->apply->apply( $id, array(), array(), $this->admin );
		$this->assertIsArray( $res );
		$post = get_post( $res['post_id'] );
		$this->assertSame( 'draft', $post->post_status );
		$this->assertSame( $this->admin, (int) $post->post_author );
		$this->assertSame( 'storing-widgets', $post->post_name );
		$this->assertSame( array( 'seo_title' ), $res['seo_pending'] );
		$this->assertSame( 'applied', $this->repo->find( $id )['status'] );
		$this->assertSame( $res['post_id'], (int) $this->repo->find( $id )['created_post_id'] );
		$hist = DisclosureMeta::read( $res['post_id'] )['history'];
		$this->assertSame( 'new_post', $hist[0]['type'] );
		$this->assertSame( 'gpt-x', $hist[0]['model'] );
		$briefs = json_decode( get_post_meta( $res['post_id'], Options::POST_META_IMAGE_BRIEFS, true ), true );
		$this->assertSame( 125, strlen( $briefs[0]['alt_text'] ) );
		$this->assertSame( array( 2 ), $briefs[0]['placement']['after_block_path'] );
		$this->assertSame( '', get_post_meta( $res['post_id'], '_thumbnail_id', true ) );
		$this->assertSame( 0, count( get_posts( array( 'post_type' => 'attachment', 'post_status' => 'any' ) ) ) );
		$this->assertStringNotContainsString( 'Keep widgets', (string) get_post_meta( $res['post_id'], Options::POST_META_ASSISTED, true ) );
		$this->assertSame( 1, did_action( 'bbai_after_new_post' ) );
	}

	public function test_requested_statuses_become_draft() {
		foreach ( array( 'publish', 'future', 'private', 'pending' ) as $st ) {
			$id  = $this->row( array( 'status' => $st ) );
			$res = $this->apply->apply( $id, array(), array(), $this->admin );
			$this->assertSame( 'draft', get_post( $res['post_id'] )->post_status, $st );
			$this->assertContains( 'status_draft', $res['warnings'] );
		}
		$codes = array_column( array_column( $this->log->lines, 2 ), 'code' );
		$this->assertSame( 4, count( array_keys( $codes, 'AI-APL-020', true ) ) );
		$force = static function ( $data ) {
			$data['post_status'] = 'publish';
			return $data;
		};
		add_filter( 'wp_insert_post_data', $force, 50 );
		$res = $this->apply->apply( $this->row(), array(), array(), $this->admin );
		remove_filter( 'wp_insert_post_data', $force, 50 );
		$this->assertSame( 'draft', get_post( $res['post_id'] )->post_status );
	}

	public function test_author_modes_and_no_user_created() {
		$users = count_users()['total_users'];
		$a     = self::factory()->user->create( array( 'role' => 'author' ) );
		$b     = self::factory()->user->create( array( 'role' => 'author' ) );
		$c     = self::factory()->user->create( array( 'role' => 'editor' ) );
		$users = count_users()['total_users'];
		update_option(
			Options::SETTINGS,
			array(
				Options::SET_AUTHORSHIP => array(
					'mode'     => 'single',
					'user_ids' => array( $c ),
				),
			)
		);
		$this->assertSame( $c, $this->apply->apply( $this->row(), array(), array(), $this->admin )['author_id'] );
		update_option(
			Options::SETTINGS,
			array(
				Options::SET_AUTHORSHIP => array(
					'mode'     => 'round_robin',
					'user_ids' => array( $a, $b, $c ),
				),
			)
		);
		$got = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$res   = $this->apply->apply( $this->row(), array(), array(), $this->admin );
			$got[] = (int) get_post( $res['post_id'] )->post_author;
		}
		$this->assertSame( array( $a, $b, $c ), $got );
		$cat = self::factory()->category->create();
		update_option(
			Options::SETTINGS,
			array(
				Options::SET_AUTHORSHIP => array(
					'mode'             => 'per_category',
					'category_map'     => array( $cat => $b ),
					'fallback_user_id' => $a,
				),
			)
		);
		$this->assertSame( $b, $this->apply->apply( $this->row( array( 'category_term_ids' => array( $cat ) ) ), array(), array(), $this->admin )['author_id'] );
		$this->assertSame( $a, $this->apply->apply( $this->row(), array(), array(), $this->admin )['author_id'] );
		$this->assertSame( $users, count_users()['total_users'] );
	}

	public function test_categories_validated_and_tags_rule() {
		$cat   = self::factory()->category->create();
		$tag   = self::factory()->tag->create( array( 'name' => 'Shelving' ) );
		$terms = (int) wp_count_terms( array( 'hide_empty' => false ) );
		$res   = $this->apply->apply(
			$this->row(
				array(
					'category_term_ids' => array( $cat, 999999, $tag ),
					'tag_names'         => array( 'Shelving', 'Brand new tag' ),
				)
			),
			array(),
			array(),
			$this->admin
		);
		$this->assertSame( array( $cat ), wp_get_post_categories( $res['post_id'] ) );
		$this->assertSame( array( 'Shelving' ), wp_get_post_tags( $res['post_id'], array( 'fields' => 'names' ) ) );
		$this->assertContains( 'category_dropped', $res['warnings'] );
		$this->assertContains( 'tag_manual', $res['warnings'] );
		$this->assertSame( $terms, (int) wp_count_terms( array( 'hide_empty' => false ) ) );

		update_option( Options::SETTINGS, array( Options::SET_ALLOW_NEW_TAGS => true ) );
		$res = $this->apply->apply( $this->row( array( 'tag_names' => array( 'Brand new tag' ) ) ), array(), array(), $this->admin );
		$this->assertSame( array( 'Brand new tag' ), wp_get_post_tags( $res['post_id'], array( 'fields' => 'names' ) ) );
	}

	public function test_tokens_svg_product_and_insert_error() {
		$before = $this->posts_count();
		$id     = $this->row(
			array( 'blocks_html' => '<p>Call [[NEEDS:phone]] today.</p>' ),
			array(
				'needs_input' => array(
					array(
						'id'       => 'phone',
						'kind'     => 'text',
						'required' => false,
					),
				),
			)
		);
		$this->assertSame( 'AI-APL-006', $this->apply->apply( $id, array(), array(), $this->admin )->get_error_data()['catalogue'] );
		$res = $this->apply->apply( $id, array(), array( 'phone' => '555 <b>1</b>' ), $this->admin );
		$this->assertIsArray( $res );
		$this->assertStringContainsString( 'Call 555', get_post( $res['post_id'] )->post_content );
		$this->assertStringNotContainsString( '<b>', get_post( $res['post_id'] )->post_content );

		$svg = $this->row( array( 'blocks_html' => '<p>x</p><svg><circle/></svg>' ) );
		$this->assertSame( 'AI-SUG-006', $this->apply->apply( $svg, array(), array(), $this->admin )->get_error_data()['catalogue'] );

		register_post_type( 'product', array( 'public' => true ) );
		add_filter( 'bbai_supported_post_types', $types = static fn() => array( 'post', 'page', 'product' ) );
		$prod = $this->row( array( 'post_type' => 'product' ) );
		$this->assertSame( 'AI-APL-003', $this->apply->apply( $prod, array(), array(), $this->admin )->get_error_data()['catalogue'] );
		remove_filter( 'bbai_supported_post_types', $types );
		unregister_post_type( 'product' );

		$before = $this->posts_count();
		$fail   = $this->row();
		$err    = static fn() => true;
		add_filter( 'wp_insert_post_empty_content', $err );
		$res = $this->apply->apply( $fail, array(), array(), $this->admin );
		remove_filter( 'wp_insert_post_empty_content', $err );
		$this->assertSame( 'AI-APL-021', $res->get_error_data()['catalogue'] );
		$this->assertSame( $before, $this->posts_count() );
		$row = $this->repo->find( $fail );
		$this->assertSame( 'proposed', $row['status'] );
		$this->assertSame( 'insert_failed', $row['last_error'] );
		$this->assertContains( 'AI-APL-021', $this->errors() );
	}

	public function test_second_accept_already_applied_one_post() {
		$id     = $this->row();
		$before = $this->posts_count();
		$first  = $this->apply->apply( $id, array(), array(), $this->admin );
		$second = $this->apply->apply( $id, array(), array(), $this->admin );
		$this->assertSame( 'bbai_already_applied', $second->get_error_code() );
		$this->assertSame( $first['post_id'], $this->creator->create( $this->repo->find( $id ), array(), $this->admin )->get_error_data()['result']['post_id'] );
		$this->assertSame( $before + 1, $this->posts_count() );
	}

	public function test_cron_and_cli_style_calls_refused() {
		$id     = $this->row();
		$before = $this->posts_count();
		add_filter( 'wp_doing_cron', '__return_true' );
		$res = $this->creator->create( $this->repo->find( $id ), array(), $this->admin );
		remove_filter( 'wp_doing_cron', '__return_true' );
		$this->assertSame( 'AI-APL-001', $res->get_error_data()['catalogue'] );
		wp_set_current_user( 0 );
		$this->assertSame( 'AI-APL-001', $this->creator->create( $this->repo->find( $id ), array(), $this->admin )->get_error_data()['catalogue'] );
		$contrib = self::factory()->user->create( array( 'role' => 'contributor' ) );
		wp_set_current_user( $contrib );
		$this->assertSame( 'AI-APL-001', $this->creator->create( $this->repo->find( $id ), array(), $contrib )->get_error_data()['catalogue'] );
		$this->assertSame( $before, $this->posts_count() );
		$this->assertSame( 'proposed', $this->repo->find( $id )['status'] );
	}
}
