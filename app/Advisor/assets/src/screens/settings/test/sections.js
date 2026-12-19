import { act, fireEvent, screen, waitFor } from '@testing-library/react';
import { axe, toHaveNoViolations } from 'jest-axe';
import Screen from '../Screen';
import SECTIONS from '../sections';
import { mockRoutes, renderWith } from '../../setup/test/helpers';
import { allowedCadences } from '../sections/Triggers';
import { meterTone } from '../sections/Budget';
import { resetTourLoad } from '../../../shell/useTour';
import { budgetTour, connectTour, settingsTour } from '../tour';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
expect.extend( toHaveNoViolations );

const ADMIN = {
	caps: { manage: true, review: true, secrets: true },
	plan: { key: 'free', label: 'free' },
	features: { 'detector.content_decay': false },
	siteTz: 'Europe/London',
	adminUrl: 'https://example.test/wp-admin/',
};

const SETTINGS = {
	bbai_max_candidates: 25,
	max_new_posts_per_run: 5,
	bbai_min_days_since_edit: 14,
	authorship: { mode: 'approver' },
	allow_new_tags: false,
	disclosure_enabled: false,
	disclosure_text: '',
	disclosure_scope: 'new_only',
	allow_sensitive_new_posts: false,
	post_types: [],
	schedule: { cadence: 'weekly', weekday: 1, hour: 6 },
	allow_external_clients: false,
	delete_data_on_uninstall: false,
	email_recipients: [],
	email_html: false,
	email_hour: 9,
	log_level: 'warning',
	'budget.run_cap_micros': 5000000,
	'budget.day_cap_micros': 10000000,
	'budget.month_cap_micros': 30000000,
	'budget.run_cap_tokens': 3000000,
	'budget.warn_pct': 80,
	'budget.downgrade_pct': 90,
	'budget.unknown_price_mode': 'tokens',
	'budget.auto_resume_scheduled': true,
	'budget.auto_resume_manual': false,
};

const CONNECTIONS = {
	ai: [
		{
			provider: 'openai',
			configured: true,
			active: true,
			last4: 'wxyz',
		},
		{ provider: 'anthropic', configured: false, active: false },
	],
	google: [ { method: 'sitekit', status: 'connected', active: [ 'gsc' ] } ],
};

function routes( extra = {} ) {
	return mockRoutes( {
		'GET /settings': SETTINGS,
		'POST /settings': ( o ) => ( { ...SETTINGS, ...o.data } ),
		'GET /notifications/prefs': {
			digest: 'weekly',
			effective_digest: 'weekly',
			clamped: false,
			critical: true,
			hour: null,
			recipient: true,
			muted: false,
			enabled: true,
		},
		'GET /ui-state': { v: 1 },
		'PUT /ui-state': ( o ) => ( { v: 1, ...o.data } ),
		'GET /entitlements': {
			plan: 'free',
			limits: {
				suggestions_per_month: 10,
				scheduled_min_interval_hours: 168,
				refine_turns_per_suggestion: 0,
				providers_connected: 1,
			},
		},
		'GET /budget': { spent_month: 1200000, caps: {} },
		'GET /connections': CONNECTIONS,
		'GET /voice': {
			model: {
				summary: 'Friendly and short.',
				formality: 'conversational',
				humour: 'light',
			},
		},
		'GET /discards': [
			{
				id: 5,
				title: 'Old idea',
				post_id: 9,
				edit_link: '/wp-admin/post.php?post=9&action=edit',
				created_gmt: '2026-12-01 10:00:00',
			},
		],
		'GET /wp/v2/users': [
			{ id: 1, name: 'Ana' },
			{ id: 2, name: 'Ben' },
		],
		'GET /wp/v2/categories': [ { id: 3, name: 'News' } ],
		'GET /wp/v2/types': {
			post: { slug: 'post', name: 'Posts' },
			page: { slug: 'page', name: 'Pages' },
			attachment: { slug: 'attachment', name: 'Media' },
		},
		...extra,
	} );
}

async function mount( section, boot = ADMIN ) {
	window.history.replaceState(
		null,
		'',
		`/wp-admin/admin.php?page=bbai-settings&section=${ section }`
	);
	const r = renderWith( Screen, boot );
	await act( async () => {} );
	await act( async () => {} );
	return r;
}

