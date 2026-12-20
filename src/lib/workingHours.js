/**
 * Somebody's working hours, read from Nextcloud (v4.22.58, DESIGN §2.337).
 *
 * Nextcloud keeps them as a CalDAV property, `calendar-availability`, on the
 * person's scheduling inbox: the value its own page (Personal settings →
 * Availability) reads and writes. Every signed-in user may read it. The busy
 * times timeline reads it directly because Nextcloud's free/busy answer leaves
 * the hours out for an account whose id has a space in it.
 *
 * Only what that page writes is understood: weekly blocks, one `AVAILABLE`
 * per stretch. Anything else another calendar app may have stored gives null,
 * "not known", and nothing is greyed: no grey is better than a wrong one.
 * Everything here is pure, except where a function takes the browser's
 * DOMParser. `writeHours()` writes the same weekly blocks for My week
 * (v4.22.59, DESIGN §2.338); the requests are in workingHoursDav.js.
 */

const CALDAV_NS = 'urn:ietf:params:xml:ns:caldav'
const WEEKDAYS = ['SU', 'MO', 'TU', 'WE', 'TH', 'FR', 'SA']
const DAY_MS = 24 * 3600 * 1000
const MINUTE_MS = 60 * 1000

/** The PROPFIND body that asks an inbox for the hours and nothing else. */
export const AVAILABILITY_REQUEST = '<?xml version="1.0" encoding="UTF-8"?>'
	+ `<d:propfind xmlns:d="DAV:" xmlns:c="${CALDAV_NS}"><d:prop><c:calendar-availability/></d:prop></d:propfind>`

/**
 * The iCalendar text in a PROPFIND answer, or '' when no hours are set.
 *
 * @param {string} xml
 * @param {typeof DOMParser} Parser  the browser's DOMParser
 * @return {string}
 */
export function readAvailability(xml, Parser) {
	const doc = new Parser().parseFromString(String(xml || ''), 'application/xml')
	return doc.getElementsByTagNameNS(CALDAV_NS, 'calendar-availability')[0]?.textContent || ''
}

/** `DTSTART;TZID=Europe/Amsterdam:20260811T080000` as a day, minutes and a zone. */
function readWallTime(prop) {
	const m = /^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})\d{2}(Z?)$/.exec(prop?.value || '')
	if (!m) {
		return null
	}
	return {
		day: Date.UTC(Number(m[1]), Number(m[2]) - 1, Number(m[3])),
		minutes: Number(m[4]) * 60 + Number(m[5]),
		// No zone at all is the reader's own (undefined to Intl).
		zone: m[6] === 'Z' ? 'UTC' : prop.params.TZID,
	}
}

function zoneIsKnown(zone) {
	try {
		return Boolean(new Intl.DateTimeFormat('en-US', { timeZone: zone }))
	} catch (e) {
		return false
	}
}

/**
 * The weekly blocks somebody is available, or null when there are none to
 * read or they are more than weekly blocks.
 *
 * The dates in the blocks are left out on purpose. Nextcloud's page stamps
 * them with the day of saving, so a strict reading would grey out every day
 * before that.
 *
 * @param {string} ics
 * @return {Array<{ days: number[], start: number, end: number, zone: string|undefined }>|null}
 *   `days` 0 is Sunday; `start` and `end` in minutes from that day's midnight
 */
