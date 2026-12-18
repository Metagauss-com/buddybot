<?php
/**
 * Privacy policy text and personal-data exporter/eraser (SRS 12 NFR-044, NFR-045, NFR-059).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Support;

use BuddyBot\Advisor\Authoring\DisclosureMeta;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\DiscardRepository;
use BuddyBot\Advisor\Storage\Repository\NoticeRepository;
use BuddyBot\Advisor\Storage\Repository\RunRepository;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The module stores only numeric admin user ids; the eraser blanks them and keeps audit rows (D-067, A-04-12).
 */
final class Privacy {

	public const ID        = 'bbai';
	public const PAGE_SIZE = 100;
	public const USER_META = array( Options::USER_META_UI_STATE, Options::USER_META_NOTICE_STATE, Options::USER_META_PREFS, Options::USER_META_EMAIL_PREFS, Options::USER_META_EMAIL_STATE );

	/**
	 * Hooks (admin and ajax contexts).
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_init', array( __CLASS__, 'add_policy_text' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
	}

	/**
	 * Suggested privacy policy text.
	 *
	 * @return void
	 */
	public static function add_policy_text(): void {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			// The module only loads on WP 6.6+ (Loader gate); called by name because the plugin header still says 4.8.
			call_user_func( 'wp_add_privacy_policy_content', __( 'BuddyBot', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), wp_kses_post( self::policy_text() ) );
		}
	}

	/**
	 * Policy text: one translated string per paragraph.
	 *
	 * @return string
	 */
	public static function policy_text(): string {
		$paragraphs = array(
			__( 'BuddyBot is off until a site administrator accepts its consent screen. Until then it sends nothing anywhere.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
			__( 'After consent, the site may send post titles, URLs, excerpts or selected post content, and page-level search numbers to the AI provider the administrator chose. If Google Search Console or Google Analytics is connected, the site sends authorisation and report requests for this site only to Google.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
			__( 'Comments, visitor data such as IP addresses, user accounts or email addresses, orders, drafts and private posts are never sent.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
			__( 'The site stores aggregate search numbers, content suggestions and the numeric user ids of administrators who started runs or approved or discarded suggestions. It stores no visitor data.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
			__( 'The site owner is the controller of this data. The AI provider processes it under the site owner\'s own account and API key; see the provider\'s terms for how it handles requests. API keys are stored encrypted.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
			__( 'Search data is kept for 180 days. Logs are kept for a period set by their level. Suggestions are kept according to the history setting of the plan in use.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
		);

		$out = '';
		foreach ( $paragraphs as $p ) {
			$out .= '<p>' . esc_html( $p ) . '</p>';
		}
		return $out;
	}

	/**
	 * Adds the exporter.
	 *
	 * @param array $exporters Exporters.
	 * @return array
	 */
	public static function register_exporter( $exporters ) {
		$exporters             = is_array( $exporters ) ? $exporters : array();
		$exporters[ self::ID ] = array(
			'exporter_friendly_name' => __( 'AI Content Automator activity', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Adds the eraser.
	 *
	 * @param array $erasers Erasers.
	 * @return array
	 */
	public static function register_eraser( $erasers ) {
		$erasers             = is_array( $erasers ) ? $erasers : array();
		$erasers[ self::ID ] = array(
			'eraser_friendly_name' => __( 'AI Content Automator activity', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Personal data exporter.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page, from 1.
	 * @return array
	 */
	public static function export( $email, $page = 1 ): array {
		$user = get_user_by( 'email', (string) $email );
		if ( ! $user ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		$user_id = (int) $user->ID;
		$page    = max( 1, (int) $page );
		$items   = array();
		$done    = true;
		if ( Migrator::is_installed() ) {
			foreach ( self::repositories() as $repo ) {
				$refs = $repo->user_refs( $user_id, self::PAGE_SIZE, ( $page - 1 ) * self::PAGE_SIZE );
				if ( count( $refs ) >= self::PAGE_SIZE ) {
					$done = false;
				}
				foreach ( $refs as $ref ) {
					$items[] = self::item( $ref );
				}
			}
		}
		if ( 1 === $page ) {
			foreach ( DisclosureMeta::approved_by( $user_id ) as $pid ) { // WP-16a: plugin-created post metadata (_bbai_assisted).
				$items[] = array(
					'group_id'    => self::ID,
					'group_label' => __( 'AI Content Automator', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
					'item_id'     => 'postmeta-assisted-' . $pid,
					'data'        => array(
						array(
							'name'  => __( 'Record', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
							'value' => __( 'AI-assistance record on a post (approver)', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
						),
						array(
							'name'  => __( 'Post ID', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
							'value' => (string) $pid,
						),
					),
				);
			}
			foreach ( self::USER_META as $key ) {
				$value = get_user_meta( $user_id, $key, true );
				if ( '' === $value || false === $value || null === $value ) {
					continue;
				}
				$items[] = array(
					'group_id'    => self::ID,
					'group_label' => __( 'AI Content Automator', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
					'item_id'     => 'usermeta-' . $key,
					'data'        => array(
						array(
							'name'  => __( 'Setting', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
							'value' => $key,
						),
						array(
							'name'  => __( 'Value', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
							'value' => (string) wp_json_encode( $value ),
						),
					),
				);
			}
		}
		return array(
			'data' => $items,
			'done' => $done,
		);
	}

	/**
	 * Personal data eraser: blanks user-id references, deletes notices addressed to the user and the user meta.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page.
	 * @return array
	 */
	public static function erase( $email, $page = 1 ): array {
		unset( $page ); // One pass erases everything; WordPress passes the page anyway.
		$user  = get_user_by( 'email', (string) $email );
		$total = 0;
		if ( $user ) {
			$user_id = (int) $user->ID;
			if ( Migrator::is_installed() ) {
				foreach ( self::repositories() as $repo ) {
					$total += (int) $repo->anonymise_user( $user_id );
				}
			}
			foreach ( self::USER_META as $key ) {
				if ( metadata_exists( 'user', $user_id, $key ) && delete_user_meta( $user_id, $key ) ) {
					++$total;
				}
			}
			$all = get_option( Options::SETTINGS, array() );
			$ids = is_array( $all ) && is_array( $all[ Options::SET_EMAIL_RECIPIENTS ] ?? null ) ? array_map( 'intval', $all[ Options::SET_EMAIL_RECIPIENTS ] ) : array();
			if ( in_array( $user_id, $ids, true ) ) { // WP-17f: the user leaves the email recipient list.
				$all[ Options::SET_EMAIL_RECIPIENTS ] = array_values( array_diff( $ids, array( $user_id ) ) );
				update_option( Options::SETTINGS, $all );
				++$total;
			}
		}
		return array(
			'items_removed'  => $total > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}

	/**
	 * The four repositories holding user references.
	 *
	 * @return array
	 */
	private static function repositories(): array {
		return array( new SuggestionRepository(), new RunRepository(), new DiscardRepository(), new NoticeRepository() );
	}

	/**
	 * One export item.
	 *
	 * @param array $ref Reference from user_refs().
	 * @return array
	 */
	private static function item( array $ref ): array {
		$labels = array(
			'suggestions:decided_by' => array( __( 'Suggestion', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), __( 'Approved or discarded a suggestion', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) ),
			'runs:created_by'        => array( __( 'Run', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), __( 'Started a run', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) ),
			'discards:created_by'    => array( __( 'Discarded topic', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), __( 'Discarded a topic', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) ),
			'notices:user_id'        => array( __( 'Notice', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), __( 'Received a notice', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) ),
			'notices:done_by'        => array( __( 'Notice', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), __( 'Dismissed or completed a notice', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) ),
		);
		$key    = (string) $ref['table'] . ':' . (string) $ref['column'];
		$label  = $labels[ $key ] ?? array( (string) $ref['table'], (string) $ref['column'] );
		return array(
			'group_id'    => self::ID,
			'group_label' => __( 'AI Content Automator', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
			'item_id'     => $ref['table'] . '-' . $ref['id'],
			'data'        => array(
				array(
					'name'  => __( 'Record', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
					'value' => $label[0],
				),
				array(
					'name'  => __( 'Action', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
					'value' => $label[1],
				),
				array(
					'name'  => __( 'Date (UTC)', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
					'value' => (string) $ref['gmt'],
				),
			),
		);
	}
}
