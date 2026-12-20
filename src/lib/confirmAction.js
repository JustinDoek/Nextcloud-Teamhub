/**
 * Ask before an action that cannot be undone — v4.22.27.
 *
 * Nextcloud's own dialog (`@nextcloud/dialogs`, an NcDialog underneath)
 * instead of the browser's `window.confirm()`. `/ui-standards`: destructive
 * actions confirm in an NcDialog, with a specific verb on an error-variant
 * button. The browser box has neither, ignores the theme, and blocks the page.
 *
 * Not `showConfirmation()` from the same package: it always draws the confirm
 * button as `primary`, and a destructive one is `error` here.
 *
 * No `setSeverity()` (v4.22.29, Justin): a severity makes the generic dialog
 * put its text inside an NcNoteCard, so an ordinary question read as a yellow
 * warning banner. The dialog's text is body text; the red button already says
 * the action is destructive.
 *
 * Resolves to `true` only when the confirm button was pressed. Cancel, Escape
 * and the close button all resolve to `false` (`Dialog.show()` throws
 * "Dialog closed" when no button was pressed).
 *
 * @param {object} options
 * @param {string} options.name heading, a question ("Delete this message?")
 * @param {string} options.text what happens, in a sentence or two
 * @param {string} options.labelConfirm verb + noun ("Delete message")
 * @param {boolean} [options.destructive=true] error variant; false gives primary,
 *     for a confirmation that is reversible (take a week back to concept)
 * @return {Promise<boolean>}
 */
import { getDialogBuilder } from '@nextcloud/dialogs'
import { translate as t } from '@nextcloud/l10n'

export async function confirmAction({ name, text, labelConfirm, destructive = true }) {
    let confirmed = false
    const dialog = getDialogBuilder(name)
        .setText(text)
        .addButton({ label: t('teamhub', 'Cancel'), variant: 'tertiary', callback: () => {} })
        .addButton({
            label: labelConfirm,
            variant: destructive ? 'error' : 'primary',
            callback: () => { confirmed = true },
        })
        .build()
    try {
        await dialog.show()
    } catch (e) {
        // Closed without a button: Escape or the close cross.
        return false
    }
    return confirmed
}
