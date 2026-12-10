/**
 * The widget grid of the home screen's Today — v4.21.6, DESIGN §2.295.
 *
 * Justin, 2026-12-02: *widgetize the today page so the user can create its
 * own layout.* The grid is the team home's: 12 columns, rows of 80 pixels,
 * `grid-layout-plus` with vertical compaction.
 *
 * v4.21.20 — the greeting with its four numbers (`day`) and the
 * administrators' message (`message`) are widgets too. Justin, 2026-12-08:
 * *allow the user to resize and place the good morning and admin message
 * elsewhere on the page like the other items.*
 *
 * A layout is `{ items: [{ i, x, y, w, h }], hidden: [id] }`, stored per
 * person by `TodayLayoutService` (which accepts only the ids below). A hidden
 * widget keeps its cell, so showing it again puts it back where it was.
 *
 * Pure, so it runs under `node --test`.
 */

/** Every widget the grid knows. Mirror of `TodayLayoutService::WIDGETS`. */
export const TODAY_WIDGETS = Object.freeze(['day', 'message', 'where', 'appointments', 'due', 'tomorrow', 'shifts'])

export const TODAY_COLUMNS = 12

/** The arrangement for somebody who never saved one. */
export const DEFAULT_TODAY_LAYOUT = Object.freeze([
    Object.freeze({ i: 'day', x: 0, y: 0, w: 12, h: 3 }),
    Object.freeze({ i: 'message', x: 0, y: 3, w: 12, h: 3 }),
    Object.freeze({ i: 'where', x: 0, y: 6, w: 6, h: 5 }),
    Object.freeze({ i: 'appointments', x: 6, y: 6, w: 6, h: 5 }),
    Object.freeze({ i: 'due', x: 0, y: 11, w: 8, h: 5 }),
    Object.freeze({ i: 'shifts', x: 8, y: 11, w: 4, h: 5 }),
    Object.freeze({ i: 'tomorrow', x: 0, y: 16, w: 12, h: 4 }),
])

/**
 * v4.21.20 — the two widgets that were drawn above the grid until then. A
 * layout saved before knows neither; they go on top of it, where that person
 * last saw them, and everything else moves down. Any other widget a stored
 * layout does not know goes under everything.
 */
const TOP_WIDGETS = Object.freeze(['day', 'message'])

const isCell = (item) => item
    && TODAY_WIDGETS.includes(item.i)
    && [item.x, item.y, item.w, item.h].every(Number.isInteger)
    && item.x >= 0 && item.y >= 0 && item.w >= 1 && item.h >= 1
    && item.x + item.w <= TODAY_COLUMNS

/**
 * The layout to draw: the stored one, or the default, with every known
 * widget present once. A widget added in a later release, which a stored
 * layout cannot know, goes under everything else at its default size, except
 * the greeting and the message (`TOP_WIDGETS`), which go on top.
 *
 * @param {{items?: Array, hidden?: Array}|null} stored
 * @return {{items: Array<{i: string, x: number, y: number, w: number, h: number}>, hidden: string[]}}
 */
export function resolveLayout(stored) {
    const seen = new Set()
    const items = []
    const source = stored && Array.isArray(stored.items) ? stored.items : DEFAULT_TODAY_LAYOUT
    for (const item of source) {
        if (isCell(item) && !seen.has(item.i)) {
            seen.add(item.i)
            items.push({ i: item.i, x: item.x, y: item.y, w: item.w, h: item.h })
        }
    }
    const top = DEFAULT_TODAY_LAYOUT.filter((cell) => TOP_WIDGETS.includes(cell.i) && !seen.has(cell.i))
    if (top.length) {
        const shift = top.reduce((sum, cell) => sum + cell.h, 0)
        let y = 0
        const placed = top.map((cell) => {
            seen.add(cell.i)
            const out = { i: cell.i, x: 0, y, w: cell.w, h: cell.h }
            y += cell.h
            return out
        })
        items.splice(0, items.length, ...placed, ...items.map((item) => ({ ...item, y: item.y + shift })))
    }
    let bottom = items.reduce((max, item) => Math.max(max, item.y + item.h), 0)
    for (const fallback of DEFAULT_TODAY_LAYOUT) {
        if (!seen.has(fallback.i)) {
            items.push({ ...fallback, x: 0, y: bottom })
            bottom += fallback.h
        }
    }
    const hidden = stored && Array.isArray(stored.hidden)
        ? [...new Set(stored.hidden.filter((id) => TODAY_WIDGETS.includes(id)))]
        : []
    return { items, hidden }
}

/**
 * The cells on screen: not hidden, and available to this person (People on
 * for Where you work, a calendar for appointments, Shifts in a team).
 *
 * @param {{items: Array, hidden: string[]}} layout
 * @param {Iterable<string>} available
 * @return {Array}
 */
export function visibleItems(layout, available) {
    const can = new Set(available)
    return layout.items
        .filter((item) => can.has(item.i) && !layout.hidden.includes(item.i))
        .map((item) => ({ ...item }))
}

/**
 * Below the grid's width the widgets stack in one column, in the order the
 * grid reads: top to bottom, then left to right.
 *
 * @param {Array} items
 * @return {Array}
 */
export function stackOrder(items) {
    return [...items].sort((a, b) => a.y - b.y || a.x - b.x)
}

/**
 * The grid answered with the visible cells' new places; the hidden and
 * unavailable ones keep theirs.
 *
 * @param {{items: Array, hidden: string[]}} layout
 * @param {Array} moved the grid's `update:layout` payload
 * @return {{items: Array, hidden: string[]}}
 */
export function mergeMoved(layout, moved) {
    const byId = new Map((moved || []).filter(isCell).map((item) => [item.i, item]))
    return {
        items: layout.items.map((item) => {
            const next = byId.get(item.i)
            return next ? { i: item.i, x: next.x, y: next.y, w: next.w, h: next.h } : item
        }),
        hidden: [...layout.hidden],
    }
}

/**
 * One step with the arrow keys, for somebody who does not drag. Kept on the
 * grid; the grid's own compaction settles what moves out of the way.
 *
 * @param {{items: Array, hidden: string[]}} layout
 * @param {string} id
 * @param {'up'|'down'|'left'|'right'} direction
 * @return {{items: Array, hidden: string[]}}
 */
export function moveWidget(layout, id, direction) {
    return {
        items: layout.items.map((item) => {
            if (item.i !== id) {
                return item
            }
            switch (direction) {
            case 'up': return { ...item, y: Math.max(0, item.y - 1) }
            case 'down': return { ...item, y: item.y + 1 }
            case 'left': return { ...item, x: Math.max(0, item.x - 1) }
            case 'right': return { ...item, x: Math.min(TODAY_COLUMNS - item.w, item.x + 1) }
            default: return item
            }
        }),
        hidden: [...layout.hidden],
    }
}

/**
 * @param {{items: Array, hidden: string[]}} layout
 * @param {string} id
 * @return {{items: Array, hidden: string[]}}
 */
export function hideWidget(layout, id) {
    return {
        items: layout.items.map((item) => ({ ...item })),
        hidden: layout.hidden.includes(id) ? [...layout.hidden] : [...layout.hidden, id],
    }
}

/**
 * @param {{items: Array, hidden: string[]}} layout
 * @param {string} id
 * @return {{items: Array, hidden: string[]}}
 */
export function showWidget(layout, id) {
    return {
        items: layout.items.map((item) => ({ ...item })),
        hidden: layout.hidden.filter((hiddenId) => hiddenId !== id),
    }
}
