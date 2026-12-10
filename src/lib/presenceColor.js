/**
 * How a workplace type's colour is painted (v4.21.47, DESIGN §2.310).
 *
 * A type's colour is set by an administrator (the six built-ins ship as
 * strong Material shades such as #1976D2). Painted at full strength behind
 * text, a week of them is hard on the eye. Every block, cell and pill is
 * therefore drawn as a light tint of that colour on the page's own
 * background, with the theme's normal text: Nextcloud's tinted-fill look,
 * the same in dark mode (the tint mixes into the dark background), and the
 * same for a colour an administrator picked. Small legend swatches keep the
 * full colour, so the key still says which hue is which.
 */

/** Share of the type colour in a fill; the rest is the page background. */
export const PRESENCE_TINT = 22

/** Share of the type colour in a border, so neighbouring tints stay apart. */
export const PRESENCE_EDGE = 45

const HEX_RE = /^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i

/**
 * True for the colours this app stores: `#rgb` or `#rrggbb`. Anything else
 * is not painted (it would go into a CSS value).
 *
 * @param {unknown} color
 * @return {boolean}
 */
export function isPresenceColor(color) {
    return typeof color === 'string' && HEX_RE.test(color)
}

/**
 * The tint of a colour on the page background, as a CSS value.
 *
 * @param {string} color `#rgb` or `#rrggbb`
 * @param {number} share percentage of the colour, 0-100
 * @return {string}
 */
export function presenceTint(color, share = PRESENCE_TINT) {
    return `color-mix(in srgb, ${color} ${share}%, var(--color-main-background))`
}

/**
 * Inline style for a painted workplace block: tinted fill, a slightly
 * stronger border, the theme's text colour. `{}` for no or an unknown
 * colour, so the caller's empty style applies.
 *
 * @param {unknown} color
 * @return {{backgroundColor?: string, borderColor?: string, color?: string}}
 */
export function presenceFill(color) {
    if (!isPresenceColor(color)) {
        return {}
    }
    return {
        backgroundColor: presenceTint(color, PRESENCE_TINT),
        borderColor: presenceTint(color, PRESENCE_EDGE),
        color: 'var(--color-main-text)',
    }
}
