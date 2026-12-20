<?php
/**
 * Free-zip scan engine (dev only, not shipped; WP-20b, LIC-038, TST-081/082).
 *
 * php bin/lib/scan-free.php <dir> [<repo-root>]
 *
 * Exit 0 only when the tree is clean. Prints `file:line: reason` for every finding.
 * Checks (the vendored Freemius SDK folder is skipped: Freemius ships it in both zips):
 *   a) any file name or content containing the premium suffix or the @fs_premium_only tag;
 *   b) any premium class name (taken from the premium files of the repo, plus the fixed list below);
 *   c) the upsell words outside the allow-list;
 *   d) a secret key prefix, `api_token`, a Freemius secret key marker or a plan id;
 *   f) quota wording and plan-cap keys (owner decision F-01, WordPress.org Guideline 5): a numeric cap per month or
 *      week, a minimum run interval, the old plan-limit keys, or the words "quota" and "plan allowance";
 *   e) the plugin update API (WP-20d): `pre_set_site_transient_update_plugins`, `pre_set_transient_update_plugins`,
 *      `site_transient_update_plugins`, `plugins_api`, `class-fs-plugin-updater` and a class named `*_Plugin_Updater` (Plugin Check pattern), anywhere in the tree INCLUDING the
 *      vendored SDK, outside an explicit allow-list. WordPress.org forbids plugin updaters.
 */

if ( 'cli' !== PHP_SAPI || $argc < 2 || ! is_dir( $argv[1] ) ) {
	fwrite( STDERR, "Usage: php scan-free.php <dir> [<repo-root>]\n" );
	exit( 2 );
}

$tree = rtrim( realpath( $argv[1] ), '/' );
$repo = isset( $argv[2] ) ? rtrim( $argv[2], '/' ) : dirname( __DIR__, 2 );

// b) fixed list plus every class declared in a premium file of the repo.
$classes = array( 'Multi_Provider_Router', 'Content_Decay', 'Cannibalisation', 'Yoy', 'Webhook_Notifier', 'Client_Digest', 'Premium_Loader' );
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $repo . '/app', FilesystemIterator::SKIP_DOTS ) ) as $f ) {
	if ( $f->isFile() && false !== strpos( $f->getFilename(), '__premium_only' ) && preg_match_all( '/^\s*(?:final\s+|abstract\s+)?class\s+([A-Za-z0-9_]+)/m', (string) file_get_contents( $f->getPathname() ), $m ) ) {
		$classes = array_merge( $classes, $m[1] );
	}
}
$classes = array_values( array_unique( $classes ) );

// c) words. Allow-list: file (relative to the tree) => regex a matching line must satisfy.
// Only these lines may carry the words: none of them is an upgrade prompt.
$words = '/upgrade to unlock|upgrade now|go pro|unlock/i';
$allow = array(
	// A banned-phrase list for generated text ("unlock the power").
	'app/Advisor/Pipeline/Data/banned-phrases.php'            => '/unlock the power/i',
	// Setup checklist: steps unlock once Google and an AI service are connected (not a plan prompt).
	'app/Advisor/assets/src/screens/setup/Checklist.js'       => '/unlock once Google and an AI service are connected/i',
	'app/Advisor/assets/build/setup.js'                       => '/unlock once Google and an AI service are connected/i',
	'app/Advisor/assets/build/overview.js'                    => '/unlock once Google and an AI service are connected/i',
	// WP-20c: add the Plans section, plan meter and S10 string table files here (path => line regex).
);
// Test titles inside the assets source (not part of any screen).
$allow_dirs = array( 'app/Advisor/assets/src/screens/setup/test/' );

// d) secrets and plan ids.
$secrets = '/\bsk_[A-Za-z0-9_]{8,}|api_token|\bsecret_key\b|\b(?:86342|86347|86349|86351)\b/';

// f) quota wording. No plan limits how much or how often BuddyBot works (F-01).
$quota_re = '/\b(?:suggestions|new_posts|runs)_(?:per_month|per_week\w*|min_interval\w*)|\bscheduled_min_interval|\bproviders_connected\b|\bgoogle_properties\b|\bemail_digest_min_interval|\bregenerate_per_suggestion\b|\bweek_pace\b|(?<!->)\bquota\b|\bplan\W?s (?:limit|allowance)|\bplan (?:limits?|allowances?)\b|\b(?:suggestions|posts|runs) (?:a|per) (?:month|week)\b/i';

