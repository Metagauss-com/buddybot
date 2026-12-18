<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once dirname( __DIR__ ) . '/Doubles/PipelineKit.php';

use BuddyBot\Advisor\Pipeline\Block_Index;
use BuddyBot\Advisor\Pipeline\Edit_Validator;
use BuddyBot\Advisor\Pipeline\Link_Target_Builder;
use BuddyBot\Advisor\Pipeline\Text_Extractor;
use BuddyBot\Advisor\Tests\Doubles\PipelineKit;

/**
 * Edit validation rules with fixtures (edit/ cases).
 *
 * @covers-req PIP-110
 * @covers-req PIP-111
 * @covers-req PIP-112
 * @covers-req PIP-113
 * @covers-req PIP-114
 * @covers-req PIP-115
 * @covers-req PIP-116
 * @covers-req PIP-117
 * @covers-req PIP-118
 * @covers-req PIP-121
 * @covers-req PIP-163
 * @covers-req PIP-212
 * @covers-req PIP-222
 */
class EditValidatorTest extends \WP_UnitTestCase {

	private $post;
	private $other;
	private $ix;

	public function set_up() {
		parent::set_up();
		PipelineKit::wipe_posts();
		Block_Index::reset();
		$this->post  = PipelineKit::post( PipelineKit::block_post() . "\n\n<!-- wp:paragraph -->\n<p>" . PipelineKit::words( 60, 'gadget' ) . "</p>\n<!-- /wp:paragraph -->" );
		$this->other = PipelineKit::post( 'Other body', array( 'post_title' => 'Cleaning cloth guide' ) );
		$this->ix    = Block_Index::build( get_post( $this->post ) );
	}

	public function tear_down() {
		PipelineKit::wipe_posts();
		parent::tear_down();
	}

	public static function context( $post_id, array $ix, array $over = array() ) {
		$map = array();
		foreach ( $ix as $n => $leaf ) {
			$map[ $n ] = $leaf + array( 'stub' => false );
		}
		$text = Text_Extractor::post_text( get_post( $post_id ) );
		return $over + array(
			'leaf_map'     => $map,
			'links'        => ( new Link_Target_Builder() )->load( $over['link_map'] ?? array() ),
			'post_text'    => $text,
			'post_id'      => $post_id,
			'protected'    => 'none',
			'allow_body'   => false,
			'action'       => 'edit',
			'meta_current' => array( 'seo_title' => 'Widget care guide' ),
			'evidence'     => array(
				array(
					'key'     => 'E1',
					'text'    => 'The post had 2,000 impressions in the last 90 days at position 11.4.',
					'numbers' => array( 2000, 90, 11.4 ),
				),
			),
			'allowed'      => array_merge( range( 0, 10 ), array( 2000.0, 90.0, 11.4 ) ),
			'sources'      => array( $text, 'The post had 2,000 impressions in the last 90 days at position 11.4.' ),
			'lang'         => 'en',
		);
	}

	public static function op( $kind, $index, $hash, $html = '', array $over = array() ) {
		return $over + array(
			'op'            => $kind,
			'block_index'   => $index,
			'block_hash'    => $hash,
			'new_html'      => $html,
			'meta_field'    => 'none',
			'new_value'     => '',
			'op_reason'     => 'Gives the reader the answer to the main query straight away.',
			'evidence_refs' => array( 'E1' ),
		);
	}

	public static function answer( array $ops, array $over = array() ) {
		return $over + array(
			'change_summary'      => 'Adds a direct answer and tightens the first paragraph.',
			'reasoning'           => array(
				'why_this_post'    => 'The post sits just below page one for its main query with steady impressions [E1], so a clearer answer should help readers.',
				'what_changes'     => 'The first paragraph is rewritten to answer the question directly.',
				'expected_benefit' => 'Readers get the answer faster; the page may match the query better.',
				'evidence_refs'    => array( 'E1' ),
				'risks'            => '',
			),
			'ops'                 => $ops,
			'needs_user_input'    => array(),
			'claims_to_verify'    => array(),
			'image_suggestions'   => array(),
			'injection_suspected' => false,
		);
	}

	private function rules( array $json, array $ctx = array() ) {
		return array_column( Edit_Validator::errors( $json, self::context( $this->post, $this->ix, $ctx ) ), 'rule' );
	}

	private function good_op() {
		return self::op( 'replace_block', 1, $this->ix[1]['hash'], '<p>Clean the widget parts with a soft cloth once a week and dry them well.</p>' );
	}

	public function test_valid_answer_passes() {
		$this->assertSame( array(), $this->rules( self::answer( array( $this->good_op() ) ) ) );
	}

