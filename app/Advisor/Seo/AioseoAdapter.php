<?php
/**
 * All in One SEO adapter (SRS 07 SUG-112; WP-16b).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Seo;

use BuddyBot\Advisor\Contracts\SeoAdapter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * AIOSEO keeps its post data in its own table, so this adapter works only through AIOSEO's model
 * API (Models\Post::getPost() and save()); never SQL. Without the model API supports() is false.
 * Owner live check pending (V-R5-4).
 */
final class AioseoAdapter implements SeoAdapter {

	public const MODEL = '\\AIOSEO\\Plugin\\Common\\Models\\Post';

	private const COLUMNS = array(
		'seo_title'        => 'title',
		'meta_description' => 'description',
	);

	/**
	 * Detection override.
	 *
	 * @var callable|null
	 */
	private $detect;

	/**
	 * Model class name.
	 *
	 * @var string
	 */
	private string $model;

	/**
	 * Constructor.
	 *
	 * @param callable|null $detect fn(): bool.
	 * @param string        $model  Model class (AIOSEO's by default).
	 */
	public function __construct( ?callable $detect = null, string $model = self::MODEL ) {
		$this->detect = $detect;
		$this->model  = ltrim( $model, '\\' );
	}

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'aioseo';
	}

	/**
	 * Active.
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		try {
			return null === $this->detect ? function_exists( 'aioseo' ) : (bool) call_user_func( $this->detect );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Supports a field only when the model API exists.
	 *
	 * @param string $field Field.
	 * @return bool
	 */
	public function supports( string $field ): bool {
		if ( ! isset( self::COLUMNS[ $field ] ) && 'focus_keyphrase' !== $field ) {
			return false;
		}
		return class_exists( $this->model ) && method_exists( $this->model, 'getPost' ) && method_exists( $this->model, 'save' );
	}

	/**
	 * Raw value.
	 *
	 * @param int    $post_id Post.
	 * @param string $field   Field.
	 * @return string
	 */
	public function get( int $post_id, string $field ): string {
		$m = $this->model( $post_id, $field );
		if ( null === $m ) {
			return '';
		}
		if ( 'focus_keyphrase' === $field ) {
			$k = self::keyphrases( $m );
			return is_string( $k['focus']['keyphrase'] ?? null ) ? $k['focus']['keyphrase'] : '';
		}
		$v = $m->{self::COLUMNS[ $field ]} ?? '';
		return is_scalar( $v ) ? (string) $v : '';
	}

	/**
	 * Writes through the model's save().
	 *
	 * @param int    $post_id Post.
	 * @param string $field   Field.
	 * @param string $value   Value.
	 * @return bool
	 */
	public function set( int $post_id, string $field, string $value ): bool {
		$m = $this->model( $post_id, $field );
		if ( null === $m ) {
			return false;
		}
		try {
			$value = MetaAdapter::clean( $value );
			if ( empty( $m->post_id ) ) {
				$m->post_id = $post_id;
			}
			if ( 'focus_keyphrase' === $field ) {
				$k                       = self::keyphrases( $m );
				$k['focus']              = is_array( $k['focus'] ?? null ) ? $k['focus'] : array();
				$k['focus']['keyphrase'] = $value;
				$m->keyphrases           = wp_json_encode( $k );
			} else {
				$m->{self::COLUMNS[ $field ]} = '' === $value ? null : $value;
			}
			$m->save();
			return $this->get( $post_id, $field ) === $value;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Model of a post or null.
	 *
	 * @param int    $post_id Post.
	 * @param string $field   Field.
	 * @return object|null
	 */
	private function model( int $post_id, string $field ) {
		if ( $post_id <= 0 || ! $this->supports( $field ) ) {
			return null;
		}
		try {
			$m = call_user_func( array( $this->model, 'getPost' ), $post_id );
			return is_object( $m ) ? $m : null;
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Keyphrases as an array (stored as JSON or an object).
	 *
	 * @param object $m Model.
	 * @return array
	 */
	private static function keyphrases( $m ): array {
		$k = $m->keyphrases ?? null;
		if ( is_string( $k ) ) {
			$k = json_decode( $k, true );
		} elseif ( is_object( $k ) ) {
			$k = json_decode( (string) wp_json_encode( $k ), true );
		}
		return is_array( $k ) ? $k : array();
	}
}
