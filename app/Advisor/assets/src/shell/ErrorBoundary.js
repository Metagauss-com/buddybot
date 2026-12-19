/**
 * Catches render errors: shows g.err.generic and logs the message once to /logs/client.
 */
import { Component } from '@wordpress/element';
import { Notice } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

export default class ErrorBoundary extends Component {
	constructor( props ) {
		super( props );
		this.state = { failed: false };
		this.logged = false;
	}

	static getDerivedStateFromError() {
		return { failed: true };
	}

	componentDidCatch( error ) {
		if ( this.logged || ! this.props.onLog ) {
			return;
		}
		this.logged = true;
		this.props.onLog( error && error.message ? error.message : 'error' );
	}

	render() {
		if ( this.state.failed ) {
			return (
				<Notice status="error" isDismissible={ false }>
					{ __(
						"Something went wrong, so BuddyBot couldn't finish. Nothing on your site changed.",
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Notice>
			);
		}
		return this.props.children;
	}
}
