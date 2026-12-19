<?php
/**
 * Freemius entitlement source (SRS 11 LIC-035, LIC-039, LIC-043, LIC-051).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Licensing;

use BuddyBot\Advisor\Contracts\Logger;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\Hasher;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads ONLY the snapshot in resolve() (LIC-035 point 2). refresh() is the only method that talks to the
 * LicenseClient (the Freemius SDK adapter, WP-20); plans are matched by slug/name, never by plan id
 * (D-088). A failing client never breaks a request: the last snapshot is kept (AI-LIC-002).
 */
final class FreemiusSource implements Source {

	public const ID = 'freemius';

	/**
	 * Snapshot store.
	 *
	 * @var SnapshotStore
	 */
	private SnapshotStore $store;

	/**
	 * Licence client (FreemiusClient when the SDK loaded, else null).
	 *
	 * @var LicenseClient|null
	 */
	private ?LicenseClient $client;

	/**
	 * Plan config.
	 *
	 * @var LimitConfig
	 */
	private LimitConfig $config;

	/**
	 * Logger.
	 *
	 * @var Logger|null
	 */
	private ?Logger $logger;

	/**
	 * Clock seam.
	 *
	 * @var callable|null
	 */
	private $now;

	/**
	 * Constructor.
	 *
	 * @param SnapshotStore      $store  Snapshot store.
	 * @param LicenseClient|null $client Licence client.
	 * @param LimitConfig|null   $config Plan config.
	 * @param Logger|null        $logger Logger.
	 * @param callable|null      $now    Returns unix time.
	 */
	public function __construct( SnapshotStore $store, ?LicenseClient $client = null, ?LimitConfig $config = null, ?Logger $logger = null, ?callable $now = null ) {
		$this->store  = $store;
		$this->client = $client;
		$this->config = null === $config ? new LimitConfig() : $config;
		$this->logger = $logger;
		$this->now    = $now;
	}

	/**
	 * Source id.
	 *
	 * @return string
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * Plan from the stored snapshot only (no client call).
	 *
	 * @return array{source:string,plan:string,valid:bool,detail:string,is_trial:bool,trial_ends_gmt:?string}
	 */
	public function resolve(): array {
		$s   = $this->store->get();
		$now = $this->now();
		$out = array(
			'source'         => self::ID,
			'plan'           => 'free',
			'valid'          => false,
			'detail'         => '',
			'is_trial'       => false,
			'trial_ends_gmt' => null,
		);
		if ( self::ID !== $s['source'] ) {
			$out['detail'] = 'no_snapshot';
			return $out;
		}
		if ( ! $this->store->in_grace( $now ) ) {
			$out['detail'] = 'past_grace';
			return $out;
		}
		if ( $s['is_trial'] ) {
			$ends = SnapshotStore::ts( $s['trial_ends_gmt'] );
			if ( null !== $ends && $now >= $ends ) {
				$out['detail'] = 'trial_expired';
				return $out;
			}
			$out['is_trial']       = true;
			$out['trial_ends_gmt'] = $s['trial_ends_gmt'];
		}
		$out['plan']   = $s['plan'];
		$out['valid']  = $this->config->rank( $s['plan'] ) >= 0;
		$out['detail'] = $this->store->is_fresh( $now ) ? 'fresh' : 'stale';
		return $out;
	}

	/**
	 * Re-reads the licence through the client and stores a new snapshot.
	 *
	 * @return array|\WP_Error The stored snapshot, or WP_Error `bbai_license_unavailable` (snapshot kept).
	 */
	public function refresh() {
		if ( null === $this->client ) {
			return new \WP_Error( 'bbai_license_unavailable', 'Licence client unavailable.' );
		}
		try {
			if ( ! $this->client->is_available() ) {
				return new \WP_Error( 'bbai_license_unavailable', 'Licence client unavailable.' );
			}
			$now  = $this->now();
			$snap = array(
				'plan'            => 'free',
				'source'          => self::ID,
				'is_trial'        => false,
				'trial_ends_gmt'  => null,
				'license_hash'    => '',
				'sites_allowed'   => null,
				'resolved_gmt'    => gmdate( 'Y-m-d H:i:s', $now ),
				'grace_until_gmt' => gmdate( 'Y-m-d H:i:s', $now + SnapshotStore::GRACE_SECONDS ),
			);
			if ( $this->client->is_registered() ) {
				$key        = $this->map_plan( $this->client->plan_name() );
				$trial      = $this->client->is_trial();
				$trial_ends = $this->client->trial_ends_gmt();
				$ends_ts    = SnapshotStore::ts( $trial_ends );
				$trial_on   = $trial && ( null === $ends_ts || $now < $ends_ts );
				$valid      = $this->client->can_use_premium_code() || $trial_on;
				$license_id = $this->client->license_id();

				$snap['plan']           = $valid ? $key : 'free';
				$snap['is_trial']       = $valid && $trial_on;
				$snap['trial_ends_gmt'] = $snap['is_trial'] ? $trial_ends : null;
				$snap['license_hash']   = null === $license_id ? '' : Hasher::sha1( (string) $license_id );
				$snap['sites_allowed']  = $this->client->sites_allowed();
			}
			if ( is_callable( array( $this->client, 'failed' ) ) && call_user_func( array( $this->client, 'failed' ) ) ) {
				// WP-20a: the SDK adapter swallowed an error (and logged AI-LIC-002): keep the last snapshot.
				return new \WP_Error( 'bbai_license_unavailable', 'Licence refresh failed.' );
			}
		} catch ( \Throwable $e ) {
			$this->warn( 'Licence refresh failed; last known plan kept.', array( 'error' => get_class( $e ) ) );
			return new \WP_Error( 'bbai_license_unavailable', 'Licence refresh failed.' );
		}
		$this->store->put( $snap );
		return $this->store->get();
	}

	/**
	 * Maps a Freemius plan slug/name to a plan key; unknown -> free (warning).
	 *
	 * @param string $name Plan name.
	 * @return string
	 */
	private function map_plan( string $name ): string {
		$n = strtolower( trim( $name ) );
		if ( 1 === preg_match( '/^buddybot[\s_-]*([a-z]+)$/', $n, $m ) ) {
			$n = $m[1];
		}
		if ( '' !== $n && $this->config->rank( $n ) >= 0 ) {
			return $n;
		}
		if ( '' !== $n ) {
			$this->warn( 'Unknown plan name from the licence; free used.', array() );
		}
		return 'free';
	}

	/**
	 * Unix time.
	 *
	 * @return int
	 */
	private function now(): int {
		return null === $this->now ? Clock::now() : (int) call_user_func( $this->now );
	}

	/**
	 * Logs an AI-LIC-002 warning.
	 *
	 * @param string $message Message.
	 * @param array  $context Context.
	 * @return void
	 */
	private function warn( string $message, array $context ): void {
		if ( null !== $this->logger ) {
			$this->logger->warning(
				$message,
				$context + array(
					'code'    => 'AI-LIC-002',
					'channel' => 'runner',
				)
			);
		}
	}
}
