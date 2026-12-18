<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Storage\Schema;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

class SchemaSqlTest extends TestCase {

	private $saved;

	protected function set_up() {
		parent::set_up();
		$this->saved     = isset( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null;
		$GLOBALS['wpdb'] = new class() {
			public $prefix = 'wp_';
			public function get_charset_collate() {
				return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci';
			}
		};
	}

	protected function tear_down() {
		$GLOBALS['wpdb'] = $this->saved;
		parent::tear_down();
	}

	/**
	 * @covers-req TST-179
	 * @covers-req DAT-012
	 */
	public function test_statements_follow_dbdelta_rules() {
		$sql = Schema::sql();
		$this->assertCount( 10, $sql );
		$this->assertSame( Schema::NAMES, array_keys( $sql ) );
		foreach ( $sql as $name => $stmt ) {
			$this->assertStringStartsWith( "CREATE TABLE wp_dpwap_ai_{$name} (\n", $stmt );
			$this->assertStringContainsString( 'PRIMARY KEY  (', $stmt, $name );
			$this->assertStringNotContainsString( '`', $stmt, $name );
			$this->assertDoesNotMatchRegularExpression( '/\bENUM\b/i', $stmt, $name );
			$this->assertStringNotContainsString( 'FOREIGN KEY', $stmt, $name );
			$this->assertDoesNotMatchRegularExpression( '/\bCHECK\b/', $stmt, $name );
			$this->assertStringNotContainsString( ' INDEX ', $stmt, $name );
			$this->assertStringEndsWith( ') DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci;', $stmt, $name );
			$this->assertStringNotContainsString( '{$', $stmt, $name );
			foreach ( explode( "\n", $stmt ) as $line ) {
				if ( preg_match( '/^\s+\w+ (long)?text\b/', $line ) ) {
					$this->assertStringNotContainsString( 'DEFAULT', $line, "$name: $line" );
				}
			}
		}
	}

	public function test_table_names() {
		$this->assertSame( 'wp_dpwap_ai_jobs', Schema::table( 'jobs' ) );
		$this->assertCount( 10, Schema::tables() );
		$this->expectException( \InvalidArgumentException::class );
		Schema::table( 'nope' );
	}

	public function test_table_rejects_injection() {
		$this->expectException( \InvalidArgumentException::class );
		Schema::table( 'jobs; DROP TABLE wp_users' );
	}

	/**
	 * Byte comparison with SRS 03 section 3 when DPWAP_SRS_03 points at 03-data-model.md.
	 *
	 * @covers-req TST-179
	 */
	public function test_sql_equals_srs_text() {
		$file = getenv( 'DPWAP_SRS_03' );
		if ( ! $file || ! is_readable( $file ) ) {
			$this->markTestSkipped( 'Set DPWAP_SRS_03 to srs/03-data-model.md to compare with the SRS.' );
		}
		preg_match_all( '/```sql\n(.*?)```/s', (string) file_get_contents( $file ), $m );
		$this->assertCount( 10, $m[1] );
		$sql = array_values( Schema::sql() );
		foreach ( $m[1] as $i => $block ) {
			$expected = str_replace( array( '{$prefix}', '{$charset}' ), array( 'wp_', 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci' ), rtrim( $block, "\n" ) );
			$this->assertSame( $expected, $sql[ $i ] );
		}
	}
}
