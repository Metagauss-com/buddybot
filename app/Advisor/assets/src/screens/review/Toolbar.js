/**
 * Review toolbar (WP-19a): list toggle, Previous/Next, position, status chip, a ToolbarSlot
 * for 19b/19c actions, and secondary items (All suggestions, Keyboard shortcuts) that move to
 * an overflow DropdownMenu at 782px and below. Roving tabindex: one tab stop, Arrow
 * Left/Right/Home/End move between buttons.
 */
import { Button, DropdownMenu } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { StatusChip } from './Chips';

/**
 * Slot for actions added by later parts (Diff toggle, Discard menu, Accept). Renders its
 * children inside the toolbar's roving group; renders nothing when empty.
 *
 * @param {Object}  props
 * @param {Element} props.children Buttons.
 * @return {Element|null} Group.
 */
export function ToolbarSlot( { children } ) {
	if ( ! children ) {
		return null;
	}
	return <div className="bbai-toolbar__slot">{ children }</div>;
}

export default function Toolbar( {
	listOpen,
	onToggleList,
	onPrev,
	onNext,
	position,
	total,
	status,
	isNarrow,
	onOpenList,
	onShortcuts,
	listButtonRef,
	children,
} ) {
	const ref = useRef( null );
	const [ active, setActive ] = useState( 0 );

	const buttons = () =>
		ref.current
			? [ ...ref.current.querySelectorAll( 'button' ) ].filter(
					( b ) => ! b.disabled
				)
			: [];

	useEffect( () => {
		const list = buttons();
		const at = Math.min( active, list.length - 1 );
		list.forEach( ( b, i ) =>
			b.setAttribute( 'tabindex', i === at ? '0' : '-1' )
		);
	} );

	const onKey = ( event ) => {
		const list = buttons();
		const i = list.indexOf( event.target );
		if ( i < 0 ) {
			return;
		}
		let next = -1;
		if ( event.key === 'ArrowRight' ) {
			next = ( i + 1 ) % list.length;
		} else if ( event.key === 'ArrowLeft' ) {
			next = ( i - 1 + list.length ) % list.length;
		} else if ( event.key === 'Home' ) {
			next = 0;
		} else if ( event.key === 'End' ) {
			next = list.length - 1;
		}
		if ( next < 0 ) {
			return;
		}
		event.preventDefault();
		setActive( next );
		list[ next ].focus();
	};

	const secondary = [
		{
			label: __(
				'All suggestions',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			icon: 'list-view',
			onClick: onOpenList,
		},
		{
			label: __(
				'Keyboard shortcuts',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			icon: 'editor-help',
			onClick: onShortcuts,
			tour: 'shortcuts',
		},
	];

	return (
		<div
			ref={ ref }
			className="bbai-toolbar"
			role="toolbar"
			aria-label={ __(
				'Review toolbar',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			) }
			onKeyDown={ onKey }
		>
			<Button
				ref={ listButtonRef }
				icon="list-view"
				label={ __(
					'Suggestion list',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				aria-pressed={ !! listOpen }
				onClick={ onToggleList }
			/>
			<Button
				icon="arrow-up-alt2"
				label={ __(
					'Previous suggestion',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				disabled={ position <= 1 }
				onClick={ onPrev }
			/>
			<Button
				icon="arrow-down-alt2"
				label={ __(
					'Next suggestion',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
				disabled={ position >= total }
				onClick={ onNext }
			/>
			{ total > 0 && position > 0 && (
				<span className="bbai-toolbar__position">
					{ sprintf(
						/* translators: 1: position, 2: number of rows in the queue. */
						__(
							'%1$d of %2$d in queue',
							'buddybot-ai-custom-ai-assistant-and-chat-agent'
						),
						position,
						total
					) }
				</span>
			) }
			{ status && <StatusChip status={ status } /> }
			<ToolbarSlot>{ children }</ToolbarSlot>
			<span className="bbai-toolbar__spacer" />
			{ isNarrow ? (
				<DropdownMenu
					icon="ellipsis"
					label={ __(
						'More actions',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
					controls={ secondary.map( ( c ) => ( {
						title: c.label,
						icon: c.icon,
						onClick: c.onClick,
					} ) ) }
				/>
			) : (
				secondary.map( ( c ) => (
					<Button
						key={ c.label }
						id={ c.tour ? 'bbai-shortcuts-button' : undefined }
						data-bbai-tour={ c.tour }
						variant="tertiary"
						icon={ c.icon }
						onClick={ c.onClick }
					>
						{ c.label }
					</Button>
				) )
			) }
		</div>
	);
}
