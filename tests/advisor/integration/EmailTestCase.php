<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/NoticesTestCase.php';

use BuddyBot\Advisor\Notifications\Email\CriticalMailer;
use BuddyBot\Advisor\Notifications\Email\DigestBuilder;
use BuddyBot\Advisor\Notifications\Email\Recipients;
use BuddyBot\Advisor\Notifications\Email\Scheduler;
use BuddyBot\Advisor\Notifications\Mailer;
use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Tests\Doubles\NullLogger;

/**
 * Email fixtures (WP-17f): wp_mail captured through pre_wp_mail (nothing leaves the machine),
 * frozen clock at Monday 2026-06-01 09:00 UTC (site time = UTC), the admin as only recipient.
 */
abstract class EmailTestCase extends NoticesTestCase {

	public const T0 = 1780304400; // 2026-06-01 09:00:00 UTC (Monday).

	/** @var array[] */
	protected $mails = array();

	/** @var bool|null Result returned by pre_wp_mail (true sent, false failed). */
	protected $mail_result = true;

	/** @var int */
	protected $min_days = 1;

	/** @var NullLogger */
	protected $log;

	/** @var Recipients */
	protected $recipients;

	/** @var Mailer */
	protected $mailer;

	/** @var DigestBuilder */
	protected $builder;

	/** @var callable */
	private $capture;

	public function set_up() {
		parent::set_up();
		update_option( 'timezone_string', 'UTC' );
		update_option( 'gmt_offset', 0 );
		Clock::freeze( self::T0 );
		$this->mails   = array();
		$this->capture = function ( $return, $atts ) {
			$this->mails[] = $atts + array( 'content_type' => apply_filters( 'wp_mail_content_type', 'text/plain' ) );
			return $this->mail_result;
		};
		add_filter( 'pre_wp_mail', $this->capture, 10, 2 );
		foreach ( array( Options::EMAIL_MUTED_UNTIL, Options::EMAIL_FAILURES ) as $o ) {
			delete_option( $o );
		}
		$this->set_setting( Options::SET_EMAIL_RECIPIENTS, array( $this->admin ) );
		$self             = $this;
		$this->log        = new NullLogger();
		$this->recipients = new Recipients(
			static function () use ( $self ) {
				return $self->min_days;
			}
		);
		$this->mailer     = new Mailer( $this->log );
		$this->builder    = new DigestBuilder( new SuggestionRepository(), $this->notices );
	}

	public function tear_down() {
		remove_filter( 'pre_wp_mail', $this->capture, 10 );
		remove_all_filters( 'bbai_email_enabled' );
		remove_all_filters( 'bbai_email_recipients' );
		remove_all_filters( 'bbai_email_body' );
		Clock::freeze( null );
		delete_option( Options::SETTINGS );
		foreach ( array( Options::EMAIL_MUTED_UNTIL, Options::EMAIL_FAILURES ) as $o ) {
			delete_option( $o );
		}
		delete_metadata( 'user', 0, Options::USER_META_EMAIL_PREFS, '', true );
		delete_metadata( 'user', 0, Options::USER_META_EMAIL_STATE, '', true );
		wp_clear_scheduled_hook( Options::CRON_DIGEST );
		parent::tear_down();
	}

	protected function set_setting( $key, $value ) {
		$all         = get_option( Options::SETTINGS, array() );
		$all         = is_array( $all ) ? $all : array();
		$all[ $key ] = $value;
		update_option( Options::SETTINGS, $all );
	}

	protected function clock_at( $ts ) {
		Clock::freeze( (int) $ts );
	}

	protected function tick() {
		return Scheduler::tick( $this->recipients, $this->builder, $this->mailer, $this->notices, $this->log );
	}

	protected function critical() {
		return new CriticalMailer( $this->recipients, $this->mailer, $this->notices, $this->log );
	}

	protected function lines_with_code( $code ) {
		return array_values(
			array_filter(
				$this->log->lines,
				static function ( $l ) use ( $code ) {
					return ( $l[2]['code'] ?? '' ) === $code;
				}
			)
		);
	}

	/** Proposed suggestion created at a time. */
	protected function suggestion( $title, $priority, $created_ts, array $over = array() ) {
		return \BuddyBot\Advisor\Tests\Doubles\ApplyKit::plain(
			$over['type'] ?? 'edit_existing',
			$over + array(
				'title'       => $title,
				'priority'    => $priority,
				'status'      => 'proposed',
				'created_gmt' => gmdate( 'Y-m-d H:i:s', $created_ts ),
			)
		);
	}
}
