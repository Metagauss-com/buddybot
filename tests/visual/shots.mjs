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
const STATES = [ 'start', 'filled' ];
const CLS_LIMIT = 0.05;
const SHELL_PAD = 40; // Allowed gap (px) between shell width and #wpbody-content.

// ---- arguments -------------------------------------------------------------
function parseArgs( argv ) {
	const a = { state: 'start', only: null, width: null, resume: false, tours: false, reset: true, mockups: false };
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
	if ( metrics.cls > 0.05 ) {
		const src = ( window.__bbaiClsSrc || [] ).join( '; ' );
		flags.push( { check: 'layout-shift', detail: `CLS ${ metrics.cls } > 0.05${ src ? ': ' + src : '' }` } );
	}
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
	const dir = path.join( PLAN, 'build/screenshots/qa', args.state );
	fs.mkdirSync( dir, { recursive: true } );
	const widths = args.width ? [ args.width ] : WIDTHS;
	// Entries with a `state` only run in that state (the seeded detail screens need `filled`).
	const pool = ( args.tours ? list.tours.map( ( t ) => ( { ...t, name: `tour-${ t.id }`, group: 'tours' } ) ) : list.screens ).filter( ( s ) => ! s.state || s.state === args.state );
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
	const demo = 'filled' === args.state ? seedDemo( args.reset ) : {};
	const browser = await chromium.launch( { headless: true, executablePath: headlessShell() } );
	const results = [];
	try {
		for ( const width of widths ) {
			const { ctx, page } = await context( browser, width );
			if ( width === widths[ 0 ] ) {
				await setTours( page, args.tours );
			}
			// Filled state: the seeded long-title edit is the default detail screen.
			let sid = demo.suggestion_long;
			for ( const s of items ) {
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
