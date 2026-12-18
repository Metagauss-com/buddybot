<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/RestTestCase.php';

use BuddyBot\Advisor\Abilities\Registrar;

/**
 * Abilities fixtures (WP-17d): the real core Abilities API of the test install (WP 6.9+), re-fired
 * with only the BuddyBot callbacks so core abilities are never registered twice.
 */
abstract class AbilitiesTestCase extends RestTestCase {

	public function set_up() {
		parent::set_up();
		if ( ! function_exists( 'wp_register_ability' ) ) {
			$this->markTestSkipped( 'Abilities API not in this core' );
		}
	}

	public function tear_down() {
		remove_all_filters( 'bbai_register_abilities' );
		remove_all_filters( 'bbai_ability_show_in_rest' );
		remove_all_filters( 'bbai_enabled' );
		if ( function_exists( 'wp_register_ability' ) ) {
			self::fire();
		}
		parent::tear_down();
	}

	/**
	 * Clears the bbai abilities and category, then runs both registry hooks with only our callbacks.
	 *
	 * @param bool $hook Use Registrar::hook() (false: no callback at all).
	 */
	protected static function fire( $hook = true ) {
		self::clear();
		remove_all_actions( 'wp_abilities_api_categories_init' );
		remove_all_actions( 'wp_abilities_api_init' );
		if ( $hook ) {
			Registrar::hook();
		}
		do_action( 'wp_abilities_api_categories_init', \WP_Ability_Categories_Registry::get_instance() );
		do_action( 'wp_abilities_api_init', \WP_Abilities_Registry::get_instance() );
	}

	protected static function clear() {
		foreach ( Registrar::IDS as $id ) {
			if ( wp_has_ability( $id ) ) {
				wp_unregister_ability( $id );
			}
		}
		if ( wp_has_ability_category( Registrar::CATEGORY ) ) {
			wp_unregister_ability_category( Registrar::CATEGORY );
		}
	}

	/**
	 * Registered bbai abilities (ids).
	 */
	protected static function registered() {
		$out = array();
		foreach ( wp_get_abilities() as $a ) {
			if ( 0 === strpos( $a->get_name(), 'bbai/' ) ) {
				$out[] = $a->get_name();
			}
		}
		return $out;
	}

	protected static function reviewer_mapping() {
		add_filter(
			'bbai_capability',
			static function ( $cap, $context ) {
				return 'review' === $context ? 'edit_posts' : $cap;
			},
			10,
			2
		);
	}
}
