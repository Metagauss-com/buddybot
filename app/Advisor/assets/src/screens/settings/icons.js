/**
 * Section list icons (WP-QA-d4, DQ-02): 16 px inline line icons, no external assets.
 * Decorative: the tab text names the section.
 */

const PATHS = {
	link: 'M6.5 9.5l3-3M7 4.5l1.2-1.2a2.5 2.5 0 013.5 3.5L10.5 8M9 11.5l-1.2 1.2a2.5 2.5 0 01-3.5-3.5L5.5 8',
	coin: 'M8 1.75a6.25 6.25 0 100 12.5 6.25 6.25 0 000-12.5zM10 6.2c-.3-.6-1-1-2-1s-1.9.5-1.9 1.3c0 1.8 3.9.9 3.9 2.8 0 .8-.9 1.4-2 1.4s-1.8-.4-2.1-1.1M8 4v1.2M8 10.7V12',
	clock: 'M8 1.75a6.25 6.25 0 100 12.5 6.25 6.25 0 000-12.5zM8 4.5V8l2.5 1.5',
	person: 'M8 2.25a2.75 2.75 0 100 5.5 2.75 2.75 0 000-5.5zM2.75 14c.4-2.6 2.6-4.25 5.25-4.25S12.85 11.4 13.25 14',
	lines: 'M2.5 4.5h11M2.5 8h11M2.5 11.5h7',
	checkbox: 'M2.75 2.75h10.5v10.5H2.75zM5.25 8.25l2 2 3.75-4.25',
	mail: 'M2 3.75h12v8.5H2zM2.25 4l5.75 4.75L13.75 4',
	lock: 'M3.25 7.25h9.5v6.5h-9.5zM5.25 7.25V5a2.75 2.75 0 015.5 0v2.25',
	flag: 'M3.5 14.5v-12M3.5 2.75h8.5l-1.75 3 1.75 3H3.5',
};

/**
 * @param {Object} props
 * @param {string} props.name Key of PATHS.
 * @return {Element|null} Icon.
 */
export default function SectionIcon( { name } ) {
	if ( ! PATHS[ name ] ) {
		return null;
	}
	return (
		<svg
			className="bbai-settings__tab-icon"
			width="16"
			height="16"
			viewBox="0 0 16 16"
			fill="none"
			stroke="currentColor"
			strokeWidth="1.5"
			strokeLinecap="round"
			strokeLinejoin="round"
			aria-hidden="true"
			focusable="false"
		>
			<path d={ PATHS[ name ] } />
		</svg>
	);
}
