/**
 * Visual QA runner (WP-QA-a, D-138). Dev tool only: never shipped (tests/ is in .distignore).
 *
 * Takes full-page PNGs of every BuddyBot admin screen on the local screenshot site
 * (https://buddybot-shots.test) and writes layout checks per run. Flags are warnings; exit 0.
 *
 * Run through run.sh (caffeinate keeps the Mac awake):
 *   bash tests/visual/run.sh --state start --only overview
 *   bash tests/visual/run.sh --state start --only settings --width 960 --resume
 *   bash tests/visual/run.sh --state start --tours
 *   (without --tours, --no-tours is the default: every tour is marked done first, WP-QA-d2)
 *   bash tests/visual/run.sh --state filled --only overview   # seeds demo data first (WP-QA-b)
 *   bash tests/visual/run.sh --mockups [--only settings]        # chosen design-lab mockups (WP-QA-c)
 */
import { createRequire } from 'node:module';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = path.dirname( fileURLToPath( import.meta.url ) );
const PLUGIN = path.resolve( HERE, '../..' );
const require = createRequire( path.join( PLUGIN, 'app/Advisor/assets/package.json' ) );
const { chromium } = require( 'playwright' );

const BASE = process.env.BBAI_SHOTS_URL || 'https://buddybot-shots.test';
const HOST = new URL( BASE ).host;
const TOOLS = process.env.BBAI_SHOTS_TOOLS || '/Users/vikramsingh/Herd/buddybot-shots/.tools';
const PLAN = process.env.BBAI_PLAN || '/Users/vikramsingh/Repositories/Work/buddybot-plan/plans/active/buddybot-2.0';
const WIDTHS = [ 1440, 960, 782 ];
// Wide widths (WP-QA-d12): the review group and the empty states also run at 1760 and 1920,
// where a capped grid leaves a blank strip. Other groups keep the three standard widths.
const WIDE_WIDTHS = [ 1760, 1920 ];
// `empty`: no suggestions, no run; `empty-run`: no suggestions with an active run (the
// /status answer is patched in the browser, no database row and no network).
const STATES = [ 'start', 'filled', 'empty', 'empty-run' ];
const CLS_LIMIT = 0.05;
const SHELL_PAD = 40; // Allowed gap (px) between shell width and #wpbody-content.

// ---- arguments -------------------------------------------------------------
function parseArgs( argv ) {
	const a = { state: 'start', only: null, width: null, resume: false, tours: false, toursOn: false, out: null, reset: true, mockups: false };
	for ( let i = 0; i < argv.length; i++ ) {
		const k = argv[ i ];
		if ( '--state' === k ) {
			a.state = argv[ ++i ];
		} else if ( '--only' === k ) {
			a.only = argv[ ++i ];
		} else if ( '--width' === k ) {
			a.width = Number( argv[ ++i ] );
		} else if ( '--resume' === k ) {
			a.resume = true;
		} else if ( '--tours' === k ) {
			a.tours = true;
		} else if ( '--tours-on' === k ) {
			// Screens with every tour not yet seen: beacons exist, so the beacon and tab-row
			// checks run (WP-QA-d12). Layout checks are unaffected: popovers are portalled.
			a.toursOn = true;
		} else if ( '--out' === k ) {
			a.out = argv[ ++i ];
		} else if ( '--no-tours' === k ) {
			a.tours = false;
		} else if ( '--no-reset' === k ) {
			a.reset = false;
		} else if ( '--mockups' === k ) {
			a.mockups = true;
		}
	}
	if ( ! STATES.includes( a.state ) ) {
		throw new Error( `Unknown --state ${ a.state } (supported: ${ STATES.join( ', ' ) })` );
	}
	return a;
}

const log = ( ...m ) => console.log( new Date().toISOString().slice( 11, 19 ), ...m );

// ---- login -----------------------------------------------------------------
function credentials() {
	const txt = fs.readFileSync( path.join( TOOLS, 'shots-login.txt' ), 'utf8' );
	const get = ( k ) => ( txt.match( new RegExp( `^${ k }=(.*)$`, 'm' ) ) || [] )[ 1 ];
	return { user: get( 'user' ), pass: get( 'password' ) };
}

async function context( browser, width ) {
	const statePath = path.join( TOOLS, 'auth-state.json' );
	const ctx = await browser.newContext( {
		viewport: { width, height: 900 },
		ignoreHTTPSErrors: true,
		reducedMotion: 'reduce',
		storageState: fs.existsSync( statePath ) ? statePath : undefined,
	} );
	// No external network: only the shots site and inline data.
	await ctx.route( '**/*', ( route ) => {
		const u = route.request().url();
		if ( u.startsWith( 'data:' ) || u.startsWith( 'blob:' ) ) {
			return route.continue();
		}
		try {
			return new URL( u ).host === HOST ? route.continue() : route.abort();
		} catch {
			return route.abort();
		}
	} );
	const page = await ctx.newPage();
	await page.goto( `${ BASE }/wp-admin/`, { waitUntil: 'domcontentloaded' } );
	if ( page.url().includes( 'wp-login.php' ) ) {
		const c = credentials();
		await page.fill( '#user_login', c.user );
		await page.fill( '#user_pass', c.pass );
		await Promise.all( [ page.waitForNavigation(), page.click( '#wp-submit' ) ] );
		await ctx.storageState( { path: statePath } );
		fs.chmodSync( statePath, 0o600 );
	}
	return { ctx, page };
}

// ---- tour state (WP-QA-d2) ---------------------------------------------------
const TOUR_IDS = [ 'overview', 'review', 'settings', 'logs', 'setup', 'connect', 'budget' ];

/**
 * Writes the screenshot user's tour map through PUT /bbai/v1/ui-state from a logged-in
 * BuddyBot page: `done` for every tour on screen runs (--no-tours, the default), so
 * auto-started popovers never distort the layout checks; `null` (not seen) for --tours runs.
 *
 * @param {Object}  page  Logged-in page.
 * @param {boolean} tours Tour run.
 */
async function setTours( page, tours ) {
	await page.goto( `${ BASE }/wp-admin/admin.php?page=bbai`, { waitUntil: 'domcontentloaded' } );
	await page.waitForFunction( () => window.wp && window.wp.apiFetch, null, { timeout: 15000 } );
	const map = Object.fromEntries( TOUR_IDS.map( ( id ) => [ id, tours ? null : 'done' ] ) );
	await page.evaluate( ( data ) => window.wp.apiFetch( { path: '/bbai/v1/ui-state', method: 'PUT', data: { tours: data } } ), map );
	log( 'tours', tours ? 'reset (not seen)' : 'marked done' );
}

// ---- demo data (filled state, WP-QA-b) ---------------------------------------
/**
 * Runs `wp bbai demo seed [--reset] --format=json` on the shots site through its wp-cli helper
 * (.tools/env.sh, function wpshots) and returns the seeded ids by key. The command refuses on any
 * site without BBAI_DEMO, so this can never fill the dev site.
 */
function seedDemo( reset ) {
	const cmd = `. "${ TOOLS }/env.sh" && wpshots bbai demo seed${ reset ? ' --reset' : '' } --format=json`;
	const out = execFileSync( 'bash', [ '-c', cmd ], { encoding: 'utf8', maxBuffer: 4 * 1024 * 1024 } );
	const line = out.trim().split( '\n' ).reverse().find( ( l ) => l.startsWith( '{' ) );
	if ( ! line ) {
		throw new Error( 'wp bbai demo seed printed no manifest' );
	}
	const m = JSON.parse( line );
	log( 'demo seed', m.seed, JSON.stringify( m.counts ) );
	return m.keys || {};
}

