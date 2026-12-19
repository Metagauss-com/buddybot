<?php
namespace BuddyBot\Advisor\Tests\Unit;

use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Mirrors bin/check-ignores.sh so the unit suite fails fast (TST-036, TST-179).
 */
class GrepRulesTest extends TestCase {

	private function root() {
		return dirname( __DIR__, 3 );
	}

	private function module_files() {
		$it  = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->root() . '/app/Advisor', \FilesystemIterator::SKIP_DOTS ) );
		$out = array();
		foreach ( $it as $f ) {
			if ( false !== strpos( $f->getPathname(), '/Licensing/freemius/' ) ) {
				continue; // Vendored Freemius SDK (WP-20a): third-party, not our code.
			}
			if ( 'php' === $f->getExtension() ) {
				$out[] = substr( $f->getPathname(), strlen( $this->root() ) + 1 );
			}
		}
		sort( $out );
		return $out;
	}

	private static function db_allowed( $rel ) {
		return 0 === strpos( $rel, 'app/Advisor/Storage/Repository/' ) || 'app/Advisor/Storage/Schema.php' === $rel || 'app/Advisor/Uninstaller.php' === $rel;
	}

	/**
	 * @covers-req TST-036
	 * @covers-req NFR-052
	 */
	public function test_wpdb_only_in_allowed_files_and_no_i_placeholder() {
		foreach ( $this->module_files() as $rel ) {
			$src = file_get_contents( $this->root() . '/' . $rel );
			if ( ! self::db_allowed( $rel ) ) {
				$this->assertStringNotContainsString( '$wpdb->', $src, $rel );
			}
			$this->assertDoesNotMatchRegularExpression( '/[\'"][^\'"\n]*%i[^\'"\n]*[\'"]/', $src, $rel );
		}
	}

	/**
	 * Heuristic: in repositories every "{$table}" used in a string must come from a variable assigned
	 * from $this->table() or Schema::table( in the same file; other interpolated identifiers ({$snaps})
	 * must be assigned from Schema::table( as well.
	 *
	 * @covers-req TST-179
	 */
	public function test_table_interpolation_comes_from_schema() {
		foreach ( $this->module_files() as $rel ) {
			if ( 0 !== strpos( $rel, 'app/Advisor/Storage/Repository/' ) ) {
				continue;
			}
			$src = file_get_contents( $this->root() . '/' . $rel );
			preg_match_all( '/\{\$(table|snaps|t)\}/', $src, $m );
			foreach ( array_unique( $m[1] ) as $var ) {
				preg_match_all( '/\$' . $var . '\s*=\s*([^;]+);/', $src, $assign );
				$this->assertNotEmpty( $assign[1], "$rel: \${$var} never assigned" );
				foreach ( $assign[1] as $rhs ) {
					$this->assertMatchesRegularExpression( '/^(\$this->table\(\)|Schema::table\()/', $rhs, "$rel: \${$var} = {$rhs}" );
				}
			}
		}
	}

	/**
	 * WP-10: the only third-party table reader interpolates names from its allow-list helper only.
	 */
	public function test_third_party_tables_only_from_allow_list() {
		$rel = 'app/Advisor/Storage/Repository/ThirdPartyRedirects.php';
		$src = file_get_contents( $this->root() . '/' . $rel );
		preg_match_all( '/\{\$(\w+)\}/', $src, $m );
		$this->assertSame( array( 'tp' ), array_values( array_unique( $m[1] ) ) );
		preg_match_all( '/\$tp\s*=\s*([^;]+);/', $src, $assign );
		foreach ( $assign[1] as $rhs ) {
			$this->assertMatchesRegularExpression( '/^\$this->name\( \'(redirection_items|rank_math_redirections)\' \)$/', $rhs );
		}
		$this->assertDoesNotMatchRegularExpression( '/\b(INSERT|UPDATE|DELETE|DROP|ALTER)\b/', $src );
	}

	public function test_requires_at_least_matches_loader_gate() {
		// BuddyBot requires WP 6.6, so %i would be available; the %i ban above is kept by choice.
		preg_match( '/Requires at least:\s*([0-9.]+)/', file_get_contents( $this->root() . '/buddybot.php' ), $m );
		$this->assertNotEmpty( $m );
		$this->assertSame( \BuddyBot\Advisor\Loader::MIN_WP, $m[1] );
	}
}
