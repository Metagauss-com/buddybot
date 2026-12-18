<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Pipeline\Stage_Registry;
use BuddyBot\Advisor\Providers\Schema_Compiler;

/**
 * Provider schema snapshots (TST-112). Set BBAI_UPDATE_GOLDENS=1 to rewrite after a schema bump.
 *
 * @covers-req TST-112
 */
class SchemaSnapshotTest extends \WP_UnitTestCase {

	const DIR = __DIR__ . '/../fixtures/pipeline/schemas';

	public function test_snapshots_per_provider() {
		foreach ( array( 'digest' => 'bbai_digest_v1', 'profile' => 'bbai_voice_v1', 'plan' => 'bbai_plan_v1', 'generate' => 'bbai_edit_v1', 'outline' => 'bbai_outline_v1', 'section' => 'bbai_section_v1', 'verify' => 'bbai_verify_v1' ) as $stage => $name ) {
			$schema = Stage_Registry::schema( $stage );
			$this->assertSame( array(), Schema_Compiler::check_subset( $schema ), $name );
			foreach ( array( 'anthropic', 'openai', 'gemini', 'compat' ) as $provider ) {
				$out = Schema_Compiler::for_provider( $schema, $provider );
				$this->assertIsArray( $out );
				$text = wp_json_encode( $out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
				$file = self::DIR . '/' . $name . '@' . $provider . '.json';
				if ( getenv( 'BBAI_UPDATE_GOLDENS' ) ) {
					file_put_contents( $file, $text );
				}
				$this->assertSame( file_get_contents( $file ), $text, $name . '@' . $provider );
			}
		}
	}
}