/**
 * Old log rows (WP-QA-d7b-2): seeds four 45-day-old entries on the shots site so the
 * "Delete old entries" dialog has something to delete. The PHP file refuses on any other site.
 */
function seedOldLogs() {
	const cmd = `. "${ TOOLS }/env.sh" && wpshots eval-file "${ path.join( HERE, 'seed-old-logs.php' ) }"`;
	execFileSync( 'bash', [ '-c', cmd ], { encoding: 'utf8', maxBuffer: 4 * 1024 * 1024 } );
	log( 'old log rows seeded (shots site only)' );
}

/**
 * Empty state (WP-QA-d12): removes the demo rows so the review screens have no suggestions.
 * Runs `wp bbai demo clear` on the shots site only (the command refuses elsewhere).
 */
function clearDemo() {
	const cmd = `. "${ TOOLS }/env.sh" && wpshots bbai demo clear`;
	execFileSync( 'bash', [ '-c', cmd ], { encoding: 'utf8', maxBuffer: 4 * 1024 * 1024 } );
	log( 'demo cleared (empty state)' );
}

/**
 * Patches GET /status in the browser so `active_run` is a running analysis (0 of 2 jobs):
 * the empty state with a run in progress, with no database row and no network call.
 *
 * @param {Object} ctx Browser context.
 */
async function fakeActiveRun( ctx ) {
	await ctx.route( /bbai\/v1\/status|bbai%2Fv1%2Fstatus/, async ( route ) => {
		if ( 'GET' !== route.request().method() ) {
			return route.continue();
		}
		try {
			const res = await route.fetch();
			const body = await res.json();
			body.active_run = { id: 1, status: 'running', stage: 'collect', pause_reason: '', jobs_total: 2, jobs_done: 0, jobs_failed: 0, spent_micros: 0, budget_cap_micros: 2000000, message_key: 'run.running' };
			return route.fulfill( { response: res, json: body } );
		} catch {
			return route.continue();
		}
	} );
}

// ---- page helpers ----------------------------------------------------------
const NO_ANIM = `*,*::before,*::after{animation:none!important;transition:none!important;caret-color:transparent!important}`;

async function load( page, url ) {
	// One observer per page: init scripts pile up on every load() of the same page, and each
	// extra observer counted every shift again (later screens showed N times the real CLS).
	if ( ! page.__bbaiClsInit ) {
		page.__bbaiClsInit = true;
		await page.addInitScript( () => {
			window.__bbaiCls = 0;
			window.__bbaiClsSrc = [];
			try {
				new PerformanceObserver( ( list ) => {
					for ( const e of list.getEntries() ) {
						if ( ! e.hadRecentInput ) {
							window.__bbaiCls += e.value;
							// Name the moving nodes (WP-QA-d3) so the report says what shifted.
							for ( const src of e.sources || [] ) {
								const n = src.node && 1 === src.node.nodeType ? src.node : src.node && src.node.parentElement;
								let d = n ? n.tagName.toLowerCase() : '(removed node)';
								const c = n ? ( n.getAttribute( 'class' ) || '' ).trim().split( /\s+/ ).filter( Boolean ).slice( 0, 2 ) : [];
								if ( c.length ) {
									d += '.' + c.join( '.' );
								}
								d += ` y ${ Math.round( src.previousRect.y ) }->${ Math.round( src.currentRect.y ) } h ${ Math.round( src.previousRect.height ) }->${ Math.round( src.currentRect.height ) } (${ Math.round( e.value * 1000 ) / 1000 })`;
								if ( window.__bbaiClsSrc.length < 8 ) {
									window.__bbaiClsSrc.push( d );
								}
							}
						}
					}
				} ).observe( { type: 'layout-shift', buffered: true } );
			} catch {}
		} );
	}
	await page.goto( url, { waitUntil: 'networkidle', timeout: 60000 } );
	await page.addStyleTag( { content: NO_ANIM } ).catch( () => {} );
	// A still frame of the radar blip: the dot with one ring part way through its ping.
	await page.addStyleTag( { content: '.bbai-beacon::before{opacity:.55!important;transform:scale(1.8)!important}' } ).catch( () => {} );
	await page
		.waitForFunction( () => {
			const r = document.getElementById( 'bbai-root' );
			return ! r || r.children.length > 0;
		}, null, { timeout: 15000 } )
		.catch( () => {} );
	await page.waitForLoadState( 'networkidle' ).catch( () => {} );
	await page.waitForTimeout( 2000 ); // CLS window.
}

