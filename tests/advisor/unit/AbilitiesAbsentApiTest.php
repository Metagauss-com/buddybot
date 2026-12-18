<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Abilities\Ability_Schemas;
use BuddyBot\Advisor\Abilities\Registrar;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * WP 6.6-style core (no Abilities API): nothing hooked, nothing registered, no notice (WP-17d).
 *
 * @covers-req JOB-450
 */
class AbilitiesAbsentApiTest extends TestCase {

	public function test_api_absent_is_silent() {
		$this->assertFalse( function_exists( 'wp_register_ability' ), 'unit env has no Abilities API' );
		$GLOBALS['bbai_test_hooks'] = array();
		$errors                     = array();
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- test captures notices.
			static function ( $no, $str ) use ( &$errors ) {
				$errors[] = $str;
				return true;
			}
		);
		Registrar::hook();
		Registrar::register_category();
		Registrar::register_abilities();
		restore_error_handler();
		$this->assertSame( array(), $GLOBALS['bbai_test_hooks'] );
		$this->assertSame( array(), $errors );
	}

	public function test_schemas_use_integers_not_numbers() {
		$json = wp_json_encode( array( Ability_Schemas::list_input(), Ability_Schemas::list_output(), Ability_Schemas::suggestion_output(), Ability_Schemas::run_output(), Ability_Schemas::opportunities_output(), Ability_Schemas::budget_output(), Ability_Schemas::empty_input(), Ability_Schemas::id_input() ) );
		$this->assertStringNotContainsString( '"number"', $json );
		$this->assertSame( 50, Ability_Schemas::list_input()['properties']['per_page']['maximum'] );
	}
}
