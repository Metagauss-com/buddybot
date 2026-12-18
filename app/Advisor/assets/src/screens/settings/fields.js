/**
 * Field wrappers bound to the section draft (WP-18d): help text always visible, server field
 * errors under the field with aria-invalid (UIX-061). Every field names a backing key.
 */
import { createContext, useContext } from '@wordpress/element';
import {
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
 * Props that link a control to its error.
 *
 * @param {Object} errors Errors.
 * @param {string} k      Key.
 * @return {Object} Props.
 */
function errorProps( errors, k ) {
	return errors[ k ]
		? {
				'aria-invalid': true,
				'aria-describedby': fieldId( k ) + '-error',
			}
		: {};
}

export function Text( { k, label, help, toValue, fromValue, ...rest } ) {
	const { value, set, errors } = useDraft();
	const raw = value( k );
	return (
		<div className="bbai-field" data-bbai-key={ k }>
			<TextControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				id={ fieldId( k ) }
				label={ label }
				help={ help }
				value={ fromValue ? fromValue( raw ) : ( raw ?? '' ) }
				onChange={ ( v ) => set( k, toValue ? toValue( v ) : v ) }
				{ ...errorProps( errors, k ) }
				{ ...rest }
			/>
			<FieldError k={ k } />
		</div>
	);
}

export function TextArea( { k, label, help, ...rest } ) {
	const { value, set, errors } = useDraft();
	return (
		<div className="bbai-field" data-bbai-key={ k }>
			<TextareaControl
				__nextHasNoMarginBottom
				label={ label }
				help={ help }
				value={ value( k ) ?? '' }
				onChange={ ( v ) => set( k, v ) }
				{ ...errorProps( errors, k ) }
				{ ...rest }
			/>
			<FieldError k={ k } />
		</div>
	);
}

export function Select( { k, label, help, options, toValue, ...rest } ) {
	const { value, set, errors } = useDraft();
	const v = value( k );
	return (
		<div className="bbai-field" data-bbai-key={ k }>
			<SelectControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				id={ fieldId( k ) }
				label={ label }
				help={ help }
				value={ v === undefined || v === null ? '' : String( v ) }
				options={ options }
				onChange={ ( next ) =>
					set( k, toValue ? toValue( next ) : next )
				}
				{ ...errorProps( errors, k ) }
				{ ...rest }
			/>
			<FieldError k={ k } />
		</div>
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