async function save() {
	await act( async () =>
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Save changes' } )
		)
	);
}

function posted( calls ) {
	return calls
		.filter( ( c ) => c.method === 'POST' && c.route === '/settings' )
		.map( ( c ) => c.data );
}

describe( 'settings sections', () => {
	it( 'registry uses the record ids in order', () => {
		expect( SECTIONS.map( ( s ) => s.id ) ).toEqual( [
			'conn',
			'budget',
			'trig',
			'auth',
			'voice',
			'rules',
			'notifications',
			'plan',
			'tours',
		] );
	} );

	it.each( SECTIONS.map( ( s ) => [ s.id ] ) )(
		'%s renders with a status line and no axe violations',
		async ( id ) => {
			routes();
			const r = await mount( id );
			expect(
				screen
					.getByRole( 'tab', { selected: true } )
					.getAttribute( 'id' )
			).toBe( `bbai-tab-${ id }` );
			expect(
				document.getElementById( `bbai-tab-${ id }-status` ).textContent
			).not.toBe( '' );
			let res;
			await act( async () => {
				res = await axe( r.container );
			} );
			expect( res ).toHaveNoViolations();
		}
	);

	it( 'Plan is hidden without manage_options (UIX-062)', async () => {
		routes();
		await mount( 'plan', {
			...ADMIN,
			caps: { manage: true, review: true, secrets: false },
		} );
		expect(
			screen.queryByRole( 'tab', { name: /Plan and licence/ } )
		).toBeNull();
		expect(
			screen.getByRole( 'tab', { selected: true } ).getAttribute( 'id' )
		).toBe( 'bbai-tab-conn' );
	} );

	it( 'Plan shows the resolver label and the status line (WP-20c)', async () => {
		routes( {
			'GET /entitlements': {
				plan: 'free',
				label: 'BuddyBot Free',
				limits: {},
				usage: {},
				plans: [],
			},
		} );
		await mount( 'plan' );
		expect( screen.getAllByText( 'BuddyBot Free' ).length ).toBeGreaterThan(
			0
		);
		expect( screen.getByText( 'BuddyBot Free plan' ) ).toBeTruthy();
	} );

	it( 'Your data: one checkbox, off by default, saved through POST /settings (H-30)', async () => {
		const calls = routes();
		const { container } = await mount( 'plan' );
		const box = screen.getByLabelText(
			'Delete all BuddyBot data when the plugin is deleted'
		);
		expect( box.checked ).toBe( false );
		expect(
			screen.getByText(
				/Data from BuddyBot 1\.x chatbots is never touched\./
			)
		).toBeTruthy();
		expect( await axe( container ) ).toHaveNoViolations();
		fireEvent.click( box );
		await save();
		const writes = calls.filter( ( c ) => c.method === 'POST' );
		expect( writes.map( ( c ) => c.route ) ).toEqual( [ '/settings' ] );
		expect( writes[ 0 ].data ).toEqual( {
			delete_data_on_uninstall: true,
		} );
	} );

	it( 'Your data checkbox is found by the settings filter', async () => {
		routes();
		await mount( 'conn' );
		fireEvent.change( screen.getByRole( 'searchbox' ), {
			target: { value: 'delete all buddybot' },
		} );
		expect(
			screen.getByRole( 'tab', { name: /Plan and licence/ } )
		).toBeTruthy();
	} );
} );

