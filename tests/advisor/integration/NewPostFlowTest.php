<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/EditStageTest.php';
require_once __DIR__ . '/GenerationGolden.php';

use BuddyBot\Advisor\Pipeline\Archetype_Picker;
use BuddyBot\Advisor\Pipeline\Newpost_Assembler;
use BuddyBot\Advisor\Pipeline\Stages\Outline_Stage;
use BuddyBot\Advisor\Pipeline\Stages\Section_Stage;

/**
 * Outline-first new posts (WP-14 step 5).
 *
 * @covers-req PIP-130 PIP-131 PIP-140 PIP-141 PIP-144 PIP-171
 */
class NewPostFlowTest extends EditStageTest {

	use GenerationGolden;

	protected $all = array();

	protected function plan_new() {
		$over = array();
		foreach ( $this->all as $c ) {
			if ( 'new_post' !== $c['kind'] ) {
				$over[ $c['candidate_id'] ] = array( 'action' => 'ignore', 'skip_reason' => 'Not needed now.' );
			}
		}
		return $this->plan_json( $this->all, $over );
	}

	public static function words( $seed, $n ) {
		$pool = array( 'widgets', 'last', 'longer', 'when', 'owners', 'rinse', 'gently', 'store', 'them', 'dry', 'check', 'seals', 'often', 'avoid', 'harsh', 'soap', 'use', 'soft', 'cloths', 'and', 'patience' );
		$out  = array();
		for ( $i = 0; $i < $n; $i++ ) {
			$out[] = $pool[ ( $i * 7 + $seed ) % count( $pool ) ];
		}
		return implode( ' ', $out );
	}

	public static function outline( array $refs, array $over = array() ) {
		return $over + array(
			'title'              => 'A calm weekly routine for widget cleaning',
			'seo_title'          => 'Widget cleaning: a calm weekly routine that works',
			'meta_description'   => 'A short weekly widget cleaning routine with the steps, the tools and the mistakes that shorten widget life.',
			'slug'               => 'widget-cleaning-routine',
			'search_intent'      => 'informational',
			'angle'              => 'Weekly routine from the workshop',
			'differentiation'    => 'Focuses on a weekly routine with owner photos instead of a general overview of widget types.',
			'audience_question'  => 'How do I clean my widget every week?',
			'sections'           => array(
				array( 'id' => 's1', 'heading' => 'Tools you need', 'level' => 'h2', 'purpose' => 'List tools', 'key_points' => array( 'cloth' ), 'target_words' => 200, 'queries_covered' => array(), 'needs_first_hand_input' => true ),
				array( 'id' => 's2', 'heading' => 'Steps each week', 'level' => 'h2', 'purpose' => 'Steps', 'key_points' => array( 'rinse' ), 'target_words' => 220, 'queries_covered' => array(), 'needs_first_hand_input' => false ),
				array( 'id' => 's3', 'heading' => 'Mistakes to avoid', 'level' => 'h3', 'purpose' => 'Mistakes', 'key_points' => array( 'soap' ), 'target_words' => 120, 'queries_covered' => array(), 'needs_first_hand_input' => false ),
			),
			'faq'                => array(),
			'needs_user_input'   => array(
				array( 'id' => 'i1', 'kind' => 'photo', 'prompt' => 'Add a photo of your tools', 'why' => 'Shows real use', 'section_id' => 's1' ),
			),
			'image_brief'        => array( 'alt_text' => 'Widget tools', 'description' => 'Cloth and brush', 'section_id' => 's1' ),
			'internal_link_plan' => array(),
			'reasoning'          => array(
				'why_this_post'    => 'Searchers ask about widget cleaning and no post answers it yet [' . $refs[0] . '].',
				'what_it_adds'     => 'A weekly routine with owner photos.',
				'expected_benefit' => 'Readers may find a clear routine.',
				'evidence_refs'    => array( $refs[0] ),
				'risks'            => '',
			),
			'injection_suspected' => false,
		);
	}

