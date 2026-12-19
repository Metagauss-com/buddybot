/**
 * Field wrappers bound to the section draft (WP-18d): help text always visible, server field
 * errors under the field with aria-invalid (UIX-061). Every field names a backing key.
 */
import { createContext, useContext } from '@wordpress/element';
import {
	CheckboxControl,
	SelectControl,
	TextControl,
	TextareaControl,
	ToggleControl,
} from '@wordpress/components';
import { fieldErrorText, fieldId } from './util';

export const DraftContext = createContext( {
	value: () => undefined,
	set: () => {},
	errors: {},
} );

export function useDraft() {
	return useContext( DraftContext );
}

export function FieldError( { k } ) {
	const { errors } = useDraft();
	if ( ! errors[ k ] ) {
		return null;
	}
	return (
		<p className="bbai-field-error" id={ fieldId( k ) + '-error' }>
			{ fieldErrorText( errors[ k ] ) }
		</p>
	);
}

/**
 * Props that link a control to its help and error.
 *
 * @param {Object} errors Errors.
 * @param {string} k      Key.
 * @param {*}      help   Help text (adds the help id).
 * @return {Object} Props.
 */
function errorProps( errors, k, help ) {
	const ids = [];
	if ( help ) {
		ids.push( fieldId( k ) + '-help' );
	}
	if ( errors[ k ] ) {
		ids.push( fieldId( k ) + '-error' );
	}
	const out = ids.length ? { 'aria-describedby': ids.join( ' ' ) } : {};
	if ( errors[ k ] ) {
		out[ 'aria-invalid' ] = true;
	}
	return out;
}

/**
 * Label-left / control-right row (WP-QA-d5, DQ-05): sentence-case label and muted help on the
 * left, the control on the right; stacks below 960px. The control gets no label of its own,
 * the row label points at it with htmlFor.
 *
 * @param {Object}  props          Props.
 * @param {string}  props.id       Control id.
 * @param {string}  props.label    Label.
 * @param {*}       props.help     Help text.
 * @param {string}  props.k        Backing key (data-bbai-key), optional.
 * @param {string}  props.size     Control width: narrow | select | wide.
 * @param {Element} props.children Control.
 * @return {Element} Row.
 */
export function FieldRow( { id, label, help, k, size = 'wide', children } ) {
	return (
		<div
			className={ `bbai-field bbai-field--row bbai-field--${ size }` }
			data-bbai-key={ k }
		>
			<div className="bbai-field__label">
				<label htmlFor={ id }>{ label }</label>
				{ help && (
					<p className="bbai-field__help" id={ id + '-help' }>
						{ help }
					</p>
				) }
			</div>
			<div className="bbai-field__control">{ children }</div>
		</div>
	);
}

export function Text( {
	k,
	label,
	help,
	toValue,
	fromValue,
	size = 'wide',
	...rest
} ) {
	const { value, set, errors } = useDraft();
	const raw = value( k );
	return (
		<FieldRow
			id={ fieldId( k ) }
			label={ label }
			help={ help }
			k={ k }
			size={ size }
		>
			<TextControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				id={ fieldId( k ) }
				value={ fromValue ? fromValue( raw ) : ( raw ?? '' ) }
				onChange={ ( v ) => set( k, toValue ? toValue( v ) : v ) }
				{ ...errorProps( errors, k, help ) }
				{ ...rest }
			/>
			<FieldError k={ k } />
		</FieldRow>
	);
}

export function TextArea( { k, label, help, ...rest } ) {
	const { value, set, errors } = useDraft();
	return (
		<FieldRow id={ fieldId( k ) } label={ label } help={ help } k={ k }>
			<TextareaControl
				__nextHasNoMarginBottom
				id={ fieldId( k ) }
				value={ value( k ) ?? '' }
				onChange={ ( v ) => set( k, v ) }
				{ ...errorProps( errors, k, help ) }
				{ ...rest }
			/>
			<FieldError k={ k } />
		</FieldRow>
	);
}

export function Select( { k, label, help, options, toValue, ...rest } ) {
	const { value, set, errors } = useDraft();
	const v = value( k );
	return (
		<FieldRow
			id={ fieldId( k ) }
			label={ label }
			help={ help }
			k={ k }
			size="select"
		>
			<SelectControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				id={ fieldId( k ) }
				value={ v === undefined || v === null ? '' : String( v ) }
				options={ options }
				onChange={ ( next ) =>
					set( k, toValue ? toValue( next ) : next )
				}
				{ ...errorProps( errors, k, help ) }
				{ ...rest }
			/>
			<FieldError k={ k } />
		</FieldRow>
	);
}

export function Toggle( { k, label, help, warning } ) {
	const { value, set } = useDraft();
	return (
		<div className="bbai-field" data-bbai-key={ k }>
			<ToggleControl
				__nextHasNoMarginBottom
				label={ label }
				help={ help }
				checked={ !! value( k ) }
				onChange={ ( v ) => set( k, !! v ) }
			/>
			{ warning && <p className="bbai-field-warning">{ warning }</p> }
			<FieldError k={ k } />
		</div>
	);
}

/**
 * One checkbox bound to a boolean draft key, with a muted help sentence under it.
 *
 * @param {Object} props
 * @param {string} props.k     Backing key.
 * @param {string} props.label Label.
 * @param {string} props.help  Muted sentence.
 * @return {Element} Checkbox.
 */
export function Checkbox( { k, label, help } ) {
	const { value, set } = useDraft();
	return (
		<div className="bbai-field" data-bbai-key={ k }>
			<CheckboxControl
				__nextHasNoMarginBottom
				id={ fieldId( k ) }
				label={ label }
				help={ help }
				checked={ !! value( k ) }
				onChange={ ( v ) => set( k, !! v ) }
			/>
			<FieldError k={ k } />
		</div>
	);
}

/**
 * Hour options 00:00..23:00.
 *
 * @return {Array} Options.
 */
export function hourOptions() {
	return Array.from( { length: 24 }, ( _, h ) => ( {
		value: String( h ),
		label: `${ String( h ).padStart( 2, '0' ) }:00`,
	} ) );
}
