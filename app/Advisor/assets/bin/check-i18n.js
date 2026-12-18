/**
 * i18n check (AST, @babel/parser): every gettext call passes the literal text domain as its
 * last argument, and no JSX text node holds unwrapped words.
 */
const fs = require( 'fs' );
const path = require( 'path' );
const parser = require( '@babel/parser' );

const DOMAIN = 'buddybot-ai-custom-ai-assistant-and-chat-agent';
const DOMAIN_ARG = { __: 1, _x: 2, _n: 3, _nx: 4 };
const src = path.resolve( __dirname, '..', 'src' );

function files( dir ) {
	return fs.readdirSync( dir, { withFileTypes: true } ).flatMap( ( e ) => {
		const p = path.join( dir, e.name );
		if ( e.isDirectory() ) {
			return e.name === 'test' ? [] : files( p );
		}
		return /\.jsx?$/.test( e.name ) ? [ p ] : [];
	} );
}

function walk( node, visit ) {
	if ( ! node || typeof node.type !== 'string' ) {
		return;
	}
	visit( node );
	for ( const key of Object.keys( node ) ) {
		if ( key === 'loc' || key === 'start' || key === 'end' ) {
			continue;
		}
		const v = node[ key ];
		if ( Array.isArray( v ) ) {
			v.forEach( ( c ) => walk( c, visit ) );
		} else if ( v && typeof v.type === 'string' ) {
			walk( v, visit );
		}
	}
}

const problems = [];
let calls = 0;
for ( const file of files( src ) ) {
	const rel = path.relative( src, file );
	const ast = parser.parse( fs.readFileSync( file, 'utf8' ), {
		sourceType: 'module',
		plugins: [ 'jsx' ],
	} );
	walk( ast.program, ( n ) => {
		if (
			n.type === 'CallExpression' &&
			n.callee.type === 'Identifier' &&
			n.callee.name in DOMAIN_ARG
		) {
			calls++;
			const arg = n.arguments[ DOMAIN_ARG[ n.callee.name ] ];
			if (
				n.arguments.length !== DOMAIN_ARG[ n.callee.name ] + 1 ||
				! arg ||
				arg.type !== 'StringLiteral' ||
				arg.value !== DOMAIN
			) {
				problems.push(
					`${ rel }:${ n.loc.start.line } ${ n.callee.name }() without the literal domain`
				);
			}
		}
		if ( n.type === 'JSXText' && /[A-Za-z]/.test( n.value ) ) {
			problems.push(
				`${ rel }:${ n.loc.start.line } untranslated JSX text "${ n.value.trim() }"`
			);
		}
	} );
}
if ( problems.length ) {
	console.error( 'check:i18n FAIL\n' + problems.join( '\n' ) );
	process.exitCode = 1;
} else {
	console.log(
		`check:i18n pass: ${ calls } gettext calls, literal domain, no bare JSX text`
	);
}