/* eslint-disable no-undef -- runs in the browser */
function measure( shellPad ) {
	const flags = [];
	const metricsModal = [];
	// Beacon hosts hang over their target's corner by design: leave them out of the overflow
	// checks (their own check below measures them).
	const hide = document.createElement( 'style' );
	hide.textContent = '.bbai-beacon-host{display:none!important}';
	document.head.appendChild( hide );
	const de = document.documentElement;
	if ( de.scrollWidth > de.clientWidth ) {
		flags.push( { check: 'page-overflow', detail: `scrollWidth ${ de.scrollWidth } > clientWidth ${ de.clientWidth }` } );
	}
	const body = document.getElementById( 'wpbody-content' );
	const desc = ( el ) => {
		let s = el.tagName.toLowerCase();
		if ( el.id ) {
			s += '#' + el.id;
		}
		const c = ( el.getAttribute( 'class' ) || '' ).trim().split( /\s+/ ).filter( Boolean ).slice( 0, 3 );
		if ( c.length ) {
			s += '.' + c.join( '.' );
		}
		const t = ( el.textContent || '' ).trim().replace( /\s+/g, ' ' ).slice( 0, 40 );
		return t ? `${ s } "${ t }"` : s;
	};
	if ( body ) {
		let n = 0;
		for ( const el of body.querySelectorAll( '*' ) ) {
			if ( n > 40 ) {
				break;
			}
			const cs = getComputedStyle( el );
			// Skip hidden nodes and form-control internals (radio/checkbox boxes report tiny overflow).
			if ( 'none' === cs.display || 'hidden' === cs.visibility || el.closest( 'svg' ) || el.closest( '.screen-reader-text' ) || el.matches( 'input, .components-checkbox-control__input-container' ) ) {
				continue;
			}
			if ( el.scrollWidth > el.clientWidth + 1 && el.clientWidth > 0 && 'visible' === cs.overflowX ) {
				flags.push( { check: 'text-overflow', detail: `${ desc( el ) } scrollWidth ${ el.scrollWidth } > ${ el.clientWidth }` } );
				n++;
				continue;
			}
			const p = el.parentElement;
			// Positioned elements (popovers, badges) may sit outside their parent by design.
			if ( p && p !== body && 'static' === cs.position ) {
				const r = el.getBoundingClientRect();
				const pr = p.getBoundingClientRect();
				const pcs = getComputedStyle( p );
				if ( r.width > 0 && pr.width > 0 && 'visible' === pcs.overflowX && ( r.left < pr.left - 1 || r.right > pr.right + 1 ) ) {
					flags.push( { check: 'leaves-parent', detail: `${ desc( el ) } [${ Math.round( r.left ) }..${ Math.round( r.right ) }] outside parent [${ Math.round( pr.left ) }..${ Math.round( pr.right ) }]` } );
					n++;
				}
			}
		}
	}
	const root = document.getElementById( 'bbai-root' );
	const shell = root && root.firstElementChild ? root.firstElementChild : root;
	const metrics = { cls: Math.round( ( window.__bbaiCls || 0 ) * 1000 ) / 1000 };
	// Filled in by the beacon check below (px): worst ring-vs-dot centre offset and worst dot-vs-corner distance.
	window.__bbaiConc = 0;
	window.__bbaiCorner = 0;
	if ( shell && body ) {
		const sw = shell.getBoundingClientRect().width;
		const bw = body.getBoundingClientRect().width;
		metrics.shellWidth = Math.round( sw );
		metrics.bodyWidth = Math.round( bw );
		metrics.shellPct = Math.round( ( sw / bw ) * 1000 ) / 10;
		if ( sw < bw - shellPad ) {
			flags.push( { check: 'shell-narrow', detail: `shell ${ Math.round( sw ) }px of #wpbody-content ${ Math.round( bw ) }px (${ metrics.shellPct }%)` } );
		}
		// First selector that matches, in priority order (querySelector with a list returns document order).
		const content = [ '#bbai-settings-panel', '.bbai-settings__panel', 'main', '[role="main"]' ].map( ( q ) => shell.querySelector( q ) ).find( Boolean ) || shell;
		metrics.shellHeight = Math.round( shell.getBoundingClientRect().height );
		metrics.contentLeft = Math.round( content.getBoundingClientRect().left );
		metrics.contentWidth = Math.round( content.getBoundingClientRect().width );
		// Main content column squeezed (e.g. a two-column grid that collapsed) on wide screens.
		if ( content !== shell && window.innerWidth >= 960 && metrics.contentWidth < sw * 0.5 ) {
			flags.push( { check: 'content-narrow', detail: `main content ${ metrics.contentWidth }px of shell ${ Math.round( sw ) }px` } );
		}
	}
	// Form rhythm (WP-QA-d5, D-154): a visible label closer than 4 px to the element above it,
	// and stacked checkboxes closer than 6 px.
	if ( root ) {
		const vis = ( el ) => {
			const r = el.getBoundingClientRect();
			return r.width > 0 && r.height > 0 && ! el.closest( '.screen-reader-text' );
		};
		root.querySelectorAll( 'label, legend, .components-input-control__label' ).forEach( ( el ) => {
			if ( ! vis( el ) || el.closest( '.components-checkbox-control, .components-radio-control__option, .components-toggle-control, .bbai-cards, .bbai-settings__tab, .bbai-review, .bbai-logs__strip' ) ) {
				return;
			}
			let box = el;
			while ( box && ! box.previousElementSibling && box.parentElement && box.parentElement !== root ) {
				box = box.parentElement;
			}
			let prev = box && box.previousElementSibling;
			while ( prev && ! vis( prev ) ) {
				prev = prev.previousElementSibling;
			}
			if ( ! prev ) {
				return;
			}
			const pr = prev.getBoundingClientRect();
			const er = el.getBoundingClientRect();
			const overlapX = Math.min( pr.right, er.right ) > Math.max( pr.left, er.left );
			const gap = Math.round( er.top - pr.bottom );
			if ( overlapX && gap >= -1 && gap < 4 ) {
				flags.push( { check: 'form-label-tight', detail: `${ desc( el ) } "${ el.textContent.trim().slice( 0, 30 ) }" ${ gap }px below ${ desc( prev ) }` } );
			}
		} );
		const boxes = [ ...root.querySelectorAll( '.components-checkbox-control' ) ].filter( vis );
		for ( let i = 1; i < boxes.length; i++ ) {
			const a = boxes[ i - 1 ].getBoundingClientRect();
			const b = boxes[ i ].getBoundingClientRect();
			const gap = Math.round( b.top - a.bottom );
			if ( Math.abs( a.left - b.left ) < 2 && gap >= -1 && gap < 6 ) {
				flags.push( { check: 'checkbox-tight', detail: `${ desc( boxes[ i ] ) } ${ gap }px below the checkbox above` } );
			}
		}
	}
	hide.remove();
	// modal-too-wide (WP-QA-d12b): an open modal frame is at most 800 px wide above 900 px
	// viewports, and its paragraphs run at most about 90 characters per line.
	document.querySelectorAll( '.components-modal__frame' ).forEach( ( f ) => {
		const r = f.getBoundingClientRect();
		if ( window.innerWidth > 900 && r.width > 801 ) {
			flags.push( { check: 'modal-too-wide', detail: `${ desc( f ) } is ${ Math.round( r.width ) }px wide in a ${ window.innerWidth }px viewport` } );
		}
		f.querySelectorAll( 'p, li' ).forEach( ( el ) => {
			const fs = parseFloat( getComputedStyle( el ).fontSize ) || 13;
			const chars = el.getBoundingClientRect().width / ( fs * 0.5 );
			if ( chars > 90 && el.textContent.length > 90 ) {
				flags.push( { check: 'modal-too-wide', detail: `${ desc( el ) } measure about ${ Math.round( chars ) } characters` } );
			}
		} );
		metricsModal.push( Math.round( r.width ) );
	} );
	// ---- WP-QA-d12 checks ------------------------------------------------------------
	if ( root ) {
		const shown = ( el ) => {
			const r = el.getBoundingClientRect();
			const c = getComputedStyle( el );
			return r.width > 0 && r.height > 0 && 'none' !== c.display && 'hidden' !== c.visibility;
		};
		// grid-not-filled: a grid whose tracks end more than 8 px short of its content box
		// (no deliberate max-width), or a flex row with a growing child that does not reach it.
		let gaps = 0;
		for ( const el of root.querySelectorAll( '*' ) ) {
			if ( gaps >= 6 ) {
				break;
			}
			const c = getComputedStyle( el );
			const isGrid = 'grid' === c.display;
			const isFlex = 'flex' === c.display && /^row/.test( c.flexDirection ) && 'nowrap' === c.flexWrap;
			if ( ! ( isGrid || isFlex ) || ! shown( el ) || 'none' !== c.maxWidth || ! /^(normal|stretch|start|flex-start|left)$/.test( c.justifyContent ) ) {
				continue;
			}
			const kids = [ ...el.children ].filter( ( k ) => shown( k ) && ! /^(absolute|fixed)$/.test( getComputedStyle( k ).position ) );
			if ( kids.length < 2 || ( isFlex && ! kids.some( ( k ) => parseFloat( getComputedStyle( k ).flexGrow ) > 0 ) ) ) {
				continue;
			}
			const er = el.getBoundingClientRect();
			const inner = er.right - parseFloat( c.paddingRight ) - parseFloat( c.borderRightWidth );
			let last = Math.max( ...kids.map( ( k ) => k.getBoundingClientRect().right + parseFloat( getComputedStyle( k ).marginRight ) ) );
			if ( isGrid ) {
				// Tracks, not children: an empty trailing track (auto, 0 px) is not a gap.
				const tracks = c.gridTemplateColumns.split( ' ' ).map( parseFloat ).filter( ( n ) => ! Number.isNaN( n ) );
				const left = er.left + parseFloat( c.paddingLeft ) + parseFloat( c.borderLeftWidth );
				if ( tracks.length ) {
					last = Math.max( last, left + tracks.reduce( ( a, b ) => a + b, 0 ) + parseFloat( c.columnGap || 0 ) * ( tracks.length - 1 ) );
				}
			}
			if ( inner - last > 8 ) {
				flags.push( { check: 'grid-not-filled', detail: `${ desc( el ) } children end at ${ Math.round( last ) }, content box at ${ Math.round( inner ) } (${ Math.round( inner - last ) }px blank on the right)` } );
				gaps++;
			}
		}
		// flush-text: a text node whose nearest painted container (border or background) has
		// 0 padding on that side and the text closer than 8 px to that edge.
		const painted = ( el ) => {
			const c = getComputedStyle( el );
			const bg = c.backgroundColor;
			const hasBg = bg && 'transparent' !== bg && ! /rgba\(.*,\s*0\)$/.test( bg );
			// Only a side border or a background can sit against text sideways.
			const hasBorder = [ 'Right', 'Left' ].some( ( d ) => parseFloat( c[ `border${ d }Width` ] ) > 0 && 'none' !== c[ `border${ d }Style` ] );
			return hasBg || hasBorder;
		};
		const SKIP = 'button, input, select, textarea, option, kbd, svg, .screen-reader-text, .components-button, .nav-tab, .nav-tab-wrapper, th, td, [role="tab"], [role="option"], [class*="pill"], [class*="badge"], [class*="chip"]';
		const walker = document.createTreeWalker( root, NodeFilter.SHOW_TEXT );
		let flush = 0;
		while ( walker.nextNode() && flush < 6 ) {
			const t = walker.currentNode;
			if ( ! t.nodeValue.trim() || ! t.parentElement || t.parentElement.closest( SKIP ) || ! shown( t.parentElement ) ) {
				continue;
			}
			let box = t.parentElement;
			while ( box && box !== root && ( ! painted( box ) || 'inline' === getComputedStyle( box ).display ) ) {
				box = box.parentElement;
			}
			if ( ! box || box === root || box.matches( SKIP ) ) {
				continue;
			}
			const bc = getComputedStyle( box );
			const rg = document.createRange();
			rg.selectNodeContents( t );
			const tr = rg.getBoundingClientRect();
			const br = box.getBoundingClientRect();
			if ( ! tr.width ) {
				continue;
			}
			const left = tr.left - br.left;
			const right = br.right - tr.right;
			if ( ( 0 === parseFloat( bc.paddingLeft ) && left < 8 ) || ( 0 === parseFloat( bc.paddingRight ) && right < 8 ) ) {
				flags.push( { check: 'flush-text', detail: `"${ t.nodeValue.trim().slice( 0, 30 ) }" is ${ Math.round( Math.min( left, right ) ) }px from the edge of ${ desc( box ) } (0 padding)` } );
				flush++;
			}
		}
		// filter-row-misaligned (WP-QA-d12): in a filter row the labels share one top, the
		// selects and inputs share one top, and a button shares the controls' top or bottom.
		root.querySelectorAll( '.bbai-filters, .bbai-strip' ).forEach( ( row ) => {
			if ( ! shown( row ) ) {
				return;
			}
			const top = ( el ) => el.getBoundingClientRect().top;
			const labels = [ ...row.querySelectorAll( 'label, .components-base-control__label' ) ].filter( ( l ) => shown( l ) && ! l.closest( '.components-visually-hidden, .screen-reader-text, .components-toggle-control, .components-checkbox-control' ) );
			const ctrls = [ ...row.querySelectorAll( 'select, input:not([type="checkbox"]):not([type="radio"]):not([type="hidden"])' ) ].filter( ( c ) => shown( c ) && ! c.closest( '.screen-reader-text' ) );
			const spread = ( list ) => ( list.length > 1 ? Math.max( ...list.map( top ) ) - Math.min( ...list.map( top ) ) : 0 );
			// Labels wrapped onto their own row (782 px) are compared per visual row.
			const byRow = ( list ) => {
				const rows = [];
				list.forEach( ( el ) => {
					const t = ctrlTop( el );
					const hit = rows.find( ( r ) => Math.abs( r.t - t ) < 40 );
					hit ? hit.items.push( el ) : rows.push( { t, items: [ el ] } );
				} );
				return rows.map( ( r ) => r.items );
			};
			const ctrlTop = ( el ) => {
				const f = el.closest( '.components-base-control, .components-input-control, .bbai-field' ) || el;
				return f.getBoundingClientRect().top;
			};
			const problems = [];
			byRow( ctrls ).forEach( ( rowCtrls ) => {
				const rowLabels = labels.filter( ( l ) => rowCtrls.some( ( c ) => ( l.closest( '.components-base-control, .bbai-field' ) || {} ) === ( c.closest( '.components-base-control, .bbai-field' ) || null ) ) );
				const cs = spread( rowCtrls );
				const ls = spread( rowLabels );
				if ( cs > 2 ) {
					problems.push( `controls tops differ by ${ Math.round( cs ) }px` );
				}
				if ( ls > 2 ) {
					problems.push( `labels tops differ by ${ Math.round( ls ) }px` );
				}
				const lo = Math.min( ...rowCtrls.map( top ) );
				const hi = Math.max( ...rowCtrls.map( ( c ) => c.getBoundingClientRect().bottom ) );
				[ ...row.querySelectorAll( 'button, a.button' ) ].filter( ( b ) => shown( b ) && ! b.closest( '.components-base-control, .screen-reader-text' ) && b.getBoundingClientRect().top < hi && b.getBoundingClientRect().bottom > lo ).forEach( ( b ) => {
					const r = b.getBoundingClientRect();
					if ( Math.abs( r.top - lo ) > 2 && Math.abs( r.bottom - hi ) > 2 ) {
						problems.push( `button "${ ( b.textContent || '' ).trim().slice( 0, 20 ) }" top ${ Math.round( r.top ) } bottom ${ Math.round( r.bottom ) } vs controls ${ Math.round( lo ) }..${ Math.round( hi ) }` );
					}
				} );
			} );
			if ( problems.length ) {
				flags.push( { check: 'filter-row-misaligned', detail: `${ desc( row ) }: ${ problems.join( '; ' ) }` } );
			}
		} );
		// divider-tight (WP-QA-d12): the first content after a divider (a border-top on its
		// container, or a preceding sibling's border-bottom or an hr) starts at least 12 px
		// below the line.
		const firstTop = ( el ) => {
			const w = document.createTreeWalker( el, NodeFilter.SHOW_ELEMENT | NodeFilter.SHOW_TEXT );
			while ( w.nextNode() ) {
				const n = w.currentNode;
				if ( 3 === n.nodeType ) {
					if ( n.nodeValue.trim() && n.parentElement && shown( n.parentElement ) && ! n.parentElement.closest( '.screen-reader-text, .components-visually-hidden' ) ) {
						const rg = document.createRange();
						rg.selectNodeContents( n );
						const r = rg.getBoundingClientRect();
						if ( r.height ) {
							return r.top;
						}
					}
				} else if ( n.matches( 'input, select, textarea, button, img' ) && shown( n ) && ! n.closest( '.screen-reader-text, .components-visually-hidden' ) ) {
					return n.getBoundingClientRect().top;
				}
			}
			return null;
		};
		const isLine = ( c, side ) => parseFloat( c[ `border${ side }Width` ] ) > 0 && 'none' !== c[ `border${ side }Style` ];
		const TIGHT_SKIP = 'table, thead, tbody, tr, td, th, button, input, select, textarea, a, label, summary, .components-button, .nav-tab-wrapper, .nav-tab';
		let tight = 0;
		for ( const el of root.querySelectorAll( '*' ) ) {
			if ( tight >= 8 ) {
				break;
			}
			if ( ! shown( el ) || el.matches( TIGHT_SKIP ) || el.matches( '.bbai-review__statusbar, .bbai-review__bottombar' ) || el.closest( 'table, .bbai-tour, .components-popover' ) ) {
				continue;
			}
			const c = getComputedStyle( el );
			if ( 'static' !== c.position && 'relative' !== c.position && 'sticky' !== c.position ) {
				continue;
			}
			// (a) the element draws a line on top.
			// Dividers only: a top line without a side line (boxed cards are not dividers).
			if ( isLine( c, 'Top' ) && ! isLine( c, 'Left' ) && ! isLine( c, 'Right' ) ) {
				const line = el.getBoundingClientRect().top + parseFloat( c.borderTopWidth );
				const t = firstTop( el );
				if ( null !== t && t - line < 12 ) {
					flags.push( { check: 'divider-tight', detail: `${ desc( el ) } content starts ${ Math.round( t - line ) }px below its top border (padding-top ${ c.paddingTop })` } );
					tight++;
					continue;
				}
			}
			// (b) the previous visible sibling draws the line below it (or is an hr).
			let prev = el.previousElementSibling;
			while ( prev && ! shown( prev ) ) {
				prev = prev.previousElementSibling;
			}
			if ( prev ) {
				const pc = getComputedStyle( prev );
				const pb = prev.getBoundingClientRect();
				const eb = el.getBoundingClientRect();
				// Same column: the divider must lie above the element, overlapping it sideways.
				const above = pb.bottom <= eb.top + 1 && Math.min( pb.right, eb.right ) > Math.max( pb.left, eb.left );
				if ( above && ( 'HR' === prev.tagName || ( isLine( pc, 'Bottom' ) && ! isLine( pc, 'Left' ) && ! prev.matches( TIGHT_SKIP ) ) ) ) {
					const line = prev.getBoundingClientRect().bottom - ( 'HR' === prev.tagName ? 0 : parseFloat( pc.borderBottomWidth ) );
					const t = firstTop( el );
					if ( null !== t && t - line < 12 ) {
						flags.push( { check: 'divider-tight', detail: `${ desc( el ) } content starts ${ Math.round( t - line ) }px below the divider above (padding-top ${ c.paddingTop }, margin-top ${ c.marginTop })` } );
						tight++;
					}
				}
			}
		}
		// row-centres-misaligned (WP-QA-d12b): the visual centres of the visible children of a
		// flex row (text: the text line's box; controls: the border box) lie within 2 px.
		const vcentre = ( el ) => {
			const rects = [];
			const w = document.createTreeWalker( el, NodeFilter.SHOW_TEXT );
			while ( w.nextNode() ) {
				const t = w.currentNode;
				if ( t.nodeValue.trim() && t.parentElement && shown( t.parentElement ) && ! t.parentElement.closest( '.screen-reader-text, .components-visually-hidden' ) ) {
					const rg = document.createRange();
					rg.selectNodeContents( t );
					const r = rg.getBoundingClientRect();
					if ( r.height ) {
						rects.push( r );
					}
				}
			}
			if ( ! rects.length ) {
				const r = el.getBoundingClientRect();
				return { c: r.top + r.height / 2, multi: false };
			}
			const top = Math.min( ...rects.map( ( r ) => r.top ) );
			const bot = Math.max( ...rects.map( ( r ) => r.bottom ) );
			return { c: ( top + bot ) / 2, multi: bot - top > 2.2 * Math.min( ...rects.map( ( r ) => r.height ) ) };
		};
		let rc = 0;
		for ( const row of root.querySelectorAll( '*' ) ) {
			if ( rc >= 8 ) {
				break;
			}
			const c = getComputedStyle( row );
			if ( ! /flex$/.test( c.display ) || ! /^row/.test( c.flexDirection ) || ! /^(center|normal|stretch|flex-end|end)$/.test( c.alignItems ) || ( /end$/.test( c.alignItems ) && row.querySelector( 'label:not(.components-visually-hidden), .components-base-control__label' ) ) || ! shown( row ) || row.closest( 'table, .bbai-tour, .components-popover, .bbai-beacon-host' ) ) {
				continue;
			}
			const kids = [ ...row.children ].filter( ( k ) => shown( k ) && ! /^(absolute|fixed)$/.test( getComputedStyle( k ).position ) && ! k.closest( '.screen-reader-text' ) );
			// Tab strips sit on their rule on purpose (the head row bottom-aligns them).
			if ( kids.length < 2 || kids.some( ( k ) => k.matches( '.nav-tab-wrapper' ) ) ) {
				continue;
			}
			// Lines of a wrapping row: children whose boxes overlap vertically.
			const lines = [];
			kids.forEach( ( k ) => {
				const r = k.getBoundingClientRect();
				const hit = lines.find( ( l ) => r.top < l.bottom - 1 && r.bottom > l.top + 1 );
				if ( hit ) {
					hit.items.push( k );
					hit.top = Math.min( hit.top, r.top );
					hit.bottom = Math.max( hit.bottom, r.bottom );
				} else {
					lines.push( { top: r.top, bottom: r.bottom, items: [ k ] } );
				}
			} );
			for ( const l of lines ) {
				if ( l.items.length < 2 ) {
					continue;
				}
				const cs = l.items.map( vcentre );
				if ( cs.some( ( x ) => x.multi ) ) {
					continue;
				}
				const vals = cs.map( ( x ) => x.c );
				const spreadC = Math.max( ...vals ) - Math.min( ...vals );
				if ( spreadC > 2 ) {
					flags.push( { check: 'row-centres-misaligned', detail: `${ desc( row ) }: centres differ by ${ spreadC.toFixed( 1 ) }px (${ l.items.map( ( k, i ) => `${ desc( k ).slice( 0, 40 ) } @${ vals[ i ].toFixed( 1 ) }` ).join( ' | ' ) })` } );
					rc++;
					break;
				}
			}
		}
		// word-broken (WP-21c): a word whose letters sit on more than one line, i.e. the line
		// break fell inside the word because its box is narrower than the word. Breaks after a
		// hyphen or slash are allowed, so words are cut into segments there first.
		let broken = 0;
		const w3 = document.createTreeWalker( root, NodeFilter.SHOW_TEXT );
		while ( w3.nextNode() && broken < 12 ) {
			const t = w3.currentNode;
			const host = t.parentElement;
			if ( ! t.nodeValue.trim() || ! host || ! shown( host ) || host.closest( 'script, style, svg, option, textarea, .screen-reader-text, .components-visually-hidden, .bbai-beacon-host' ) ) {
				continue;
			}
			const whole = document.createRange();
			whole.selectNodeContents( t );
			if ( new Set( [ ...whole.getClientRects() ].map( ( r ) => Math.round( r.top ) ) ).size < 2 ) {
				continue; // Single line: nothing can be broken.
			}
			for ( const m of t.nodeValue.matchAll( /\S+/g ) ) {
				const parts = m[ 0 ].split( /(?<=[-\u2010\u2013\/])/ );
				let at = m.index;
				for ( const part of parts ) {
					const rg = document.createRange();
					rg.setStart( t, at );
					rg.setEnd( t, at + part.length );
					at += part.length;
					const rows = new Set( [ ...rg.getClientRects() ].filter( ( r ) => r.width > 0 ).map( ( r ) => Math.round( r.top ) ) );
					if ( part.length > 2 && rows.size > 1 ) {
						flags.push( { check: 'word-broken', detail: `"${ m[ 0 ].slice( 0, 30 ) }" breaks inside the word over ${ rows.size } lines in ${ desc( host ) } (width ${ Math.round( host.getBoundingClientRect().width ) }px)` } );
						broken++;
						break;
					}
				}
			}
		}
		// tab-row-wrapped: tabs of one tab strip must share one top.
		root.querySelectorAll( '.nav-tab-wrapper' ).forEach( ( nav ) => {
			const tabs = [ ...nav.querySelectorAll( ':scope > .nav-tab' ) ].filter( shown );
			if ( tabs.length > 1 ) {
				const tops = tabs.map( ( t ) => t.offsetTop );
				if ( Math.max( ...tops ) - Math.min( ...tops ) > 2 ) {
					flags.push( { check: 'tab-row-wrapped', detail: `${ desc( nav ) } tabs tops ${ tops.join( ',' ) }` } );
				}
			}
		} );
		// beacon-detached: the dot's centre sits within 12 px of a corner of its target
		// (24 px when flipped inside at the viewport edge), stays in the viewport, and does
		// not cover any text.
		const dots = [ ...root.querySelectorAll( '.bbai-beacon' ) ].filter( shown );
		if ( dots.length ) {
			const texts = [];
			const w2 = document.createTreeWalker( root, NodeFilter.SHOW_TEXT );
			while ( w2.nextNode() ) {
				const t = w2.currentNode;
				if ( t.nodeValue.trim() && t.parentElement && shown( t.parentElement ) && ! t.parentElement.closest( '.bbai-beacon, .screen-reader-text, .components-visually-hidden, option' ) ) {
					const rg = document.createRange();
					rg.selectNodeContents( t );
					texts.push( [ t, rg.getBoundingClientRect() ] );
				}
			}
			dots.forEach( ( b ) => {
				const host = b.parentElement;
				const dot = b.querySelector( '.bbai-beacon__ring' ) || b;
				const d = dot.getBoundingClientRect();
				const cx = d.left + d.width / 2;
				const cy = d.top + d.height / 2;
				const targets = host.classList.contains( 'bbai-beacon-host--tab' ) ? [ ...host.parentElement.querySelectorAll( ':scope > [data-bbai-tour], :scope > .nav-tab, :scope > input, :scope > select, :scope > textarea' ) ] : [ host.parentElement ];
				const flipped = host.classList.contains( 'bbai-beacon-host--flip' );
				let best = Infinity;
				targets.forEach( ( tg ) => {
					const r = tg.getBoundingClientRect();
					[ [ r.left, r.top ], [ r.right, r.top ], [ r.left, r.bottom ], [ r.right, r.bottom ] ].forEach( ( [ x, y ] ) => {
						best = Math.min( best, Math.hypot( cx - x, cy - y ) );
					} );
				} );
				// beacon-not-concentric (WP-QA-d12b): the dot and both ring layers share one centre
				// (pseudo geometry from computed styles; animations are frozen, so this is progress 0).
				const bb = b.getBoundingClientRect();
				const dc = [ d.left + d.width / 2 - bb.left, d.top + d.height / 2 - bb.top ];
				[ '::before', '::after' ].forEach( ( ps ) => {
					const q = getComputedStyle( b, ps );
					let w = parseFloat( q.width );
					let h = parseFloat( q.height );
					if ( 'border-box' !== q.boxSizing ) {
						w += parseFloat( q.borderLeftWidth ) * 2;
						h += parseFloat( q.borderTopWidth ) * 2;
					}
					const cx = parseFloat( q.left ) + parseFloat( q.marginLeft ) + w / 2;
					const cy = parseFloat( q.top ) + parseFloat( q.marginTop ) + h / 2;
					const [ ox, oy ] = q.transformOrigin.split( ' ' ).map( parseFloat );
					const bad = Number.isNaN( cx ) || Number.isNaN( cy ) || Math.abs( cx - dc[ 0 ] ) > 0.5 || Math.abs( cy - dc[ 1 ] ) > 0.5 || Math.abs( ox - w / 2 ) > 0.5 || Math.abs( oy - h / 2 ) > 0.5;
					window.__bbaiConc = Math.max( window.__bbaiConc || 0, Math.abs( cx - dc[ 0 ] ), Math.abs( cy - dc[ 1 ] ) );
					if ( bad ) {
						flags.push( { check: 'beacon-not-concentric', detail: `${ ps } centre (${ cx.toFixed( 1 ) }, ${ cy.toFixed( 1 ) }) vs dot (${ dc[ 0 ].toFixed( 1 ) }, ${ dc[ 1 ].toFixed( 1 ) }), transform-origin ${ q.transformOrigin }` } );
					}
				} );
				window.__bbaiCorner = Math.max( window.__bbaiCorner || 0, flipped ? 0 : best );
				if ( best > ( flipped ? 24 : 2 ) ) {
					flags.push( { check: 'beacon-detached', detail: `${ desc( host.parentElement ) } beacon centre ${ Math.round( best ) }px from the target corner` } );
				}
				if ( d.left < 0 || d.right > window.innerWidth ) {
					flags.push( { check: 'beacon-detached', detail: `${ desc( host.parentElement ) } beacon outside the viewport [${ Math.round( d.left ) }..${ Math.round( d.right ) }]` } );
				}
				for ( const [ t, r ] of texts ) {
					if ( r.right > d.left && r.left < d.right && r.bottom > d.top && r.top < d.bottom ) {
						flags.push( { check: 'beacon-detached', detail: `beacon covers text "${ t.nodeValue.trim().slice( 0, 30 ) }"` } );
						break;
					}
				}
			} );
		}
	}
	if ( metrics.cls > 0.05 ) {
		const src = ( window.__bbaiClsSrc || [] ).join( '; ' );
		flags.push( { check: 'layout-shift', detail: `CLS ${ metrics.cls } > 0.05${ src ? ': ' + src : '' }` } );
	}
	if ( metricsModal.length ) {
		metrics.modalWidth = metricsModal[ 0 ];
	}
	metrics.beaconConcentricMax = Math.round( ( window.__bbaiConc || 0 ) * 100 ) / 100;
	metrics.beaconCornerMax = Math.round( ( window.__bbaiCorner || 0 ) * 100 ) / 100;
	return { flags, metrics };
}

