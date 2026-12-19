<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Support\ErrorCatalogue;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Catalogue consistency (LOG-100..104).
 *
 * The static scan reads app/Advisor (except ErrorCatalogue.php) for:
 * - `new Http_Error( '<code>'`
 * - `new Secret_Result( <bool>, '<status>'` (except `stored`)
 * - `WP_Error( 'bbai_<code>'` and `'code' => 'bbai_<code>'`
 * - `'bbai_security_event', '<code>'` (also across a line break)
 * - `return '<reason>';` inside Http/ConsentGate.php (ConsentRequired reasons)
 * - every `'code' => '<literal>'` (logger calls): must be mapped or an existing catalogue code.
 *
 * @covers-req TST-187
 * @covers-req LOG-100
 * @covers-req LOG-101
 * @covers-req LOG-102
 * @covers-req LOG-103
 * @covers-req LOG-104
 */
class ErrorCatalogueTest extends TestCase {

	/** REST codes of SRS 08 section 5.4 (without the bbai_ prefix). */
	const REST_CODES = array( 'module_disabled', 'safe_mode', 'forbidden', 'forbidden_post', 'cookie_required', 'consent_required', 'no_provider', 'no_data_source', 'entitlement_required', 'throttled', 'invalid_param', 'not_found', 'invalid_transition', 'run_active', 'run_not_active', 'locked', 'rate_limited', 'budget_exceeded', 'circuit_open', 'stale_suggestion', 'post_locked', 'missing_input', 'no_op_accepted', 'revisions_disabled', 'confirm_required', 'undo_expired', 'regen_limit', 'apply_failed', 'provider_error', 'provider_auth', 'google_unavailable', 'google_auth', 'file_too_large', 'not_available', 'post_changed_since_apply' );

	/** Internal codes of SRS 08 section 5.4 "Internal codes". */
	const INTERNAL_CODES = array( 'bad_method', 'bad_url', 'insecure_url', 'forbidden_tools', 'transport', 'module_disabled', 'missing', 'stale_version', 'provider_not_consented', 'scope_not_consented', 'payload_level_exceeded', 'consent_blocked', 'capability_filter_invalid', 'empty', 'too_long', 'constant', 'cannot_encrypt', 'unknown_id', 'write_failed' );

	public function test_every_entry_is_complete() {
		$all = ErrorCatalogue::all();
		$this->assertGreaterThan( 80, count( $all ) );
		foreach ( $all as $code => $e ) {
			$this->assertMatchesRegularExpression( '/^AI-(SYS|GOO|AIP|RUN|SUG|APL|NTF|LIC|SET)-\d{3}$/', $code );
			$this->assertTrue( ErrorCatalogue::is_catalogue_code( $code ) );
			$this->assertNotSame( '', trim( $e['admin_message'] ), $code );
			$this->assertNotSame( '', trim( $e['fix_action'] ), $code );
			$this->assertNotSame( '', trim( $e['developer_detail'] ), $code );
			$this->assertContains( $e['severity'], array( 'error', 'warning', 'info' ), $code );
			$this->assertIsBool( $e['retryable'] );
			$this->assertIsString( $e['notify'] );
			$this->assertIsString( $e['ui_key'] );
		}
	}

	public function test_log_102_and_new_rows_present() {
		$all = ErrorCatalogue::all();
		foreach ( array( 'AI-SYS-001', 'AI-SYS-009', 'AI-SYS-099', 'AI-GOO-013', 'AI-AIP-014', 'AI-RUN-012', 'AI-SUG-012', 'AI-APL-022', 'AI-NTF-002', 'AI-LIC-004', 'AI-SET-003', 'AI-SYS-007', 'AI-SYS-008', 'AI-SYS-017', 'AI-SYS-018', 'AI-SET-004', 'AI-SET-005', 'AI-SET-006', 'AI-SET-007', 'AI-SET-008', 'AI-SET-009', 'AI-SET-010' ) as $code ) {
			$this->assertArrayHasKey( $code, $all );
		}
	}

	public function test_every_map_target_exists() {
		$all = ErrorCatalogue::all();
		foreach ( ErrorCatalogue::map() as $from => $to ) {
			$this->assertArrayHasKey( $to, $all, $from );
			$this->assertFalse( ErrorCatalogue::is_catalogue_code( $from ), $from );
		}
	}

