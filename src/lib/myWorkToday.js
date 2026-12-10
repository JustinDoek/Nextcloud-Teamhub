/**
 * The Today tab of My Work — v4.21.2 (DESIGN §2.291).
 *
 * Justin, 2026-11-30: a default tab called Today with the number of overdue
 * items (linking to To do), what is due today, an agenda from the personal
 * calendar and the team calendars, and a short look at tomorrow.
 *
 * The day is the browser's, as everywhere on My Work (`queryParams()` in
 * MyWorkView builds its own midnight the same way): the server is told the
 * bounds in Unix seconds and never has to know the reader's timezone.
 *
 * Pure, so it runs under `node --test`.
 */

/** Meetings are on the agenda already; as a deadline they would be listed twice. */
export const AGENDA_PROVIDER_ID = 'meetings'

const pad = (v) => String(v).padStart(2, '0')
const iso = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
const secs = (d) => Math.floor(d.getTime() / 1000)

/**
 * Local midnights of today, tomorrow and the day after, in Unix seconds, and
 * today's and tomorrow's dates. Built from the calendar date, not by adding
 * 86400, so a daylight-saving change leaves every bound on a midnight.
 *
 * @param {Date} now
 */
export function dayBounds(now = new Date()) {
    const y = now.getFullYear()
    const m = now.getMonth()
    const d = now.getDate()
    const today = new Date(y, m, d)
    const tomorrow = new Date(y, m, d + 1)
    const dayAfter = new Date(y, m, d + 2)
    return {
        todayStart: secs(today),
        tomorrowStart: secs(tomorrow),
        dayAfterStart: secs(dayAfter),
        todayIso: iso(today),
        tomorrowIso: iso(tomorrow),
    }
}

/**
 * The open items due today and due tomorrow, each sorted by due time.
 * Every source counts (Justin, 2026-11-30) except meetings, which the agenda
 * shows.
 *
 * @param {Array<object>} items My Work items
 * @param {{todayStart: number, tomorrowStart: number, dayAfterStart: number}} bounds
 * @return {{today: Array<object>, tomorrow: Array<object>}}
 */
export function splitDeadlines(items, bounds) {
    const today = []
    const tomorrow = []
    for (const item of items || []) {
        const due = Number(item?.dueAt)
        if (!item?.dueAt || !Number.isFinite(due) || item.providerId === AGENDA_PROVIDER_ID) {
            continue
        }
        if (due >= bounds.todayStart && due < bounds.tomorrowStart) {
            today.push(item)
        } else if (due >= bounds.tomorrowStart && due < bounds.dayAfterStart) {
            tomorrow.push(item)
        }
    }
    const byDue = (a, b) => Number(a.dueAt) - Number(b.dueAt)
    return { today: today.sort(byDue), tomorrow: tomorrow.sort(byDue) }
}

/**
 * The events on one day: an all-day event by its dates (the end date is
 * exclusive, as in iCalendar), a timed one when it overlaps [start, end).
 * All-day first, then by start.
 *
 * @param {Array<object>} events agenda events
 * @param {number} start the day's first second
 * @param {number} end   the next day's first second
 * @param {string} dayIso the day as YYYY-MM-DD
 */
export function eventsForDay(events, start, end, dayIso) {
    const out = (events || []).filter((event) => {
        if (event.allDay) {
            const from = event.startDate || ''
            const until = event.endDate || ''
            return from !== '' && from <= dayIso && (until === '' ? from === dayIso : dayIso < until)
        }
        const s = Number(event.start)
        const e = Number(event.end)
        if (e > s) {
            return s < end && e > start
        }
        // No duration: the moment it starts.
        return s >= start && s < end
    })
    return out.sort((a, b) => (a.allDay === b.allDay ? Number(a.start) - Number(b.start) : (a.allDay ? -1 : 1)))
}

/**
 * Whether a timed event is over. All-day events never are, on their day.
 *
 * @param {object} event
 * @param {number} nowSecs
 */
export function isPastEvent(event, nowSecs) {
    if (event.allDay) {
        return false
    }
    const end = Number(event.end) > Number(event.start) ? Number(event.end) : Number(event.start)
    return end <= nowSecs
}

/**
 * Whether a timed event is on now.
 *
 * @param {object} event
 * @param {number} nowSecs
 */
export function isCurrentEvent(event, nowSecs) {
    return !event.allDay && Number(event.start) <= nowSecs && Number(event.end) > nowSecs
}

/**
 * A Calendar app path from the server, or '' when it is not one. The server
 * builds it; this is the second look before it is bound to an `href`.
 *
 * @param {unknown} path
 */
export function safeCalendarPath(path) {
    return typeof path === 'string' && /^\/apps\/calendar\/[A-Za-z0-9/_%=.-]*$/.test(path) ? path : ''
}