function measureTour() {
	const d = document.querySelector( '.bbai-tour__dialog' ) || document.querySelector( '.bbai-tour' );
	if ( ! d ) {
		return null;
	}
	const r = d.getBoundingClientRect();
	const over = [];
	const pop = d.closest( '.components-popover__content' );
	for ( const el of [ ...( pop ? [ pop ] : [] ), d, ...d.querySelectorAll( '*' ) ] ) {
		// Form control internals (checkbox boxes) report tiny scroll overflow by design.
		if ( el.matches( 'input, svg, svg *, .components-checkbox-control__input-container' ) ) {
			continue;
		}
		if ( el.scrollHeight > el.clientHeight + 1 && el.clientHeight > 0 && /(auto|scroll|hidden)/.test( getComputedStyle( el ).overflowY ) ) {
			over.push( `${ el.tagName.toLowerCase() }.${ ( el.getAttribute( 'class' ) || '' ).split( ' ' )[ 0 ] } clipped ${ el.scrollHeight }>${ el.clientHeight } tall` );
		}
		if ( el.scrollWidth > el.clientWidth + 1 && el.clientWidth > 0 && 'visible' === getComputedStyle( el ).overflowX ) {
			over.push( `${ el.tagName.toLowerCase() }.${ ( el.getAttribute( 'class' ) || '' ).split( ' ' )[ 0 ] } ${ el.scrollWidth }>${ el.clientWidth }` );
		}
		const er = el.getBoundingClientRect();
		if ( el !== d && er.width > 0 && ( er.right > r.right + 1 || er.left < r.left - 1 ) ) {
			over.push( `${ el.tagName.toLowerCase() }.${ ( el.getAttribute( 'class' ) || '' ).split( ' ' )[ 0 ] } leaves box` );
		}
	}
	return {
		width: Math.round( r.width ),
		height: Math.round( r.height ),
		left: Math.round( r.left ),
		top: Math.round( r.top ),
		inViewport: r.left >= 0 && r.top >= 0 && r.right <= window.innerWidth && r.bottom <= window.innerHeight,
		overflow: over.slice( 0, 10 ),
	};
}
/* eslint-enable no-undef */