// e) update API. Allow-list: file => line regex. Every entry is a read of data or a file load, never a hook on update checks.
$update_re    = '/\b(?:pre_set_site_transient_update_plugins|pre_set_transient_update_plugins|site_transient_update_plugins|plugins_api|class-fs-plugin-updater)\b|\bclass\s+[A-Za-z_]+_Plugin_Updater\b/';
$update_allow = array(
	// Loads the no-op updater class of the free build (bin/lib/strip-updater.php).
	'app/Advisor/Licensing/freemius/require.php'              => '/require_once WP_FS__DIR_INCLUDES \. \'\/class-fs-plugin-updater\.php\';/',
	// Localhost-only icon lookup (a plain read of wordpress.org plugin data) and a local variable named like the function; no hook.
	'app/Advisor/Licensing/freemius/includes/class-freemius.php' => '/function_exists\( \'plugins_api\' \)|= plugins_api\( \'plugin_information\'|\$plugins_api\b/',
	// Translation source comments naming the (stubbed) updater file.
	'app/Advisor/Licensing/freemius/languages/freemius.pot'   => '/^#: /',
);

$skip_dir = '/Licensing/freemius/';
$found    = 0;
$files    = 0;
$report   = static function ( $file, $line, $why ) use ( &$found ) {
	++$found;
	echo $file . ':' . $line . ': ' . $why . "\n";
};

foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $tree, FilesystemIterator::SKIP_DOTS ) ) as $f ) {
	if ( ! $f->isFile() ) {
		continue;
	}
	$rel = substr( $f->getPathname(), strlen( $tree ) + 1 );
	if ( false !== strpos( '/' . $rel, '/node_modules/' ) ) {
		continue;
	}
	++$files;
	$in_sdk = false !== strpos( '/' . $rel, $skip_dir );
	if ( false !== strpos( $rel, '__premium_only' ) ) {
		$report( $rel, 0, 'premium file name in the free tree' );
	}
	$ext = strtolower( $f->getExtension() );
	if ( in_array( $ext, array( 'png', 'jpg', 'jpeg', 'gif', 'webp', 'ico', 'woff', 'woff2', 'ttf', 'eot', 'mo', 'zip', 'gz', 'phar' ), true ) ) {
		continue;
	}
	$lines = preg_split( '/\r\n|\n|\r/', (string) file_get_contents( $f->getPathname() ) );
	$ok_re = $allow[ $rel ] ?? null;
	$in_ok = false;
	foreach ( $allow_dirs as $d ) {
		$in_ok = $in_ok || 0 === strpos( $rel, $d );
	}
	foreach ( $lines as $n => $line ) {
		$ln = $n + 1;
		if ( preg_match( $update_re, $line, $um ) && ! ( isset( $update_allow[ $rel ] ) && preg_match( $update_allow[ $rel ], $line ) ) ) {
			$report( $rel, $ln, 'plugin update API "' . $um[0] . '" outside the allow-list (wordpress.org forbids updaters)' );
		}
		if ( $in_sdk ) {
			continue;
		}
		if ( preg_match( $quota_re, $line, $qm ) ) {
			$report( $rel, $ln, 'quota wording "' . $qm[0] . '" (no plan caps, F-01)' );
		}
		if ( false !== strpos( $line, '__premium_only' ) || false !== strpos( $line, '@fs_premium_only' ) ) {
			$report( $rel, $ln, 'premium marker' );
		}
		foreach ( $classes as $c ) {
			if ( preg_match( '/\b' . preg_quote( $c, '/' ) . '\b/', $line ) ) {
				$report( $rel, $ln, 'premium class name ' . $c );
			}
		}
		if ( preg_match_all( $words, $line, $m ) ) {
			if ( $in_ok || ( null !== $ok_re && preg_match( $ok_re, $line ) ) ) {
				continue;
			}
			$report( $rel, $ln, 'upsell word "' . $m[0][0] . '" outside the allow-list' );
		}
		if ( preg_match( $secrets, $line, $m ) ) {
			$report( $rel, $ln, 'secret or plan id pattern "' . $m[0] . '"' );
		}
	}
}

echo 'scan-free: ' . $files . ' file(s) scanned, ' . $found . " finding(s)\n";
exit( 0 === $found ? 0 : 1 );
