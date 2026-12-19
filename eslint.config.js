/**
 * ESLint for the scripts in assets/: `npm run lint:js`. Starts from the wp-scripts
 * defaults; every change below says why.
 */
const defaults = require( '@wordpress/scripts/config/eslint.config.cjs' );

module.exports = [
	...defaults,
	{
		ignores: [
			'dist/**',
			'**/*.min.js',
		],
	},
	{
		rules: {
			// The code is formatted by hand in the WordPress style, not by Prettier.
			'prettier/prettier': 'off',
			// A component documents its props object once; a @param line per prop would repeat the code.
			'jsdoc/require-param': [ 'error', { checkDestructured: false } ],
			'jsdoc/check-param-names': [ 'error', { checkDestructured: false } ],
		},
	},
];
