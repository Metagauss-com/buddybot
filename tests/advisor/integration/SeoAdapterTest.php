<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once dirname( __DIR__ ) . '/Doubles/NullLogger.php';
require_once dirname( __DIR__ ) . '/Doubles/SeoKit.php';

use BuddyBot\Advisor\Contracts\SeoAdapter;
use BuddyBot\Advisor\Seo\NullAdapter;
use BuddyBot\Advisor\Seo\RankMathAdapter;
use BuddyBot\Advisor\Seo\SeoRegistry;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Tests\Doubles\NullLogger;
use BuddyBot\Advisor\Tests\Doubles\SeoKit;

/**
 * SEO adapters and registry (WP-16b).
 *
 * @covers-req SUG-110
 * @covers-req SUG-111
 * @covers-req SUG-112
 * @covers-req SUG-113
 * @covers-req SUG-114
 * @covers-req TST-034
 * @covers-req AC-07-G
 */
class SeoAdapterTest extends \WP_UnitTestCase {

	public function tear_down() {
		SeoKit::clear();
		remove_all_filters( 'bbai_seo_adapters' );
		delete_option( Options::SETTINGS );
		SeoRegistry::reset();
		parent::tear_down();
	}

	private function meta_count( $pid ) {
		return count( get_post_meta( $pid ) );
	}

	public function test_each_meta_adapter_writes_exactly_its_key() {
		$keys = array(
			'yoast'    => array( '_yoast_wpseo_title', '_yoast_wpseo_metadesc', '_yoast_wpseo_focuskw' ),
			'rankmath' => array( 'rank_math_title', 'rank_math_description', 'rank_math_focus_keyword' ),
			'seopress' => array( '_seopress_titles_title', '_seopress_titles_desc', '_seopress_analysis_target_kw' ),
		);
		foreach ( $keys as $id => $list ) {
			$a = SeoKit::activate( $id );
			$this->assertSame( $id, SeoRegistry::active()->id() );
			$this->assertSame( SeoRegistry::FIELDS, SeoRegistry::writable_fields() );
			$pid = self::factory()->post->create();
			foreach ( SeoRegistry::FIELDS as $i => $f ) {
				$before = $this->meta_count( $pid );
				$this->assertTrue( $a->set( $pid, $f, '<b>Widget</b> care ' . $i ) );
				$this->assertSame( 'Widget care ' . $i, get_post_meta( $pid, $list[ $i ], true ), $id . ' ' . $f );
				$this->assertSame( 'Widget care ' . $i, $a->get( $pid, $f ) );
				$this->assertSame( $before + 1, $this->meta_count( $pid ) );
			}
		}
	}

	public function test_template_variable_kept_on_read() {
		$a   = SeoKit::activate( 'yoast' );
		$pid = self::factory()->post->create();
		update_post_meta( $pid, '_yoast_wpseo_title', '%%title%% %%sep%% %%sitename%%' );
		$this->assertSame( '%%title%% %%sep%% %%sitename%%', $a->get( $pid, 'seo_title' ) );
		$this->assertTrue( $a->set( $pid, 'seo_title', 'Widget care' ) );
		$this->assertSame( 'Widget care', get_post_meta( $pid, '_yoast_wpseo_title', true ) );
	}

	public function test_rank_math_focus_keyword_first_entry_only() {
		$a   = SeoKit::activate( 'rankmath' );
		$pid = self::factory()->post->create();
		update_post_meta( $pid, 'rank_math_focus_keyword', 'old one,second,third' );
		$this->assertSame( 'old one', $a->get( $pid, 'focus_keyphrase' ) );
		$this->assertTrue( $a->set( $pid, 'focus_keyphrase', 'widget care' ) );
		$this->assertSame( 'widget care,second,third', get_post_meta( $pid, 'rank_math_focus_keyword', true ) );
	}

	/** WP-16b2 M3: SEOPress focus keyphrase is a comma list; only the first entry changes. */
	public function test_seopress_focus_keyword_first_entry_only() {
		$a   = new \BuddyBot\Advisor\Seo\SeopressAdapter(
			static function () {
				return true;
			}
		);
		$pid = self::factory()->post->create();
		update_post_meta( $pid, '_seopress_analysis_target_kw', 'sp kw,second' );
		$this->assertSame( 'sp kw', $a->get( $pid, 'focus_keyphrase' ) );
		$this->assertTrue( $a->set( $pid, 'focus_keyphrase', 'new kw' ) );
		$this->assertSame( 'new kw,second', get_post_meta( $pid, '_seopress_analysis_target_kw', true ) );
		$this->assertTrue( $a->set( $pid, 'focus_keyphrase', 'sp kw' ) );
		$this->assertSame( 'sp kw,second', get_post_meta( $pid, '_seopress_analysis_target_kw', true ) );
	}