	public function test_structure_order_and_consistency() {
		$a = self::op( 'replace_block', 2, $this->ix[2]['hash'], '<ul><li>Check every part</li></ul>' );
		$this->assertContains( 'order', $this->rules( self::answer( array( $a, $this->good_op() ) ) ) );
		$this->assertContains( 'duplicate', $this->rules( self::answer( array( $this->good_op(), $this->good_op() ) ) ) );
		$this->assertContains( 'op_fields', $this->rules( self::answer( array( self::op( 'delete_block', 1, $this->ix[1]['hash'], '<p>x</p>' ) ) ) ) );
		$this->assertContains( 'op_fields', $this->rules( self::answer( array( self::op( 'update_meta', 0, '', '', array( 'meta_field' => 'seo_title', 'new_value' => 'Widget care: a weekly routine that works' ) ) ) ) ) );
	}

	public function test_hash_mismatch_and_unknown_target() {
		$this->assertContains( 'target_hash_unknown', $this->rules( self::answer( array( self::op( 'replace_block', 1, 'aaaaaaaaaaaa', '<p>New text here for the reader.</p>' ) ) ) ) );
		$this->assertContains( 'target_hash_unknown', $this->rules( self::answer( array( self::op( 'replace_block', 99, 'aaaaaaaaaaaa', '<p>New text here for the reader.</p>' ) ) ) ) );
	}

	public function test_script_and_keep_token_fail() {
		$this->assertContains( 'disallowed_markup', $this->rules( self::answer( array( self::op( 'replace_block', 1, $this->ix[1]['hash'], '<p>Hi</p><script>alert(1)</script>' ) ) ) ) );
		$this->assertContains( 'disallowed_markup', $this->rules( self::answer( array( self::op( 'replace_block', 1, $this->ix[1]['hash'], '<p>[[KEEP:1 block=core/image]] moved</p>' ) ) ) ) );
	}

	public function test_input_tokens_and_claim_indexes() {
		$op = self::op( 'replace_block', 1, $this->ix[1]['hash'], '<p>Here is how we clean ours: [[INPUT:i1]]</p>' );
		$this->assertContains( 'input_tokens', $this->rules( self::answer( array( $op ) ) ) );
		$ok = self::answer(
			array( $op ),
			array(
				'needs_user_input' => array(
					array(
						'id'     => 'i1',
						'kind'   => 'first_hand_experience',
						'prompt' => 'How do you clean yours?',
						'why'    => 'Readers trust real routines.',
					),
				),
				'claims_to_verify' => array(
					array(
						'op_index' => 4,
						'text'     => 'x',
						'kind'     => 'other',
					),
				),
			)
		);
		$this->assertSame( array( 'unknown_op' ), $this->rules( $ok ) );
	}

	public function test_invented_numbers_and_size_and_meta() {
		$this->assertContains( 'invented_numbers', $this->rules( self::answer( array( self::op( 'replace_block', 1, $this->ix[1]['hash'], '<p>Costs are 120, 240, 360, 480, 600 and 720 in our tests.</p>' ) ) ) ) );
		$big = '<p>' . PipelineKit::words( 120, 'sprocket' ) . '</p>';
		$this->assertContains( 'too_large', $this->rules( self::answer( array( self::op( 'replace_block', 1, $this->ix[1]['hash'], $big ) ) ) ) );
		$meta = self::op( 'update_meta', -1, '', '', array( 'meta_field' => 'seo_title', 'new_value' => 'Too short' ) );
		$this->assertContains( 'meta_range', $this->rules( self::answer( array( $meta ) ) ) );
		$same = self::op( 'update_meta', -1, '', '', array( 'meta_field' => 'seo_title', 'new_value' => 'Widget care guide' ) );
		$this->assertContains( 'meta_range', $this->rules( self::answer( array( $same ) ) ) );
		$unchanged = self::op( 'update_meta', -1, '', '', array( 'meta_field' => 'seo_title', 'new_value' => 'Widget care guide for every owner of a widget' ) );
		$this->assertContains( 'meta_unchanged', $this->rules( self::answer( array( $unchanged ) ), array( 'meta_current' => array( 'seo_title' => 'Widget care guide for every owner of a widget' ) ) ) );
		$same_text = self::op( 'replace_block', 1, $this->ix[1]['hash'], '<p>' . $this->ix[1]['text'] . '</p>' );
		$this->assertContains( 'no_material_change', $this->rules( self::answer( array( $same_text ) ) ) );
	}

