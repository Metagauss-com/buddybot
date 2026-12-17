<?php
// A limit missing in a paid plan: free value copied, warning.
$c = require dirname( __DIR__, 5 ) . '/app/AIAdvisor/Licensing/plans.php';
unset( $c['plans']['plus']['limits']['suggestions_per_month'] );
return array( 'expect' => 'warning', 'config' => $c, 'check' => array( 'plus', 'suggestions_per_month', 10 ) );