/**
 * A Talk link from the server, or '' when it is not an https URL
 * (CLAUDE.md: a stored URL is bound only when it is https).
 *
 * @param {unknown} url
 */
export function safeTalkUrl(url) {
    if (typeof url !== 'string' || url === '') {
        return ''
    }
    try {
        const parsed = new URL(url)
        return parsed.protocol === 'https:' ? parsed.href : ''
    } catch {
        return ''
    }
}

// ── v4.21.3 — the day overview (DESIGN §2.292) ─────────────────────────────

/**
 * Which greeting fits the hour: before noon, before six, or later.
 *
 * @param {number} hour 0-23
 * @return {'morning'|'afternoon'|'evening'}
 */
export function greetingPart(hour) {
    if (hour < 12) {
        return 'morning'
    }
    return hour < 18 ? 'afternoon' : 'evening'
}

/**
 * The appointment that matters now: the one on, else the next one today.
 * All-day events are not "next".
 *
 * @param {Array<object>} events today's events
 * @param {number} nowSecs
 * @return {{event: object, current: boolean}|null}
 */
export function nextUp(events, nowSecs) {
    const timed = (events || []).filter((e) => !e.allDay)
    const current = timed.find((e) => isCurrentEvent(e, nowSecs))
    if (current) {
        return { event: current, current: true }
    }
    const next = timed
        .filter((e) => Number(e.start) > nowSecs)
        .sort((a, b) => Number(a.start) - Number(b.start))[0]
    return next ? { event: next, current: false } : null
}

/**
 * Today's work as done out of due: `done` are items due today that are
 * completed, `open` those still to do.
 *
 * @param {number} open
 * @param {number} done
 * @return {{done: number, total: number, percent: number, allDone: boolean}}
 */
export function dueProgress(open, done) {
    const o = Math.max(0, Number(open) || 0)
    const d = Math.max(0, Number(done) || 0)
    const total = o + d
    return { done: d, total, percent: total ? Math.round((d / total) * 100) : 0, allDone: total > 0 && o === 0 }
}

/**
 * A day's two half-days as the rows to show: one row when morning and
 * afternoon are the same place (or only one is planned), two when they
 * differ. A row is `{ half: 'day'|'morning'|'afternoon', slot }`.
 *
 * @param {{halves: Array<object|null>}|null} day
 * @return {Array<{half: string, slot: object}>}
 */
export function workplaceRows(day) {
    const [am, pm] = day?.halves || [null, null]
    const same = (a, b) => a && b && a.typeId === b.typeId && a.label === b.label
        && (a.building || '') === (b.building || '') && (a.floor || '') === (b.floor || '') && (a.room || '') === (b.room || '')
    if (am && pm) {
        return same(am, pm) ? [{ half: 'day', slot: am }] : [{ half: 'morning', slot: am }, { half: 'afternoon', slot: pm }]
    }
    if (am) {
        return [{ half: 'morning', slot: am }]
    }
    return pm ? [{ half: 'afternoon', slot: pm }] : []
}

/**
 * v4.21.45 — whether the person may change this day's workplace from Today.
 * Not on a public holiday (either half): the server refuses the override
 * there. A day with nothing planned (a weekend) may be changed.
 *
 * @param {{halves?: Array<object|null>}|null|undefined} day
 * @return {boolean}
 */
export function canChangeWorkplace(day) {
    if (!day) {
        return false
    }
    return !(day.halves || []).some((slot) => slot?.holiday)
}

/**
 * v4.21.45 — the half-days (0 morning, 1 afternoon) whose workplace was
 * changed for the date. Time off set in My presence is an override too, but
 * not a workplace, so it is left out: Today neither marks nor restores it.
 *
 * @param {{halves?: Array<object|null>}|null|undefined} day
 * @return {number[]}
 */
export function changedHalves(day) {
    const halves = day?.halves || []
    return [0, 1].filter((half) => {
        const slot = halves[half]
        return !!slot && slot.override === true && !slot.away && !slot.holiday
    })
}

/**
 * v4.21.45 — the `part` for `override-range` with `restore`, covering
 * exactly the given half-days; null for none.
 *
 * @param {number[]} halves
 * @return {'all'|'morning'|'afternoon'|null}
 */
export function restorePart(halves) {
    const am = halves.includes(0)
    const pm = halves.includes(1)
    if (am && pm) {
        return 'all'
    }
    if (am) {
        return 'morning'
    }
    return pm ? 'afternoon' : null
}

/**
 * Where a slot is, most specific last: building, floor, room. Empty parts
 * left out.
 *
 * @param {object} slot
 * @return {string[]}
 */
export function placeParts(slot) {
    return [slot?.building, slot?.floor, slot?.room].filter((part) => typeof part === 'string' && part !== '')
}
