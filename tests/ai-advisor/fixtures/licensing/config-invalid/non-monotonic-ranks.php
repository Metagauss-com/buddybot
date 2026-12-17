<?php
// Ranks not strictly increasing in order: error.
$c = require dirname( __DIR__, 5 ) . '/app/AIAdvisor/Licensing/plans.php';
$c['plans']['pro']['rank'] = 1;
return array( 'expect' => 'error', 'config' => $c );
