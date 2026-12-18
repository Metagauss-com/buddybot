<?php
/**
 * Post-meta based SEO adapter base (SRS 07 SUG-112; WP-16b).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Seo;

use BuddyBot\Advisor\Contracts\SeoAdapter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Writes one documented post meta key per field. Detection is a callable so tests can stub it;
 * the default checks the plugin's own constant or class.
 */
abstract class MetaAdapter implements SeoAdapter {

	/**
	 * Detection override (tests and bbai_seo_adapters), null = the plugin's constant or class.
	 *
	 * @var callable|null
	 */
	private $detect;

	/**
	 * Constructor.
	 *
	 * @param callable|null $detect fn(): bool.
	 */
	public function __construct( ?callable $detect = null ) {
		$this->detect = $detect;
	}

	/**
	 * Field => meta key.
	 *
	 * @return array<string,string>
	 */
	abstract protected function keys(): array;

	/**
	 * Default detection.
	 *
	 * @return bool
	 */
	abstract protected function detected(): bool;

	/**
	 * Active.
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		try {
			return null === $this->detect ? $this->detected() : (bool) call_user_func( $this->detect );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Supports.
	 *
	 * @param string $field Field.
	 * @return bool
	 */
	public function supports( string $field ): bool {
		return isset( $this->keys()[ $field ] );
	}

	/**
	 * Raw stored value.
	 *
	 * @param int    $post_id Post.
	 * @param string $field   Field.
	 * @return string
	 */
	public function get( int $post_id, string $field ): string {
		if ( $post_id <= 0 || ! $this->supports( $field ) ) {
			return '';
		}
		$v = get_post_meta( $post_id, $this->keys()[ $field ], true );
		return is_scalar( $v ) ? (string) $v : '';
	}

	/**
	 * Writes the field ('' deletes the key).
	 *
	 * @param int    $post_id Post.
	 * @param string $field   Field.
	 * @param string $value   Value.
	 * @return bool
	 */
	public function set( int $post_id, string $field, string $value ): bool {
		if ( $post_id <= 0 || ! $this->supports( $field ) ) {
			return false;
		}
		try {
			$key   = $this->keys()[ $field ];
			$value = self::clean( $value );
			if ( '' === $value ) {
				delete_post_meta( $post_id, $key );
				return '' === $this->get( $post_id, $field );
			}
			update_post_meta( $post_id, $key, wp_slash( $value ) );
			return $this->get( $post_id, $field ) === $value;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Plain text value (SUG-112).
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function clean( string $value ): string {
		return sanitize_text_field( wp_strip_all_tags( $value ) );
	}
}
