<?php
namespace BuddyBot\Advisor\Tests\Doubles;

/**
 * Stand-in for the Freemius SDK instance (tests only; no SDK code, no network, dummy ids).
 *
 * Built from a named state: anonymous, free, plus, pro, agency, trial_active, trial_ended,
 * paid_without_premium_code, throws. Records add_action/add_filter calls like the SDK's
 * instance hooks (`fs_<tag>_<slug>`), and fire() runs them.
 */
final class FakeFreemiusSdk {

	/** @var string */
	public $state;
	/** @var string */
	public $trial_ends = '2027-01-03 00:00:00';
	/** @var string */
	public $upgrade_url = '';
	/** @var array */
	public $actions = array();
	/** @var array */
	public $filters = array();
	/** @var int */
	public $calls = 0;

	public function __construct( string $state = 'anonymous' ) {
		$this->state = $state;
	}

	private function tick(): void {
		++$this->calls;
		if ( 'throws' === $this->state ) {
			throw new \RuntimeException( 'Freemius unreachable (fake)' );
		}
	}

	private static function plan( string $name, int $id ) {
		return (object) array(
			'id'    => $id,
			'name'  => $name,
			'title' => 'BuddyBot ' . ucfirst( $name ),
		);
	}

	public function is_registered() {
		$this->tick();
		return 'anonymous' !== $this->state;
	}

	public function is_trial() {
		$this->tick();
		return 'trial_active' === $this->state;
	}

	public function can_use_premium_code() {
		$this->tick();
		return in_array( $this->state, array( 'plus', 'pro', 'agency', 'trial_active' ), true );
	}

	/**
	 * The premium-build method the stripped block in Licensing\Premium_Gate calls (WP-20b).
	 */
	public function can_use_premium_code__premium_only() {
		return $this->can_use_premium_code();
	}

	public function get_trial_plan() {
		$this->tick();
		return 'trial_active' === $this->state ? self::plan( 'pro', 7 ) : false;
	}

	public function get_plan() {
		$this->tick();
		switch ( $this->state ) {
			case 'anonymous':
				return false;
			case 'plus':
			case 'pro':
			case 'agency':
				return self::plan( $this->state, 5 );
			case 'paid_without_premium_code':
				return self::plan( 'agency', 6 );
			default:
				return self::plan( 'free', 1 );
		}
	}

	public function get_site() {
		$this->tick();
		if ( in_array( $this->state, array( 'trial_active', 'trial_ended' ), true ) ) {
			return (object) array(
				'trial_plan_id' => 7,
				'trial_ends'    => $this->trial_ends,
			);
		}
		return 'anonymous' === $this->state ? false : (object) array( 'trial_ends' => null );
	}

	public function _get_license() { // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- SDK method name.
		$this->tick();
		if ( in_array( $this->state, array( 'plus', 'pro', 'agency', 'paid_without_premium_code' ), true ) ) {
			return new class( 'agency' === $this->state ? 25 : 1 ) {
				public $id         = 990010;
				public $quota;
				public $expiration = '2027-12-31 00:00:00';
				public function __construct( $quota ) {
					$this->quota = $quota;
				}
			};
		}
		return false;
	}

	/** @var bool Set false to model a used trial. */
	public $trial_unused = true;

	public function has_trial_plan() {
		$this->tick();
		return true;
	}

	public function is_trial_utilized() {
		$this->tick();
		return ! $this->trial_unused || 'trial_ended' === $this->state;
	}

	public function is_paying() {
		$this->tick();
		return in_array( $this->state, array( 'plus', 'pro', 'agency', 'paid_without_premium_code' ), true );
	}

	public function get_trial_url() {
		$this->tick();
		return 'https://example.test/wp-admin/admin.php?page=bbai-pricing&trial=true';
	}

	public function get_account_url() {
		$this->tick();
		return 'https://example.test/wp-admin/admin.php?page=bbai-account';
	}

	public function get_upgrade_url() {
		$this->tick();
		return $this->upgrade_url;
	}

	public function add_action( $tag, $cb, $priority = 10, $args = 1 ) {
		$this->actions[ $tag ][] = $cb;
	}

	public function add_filter( $tag, $cb, $priority = 10, $args = 1 ) {
		$this->filters[ $tag ][] = $cb;
	}

	public function fire( string $tag ): void {
		foreach ( $this->actions[ $tag ] ?? array() as $cb ) {
			call_user_func( $cb );
		}
	}
}
