<?php
/**
 * Yoast SEO adapter (SRS 07 SUG-112; WP-16b).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Seo;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Yoast post meta keys (V-R5-4: owner live check pending). No extra Yoast action is fired.
 */
final class YoastAdapter extends MetaAdapter {

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'yoast';
	}

	/**
	 * Keys.
	 *
	 * @return array<string,string>
	 */
	protected function keys(): array {
		return array(
			'seo_title'        => '_yoast_wpseo_title',
			'meta_description' => '_yoast_wpseo_metadesc',
			'focus_keyphrase'  => '_yoast_wpseo_focuskw',
		);
	}

	/**
	 * Detection.
	 *
	 * @return bool
	 */
	protected function detected(): bool {
		return defined( 'WPSEO_VERSION' );
	}
}