describe( 'connections', () => {
	it( 'switching provider clears and focuses the key field; no key in the store', async () => {
		routes();
		const r = await mount( 'conn' );
		fireEvent.click( screen.getByLabelText( /Anthropic Claude/ ) );
		const key = await screen.findByLabelText( 'API key' );
		await waitFor( () => expect( document.activeElement ).toBe( key ) );
		expect( key.value ).toBe( '' );
		fireEvent.change( key, { target: { value: 'sk-secret-123' } } );
		expect(
			JSON.stringify( r.registry.select( 'bbai' ).getSettings() )
		).not.toContain( 'sk-secret' );
		expect( screen.queryByText( 'Quality level' ) ).toBeNull();
		expect(
			screen.getByText(
				'Switching keeps your history, rules and voice. Only new runs use the new provider.'
			)
		).toBeTruthy();
	} );

	it( 'Disconnect asks first, then sends DELETE', async () => {
		const calls = routes( {
			'DELETE /connections/ai/openai': { ok: true },
		} );
		await mount( 'conn' );
		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Remove the key ending in wxyz',
			} )
		);
		expect( screen.getByText( 'Remove the AI key?' ) ).toBeTruthy();
		expect( calls.some( ( c ) => c.method === 'DELETE' ) ).toBe( false );
		await act( async () =>
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Remove key' } )
			)
		);
		expect(
			calls.some(
				( c ) =>
					c.method === 'DELETE' &&
					c.route === '/connections/ai/openai'
			)
		).toBe( true );
	} );

	it( 'widening settings show a warning and save by key', async () => {
		const calls = routes();
		await mount( 'conn' );
		expect(
			screen.getByText( /Only turn this on if you use such a tool/ )
		).toBeTruthy();
		fireEvent.change( screen.getByLabelText( 'How much to log' ), {
			target: { value: 'info' },
		} );
		await save();
		expect( posted( calls ) ).toEqual( [ { log_level: 'info' } ] );
	} );
} );

describe( 'budget', () => {
	it( 'accepts k/M token caps and dollars, sends only changed keys', async () => {
		const calls = routes();
		await mount( 'budget' );
		fireEvent.change( screen.getByLabelText( 'Run limit (tokens)' ), {
			target: { value: '1.5M' },
		} );
		fireEvent.change(
			screen.getByLabelText( 'Monthly limit (US dollars)' ),
			{
				target: { value: '12.50' },
			}
		);
		await save();
		expect( posted( calls ) ).toEqual( [
			{
				'budget.run_cap_tokens': 1500000,
				'budget.month_cap_micros': 12500000,
			},
		] );
	} );

	it( 'quality slider has three snap points with aria-valuetext; saved to /ui-state', async () => {
		const calls = routes();
		await mount( 'budget' );
		const slider = screen.getByRole( 'slider', {
			name: 'Overall balance',
		} );
		expect( slider.getAttribute( 'aria-valuetext' ) ).toBe( 'Balanced' );
		fireEvent.change( slider, { target: { value: '100' } } );
		expect(
			screen
				.getByRole( 'slider', { name: 'Overall balance' } )
				.getAttribute( 'aria-valuetext' )
		).toBe( 'Best quality' );
		await save();
		expect(
			calls.some(
				( c ) =>
					c.method === 'PUT' &&
					c.route === '/ui-state' &&
					c.data.settings &&
					c.data.settings.setup_quality === 'premium'
			)
		).toBe( true );
	} );

	it( 'dry-run estimate shows in a live region', async () => {
		routes( {
			'POST /estimate': {
				posts: 40,
				levels: {
					balanced: {
						low_micros: 400000,
						expected_micros: 800000,
						max_micros: 1200000,
					},
				},
			},
		} );
		await mount( 'budget' );
		await act( async () =>
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Estimate next run' } )
			)
		);
		const out = screen.getByText( /Estimated AI bill: about/ );
		expect( out.getAttribute( 'aria-live' ) ).toBe( 'polite' );
		expect( out.textContent ).toContain( 'for 40 pages' );
	} );
} );

