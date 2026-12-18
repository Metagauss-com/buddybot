<?php
/**
 * Health check `catalogue`: deprecation of mapped models (SRS 05 AIP-091).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers\Health;

use BuddyBot\Advisor\Health\Check;
use BuddyBot\Advisor\Health\Result;
use BuddyBot\Advisor\Providers\Catalogue;
use BuddyBot\Advisor\Providers\Tiers;
use BuddyBot\Advisor\Storage\Options;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Models the active provider resolves to per tier: warn within 60 days of deprecated_after,
 * fail AI-AIP-008 when past it; skip when no provider is active.
 */
final class Catalogue_Check implements Check {

	/**
	 * Catalogue.
	 *
	 * @var Catalogue
	 */
	private Catalogue $catalogue;

	/**
	 * Clock override (tests).
	 *
	 * @var int|null
	 */
	private ?int $now;

	/**
	 * Constructor.
	 *
	 * @param Catalogue|null $catalogue Catalogue.
	 * @param int|null       $now       Unix time.
	 */
	public function __construct( ?Catalogue $catalogue = null, ?int $now = null ) {
		$this->catalogue = null === $catalogue ? new Catalogue() : $catalogue;
		$this->now       = $now;
	}

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'catalogue';
	}

	/**
	 * Runs (no network, no write).
	 *
	 * @return Result
	 */
	public function run(): Result {
		$s        = get_option( Options::PROVIDER_SETTINGS, array() );
		$provider = is_array( $s ) && isset( $s['active'] ) && is_string( $s['active'] ) ? $s['active'] : '';
		if ( '' === $provider ) {
			return new Result( 'catalogue', 'skip' );
		}
		$mapped = array();
		foreach ( Tiers::ALL as $tier ) {
			$m = $this->catalogue->resolve( $provider, $tier );
			if ( null !== $m ) {
				$mapped[ $m->id ] = true;
			}
		}
		$status = 'ok';
		$models = array();
		foreach ( $this->catalogue->deprecation_warnings( 60, $this->now ) as $w ) {
			if ( $w['provider'] !== $provider || ! isset( $mapped[ $w['id'] ] ) ) {
				continue;
			}
			$models[] = $w;
			$status   = $w['past'] ? 'fail' : ( 'fail' === $status ? 'fail' : 'warn' );
		}
		$code = 'ok' === $status ? '' : 'AI-AIP-008';
		return new Result(
			'catalogue',
			$status,
			$code,
			array(
				'models'  => $models,
				'version' => $this->catalogue->version(),
			)
		);
	}
}