	public function test_meta_only_and_protected_post() {
		$meta = self::op( 'update_meta', -1, '', '', array( 'meta_field' => 'meta_description', 'new_value' => 'Learn the weekly widget care routine: what to check, how to clean each part and when to replace it.' ) );
		$this->assertSame( array(), $this->rules( self::answer( array( $meta ) ), array( 'action' => 'meta_only' ) ) );
		$this->assertContains( 'meta_only', $this->rules( self::answer( array( $meta, $this->good_op() ) ), array( 'action' => 'meta_only' ) ) );
		$this->assertContains( 'protected', $this->rules( self::answer( array( $this->good_op() ) ), array( 'protected' => 'top_pages' ) ) );
		$this->assertSame( array(), $this->rules( self::answer( array( $this->good_op() ) ), array( 'protected' => 'top_pages', 'allow_body' => true ) ) );
		$link_only = self::op( 'replace_block', 1, $this->ix[1]['hash'], '<p>' . str_replace( 'checking the parts', '<a data-link="L1">checking the parts</a>', $this->ix[1]['text'] ) . '</p>' );
		$rules     = $this->rules( self::answer( array( $link_only, $meta ) ), array( 'protected' => 'top_pages', 'link_map' => array( 'L1' => $this->other ) ) );
		$this->assertNotContains( 'protected', $rules );
		$this->assertContains( 'protected', $this->rules( self::answer( array( $this->good_op() ) ), array( 'body_ops' => false ) ) );
	}

	public function test_links() {
		$ctx = array( 'link_map' => array( 'L1' => $this->other, 'L2' => $this->post ) );
		$mk  = function ( $html ) {
			return self::answer( array( self::op( 'replace_block', 1, $this->ix[1]['hash'], $html ) ) );
		};
		$this->assertSame( array(), $this->rules( $mk( '<p>Use <a data-link="L1">a soft cleaning cloth</a> every week.</p>' ), $ctx ) );
		$this->assertContains( 'unknown_link', $this->rules( $mk( '<p>Use <a data-link="L9">a soft cleaning cloth</a> every week.</p>' ), $ctx ) );
		$this->assertContains( 'self_link', $this->rules( $mk( '<p>Use <a data-link="L2">a soft cleaning cloth</a> every week.</p>' ), $ctx ) );
		$this->assertContains( 'anchor_words', $this->rules( $mk( '<p>Use <a data-link="L1">cloth</a> every week.</p>' ), $ctx ) );
		$this->assertContains( 'duplicate_link', $this->rules( $mk( '<p>Use <a data-link="L1">a soft cloth</a> and <a data-link="L1">the same cloth</a>.</p>' ), $ctx ) );
		$this->assertContains( 'link_in_heading', $this->rules( $mk( '<h2>See <a data-link="L1">the cloth guide</a></h2>' ), $ctx ) );
		wp_update_post( array( 'ID' => $this->other, 'post_status' => 'draft' ) );
		$this->assertContains( 'link_target_unavailable', $this->rules( $mk( '<p>Use <a data-link="L1">a soft cleaning cloth</a> every week.</p>' ), $ctx ) );
	}

	public function test_reasoning_rules() {
		$a = self::answer( array( $this->good_op() ) );
		$a['reasoning']['why_this_post'] = 'This post is a good candidate because it matters a lot to readers here.';
		$this->assertContains( 'no_evidence_ref', $this->rules( $a ) );
		$b = self::answer( array( $this->good_op() ) );
		$b['reasoning']['expected_benefit'] = 'This will rank higher and get 5000 clicks.';
		$rules = $this->rules( $b );
		$this->assertContains( 'outcome_claim', $rules );
		$this->assertContains( 'number_not_in_evidence', $rules );
		$c = self::answer( array( $this->good_op() ) );
		$c['reasoning']['evidence_refs'] = array( 'E7' );
		$this->assertContains( 'unknown_key', $this->rules( $c ) );
	}

	public function test_normalise_restores_html_resolves_links_and_adds_claims() {
		$html = '<p>Wipe it with <a data-link="L1">a soft cleaning cloth</a> since 2019.</p>';
		$json = self::answer( array( self::op( 'replace_block', 1, $this->ix[1]['hash'], $html ) ) );
		$ctx  = self::context( $this->post, $this->ix, array( 'link_map' => array( 'L1' => $this->other ) ) );
		$sem  = Edit_Validator::semantic( $json, array( 'edit' => $ctx ) );
		$this->assertSame( array(), $sem['errors'] );
		$data = \BuddyBot\Advisor\Pipeline\Validator::sanitise( $sem['data'] );
		$this->assertStringNotContainsString( '<p>', $data['ops'][0]['new_html'] );
		$n = Edit_Validator::normalise( $data, $ctx );
		$this->assertSame( $this->ix[1]['path'], $n['ops'][0]['path'] );
		$this->assertSame( $this->ix[1]['hash'], $n['ops'][0]['hash'] );
		$this->assertStringContainsString( '<a data-link="L1">', $n['ops'][0]['new_html'] );
		$this->assertStringContainsString( 'href="' . esc_url( get_permalink( $this->other ) ) . '"', $n['ops'][0]['markup'] );
		$this->assertSame( array( 'L1' => $this->other ), $n['link_map'] );
		$this->assertSame( '2019', $n['claims_to_verify'][0]['text'] );
		$this->assertSame( 'date', $n['claims_to_verify'][0]['kind'] );
		$this->assertTrue( $n['claims_to_verify'][0]['auto'] );
	}
}
