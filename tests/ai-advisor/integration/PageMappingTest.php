<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once dirname( __DIR__ ) . '/Doubles/PllStub.php';

use BuddyBot\Advisor\Analytics\PageResolver;
use BuddyBot\Advisor\Analytics\Redirects\RankMath_Adapter;
use BuddyBot\Advisor\Analytics\Redirects\Redirect_Adapter;
use BuddyBot\Advisor\Analytics\Redirects\Redirection_Adapter;
use BuddyBot\Advisor\Analytics\Redirects\YoastPremium_Adapter;
use BuddyBot\Advisor\Google\Page_Mapper;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Repository\PageMapRepository;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\UrlNormalizer;

/**
 * 30-URL fixture through Page_Mapper and PageResolver.
 *
 * @covers-req GOO-100
 * @covers-req GOO-101
 * @covers-req DAT-080
 * @covers-req DAT-082
 * @covers-req DAT-083
 * @covers-req DAT-084
 * @covers-req DAT-085
 * @covers-req DAT-086
 * @covers-req DAT-087
 * @covers-req DAT-088
 * @covers-req DAT-089
 * @covers-req TST-017
 */
class PageMappingTest extends RealTablesTestCase {

	const NOW = 1797508800;

	/** @var array<string,int> */
	private $ref = array();

	/** @var array<string,string> */
	private $redirects = array();

	public function set_up() {
		parent::set_up();
		$this->assertTrue( Migrator::ensure() );
		Clock::freeze( self::NOW );
		update_option( 'home', 'https://example.test' );
		update_option( 'siteurl', 'https://example.test' );
		$this->set_permalink_structure( '/%postname%/' );
		$GLOBALS['dpwap_test_pll'] = null;
		$this->redirects           = array();
		self::purge_posts();
		add_filter( 'dpwap_ai_resolve_redirect', array( $this, 'fake_redirect' ), 10, 2 );
		$this->make_posts();
	}

	public function tear_down() {
		remove_filter( 'dpwap_ai_resolve_redirect', array( $this, 'fake_redirect' ), 10 );
		Page_Mapper::unregister_invalidation_hooks();
		$GLOBALS['dpwap_test_pll'] = null;
		self::purge_posts();
		parent::tear_down();
	}

