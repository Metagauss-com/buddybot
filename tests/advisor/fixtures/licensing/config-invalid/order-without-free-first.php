<?php
// The order does not start with free: error.
$c = require dirname( __DIR__, 5 ) . '/app/Advisor/Licensing/plans.php';
$c['order'] = array( 'plus', 'free', 'pro', 'agency' );
return array( 'expect' => 'error', 'config' => $c );
