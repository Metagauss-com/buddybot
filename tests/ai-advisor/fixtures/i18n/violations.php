<?php
/**
 * I18nGuard fixture (dev only, never in app/): one call per violation type, plus valid calls.
 */

$dpwap_domain = 'download-plugin';
$dpwap_text   = 'x';

__( 'ok', 'download-plugin' );
_x( 'ok', 'context', 'download-plugin' );
_n( '%d item', '%d items', 2, 'download-plugin' );
__( 'variable domain', $dpwap_domain );
__( 'wrong domain', 'other-plugin' );
esc_html__( 'missing domain' );
__( $dpwap_text, 'download-plugin' );
_nx( 'a', 'b', 1, 'ctx', 'wrong' );
$dpwap_obj->__( 'method call is ignored' );
