<?php
namespace AIOSEO\Plugin\Common\Models;

if ( ! class_exists( __NAMESPACE__ . '\\Post', false ) ) {
	/**
	 * Stub of AIOSEO's post model (tests only): getPost() and save(), rows kept in memory.
	 */
	class Post {
		public static $rows  = array();
		public static $saves = 0;
		public $post_id;
		public $title;
		public $description;
		public $keyphrases;

		public static function getPost( $post_id ) {
			$m = new self();
			foreach ( self::$rows[ $post_id ] ?? array() as $k => $v ) {
				$m->$k = $v;
			}
			return $m;
		}

		public function save() {
			++self::$saves;
			self::$rows[ (int) $this->post_id ] = array(
				'post_id'     => $this->post_id,
				'title'       => $this->title,
				'description' => $this->description,
				'keyphrases'  => $this->keyphrases,
			);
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