function tourFlags( tour ) {
	const flags = [];
	if ( ! tour ) {
		return flags;
	}
	if ( tour.width < 280 ) {
		flags.push( { check: 'tour-narrow', detail: `popover ${ tour.width }px wide` } );
	}
	tour.overflow.forEach( ( o ) => flags.push( { check: 'tour-text-overflow', detail: o } ) );
	if ( ! tour.inViewport ) {
		flags.push( { check: 'tour-off-viewport', detail: `at ${ tour.left },${ tour.top } size ${ tour.width }x${ tour.height }` } );
	}
	return flags;
}

async function suggestionId( page ) {
	return page
		.evaluate( async () => {
			if ( ! window.wp || ! window.wp.apiFetch ) {
				return null;
			}
			try {
				const r = await window.wp.apiFetch( { path: '/bbai/v1/suggestions?per_page=1' } );
				const list = Array.isArray( r ) ? r : ( r && ( r.items || r.suggestions ) ) || [];
				return list.length ? list[ 0 ].id : null;
			} catch {
				return null;
			}
		} )
		.catch( () => null );
}

// ---- report ----------------------------------------------------------------
function writeReport( dir, results, mode ) {
	const stamp = new Date().toISOString().replace( /[:.]/g, '-' ).slice( 0, 19 );
	const base = path.join( dir, `layout-report-${ mode }` );
	let prev = [];
	if ( fs.existsSync( base + '.json' ) ) {
		try {
			prev = JSON.parse( fs.readFileSync( base + '.json', 'utf8' ) ).results || [];
		} catch {}
	}
	const keyOf = ( r ) => `${ r.screen }@${ r.width }`;
	const merged = new Map( prev.map( ( r ) => [ keyOf( r ), r ] ) );
	results.forEach( ( r ) => merged.set( keyOf( r ), r ) );
	const all = [ ...merged.values() ].sort( ( a, b ) => keyOf( a ).localeCompare( keyOf( b ) ) );

	// (e) Settings: compare each section with the first at the same width.
	if ( 'screens' === mode ) {
		for ( const w of WIDTHS ) {
			const s = all.filter( ( r ) => r.screen.startsWith( 'settings-' ) && r.width === w && r.metrics );
			const first = s.find( ( r ) => 'settings-conn' === r.screen ) || s[ 0 ];
			s.forEach( ( r ) => {
				r.flags = ( r.flags || [] ).filter( ( f ) => 'settings-jump' !== f.check );
				if ( r === first || ! first ) {
					return;
				}
				const dl = r.metrics.contentLeft - first.metrics.contentLeft;
				const dw = r.metrics.contentWidth - first.metrics.contentWidth;
				const dsw = r.metrics.shellWidth - first.metrics.shellWidth;
				if ( Math.abs( dl ) > 1 || Math.abs( dw ) > 1 || Math.abs( dsw ) > 1 ) {
					r.flags.push( { check: 'settings-jump', detail: `vs ${ first.screen }: content left ${ dl > 0 ? '+' : '' }${ dl }px, content width ${ dw > 0 ? '+' : '' }${ dw }px, shell width ${ dsw > 0 ? '+' : '' }${ dsw }px (height ${ r.metrics.shellHeight } vs ${ first.metrics.shellHeight })` } );
				}
			} );
		}
	}
	fs.writeFileSync( base + '.json', JSON.stringify( { updated: stamp, mode, results: all }, null, '\t' ) );
	const lines = [ `# Layout report (${ mode })`, '', `Updated ${ stamp }. Flags are warnings.`, '' ];
	for ( const r of all ) {
		const f = r.flags || [];
		const m = r.metrics || r.tour || {};
		lines.push( `## ${ r.screen } @ ${ r.width } (${ f.length } flag${ 1 === f.length ? '' : 's' })`, '', '`' + JSON.stringify( m ) + '`', '' );
		f.forEach( ( x ) => lines.push( `- **${ x.check }**: ${ x.detail }` ) );
		lines.push( '' );
	}
	fs.writeFileSync( base + '.md', lines.join( '\n' ) );
	const pngs = fs.readdirSync( dir ).filter( ( x ) => x.endsWith( '.png' ) ).sort();
	fs.writeFileSync( path.join( dir, 'INDEX.md' ), [ `# Screenshots (${ path.basename( dir ) })`, '', `${ pngs.length } PNGs. Reports: layout-report-screens.md, layout-report-tours.md.`, '', ...pngs.map( ( p ) => `- [${ p }](${ p })` ), '' ].join( '\n' ) );
}