	/**
	 * Module DDL commits the test transaction, so posts are removed explicitly.
	 */
	public static function purge_posts() {
		foreach ( get_posts( array( 'post_type' => 'any', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ) as $id ) {
			wp_delete_post( $id, true );
		}
		foreach ( get_posts( array( 'post_type' => 'attachment', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ) as $id ) {
			wp_delete_post( $id, true );
		}
		foreach ( array( 'show_on_front', 'page_on_front', 'page_for_posts' ) as $o ) {
			delete_option( $o );
		}
	}

	public function fake_redirect( $target, $url ) {
		return $this->redirects[ $url ] ?? $target;
	}

	private function post( $slug, $type = 'post', $extra = array() ) {
		return self::factory()->post->create(
			array_merge(
				array(
					'post_type'   => $type,
					'post_name'   => $slug,
					'post_title'  => ucwords( str_replace( '-', ' ', $slug ) ),
					'post_status' => 'publish',
				),
				$extra
			)
		);
	}

	private function make_posts() {
		$r                = array();
		$r['post_a']      = $this->post( 'widget-guide' );
		$r['page_a']      = $this->post( 'about', 'page' );
		$r['child']       = $this->post( 'team', 'page', array( 'post_parent' => $r['page_a'] ) );
		$r['paged']       = $this->post( 'long-read', 'post', array( 'post_content' => 'one<!--nextpage-->two<!--nextpage-->three' ) );
		$r['old']         = $this->post( 'new-name' );
		$r['target']      = $this->post( 'target-post' );
		$r['front']       = $this->post( 'home-page', 'page' );
		$r['blog']        = $this->post( 'blog', 'page' );
		$r['deleted']     = $this->post( 'deleted-post' );
		$r['dup_post']    = $this->post( 'dup-slug' );
		$r['dup_page']    = $this->post( 'dup-slug', 'page' );
		$r['canon_ext']   = $this->post( 'canon-ext' );
		$r['de_post']     = $this->post( 'widget-anleitung' );
		$r['attach']      = self::factory()->attachment->create( array( 'post_title' => 'Widget Photo', 'post_mime_type' => 'image/jpeg', 'post_status' => 'inherit' ) );
		add_post_meta( $r['old'], '_wp_old_slug', 'old-name' );
		update_post_meta( $r['canon_ext'], '_yoast_wpseo_canonical', 'https://other.test/canonical-copy/' );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $r['front'] );
		update_option( 'page_for_posts', $r['blog'] );
		// WordPress suffixes the second slug; an import can still create the clash (DAT-085), so force it.
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_name' => 'dup-slug' ), array( 'ID' => $r['dup_page'] ) );
		clean_post_cache( $r['dup_page'] );
		$this->assertSame( 'dup-slug', get_post( $r['dup_page'] )->post_name );
		$this->ref = $r;
	}

	private function mapper() {
		return new Page_Mapper( new PageMapRepository(), null, UrlNormalizer::from_wp() );
	}

	private function fill( $s ) {
		$ref = $this->ref;
		return preg_replace_callback(
			'/\{(id|permalink):([a-z_]+)\}/',
			function ( $m ) use ( $ref ) {
				return 'id' === $m[1] ? (string) $ref[ $m[2] ] : get_permalink( $ref[ $m[2] ] );
			},
			$s
		);
	}

	private static function cases() {
		return json_decode( file_get_contents( dirname( __DIR__ ) . '/fixtures/mapping/urls-30.json' ), true );
	}

	public function test_fixture_has_30_cases() {
		$this->assertCount( 30, self::cases() );
	}

	public function test_thirty_urls() {
		Page_Mapper::register_invalidation_hooks();
		$pass = 0;
		foreach ( self::cases() as $c ) {
			$GLOBALS['dpwap_test_pll'] = empty( $c['setup']['pll'] ) ? null : array(
				'languages'    => array( 'en', 'de' ),
				'post_lang'    => array(
					$this->ref['de_post'] => 'de',
					$this->ref['post_a']  => 'en',
				),
				'translations' => array(),
			);
			if ( isset( $c['setup']['redirect'] ) ) {
				$this->redirects[ $c['setup']['redirect']['from'] ] = $this->fill( $c['setup']['redirect']['to'] );
			}
			$url = $this->fill( $c['url'] );
			$GLOBALS['wpdb']->query( 'DELETE FROM ' . ( new PageMapRepository() )->table() );
			wp_cache_flush();
			$m = $this->mapper();
			if ( isset( $c['setup']['delete_after_map'] ) ) {
				$first = $m->resolve( $url );
				$this->assertSame( 'mapped', $first['status'], $c['name'] . ' before delete' );
				wp_delete_post( $this->ref[ $c['setup']['delete_after_map'] ], true );
				$m = $this->mapper();
			}
			$r = $m->resolve( $url );
			$this->assertSame( $c['expect_status'], $r['status'], $c['name'] );
			$this->assertSame( null === $c['expect_post_ref'] ? 0 : $this->ref[ $c['expect_post_ref'] ], $r['post_id'], $c['name'] );
			$this->assertSame( $c['expect_resolver'], $r['resolver'], $c['name'] );
			$this->assertGreaterThan( 0, $r['page_id'], $c['name'] );
			++$pass;
		}
		$this->assertSame( 30, $pass );
	}

	public function test_language_fields_stored() {
		$GLOBALS['dpwap_test_pll'] = array(
			'languages'    => array( 'en', 'de' ),
			'post_lang'    => array( $this->ref['de_post'] => 'de' ),
			'translations' => array( $this->ref['de_post'] => array( 'de' => $this->ref['de_post'], 'en' => $this->ref['post_a'] ) ),
		);
		$r   = $this->mapper()->resolve( 'https://example.test/de/widget-anleitung/' );
		$row = ( new PageMapRepository() )->find( $r['page_id'] );
		$this->assertSame( 'de', $row['lang'] );
		$this->assertSame( 40, strlen( $row['translation_group'] ) );
	}

	public function test_ambiguous_lists_candidates() {
		$r = ( new PageResolver() )->resolve( UrlNormalizer::from_wp()->normalise( 'https://example.test/dup-slug/' ) );
		$this->assertSame( 'ambiguous', $r['status'] );
		$this->assertSame( array( $this->ref['dup_post'], $this->ref['dup_page'] ), $r['candidates'] );
	}

	public function test_cache_hit_then_recheck_due() {
		$url = 'https://example.test/widget-guide/';
		$this->assertSame( 'url_to_postid', $this->mapper()->resolve( $url )['resolver'] );
		$this->assertSame( 'cache', $this->mapper()->resolve( $url )['resolver'] );
		Clock::freeze( self::NOW + 8 * DAY_IN_SECONDS );
		$this->assertSame( 'url_to_postid', $this->mapper()->resolve( $url )['resolver'] );
	}

	public function test_resolve_many_one_lookup_per_url() {
		$m   = $this->mapper();
		$out = $m->resolve_many( array( 'https://example.test/widget-guide/', 'https://example.test/widget-guide/', 'https://example.test/about/' ) );
		$this->assertCount( 2, $out );
		$this->assertSame( 2, ( new PageMapRepository() )->count_rows() );
	}

	public function test_invalidation_hooks_mark_rows() {
		Page_Mapper::register_invalidation_hooks();
		$repo = new PageMapRepository();
		$r    = $this->mapper()->resolve( 'https://example.test/widget-guide/' );
		wp_update_post( array( 'ID' => $this->ref['post_a'], 'post_name' => 'widget-guide-2' ) );
		$this->assertSame( Clock::now_gmt(), $repo->find( $r['page_id'] )['recheck_after_gmt'] );
		$again = $this->mapper()->resolve( 'https://example.test/widget-guide/' );
		$this->assertSame( array( 'redirect', 'old_slug' ), array( $again['status'], $again['resolver'] ), 'old URL re-resolved through the old-slug step' );
		$r2 = $this->mapper()->resolve( 'https://example.test/about/' );
		wp_trash_post( $this->ref['page_a'] );
		$this->assertSame( Clock::now_gmt(), $repo->find( $r2['page_id'] )['recheck_after_gmt'] );
		$r3 = $this->mapper()->resolve( 'https://example.test/target-post/' );
		wp_delete_post( $this->ref['target'], true );
		$this->assertSame( 'gone', $repo->find( $r3['page_id'] )['status'] );
		$this->assertSame( 0, $repo->find( $r3['page_id'] )['post_id'] );
		$r4 = $this->mapper()->resolve( 'https://example.test/long-read/' );
		Page_Mapper::on_set_object_terms( $this->ref['paged'], array(), array(), 'category' );
		$this->assertNotSame( Clock::now_gmt(), $repo->find( $r4['page_id'] )['recheck_after_gmt'] );
		Page_Mapper::on_set_object_terms( $this->ref['paged'], array(), array(), 'language' );
		$this->assertSame( Clock::now_gmt(), $repo->find( $r4['page_id'] )['recheck_after_gmt'] );
	}

	public function test_redirect_loop_and_hop_limit() {
		$a                   = 'https://example.test/loop-a/';
		$b                   = 'https://example.test/loop-b/';
		$this->redirects[ $a ] = $b;
		$this->redirects[ $b ] = $a;
		$r                   = $this->mapper()->resolve( $a );
		$this->assertSame( 'ambiguous', $r['status'] );
		$chain = array( 'https://example.test/h1/', 'https://example.test/h2/', 'https://example.test/h3/', 'https://example.test/h4/', get_permalink( $this->ref['target'] ) );
		for ( $i = 0; $i < 4; $i++ ) {
			$this->redirects[ $chain[ $i ] ] = $chain[ $i + 1 ];
		}
		$this->assertSame( 'ambiguous', $this->mapper()->resolve( $chain[0] )['status'], '4 hops exceed the limit' );
		$ok = ( new PageResolver() )->resolve( UrlNormalizer::from_wp()->normalise( $chain[1] ) );
		$this->assertSame( 'redirect', $ok['status'] );
		$this->assertSame( 3, $ok['redirect_hops'] );
	}

	public function test_adapters_disabled_when_unverified_or_absent() {
		foreach ( Redirect_Adapter::all() as $a ) {
			$this->assertFalse( $a->enabled() );
			$this->assertFalse( $a->register() );
		}
		$this->assertFalse( Redirection_Adapter::VERIFIED );
		$this->assertFalse( RankMath_Adapter::VERIFIED );
		$this->assertFalse( YoastPremium_Adapter::VERIFIED );
		$this->assertFalse( ( new Redirection_Adapter() )->present() );
	}

	public function test_eligible_for_edit_matrix_and_unmapped_material() {
		foreach ( array( 'mapped' => true, 'redirect' => true, 'archive' => false, 'ambiguous' => false, 'unmapped' => false, 'gone' => false, 'external_canonical' => false, 'foreign' => false, 'pending' => false ) as $s => $want ) {
			$this->assertSame( $want, Page_Mapper::eligible_for_edit( array( 'status' => $s ) ), $s );
		}
		$this->assertTrue( Page_Mapper::unmapped_material( array( 'status' => 'unmapped' ), 100 ) );
		$this->assertFalse( Page_Mapper::unmapped_material( array( 'status' => 'unmapped' ), 99 ) );
		$this->assertFalse( Page_Mapper::unmapped_material( array( 'status' => 'mapped' ), 500 ) );
	}

	public function test_bad_page_number_unmapped() {
		$r = $this->mapper()->resolve( 'https://example.test/long-read/9/' );
		$this->assertSame( 'unmapped', $r['status'] );
	}
}
