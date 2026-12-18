<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/AbilitiesTestCase.php';

use BuddyBot\Advisor\Abilities\Registrar;

/**
 * Registration against the real core API (WP-17d).
 *
 * @covers-req JOB-450
 * @covers-req JOB-451
 * @covers-req JOB-452
 * @covers-req JOB-455
 */
class AbilitiesRegistrarTest extends AbilitiesTestCase {

	public function test_five_ids_in_category_bbai_with_read_only_annotations() {
		self::fire();
		$this->assertTrue( wp_has_ability_category( 'bbai' ) );
		$this->assertSame( Registrar::IDS, self::registered() );
		foreach ( Registrar::IDS as $id ) {
			$a = wp_get_ability( $id );
			$this->assertInstanceOf( \WP_Ability::class, $a );
			$this->assertMatchesRegularExpression( '#^bbai/[a-z0-9-]+$#', $id );
			$this->assertSame( 'bbai', $a->get_category() );
			$this->assertNotSame( '', $a->get_label() );
			$this->assertNotSame( '', $a->get_description() );
			$this->assertSame( 'object', $a->get_input_schema()['type'], $id );
			$this->assertSame( 'object', $a->get_output_schema()['type'], $id );
			$ann = $a->get_meta_item( 'annotations' );
			$this->assertTrue( $ann['readonly'], $id );
			$this->assertFalse( $ann['destructive'], $id );
			$this->assertTrue( $ann['idempotent'], $id );
			$this->assertFalse( $a->get_meta_item( 'show_in_rest' ), $id );
			$this->assertSame( array(), $a->get_required_capabilities(), $id );
		}
	}

	public function test_show_in_rest_filter() {
		add_filter(
			'bbai_ability_show_in_rest',
			static function ( $show, $id ) {
				return 'bbai/get-run-status' === $id;
			},
			10,
			2
		);
		self::fire();
		$this->assertTrue( wp_get_ability( 'bbai/get-run-status' )->get_meta_item( 'show_in_rest' ) );
		$this->assertFalse( wp_get_ability( 'bbai/list-suggestions' )->get_meta_item( 'show_in_rest' ) );
	}

	public function test_register_abilities_filter_false_registers_nothing() {
		add_filter( 'bbai_register_abilities', '__return_false' );
		self::fire();
		$this->assertSame( array(), self::registered() );
		$this->assertFalse( wp_has_ability_category( 'bbai' ) );
	}

	public function test_kill_switch_registers_nothing() {
		add_filter( 'bbai_enabled', '__return_false' );
		self::fire();
		$this->assertSame( array(), self::registered() );
		$this->assertFalse( wp_has_ability_category( 'bbai' ) );
	}

	public function test_module_boot_hooks_the_registrar() {
		$this->assertNotFalse( has_action( 'wp_abilities_api_init', array( Registrar::class, 'register_abilities' ) ) );
		$this->assertNotFalse( has_action( 'wp_abilities_api_categories_init', array( Registrar::class, 'register_category' ) ) );
	}
}
