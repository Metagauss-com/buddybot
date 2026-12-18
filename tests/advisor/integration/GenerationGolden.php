<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Pipeline\Prompt_Store;
use BuddyBot\Advisor\Providers\Prompt_Renderer;

/**
 * Golden prompt helpers for the generation prompts (TST-111). Volatile ids are normalised;
 * regenerate with BBAI_UPDATE_GOLDENS=1.
 */
trait GenerationGolden {

	public static $golden_dir = __DIR__ . '/../fixtures/pipeline/golden';

	protected function golden_render( $request ) {
		$out = ( new Prompt_Renderer(
			function () {
				return '0a1b2c3d';
			},
			function () {
				return true;
			}
		) )->render( $request );
		$this->assertIsArray( $out );
		$text = "## system\n" . $out['system'] . "\n\n## user\n" . $out['user'] . "\n";
		$text = (string) preg_replace( '/"(id|post_id|target_post_id|neighbours)":(\d+|\[[\d,]*\])/', '"$1":0', $text );
		$text = (string) preg_replace( '/Widget guide (refresh )?\d+|widget topic\d+|widget model \d+|widget query \d+|Widgets \d+/', 'X', $text );
		return (string) preg_replace( '/\b(gsc:W90:)\d+/', '$1 0', $text );
	}

	protected function golden_compare( $prompt, $fixture, $request ) {
		$text   = $this->golden_render( $request );
		$semver = ( new Prompt_Store() )->get( $prompt )['semver'];
		$file   = self::$golden_dir . '/' . $prompt . '@' . $semver . '/' . $fixture . '.txt';
		if ( getenv( 'BBAI_UPDATE_GOLDENS' ) ) {
			if ( ! is_dir( dirname( $file ) ) ) {
				mkdir( dirname( $file ), 0755, true );
			}
			file_put_contents( $file, $text );
		}
		$this->assertFileExists( $file );
		$this->assertSame( file_get_contents( $file ), $text, $prompt . '/' . $fixture );
	}

}
