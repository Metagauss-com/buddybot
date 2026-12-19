<?php
/**
 * Seeds a few OLD log rows (45 days) on the screenshot site so the "Delete old entries" dialog
 * has something to delete (WP-QA-d7b-2). Dev tool only (tests/ is not shipped). Refuses on any
 * site that is not the shots site. Idempotent: earlier rows with the marker code are replaced.
 *
 * Run: wpshots eval-file tests/visual/seed-old-logs.php
 */
// phpcs:ignoreFile

if ( false === strpos( (string) home_url(), 'buddybot-shots' ) ) {
	WP_CLI::error( 'Refusing: this is not the buddybot-shots site.' );
}
global $wpdb;
$table = $wpdb->prefix . 'bbai_logs';
$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE code = %s", 'QA-OLD-001' ) );
$repo  = new \BuddyBot\Advisor\Storage\Repository\LogRepository();
$when  = gmdate( 'Y-m-d H:i:s', time() - 45 * DAY_IN_SECONDS );
$rows  = array(
	array( 'level' => 200, 'channel' => 'runner', 'message' => 'Run started (old entry for screenshots)' ),
	array( 'level' => 300, 'channel' => 'google', 'message' => 'Search Console answered slowly (old entry)' ),
	array( 'level' => 400, 'channel' => 'provider', 'message' => 'Provider refused the request (old entry)' ),
	array( 'level' => 200, 'channel' => 'runner', 'message' => 'Run finished (old entry)' ),
);
foreach ( $rows as $row ) {
	$repo->insert( $row + array( 'code' => 'QA-OLD-001', 'created_gmt' => $when ) );
}
WP_CLI::success( count( $rows ) . ' old log rows seeded (45 days old).' );
