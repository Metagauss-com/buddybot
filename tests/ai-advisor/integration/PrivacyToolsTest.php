<?php
namespace DPWAP\AIAdvisor\Tests\Integration;

use DPWAP\AIAdvisor\Storage\Migrator;
use DPWAP\AIAdvisor\Storage\Options;
use DPWAP\AIAdvisor\Storage\Schema;
use DPWAP\AIAdvisor\Support\Privacy;

/**
 * Rows are inserted directly (dev test only) so the test does not depend on repository write shapes.
 *
 * @covers-req NFR-044
 * @covers-req NFR-045
 */
class PrivacyToolsTest extends RealTablesTestCase {

	public function test_export_and_erase() {
		global $wpdb;
		$this->assertTrue( Migrator::ensure() );
		$uid   = self::factory()->user->create( array( 'role' => 'administrator', 'user_email' => 'priv-admin@example.org' ) );
		$other = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$now   = '2026-12-13 10:00:00';
		$wpdb->insert( Schema::table( 'suggestions' ), array( 'decided_by' => $uid, 'decided_gmt' => $now ) );
		$wpdb->insert( Schema::table( 'runs' ), array( 'created_by' => $uid, 'created_gmt' => $now, 'idempotency_key' => 'k1' ) );
		$wpdb->insert( Schema::table( 'discards' ), array( 'created_by' => $uid, 'created_gmt' => $now ) );
		$wpdb->insert( Schema::table( 'notices' ), array( 'user_id' => $uid, 'created_gmt' => $now ) );
		$wpdb->insert( Schema::table( 'notices' ), array( 'user_id' => 0, 'done_by' => $uid, 'created_gmt' => $now, 'done_gmt' => $now ) );
		$wpdb->insert( Schema::table( 'runs' ), array( 'created_by' => $other, 'created_gmt' => $now, 'idempotency_key' => 'k2' ) );
		update_user_meta( $uid, Options::USER_META_PREFS, array( 'collapsed' => true ) );

		$export = Privacy::export( 'priv-admin@example.org', 1 );
		$this->assertTrue( $export['done'] );
		$ids = wp_list_pluck( $export['data'], 'item_id' );
		$this->assertCount( 6, $ids );
		$this->assertContains( 'usermeta-' . Options::USER_META_PREFS, $ids );
		$this->assertSame( array( 'data' => array(), 'done' => true ), Privacy::export( 'nobody@example.org', 1 ) );

		$erase = Privacy::erase( 'priv-admin@example.org', 1 );
		$this->assertTrue( $erase['items_removed'] );
		$this->assertFalse( $erase['items_retained'] );
		$this->assertTrue( $erase['done'] );
		$n = Schema::table( 'notices' );
		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$n} WHERE user_id = {$uid}" ) );
		$this->assertSame( '1', $wpdb->get_var( "SELECT COUNT(*) FROM {$n} WHERE done_by = 0 AND user_id = 0" ) );
		$s = Schema::table( 'suggestions' );
		$this->assertSame( '0', $wpdb->get_var( "SELECT decided_by FROM {$s}" ) );
		$r = Schema::table( 'runs' );
		$this->assertSame( '1', $wpdb->get_var( "SELECT COUNT(*) FROM {$r} WHERE created_by = {$other}" ) );
		$this->assertSame( '', get_user_meta( $uid, Options::USER_META_PREFS, true ) );
		$this->assertFalse( Privacy::erase( 'priv-admin@example.org', 1 )['items_removed'] );
		$this->assertSame( array(), Privacy::export( 'priv-admin@example.org', 1 )['data'] );
	}

	public function test_registration_and_policy_text() {
		$this->assertArrayHasKey( 'dpwap-ai', Privacy::register_exporter( array() ) );
		$this->assertArrayHasKey( 'dpwap-ai', Privacy::register_eraser( array() ) );
		set_current_screen( 'dashboard' ); // is_admin() true.
		global $wp_current_filter;
		$wp_current_filter[] = 'admin_init'; // wp_add_privacy_policy_content() only works during admin_init.
		Privacy::add_policy_text();
		array_pop( $wp_current_filter );
		$found = false;
		foreach ( (array) \WP_Privacy_Policy_Content::get_suggested_policy_text() as $item ) {
			if ( 'Download Plugin - AI Content Automator' === $item['plugin_name'] ) {
				$found = true;
				$this->assertStringContainsString( 'never sent', $item['policy_text'] );
			}
		}
		$this->assertTrue( $found );
	}
}
