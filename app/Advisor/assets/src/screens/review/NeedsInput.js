/**
 * Needs-your-input form (WP-19b, SUG-009..012, SUG-178). One field per entry by `type`
 * (text, textarea, url, number, choice); the sensitive-topic reviewer entry is a text field
 * with its own label and help. Values are saved only by the explicit "Save answers" button
 * and never logged. Without `input_values` (not an editor of the target) the form is read-only.
 */
import { Button } from '@wordpress/components';
import { useDispatch } from '@wordpress/data';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { STORE_NAME } from '../../store';
import { inputEntries } from '../../store/detail';
import { useToast } from '../../shell';
import { inputId } from './NewPostPreview';

/**
 * Whether a value is an absolute http(s) address.
 *
 * @param {string} value Value.
 * @return {boolean} Valid.
 */
function isWebAddress( value ) {
	try {
		const u = new URL( value );
		return (
			( u.protocol === 'http:' || u.protocol === 'https:' ) && !! u.host
		);
	} catch {
		return false;
	}
}

/**
 * Validation message for one value ('' = valid).
 *
 * @param {Object} n Entry.
 * @param {string} v Value.
 * @return {string} Message.
 */
export function validate( n, v ) {
	const value = String( v ?? '' ).trim();
	if ( ! value ) {
		return n.required
			? __(
					'This answer is required.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				)
			: '';
	}
	if ( n.max_len && value.length > Number( n.max_len ) ) {
		return __(
			'This answer is too long.',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		);
	}
	if ( n.type === 'url' && ! isWebAddress( value ) ) {
		return __(
			'Enter a full web address that starts with http or https.',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		);
	}
	if ( n.type === 'number' && ! /^-?\d+(\.\d+)?$/.test( value ) ) {
		return __(
			'Enter a number.',
			'buddybot-ai-custom-ai-assistant-and-chat-agent'
		);
	}
	return '';
}

/**
 * Label and help for an entry.
 *
 * @param {Object} n Entry.
 * @return {{label:string,help:string}} Texts.
 */
function texts( n ) {
	if ( n.kind === 'reviewer' ) {
		return {
			label: __(
				'Who checked this for accuracy?',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
			help: __(
				'Topics about health, money, law or safety need a knowledgeable reviewer. This is for your records and is not published.',
				'buddybot-ai-custom-ai-assistant-and-chat-agent'
			),
		};
	}
	return {
		label: String( n.label || n.prompt || n.question || n.field ),
		help: String( n.help || '' ),
	};
}

export default function NeedsInput( { id, item, editable } ) {
	const { saveInputs } = useDispatch( STORE_NAME );
	const toast = useToast();
	const entries = inputEntries( item );
	const [ values, setValues ] = useState( {} );
	const [ errors, setErrors ] = useState( {} );
	const [ busy, setBusy ] = useState( false );

	useEffect( () => {
		const saved = ( item && item.input_values ) || {};
		const v = {};
		entries.forEach( ( n ) => {
			v[ n.field ] = String( saved[ n.field ] ?? '' );
		} );
		setValues( v );
		setErrors( {} );
		// eslint-disable-next-line react-hooks/exhaustive-deps -- per suggestion.
	}, [ id ] );

	if ( ! entries.length ) {
		return null;
	}

	const save = async () => {
		const errs = {};
		entries.forEach( ( n ) => {
			const m = validate( n, values[ n.field ] );
			if ( m ) {
				errs[ n.field ] = m;
			}
		} );
		setErrors( errs );
		if ( Object.keys( errs ).length ) {
			const first = document.getElementById(
				inputId( Object.keys( errs )[ 0 ] )
			);
			if ( first ) {
				first.focus();
			}
			return;
		}
		setBusy( true );
		const out = {};
		entries.forEach(
			( n ) => ( out[ n.field ] = values[ n.field ] || '' )
		);
		const res = await saveInputs( id, out );
		setBusy( false );
		toast(
			res.ok
				? __(
						'Answers saved.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					)
				: __(
						"Your answers couldn't be saved. Try again.",
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					),
			{ status: res.ok ? 'success' : 'error' }
		);
	};

	return (
		<section
			className="bbai-side__section bbai-side__needs"
			aria-labelledby="bbai-side-needs"
		>
			<h3 id="bbai-side-needs">
				{ __(
					'Needs your input',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</h3>
			<p className="bbai-side__help">
				{ __(
					'Only you know these. BuddyBot never makes them up.',
					'buddybot-ai-custom-ai-assistant-and-chat-agent'
				) }
			</p>
			{ ! editable && (
				<p className="bbai-side__help">
					{ __(
						'Only someone who can edit this post can answer.',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</p>
			) }
			{ entries.map( ( n ) => {
				const { label, help } = texts( n );
				const fid = inputId( n.field );
				const v = values[ n.field ] || '';
				const err = errors[ n.field ];
				const helpId = `${ fid }-help`;
				const errId = `${ fid }-error`;
				const described = [
					help || n.why ? helpId : '',
					err ? errId : '',
				]
					.filter( Boolean )
					.join( ' ' );
				const common = {
					id: fid,
					value: v,
					disabled: ! editable || busy,
					'aria-describedby': described || undefined,
					'aria-invalid': err ? true : undefined,
					'aria-required': n.required ? true : undefined,
					maxLength: n.max_len ? Number( n.max_len ) : undefined,
					onChange: ( e ) =>
						setValues( { ...values, [ n.field ]: e.target.value } ),
				};
				let control;
				if ( n.type === 'textarea' ) {
					control = <textarea rows={ 3 } { ...common } />;
				} else if (
					n.type === 'choice' &&
					Array.isArray( n.options )
				) {
					control = (
						<select { ...common }>
							<option value="">
								{ __(
									'Choose…',
									'buddybot-ai-custom-ai-assistant-and-chat-agent'
								) }
							</option>
							{ n.options.map( ( o ) => {
								const val = typeof o === 'object' ? o.value : o;
								const lab =
									typeof o === 'object'
										? o.label || o.value
										: o;
								return (
									<option key={ val } value={ val }>
										{ lab }
									</option>
								);
							} ) }
						</select>
					);
				} else {
					control = (
						<input
							type={
								[ 'url', 'number' ].includes( n.type )
									? n.type
									: 'text'
							}
							{ ...common }
						/>
					);
				}
				return (
					<div key={ n.field } className="bbai-field">
						<label htmlFor={ fid }>
							{ label }{ ' ' }
							<span className="bbai-tag">
								{ n.required
									? __(
											'Required',
											'buddybot-ai-custom-ai-assistant-and-chat-agent'
										)
									: __(
											'Optional',
											'buddybot-ai-custom-ai-assistant-and-chat-agent'
										) }
							</span>
						</label>
						{ control }
						{ ( help || n.why ) && (
							<p id={ helpId } className="bbai-side__help">
								{ [ help, n.why ]
									.filter( Boolean )
									.join( ' ' ) }
							</p>
						) }
						{ n.max_len > 0 && (
							<p className="bbai-side__count">
								{ sprintf(
									/* translators: 1: characters used, 2: limit. */
									__(
										'%1$d of %2$d characters',
										'buddybot-ai-custom-ai-assistant-and-chat-agent'
									),
									v.length,
									Number( n.max_len )
								) }
							</p>
						) }
						{ err && (
							<p id={ errId } className="bbai-field__error">
								{ err }
							</p>
						) }
					</div>
				);
			} ) }
			{ editable && (
				<Button
					variant="secondary"
					onClick={ save }
					isBusy={ busy }
					disabled={ busy }
				>
					{ __(
						'Save answers',
						'buddybot-ai-custom-ai-assistant-and-chat-agent'
					) }
				</Button>
			) }
		</section>
	);
}
