<?php
/**
 * Client digest: a weekly plain-language summary for a client address list (SRS 10; SRS 11 LIC-037, LIC-091; WP-20b).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Notifications;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Premium\Premium_Loader;
use BuddyBot\Advisor\Signals\Window_Aggregator;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Setting `client_digest.recipients` (email addresses). Once a week, at the site's digest hour, each
 * address gets one plain text email: Google clicks and impressions for the last 28 days against the
 * 28 days before, and how many changes were applied in the last 7 days. Numbers only: no post titles,
 * no suggestion text, no link, no promotion. The mail goes through the module Mailer, so the switches
 * (BBAI_NO_EMAIL, `bbai_email_enabled`), the content guard and the failure mute all apply.
 */
final class Client_Digest {

	public const SETTING     = 'client_digest.recipients';
	public const STATE       = 'bbai_client_digest_last';
	public const MAX_ADDRESS = 20;
	public const PERIOD_DAYS = 7;

	/**
	 * Mailer.
	 *
	 * @var Mailer
	 */
	private Mailer $mailer;

	/**
	 * Suggestions.
	 *
	 * @var SuggestionRepository
	 */
	private SuggestionRepository $suggestions;

	/**
	 * Window aggregator factory.
	 *
	 * @var callable
	 */
	private $windows;

	/**
	 * Constructor.
	 *
	 * @param Mailer               $mailer      Mailer.
	 * @param SuggestionRepository $suggestions Suggestions.
	 * @param callable|null        $windows     Returns a Window_Aggregator (default: a new one).
	 */
	public function __construct( Mailer $mailer, SuggestionRepository $suggestions, ?callable $windows = null ) {
		$this->mailer      = $mailer;
		$this->suggestions = $suggestions;
		$this->windows     = $windows ?? static fn() => new Window_Aggregator();
	}

	/**
	 * Hourly tick listener (`bbai_digest`).
	 *
	 * @return void
	 */
	public static function on_tick(): void {
		$service = Premium_Loader::service( 'client_reports' );
		if ( $service instanceof self ) {
			$service->tick();
		}
	}

	/**
	 * Container-built digest.
	 *
	 * @return self|null
	 */
	public static function make(): ?self {
		$c = Bootstrap::container();
		return null === $c ? null : new self( $c->get( 'email.mailer' ), $c->get( 'repo.suggestions' ) );
	}

