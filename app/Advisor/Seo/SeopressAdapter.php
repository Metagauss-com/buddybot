<?php
/**
 * SEOPress adapter (SRS 07 SUG-112, MAY; WP-16b, A-16b-1).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Seo;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * SEOPress post meta keys (confirmed live on SEOPress 10.5.1, V-R5-4). The focus keyphrase is a comma
 * list, handled like Rank Math's (WP-16b2 M3).
 */
final class SeopressAdapter extends MetaAdapter {

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'seopress';
	}

	/**
	 * Keys.
	 *
	 * @return array<string,string>
	 */
	protected function keys(): array {
		return array(
			'seo_title'        => '_seopress_titles_title',
			'meta_description' => '_seopress_titles_desc',
			'focus_keyphrase'  => '_seopress_analysis_target_kw',
		);
	}

	/**
	 * Detection.
	 *
	 * @return bool
	 */
	protected function detected(): bool {
		return defined( 'SEOPRESS_VERSION' );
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
