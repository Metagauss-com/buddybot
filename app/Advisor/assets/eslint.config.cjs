/**
 * ESLint flat config (ESLint 9 via wp-scripts 35): the wp-scripts default
 * (@wordpress/eslint-plugin recommended, includes jsx-a11y) plus Node globals for tooling.
 */
const globals = require( 'globals' );
const base = require( '@wordpress/scripts/config/eslint.config.cjs' );

module.exports = [
	...base,
	{
		files: [
			'bin/**/*.js',
			'webpack.config.js',
			'eslint.config.cjs',
			'jest.config.js',
		],
		languageOptions: { globals: { ...globals.node } },
		rules: { 'no-console': 'off' },
	},
];
