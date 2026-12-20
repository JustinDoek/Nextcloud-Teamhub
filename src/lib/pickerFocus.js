/**
 * Where the focus goes when a search result is picked (v4.22.32).
 *
 * The results list closes on a pick and takes the focused row with it, which
 * drops the focus to the top of the page. Call this first in the row's click
 * handler: it moves the focus to the search field the list belongs to, so the
 * next name can be typed straight away.
 *
 * The list sits beside its field in one wrapper in every picker, so the field
 * is found from the row and needs no ref (two of the pickers are in a `v-for`).
 *
 * @param {Event} event the row's click event
 */
export function focusPickerField(event) {
    event?.currentTarget?.closest('ul')?.parentElement?.querySelector('input')?.focus()
}
