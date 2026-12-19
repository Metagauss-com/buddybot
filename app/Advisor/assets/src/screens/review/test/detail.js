import {
	act,
	configure,
	fireEvent,
	screen,
	waitFor,
	within,
} from '@testing-library/react';
import { axe, toHaveNoViolations } from 'jest-axe';
import { speak } from '@wordpress/a11y';
import Screen from '../Screen';
import { mockRoutes, renderWith } from '../../setup/test/helpers';
import { acceptState } from '../../../store/detail';
import { resetTourLoad } from '../../../shell/useTour';
import { reviewTour } from '../tour';

// D-158: generous async limits so axe and findBy* do not flake under full-suite load.
configure( { asyncUtilTimeout: 10000 } );
jest.setTimeout( 30000 );

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );
expect.extend( toHaveNoViolations );

const BOOT = {
	caps: { manage: true, review: true },
	adminUrl: 'http://localhost/wp-admin/',
};

function resp( body, headers = {} ) {
	return {
		json: () => Promise.resolve( body ),
		headers: { get: ( k ) => ( k in headers ? headers[ k ] : null ) },
	};
}

function row( id, extra = {} ) {
	return {
		id,
		post_id: 10 + id,
		type: 'edit_existing',
		status: 'proposed',
		priority: 50,
		title: `Suggestion ${ id }`,
		created_gmt: '2026-12-18 10:00:00',
		...extra,
	};
}

const OPS = [
	{ op: 'replace_block', new_html: '<p>The slow fox</p>' },
	{ op: 'insert_after', new_html: '<p>New 2024 fact</p>' },
	{ op: 'replace_block', new_html: '<p>x</p>' },
	{ op: 'update_seo_title', new_value: 'Better title' },
];

function item( extra = {} ) {
	return {
		...row( 1 ),
		reasoning: JSON.stringify( {
			why_this_post: 'Clicks fell.',
			what_changes: 'Rewrite intro.',
			expected_benefit: 'May recover clicks.',
			evidence: [],
			risks: 'Tone shift.',
		} ),
		evidence: [ { key: 'E1', text: 'Clicks down 30% in 28 days.' } ],
		payload: { ops: OPS, claims_to_verify: [ { op_index: 1 } ] },
		needs_input: [],
		input_values: null,
		verify: { verdict: 'pass', flags: [] },
		op_decisions: null,
		steps: [],
		...extra,
	};
}

function preview( extra = {} ) {
	return {
		id: 1,
		status: 'proposed',
		ops: [
			{
				op_id: 'op1',
				op: 'replace_block',
				status: 'ok',
				before_markup: '<p>The quick fox</p>',
				after_markup:
					'<p>The slow fox <a href="http://localhost/guide/">guide</a></p>',
				rationale: 'Clearer.',
			},
			{
				op_id: 'op2',
				op: 'insert_after',
				status: 'ok',
				before_markup: '',
				after_markup: '<p>New 2024 fact</p>',
				rationale: '',
			},
			{
				op_id: 'op3',
				op: 'replace_block',
				status: 'conflict',
				before_markup: '<h2>Old</h2>',
				after_markup: '<h2>x</h2>',
				rationale: '',
			},
			{
				op_id: 'op4',
				op: 'update_seo_title',
				status: 'ok',
				before_markup: '',
				after_markup: 'Better title',
				rationale: '',
			},
		],
		after_content: '<p>a</p><p>b</p><p>c</p><p>d</p><p>e</p>',
		accept_blockers: [ 'conflict' ],
		rate_note: 'You applied many changes today.',
		...extra,
	};
}

function routes( { detail = item(), prev = preview(), extra = {} } = {} ) {
	const rows = [ row( 1 ), row( 2 ) ];
	return mockRoutes( {
		'GET /suggestions': resp( rows, { 'X-WP-Total': '2' } ),
		'GET /status': { active_run: null, pending_review: 2 },
		'GET /ui-state': { v: 1 },
		'PUT /ui-state': ( o ) => ( { v: 1, ...o.data } ),
		'GET /suggestions/1': detail,
		'GET /suggestions/2': { ...item(), ...row( 2 ) },
		'GET /suggestions/1/preview': prev,
		'GET /suggestions/2/preview': preview(),
		'PATCH /suggestions/1': ( o ) => ( { ...detail, ...o.data } ),
		...extra,
	} );
}

