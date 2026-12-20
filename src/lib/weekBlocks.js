/**
 * My week as blocks of time (v4.22.59, DESIGN §2.338). Pure.
 *
 * A block is `{ day, start, end, typeId, roomId, forShifts }`: `day` 0 is
 * Monday, `start` and `end` are minutes from that day's midnight, `typeId` is
 * the workplace, `forShifts` says whether the roster may use it. A block ends
 * at 23:59 at the latest, because Nextcloud's own page cannot hold midnight.
 */

const DAY = 24 * 60
const NOON = 12 * 60
/** Working hours for somebody who told neither TeamHub nor Nextcloud. */
const USUAL_START = 9 * 60
const USUAL_END = 17 * 60

const pad = v => String(v).padStart(2, '0')

/** `08:30` as 510; NaN for a time field that is empty or half filled in. */
export function toMinutes(clock) {
	const m = /^(\d{2}):(\d{2})/.exec(clock || '')
	return m ? Number(m[1]) * 60 + Number(m[2]) : NaN
}

/** 510 as `08:30`. */
export function toClock(minutes) {
	return `${pad(Math.floor(minutes / 60))}:${pad(minutes % 60)}`
}

const byTime = (a, b) => a.day - b.day || a.start - b.start

const overlap = (a, b) => Math.max(0, Math.min(a.end, b.end) - Math.max(a.start, b.start))

let lastKey = 0

/** A block as a row of time fields; the key keeps a row itself while it is edited. */
export function newRow({ day, start, end, typeId = null, roomId = null, forShifts = true }) {
	return { key: ++lastKey, day, from: toClock(start), to: toClock(end), typeId, roomId, forShifts }
}

/** The block a row describes. */
export function readRow({ day, from, to, typeId, roomId, forShifts }) {
	return { day, start: toMinutes(from), end: toMinutes(to), typeId, roomId, forShifts }
}

/** Rows by day and start; `08:00` sorts as text. */
export function sortRows(rows) {
	return [...rows].sort((a, b) => a.day - b.day || a.from.localeCompare(b.from))
}

/**
 * The same time on every weekday. Where it overlaps a time that is already
 * there, it takes its place.
 *
 * @param {Array<object>} rows
 * @param {object} source one of them
 * @return {Array<object>}
 */
export function copyToWeekdays(rows, source) {
	const block = readRow(source)
	const kept = rows.filter(row => row === source || row.day > 4 || row.day === source.day
		|| !(overlap(readRow(row), block) > 0))
	const copies = [0, 1, 2, 3, 4].filter(day => day !== source.day)
		.map(day => ({ ...source, key: ++lastKey, day }))
	return sortRows([...kept, ...copies])
}

/**
 * What is wrong with each block, or '' for a block that can be saved:
 * `incomplete`, `order`, `overlap` or `workplace`.
 *
 * @param {Array<{ day: number, start: number, end: number, typeId?: number|null }>} blocks
 * @return {string[]} one per block, in the order given
 */
export function blockProblems(blocks) {
	return blocks.map((block, i) => {
		if (Number.isNaN(block.start) || Number.isNaN(block.end)) {
			return 'incomplete'
		}
		if (block.end <= block.start) {
			return 'order'
		}
		if (blocks.some((other, j) => j !== i && other.day === block.day && overlap(block, other) > 0)) {
			return 'overlap'
		}
		return !block.typeId ? 'workplace' : ''
	})
}

/**
 * What the new line opens with. Without a day, the first day that has no
 * times yet. On an empty day the times of the week's first line; on another
 * half an hour after its last time, or before one when the evening is taken.
 *
 * @param {Array<object>} rows
 * @param {number} [day]
 * @return {{ day: number, start: number, end: number, typeId?: number, roomId?: number }}
 */
export function proposedRow(rows, day = [0, 1, 2, 3, 4, 5, 6].find(d => !rows.some(r => r.day === d)) ?? 0) {
	const blocks = sortRows(rows).map(readRow).filter(b => b.end > b.start)
	const today = blocks.filter(b => b.day === day)
	const near = today[today.length - 1] || blocks[0]
	const place = near?.typeId ? { typeId: near.typeId, roomId: near.roomId } : {}
	if (today.length === 0) {
		return { day, start: near?.start ?? USUAL_START, end: near?.end ?? USUAL_END, ...place }
	}
	const gaps = [...today, { start: DAY - 1 + 30 }].map((b, i) => ({
		start: i === 0 ? 0 : today[i - 1].end + 30,
		end: b.start - 30,
	})).filter(gap => gap.end - gap.start >= 30)
	const gap = gaps[gaps.length - 1]
	if (!gap) {
		return { day, start: USUAL_START, end: USUAL_END, ...place }
	}
	return gap.end === DAY - 1
		? { day, start: gap.start, end: Math.min(gap.start + 180, gap.end), ...place }
		: { day, start: Math.max(gap.start, gap.end - 180), end: gap.end, ...place }
}

