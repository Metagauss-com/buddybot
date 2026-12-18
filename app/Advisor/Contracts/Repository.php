<?php
/**
 * Repository contract.
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Contracts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Data repository contract (SRS 03 section 12). Later work packages type-hint it.
 */
interface Repository {

	/**
	 * Full table name (built only by Schema::table()).
	 *
	 * @return string
	 */
	public function table(): string;

	/**
	 * Row by primary key (post_id for digests), hydrated, or null.
	 *
	 * @param int $id Primary key.
	 * @return array|null
	 */
	public function find( int $id ): ?array;
}