	public static function section( $sid, $n, $seed, array $inputs = array() ) {
		$html = '<p>' . ucfirst( self::words( $seed, $n ) ) . '.</p>';
		$need = array();
		foreach ( $inputs as $id ) {
			$html  .= '<p>[[INPUT:' . $id . ']]</p>';
			$need[] = array( 'id' => $id, 'kind' => 'photo', 'prompt' => 'Add a photo', 'why' => 'Real use' );
		}
		return array(
			'json'  => array(
				'section_id'          => $sid,
				'html'                => $html,
				'summary_for_next'    => 'Covered ' . $sid,
				'word_count'          => $n,
				'needs_user_input'    => $need,
				'claims_to_verify'    => array(),
				'links_used'          => array(),
				'injection_suspected' => false,
			),
			'usage' => array( 'input' => 1500, 'output' => 500 ),
		);
	}

	protected function new_setup() {
		$this->new_queries = array( 'widget cleaning routine' );
		$this->seed_posts( 1 );
		$st   = $this->part3();
		$run  = $this->run3( $st );
		$pred = $this->predict( $st, $run );
		$new  = array_values(
			array_filter(
				$pred['candidates'],
				static function ( $c ) {
					return 'new_post' === $c['kind'];
				}
			)
		);
		$this->assertCount( 1, $new );
		$refs = array_column( (array) $pred['evidence'][ $new[0]['candidate_id'] ], 'key' );
		$this->all = $pred['candidates'];
		return array( $st, $run, $new, $refs );
	}

	public function test_outline_then_sections_assemble_and_enqueue_verify() {
		list( $st, $run, $new, $refs ) = $this->new_setup();
		$st->provider->queue( $this->plan_new() );
		$st->provider->queue( array( 'json' => self::outline( $refs ), 'usage' => array( 'input' => 2000, 'output' => 700 ) ) );
		$st->provider->queue( self::section( 's1', 200, 1, array( 'i1' ) ) );
		$st->provider->queue( self::section( 's2', 220, 3 ) );
		$st->provider->queue( self::section( 's3', 120, 9 ) );
		$st->drain( (int) $run['id'] );
		$calls = self::drafts( $st->provider->calls() );
		$this->assertSame( array( 'plan', 'outline', 'section', 'section', 'section' ), array_map( function ( $c ) { return $c->stage; }, $calls ) );
		$this->assertSame( array( 'analysis', 0.5, 3000 ), array( $calls[1]->tier, $calls[1]->temperature, $calls[1]->max_output_tokens ) );
		$this->assertMatchesRegularExpression( '/STRUCTURE_ARCHETYPE: [a-z_]+/', $calls[1]->system );
		$this->assertSame( array( 'draft', 0.6, 2500 ), array( $calls[2]->tier, $calls[2]->temperature, $calls[2]->max_output_tokens ) );
		$this->assertStringContainsString( 'Covered s1', wp_json_encode( $calls[3]->user_blocks ) );
		$ex   = $st->kit->jobs->in_stage( (int) $run['id'], 'execute' );
		$last = end( $ex );
		$a    = $last['output_json']['assembled'];
		$this->assertSame( 'draft', $a['status'] );
		$this->assertStringContainsString( '<!-- wp:heading -->', $a['blocks_html'] );
		$this->assertStringContainsString( '[[INPUT:i1]]', $a['blocks_html'] );
		$this->assertNotEmpty( parse_blocks( $a['blocks_html'] ) );
		$this->assertSame( 'widget-cleaning-routine', $a['slug'] );
		$this->assertCount( 1, $st->kit->jobs->in_stage( (int) $run['id'], 'verify' ) );
		$all = $st->provider->calls();
		$this->golden_compare( 'outline.v1', 'new_post', $all[1] );
		$this->golden_compare( 'section.v1', 'second', $all[3] );
	}

