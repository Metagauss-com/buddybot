/**
 * Log level: icon + word (UIX-072, never colour alone).
 */
import { Icon } from '@wordpress/components';
import { levelInfo } from './util';

/**
 * Level icon + word (UIX-072).
 *
 * @param {Object} props
 * @param {string} props.level Level name.
 * @return {Element} Level.
 */
export default function Level( { level } ) {
	const l = levelInfo( level );
	return (
		<span className={ `bbai-level bbai-level--${ l.key }` }>
			<Icon icon={ l.icon } size={ 16 } />
			<span>{ l.label }</span>
		</span>
	);
}
