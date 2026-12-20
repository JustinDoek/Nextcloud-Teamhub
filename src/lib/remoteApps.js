/**
 * Why an app of a team on another server shows nothing here (v4.22.49,
 * DESIGN §2.334).
 *
 * `GET …/resources` carries `unavailable: { <app>: <reason> }` for an app the
 * team shares and this server does not open:
 *
 *   app         the app is not enabled here, or not for this person
 *   federation  an administrator switched off that app across servers
 *   files       the app depends on Files across servers, and that is off
 */
import { translate as t } from '@nextcloud/l10n'

/**
 * @param {object} resources team resource bundle from the store
 * @param {string} app talk | files | calendar | deck | tables
 * @return {string} the reason, or '' when the app is not held back
 */
export function unavailableReason(resources, app) {
    return resources?.unavailable?.[app] || ''
}

/**
 * @param {string} app talk | files | calendar | deck | tables
 * @return {string} heading
 */
export function unavailableTitle(app) {
    switch (app) {
    case 'talk':     return t('teamhub', 'Chat is not available')
    case 'files':    return t('teamhub', 'Files are not available')
    case 'calendar': return t('teamhub', 'The calendar is not available')
    // TRANSLATORS: "Deck" is the name of a Nextcloud app with boards and cards
    case 'deck':     return t('teamhub', 'Deck is not available')
    default:         return ''
    }
}

/**
 * @param {string} app talk | files | calendar | deck | tables
 * @param {string} reason see the file's docblock
 * @return {string} one sentence
 */
export function unavailableText(app, reason) {
    if (reason === 'app') {
        return t('teamhub', 'This team shares this from another server, but the app it needs is not enabled for you here.')
    }
    if (reason === 'files') {
        // TRANSLATORS: shown for a calendar, a Deck board or tables of a team on another server. "Files across servers" is the label of a setting
        return t('teamhub', 'This is on another server and needs Files across servers, which an administrator has switched off here.')
    }
    switch (app) {
    case 'talk':     return t('teamhub', 'This conversation is on another server, and an administrator has switched off Talk across servers here.')
    case 'files':    return t('teamhub', 'This folder is on another server, and an administrator has switched off Files across servers here.')
    case 'calendar': return t('teamhub', 'This calendar is on another server, and an administrator has switched off Calendars across servers here.')
    case 'deck':     return t('teamhub', 'This board is on another server, and an administrator has switched off Deck boards across servers here.')
    case 'tables':   return t('teamhub', 'These tables are on another server, and an administrator has switched off Tables across servers here.')
    default:         return ''
    }
}
