<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/AdminTestCase.php';
require_once __DIR__ . '/RestNoSecretsTest.php';

use BuddyBot\Advisor\Admin\Assets;
use BuddyBot\Advisor\Admin\PageFrame;

/**
 * Assets only on the four stored hooks, boot object, translations and RTL (UIX-020..024; WP-18a).
 *
 * @covers-req UIX-023
 */
class AdminAssetsTest extends AdminTestCase {

	private function enqueued() {
		return array_values( array_filter( wp_scripts()->queue, fn( $h ) => 0 === strpos( $h, 'bbai-' ) ) );
	}

	/**
	 * WP-21d, F-17: a value holding a closing script tag, quotes or ampersands cannot end the inline script.
	 */
	public function test_boot_script_hex_escapes_tags_quotes_and_ampersands() {
		$evil   = '</script><script>alert(1)</script> & "q" \'s\'';
		$script = Assets::boot_script( array( 'label' => $evil, 'n' => 3 ) );
		$this->assertStringNotContainsString( '</script', strtolower( $script ) );
		$this->assertStringNotContainsString( '<', $script );
		$this->assertStringNotContainsString( '&', $script );
		$this->assertStringStartsWith( 'window.bbaiBoot = ', $script );
		$json = substr( $script, strlen( 'window.bbaiBoot = ' ), -1 );
		$this->assertSame( array( 'label' => $evil, 'n' => 3 ), json_decode( $json, true ), 'the value survives the round trip' );
	}

	public function test_enqueued_only_on_stored_hooks() {
		$hooks = $this->as_user( $this->admin );
		foreach ( array( 'index.php', 'edit.php', 'toplevel_page_other', '' ) as $hook ) {
			Assets::enqueue( $hook );
			$this->assertSame( array(), $this->enqueued(), $hook );
		}
		$expect = array(
			'bbai'          => 'bbai-screen-overview',
			'bbai-review'   => 'bbai-screen-review',
			'bbai-settings' => 'bbai-screen-settings',
			'bbai-logs'     => 'bbai-screen-logs',
		);
		foreach ( $expect as $page => $handle ) {
			$GLOBALS['wp_scripts'] = null;
			$GLOBALS['wp_styles']  = null;
			$_GET                  = array( 'page' => $page );
			Assets::enqueue( $hooks[ $page ] );
			$this->assertSame( array( $handle ), $this->enqueued(), $page );
			$this->assertContains( 'wp-api-fetch', wp_scripts()->registered[ $handle ]->deps );
			$this->assertSame( 'buddybot-ai-custom-ai-assistant-and-chat-agent', wp_scripts()->registered[ $handle ]->textdomain );
			$this->assertSame( 'replace', wp_styles()->get_data( $handle, 'rtl' ) );
		}
	}

	public function test_setup_view_loads_setup_entry() {
		$hooks = $this->as_user( $this->admin );
		$_GET  = array(
			'page' => 'bbai',
			'view' => 'setup',
		);
		Assets::enqueue( $hooks['bbai'] );
		$this->assertSame( array( 'bbai-screen-setup' ), $this->enqueued() );
		$_GET = array(
			'page' => 'bbai',
			'view' => 'bogus',
		);
		$this->assertSame( 'overview', PageFrame::current_screen() );
	}

	public function test_boot_object_has_keys_and_no_secrets() {
		\BuddyBot\Advisor\Bootstrap::container()->get( 'secrets' )->set( 'provider:openai', 'sk-test-NOSECRET123456' );
		$hooks = $this->as_user( $this->admin );
		$_GET  = array( 'page' => 'bbai-settings' );
		Assets::enqueue( $hooks['bbai-settings'] );
		$before = implode( "\n", (array) wp_scripts()->get_data( 'bbai-screen-settings', 'before' ) );
		$this->assertStringContainsString( 'window.bbaiBoot = ', $before );
		$this->assertDoesNotMatchRegularExpression( RestNoSecretsTest::PATTERN, $before );
		$this->assertStringNotContainsString( 'NOSECRET', $before );
		$this->assertStringNotContainsString( 'nonce', strtolower( $before ) );
		$this->assertStringNotContainsString( '@', $before );
		$boot = Assets::boot( 'settings' );
		$this->assertSame( array( 'restRoot', 'screen', 'assetsUrl', 'caps', 'plan', 'features', 'siteTz', 'docsUrl', 'adminUrl', 'version' ), array_keys( $boot ) );
		$this->assertSame(
			array(
				'review'  => true,
				'manage'  => true,
				'secrets' => true,
			),
			$boot['caps']
		);
		$this->assertStringEndsWith( '/bbai/v1/', $boot['restRoot'] );
		wp_set_current_user( $this->reviewer );
		$this->assertFalse( Assets::boot( 'review' )['caps']['manage'] );
	}

	public function test_kill_switch_enqueues_nothing() {
		$hooks = $this->as_user( $this->admin );
		add_filter( 'bbai_enabled', '__return_false' );
		$_GET = array( 'page' => 'bbai-settings' );
		Assets::enqueue( $hooks['bbai-settings'] );
		$this->assertSame( array(), $this->enqueued() );
	}

	public function test_page_frame_markup() {
		$_GET = array( 'page' => 'bbai-logs' );
		ob_start();
		PageFrame::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '<div class="wrap bbai-wrap">', $html );
		$this->assertStringContainsString( '<hr class="wp-header-end">', $html );
		$this->assertStringContainsString( '<div id="bbai-root" data-screen="logs"></div>', $html );
		$this->assertStringContainsString( 'Logs and health</h1>', $html );
		$this->assertStringContainsString( '<noscript>', $html );
	}
}
