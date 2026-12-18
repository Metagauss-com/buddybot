/**
 * Run helpers shared by the store and the shell (no imports, so no cycle).
 */
export const ENDED_STATUSES = [
	'completed',
	'done',
	'failed',
	'cancelled',
	'canceled',
];

/**
 * Whether a run summary from /status.active_run is still going. `/status` sends an id-0
 * placeholder when no run exists, which is not active.
 *
 * @param {Object} run active_run.
 * @return {boolean} Active.
 */
export function runIsActive( run ) {
	return (
		!! run &&
		Number( run.id ) > 0 &&
		! ENDED_STATUSES.includes( run.status )
	);
}
