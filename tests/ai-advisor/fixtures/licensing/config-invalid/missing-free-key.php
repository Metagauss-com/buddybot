<?php
// A limit missing in the free plan itself: error (AC-11-E).
$c = require dirname( __DIR__, 5 ) . '/app/AIAdvisor/Licensing/plans.php';
$c['plans']['free']['limits'] = array();
return array( 'expect' => 'error', 'config' => $c );
