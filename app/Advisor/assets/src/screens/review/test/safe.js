import { render } from '@testing-library/react';
import {
	renderSafe,
	safeHref,
	safeLinks,
	markupText,
	blockCount,
} from '../safeMarkup';
import { diffWords } from '../wordDiff';

const ADMIN = 'http://localhost/wp-admin/';

function html( markup, opts = {} ) {
	const { container } = render(
		<div>{ renderSafe( markup, { adminUrl: ADMIN, ...opts } ) }</div>
	);
	return container.firstChild;
}

describe( 'safe markup', () => {
	it( 'drops script, style, on* handlers and style attributes', () => {
		const el = html(
			'<p onclick="alert(1)" style="color:red">Hi<script>alert(2)</script><style>p{}</style></p><img src=x onerror="alert(3)">'
		);
		expect( el.querySelector( 'script' ) ).toBeNull();
		expect( el.querySelector( 'style' ) ).toBeNull();
		expect( el.innerHTML ).not.toMatch( /onclick|onerror|style=|alert/ );
		expect( el.querySelector( 'p' ).textContent ).toBe( 'Hi' );
	} );

	it( 'renders images as alt text only, never with a src', () => {
		const el = html(
			'<figure><img src="https://evil.test/x.png" alt="A cat"></figure>'
		);
		expect( el.querySelector( 'img' ) ).toBeNull();
		expect( el.textContent ).toBe( 'Image: A cat' );
		expect( el.innerHTML ).not.toContain( 'evil.test' );
	} );

	it( 'keeps same-site http links only', () => {
		const el = html(
			'<p><a href="javascript:alert(1)">js</a> <a href="https://evil.test/a">far</a> <a href="http://localhost/hello/" target="_blank">near</a> <a href="data:text/html,x">data</a></p>'
		);
		const links = el.querySelectorAll( 'a' );
		expect( links ).toHaveLength( 1 );
		expect( links[ 0 ].getAttribute( 'href' ) ).toBe(
			'http://localhost/hello/'
		);
		expect( links[ 0 ].getAttribute( 'target' ) ).toBeNull();
		expect( el.textContent ).toContain( 'js' );
		expect( el.textContent ).toContain( 'far' );
		expect( safeHref( 'javascript:x', ADMIN ) ).toBe( '' );
		expect(
			safeLinks(
				'<a href="/p/">P</a><a href="https://x.test/">X</a>',
				ADMIN
			)
		).toEqual( [ { href: 'http://localhost/p/', text: 'P' } ] );
	} );

	it( 'unwraps unknown tags and turns placeholders into chips', () => {
		const el = html( '<div><span>Call [[NEEDS:phone]] now</span></div>', {
			placeholder: ( k, key ) => <mark key={ key }>{ k }</mark>,
		} );
		expect( el.querySelector( 'div,span' ) ).toBeNull();
		expect( el.querySelector( 'mark' ).textContent ).toBe( 'phone' );
		expect( el.textContent ).toBe( 'Call phone now' );
	} );

	it( 'extracts text and counts blocks', () => {
		expect( markupText( '<h2>A</h2><p>B <img alt="c"></p>' ) ).toBe(
			'A B Image: c'
		);
		expect( blockCount( '<p>a</p><p>b</p>' ) ).toBe( 2 );
	} );
} );

describe( 'word diff', () => {
	it( 'marks added and removed words', () => {
		expect( diffWords( 'the quick fox', 'the slow fox' ) ).toEqual( [
			{ value: 'the ', kind: 'same' },
			{ value: 'quick', kind: 'removed' },
			{ value: 'slow', kind: 'added' },
			{ value: ' fox', kind: 'same' },
		] );
		expect( diffWords( '', 'new' ) ).toEqual( [
			{ value: 'new', kind: 'added' },
		] );
	} );
} );

describe( 'needs-input validation', () => {
	it( 'checks required, url, number and length', () => {
		const { validate } = require( '../NeedsInput' );
		expect( validate( { required: true }, ' ' ) ).toBe(
			'This answer is required.'
		);
		expect( validate( { type: 'url' }, 'javascript:x' ) ).not.toBe( '' );
		expect( validate( { type: 'url' }, 'https://example.org/a' ) ).toBe(
			''
		);
		expect( validate( { type: 'number' }, '1a' ) ).toBe(
			'Enter a number.'
		);
		expect( validate( { max_len: 2 }, 'abc' ) ).not.toBe( '' );
	} );
} );