	/**
	 * Valid, unique addresses from the setting (at most 20).
	 *
	 * @return string[]
	 */
	public static function recipients(): array {
		$raw = Settings::get( self::SETTING, array() );
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $address ) {
			$address = is_string( $address ) ? sanitize_email( $address ) : '';
			if ( '' !== $address && is_email( $address ) && ! in_array( strtolower( $address ), array_map( 'strtolower', $out ), true ) ) {
				$out[] = $address;
			}
		}
		return array_slice( $out, 0, self::MAX_ADDRESS );
	}

	/**
	 * Sends the digest when it is the digest hour and a week has passed. Returns the number of mails sent.
	 *
	 * @return int
	 */
	public function tick(): int {
		$to = self::recipients();
		if ( array() === $to || ! Mailer::enabled() || Mailer::muted() ) {
			return 0;
		}
		$now  = Clock::now();
		$last = (int) get_option( self::STATE, 0 );
		$hour = (int) Settings::get( Options::SET_EMAIL_HOUR, 9 );
		if ( (int) wp_date( 'G', $now ) !== $hour || ( $last > 0 && $now - $last < self::PERIOD_DAYS * DAY_IN_SECONDS - HOUR_IN_SECONDS ) ) {
			return 0;
		}
		$sent = $this->send_all( $to );
		if ( $sent > 0 ) {
			update_option( self::STATE, $now, false );
		}
		return $sent;
	}

	/**
	 * Sends to every address now.
	 *
	 * @param string[] $to Addresses.
	 * @return int Mails sent.
	 */
	public function send_all( array $to ): int {
		list( $subject, $body ) = $this->build();
		$sent                   = 0;
		foreach ( $to as $address ) {
			$user             = new \WP_User();
			$user->data       = (object) array(
				'ID'           => 0,
				'user_email'   => $address,
				'display_name' => '',
			);
			$sent            += $this->mailer->send( $user, 'client_digest', $subject, $body ) ? 1 : 0;
		}
		return $sent;
	}

	/**
	 * Subject and plain text body.
	 *
	 * @return array{0:string,1:string}
	 */
	public function build(): array {
		$agg = call_user_func( $this->windows );
		$now = $this->sum( $agg->page_totals( 'W0' ) );
		$was = $this->sum( $agg->page_totals( 'W1' ) );
		$ok  = $this->suggestions->count_applied_since( SuggestionRepository::TYPES, gmdate( 'Y-m-d H:i:s', Clock::now() - self::PERIOD_DAYS * DAY_IN_SECONDS ) );
		$sn  = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		/* translators: %s: site name. */
		$subject = sprintf( __( '[%s] Your weekly search summary', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $sn );
		$lines   = array();
		/* translators: %s: site name. */
		$lines[] = sprintf( __( 'Here\'s how %s did in Google search over the last 28 days.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $sn );
		$lines[] = '';
		if ( $now['clicks'] > 0 || $was['clicks'] > 0 || $now['impressions'] > 0 || $was['impressions'] > 0 ) {
			/* translators: 1: clicks from Google, 2: change in percent compared with the 28 days before. */
			$lines[] = sprintf( __( 'People clicked through from Google %1$s times (%2$s).', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), number_format_i18n( $now['clicks'] ), self::change( $now['clicks'], $was['clicks'] ) );
			/* translators: 1: times the site appeared in Google results, 2: change in percent compared with the 28 days before. */
			$lines[] = sprintf( __( 'The site appeared in Google results %1$s times (%2$s).', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), number_format_i18n( $now['impressions'] ), self::change( $now['impressions'], $was['impressions'] ) );
		} else {
			$lines[] = __( 'There\'s no Google search data for this period yet.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
		}
		$lines[] = '';
		/* translators: %d: number of changes applied in the last 7 days. */
		$lines[] = sprintf( _n( '%d improvement was applied to the site in the last 7 days.', '%d improvements were applied to the site in the last 7 days.', $ok, 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $ok );
		$lines[] = __( 'Percentages compare the last 28 days with the 28 days before.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
		return array( $subject, implode( "\n", $lines ) );
	}

	/**
	 * Clicks and impressions over a set of page totals.
	 *
	 * @param array $totals Rows with clicks and impressions.
	 * @return array{clicks:int,impressions:int}
	 */
	private function sum( array $totals ): array {
		$out = array(
			'clicks'      => 0.0,
			'impressions' => 0.0,
		);
		foreach ( $totals as $row ) {
			$out['clicks']      += (float) $row['clicks'];
			$out['impressions'] += (float) $row['impressions'];
		}
		return array(
			'clicks'      => (int) round( $out['clicks'] ),
			'impressions' => (int) round( $out['impressions'] ),
		);
	}

	/**
	 * Change as plain words: "up 12%", "down 5%", "no change", "new".
	 *
	 * @param int $now Now.
	 * @param int $was Before.
	 * @return string
	 */
	private static function change( int $now, int $was ): string {
		if ( 0 === $was ) {
			return 0 === $now ? __( 'no change', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ) : __( 'new', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
		}
		$pct = (int) round( 100 * ( $now - $was ) / $was );
		if ( 0 === $pct ) {
			return __( 'no change', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
		}
		/* translators: %d: percent. */
		return $pct > 0 ? sprintf( __( 'up %d%%', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $pct ) : sprintf( __( 'down %d%%', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), abs( $pct ) );
	}
}
