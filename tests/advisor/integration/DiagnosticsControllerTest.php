<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/RestTestCase.php';

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\LockRepository;
use BuddyBot\Advisor\Storage\Repository\LogRepository;
use BuddyBot\Advisor\Support\Clock;

/**
 * Diagnostics routes (WP-17c): health shape, bundle cap + no secrets + no disk, repair.
 *
 * @covers-req LOG-070
 * @covers-req LOG-080
 * @covers-req JOB-412
 */
class DiagnosticsControllerTest extends RestTestCase {

	private function files(): array {
		$out = array();
		foreach ( array( wp_upload_dir()['basedir'], dirname( __DIR__, 3 ), sys_get_temp_dir() . '/bbai' ) as $dir ) {
			if ( ! is_dir( $dir ) ) {
				continue;
			}
			$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $f ) {
				if ( false === strpos( (string) $f, '/.git/' ) ) {
					$out[] = (string) $f;
				}
			}
		}
		sort( $out );
		return $out;
	}

	public function test_health_shape() {
		$res = $this->req( 'GET', '/diagnostics/health', null, false, array( 'force' => true ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertNotEmpty( $res->get_data() );
		foreach ( $res->get_data() as $row ) {
			$this->assertSame( array( 'id', 'status', 'message_key', 'fix_key', 'message', 'fix' ), array_keys( $row ) );
			$this->assertContains( $row['status'], array( 'ok', 'warn', 'fail', 'skip' ) );
		}
	}

	public function test_bundle_needs_secrets_cap_and_leaks_nothing_to_disk() {
		Bootstrap::container()->get( 'logger' )->warning( 'Key sk-abcdefghijklmnopqrstuvwxyz0123456789 bad', array( 'code' => 'AI-SYS-007', 'api_key' => 'AIzaSyA-1234567890abcdefghijklmnopqrstu' ) );
		Bootstrap::container()->get( 'logger' )->flush();

		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		add_filter(
			'bbai_capability',
			static function ( $v, $ctx ) {
				return 'manage' === $ctx ? 'edit_posts' : $v;
			},
			10,
			2
		);
		wp_set_current_user( $editor );
		$this->assertSame( 200, $this->req( 'GET', '/diagnostics/health', null, false )->get_status(), 'manage-only user reads health' );
		$this->assertSame( 403, $this->req( 'GET', '/diagnostics/bundle' )->get_status(), 'bundle needs bbai_secrets' );
		wp_set_current_user( $this->admin );

		$this->assertSame( 403, $this->req( 'GET', '/diagnostics/bundle', null, false )->get_status(), 'nonce required' );
		$before = $this->files();
		$res    = $this->req( 'GET', '/diagnostics/bundle' );
		$this->assertSame( $before, $this->files(), 'no file created' );
		$this->assertSame( 200, $res->get_status() );
		$this->assertStringContainsString( 'attachment', $res->get_headers()['Content-Disposition'] );
		$data = $res->get_data();
		$this->assertSame( 'passed', $data['redaction_check'] );
		$this->assertArrayHasKey( 'sha256', $data );
		$body = wp_json_encode( $data );
		$this->assertDoesNotMatchRegularExpression( '/sk-[A-Za-z0-9]{20,}|AIza[0-9A-Za-z_\-]{30,}|-----BEGIN|"prompt_text"|"system_prompt"/', $body );
	}

	public function test_repair_enum_and_confirm() {
		$this->assertSame( 400, $this->req( 'POST', '/diagnostics/repair', array( 'action' => 'drop_tables', 'confirm' => true ) )->get_status() );
		$this->assertSame( 428, $this->req( 'POST', '/diagnostics/repair', array( 'action' => 'reschedule_cron' ) )->get_status() );
		$this->assertSame( 400, $this->req( 'POST', '/diagnostics/repair', array( 'action' => 'reset_circuit', 'id' => 'nope', 'confirm' => true ) )->get_status() );

		$repo = new LockRepository();
		$repo->insert( Options::LOCK_PREFIX . 'probe_old', (string) wp_json_encode( array( 'owner' => str_repeat( 'a', 32 ), 'expires' => Clock::now() - 3600 ) ) );
		$repo->insert( Options::LOCK_PREFIX . 'probe_live', (string) wp_json_encode( array( 'owner' => str_repeat( 'b', 32 ), 'expires' => Clock::now() + 3600 ) ) );
		$res = $this->req( 'POST', '/diagnostics/repair', array( 'action' => 'reset_locks', 'confirm' => true ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 1, $res->get_data()['released'] );
		$this->assertNull( $repo->read_fresh( Options::LOCK_PREFIX . 'probe_old' ) );
		$this->assertNotNull( $repo->read_fresh( Options::LOCK_PREFIX . 'probe_live' ), 'live lock kept' );

		foreach ( array( 'recreate_tables', 'reschedule_cron' ) as $a ) {
			$res = $this->req( 'POST', '/diagnostics/repair', array( 'action' => $a, 'confirm' => true ) );
			$this->assertSame( 200, $res->get_status(), $a );
			$this->assertTrue( $res->get_data()['ok'], $a );
		}
		$res = $this->req( 'POST', '/diagnostics/repair', array( 'action' => 'reset_circuit', 'id' => 'google', 'confirm' => true ) );
		$this->assertSame( array( 'google' ), $res->get_data()['closed'] );
		$this->assertSame( 'closed', (string) ( Bootstrap::container()->get( 'circuit' )->state( 'google' )['state'] ?? 'closed' ) );
		$this->assertGreaterThan( 0, count( ( new LogRepository() )->search( array( 'search' => 'Diagnostics repair run' ), 10, 0 ) ) );
	}
}
