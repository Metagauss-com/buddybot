/**
 * Small word-level diff (WP-19b): longest common subsequence over word and space tokens.
 * Chosen over bundling jsdiff to keep the review entry small (no third-party code).
 * Above MAX_CELLS the texts are shown as one removed and one added part.
 */

const MAX_CELLS = 1500000;

/**
 * Splits text into word and whitespace tokens.
 *
 * @param {string} text Text.
 * @return {string[]} Tokens.
 */
export function tokens( text ) {
	return String( text || '' )
		.split( /(\s+)/ )
		.filter( ( t ) => t !== '' );
}

/**
 * Pushes a part, merging with the previous part of the same kind.
 *
 * @param {Array}  out   Parts.
 * @param {string} value Text.
 * @param {string} kind  'same' | 'added' | 'removed'.
 */
function push( out, value, kind ) {
	const last = out[ out.length - 1 ];
	if ( last && last.kind === kind ) {
		last.value += value;
	} else {
		out.push( { value, kind } );
	}
}

/**
 * Word diff of two texts.
 *
 * @param {string} before Old text.
 * @param {string} after  New text.
 * @return {Array<{value:string,kind:string}>} Parts in reading order; kind same|added|removed.
 */
export function diffWords( before, after ) {
	const a = tokens( before );
	const b = tokens( after );
	const out = [];
	if ( ( a.length + 1 ) * ( b.length + 1 ) > MAX_CELLS ) {
		if ( a.length ) {
			push( out, a.join( '' ), 'removed' );
		}
		if ( b.length ) {
			push( out, b.join( '' ), 'added' );
		}
		return out;
	}
	const w = b.length + 1;
	const table = new Uint32Array( ( a.length + 1 ) * w );
	for ( let i = a.length - 1; i >= 0; i-- ) {
		for ( let j = b.length - 1; j >= 0; j-- ) {
			table[ i * w + j ] =
				a[ i ] === b[ j ]
					? table[ ( i + 1 ) * w + j + 1 ] + 1
					: Math.max(
							table[ ( i + 1 ) * w + j ],
							table[ i * w + j + 1 ]
						);
		}
	}
	let i = 0;
	let j = 0;
	while ( i < a.length && j < b.length ) {
		if ( a[ i ] === b[ j ] ) {
			push( out, a[ i ], 'same' );
			i++;
			j++;
		} else if ( table[ ( i + 1 ) * w + j ] >= table[ i * w + j + 1 ] ) {
			push( out, a[ i ], 'removed' );
			i++;
		} else {
			push( out, b[ j ], 'added' );
			j++;
		}
	}
	for ( ; i < a.length; i++ ) {
		push( out, a[ i ], 'removed' );
	}
	for ( ; j < b.length; j++ ) {
		push( out, b[ j ], 'added' );
	}
	return out;
}