describe( 'triggers', () => {
	it( 'lists only cadences the plan allows and shows the Free text', async () => {
		const calls = routes();
		await mount( 'trig' );
		const select = screen.getByLabelText( 'Scheduled run' );
		const values = [ ...select.querySelectorAll( 'option' ) ].map(
			( o ) => o.value
		);
		expect( values ).toEqual( [ 'off', 'weekly', 'biweekly', 'monthly' ] );
		expect(
			screen.getByText(
				'Your plan can run BuddyBot once a week. Plus: every 3 days. Pro and Agency: daily.'
			)
		).toBeTruthy();
		expect( screen.getByText( /doesn't start a run/ ) ).toBeTruthy();
		fireEvent.change( screen.getByLabelText( 'Day' ), {
			target: { value: '3' },
		} );
		await save();
		expect( posted( calls ) ).toEqual( [
			{ schedule: { cadence: 'weekly', weekday: 3, hour: 6 } },
		] );
	} );

	it( 'paid limits allow daily', () => {
		expect(
			allowedCadences(
				{
					entitlements: {
						limits: { scheduled_min_interval_hours: 24 },
					},
				},
				'off'
			)
		).toContain( 'daily' );
	} );
} );

describe( 'authorship, voice and rules', () => {
	it( 'authorship: existing users only; saves the mode', async () => {
		const calls = routes();
		await mount( 'auth' );
		fireEvent.click( screen.getByLabelText( 'One author' ) );
		fireEvent.click( await screen.findByLabelText( 'Ben' ) );
		await save();
		expect( posted( calls )[ 0 ] ).toEqual( {
			authorship: { mode: 'single', user_ids: [ 2 ] },
		} );
		expect(
			calls.find( ( c ) => c.route === '/wp/v2/users' ).path
		).toContain( 'context=view' );
	} );

	it( 'voice: saves through PUT /voice with locked fields', async () => {
		const calls = routes( { 'PUT /voice': { ok: true } } );
		await mount( 'voice' );
		fireEvent.change( screen.getByLabelText( 'Guidelines' ), {
			target: { value: 'Short and warm.' },
		} );
		await save();
		const put = calls.find(
			( c ) => c.method === 'PUT' && c.route === '/voice'
		);
		expect( put.data ).toEqual( {
			fields: { summary: 'Short and warm.' },
			locked_fields: [ 'summary' ],
		} );
	} );

	it( 'rules: sensitive toggle defaults off; Restore asks first', async () => {
		const calls = routes( { 'DELETE /discards/5': { restored: true } } );
		await mount( 'rules' );
		expect(
			screen.getByLabelText(
				'Allow new articles on health, money, legal or safety topics'
			).checked
		).toBe( false );
		expect( screen.queryByLabelText( 'Media' ) ).toBeNull();
		expect(
			screen
				.getByRole( 'link', { name: 'Old idea' } )
				.getAttribute( 'href' )
		).toBe( '/wp-admin/post.php?post=9&action=edit' );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Restore Old idea' } )
		);
		expect( screen.getByText( 'Restore this suggestion?' ) ).toBeTruthy();
		await act( async () =>
			fireEvent.click( screen.getByRole( 'button', { name: 'Restore' } ) )
		);
		const del = calls.find( ( c ) => c.method === 'DELETE' );
		expect( del.route ).toBe( '/discards/5' );
		expect( del.data ).toEqual( { confirm: true } );
	} );
} );

describe( 'settings tours (WP-19e)', () => {
	const NEW = { 'GET /ui-state': { v: 1, tours: {} } };
	const targets = ( def ) => def.steps.map( ( s ) => s.target );
	beforeEach( () => {
		resetTourLoad();
		window.innerWidth = 1024;
	} );

	it( 'definitions match SRS 09 section 8 ids', () => {
		expect( targets( settingsTour() ) ).toEqual( [
			'settings-nav',
			'settings-filter',
			'savebar',
		] );
		expect( targets( connectTour() ) ).toEqual( [
			'conn-method',
			'conn-test',
		] );
		expect( targets( budgetTour() ) ).toEqual( [
			'budget-cap',
			'budget-slider',
			'budget-estimate',
		] );
		expect( connectTour().auto ).toBe( false );
		expect( budgetTour().auto ).toBe( false );
	} );

	it( 'settings tour starts on first visit; connect and budget never auto-start', async () => {
		routes( NEW );
		await mount( 'budget' );
		const dialog = await screen.findByRole( 'dialog', {
			name: 'Setting groups',
		} );
		expect( dialog.textContent ).toContain( 'Step 1 of 3' );
		expect(
			screen.queryByRole( 'button', { name: 'Show tip: Monthly limit' } )
		).toBeNull();
		let res;
		await act( async () => {
			res = await axe( dialog );
		} );
		expect( res ).toHaveNoViolations();
	} );

	it( 'section=budget&tour=budget starts the budget tour only', async () => {
		routes( NEW );
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?page=bbai-settings&section=budget&tour=budget'
		);
		renderWith( Screen, ADMIN );
		for ( let i = 0; i < 4; i++ ) {
			await act( async () => {} );
		}
		const dialog = await screen.findByRole( 'dialog', {
			name: 'Monthly limit',
		} );
		expect( dialog.textContent ).toContain( 'Step 1 of 3' );
		expect( screen.getAllByRole( 'dialog' ) ).toHaveLength( 1 );
		expect( window.location.search ).toBe(
			'?page=bbai-settings&section=budget'
		);
	} );

	it( 'section=conn&tour=connect starts the connect tour', async () => {
		routes( NEW );
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?page=bbai-settings&section=conn&tour=connect'
		);
		renderWith( Screen, ADMIN );
		for ( let i = 0; i < 4; i++ ) {
			await act( async () => {} );
		}
		const dialog = await screen.findByRole( 'dialog', {
			name: 'Google connection',
		} );
		expect( dialog.textContent ).toContain( 'Step 1 of 2' );
	} );
} );

