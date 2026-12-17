<?php
// A non-numeric limit: free value used, warning.
$c = require dirname( __DIR__, 5 ) . '/app/AIAdvisor/Licensing/plans.php';
$c['plans']['pro']['limits']['suggestions_per_run'] = 'lots';
return array( 'expect' => 'warning', 'config' => $c, 'check' => array( 'pro', 'suggestions_per_run', 3 ) );
