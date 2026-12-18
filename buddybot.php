<?php
/**
 * Plugin Name:       BuddyBot AI - Custom AI Assistant and Chat Agent
 * Plugin URI:        https://getbuddybot.com
 * Description:       AI content suggestions for your WordPress site, using the AI provider you choose.
 * Version:           2.0.0
 * Requires at least: 6.6
 * Requires PHP:      7.4
 * Author:            BuddyBot
 * Author URI:        https://profiles.wordpress.org/buddybot/
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       buddybot-ai-custom-ai-assistant-and-chat-agent
 *
 * PHP 5.6-SAFE FILE (ARC-120): sites below the minimum versions must reach the gate notice, not a parse error.
 *
 * @package BuddyBot\Advisor
 */

defined( 'ABSPATH' ) || exit;
defined( 'DPWAP_AI_PLUGIN_FILE' ) || define( 'DPWAP_AI_PLUGIN_FILE', __FILE__ );
require_once __DIR__ . '/app/Advisor/Loader.php';
\BuddyBot\Advisor\Loader::register();