describe( 'form rows and cards (WP-QA-d5)', () => {
	it( 'meterTone: off without a limit, warn at the warn percent, fail at the limit', () => {
		expect( meterTone( 5, 0, 80 ) ).toBe( 'off' );
		expect( meterTone( 10, 100, 80 ) ).toBe( 'pass' );
		expect( meterTone( 80, 100, 80 ) ).toBe( 'warn' );
		expect( meterTone( 79, 100, 0 ) ).toBe( 'pass' );
		expect( meterTone( 80, 100, 0 ) ).toBe( 'warn' );
		expect( meterTone( 100, 100, 80 ) ).toBe( 'fail' );
	} );

	it( 'DQ-07: budget shows a meter with the month values and a badge', async () => {
		routes();
		const r = await mount( 'budget' );
		const meter = await screen.findByRole( 'meter' );
		expect( meter.getAttribute( 'aria-valuenow' ) ).toBe( '1200000' );
		expect( meter.getAttribute( 'aria-valuemax' ) ).toBe( '30000000' );
		expect( screen.getByText( 'Within budget' ) ).toBeTruthy();
		expect(
			r.container.querySelector( '.bbai-budget-meter.is-pass' )
		).not.toBeNull();
		let res;
		await act( async () => {
			res = await axe( r.container );
		} );
		expect( res ).toHaveNoViolations();
	} );

	it( 'DQ-07: past the warn percent the meter and badge say so', async () => {
		routes( { 'GET /budget': { spent_month: 27000000, caps: {} } } );
		const r = await mount( 'budget' );
		expect( await screen.findByText( 'Near the limit' ) ).toBeTruthy();
		expect(
			r.container.querySelector( '.bbai-budget-meter.is-warn' )
		).not.toBeNull();
	} );

	it( 'DQ-05: rows link the label to the control and the help by id', async () => {
		routes();
		await mount( 'budget' );
		const input = await screen.findByLabelText(
			'Monthly limit (US dollars)'
		);
		const row = input.closest( '.bbai-field--row' );
		expect( row.classList.contains( 'bbai-field--narrow' ) ).toBe( true );
		const help = row.querySelector( '.bbai-field__help' );
		expect( input.getAttribute( 'aria-describedby' ) ).toContain( help.id );
		expect(
			row.querySelector( '.components-base-control__label' )
		).toBeNull();
	} );

	it( 'DQ-04/06: connections groups are cards with status badges', async () => {
		routes();
		await mount( 'conn' );
		const google = await screen.findByRole( 'region', { name: 'Google' } );
		expect( google.classList.contains( 'bbai-settings__card' ) ).toBe(
			true
		);
		expect(
			google.querySelector( '.bbai-badge--pass' ).textContent
		).toContain( 'Connected' );
		const ai = screen.getByRole( 'region', { name: 'AI service' } );
		expect( ai.querySelector( '.bbai-badge--pass' ) ).not.toBeNull();
		expect(
			ai.querySelector( '.bbai-settings__actions button' ).textContent
		).toContain( 'Remove the key ending in wxyz' );
		expect(
			screen.getByRole( 'region', { name: 'Access and logging' } )
		).toBeTruthy();
	} );
} );
