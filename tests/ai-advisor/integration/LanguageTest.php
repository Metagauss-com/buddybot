<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once dirname( __DIR__ ) . '/Doubles/PipelineKit.php';
require_once dirname( __DIR__ ) . '/Doubles/PllStub.php';

use BuddyBot\Advisor\Pipeline\Language;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Repository\DigestRepository;
use BuddyBot\Advisor\Tests\Doubles\PipelineKit;

/**
 * Language order, mismatch, token factor, option key.
 *
 * @covers-req PIP-216
 * @covers-req PIP-203
 * @covers-req TST-173
 */
class LanguageTest extends RealTablesTestCase {

	public function tear_down() {
		unset( $GLOBALS['dpwap_test_pll'] );
		remove_all_filters( 'wpml_post_language_details' );
		parent::tear_down();
	}

	public function test_order_plugin_digest_locale() {
		$this->assertTrue( Migrator::ensure() );
		$id = PipelineKit::post( 'x' );
		$this->assertSame( 'en-US', Language::of_post( $id ) );
		$repo = new DigestRepository();
		$repo->save( $id, array( 'status' => 'fresh', 'digest_json' => array( 'language' => 'fr' ) ) );
		$this->assertSame( 'fr', Language::of_post( $id, $repo ) );
		$GLOBALS['dpwap_test_pll'] = array( 'languages' => array( 'de' ), 'post_lang' => array( $id => 'de' ), 'translations' => array() );
		$this->assertSame( 'de', Language::of_post( $id, $repo ) );
		$this->assertTrue( Language::mismatch( $id, 'fr' ) );
		$this->assertFalse( Language::mismatch( $id, 'de-DE' ) );
		unset( $GLOBALS['dpwap_test_pll'] );
		add_filter(
			'wpml_post_language_details',
			function () {
				return array( 'language_code' => 'ja', 'locale' => 'ja' );
			}
		);
		$this->assertSame( 'ja', Language::of_post( $id, $repo ) );
		$this->assertSame( 'ja', Language::voice_lang( $id ) );
	}

	public function test_token_factor_and_keys() {
		$this->assertSame( 1.0, Language::token_factor( 'Plain English words here.' ) );
		$this->assertSame( 1.6, Language::token_factor( 'ウィジェットの手入れについて説明します。' ) );
		$this->assertSame( 1.6, Language::token_factor( 'วิธีดูแลวิดเจ็ต' ) );
		$this->assertSame( 1.3, Language::token_factor( 'Уход за виджетом' ) );
		$this->assertSame( 1.3, Language::token_factor( 'שלום עולם' ) );
		$this->assertSame( 'dpwap_ai_voice_en-gb', Language::option_key( 'en_GB' ) );
		$this->assertSame( 'dpwap_ai_voice_default', Language::option_key( '' ) );
		$this->assertSame( 'dpwap_ai_voice_dex', Language::option_key( "de'; x" ) );
		$this->assertSame( 'pt-BR', Language::bcp47( 'pt_BR' ) );
	}
}
