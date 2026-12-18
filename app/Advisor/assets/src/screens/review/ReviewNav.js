/**
 * Review nav tabs (WP-19d): Review (workspace), All suggestions (list), Results, History.
 * Plain links (`nav-tab-wrapper`); a click switches the view in place (replaceState).
 */
import { __ } from '@wordpress/i18n';

/**
 * Tab labels.
 *
 * @return {Array<{view:string,label:string}>} Tabs.
 */
export function navTabs() {
	return [
		{
			view: 'workspace',
			label: __(
				'Review',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		},
		{
			view: 'list',
			label: __(
				'All suggestions',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		},
		{
			view: 'results',
			label: __(
				'Results',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		},
		{
			view: 'history',
			label: __(
				'History',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		},
	];
}

export default function ReviewNav( { view, onChange } ) {
	return (
		<nav
			id="bbai-review-nav"
			className="nav-tab-wrapper bbai-review-nav"
			aria-label={ __(
				'Review views',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			) }
		>
			{ navTabs().map( ( t ) => {
				const active = t.view === view;
				return (
					<a
						key={ t.view }
						href={
							'?page=bbai-review' +
							( t.view === 'workspace' ? '' : '&view=' + t.view )
						}
						className={
							'nav-tab' + ( active ? ' nav-tab-active' : '' )
						}
						aria-current={ active ? 'page' : undefined }
						onClick={ ( e ) => {
							e.preventDefault();
							onChange( t.view );
						} }
					>
						{ t.label }
					</a>
				);
			} ) }
		</nav>
	);
}
