<?php
namespace AIOSEO\Plugin\Common\Models;

if ( ! class_exists( __NAMESPACE__ . '\\Post', false ) ) {
	/**
	 * Stub of AIOSEO 5.0.7's post model (tests only), rows kept in memory. Models what the live check
	 * (V-R5-4) observed: focus_keyword is the canonical column, keyphrases JSON is legacy, savePost()
	 * patches only the keys sent, sanitizes and mirrors title, description and focus_keyword to the
	 * `_aioseo_*` post meta; robots_default / robots_noindex hold the per-post noindex.
	 */
	class Post {
		public static $rows  = array();
		public static $saves = 0;
		public $post_id;
		public $title;
		public $description;
		public $keyphrases;
		public $focus_keyword;
		public $robots_default = 1;
		public $robots_noindex = 0;

		private const MIRROR = array(
			'title'         => '_aioseo_title',
			'description'   => '_aioseo_description',
			'focus_keyword' => '_aioseo_focus_keyword',
		);

		public static function getPost( $post_id ) {
			$m = new self();
			foreach ( self::$rows[ $post_id ] ?? array() as $k => $v ) {
				$m->$k = $v;
			}
			return $m;
		}

		public static function savePost( $post_id, $data ) {
			if ( empty( $data ) ) {
				return false;
			}
			$m          = self::getPost( $post_id );
			$m->post_id = $post_id;
			foreach ( array( 'title', 'description', 'focus_keyword' ) as $col ) {
				if ( array_key_exists( $col, $data ) ) {
					$m->$col = ! empty( $data[ $col ] ) && is_string( $data[ $col ] ) ? sanitize_text_field( $data[ $col ] ) : null;
				}
			}
			if ( array_key_exists( 'keyphrases', $data ) ) {
				$m->keyphrases = ! empty( $data['keyphrases'] ) ? wp_json_encode( $data['keyphrases'] ) : null;
			}
			foreach ( self::MIRROR as $col => $key ) {
				if ( array_key_exists( $col, $data ) ) {
					update_post_meta( $post_id, $key, (string) $m->$col );
				}
			}
			$m->save();
		}

		public function save() {
			++self::$saves;
			self::$rows[ (int) $this->post_id ] = get_object_vars( $this );
		}
	}
}

namespace BuddyBot\Advisor\Tests\Doubles;

use BuddyBot\Advisor\Contracts\SeoAdapter;
use BuddyBot\Advisor\Seo\AioseoAdapter;
use BuddyBot\Advisor\Seo\RankMathAdapter;
use BuddyBot\Advisor\Seo\SeoRegistry;
use BuddyBot\Advisor\Seo\SeopressAdapter;
use BuddyBot\Advisor\Seo\YoastAdapter;

/**
 * Stub SEO plugin detection for tests: forces one built-in adapter active through
 * bbai_seo_adapters (no global constants are defined, so other tests keep NullAdapter).
 */
class SeoKit {

	public static $filter = null;

	public static function activate( $id, $fail = false ) {
		self::clear();
		$on           = static function () {
			return true;
		};
		$map          = array(
			'yoast'    => new YoastAdapter( $on ),
			'rankmath' => new RankMathAdapter( $on ),
			'aioseo'   => new AioseoAdapter( $on ),
			'seopress' => new SeopressAdapter( $on ),
		);
		$pick         = $fail ? new FailingAdapter( $map[ $id ] ) : $map[ $id ];
		self::$filter = static function () use ( $pick ) {
			return array( $pick->id() => $pick );
		};
		add_filter( 'bbai_seo_adapters', self::$filter );
		SeoRegistry::reset();
		return $pick;
	}

	public static function clear() {
		if ( null !== self::$filter ) {
			remove_filter( 'bbai_seo_adapters', self::$filter );
			self::$filter = null;
		}
		SeoRegistry::reset();
	}
}

/**
 * Wraps an adapter; set() fails while $fail is true.
 */
class FailingAdapter implements SeoAdapter {
	public $inner;
	public $fail = true;

	public function __construct( SeoAdapter $inner ) {
		$this->inner = $inner;
	}

	public function id(): string {
		return $this->inner->id();
	}

	public function is_active(): bool {
		return true;
	}

	public function supports( string $field ): bool {
		return $this->inner->supports( $field );
	}

	public function get( int $post_id, string $field ): string {
		return $this->inner->get( $post_id, $field );
	}

	public function set( int $post_id, string $field, string $value ): bool {
		return $this->fail ? false : $this->inner->set( $post_id, $field, $value );
	}
}
