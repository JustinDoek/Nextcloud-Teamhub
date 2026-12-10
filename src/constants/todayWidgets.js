/**
 * The names of the home screen's Today widgets — v4.21.6, DESIGN §2.295.
 *
 * One place for the heading on each widget, its hide and move labels, and
 * TodayHome's *Add widget* menu, so the three cannot drift. The ids are
 * `TODAY_WIDGETS` in `src/lib/todayLayout.js`.
 */
import { translate as t } from '@nextcloud/l10n'

/**
 * @param {string} id
 * @return {string}
 */
export function todayWidgetName(id) {
	switch (id) {
	// TRANSLATORS: home screen widget name: the greeting with the date and five numbers (missed, unread messages, done today, appointments, due tomorrow)
	case 'day': return t('teamhub', 'Your day')
	// TRANSLATORS: home screen widget name and heading: the message Nextcloud administrators write for all users
	case 'message': return t('teamhub', 'Admin message')
	// v4.21.23 — renamed from Where you work (Justin, 2026-12-08): it holds
	// where you work, who you can meet and this week's birthdays. The id stays.
	case 'where': return t('teamhub', 'People')
	case 'appointments': return t('teamhub', 'Your appointments')
	case 'due': return t('teamhub', 'Due today')
	case 'tomorrow': return t('teamhub', 'Tomorrow')
	case 'shifts': return t('teamhub', 'Shifts')
	default: return ''
	}
}
