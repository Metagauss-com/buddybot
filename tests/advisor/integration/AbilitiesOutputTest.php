<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/AbilitiesTestCase.php';

use BuddyBot\Advisor\Abilities\Registrar;
use BuddyBot\Advisor\Tests\Doubles\ApplyKit;

/**
 * Outputs: valid against their output_schema, no forbidden fields, same data as REST (WP-17d).
 *
 * @covers-req JOB-451
 * @covers-req JOB-453
 */
class AbilitiesOutputTest extends AbilitiesTestCase {

	const FORBIDDEN = '/new_html|post_content|after_markup|before_markup|"payload"|"prompt|"system"|sk-[A-Za-z0-9]|input_values|undo_snapshot/';

	public function set_up() {
		parent::set_up();
		self::fire();
	}

	private function run_ability( $id, $input = null ) {
		$a   = wp_get_ability( $id );
		$out = $a->execute( $input );
		$this->assertNotWPError( $out, $id );
		$this->assertTrue( rest_validate_value_from_schema( $out, $a->get_output_schema(), 'output' ), $id );
		$this->assertDoesNotMatchRegularExpression( self::FORBIDDEN, (string) wp_json_encode( $out ), $id );
		return $out;
	}

	public function test_every_ability_validates_and_leaks_nothing() {
		update_option( 'bbai_budget', array( 'run_cap_micros' => 5000000 ), false );
		list( $pid, $id ) = $this->simple( array(), array( 'needs' => array() ) );
		ApplyKit::plain( 'new_post' );
		$list = $this->run_ability( 'bbai/list-suggestions', array( 'status' => array( 'proposed' ) ) );
		$this->assertSame( 2, $list['total'] );
		$this->assertCount( 2, $list['items'] );
		$res = $this->req( 'GET', '/suggestions', null, true, array( 'status' => array( 'proposed' ) ) );
		$this->assertEqualSets( wp_list_pluck( $res->get_data(), 'id' ), wp_list_pluck( $list['items'], 'id' ) );

		$one = $this->run_ability( 'bbai/get-suggestion', array( 'id' => $id ) );
		$this->assertSame( $id, $one['id'] );
		$this->assertSame( $pid, $one['post_id'] );
		$this->assertSame( 'edit_existing', $one['type'] );
		$this->assertSame(
			array(
				array(
					'op'               => 'replace_block',
					'block_count'      => 1,
					'default_decision' => 'accept',
				),
			),
			$one['ops']
		);
		$this->assertSame( array( 'E1' ), $one['evidence'] );
		$this->assertNotSame( '', $one['reasoning']['why_this_post'] );
		$this->assertStringNotContainsString( 'soft dry cloth', wp_json_encode( $one ) );

		$run = $this->run_ability( 'bbai/get-run-status' );
		$this->assertSame( $this->req( 'GET', '/runs/active' )->get_data()['message_key'], $run['message_key'] );

		$opp = $this->run_ability( 'bbai/get-opportunities' );
		$this->assertArrayHasKey( 'pending_review', $opp['kpis'] );

		$bud = $this->run_ability( 'bbai/get-budget-status' );
		$this->assertSame( 5000000, $bud['run_cap_micros'] );
		$rest = $this->req( 'GET', '/budget' )->get_data();
		$this->assertSame( $rest['spent_month'], $bud['spent_month'] );
		$this->assertArrayNotHasKey( 'by_provider', $bud );
	}

	public function test_needs_input_labels_never_values() {
		$needs = array(
			array(
				'key'      => 'price',
				'label'    => 'Current price',
				'required' => true,
			),
		);
		list( , $id ) = $this->simple(
			array(),
			array(
				'needs' => $needs,
				'over'  => array(
					'needs_input'  => $needs,
					'input_values' => array( 'price' => 'SECRET-VALUE-42' ),
				),
			)
		);
		$one = $this->run_ability( 'bbai/get-suggestion', array( 'id' => $id ) );
		$this->assertStringNotContainsString( 'SECRET-VALUE-42', wp_json_encode( $one ) );
		$this->assertSame( array( 'Current price' ), $one['needs_input'] );
	}

	public function test_list_is_capped_at_50_and_input_validated() {
		for ( $i = 0; $i < 52; $i++ ) {
			ApplyKit::plain( 'manual_task' );
		}
		$a = wp_get_ability( 'bbai/list-suggestions' );
		$this->assertWPError( $a->execute( array( 'per_page' => 51 ) ) );
		$this->assertWPError( $a->execute( array( 'status' => array( 'nope' ) ) ) );
		$out = $this->run_ability( 'bbai/list-suggestions', array( 'per_page' => 50 ) );
		$this->assertCount( Registrar::MAX_LIST, $out['items'] );
		$this->assertSame( 52, $out['total'] );
		$this->assertCount( 20, $this->run_ability( 'bbai/list-suggestions' )['items'] );
	}

	public function test_get_suggestion_missing_id_refused() {
		$this->assertWPError( wp_get_ability( 'bbai/get-suggestion' )->execute( array() ) );
		$this->assertWPError( wp_get_ability( 'bbai/get-suggestion' )->execute( array( 'id' => 999999 ) ) );
	}
}
