<?php
/**
 * Concurrency helper for JobClaimTest (dev only): claims jobs of one run with the exact
 * DAT-125 SQL over its own mysqli connection until none is left; prints claimed ids, one per line.
 * Env: DPWAP_DB_HOST, DPWAP_DB_USER, DPWAP_DB_PASS, DPWAP_DB_NAME, DPWAP_TABLE, DPWAP_RUN.
 */
$h  = getenv( 'DPWAP_DB_HOST' );
$port = null;
if ( false !== strpos( $h, ':' ) ) {
	list( $h, $port ) = explode( ':', $h, 2 );
}
$db = new mysqli( $h, getenv( 'DPWAP_DB_USER' ), getenv( 'DPWAP_DB_PASS' ), getenv( 'DPWAP_DB_NAME' ), $port ? (int) $port : 3306 );
$t  = preg_replace( '/[^A-Za-z0-9_]/', '', getenv( 'DPWAP_TABLE' ) );
$run = (int) getenv( 'DPWAP_RUN' );
$misses = 0;
while ( $misses < 3 ) {
	$token = bin2hex( random_bytes( 16 ) );
	$now   = gmdate( 'Y-m-d H:i:s' );
	$until = gmdate( 'Y-m-d H:i:s', time() + 60 );
	$st    = $db->prepare( "UPDATE {$t} SET status = 'leased', lease_token = ?, lease_expires_gmt = ?, attempts = attempts + 1, started_gmt = IFNULL(started_gmt, ?) WHERE status IN ('pending','retry_wait') AND (next_attempt_gmt IS NULL OR next_attempt_gmt <= ?) AND run_id = ? ORDER BY priority DESC, id ASC LIMIT 1" );
	$st->bind_param( 'ssssi', $token, $until, $now, $now, $run );
	$st->execute();
	if ( 1 !== $st->affected_rows ) {
		++$misses;
		continue;
	}
	$q = $db->prepare( "SELECT id FROM {$t} WHERE lease_token = ?" );
	$q->bind_param( 's', $token );
	$q->execute();
	$q->bind_result( $id );
	while ( $q->fetch() ) {
		echo $id, "\n";
	}
	$q->close();
}
