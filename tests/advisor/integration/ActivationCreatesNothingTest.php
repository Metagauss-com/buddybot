<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Tests\NetworkGuard;

class ActivationCreatesNothingTest extends RealTablesTestCase {

	/**
	 * @covers-req TST-048
	 * @covers-req ARC-171
	 */
	public function test_activation_upgrade_and_admin_init_create_nothing() {
		NetworkGuard::reset();
		$plugin = 'buddybot-ai-custom-ai-assistant-and-chat-agent/buddybot.php';

		do_action( 'activate_' . $plugin, false );
		// WordPress core's own update checks on this hook call wordpress.org; they are not module code.
		remove_action( 'upgrader_process_complete', 'wp_version_check', 10 );
		remove_action( 'upgrader_process_complete', 'wp_update_plugins', 10 );
		remove_action( 'upgrader_process_complete', 'wp_update_themes', 10 );
		remove_action( 'upgrader_process_complete', array( 'Language_Pack_Upgrader', 'async_upgrade' ), 20 );
		do_action(
			'upgrader_process_complete',
			null,
			array(
				'action'  => 'update',
				'type'    => 'plugin',
				'plugins' => array( $plugin ),
			)
		);

		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		set_current_screen( 'dashboard' );
		// Run the module's admin_init callbacks (WordPress core's own admin_init handlers send headers and call wordpress.org).
		add_action( 'admin_init', array( Migrator::class, 'maybe_upgrade' ) );
		$ran = 0;
		foreach ( $GLOBALS['wp_filter']['admin_init']->callbacks as $callbacks ) {
			foreach ( $callbacks as $cb ) {
				if ( is_array( $cb['function'] ) && is_string( $cb['function'][0] ) && 0 === strpos( $cb['function'][0], 'BuddyBot\\Advisor\\' ) ) {
					call_user_func( $cb['function'] );
					++$ran;
				}
			}
		}
		remove_action( 'admin_init', array( Migrator::class, 'maybe_upgrade' ) );
		$this->assertGreaterThanOrEqual( 1, $ran );
		set_current_screen( 'front' );

		$this->assertSame( array(), $this->existing_tables() );
		$this->assertSame( array(), $this->module_options() );
		$this->assertSame( array(), $this->module_cron_hooks() );
		$this->assertSame( array(), NetworkGuard::blocked_calls() );
	}
}