/**
 * Newest cached headless shell (no browser download). BBAI_CHROME overrides; undefined lets
 * Playwright use its own pinned build.
 */
function headlessShell() {
	if ( process.env.BBAI_CHROME ) {
		return process.env.BBAI_CHROME;
	}
	const cache = path.join( process.env.HOME || '', 'Library/Caches/ms-playwright' );
	const dirs = fs.existsSync( cache ) ? fs.readdirSync( cache ).filter( ( d ) => d.startsWith( 'chromium_headless_shell-' ) ).sort( ( a, b ) => Number( b.split( '-' )[ 1 ] ) - Number( a.split( '-' )[ 1 ] ) ) : [];
	for ( const d of dirs ) {
		for ( const arch of [ 'chrome-headless-shell-mac-arm64', 'chrome-headless-shell-mac-x64' ] ) {
			const exe = path.join( cache, d, arch, 'chrome-headless-shell' );
			if ( fs.existsSync( exe ) ) {
				return exe;
			}
		}
	}
	return undefined;
}

// ---- mockups (WP-QA-c) -------------------------------------------------------
/**
 * Chosen design-lab options (DECISIONS D-028..D-032). Static local HTML files: opened over
 * file:// in a fresh context with every http(s) request aborted (no login, no network).
 */
const MOCKUPS = [
	{ name: 'settings', file: 'settings-budget/option-3.html' },
	{ name: 'onboarding', file: 'onboarding/option-3.html' },
	{ name: 'dashboard', file: 'dashboard/option-1.html' },
	{ name: 'dashboard-drawer', file: 'dashboard/option-5.html' },
	{ name: 'logs', file: 'log-viewer/option-1.html' },
	{ name: 'review', file: 'review-workspace/option-3.html' },
];

