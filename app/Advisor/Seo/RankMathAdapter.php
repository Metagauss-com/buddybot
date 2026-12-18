<?php
/**
 * Rank Math adapter (SRS 07 SUG-112; WP-16b).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Seo;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rank Math post meta keys (V-R5-4: owner live check pending). The focus keyword is a comma list:
 * get() returns the first entry and set() replaces only the first, keeping the rest (A-16b-3).
 */
final class RankMathAdapter extends MetaAdapter {

	private const FOCUS = 'rank_math_focus_keyword';

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'rankmath';
	}

	/**
	 * Keys.
	 *
	 * @return array<string,string>
	 */
	protected function keys(): array {
		return array(
			'seo_title'        => 'rank_math_title',
			'meta_description' => 'rank_math_description',
			'focus_keyphrase'  => self::FOCUS,
		);
	}

	/**
	 * Detection.
	 *
	 * @return bool
	 */
	protected function detected(): bool {
		return class_exists( 'RankMath' );
	}

	/**
	 * Comma-list fields.
	 *
	 * @return string[]
	 */
	protected function list_fields(): array {
		return array( 'focus_keyphrase' );
	}
}
