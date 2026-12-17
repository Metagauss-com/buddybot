<?php
// Values over bounds are clamped with a warning (LIC-080/081).
$c = require dirname( __DIR__, 5 ) . '/app/AIAdvisor/Licensing/plans.php';
$c['plans']['agency']['limits']['new_posts_per_run'] = 40;
return array( 'expect' => 'warning', 'config' => $c, 'check' => array( 'agency', 'new_posts_per_run', 10 ) );
