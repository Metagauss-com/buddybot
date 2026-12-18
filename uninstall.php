<?php
/**
 * BuddyBot uninstall entry point (the only uninstall path; no uninstall hook is registered).
 *
 * PHP 5.6-SAFE FILE (ARC-120). Deletes data only when the delete-data option is set;
 * never touches data of BuddyBot 1.x and never makes an HTTP call (D-067(3), D-076(6)).
 *
 * @package BuddyBot\Advisor
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;
require_once __DIR__ . '/app/Advisor/Uninstaller.php';
\BuddyBot\Advisor\Uninstaller::run();
