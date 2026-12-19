/**
 * WP-19c decisions: apply, discard (idea, permanent), regenerate, manual tasks, undo, run guard,
 * shortcuts, D-132 can_edit. apiFetch mocked; jest-axe on states and dialogs.
 */
import {
	act,
	configure,
	fireEvent,
	screen,
	within,
} from '@testing-library/react';
import { axe, toHaveNoViolations } from 'jest-axe';
import { speak } from '@wordpress/a11y';
import { store as noticesStore } from '@wordpress/notices';
import Screen from '../Screen';
import { mockRoutes, renderWith } from '../../setup/test/helpers';
import { cleanNote } from '../decisions';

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
		run_id: 3,
		type: 'edit_existing',
		status: 'proposed',
		priority: 50,
		title: `Suggestion ${ id }`,
		created_gmt: '2026-12-18 10:00:00',
		...extra,
	};
}

function item( extra = {} ) {
	return {
		...row( 1 ),
		reasoning: null,
		evidence: [],
		payload: {
			ops: [
				{ op: 'replace_block', new_html: '<p>The slow fox</p>' },
				{ op: 'update_seo_title', new_value: 'Better title' },
			],
		},
		needs_input: [],
		input_values: null,
		verify: { verdict: 'pass', flags: [] },
		op_decisions: null,
		steps: [],
		base_hash: 'h1',
		can_undo: { ok: false, code: 'invalid_transition' },
		can_edit: true,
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
				after_markup: '<p>The slow fox</p>',
				rationale: '',
			},
			{
				op_id: 'op2',
				op: 'update_seo_title',
				status: 'ok',
				before_markup: '',
				after_markup: 'Better title',
				rationale: '',
			},
		],
		after_content: '<p>The slow fox</p>',
		accept_blockers: [],
		rate_note: null,
		can_edit: true,
		...extra,
	};
}

const APPLIED = {
	status: 'applied',
	post_id: 11,
	revision_id: 55,
	pre_apply_revision_id: 54,
	ops_applied: 2,
	edit_link: 'http://localhost/wp-admin/post.php?post=11&action=edit',
	revisions_link: 'http://localhost/wp-admin/revision.php?revision=55',
	undo_hint: 'You can undo this change for 30 days.',
	warnings: [],
	cache_note: null,
	new_post: null,
};

function routes( {
	detail = item(),
	prev = preview(),
	status = { active_run: null, pending_review: 2 },
	extra = {},
} = {} ) {
	const rows = [ row( 1 ), row( 2 ) ];
	return mockRoutes( {
		'GET /suggestions': resp( rows, { 'X-WP-Total': '2' } ),
		'GET /status': status,
		'GET /ui-state': { v: 1 },
		'PUT /ui-state': ( o ) => ( { v: 1, ...o.data } ),
		'GET /suggestions/1': detail,
		'GET /suggestions/2': item( row( 2 ) ),
		'GET /suggestions/1/preview': prev,
		'GET /suggestions/2/preview': preview( { id: 2 } ),
		'PATCH /suggestions/1': ( o ) => ( { ...detail, ...o.data } ),
		...extra,
	} );
}

let reg;

/*
 * Focusing a core Button with a label starts the 700 ms tooltip timer (TOOLTIP_DELAY); under
 * load the test outlives it and the tooltip update lands outside act (D-158 flake). Focus inside
 * act, then let the timer fire inside act.
 */
async function focusAndSettle( el ) {
	await act( async () => {
		el.focus();
	} );
}
async function settleTooltips() {
	await act( async () => {
		await new Promise( ( r ) => setTimeout( r, 800 ) );
	} );
}

async function flush( n = 4 ) {
	for ( let i = 0; i < n; i++ ) {
		await act( async () => {} );
	}
}

async function mount() {
	const r = renderWith( () => <Screen />, BOOT );
	reg = r.registry;
	await flush();
	return r;
}

