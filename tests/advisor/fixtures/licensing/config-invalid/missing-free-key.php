<?php
// The free plan itself is absent: error (AC-11-E).
$c = require dirname( __DIR__, 5 ) . '/app/Advisor/Licensing/plans.php';
unset( $c['plans']['free'] );
return array( 'expect' => 'error', 'config' => $c );