export function parseWorkingHours(ics) {
	const blocks = []
	const inside = []
	let found = 0
	let block = null
	for (const line of String(ics || '').replace(/\r?\n[ \t]/g, '').split(/\r?\n/)) {
		const colon = line.indexOf(':')
		if (colon < 0) {
			continue
		}
		const [name, ...rest] = line.slice(0, colon).split(';')
		const key = name.toUpperCase()
		const value = line.slice(colon + 1).trim()
		if (key === 'BEGIN') {
			inside.push(value.toUpperCase())
			if (value.toUpperCase() === 'VAVAILABILITY') {
				found++
			} else if (value.toUpperCase() === 'AVAILABLE') {
				block = {}
			}
			continue
		}
		if (key === 'END') {
			if (inside.pop() === 'AVAILABLE') {
				const read = readBlock(block)
				if (!read) {
					return null
				}
				blocks.push(read)
				block = null
			}
			continue
		}
		const where = inside[inside.length - 1]
		if (where === 'VAVAILABILITY' && ['DTSTART', 'DTEND', 'DURATION'].includes(key)) {
			return null // Hours for a limited period.
		}
		if (where === 'AVAILABLE' && block) {
			const params = {}
			for (const param of rest) {
				const eq = param.indexOf('=')
				params[param.slice(0, eq).toUpperCase()] = param.slice(eq + 1).replace(/"/g, '')
			}
			block[key] = { value, params }
		}
	}
	return found === 1 ? blocks : null
}

function readBlock(block) {
	const start = readWallTime(block.DTSTART)
	const end = readWallTime(block.DTEND)
	if (!start || !end || start.zone !== end.zone || !zoneIsKnown(start.zone) || block.EXDATE || block.RDATE) {
		return null
	}
	const rule = {}
	for (const part of (block.RRULE?.value || '').toUpperCase().split(';')) {
		const [key, val] = part.split('=')
		rule[key] = val
	}
	if (rule.FREQ !== 'WEEKLY' || rule.UNTIL || rule.COUNT || (rule.INTERVAL && rule.INTERVAL !== '1')) {
		return null
	}
	const days = rule.BYDAY
		? rule.BYDAY.split(',').map(d => WEEKDAYS.indexOf(d))
		: [new Date(start.day).getUTCDay()]
	// A block may run past midnight, so the end can lie on the next day.
	const until = (end.day - start.day) / MINUTE_MS + end.minutes
	if (days.includes(-1) || until <= start.minutes) {
		return null
	}
	return { days, start: start.minutes, end: until, zone: start.zone }
}

/** What the clock in `zone` says at `ms`, written as if it were UTC. */
function wallClock(ms, zone) {
	const parts = {}
	for (const { type, value } of new Intl.DateTimeFormat('en-US', {
		timeZone: zone,
		hourCycle: 'h23',
		year: 'numeric',
		month: 'numeric',
		day: 'numeric',
		hour: 'numeric',
		minute: 'numeric',
		second: 'numeric',
	}).formatToParts(new Date(ms))) {
		parts[type] = Number(value)
	}
	return Date.UTC(parts.year, parts.month - 1, parts.day, parts.hour, parts.minute, parts.second)
}

/** The moment the clock in `zone` shows `wall`. Twice, for a clock change in between. */
function momentOf(wall, zone) {
	const first = wall - (wallClock(wall, zone) - wall)
	return first + (wall - wallClock(first, zone))
}

/**
 * The parts of the windows outside the working hours, as free/busy periods,
 * so the timeline places them like any other.
 *
 * @param {ReturnType<typeof parseWorkingHours>} blocks
 * @param {Array<{ start: number, end: number }>} windows
 * @return {Array<{ start: Date, end: Date, type: string }>}
 */
export function offHoursPeriods(blocks, windows) {
	if (!blocks) {
		return []
	}
	const out = []
	for (const w of windows) {
		const work = []
		for (const block of blocks) {
			const today = Math.floor(wallClock(w.start, block.zone) / DAY_MS) * DAY_MS
			// The day before for a night shift, the day after for another zone.
			for (const day of [today - DAY_MS, today, today + DAY_MS]) {
				if (block.days.includes(new Date(day).getUTCDay())) {
					work.push([
						momentOf(day + block.start * MINUTE_MS, block.zone),
						momentOf(day + block.end * MINUTE_MS, block.zone),
					])
				}
			}
		}
		work.sort((a, b) => a[0] - b[0])
		let from = w.start
		for (const [start, end] of [...work, [w.end, w.end]]) {
			const until = Math.min(start, w.end)
			if (until > from) {
				out.push({ start: new Date(from), end: new Date(until), type: 'BUSY-UNAVAILABLE' })
			}
			from = Math.max(from, end)
		}
	}
	return out
}

/**
 * The hours as My week has them, on the clock they were written in: `day` 0
 * is Monday. Empty when none are set; null when there is something else than
 * times within a day, which must not be overwritten without asking.
 *
 * @param {string} ics
 * @return {Array<{ day: number, start: number, end: number }>|null}
 */
export function readHours(ics) {
	if (!String(ics || '').trim()) {
		return []
	}
	const blocks = parseWorkingHours(ics)
	if (!blocks || blocks.some(b => b.end >= 24 * 60)) {
		return null
	}
	return blocks
		.flatMap(b => b.days.map(d => ({ day: (d + 6) % 7, start: b.start, end: b.end })))
		.sort((a, b) => a.day - b.day || a.start - b.start)
}

const pad = v => String(v).padStart(2, '0')

/** Lines of at most 75 bytes, as RFC 5545 asks, never through a character. */
function fold(line) {
	const out = ['']
	let bytes = 0
	for (const char of line) {
		const size = new TextEncoder().encode(char).length
		if (bytes + size > 75) {
			out.push(' ')
			bytes = 1
		}
		out[out.length - 1] += char
		bytes += size
	}
	return out.join('\r\n')
}

/**
 * The iCalendar text for a week, '' for a week without hours. One AVAILABLE
 * per time and place, in the shape Nextcloud's page reads: times within a
 * day, weekly, with the days in BYDAY. Dated last week, so the hours also
 * count for the days before today.
 *
 * @param {Array<{ day: number, start: number, end: number, place?: string }>} blocks
 * @param {string} zone
 * @param {Date} [now]
 * @return {string}
 */
export function writeHours(blocks, zone, now = new Date()) {
	const groups = new Map()
	for (const block of blocks) {
		const key = JSON.stringify([block.start, block.end, block.place || ''])
		groups.set(key, [...(groups.get(key) || []), block])
	}
	if (groups.size === 0) {
		return ''
	}
	const stamp = now.toISOString().replace(/[-:]|\.\d+/g, '')
	const uid = () => globalThis.crypto?.randomUUID?.() || `teamhub-${now.getTime()}-${Math.random().toString(36).slice(2)}`
	const monday = Date.UTC(now.getFullYear(), now.getMonth(), now.getDate() - 7 - ((now.getDay() + 6) % 7))
	const lines = [
		'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//TeamHub//My week//EN',
		'BEGIN:VTIMEZONE', `TZID:${zone}`, 'END:VTIMEZONE',
		'BEGIN:VAVAILABILITY', `UID:${uid()}`, `DTSTAMP:${stamp}`,
	]
	for (const group of groups.values()) {
		const { start, end, place } = group[0]
		const days = [...new Set(group.map(b => b.day))].sort()
		const date = new Date(monday + days[0] * DAY_MS).toISOString().slice(0, 10).replace(/-/g, '')
		const at = minutes => `TZID=${zone}:${date}T${pad(Math.floor(minutes / 60))}${pad(minutes % 60)}00`
		lines.push(
			'BEGIN:AVAILABLE', `UID:${uid()}`, `DTSTAMP:${stamp}`,
			`DTSTART;${at(start)}`, `DTEND;${at(end)}`,
			`RRULE:FREQ=WEEKLY;BYDAY=${days.map(d => WEEKDAYS[(d + 1) % 7]).join(',')}`,
		)
		if (place) {
			lines.push('LOCATION:' + place.replace(/[\\;,]/g, c => '\\' + c).replace(/\s+/g, ' '))
		}
		lines.push('END:AVAILABLE')
	}
	lines.push('END:VAVAILABILITY', 'END:VCALENDAR')
	return lines.map(fold).join('\r\n') + '\r\n'
}

/**
 * The PROPPATCH body that stores these hours, or removes them for ''.
 *
 * Line endings go in as they are. Written as `&#13;`, the server gives them
 * back the same way, and Nextcloud's Availability page does not decode that:
 * it read `BYDAY=FR&#13` and failed to load (4.22.59, found on claudius).
 */
export function availabilityUpdate(ics) {
	const escaped = ics.replace(/[&<>]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;' })[c])
	const [tag, prop] = ics
		? ['set', `<c:calendar-availability>${escaped}</c:calendar-availability>`]
		: ['remove', '<c:calendar-availability/>']
	return '<?xml version="1.0" encoding="UTF-8"?>'
		+ `<d:propertyupdate xmlns:d="DAV:" xmlns:c="${CALDAV_NS}"><d:${tag}><d:prop>${prop}</d:prop></d:${tag}></d:propertyupdate>`
}

/**
 * Whether a PROPPATCH answer says the property was stored.
 *
 * @param {string} xml
 * @param {typeof DOMParser} Parser
 * @return {boolean}
 */
export function updateSucceeded(xml, Parser) {
	const doc = new Parser().parseFromString(String(xml || ''), 'application/xml')
	const statuses = [...doc.getElementsByTagNameNS('DAV:', 'status')].map(el => el.textContent)
	return statuses.length > 0 && statuses.every(status => / 2\d\d /.test(`${status} `))
}
