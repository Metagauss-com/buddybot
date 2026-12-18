/**
 * Rebuilds into a temp dir and compares it with the committed build/ byte for byte.
 */
const fs = require( 'fs' );
const os = require( 'os' );
const path = require( 'path' );
const { execFileSync } = require( 'child_process' );

const root = path.resolve( __dirname, '..' );
const committed = path.join( root, 'build' );
const tmp = fs.mkdtempSync( path.join( os.tmpdir(), 'bbai-build-' ) );

function list( dir ) {
	return fs.existsSync( dir ) ? fs.readdirSync( dir ).sort() : [];
}

try {
	execFileSync(
		process.execPath,
		[
			path.join(
				root,
				'node_modules/@wordpress/scripts/bin/wp-scripts.js'
			),
			'build',
		],
		{
			cwd: root,
			env: { ...process.env, BBAI_BUILD_DIR: tmp },
			stdio: 'pipe',
		}
	);
	const a = list( committed );
	const b = list( tmp );
	const problems = [];
	if ( a.join( '|' ) !== b.join( '|' ) ) {
		problems.push( `file list differs: committed [${ a }] fresh [${ b }]` );
	}
	for ( const f of b ) {
		const ca = path.join( committed, f );
		if (
			fs.existsSync( ca ) &&
			! fs
				.readFileSync( ca )
				.equals( fs.readFileSync( path.join( tmp, f ) ) )
		) {
			problems.push( `content differs: ${ f }` );
		}
	}
	if ( problems.length ) {
		console.error(
			'build:check FAIL (run npm run build and commit build/)\n' +
				problems.join( '\n' )
		);
		process.exitCode = 1;
	} else {
		console.log( `build:check pass: ${ b.length } files identical` );
	}
} finally {
	fs.rmSync( tmp, { recursive: true, force: true } );
}
