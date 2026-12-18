/**
 * BuddyBot admin build: one entry per screen (WP-18a, A-18a-3).
 */
const path = require( 'path' );
const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );

const SCREENS = [ 'setup', 'overview', 'settings', 'logs', 'review' ];

module.exports = {
	...defaultConfig,
	entry: Object.fromEntries(
		SCREENS.map( ( name ) => [
			name,
			path.resolve( __dirname, 'src/screens', name, 'index.js' ),
		] )
	),
	output: {
		...defaultConfig.output,
		path: process.env.BBAI_BUILD_DIR || path.resolve( __dirname, 'build' ),
	},
	performance: { hints: false },
};
