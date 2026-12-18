<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/ApplyTestCase.php';

use BuddyBot\Advisor\Apply\ApplyService;
use BuddyBot\Advisor\Apply\NewPostCreator;
use BuddyBot\Advisor\Ops\OpExecutor;
use BuddyBot\Advisor\Ops\OpSchema;
use BuddyBot\Advisor\Ops\PostTypeRules;
use BuddyBot\Advisor\Pipeline\Block_Index;
use BuddyBot\Advisor\Tests\Doubles\ApplyKit;
use BuddyBot\Advisor\Tests\Doubles\PipelineKit;

/**
 * Product op rules (WP-16d, SUG-174, TST-158).
 *
 * @covers-req SUG-174
 * @covers-req TST-158
 */
class ProductRulesTest extends ApplyTestCase {

	/** @var callable */
	private $types;

	public function set_up() {
		parent::set_up();
		register_post_type(
			'product',
			array(
				'public'   => true,
				'supports' => array( 'title', 'editor', 'excerpt' ),
			)
		);
		$this->types = static function () {
			return array( 'post', 'page', 'product' );
		};
		add_filter( 'bbai_supported_post_types', $this->types );
	}

	public function tear_down() {
		remove_filter( 'bbai_supported_post_types', $this->types );
		unregister_post_type( 'product' );
		parent::tear_down();
	}

	private function product() {
		$p  = static function ( $t ) {
			return "<!-- wp:paragraph -->\n<p>" . $t . "</p>\n<!-- /wp:paragraph -->";
		};
		$id = PipelineKit::post(
			$p( 'A sturdy widget for daily cleaning tasks at home.' ) . "\n\n" . $p( 'This widget weighs 2 kg and measures 30 cm.' ),
			array(
				'post_type'    => 'product',
				'post_excerpt' => 'Sturdy widget.',
			)
		);
		foreach ( array(
			'_price'              => '19.99',
			'_regular_price'      => '24.99',
			'_sale_price'         => '19.99',
			'_sku'                => 'WID-1',
			'_stock'              => '7',
			'_stock_status'       => 'instock',
			'_product_attributes' => array( 'color' => array( 'name' => 'Color' ) ),
		) as $k => $v ) {
			update_post_meta( $id, $k, $v );
		}
		Block_Index::reset();
		return $id;
	}

	private static function protected_meta( $id ) {
		$out = array();
		foreach ( get_post_meta( $id ) as $k => $v ) {
			if ( 0 === strpos( $k, '_' ) && 0 !== strpos( $k, '_edit_' ) && 0 !== strpos( $k, '_bbai' ) ) {
				$out[ $k ] = $v;
			}
		}
		ksort( $out );
		return $out;
	}

	public function test_allowed_ops_for_products() {
		$id      = $this->product();
		$allowed = PostTypeRules::allowed_ops( get_post( $id ) );
		foreach ( array( 'replace_block', 'insert_after', 'update_title', 'update_meta:excerpt', 'update_meta:seo_title', 'update_image_alt' ) as $k ) {
			$this->assertContains( $k, $allowed, $k );
		}
		$this->assertNotContains( 'update_slug', $allowed );
		$this->assertNotContains( 'update_taxonomy_suggestion', $allowed );
		$this->assertSame( 'unsupported', OpSchema::support( array( 'op' => 'update_slug' ), array( 'post' => get_post( $id ) ) ) );

		$row = ApplyKit::wp14_row(
			$id,
			array(
				ApplyKit::op( 'replace_block', ApplyKit::leaf( $id, '0' ), '<p>A sturdy widget that makes home cleaning quick.</p>' ),
				ApplyKit::op( 'update_slug', null, '', array( 'new_value' => 'new-slug' ) ),
			)
		);
		$this->assertIsArray( $row );
		$this->assertCount( 1, $row['payload']['ops'] );
		$this->assertSame( 'replace_block', $row['payload']['ops'][0]['op'] );
		$this->assertSame( 'update_slug', $row['payload']['dropped_ops'][0]['op'] );
		$this->assertSame( 'post_type_rules', $row['payload']['dropped_ops'][0]['reason'] );
	}

	public function test_apply_leaves_protected_meta_untouched() {
		$id     = $this->product();
		$before = self::protected_meta( $id );
		$sid    = ApplyKit::insert(
			$id,
			array(
				ApplyKit::op( 'replace_block', ApplyKit::leaf( $id, '0' ), '<p>A sturdy widget that makes home cleaning quick.</p>' ),
				ApplyKit::op(
					'update_meta',
					null,
					'',
					array(
						'meta_field' => 'excerpt',
						'new_value'  => 'A sturdy widget for quick home cleaning.',
					)
				),
			)
		);
		$res    = $this->apply->apply( $sid, array( 'op1', 'op2' ), array(), $this->admin );
		$this->assertIsArray( $res );
		$this->assertSame( 'applied', $res['status'] );
		$this->assertStringContainsString( 'makes home cleaning quick', get_post( $id )->post_content );
		$this->assertSame( 'A sturdy widget for quick home cleaning.', get_post( $id )->post_excerpt );
		$this->assertSame( $before, self::protected_meta( $id ) );
		$this->assertSame( 'product', get_post_type( $id ) );
	}

	public function test_changed_number_dropped_unless_unchanged() {
		$id  = $this->product();
		$row = ApplyKit::wp14_row( $id, array( ApplyKit::op( 'replace_block', ApplyKit::leaf( $id, '1' ), '<p>This widget weighs 3 kg and measures 30 cm.</p>' ) ) );
		$this->assertSame( 'op_not_allowed', $row );
		$row = ApplyKit::wp14_row(
			$id,
			array(
				ApplyKit::op( 'replace_block', ApplyKit::leaf( $id, '1' ), '<p>The widget weighs 2 kg and measures 30 cm in length.</p>' ),
				ApplyKit::op( 'replace_block', ApplyKit::leaf( $id, '0' ), '<p>A sturdy widget, now 40% lighter.</p>' ),
			)
		);
		$this->assertIsArray( $row );
		$this->assertCount( 1, $row['payload']['ops'] );
		$this->assertStringContainsString( 'weighs 2 kg', $row['payload']['ops'][0]['new_html'] );
		$this->assertSame( 'product_fact', $row['payload']['dropped_ops'][0]['reason'] );
		$this->assertFalse( PostTypeRules::changes_product_fact( 'Weighs 2 kg.', 'Weighs 4 kg.', array( '4 kg' ) ) );
	}

	public function test_new_post_of_type_product_refused() {
		$creator     = new NewPostCreator( $this->repo, $this->machine, $this->lock, $this->log );
		$this->apply = new ApplyService( $this->repo, $this->machine, new OpExecutor(), $this->lock, $this->log, fn() => $creator );
		$before      = wp_count_posts( 'product' )->draft ?? 0;
		$sid         = ApplyKit::plain(
			'new_post',
			array(
				'payload' => array(
					'post' => array(
						'title'       => 'Widget kit',
						'blocks_html' => "<!-- wp:paragraph -->\n<p>Kit.</p>\n<!-- /wp:paragraph -->",
						'post_type'   => 'product',
					),
				),
			)
		);
		$res         = $this->apply->apply( $sid, array(), array(), $this->admin );
		$this->assertSame( 'AI-APL-003', $res->get_error_data()['catalogue'] );
		$this->assertSame( $before, wp_count_posts( 'product' )->draft ?? 0 );
	}
}
