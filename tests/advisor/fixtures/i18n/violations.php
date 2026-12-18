<?php
/**
 * I18nGuard fixture (dev only, never in app/): one call per violation type, plus valid calls.
 */

$bbai_domain = 'buddybot-ai-custom-ai-assistant-and-chat-agent';
$bbai_text   = 'x';

__( 'ok', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
_x( 'ok', 'context', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
_n( '%d item', '%d items', 2, 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
__( 'variable domain', $bbai_domain );
__( 'wrong domain', 'other-plugin' );
esc_html__( 'missing domain' );
__( $bbai_text, 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
_nx( 'a', 'b', 1, 'ctx', 'wrong' );
__( 'old Download Plugin domain', 'download-plugin' );
$bbai_obj->__( 'method call is ignored' );