let reg;
const select = ( name ) => reg.select( name );

async function mount() {
	const r = renderWith( () => <Screen />, BOOT );
	reg = r.registry;
	for ( let i = 0; i < 4; i++ ) {
		await act( async () => {} );
	}
	return r;
}

async function a11y( node ) {
	let res;
	await act( async () => {
		res = await axe( node );
	} );
	return res;
}

const card = ( n ) =>
	screen.getByRole( 'group', { name: new RegExp( `^Change ${ n }:` ) } );

describe( 'suggestion detail', () => {
	beforeEach( () => {
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?page=bbai-review&suggestion=1'
		);
		window.scrollTo = jest.fn();
		window.matchMedia = undefined;
		speak.mockClear();
	} );

	it( 'renders change cards with text diff marks, flags, conflicts and sidebar', async () => {
		routes();
		const { container } = await mount();
		const c1 = card( 1 );
		expect( c1.querySelector( 'del' ).textContent ).toBe(
			'[removed] quick'
		);
		expect( c1.querySelector( 'ins' ).textContent ).toBe( '[added] slow' );
		expect(
			within( c1 ).getByText( 'Why this change: Clearer.' )
		).toBeTruthy();
		// Defaults: passed op accepted, claim op rejected with the flag, conflict disabled.
		expect(
			within( c1 )
				.getByRole( 'button', { name: 'Accept this change' } )
				.getAttribute( 'aria-pressed' )
		).toBe( 'true' );
		const c2 = card( 2 );
		expect(
			within( c2 )
				.getByRole( 'button', { name: 'Reject this change' } )
				.getAttribute( 'aria-pressed' )
		).toBe( 'true' );
		expect(
			within( c2 ).getByText( 'Check this fact before you accept.' )
		).toBeTruthy();
		const c3 = card( 3 );
		expect( c3.getAttribute( 'aria-labelledby' ) ).toBeTruthy();
		expect(
			within( c3 ).getByText( /Change 3: Change heading/ )
		).toBeTruthy();
		expect(
			within( c3 ).getByText(
				'This part of the post changed. This change cannot be applied.'
			)
		).toBeTruthy();
		within( c3 )
			.getAllByRole( 'button', { name: /(Accept|Reject) this change/ } )
			.forEach( ( r ) => expect( r.disabled ).toBe( true ) );
		expect( screen.getByText( '1 unchanged block hidden' ) ).toBeTruthy();
		expect(
			screen.getByText( 'You applied many changes today.' )
		).toBeTruthy();
		// Sidebar.
		const side = container.querySelector( '#bbai-review-sidebar' );
		expect( within( side ).getByText( 'Clicks fell.' ) ).toBeTruthy();
		expect(
			within( side ).getByText( 'Clicks down 30% in 28 days.' )
		).toBeTruthy();
		expect( within( side ).getByText( 'Better title' ) ).toBeTruthy();
		expect(
			within( side )
				.getByRole( 'link', { name: 'guide' } )
				.getAttribute( 'href' )
		).toBe( 'http://localhost/guide/' );
		expect( within( side ).queryByText( 'AI refine' ) ).toBeNull();
		expect(
			container.querySelector( '#bbai-refine' ).childNodes
		).toHaveLength( 0 );
		expect( within( side ).queryByText( /Estimated gain/ ) ).toBeNull();
		expect( document.activeElement.id ).toBe( 'bbai-canvas-title' );
		// DQ-30: focus on load shows no ring (no key pressed yet); the heading stays focusable.
		expect( document.activeElement.classList.contains( 'is-quiet' ) ).toBe(
			true
		);
		expect( await a11y( container ) ).toHaveNoViolations();
	} );

	it( 'stored op_decisions override defaults', async () => {
		routes( {
			detail: item( {
				op_decisions: [
					{ index: 0, decision: 'reject' },
					{ index: 1, decision: 'accept' },
				],
			} ),
		} );
		await mount();
		expect(
			within( card( 1 ) )
				.getByRole( 'button', { name: 'Reject this change' } )
				.getAttribute( 'aria-pressed' )
		).toBe( 'true' );
		expect(
			within( card( 2 ) )
				.getByRole( 'button', { name: 'Accept this change' } )
				.getAttribute( 'aria-pressed' )
		).toBe( 'true' );
	} );

	it( 'toggles PATCH the whole list once after the debounce; Accept all skips conflicts', async () => {
		const calls = routes();
		await mount();
		await act( async () => {
			fireEvent.click(
				within( card( 2 ) ).getByLabelText( 'Accept this change' )
			);
		} );
		await act( async () => {
			fireEvent.click(
				within( card( 1 ) ).getByLabelText( 'Reject this change' )
			);
		} );
		expect( speak ).toHaveBeenCalledWith( 'Change 1 rejected' );
		expect( speak ).toHaveBeenCalledWith( 'Change 2 accepted' );
		// DQ-30: header line counts the changes and the decisions.
		expect( screen.getByText( '4 proposed changes' ) ).toBeTruthy();
		// One op cannot be decided (not counted).
		expect( screen.getByText( '2 accepted, 1 rejected' ) ).toBeTruthy();
		expect(
			screen.getByText(
				'Showing only the blocks BuddyBot wants to change'
			)
		).toBeTruthy();
		const patches = () => calls.filter( ( c ) => c.method === 'PATCH' );
		expect( patches() ).toHaveLength( 0 );
		await waitFor( () => expect( patches() ).toHaveLength( 1 ), {
			timeout: 1500,
		} );
		expect( patches()[ 0 ].data ).toEqual( {
			op_decisions: [
				{ index: 0, decision: 'reject' },
				{ index: 1, decision: 'accept' },
				{ index: 2, decision: 'reject' },
				{ index: 3, decision: 'accept' },
			],
		} );
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Accept all changes' } )
			);
		} );
		await waitFor( () => expect( patches() ).toHaveLength( 2 ), {
			timeout: 1500,
		} );
		expect( patches()[ 1 ].data.op_decisions[ 2 ] ).toEqual( {
			index: 2,
			decision: 'reject',
		} );
		expect( patches()[ 1 ].data.op_decisions[ 0 ].decision ).toBe(
			'accept'
		);
	} );

	it( 'sensitive topic: reviewer field required; read-only without input_values', async () => {
		const sensitive = item( {
			status: 'needs_input',
			payload: {
				ops: OPS.map( ( o, i ) =>
					i === 1 ? { ...o, default_decision: 'reject' } : o
				),
				sensitive_topic: 'health',
			},
			needs_input: [
				{
					id: 'reviewer',
					key: 'reviewer',
					kind: 'reviewer',
					required: true,
					published: false,
					why: 'A person must check it.',
				},
			],
			input_values: null,
		} );
		routes( {
			detail: sensitive,
			prev: {
				reject: {
					code: 'rest_forbidden',
					message: 'no',
					data: { status: 403 },
				},
			},
		} );
		const { container } = await mount();
		expect(
			screen.getByText(
				'You can read this suggestion but cannot edit this post.'
			)
		).toBeTruthy();
		expect(
			screen.getByText(
				'Only someone who can edit this post can answer.'
			)
		).toBeTruthy();
		const field = screen.getByLabelText(
			/Who checked this for accuracy\?/
		);
		expect( field.disabled ).toBe( true );
		expect(
			screen.queryByRole( 'button', { name: 'Save answers' } )
		).toBeNull();
		const state = select( 'bbai' ).getAcceptState( 1 );
		expect( state.enabled ).toBe( false );
		expect( state.reasons.map( ( r ) => r.code ) ).toEqual(
			expect.arrayContaining( [ 'no_edit', 'inputs' ] )
		);
		expect( await a11y( container ) ).toHaveNoViolations();
	} );

	it( 'saves answers explicitly; blocked until the reviewer is saved', async () => {
		const base = item( {
			status: 'needs_input',
			needs_input: [
				{ id: 'reviewer', kind: 'reviewer', required: true, why: '' },
				{ id: 'phone', prompt: 'Phone', required: false, max_len: 20 },
			],
			input_values: {},
		} );
		const calls = routes( {
			detail: base,
			prev: preview( { accept_blockers: [ 'required_inputs' ] } ),
			extra: {
				'PATCH /suggestions/1': ( o ) => ( {
					...base,
					status: 'proposed',
					input_values: o.data.input_values,
				} ),
			},
		} );
		await mount();
		expect( select( 'bbai' ).getAcceptState( 1 ).reasons[ 0 ].text ).toBe(
			'Fill in the required answers on the right first.'
		);
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Save answers' } )
			);
		} );
		expect( screen.getByText( 'This answer is required.' ) ).toBeTruthy();
		expect( calls.some( ( c ) => c.method === 'PATCH' ) ).toBe( false );
		await act( async () => {
			fireEvent.change( screen.getByLabelText( /Who checked/ ), {
				target: { value: 'Dr. A' },
			} );
		} );
		expect( screen.getByText( '0 of 20 characters' ) ).toBeTruthy();
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Save answers' } )
			);
		} );
		const patch = calls.find( ( c ) => c.method === 'PATCH' );
		expect( patch.data ).toEqual( {
			input_values: { reviewer: 'Dr. A', phone: '' },
		} );
		const entry = select( 'bbai' ).getDetail( 1 );
		expect( entry.item.status ).toBe( 'proposed' );
		expect(
			acceptState( {
				...entry,
				preview: { ...entry.preview, accept_blockers: [] },
			} ).reasons.map( ( r ) => r.code )
		).not.toContain( 'inputs' );
	} );

	it( 'stale (409) shows the stale text and a slot; blocked stale', async () => {
		routes( {
			prev: {
				reject: {
					code: 'bbai_stale_suggestion',
					message: 'stale',
					data: { status: 409 },
				},
			},
		} );
		const { container } = await mount();
		expect(
			screen.getByText(
				'This post was edited after the suggestion was made, so the change was not applied.'
			)
		).toBeTruthy();
		expect(
			container.querySelector( '.bbai-review__stale-slot' )
		).toBeTruthy();
		expect( select( 'bbai' ).getAcceptState( 1 ).reasons[ 0 ].code ).toBe(
			'stale'
		);
		expect( await a11y( container ) ).toHaveNoViolations();
	} );

	it( 'partial banner for unsupported ops', async () => {
		const p = preview();
		p.ops[ 3 ] = { ...p.ops[ 3 ], status: 'unsupported' };
		routes( { prev: p } );
		await mount();
		expect(
			screen.getByText(
				'Some changes could not be checked and were left out. The rest are ready.'
			)
		).toBeTruthy();
		expect(
			screen.getByText( 'This change is not supported on this post.' )
		).toBeTruthy();
	} );

	it( 'generating is read-only; failed shows the failed text', async () => {
		routes( { detail: item( { status: 'regenerate_requested' } ) } );
		const { container } = await mount();
		expect(
			screen.getByText( 'Regenerating "Suggestion 1"' )
		).toBeTruthy();
		expect( screen.queryByRole( 'radio' ) ).toBeNull();
		expect( select( 'bbai' ).getAcceptState( 1 ).reasons[ 0 ].code ).toBe(
			'run'
		);
		expect( await a11y( container ) ).toHaveNoViolations();
	} );

	it( 'load error shows Retry', async () => {
		const calls = routes( {
			detail: {
				reject: {
					code: 'bbai_internal',
					message: 'x',
					data: { status: 500 },
				},
			},
		} );
		const { container } = await mount();
		expect(
			screen.getByText( 'We could not load this suggestion.' )
		).toBeTruthy();
		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Retry' } ) );
		} );
		expect(
			calls.filter( ( c ) => c.route === '/suggestions/1' ).length
		).toBe( 2 );
		expect( await a11y( container ) ).toHaveNoViolations();
	} );

	it( 'new post: banner, safe outline and placeholder chips linking to fields', async () => {
		routes( {
			detail: item( {
				type: 'new_post',
				status: 'needs_input',
				payload: {
					post: {
						working_title: 'Guide to tea',
						content_markup:
							'<h2>Intro</h2><p>Call [[NEEDS:phone]] today<script>x()</script></p><img src="https://x.test/a.png" alt="Teapot">',
					},
				},
				needs_input: [
					{ id: 'phone', prompt: 'Phone number', required: true },
				],
				input_values: {},
			} ),
			prev: preview( {
				ops: [],
				accept_blockers: [ 'required_inputs' ],
			} ),
		} );
		const { container } = await mount();
		expect(
			screen.getByText(
				'New draft. This is how it would look in the editor.'
			)
		).toBeTruthy();
		const chip = screen.getByRole( 'link', {
			name: 'Your input needed here.',
		} );
		expect( chip.getAttribute( 'href' ) ).toBe( '#bbai-input-phone' );
		expect( container.querySelector( '#bbai-input-phone' ) ).toBeTruthy();
		await act( async () => {
			fireEvent.click( chip );
		} );
		expect( document.activeElement.id ).toBe( 'bbai-input-phone' );
		expect( screen.getByText( 'Image: Teapot' ) ).toBeTruthy();
		expect(
			container.querySelector(
				'#bbai-review-canvas img, #bbai-review-canvas script'
			)
		).toBeNull();
		expect( await a11y( container ) ).toHaveNoViolations();
	} );

	it( 'at 1100px the sidebar is a bottom sheet: focus moves in, Esc closes', async () => {
		window.matchMedia = ( q ) => ( {
			matches: q === '(max-width: 1100px)',
			addEventListener: () => {},
			removeEventListener: () => {},
		} );
		routes();
		const { container } = await mount();
		expect(
			container.querySelector( '#bbai-review-sidebar' ).childNodes
		).toHaveLength( 0 );
		const btn = screen.getByRole( 'button', { name: 'Details' } );
		expect( btn.getAttribute( 'aria-expanded' ) ).toBe( 'false' );
		await act( async () => {
			fireEvent.click( btn );
		} );
		const sheet = container.querySelector( '#bbai-review-sheet' );
		expect( btn.getAttribute( 'aria-expanded' ) ).toBe( 'true' );
		expect( document.activeElement ).toBe( sheet );
		expect( within( sheet ).getByText( 'Clicks fell.' ) ).toBeTruthy();
		await act( async () => {
			fireEvent.keyDown( sheet, { key: 'Escape' } );
		} );
		expect( container.querySelector( '#bbai-review-sheet' ) ).toBeNull();
		expect( document.activeElement ).toBe( btn );
	} );

	it( 'diff mode toggle saves review.diff_mode', async () => {
		const calls = routes();
		const { container } = await mount();
		expect( container.querySelector( '.bbai-diff.is-side' ) ).toBeTruthy();
		// DQ-36: the switch lives in the canvas header, not the toolbar.
		expect(
			within( container.querySelector( '.bbai-canvas__meta' ) ).getByRole(
				'button',
				{ name: 'Switch to stacked' }
			)
		).toBeTruthy();
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Switch to stacked' } )
			);
		} );
		expect(
			container.querySelector( '.bbai-diff.is-stacked' )
		).toBeTruthy();
		const put = calls.find( ( c ) => c.method === 'PUT' );
		expect( put.data ).toEqual( { review: { diff_mode: 'stacked' } } );
	} );
	it( 'sidebar: pills, reasoning box, metric tiles and a highlighted input card (DQ-34)', async () => {
		routes( {
			detail: item( {
				status: 'needs_input',
				priority: 90,
				evidence: {
					lines: [ 'Clicks down 30% in 28 days.' ],
					metrics: {
						impressions: 4820,
						clicks: 62,
						position: 11.46,
						ctr: 0.0129,
					},
					trend: null,
				},
				needs_input: [
					{
						id: 'zone',
						key: 'zone',
						kind: 'text',
						label: 'Your hardiness zone',
						required: true,
					},
				],
				input_values: {},
				can_edit: true,
			} ),
		} );
		const { container } = await mount();
		const side = container.querySelector( '.bbai-side' );
		const pills = side.querySelector( '.bbai-side__pills' );
		expect( within( pills ).getByText( 'High impact' ) ).toBeTruthy();
		expect( within( pills ).getByText( 'Needs your input' ) ).toBeTruthy();
		expect( side.querySelector( '.bbai-side__why' ) ).toBeTruthy();
		const tiles = side.querySelectorAll( '.bbai-tiles__tile' );
		expect( tiles ).toHaveLength( 4 );
		expect( [ ...tiles ].map( ( t ) => t.textContent ) ).toEqual( [
			'Impressions4,820',
			'Clicks62',
			'Position11.5',
			'CTR1.3%',
		] );
		expect( side.querySelector( '.bbai-side__evidence' ) ).toBeTruthy();
		expect( side.querySelector( '.bbai-side__needs' ) ).toBeTruthy();
		expect( await a11y( side ) ).toHaveNoViolations();
	} );

	it( 'evidence: old rows with null extras show lines only; a null evidence shows no section (d7b-2)', async () => {
		routes( {
			detail: item( {
				evidence: {
					lines: [ { key: 'E1', text: 'Clicks down 30%.' } ],
					metrics: null,
					trend: null,
				},
			} ),
		} );
		const { container } = await mount();
		const side = container.querySelector( '.bbai-side' );
		expect(
			side.querySelectorAll( '.bbai-side__evidence li' )
		).toHaveLength( 1 );
		expect( side.querySelector( '.bbai-tiles' ) ).toBeNull();
		expect( side.querySelector( '.bbai-sparkline' ) ).toBeNull();
	} );

	it( 'evidence: null evidence and partial metrics (null values skipped)', async () => {
		routes( { detail: item( { evidence: null } ) } );
		let view = await mount();
		expect(
			view.container.querySelector( '#bbai-side-evidence' )
		).toBeNull();
		view.unmount();
		routes( {
			detail: item( {
				evidence: {
					lines: [],
					metrics: {
						impressions: 900,
						clicks: null,
						position: 8,
						ctr: null,
					},
					trend: null,
				},
			} ),
		} );
		view = await mount();
		const tiles = view.container.querySelectorAll( '.bbai-tiles__tile' );
		expect( [ ...tiles ].map( ( t ) => t.dataset.metric ) ).toEqual( [
			'impressions',
			'position',
		] );
	} );

	it( 'permalink line under the title from post_permalink; hidden when null (DQ-30)', async () => {
		routes( {
			detail: item( { post_permalink: 'http://localhost/my-post/' } ),
		} );
		let view = await mount();
		const p = view.container.querySelector( '.bbai-canvas__permalink' );
		expect( p.textContent ).toBe( 'http://localhost/my-post/' );
		expect( p.previousElementSibling.id ).toBe( 'bbai-canvas-title' );
		view.unmount();
		routes( { detail: item( { post_permalink: null } ) } );
		view = await mount();
		expect(
			view.container.querySelector( '.bbai-canvas__permalink' )
		).toBeNull();
	} );

	it( 'sidebar without metrics shows no tiles and no impact pill without priority', async () => {
		routes( { detail: item( { priority: 0 } ) } );
		const { container } = await mount();
		const side = container.querySelector( '.bbai-side' );
		expect( side.querySelector( '.bbai-tiles' ) ).toBeNull();
		expect( side.querySelector( '.bbai-impact' ) ).toBeNull();
		expect( side.querySelector( '.bbai-side__needs' ) ).toBeNull();
	} );
} );

