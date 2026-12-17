<?php
// A plan named in order but absent: error.
$c = require dirname( __DIR__, 5 ) . '/app/AIAdvisor/Licensing/plans.php';
unset( $c['plans']['agency'] );
return array( 'expect' => 'error', 'config' => $c );