	/** WP-16b2 M4: SEOPress noindex. */
	public function test_noindex_seopress() {
		$pid = self::factory()->post->create();
		$this->assertFalse( SeoRegistry::noindex( $pid ) );
		update_post_meta( $pid, '_seopress_robots_index', 'yes' );
		$this->assertTrue( SeoRegistry::noindex( $pid ) );
	}

	/** WP-16b2 M5: AIOSEO noindex via the model (robots_default off, robots_noindex on). */
	public function test_noindex_aioseo() {
		$pid = self::factory()->post->create();
		\AIOSEO\Plugin\Common\Models\Post::$rows[ $pid ] = array( 'post_id' => $pid, 'robots_default' => 1, 'robots_noindex' => 1 );
		$this->assertFalse( SeoRegistry::noindex( $pid ) );
		\AIOSEO\Plugin\Common\Models\Post::$rows[ $pid ] = array( 'post_id' => $pid, 'robots_default' => 0, 'robots_noindex' => 1 );
		$this->assertTrue( SeoRegistry::noindex( $pid ) );
		\AIOSEO\Plugin\Common\Models\Post::$rows[ $pid ]['robots_noindex'] = 0;
		$this->assertFalse( SeoRegistry::noindex( $pid ) );
	}

	public function test_no_plugin_is_null_adapter_and_nothing_written() {
		$this->assertInstanceOf( NullAdapter::class, SeoRegistry::active() );
		$this->assertSame( array(), SeoRegistry::writable_fields() );
		$pid    = self::factory()->post->create();
		$before = $this->meta_count( $pid );
		$this->assertFalse( SeoRegistry::active()->set( $pid, 'seo_title', 'X' ) );
		$this->assertSame( $before, $this->meta_count( $pid ) );
		$this->assertFalse( ( new RankMathAdapter() )->is_active() );
	}

	public function test_override_setting_wins() {
		$on = static function () {
			return true;
		};
		add_filter(
			'bbai_seo_adapters',
			static function ( $list ) use ( $on ) {
				return array(
					'yoast'    => new \BuddyBot\Advisor\Seo\YoastAdapter( $on ),
					'rankmath' => new RankMathAdapter( $on ),
				);
			}
		);
		$this->assertSame( 'yoast', SeoRegistry::active()->id() );
		update_option( Options::SETTINGS, array( SeoRegistry::SETTING => 'rankmath' ) );
		SeoRegistry::reset();
		$this->assertSame( 'rankmath', SeoRegistry::active()->id() );
		update_option( Options::SETTINGS, array( SeoRegistry::SETTING => 'seopress' ) );
		SeoRegistry::reset();
		$this->assertSame( 'none', SeoRegistry::active()->id(), 'inactive override never invents keys' );
		update_option( Options::SETTINGS, array( SeoRegistry::SETTING => 'none' ) );
		SeoRegistry::reset();
		$this->assertSame( 'none', SeoRegistry::active()->id() );
	}

	public function test_third_party_adapter_used_and_non_contract_ignored() {
		$custom = new class() implements SeoAdapter {
			public $store = array();
			public function id(): string {
				return 'custom';
			}
			public function is_active(): bool {
				return true;
			}
			public function supports( string $field ): bool {
				return 'seo_title' === $field;
			}
			public function get( int $post_id, string $field ): string {
				return $this->store[ $post_id ][ $field ] ?? '';
			}
			public function set( int $post_id, string $field, string $value ): bool {
				$this->store[ $post_id ][ $field ] = $value;
				return true;
			}
		};
		add_filter(
			'bbai_seo_adapters',
			static function ( $list ) use ( $custom ) {
				$list[] = new \stdClass();
				$list[] = $custom;
				return $list;
			}
		);
		$log = new NullLogger();
		$reg = new SeoRegistry( $log );
		$this->assertSame( 'custom', $reg->resolve()->id() );
		$this->assertSame( 'AI-APL-026', $log->lines[0][2]['code'] );
		$this->assertSame( 'stdClass', $log->lines[0][2]['adapter'] );
		$this->assertSame( array( 'seo_title' ), SeoRegistry::writable_fields() );
	}

	public function test_cli_status_lines() {
		$this->assertSame( array( 'adapter: none', 'fields: -' ), \BuddyBot\Advisor\Cli\Suggestion_Commands::seo_status_data() );
		SeoKit::activate( 'rankmath' );
		$this->assertSame( array( 'adapter: rankmath', 'fields: seo_title,meta_description,focus_keyphrase' ), \BuddyBot\Advisor\Cli\Suggestion_Commands::seo_status_data() );
	}
}