describe( 'review tour (WP-19e)', () => {
	beforeEach( () => {
		resetTourLoad();
		window.innerWidth = 1024;
		window.scrollTo = jest.fn();
		window.matchMedia = undefined;
	} );

	it( 'starts once the first suggestion detail loaded; five steps from 09 section 8', async () => {
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?page=bbai-review&suggestion=1'
		);
		expect( reviewTour().steps.map( ( s ) => s.target ) ).toEqual( [
			'queue',
			'canvas',
			'sidebar',
			'decision',
			'shortcuts',
		] );
		routes( { extra: { 'GET /ui-state': { v: 1, tours: {} } } } );
		await mount();
		const dialog = await screen.findByRole( 'dialog', {
			name: 'Suggestion list',
		} );
		expect( dialog.textContent ).toContain( 'Step 1 of 5' );
		expect( dialog.textContent ).toContain( 'what BuddyBot wants' );
		expect( await a11y( dialog ) ).toHaveNoViolations();
	} );

	it( 'does not start when the detail failed to load', async () => {
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?page=bbai-review&suggestion=1'
		);
		routes( {
			extra: {
				'GET /ui-state': { v: 1, tours: {} },
				'GET /suggestions/1': { reject: { message: 'x', code: 'x' } },
			},
		} );
		await mount();
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
	} );
} );