async function shootMockups( args ) {
	const dir = path.join( PLAN, 'build/screenshots/qa/mockups' );
	fs.mkdirSync( dir, { recursive: true } );
	const items = args.only ? MOCKUPS.filter( ( m ) => m.name === args.only ) : MOCKUPS;
	if ( ! items.length ) {
		throw new Error( `--only ${ args.only } matches no mockup (${ MOCKUPS.map( ( m ) => m.name ).join( ', ' ) })` );
	}
	const browser = await chromium.launch( { headless: true, executablePath: headlessShell() } );
	try {
		for ( const width of args.width ? [ args.width ] : WIDTHS ) {
			const ctx = await browser.newContext( { viewport: { width, height: 900 }, reducedMotion: 'reduce' } );
			await ctx.route( '**/*', ( route ) => ( /^(file|data|blob):/.test( route.request().url() ) ? route.continue() : route.abort() ) );
			const page = await ctx.newPage();
			for ( const m of items ) {
				const out = path.join( dir, `${ m.name }-${ width }.png` );
				await page.goto( 'file://' + path.join( PLAN, 'design-lab', m.file ), { waitUntil: 'load' } );
				await page.addStyleTag( { content: NO_ANIM } ).catch( () => {} );
				await page.waitForTimeout( 500 );
				await page.screenshot( { path: out, fullPage: true } );
				log( 'mockup', path.basename( out ) );
			}
			await ctx.close();
		}
	} finally {
		await browser.close();
	}
	const pngs = fs.readdirSync( dir ).filter( ( x ) => x.endsWith( '.png' ) ).sort();
	fs.writeFileSync( path.join( dir, 'INDEX.md' ), [ '# Mockup screenshots (chosen designs, D-028..D-032)', '', ...MOCKUPS.map( ( m ) => `- ${ m.name }: design-lab/${ m.file }` ), '', ...pngs.map( ( p ) => `- [${ p }](${ p })` ), '' ].join( '\n' ) );
}