async function a11y( node ) {
	let res;
	await act( async () => {
		res = await axe( node );
	} );
	return res;
}

const primary = () => document.querySelector( '.bbai-decision__primary' );
const posts = ( calls, route ) =>
	calls.filter( ( c ) => c.method === 'POST' && c.route === route );
const toasts = () =>
	reg
		.select( noticesStore )
		.getNotices()
		.map( ( n ) => n.content );
const press = async ( key, target = document.body ) => {
	await act( async () => {
		fireEvent.keyDown( target, { key } );
	} );
};
async function openMenu() {
	await act( async () => {
		fireEvent.click( screen.getByRole( 'button', { name: 'Discard' } ) );
	} );
}

describe( 'review decisions', () => {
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
	afterEach( () => {
		jest.useRealTimers();
	} );

	it( 'disabled Accept prints each reason, keeps focus order and ignores a', async () => {
		const calls = routes( {
			prev: preview( { accept_blockers: [ 'conflict', 'post_locked' ] } ),
		} );
		const { container } = await mount();
		const btn = primary();
		expect( btn.textContent ).toBe( 'Apply selected changes' );
		expect( btn.getAttribute( 'aria-disabled' ) ).toBe( 'true' );
		expect( btn.disabled ).toBe( false );
		const reason = document.getElementById(
			btn.getAttribute( 'aria-describedby' )
		);
		expect( reason.textContent ).toContain(
			'Part of this post changed, so some changes cannot be applied.'
		);
		expect( reason.textContent ).toContain(
			'Someone else is editing this post right now.'
		);
		await press( 'a' );
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
		fireEvent.click( btn );
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
		expect( posts( calls, '/suggestions/1/apply' ) ).toHaveLength( 0 );
		expect( container.querySelectorAll( '.is-primary' ) ).toHaveLength( 1 );
		expect( await a11y( container ) ).toHaveNoViolations();
	} );

	it( 'applies once on double click with base_hash, op ids and inputs; toasts and moves on', async () => {
		const calls = routes( {
			detail: item( { input_values: { n1: '12' } } ),
			prev: preview( {
				rate_note: 'You have applied many AI changes today.',
			} ),
			extra: {
				'POST /suggestions/1/apply': {
					...APPLIED,
					cache_note: 'cache',
					warnings: [ 'Check the excerpt.' ],
				},
			},
		} );
		const { container } = await mount();
		await press( 'a' );
		const dialog = screen.getByRole( 'dialog' );
		expect(
			within( dialog ).getByText( 'Apply 2 changes to "Suggestion 1"?' )
		).toBeTruthy();
		expect(
			within( dialog ).getByText(
				'You have applied many AI changes today.'
			)
		).toBeTruthy();
		expect(
			await a11y( container.ownerDocument.body )
		).toHaveNoViolations();
		const go = within( dialog ).getByRole( 'button', {
			name: 'Apply changes',
		} );
		await act( async () => {
			fireEvent.click( go );
			fireEvent.click( go );
		} );
		await flush();
		const sent = posts( calls, '/suggestions/1/apply' );
		expect( sent ).toHaveLength( 1 );
		expect( sent[ 0 ].data ).toEqual( {
			base_hash: 'h1',
			accept_ops: [ 'op1', 'op2' ],
			input_values: { n1: '12' },
		} );
		const t = toasts();
		expect( t ).toContain(
			'Applied to your site. A revision was saved so you can go back. You can undo this change for 30 days.'
		);
		expect( t ).toContain(
			'If your site uses a page cache or CDN, visitors may see the old version for a while.'
		);
		expect( t ).toContain( 'Check the excerpt.' );
		const n = reg
			.select( noticesStore )
			.getNotices()
			.find( ( x ) => x.content.startsWith( 'Applied' ) );
		expect( n.actions[ 0 ] ).toEqual( {
			label: 'See revisions',
			url: 'http://localhost/wp-admin/revision.php?revision=55',
		} );
		expect( speak ).toHaveBeenCalledWith( 'Applied to your site' );
		await flush();
		expect( document.activeElement.textContent ).toBe( 'Suggestion 2' );
	} );

	it( 'no cache toast when the server sends none; new post toast links the draft', async () => {
		routes( {
			detail: item( { type: 'new_post', post_id: 0, payload: {} } ),
			prev: preview( { ops: [] } ),
			extra: {
				'POST /suggestions/1/apply': {
					...APPLIED,
					new_post: {
						post_id: 90,
						edit_url:
							'http://localhost/wp-admin/post.php?post=90&action=edit',
					},
				},
			},
		} );
		await mount();
		expect( primary().textContent ).toBe( 'Accept and create draft' );
		fireEvent.click( primary() );
		const dialog = screen.getByRole( 'dialog' );
		expect(
			within( dialog ).getByText( 'Create a draft from this suggestion?' )
		).toBeTruthy();
		await act( async () => {
			fireEvent.click(
				within( dialog ).getByRole( 'button', { name: 'Create draft' } )
			);
		} );
		await flush();
		const notices = reg.select( noticesStore ).getNotices();
		const draft = notices.find(
			( x ) =>
				x.content === 'Draft created. Open it to finish and publish.'
		);
		expect( draft.actions[ 0 ].label ).toBe( 'Open the draft' );
		expect( draft.actions[ 0 ].url ).toBe(
			'http://localhost/wp-admin/post.php?post=90&action=edit'
		);
		expect( notices.some( ( x ) => /page cache/.test( x.content ) ) ).toBe(
			false
		);
	} );

	it( 'stale 409 shows the stale text and a Regenerate button; nothing applied', async () => {
		let stale = false;
		routes( {
			extra: {
				'POST /suggestions/1/apply': () => {
					stale = true;
					return {
						reject: {
							code: 'bbai_stale_suggestion',
							message: 'x',
							data: { status: 409 },
						},
					};
				},
				'GET /suggestions/1/preview': () =>
					stale
						? {
								reject: {
									code: 'bbai_stale_suggestion',
									message: 'x',
									data: { status: 409 },
								},
							}
						: preview(),
			},
		} );
		await mount();
		fireEvent.click( primary() );
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Apply changes' } )
			);
		} );
		await flush();
		expect( toasts() ).toContain(
			'This post was edited after the suggestion was made, so the change was not applied.'
		);
		const slot = document.querySelector( '.bbai-review__stale-slot' );
		const regen = within( slot ).getByRole( 'button', {
			name: 'Regenerate',
		} );
		await act( async () => {
			fireEvent.click( regen );
		} );
		expect(
			screen.getByRole( 'dialog', {
				name: 'Regenerate this suggestion?',
			} )
		).toBeTruthy();
	} );

	it( 'post_locked shows the editing text', async () => {
		routes( {
			extra: {
				'POST /suggestions/1/apply': {
					reject: {
						code: 'bbai_post_locked',
						message: 'Locked.',
						data: { status: 409 },
					},
				},
			},
		} );
		await mount();
		fireEvent.click( primary() );
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Apply changes' } )
			);
		} );
		await flush();
		expect( toasts() ).toContain(
			'Someone is editing this post. Try again when they are done.'
		);
	} );

	it( 'discard idea acts on one click; Undo sends the token, which never enters the store', async () => {
		const calls = routes( {
			extra: {
				'POST /suggestions/1/discard': {
					suggestion: item( { status: 'discarded_idea' } ),
					discard_id: 4,
					undo_token: 'tok-secret-123',
					undo_until: new Date( Date.now() + 10000 )
						.toISOString()
						.slice( 0, 19 )
						.replace( 'T', ' ' ),
				},
				'POST /suggestions/1/undo-discard': item(),
			},
		} );
		await mount();
		await openMenu();
		expect( await a11y( screen.getByRole( 'menu' ) ) ).toHaveNoViolations();
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'menuitem', { name: /Discard this idea/ } )
			);
		} );
		await flush();
		const sent = posts( calls, '/suggestions/1/discard' );
		expect( sent ).toHaveLength( 1 );
		expect( sent[ 0 ].data.mode ).toBe( 'idea' );
		expect( toasts() ).toContain(
			'Idea discarded. It may be suggested again if the data changes.'
		);
		expect(
			JSON.stringify( reg.stores.bbai.store.getState() )
		).not.toContain( 'tok-secret-123' );
		expect( window.location.search ).not.toContain( 'tok-secret' );
		expect(
			screen.getByText( /Undo is possible for \d+ more seconds/ )
		).toBeTruthy();
		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Undo' } ) );
		} );
		await flush();
		const undo = posts( calls, '/suggestions/1/undo-discard' );
		expect( undo ).toHaveLength( 1 );
		expect( undo[ 0 ].data ).toEqual( { token: 'tok-secret-123' } );
	} );

	it( 'undo after undo_until says too late and names the restore path', async () => {
		const calls = routes( {
			extra: {
				'POST /suggestions/1/discard': {
					suggestion: item( { status: 'discarded_idea' } ),
					discard_id: 4,
					undo_token: 'tok',
					undo_until: '2000-01-01 00:00:00',
				},
			},
		} );
		await mount();
		await openMenu();
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'menuitem', { name: /Discard this idea/ } )
			);
		} );
		await flush();
		expect( screen.getByText( /Too late to undo here\./ ) ).toBeTruthy();
		expect( screen.getByText( /status Discarded idea/ ) ).toBeTruthy();
		expect( posts( calls, '/suggestions/1/undo-discard' ) ).toHaveLength(
			0
		);
	} );

	it( 'permanent discard confirms with a reason chip and confirm:true; Esc returns focus', async () => {
		const calls = routes( {
			extra: {
				'POST /suggestions/1/discard': {
					suggestion: item( { status: 'discarded_permanent' } ),
					discard_id: 5,
					undo_token: 'tok',
					undo_until: '2000-01-01 00:00:00',
				},
			},
		} );
		await mount();
		await openMenu();
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'menuitem', { name: /Discard permanently/ } )
			);
		} );
		const dialog = screen.getByRole( 'dialog', {
			name: 'Discard permanently?',
		} );
		expect(
			within( dialog ).getByText(
				/"Suggestion 1" will never be suggested again/
			)
		).toBeTruthy();
		expect( await a11y( dialog ) ).toHaveNoViolations();
		expect( posts( calls, '/suggestions/1/discard' ) ).toHaveLength( 0 );
		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Already covered' } )
		);
		await act( async () => {
			fireEvent.click(
				within( dialog ).getByRole( 'button', {
					name: 'Discard permanently',
				} )
			);
		} );
		await flush();
		const sent = posts( calls, '/suggestions/1/discard' );
		expect( sent[ 0 ].data ).toEqual( {
			mode: 'permanent',
			reason_code: 'already_covered',
			confirm: true,
		} );
		expect( toasts() ).toContain(
			'Discarded permanently. It will not be suggested again.'
		);
	} );

	it( 'Cancel closes the apply dialog and Esc closes the Discard menu; focus returns to the trigger', async () => {
		routes();
		await mount();
		await focusAndSettle( primary() );
		await press( 'a', primary() );
		const dialog = screen.getByRole( 'dialog' );
		await act( async () => {
			fireEvent.click(
				within( dialog ).getByRole( 'button', { name: 'Cancel' } )
			);
		} );
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
		expect( document.activeElement ).toBe( primary() );
		const toggle = screen.getByRole( 'button', { name: 'Discard' } );
		await focusAndSettle( toggle );
		await press( 'd', toggle );
		await flush();
		const menu = screen.getByRole( 'menu' );
		await act( async () => {
			fireEvent.keyDown( menu, { key: 'Escape', code: 'Escape' } );
		} );
		await flush();
		expect( screen.queryByRole( 'menu' ) ).toBeNull();
		expect( document.activeElement ).toBe( toggle );
		await settleTooltips();
	} );

	it( 'regenerate sends reasons and a note of at most 300, polls, selects the new version and stops', async () => {
		let polls = 0;
		const calls = routes( {
			extra: {
				'POST /suggestions/1/regenerate': {
					suggestion_id: 1,
					run_id: 9,
					status: 'regenerate_requested',
				},
				'GET /suggestions/1': () => {
					polls++;
					return polls > 2
						? item( { status: 'superseded' } )
						: item( {
								status:
									polls === 1
										? 'proposed'
										: 'regenerate_requested',
							} );
				},
				'GET /suggestions': ( o ) =>
					/orderby=id/.test( o.path )
						? [ row( 1 ), row( 7, { parent_id: 1, title: 'New' } ) ]
						: resp( [ row( 1 ), row( 2 ) ], { 'X-WP-Total': '2' } ),
				'GET /suggestions/7': item( row( 7, { title: 'New' } ) ),
				'GET /suggestions/7/preview': preview( { id: 7 } ),
			},
		} );
		await mount();
		await openMenu();
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'menuitem', {
					name: /Regenerate with different ideas/,
				} )
			);
		} );
		const dialog = screen.getByRole( 'dialog', {
			name: 'Regenerate this suggestion?',
		} );
		expect( await a11y( dialog ) ).toHaveNoViolations();
		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Too generic' } )
		);
		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Wrong tone' } )
		);
		fireEvent.change(
			within( dialog ).getByLabelText( 'Note (optional)' ),
			{
				target: { value: 'x'.repeat( 350 ) },
			}
		);
		expect(
			within( dialog ).getByText( /This note is sent to the AI provider/ )
		).toBeTruthy();
		jest.useFakeTimers();
		await act( async () => {
			fireEvent.click(
				within( dialog ).getByRole( 'button', { name: 'Regenerate' } )
			);
		} );
		await flush();
		const sent = posts( calls, '/suggestions/1/regenerate' );
		expect( sent[ 0 ].data.reasons ).toEqual( [
			'too_generic',
			'wrong_tone',
		] );
		expect( sent[ 0 ].data.note.length ).toBe( 300 );
		expect( screen.getAllByText( 'Being written' ).length ).toBeGreaterThan(
			0
		);
		for ( let i = 0; i < 3; i++ ) {
			await act( async () => {
				jest.advanceTimersByTime( 5000 );
			} );
			await flush();
		}
		expect( toasts() ).toContain( 'A new version is ready for review.' );
		expect( window.location.search ).toContain( 'suggestion=7' );
		const before = polls;
		await act( async () => {
			jest.advanceTimersByTime( 20000 );
		} );
		await flush();
		expect( polls ).toBe( before );
	} );

	it( 'regen_limit shows the discard hint', async () => {
		routes( {
			extra: {
				'POST /suggestions/1/regenerate': {
					reject: {
						code: 'bbai_regen_limit',
						message: 'Limit.',
						data: { status: 409 },
					},
				},
			},
		} );
		await mount();
		await openMenu();
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'menuitem', {
					name: /Regenerate with different ideas/,
				} )
			);
		} );
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Regenerate' } )
			);
		} );
		await flush();
		expect( toasts() ).toContain(
			'Try a different idea instead: discard this one.'
		);
	} );

	it( 'manual task: steps, copy announces, Mark as done confirms then sends done:true', async () => {
		const writeText = jest.fn( () => Promise.resolve() );
		Object.defineProperty( window.navigator, 'clipboard', {
			value: { writeText },
			configurable: true,
		} );
		const task = item( {
			type: 'manual_task',
			title: 'Edit in Elementor',
			payload: {
				builder: 'elementor',
				why_not_automated: 'Builder pages are edited by hand.',
			},
			steps: [
				{ n: 1, heading: 'Intro', copy_text: 'New intro text.' },
				{ n: 2, heading: '', copy_text: '' },
				{
					n: 3,
					text: 'Open the page',
					link: 'http://localhost/wp-admin/post.php?post=11&action=edit',
				},
				{ n: 4, text: 'Elsewhere', link: 'https://evil.example/x' },
			],
		} );
		const calls = routes( {
			detail: task,
			extra: {
				'POST /suggestions/1/task-done': { ...task, status: 'applied' },
			},
		} );
		const { container } = await mount();
		expect(
			screen.getByText( /This page is built with Elementor/ )
		).toBeTruthy();
		expect(
			screen.getByText( 'Put this under the heading: Intro' )
		).toBeTruthy();
		expect(
			screen.getByText( 'Ask an editor of this post to do this step.' )
		).toBeTruthy();
		expect( screen.getByText( 'Why this is manual' ) ).toBeTruthy();
		expect(
			screen.getAllByRole( 'link', { name: 'Show me where' } )
		).toHaveLength( 1 );
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Copy text' } )
			);
		} );
		expect( writeText ).toHaveBeenCalledWith( 'New intro text.' );
		expect( speak ).toHaveBeenCalledWith( 'Copied' );
		expect( primary().textContent ).toBe( 'Mark as done' );
		expect( container.querySelectorAll( '.is-primary' ) ).toHaveLength( 1 );
		expect( await a11y( container ) ).toHaveNoViolations();
		fireEvent.click( primary() );
		const dialog = screen.getByRole( 'dialog', {
			name: 'Mark this task as done?',
		} );
		expect(
			within( dialog ).getByText( 'You cannot undo this here.' )
		).toBeTruthy();
		expect( posts( calls, '/suggestions/1/task-done' ) ).toHaveLength( 0 );
		await act( async () => {
			fireEvent.click(
				within( dialog ).getByRole( 'button', { name: 'Mark as done' } )
			);
		} );
		await flush();
		const sent = posts( calls, '/suggestions/1/task-done' );
		expect( sent ).toHaveLength( 1 );
		expect( sent[ 0 ].data ).toEqual( { done: true } );
		expect( posts( calls, '/suggestions/1/apply' ) ).toHaveLength( 0 );
	} );

	it( 'undo an applied change confirms and sends confirm:true', async () => {
		const calls = routes( {
			detail: item( {
				status: 'applied',
				can_undo: { ok: true, code: '' },
			} ),
			extra: {
				'POST /suggestions/1/undo': {
					status: 'undone',
					post_id: 11,
					warnings: [],
				},
			},
		} );
		const { container } = await mount();
		const btn = screen.getByRole( 'button', { name: 'Undo this change' } );
		expect( container.querySelectorAll( '.is-primary' ) ).toHaveLength( 1 );
		fireEvent.click( btn );
		const dialog = screen.getByRole( 'dialog', {
			name: 'Undo this change?',
		} );
		expect( await a11y( dialog ) ).toHaveNoViolations();
		expect( posts( calls, '/suggestions/1/undo' ) ).toHaveLength( 0 );
		await act( async () => {
			fireEvent.click(
				within( dialog ).getByRole( 'button', {
					name: 'Undo this change',
				} )
			);
		} );
		await flush();
		expect( posts( calls, '/suggestions/1/undo' )[ 0 ].data ).toEqual( {
			confirm: true,
		} );
	} );

	it.each( [
		[ 'undo_expired', 'The 30-day undo window has passed.' ],
		[
			'post_changed_since_apply',
			"The post was edited after the change, so it cannot be undone automatically. Use the post's revisions instead.",
		],
	] )( 'can_undo %s shows its reason', async ( c, text ) => {
		routes( {
			detail: item( {
				status: 'applied',
				can_undo: { ok: false, code: c },
			} ),
		} );
		await mount();
		expect( screen.getByText( text ) ).toBeTruthy();
		expect(
			screen.queryByRole( 'button', { name: 'Undo this change' } )
		).toBeNull();
	} );

	it( 'applied new post says to trash the draft', async () => {
		routes( {
			detail: item( { status: 'applied', type: 'new_post', post_id: 0 } ),
		} );
		await mount();
		expect(
			screen.getByText( 'Move the draft to the trash to remove it.' )
		).toBeTruthy();
	} );

	it( 'DQ-36: Regenerate sits beside Discard and opens its dialog; no All suggestions link in the toolbar', async () => {
		routes();
		await mount();
		const bar = screen.getByRole( 'toolbar', { name: 'Review toolbar' } );
		expect(
			within( bar ).queryByRole( 'button', { name: 'All suggestions' } )
		).toBeNull();
		expect(
			within( bar ).getByRole( 'button', { name: 'Previous suggestion' } )
		).toBeTruthy();
		await act( async () => {
			fireEvent.click(
				within( bar ).getByRole( 'button', {
					name: 'Regenerate this suggestion',
				} )
			);
		} );
		expect(
			screen.getByRole( 'dialog', {
				name: 'Regenerate this suggestion?',
			} )
		).toBeTruthy();
	} );

	it( 'run guard disables Apply and Discard', async () => {
		routes( {
			status: {
				active_run: { id: 3, status: 'running' },
				pending_review: 2,
			},
		} );
		const { container } = await mount();
		const btn = primary();
		expect( btn.getAttribute( 'aria-disabled' ) ).toBe( 'true' );
		expect(
			document.getElementById( btn.getAttribute( 'aria-describedby' ) )
				.textContent
		).toContain( 'A run is changing this suggestion.' );
		const discard = screen.getByRole( 'button', { name: 'Discard' } );
		expect( discard.getAttribute( 'aria-disabled' ) ).toBe( 'true' );
		expect(
			screen
				.getByRole( 'button', { name: 'Regenerate this suggestion' } )
				.getAttribute( 'aria-disabled' )
		).toBe( 'true' );
		await press( 'd' );
		expect( screen.queryByRole( 'menu' ) ).toBeNull();
		expect( await a11y( container ) ).toHaveNoViolations();
	} );

	it( 'D-132: can_edit false blocks with no_edit; true with nothing saved stays editable', async () => {
		routes( {
			detail: item( {
				can_edit: false,
				needs_input: [
					{
						id: 'n1',
						kind: 'text',
						prompt: 'How many?',
						required: true,
					},
				],
			} ),
			prev: {
				reject: {
					code: 'bbai_forbidden_post',
					message: 'x',
					data: { status: 403 },
				},
			},
		} );
		await mount();
		expect(
			reg
				.select( 'bbai' )
				.getAcceptState( 1 )
				.reasons.map( ( r ) => r.code )
		).toContain( 'no_edit' );
		expect( screen.getByLabelText( /How many\?/ ).disabled ).toBe( true );
	} );

	it( 'D-132: an editor with no saved inputs on a manual task can type', async () => {
		routes( {
			detail: item( {
				type: 'manual_task',
				can_edit: true,
				input_values: null,
				needs_input: [
					{
						id: 'n1',
						kind: 'text',
						prompt: 'How many?',
						required: true,
					},
				],
			} ),
		} );
		await mount();
		expect( screen.getByLabelText( /How many\?/ ).disabled ).toBe( false );
	} );

	it( 'cleanNote strips control characters and caps at 300', () => {
		expect( cleanNote( 'a\u0000b\u0007c' ) ).toBe( 'abc' );
		expect( cleanNote( 'y'.repeat( 400 ) ) ).toHaveLength( 300 );
	} );
} );