	public function test_rest_and_internal_codes_mapped() {
		$map = ErrorCatalogue::map();
		foreach ( array_merge( self::REST_CODES, self::INTERNAL_CODES ) as $code ) {
			$this->assertArrayHasKey( $code, $map, $code );
		}
	}

	public function test_unknown_and_prefix_handling() {
		$e = ErrorCatalogue::get( 'nope' );
		$this->assertSame( 'AI-SYS-099', $e['code'] );
		$this->assertSame( 'g.err.generic', $e['ui_key'] );
		$this->assertSame( 'AI-SYS-099', ErrorCatalogue::get( 'AI-SYS-998' )['code'] );
		$this->assertSame( ErrorCatalogue::UNKNOWN, ErrorCatalogue::for_code( 'what_is_this' ) );
		$this->assertSame( ErrorCatalogue::UNKNOWN, ErrorCatalogue::for_code( 'AI-SYS-998' ) );
		$this->assertSame( 'AI-SYS-011', ErrorCatalogue::for_code( 'bbai_rate_limited' ) );
		$this->assertSame( ErrorCatalogue::for_code( 'bbai_rate_limited' ), ErrorCatalogue::for_code( 'rate_limited' ) );
		$this->assertSame( 'AI-SYS-003', ErrorCatalogue::for_code( 'AI-SYS-003' ) );
		$this->assertSame( 'AI-SET-006', ErrorCatalogue::for_code( 'cannot_encrypt' ) );
		// D-086(3): key security events have their own info codes.
		$this->assertSame( 'AI-SET-007', ErrorCatalogue::for_code( 'ai_key_saved' ) );
		$this->assertSame( 'AI-SET-008', ErrorCatalogue::for_code( 'ai_key_deleted' ) );
		$this->assertSame( 'AI-SET-009', ErrorCatalogue::for_code( 'google_sa_saved' ) );
		$this->assertSame( 'AI-SET-010', ErrorCatalogue::for_code( 'google_sa_deleted' ) );
		$this->assertSame( 'info', ErrorCatalogue::get( 'AI-SET-009' )['severity'] );
		$this->assertSame( 'info', ErrorCatalogue::get( 'AI-SET-010' )['severity'] );
		$this->assertSame( 'AI-SYS-005', ErrorCatalogue::for_code( 'fetch_locked' ) );
		$this->assertSame( 'AI-GOO-004', ErrorCatalogue::for_code( 'retry_later' ) );
		$this->assertSame( 'info', ErrorCatalogue::get( 'AI-SET-007' )['severity'] );
	}

	public function test_codes_used_in_module_are_mapped() {
		$root  = dirname( __DIR__, 3 ) . '/app/Advisor';
		$found = array();
		$it    = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $f ) {
			if ( 'php' !== $f->getExtension() || 'ErrorCatalogue.php' === $f->getFilename() || false !== strpos( $f->getPathname(), '/Licensing/freemius/' ) ) { // Vendored SDK skipped (WP-20a).
				continue;
			}
			$src = file_get_contents( $f->getPathname() );
			$res = array(
				'/new\s+Http_Error\(\s*\'(\w+)\'/',
				'/new\s+Secret_Result\(\s*\w+,\s*\'(\w+)\'/',
				'/WP_Error\(\s*\'bbai_(\w+)\'/',
				'/\'code\'\s*=>\s*\'bbai_(\w+)\'/',
				'/\'bbai_security_event\',\s*\'(\w+)\'/',
				'/\'code\'\s*=>\s*\'([A-Za-z][\w-]*)\'/',
			);
			if ( 'ConsentGate.php' === $f->getFilename() ) {
				$res[] = '/return\s+\'(\w+)\';/';
			}
			foreach ( $res as $re ) {
				preg_match_all( $re, $src, $m );
				foreach ( $m[1] as $code ) {
					$found[ $code ] = $f->getFilename();
				}
			}
		}
		unset( $found['stored'] );
		$this->assertArrayHasKey( 'bad_method', $found );
		$this->assertArrayHasKey( 'capability_filter_invalid', $found );
		$this->assertArrayHasKey( 'cannot_encrypt', $found );
		$this->assertArrayHasKey( 'missing', $found );
		foreach ( $found as $code => $file ) {
			$bare = 0 === strpos( $code, 'bbai_' ) ? substr( $code, 5 ) : $code;
			$this->assertTrue( array_key_exists( $bare, ErrorCatalogue::map() ) || ErrorCatalogue::exists( $code ), $code . ' in ' . $file );
		}
	}
}