	public function test_failed_section_leaves_no_verify_job() {
		list( $st, $run, $new, $refs ) = $this->new_setup();
		$st->provider->queue( $this->plan_new() );
		$st->provider->queue( array( 'json' => self::outline( $refs ), 'usage' => array( 'input' => 2000, 'output' => 700 ) ) );
		$st->provider->queue( self::section( 's1', 20, 1, array( 'i1' ) ) );
		$st->provider->queue( self::section( 's1', 20, 1, array( 'i1' ) ) );
		$done = $st->drain( (int) $run['id'] );
		$this->assertStringContainsString( 'word_count', wp_json_encode( self::drafts( $st->provider->calls() )[3]->user_blocks ) );
		$this->assertCount( 0, $st->kit->jobs->in_stage( (int) $run['id'], 'verify' ) );
		$this->assertSame( 1, (int) $done['stats_json']['generation']['failed'] );
	}

	public function test_outline_rules() {
		$ctx = array( 'evidence' => array( array( 'key' => 'E1', 'text' => 'x' ) ), 'allowed' => range( 0, 10 ) );
		$ok  = self::outline( array( 'E1' ) );
		$this->assertSame( array(), Outline_Stage::errors( $ok, $ctx ) );
		$bad                      = $ok;
		$bad['sections'][1]['id'] = 's1';
		$bad['needs_user_input']  = array();
		$bad['differentiation']   = 'The ultimate guide.';
		$rules                    = array_column( Outline_Stage::errors( $bad, $ctx ), 'rule' );
		foreach ( array( 'duplicate', 'min_items', 'too_similar' ) as $r ) {
			$this->assertContains( $r, $rules );
		}
		$sim = Outline_Stage::similar_to( $ok['sections'], array( 7 => array( 'Tools you need cloth', 'Steps each week rinse' ) ) );
		$this->assertSame( array( 7 ), $sim );
	}

	public function test_section_rules() {
		$ctx = array( 'section_id' => 's2', 'heading' => 'Steps each week', 'target_words' => 100, 'prev_opening' => Section_Stage::opening( self::words( 3, 30 ) ), 'sources' => array(), 'lang' => 'en' );
		$a   = self::section( 's2', 100, 5 )['json'];
		$this->assertSame( array(), Section_Stage::errors( $a, $ctx ) );
		$b         = self::section( 's2', 100, 3 )['json'];
		$b['html'] = '<h2>Steps</h2>' . $b['html'] . '<p>[[INPUT:x]]</p>';
		$rules     = array_column( Section_Stage::errors( $b, $ctx ), 'rule' );
		$this->assertContains( 'disallowed_markup', $rules );
		$c     = self::section( 's2', 100, 3 )['json'];
		$rules = array_column( Section_Stage::errors( $c, $ctx ), 'rule' );
		$this->assertContains( 'opening_repeat', $rules );
	}

	public function test_archetype_picker() {
		$this->assertContains( Archetype_Picker::pick( 'commercial', array(), 'x' ), array( 'comparison_with_table', 'decision_guide' ) );
		$this->assertSame( 'decision_guide', Archetype_Picker::pick( 'commercial', array( 'comparison_with_table' ), 'x' ) );
		$this->assertSame( Archetype_Picker::pick( 'informational', array(), 'abc' ), Archetype_Picker::pick( 'informational', array(), 'abc' ) );
		$this->assertSame( 'answer_first_then_depth', Archetype_Picker::pick( 'transactional', array( 'answer_first_then_depth' ), 'x' ) );
	}

	public function test_slug_collision_appends_suffix() {
		self::factory()->post->create( array( 'post_name' => 'widget-care', 'post_status' => 'publish' ) );
		$this->assertSame( 'widget-care-2', Newpost_Assembler::slug( 'widget-care', '' ) );
	}

	// Edit tests are inherited; do not run them twice.
	public function test_edit_items_call_draft_tier_and_enqueue_verify() {
		$this->assertTrue( true );
	}

	public function test_bad_hash_is_repaired_once() {
		$this->assertTrue( true );
	}

	public function test_meta_only_level_sends_no_body_text() {
		$this->assertTrue( true );
	}
}
