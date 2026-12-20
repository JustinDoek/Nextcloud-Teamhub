/**
 * The slides of the meeting dialog (v4.22.52, DESIGN §2.336): which there are,
 * in what order, and what still has to be filled in on each.
 *
 * Pure, so the rules are tested without mounting the dialog.
 */

/**
 * @param {boolean} lockAttendees the approver meeting: the people are given and
 *   no notes file is made, so it has no Who slide and ends on a check
 * @return {string[]} step keys in order
 */
export function meetingSteps(lockAttendees) {
	return lockAttendees
		? ['what', 'when', 'where', 'check']
		: ['what', 'who', 'when', 'where', 'notes']
}

/**
 * What stops the user on one slide, as a code, or '' when it is complete.
 *
 * @param {string} key the step
 * @param {{ title: string, attendees: number, suggesting: boolean, timeChosen: boolean, date: string, start: string, end: string, repeatBlocked: boolean }} form the dialog's state
 * @return {''|'title'|'attendees'|'pick-time'|'time-range'|'repeat'} the problem
 */
export function stepProblem(key, form) {
	if (key === 'what') return form.title.trim() ? '' : 'title'
	if (key === 'who') return form.attendees > 0 ? '' : 'attendees'
	if (key === 'when') {
		// The approver meeting has no Who slide, so this one asks as well.
		if (form.attendees === 0) return 'attendees'
		if (form.suggesting) {
			if (!form.timeChosen) return 'pick-time'
		} else if (!form.date || !form.start || !form.end || form.end <= form.start) {
			return 'time-range'
		}
		return form.repeatBlocked ? 'repeat' : ''
	}
	return ''
}

/**
 * The first slide with something left to do, or '' when the meeting can be
 * made. Going back and changing the people can undo the chosen time, so this
 * is asked again at the end, not only on the way there.
 *
 * @param {string[]} steps the step keys
 * @param {object} form see stepProblem
 * @return {string} a step key or ''
 */
export function firstOpenStep(steps, form) {
	return steps.find(key => stepProblem(key, form) !== '') || ''
}

/**
 * Whether a slide may be opened directly: one that was open before, with
 * everything in front of it complete.
 *
 * @param {string[]} steps the step keys
 * @param {string} target the slide asked for
 * @param {string[]} reached the slides opened so far
 * @param {object} form see stepProblem
 * @return {boolean} true when it may open
 */
export function canOpenStep(steps, target, reached, form) {
	const index = steps.indexOf(target)
	if (index === -1 || !reached.includes(target)) return false
	return steps.slice(0, index).every(key => stepProblem(key, form) === '')
}
