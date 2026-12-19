<?php
/**
 * Single permission source for bbai/v1 (SRS 08 JOB-400..403, JOB-410, JOB-415; WP-17a).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Rest;

use BuddyBot\Advisor\Support\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wraps Support\Capabilities. Post-bound checks read the target from the STORED suggestion row,
 * never from the request body (JOB-415).
 */
final class Permissions {

	/**
	 * Module capability (no post).
	 *
	 * @param string $cap Capability.
	 * @return bool
	 */
	public static function can( string $cap ): bool {
		return Capabilities::can( $cap );
	}

	/**
	 * Review of one stored suggestion: bbai_review plus edit_post on the stored post_id
	 * (create_posts of the payload post type for a new_post row without a target).
	 *
	 * @param array $row Stored suggestion row.
	 * @return true|\WP_Error 403 bbai_forbidden_post.
	 */
	public static function review_post( array $row ) {
		$pid = (int) ( $row['post_id'] ?? 0 );
		if ( $pid > 0 ) {
			$ok = Capabilities::can( Capabilities::REVIEW, $pid );
		} elseif ( 'new_post' === (string) ( $row['type'] ?? '' ) ) {
			$payload = is_array( $row['payload'] ?? null ) ? $row['payload'] : array();
			$type    = sanitize_key( (string) ( $payload['post']['post_type'] ?? 'post' ) );
			$ok      = Capabilities::can_create( Capabilities::REVIEW, '' !== $type ? $type : 'post' );
		} else {
			$ok = Capabilities::can( Capabilities::REVIEW );
		}
		return $ok ? true : BaseController::error( 'forbidden_post', array( 'id' => (int) ( $row['id'] ?? 0 ) ) );
	}

	/**
	 * Whether the current user may see a row in lists (JOB-403: read_post on the target).
	 *
	 * @param array $row Stored row (post_id).
	 * @return bool
	 */
	public static function read_post( array $row ): bool {
		$pid = (int) ( $row['post_id'] ?? 0 );
		return $pid <= 0 || current_user_can( 'read_post', $pid );
	}

	/**
	 * Which of the post ids the current user cannot read (JOB-403; WP-21d, F-11). A missing post counts as unreadable,
	 * as `read_post` says. Ids are primed in one query.
	 *
	 * @param int[] $post_ids Post ids (> 0).
	 * @return int[]
	 */
	public static function unreadable( array $post_ids ): array {
		$post_ids = array_values( array_unique( array_filter( array_map( 'intval', $post_ids ), static fn( $v ) => $v > 0 ) ) );
		if ( array() === $post_ids ) {
			return array();
		}
		if ( function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $post_ids, false, false );
		}
		$out = array();
		foreach ( $post_ids as $id ) {
			if ( ! current_user_can( 'read_post', $id ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * Whether the current user may edit the stored target (input values, reviewer entry).
	 *
	 * @param array $row Stored row.
	 * @return bool
	 */
	public static function edit_target( array $row ): bool {
		return true === self::review_post( $row );
	}

	/**
	 * Cookie session + valid wp_rest nonce; Application Passwords refused (JOB-410).
	 *
	 * @param \WP_REST_Request $request        Request.
	 * @param bool             $allow_external Honour the `bbai_allow_external_clients` filter.
	 * @return \WP_Error|null 403 bbai_cookie_required, or null when allowed.
	 */
	public static function cookie( $request, bool $allow_external ): ?\WP_Error {
		if ( $allow_external && (bool) apply_filters( 'bbai_allow_external_clients', true === \BuddyBot\Advisor\Support\Settings::get( 'allow_external_clients', false ) ) ) { // Setting (WP-17b), filter wins.
			return null;
		}
		$nonce = (string) $request->get_header( 'X-WP-Nonce' );
		if ( self::app_password_used() || '' === $nonce || ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return new \WP_Error( 'bbai_cookie_required', __( 'This action needs a logged-in browser session.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), array( 'status' => 403 ) );
		}
		return null;
	}

	/**
	 * Whether the request was authenticated with an Application Password.
	 *
	 * Verified on WP 7.2 (wp-includes/rest-api.php, default-filters.php): on success core fires
	 * application_password_did_authenticate and rest_application_password_collect_status() stores the
	 * WP_User in $GLOBALS['wp_rest_application_password_status'] (a WP_Error on failure). Either signal counts.
	 *
	 * @return bool
	 */
	public static function app_password_used(): bool {
		if ( isset( $GLOBALS['wp_rest_application_password_status'] ) && $GLOBALS['wp_rest_application_password_status'] instanceof \WP_User ) {
			return true;
		}
		return function_exists( 'did_action' ) && did_action( 'application_password_did_authenticate' ) > 0;
	}
}
