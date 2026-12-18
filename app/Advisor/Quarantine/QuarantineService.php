<?php
/**
 * Clears the PIP-013 quarantine mark of a post (WP-17c, `/posts/{id}/clear-quarantine`).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Quarantine;

use BuddyBot\Advisor\Logging\Logger;
use BuddyBot\Advisor\Pipeline\Eligibility;
use BuddyBot\Advisor\Storage\Options;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The only writer that removes `_bbai_quarantine` (the pipeline sets it). Callers check
 * capabilities (bbai_review + edit_post); this logs an info row with the user id.
 */
final class QuarantineService {

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Constructor.
	 *
	 * @param Logger $logger Logger.
	 */
	public function __construct( Logger $logger ) {
		$this->logger = $logger;
	}

	/**
	 * Whether the post is quarantined.
	 *
	 * @param int $post_id Post id.
	 * @return bool
	 */
	public function is_quarantined( int $post_id ): bool {
		return Eligibility::quarantined( $post_id );
	}

	/**
	 * Removes the mark.
	 *
	 * @param int $post_id Post id.
	 * @param int $user_id Acting user.
	 * @return bool True when a mark was removed.
	 */
	public function clear( int $post_id, int $user_id ): bool {
		if ( ! $this->is_quarantined( $post_id ) ) {
			return false;
		}
		$ok = delete_post_meta( $post_id, Options::POST_META_QUARANTINE );
		$this->logger->audit(
			'Post quarantine cleared.',
			array(
				'channel' => 'pipeline',
				'post_id' => $post_id,
				'user_id' => $user_id,
			)
		);
		$this->logger->flush();
		return (bool) $ok;
	}
}
