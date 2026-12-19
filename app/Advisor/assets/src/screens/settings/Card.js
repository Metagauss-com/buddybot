/**
 * Settings sub-group card (WP-QA-d5, DQ-04): a bordered white box inside the panel, its title
 * followed by an optional status badge (text plus icon, never colour alone).
 */
import { useId } from '@wordpress/element';
import StatusBadge from '../../shell/StatusBadge';

/**
 * @param {Object}  props          Props.
 * @param {string}  props.title    Card title (optional).
 * @param {string}  props.status   Badge status: pass | warn | fail | off (optional).
 * @param {string}  props.badge    Badge text (optional).
 * @param {string}  props.tour     data-bbai-tour target (optional).
 * @param {Element} props.children Content.
 * @return {Element} Card.
 */
export default function Card( { title, status, badge, tour, children } ) {
	const id = 'bbai-settings-card-' + useId().replace( /:/g, '' );
	return (
		<section
			className="bbai-settings__card"
			aria-labelledby={ title ? id : undefined }
			data-bbai-tour={ tour }
		>
			{ title && (
				<div className="bbai-settings__card-head">
					<h3 id={ id }>{ title }</h3>
					{ status && (
						<StatusBadge status={ status } label={ badge } />
					) }
				</div>
			) }
			{ children }
		</section>
	);
}
