<?php
/**
 * Optional Download Plugin signal (SRS 04 GOO-078; A-09-13: aggregate only, no per-item hook).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Google;

use BuddyBot\Advisor\Storage\Repository\SnapshotRepository;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\CoreBridge;
use BuddyBot\Advisor\Support\Hasher;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Records the daily reading of the Download Plugin counter when that plugin is present. WP-12 schedules it.
 */
final class Download_Counts {

	/**
	 * Download Plugin presence: present or absent.
	 *
	 * @return string
	 */
	public static function status(): string {
		return CoreBridge::core_present() ? 'present' : 'absent';
	}

	/**
	 * Writes one `wp` row for today; does nothing when Download Plugin is absent.
	 *
	 * @param SnapshotRepository|null $repo Repository.
	 * @return bool
	 */
	public static function record_daily( ?SnapshotRepository $repo = null ): bool {
		if ( ! CoreBridge::core_present() ) {
			return false;
		}
		$today = Clock::today_gmt();
		$repo  = null === $repo ? new SnapshotRepository() : $repo;
		try {
			$repo->upsert_many(
				array(
					array(
						'source'       => 'wp',
						'period_type'  => 'week',
						'period_start' => $today,
						'period_end'   => $today,
						'page_id'      => 0,
						'query_hash'   => Hasher::sha1( '_downloads_total' ),
						'query'        => '',
						'row_kind'     => 'page',
						'extra'        => array(
							'signal' => 'downloads_total',
							'count'  => CoreBridge::free_download_count(),
						),
						'fetched_gmt'  => Clock::now_gmt(),
					),
				)
			);
		} catch ( \Throwable $e ) {
			return false;
		}
		return true;
	}
}
