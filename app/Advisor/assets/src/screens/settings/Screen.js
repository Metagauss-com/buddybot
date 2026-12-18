/**
 * Settings screen (page=bbai-settings; WP-18d).
 */
import Settings from './Settings';
import SECTIONS from './sections';
import '../setup/setup.scss';
import './settings.scss';

export default function Screen() {
	return <Settings sections={ SECTIONS } />;
}
