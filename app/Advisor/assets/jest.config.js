/**
 * Jest config: the wp-scripts unit preset, plus transforming the ESM-only `uuid`
 * package that current @wordpress/components pulls in (dev/test only).
 */
const base = require( '@wordpress/scripts/config/jest-unit.config.js' );

module.exports = {
	...base,
	rootDir: __dirname,
	setupFilesAfterEnv: [ '<rootDir>/src/jest-setup.js' ],
	testPathIgnorePatterns: [
		'/node_modules/',
		'<rootDir>/build/',
		'/test/helpers\\.js$',
	],
	transformIgnorePatterns: [ '/node_modules/(?!uuid/)' ],
};
