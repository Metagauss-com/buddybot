/**
 * Task panels by server id.
 */
import TaskConsent from './TaskConsent';
import TaskGoogle from './TaskGoogle';
import TaskAi from './TaskAi';
import TaskVoice from './TaskVoice';
import TaskBudget from './TaskBudget';
import TaskEstimate from './TaskEstimate';
import TaskFinish from './TaskFinish';

const PANELS = {
	consent: TaskConsent,
	google: TaskGoogle,
	ai: TaskAi,
	voice: TaskVoice,
	budget: TaskBudget,
	estimate: TaskEstimate,
	finish: TaskFinish,
};

export default PANELS;
