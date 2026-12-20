<?php
/**
 * Plugin Name:       BuddyBot AI - SEO Content Automation
 * Plugin URI:        https://getbuddybot.com
 * Description:       AI content suggestions for your WordPress site, using your own AI key. Nothing is applied without an admin's approval.
 * Version:           2.0.0
 * Requires at least: 6.6
 * Requires PHP:      8.2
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
defined( 'BBAI_PLUGIN_FILE' ) || define( 'BBAI_PLUGIN_FILE', __FILE__ );
require_once __DIR__ . '/app/Advisor/Loader.php';
\BuddyBot\Advisor\Loader::register();