/** Are these the same working hours, whatever the workplace? */
export function sameHours(a, b) {
	const key = list => JSON.stringify([...list].sort(byTime).map(x => [x.day, x.start, x.end]))
	return key(a) === key(b)
}

/**
 * The week My week opens with for somebody who never saved one: their hours
 * from Nextcloud, or a usual day on every day with a workplace, with the
 * workplaces from the half-day week they had. A time is for shifts unless
 * they said no to that half-day.
 *
 * @param {object} known
 * @param {Array<{ day: number, start: number, end: number }>} known.hours from Nextcloud, empty for none
 * @param {Array<{ day_of_week: number, half_day: number, presence_type_id: ?number, location_room_id: ?number }>} known.template
 * @param {Array<{ day: number, half: number }>} known.shiftUnavailable
 * @param {number|null} known.defaultTypeId for hours on a day without a workplace
 * @return {Array} blocks
 */
export function suggestedWeek({ hours, template, shiftUnavailable, defaultTypeId }) {
	const place = (day, half) => {
		const cell = template.find(c => c.day_of_week === day && c.half_day === half)
		return cell?.presence_type_id ? { typeId: cell.presence_type_id, roomId: cell.location_room_id ?? null } : null
	}
	const shifts = (day, half) => !shiftUnavailable.some(c => c.day === day && c.half === half)
	const work = []
	for (let day = 0; day < 7; day++) {
		const morning = place(day, 0)
		const afternoon = place(day, 1)
		const known = hours.length > 0
			? hours.filter(h => h.day === day)
			: morning || afternoon
				? [{ day, start: morning ? USUAL_START : 13 * 60, end: afternoon ? USUAL_END : NOON }]
				: []
		for (const { start, end } of known) {
			const inMorning = NOON - start
			const inAfternoon = end - NOON
			const nearest = (inAfternoon > inMorning ? afternoon : morning) || morning || afternoon
				|| { typeId: defaultTypeId, roomId: null }
			const first = { ...(morning || nearest), forShifts: shifts(day, 0) }
			const second = { ...(afternoon || nearest), forShifts: shifts(day, 1) }
			const differs = first.typeId !== second.typeId || first.roomId !== second.roomId
				|| first.forShifts !== second.forShifts
			if (inMorning > 0 && inAfternoon > 0 && differs) {
				work.push({ day, start, end: NOON, ...first }, { day, start: NOON, end, ...second })
			} else {
				work.push({ day, start, end, ...(inMorning > 0 ? first : second) })
			}
		}
	}
	return work.sort(byTime)
}

/**
 * The week after somebody changed their hours in Nextcloud: those hours, each
 * with the workplace it overlaps most, and the days where they have to check
 * that. A day whose hours did not change stays exactly as it was.
 *
 * @param {Array<{ day: number, start: number, end: number, typeId: ?number, roomId: ?number }>} work
 * @param {Array<{ day: number, start: number, end: number }>} hours
 * @param {number|null} defaultTypeId
 * @return {{ work: Array, checkDays: number[] }}
 */
export function adoptHours(work, hours, defaultTypeId) {
	const out = []
	const checkDays = []
	for (let day = 0; day < 7; day++) {
		const before = work.filter(b => b.day === day)
		const after = hours.filter(h => h.day === day)
		if (sameHours(before, after)) {
			out.push(...before)
			continue
		}
		if (after.length > 0) {
			checkDays.push(day)
		}
		for (const { start, end } of after) {
			const nearest = [...before].sort((a, b) => overlap(b, { start, end }) - overlap(a, { start, end }))[0]
				|| work[0]
				|| { typeId: defaultTypeId, roomId: null, forShifts: true }
			out.push({ ...nearest, day, start, end })
		}
	}
	return { work: out.sort(byTime), checkDays }
}

/**
 * The stretch of the day to draw: 07:00 to 19:00, wider when the week is.
 *
 * @param {Array<{ start: number, end: number }>} blocks
 * @return {{ from: number, to: number }}
 */
export function drawnDay(blocks) {
	const good = blocks.filter(b => b.end > b.start)
	return {
		from: Math.min(7 * 60, ...good.map(b => Math.floor(b.start / 60) * 60)),
		to: Math.min(DAY, Math.max(19 * 60, ...good.map(b => Math.ceil(b.end / 60) * 60))),
	}
}
