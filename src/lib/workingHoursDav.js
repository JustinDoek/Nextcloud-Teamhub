/**
 * Read and write working hours in Nextcloud (v4.22.59, DESIGN §2.338).
 *
 * The requests of Nextcloud's own page (Personal settings → Availability):
 * PROPFIND and PROPPATCH of `calendar-availability` on the scheduling inbox,
 * from the browser as the signed-in person. What is in the value is
 * `workingHours.js`.
 */
import axios from '@nextcloud/axios'
import { generateRemoteUrl, generateUrl } from '@nextcloud/router'
import { AVAILABILITY_REQUEST, availabilityUpdate, readAvailability, readHours, updateSucceeded, writeHours } from './workingHours.js'
import { adoptHours, sameHours } from './weekBlocks.js'

function ask(userId, method, data) {
	return axios.request({
		method,
		url: `${generateRemoteUrl('dav')}/calendars/${encodeURIComponent(userId)}/inbox/`,
		data,
		headers: { 'Content-Type': 'application/xml; charset=utf-8', Depth: '0' },
		responseType: 'text',
		transformResponse: [raw => raw],
	})
}

/**
 * Somebody's hours as iCalendar text, '' when none are set.
 *
 * @param {string} userId
 * @return {Promise<string>}
 */
export async function loadAvailability(userId) {
	const { data } = await ask(userId, 'PROPFIND', AVAILABILITY_REQUEST)
	return readAvailability(data, DOMParser)
}

/**
 * Replace the signed-in person's hours; an empty week removes them, as
 * Nextcloud's page does.
 *
 * @param {string} userId
 * @param {Array<{ day: number, start: number, end: number, place: string }>} blocks
 * @param {string} zone the person's IANA time zone
 */
export async function saveAvailability(userId, blocks, zone) {
	const { data } = await ask(userId, 'PROPPATCH', availabilityUpdate(writeHours(blocks, zone)))
	// A refused property is a 207 as well, with the refusal inside.
	if (!updateSucceeded(data, DOMParser)) {
		throw new Error('Nextcloud did not save the working hours')
	}
}

/**
 * Take over hours changed on Nextcloud's page since the week was saved, so
 * the roster and the meeting suggestions follow without My week being opened.
 *
 * @param {string} userId
 * @return {Promise<boolean>} whether anything changed
 */
export async function followNextcloudHours(userId) {
	const url = generateUrl('/apps/teamhub/api/v1/people/week')
	const { data: week } = await axios.get(url)
	if (!week?.saved) {
		return false
	}
	const hours = readHours(await loadAvailability(userId))
	if (!hours || hours.length === 0 || sameHours(hours, week.work)) {
		return false
	}
	const { work, checkDays } = adoptHours(week.work, hours, null)
	// Hours without any workplace to give them wait for My week to be opened.
	if (work.some(block => !block.typeId)) {
		return false
	}
	await axios.put(url, { work, checkDays })
	return true
}
