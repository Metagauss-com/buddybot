/**
 * Task panels by server id. Later commits replace the placeholders.
 */
import Placeholder from './Placeholder';
import TaskConsent from './TaskConsent';
import TaskGoogle from './TaskGoogle';
import TaskAi from './TaskAi';

const PANELS = {
	consent: TaskConsent,
	google: TaskGoogle,
	ai: TaskAi,
	voice: Placeholder,
	budget: Placeholder,
	estimate: Placeholder,
	finish: Placeholder,
};

export default PANELS;
