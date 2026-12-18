/**
 * Gzip size budget per screen entry (UIX-029, per-entry budgets; fail above budget + 10%).
 */
const fs = require( 'fs' );
const path = require( 'path' );
const zlib = require( 'zlib' );

const KB = 1024;
const JS_BUDGET = {
	setup: 60,
	overview: 60,
	settings: 60,
	logs: 120,
	review: 60,
};
const CSS_BUDGET = 15;
const build = path.resolve( __dirname, '..', 'build' );

function gz( file ) {
	return fs.existsSync( file )
		? zlib.gzipSync( fs.readFileSync( file ), { level: 9 } ).length
		: 0;
}

let fail = false;
const rows = [];
for ( const [ name, budget ] of Object.entries( JS_BUDGET ) ) {
	const js = gz( path.join( build, name + '.js' ) );
	const css = gz( path.join( build, name + '.css' ) );
	if ( ! fs.existsSync( path.join( build, name + '.js' ) ) ) {
		fail = true;
		rows.push( `${ name }\tmissing` );
		continue;
	}
	const jsOk = js <= budget * KB * 1.1;
	const cssOk = css <= CSS_BUDGET * KB * 1.1;
	fail = fail || ! jsOk || ! cssOk;
	rows.push(
		`${ name.padEnd( 9 ) } js ${ ( js / KB ).toFixed( 1 ).padStart( 6 ) } KB / ${ budget } KB ${ jsOk ? 'ok' : 'OVER' }   css ${ ( css / KB ).toFixed( 1 ).padStart( 5 ) } KB / ${ CSS_BUDGET } KB ${ cssOk ? 'ok' : 'OVER' }`
	);
}
console.log(
	'entry     gzip sizes (core handles excluded)\n' + rows.join( '\n' )
);
if ( fail ) {
	console.error( 'check:size FAIL' );
	process.exitCode = 1;
}