// ---- main ------------------------------------------------------------------
async function main() {
	const args = parseArgs( process.argv.slice( 2 ) );
	if ( args.mockups ) {
		await shootMockups( args );
		return;
	}
	const list = JSON.parse( fs.readFileSync( path.join( HERE, 'screens.json' ), 'utf8' ) );
	const dir = path.join( PLAN, 'build/screenshots/qa', args.out || args.state );
	const emptyState = args.state.startsWith( 'empty' );
	fs.mkdirSync( dir, { recursive: true } );
	const widths = args.width ? [ args.width ] : [ ...WIDTHS, ...WIDE_WIDTHS ];
	const wide = ( s ) => 'review' === s.group || emptyState;
	// Entries with a `state` only run in that state (the seeded detail screens need `filled`).
	// Empty states run the review group only (the other screens do not differ), and their PNGs
	// carry the state in the name.
	const base = args.tours ? list.tours.map( ( t ) => ( { ...t, name: `tour-${ t.id }`, group: 'tours' } ) ) : list.screens;
	const pool = base
		.filter( ( s ) => ( ! s.state || s.state === args.state ) && ( ! emptyState || 'review' === s.group ) )
		.map( ( s ) => ( emptyState ? { ...s, name: `${ s.name }-${ args.state }` } : s ) );
	// --only: an exact screen name (or tour id) wins; otherwise a group name.
	const exact = pool.filter( ( s ) => s.name === args.only || s.id === args.only );
	const items = ! args.only ? pool : exact.length ? exact : pool.filter( ( s ) => s.group === args.only );
	if ( ! items.length ) {
		throw new Error( `--only ${ args.only } matches no screen or group` );
	}
	const srcMtime = Math.max( ...[ 'app/Advisor/assets/build', 'tests/visual/shots.mjs' ].map( ( p ) => {
		try {
			return fs.statSync( path.join( PLUGIN, p ) ).mtimeMs;
		} catch {
			return 0;
		}
	} ) );
	if ( emptyState ) {
		clearDemo();
	}
	const demo = 'filled' === args.state ? seedDemo( args.reset ) : {};
	if ( items.some( ( s ) => 'old-logs' === s.seed ) ) {
		seedOldLogs();
	}
	const browser = await chromium.launch( { headless: true, executablePath: headlessShell() } );
	const results = [];
	try {
		for ( const width of widths ) {
			if ( WIDE_WIDTHS.includes( width ) && ! items.some( ( s ) => wide( s ) || ( s.widths && s.widths.includes( width ) ) ) ) {
				continue;
			}
			const { ctx, page } = await context( browser, width );
			if ( 'empty-run' === args.state ) {
				await fakeActiveRun( ctx );
			}
			await setTours( page, args.tours || args.toursOn );
			// Filled state: the seeded long-title edit is the default detail screen.
			let sid = demo.suggestion_long;
			for ( const s of items ) {
				if ( WIDE_WIDTHS.includes( width ) && ! wide( s ) && ! ( s.widths && s.widths.includes( width ) ) ) {
					continue;
				}
				if ( s.widths && ! s.widths.includes( width ) ) {
					continue;
				}
				const out = path.join( dir, `${ s.name }-${ width }.png` );
				if ( args.resume && fs.existsSync( out ) && fs.statSync( out ).mtimeMs > srcMtime ) {
					log( 'skip (resume)', path.basename( out ) );
					continue;
				}
				let p = s.path.replace( /\{demo:([a-z_]+)\}/g, ( x, k ) => encodeURIComponent( demo[ k ] || '' ) );
				if ( /[?&]suggestion=(&|$)/.test( p ) ) {
					log( 'skip (no seeded id)', s.name, width );
					continue;
				}
				if ( s.needs ) {
					if ( undefined === sid ) {
						await load( page, `${ BASE }/wp-admin/admin.php?page=bbai-review` );
						sid = await suggestionId( page );
					}
					if ( ! sid ) {
						log( 'skip (no suggestion)', s.name, width );
						continue;
					}
					p = p.replace( '{suggestion}', encodeURIComponent( sid ) );
				}
				await load( page, `${ BASE }/wp-admin/${ p }` );
				// Modals (WP-QA-d12b): open by clicking the named buttons in turn. A step is a button
				// name, { selector } (a CSS selector, e.g. the admin bar bell) or { select, value }
				// (a labelled select, WP-QA-d7b-2).
				for ( const step of s.click || [] ) {
					if ( 'string' === typeof step ) {
						await page.getByRole( 'button', { name: step } ).first().click( { timeout: 10000 } ).catch( () => log( 'no button', step ) );
					} else if ( step.selector ) {
						await page.locator( step.selector ).first().click( { timeout: 10000 } ).catch( () => log( 'no element', step.selector ) );
					} else if ( step.select ) {
						await page.getByLabel( step.select ).first().selectOption( step.value ).catch( () => log( 'no select', step.select ) );
					}
					await page.waitForTimeout( 800 );
				}
				if ( args.tours ) {
					let open = await page.$( '.bbai-tour__dialog' );
					if ( ! open ) {
						const beacon = await page.$( 'button[aria-label^="Show tip"]' );
						if ( beacon ) {
							await beacon.click();
							await page.waitForSelector( '.bbai-tour__dialog', { timeout: 5000 } ).catch( () => {} );
							open = await page.$( '.bbai-tour__dialog' );
						}
					}
					const tour = await page.evaluate( measureTour );
					const flags = tourFlags( tour );
					if ( ! tour ) {
						flags.push( { check: 'tour-missing', detail: 'no popover opened' } );
						await page.screenshot( { path: out } );
					} else {
						await page.screenshot( { path: out } );
						await ( await page.$( '.bbai-tour__dialog' ) ).screenshot( { path: out.replace( /\.png$/, '-popover.png' ) } ).catch( () => {} );
					}
					results.push( { screen: s.name, width, url: p, tour, flags } );
				} else {
					// Measure first: a full-page capture resizes the viewport and adds layout shift.
					const m = await page.evaluate( measure, SHELL_PAD );
					await page.screenshot( { path: out, fullPage: true } );
					const tour = await page.evaluate( measureTour );
					if ( tour ) {
						m.metrics.tour = tour;
						m.flags.push( ...tourFlags( tour ) );
					}
					results.push( { screen: s.name, width, url: p, ...m } );
				}
				log( 'shot', path.basename( out ), `${ results[ results.length - 1 ].flags.length } flags` );
			}
			await ctx.close();
		}
	} finally {
		await browser.close();
		if ( results.length ) {
			writeReport( dir, results, args.tours ? 'tours' : 'screens' );
		}
	}
	log( 'done', results.length, 'shots ->', dir );
}

main().catch( ( e ) => {
	console.error( e );
	process.exit( 1 );
} );
