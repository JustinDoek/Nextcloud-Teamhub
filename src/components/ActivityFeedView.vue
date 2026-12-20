<template>
    <div class="activity-feed">
        <div class="activity-feed__header">
            <h2 class="activity-feed__title">{{ t('teamhub', 'Team activity') }}</h2>
            <span class="activity-feed__subtitle">{{ t('teamhub', 'Past 30 days') }}</span>
            <!-- v3.100.15: NcButton (was a raw <button> with bespoke
                 hover / focus CSS). -->
            <NcButton
                variant="tertiary"
                :aria-label="t('teamhub', 'Refresh activity')"
                :title="t('teamhub', 'Refresh activity')"
                :disabled="loading"
                @click="load">
                <template #icon>
                    <Refresh :size="ICON_BODY" aria-hidden="true" />
                </template>
            </NcButton>
        </div>

        <!-- Loading -->
        <div v-if="loading" class="activity-feed__loading">
            <NcLoadingIcon :size="ICON_LARGE" />
        </div>

        <!-- Empty -->
        <NcEmptyContent
            v-else-if="!grouped.length"
            :name="t('teamhub', 'No activity this week')"
            :description="t('teamhub', 'Activity from files, calendar, tasks and team changes will appear here')">
            <template #icon><ClockOutline :size="ICON_XL" /></template>
        </NcEmptyContent>

        <!-- Grouped by day -->
        <div v-else class="activity-feed__days">
            <div
                v-for="group in grouped"
                :key="group.label"
                class="activity-feed__day">
                <div class="activity-feed__day-label">{{ group.label }}</div>
                <ul class="activity-feed__list">
                    <li
                        v-for="item in group.items"
                        :key="item.activity_id"
                        class="activity-feed__item">
                        <!-- Badge -->
                        <div class="activity-feed__badge" :class="'activity-feed__badge--' + item.app">
                            <component :is="iconComponent(item.icon)" :size="ICON_INLINE" />
                        </div>
                        <!-- Body -->
                        <div class="activity-feed__body">
                            <div class="activity-feed__row">
                                <NcAvatar
                                    v-if="item.user"
                                    :user="item.user"
                                    :display-name="item.user"
                                    :size="AVATAR_MD"
                                    :hide-status="true"
                                    :disable-menu="true"
                                    class="activity-feed__avatar" />
                                <!--
                                    File activities make the subject itself the
                                    affordance — the filename is what the user is
                                    reaching for, and the 11px icon on the second
                                    line was too small a target to find.

                                    An <a> rather than a <button>: this navigates
                                    to a resource, so ctrl/middle-click gets a
                                    real new tab for free, and it escapes NC's
                                    global button reset (min-height: 44px would
                                    have stretched every row).
                                -->
                                <a
                                    v-if="itemTarget(item)"
                                    :href="itemLink(item)"
                                    class="activity-feed__subject activity-feed__subject--open"
                                    :title="itemTitle(item)"
                                    @click="onItemOpen($event, item)">
                                    {{ item.subjectText }}
                                </a>
                                <span v-else class="activity-feed__subject">{{ item.subjectText }}</span>
                            </div>
                            <div class="activity-feed__meta">
                                <span class="activity-feed__app-label">{{ appLabel(item.app, item) }}</span>
                                <span class="activity-feed__sep">·</span>
                                <span class="activity-feed__time">{{ formatTime(item.datetime) }}</span>
                                <a
                                    v-if="item.link"
                                    :href="itemLink(item)"
                                    target="_blank"
                                    rel="noopener"
                                    class="activity-feed__link"
                                    :aria-label="openLabel(item)"
                                    :title="openLabel(item)"
                                    @click="onItemOpen($event, item)">
                                    <OpenInNew :size="ICON_INLINE" />
                                </a>
                            </div>
                        </div>
                    </li>
                </ul>
            </div>
        </div>
    </div>
</template>

<script>
import { mapState } from 'vuex'
import { translate as t } from '@nextcloud/l10n'
import { formatTime as fmtTime, formatIsoDate, zonedIsoDate, todayIso, shiftIsoDate } from '../lib/localDate.js'
import { generateUrl } from '@nextcloud/router'
import { fileIdFromUrl, isPlainClick, resolveInternalTarget } from '../lib/internalLinks.js'
import axios from '@nextcloud/axios'
import { NcLoadingIcon, NcEmptyContent, NcAvatar, NcButton } from '@nextcloud/vue'
import AccountMultiple from 'vue-material-design-icons/AccountMultiple.vue'
import File            from 'vue-material-design-icons/File.vue'
import FilePlus        from 'vue-material-design-icons/FilePlus.vue'
import FileEdit        from 'vue-material-design-icons/FileEdit.vue'
import FileRemove      from 'vue-material-design-icons/FileRemove.vue'
import CardText        from 'vue-material-design-icons/CardText.vue'
import Calendar        from 'vue-material-design-icons/Calendar.vue'
import Chat            from 'vue-material-design-icons/Chat.vue'
import Bell            from 'vue-material-design-icons/Bell.vue'
import OpenInNew       from 'vue-material-design-icons/OpenInNew.vue'
import Refresh         from 'vue-material-design-icons/Refresh.vue'
import ClockOutline    from 'vue-material-design-icons/ClockOutline.vue'
import WalletOutline   from 'vue-material-design-icons/WalletOutline.vue'
import Lifebuoy from 'vue-material-design-icons/Lifebuoy.vue'
import { deskActivityLine, isDeskActivity } from '../constants/serviceTeams.js'
import { ICON_BODY, ICON_INLINE, ICON_LARGE, ICON_XL, AVATAR_MD } from '../constants/uiTokens.js'

const ICON_MAP = {
    AccountMultiple, File, FilePlus, FileEdit, FileRemove,
    CardText, Calendar, Chat, Bell,
    ClockOutline, WalletOutline,
    // v4.10.27 — a service team's desk events.
    Lifebuoy,
}
const APP_LABELS = {
    circles: 'Team', files: 'Files', files_sharing: 'Sharing',
    deck: 'Deck', calendar: 'Calendar', spreed: 'Talk', dav: 'Calendar',
    teamhub: 'Project',
}

// Minutes → "1h 30m" / "45m" — matches ProjectTimeView.vue's formatHours so
// activity strings read the same as the Time tab.
function formatMinutes(mins) {
    const m = Math.max(0, Math.round(mins || 0))
    if (m < 60) return t('teamhub', '{m}m', { m })
    const h = Math.floor(m / 60)
    const rem = m % 60
    if (rem === 0) return t('teamhub', '{h}h', { h })
    return t('teamhub', '{h}h {m}m', { h, m: rem })
}

// Minor units → "€12.34" / "12.34". Best-effort — we don't have the currency
// on the audit row so we fall back to a raw 2-decimal number.
function formatMinorMoney(minor) {
    const value = (Number(minor) || 0) / 100
    try {
        return new Intl.NumberFormat(undefined, {
            minimumFractionDigits: 2, maximumFractionDigits: 2,
        }).format(value)
    } catch (_) {
        return value.toFixed(2)
    }
}

function dayLabel(dateStr) {
    // Which day an instant falls on is a question about the reader's
    // calendar, so both the value and "today" are resolved in their zone
    // rather than the browser's.
    const iso = zonedIsoDate(dateStr)
    if (!iso) return ''
    const today = todayIso()
    if (iso === today) return 'Today'
    if (iso === shiftIsoDate(today, { days: -1 })) return 'Yesterday'
    return formatIsoDate(iso, { weekday: 'long', month: 'short', day: 'numeric' })
}

/**
 * Wrap a dynamic value for safe substitution into a translated string that
 * will be rendered via plain {{ }} text interpolation — never v-html.
 *
 * @nextcloud/l10n's t() HTML-escapes named placeholder values by default
 * (so the result is safe to insert via v-html elsewhere in NC). subjectText
 * here is always rendered as a Vue text node, which Vue already escapes on
 * its own — so without this wrapper, a username or filename containing a
 * literal `"` ends up as a visible `&quot;` instead of a quote mark (v3.78.7
 * bugfix — mirrors the same fix in ActivityWidget.vue).
 */
function raw(value) {
    return { value: value ?? '', escape: false }
}

export default {
    name: 'ActivityFeedView',
    components: {
        NcLoadingIcon, NcEmptyContent, NcAvatar, NcButton,
        OpenInNew, Refresh, ClockOutline, WalletOutline,
        AccountMultiple, File, FilePlus, FileEdit, FileRemove,
        CardText, Calendar, Chat, Bell,
    },
    data() {
        return { ICON_BODY, ICON_INLINE, ICON_LARGE, ICON_XL, AVATAR_MD, activities: [], loading: false }
    },

    computed: {
        ...mapState(['currentTeamId']),
        grouped() {
            // Group by calendar day, newest day first. The formatted subject is
            // computed here (once per activity, when `activities` changes) rather
            // than via an in-template {{ formatSubject(item) }} call that re-ran
            // the full branch ladder for every item on every render (perf pass V6).
            const map = new Map()
            for (const item of this.activities) {
                const label = dayLabel(item.datetime)
                if (!map.has(label)) map.set(label, [])
                map.get(label).push({ ...item, subjectText: this.formatSubject(item) })
            }
            return Array.from(map.entries()).map(([label, items]) => ({ label, items }))
        },
    },
    watch: {
        currentTeamId(id) { if (id) this.load() },
    },
    mounted() {
        if (this.currentTeamId) this.load()
    },
    methods: {
        t,
        async load() {
            if (!this.currentTeamId) return
            this.loading = true
            try {
                // Fetch last 7 days: request 100 items; backend sorts newest-first
                // Fetch past 30 days server-side using since parameter
                const monthAgo = Math.floor((Date.now() - 30 * 24 * 60 * 60 * 1000) / 1000)
                const { data } = await axios.get(
                    generateUrl(`/apps/teamhub/api/v1/teams/${this.currentTeamId}/activity?limit=100&since=${monthAgo}`)
                )
                this.activities = data.activities || []
            } catch (e) {
                this.activities = []
            } finally {
                this.loading = false
            }
        },
        iconComponent(name) { return ICON_MAP[name] || Bell },
        appLabel(app, item = null) {
            // v4.10.27 — a desk event is TeamHub's, but not a project event.
            if (isDeskActivity(item)) {
                // TRANSLATORS: activity source label for a service team's request events
                return t('teamhub', 'Requests')
            }
            return APP_LABELS[app] || app
        },

        /**
         * File id for a file activity, or null for anything else (v4.5.6).
         * NC's activity rows use object_type 'files' with the file id in
         * object_id; where that is missing we fall back to parsing the link,
         * which NC builds as /f/{id} for file events.
         */
        itemFileId(item) {
            // Three sources, most reliable first, because a single field has
            // proven not to be enough across NC versions and event types:
            //  1. oc_activity's own object reference — NC's file listeners
            //     publish setObject('files', fileId), and TeamHub passes both
            //     straight through. Also accept app === 'files', since some
            //     event types set the app but a different object_type.
            //  2. the row's link, which NC builds via
            //     files.viewcontroller.showFile → /f/{id}.
            //  3. nothing — a Deck, Calendar or Talk activity. Left as a
            //     plain, non-clickable subject with NC's own link.
            if (item.object_type === 'files' || item.app === 'files') {
                const id = Number(item.object_id)
                if (Number.isSafeInteger(id) && id > 0) {
                    return id
                }
            }
            return fileIdFromUrl(item.link)
        },

        /**
         * What this activity points at, if TeamHub can open it (v4.5.11).
         * 4.5.8 handled files only, so Deck and Calendar entries still escaped
         * into a new window — the resolver covers all three.
         *
         * The object reference is preferred for files because it is the most
         * reliable source; everything else is recognised from the row's link,
         * which NC builds with the app's own deep-link route.
         */
        itemTarget(item) {
            const fileId = this.itemFileId(item)
            if (fileId !== null) {
                return { type: 'file', fileId }
            }
            const target = resolveInternalTarget(item.link)
            return target && this.$store.getters.canOpenInEmbed(target) ? target : null
        },

        /** Native href — the fallback for ctrl/middle-click. */
        itemLink(item) {
            return item.link
        },

        /** Tooltip: files gain the conversation, the rest just stay in the team. */
        itemTitle(item) {
            return this.itemTarget(item)?.type === 'file'
                ? t('teamhub', 'Open with the team conversation')
                : t('teamhub', 'Open in TeamHub')
        },

        /**
         * The icon link's name. `escape: false` because Vue escapes the
         * attribute itself; t() on top of that reads out "&amp;".
         */
        openLabel(item) {
            return t('teamhub', 'Open {title}', { title: { value: item.subjectText, escape: false } })
        },

        /**
         * Open the activity's subject in the tab that owns it, instead of a new
         * browser tab. Modified clicks keep the native behaviour.
         */
        onItemOpen(event, item) {
            const target = this.itemTarget(item)
            if (!target || !isPlainClick(event)) {
                return
            }
            event.preventDefault()
            this.$store.dispatch('openInEmbed', target)
        },
        formatSubject(item) {
            const s = item.subject || ''
            const user = item.user || ''
            // Fallback wrapper for any subject we don't map explicitly. The detail
            // value is machine-derived (raw subject, underscores -> spaces), so it
            // is data, not translatable copy — only the wrapper is translated.
            const detail = s.replace(/_/g, ' ')
            // TRANSLATORS: fallback activity line, e.g. "alice · card moved". {user} is a name, {detail} is a machine-generated description.
            const fallback = user ? t('teamhub', '{user} · {detail}', { user: raw(user), detail: raw(detail) }) : detail

            // TeamHub project events — time logs + budget expenses (v3.96.0)
            if (item.app === 'teamhub') {
                // v4.10.27 — a service team's desk events (shared wording).
                if (isDeskActivity(item)) {
                    return deskActivityLine(item, raw) || fallback
                }
                const p     = item.subjectparams || {}
                const mins  = p.minutes || 0
                const hours = formatMinutes(mins)
                const proj  = formatMinorMoney(p.projected_minor || 0)
                const real  = p.real_minor !== null && p.real_minor !== undefined
                    ? formatMinorMoney(p.real_minor) : null

                // TRANSLATORS: activity line — {user} is a display name, {hours} is e.g. "1h 30m"
                if (s === 'project.time_log_added')     return t('teamhub', '{user} logged {hours}', { user: raw(user), hours: raw(hours) })
                // TRANSLATORS: activity line — {user} is a display name
                if (s === 'project.time_log_updated')   return t('teamhub', '{user} updated a time entry', { user: raw(user) })
                // TRANSLATORS: activity line — {user} is a display name
                if (s === 'project.time_log_deleted')   return t('teamhub', '{user} removed a time entry', { user: raw(user) })
                // TRANSLATORS: activity line — {user} is a display name, {amount} is a formatted money value
                if (s === 'project.expense_added') {
                    return real !== null
                        ? t('teamhub', '{user} added an expense ({amount})', { user: raw(user), amount: raw(real) })
                        : t('teamhub', '{user} added an expense ({amount})', { user: raw(user), amount: raw(proj) })
                }
                // TRANSLATORS: activity line — {user} is a display name
                if (s === 'project.expense_updated')    return t('teamhub', '{user} updated an expense', { user: raw(user) })
                // TRANSLATORS: activity line — {user} is a display name
                if (s === 'project.expense_deleted')    return t('teamhub', '{user} removed an expense', { user: raw(user) })
                return fallback
            }

            // Circles — member events
            if (item.app === 'circles') {
                // TRANSLATORS: activity line — {user} is a display name
                if (s === 'circle_member_joined' || s.includes('member_join') || s.includes('joined')) return t('teamhub', '{user} joined the team', { user: raw(user) })
                // TRANSLATORS: activity line — {user} is a display name
                if (s === 'circle_member_left'   || s.includes('member_left') || s.includes('left'))   return t('teamhub', '{user} left the team', { user: raw(user) })
                // TRANSLATORS: activity line — {user} is a display name
                if (s === 'circle_member_added'  || s.includes('member_add'))                          return t('teamhub', '{user} was added to the team', { user: raw(user) })
                // TRANSLATORS: activity line — {user} is a display name
                if (s === 'circle_member_removed'|| s.includes('member_remove'))                       return t('teamhub', '{user} was removed from the team', { user: raw(user) })
                return fallback
            }

            // Files
            if (item.app === 'files' || item.app === 'files_sharing') {
                const file = item.file ? item.file.split('/').pop() : (item.object_id || '')
                // TRANSLATORS: activity line — {user} is a display name, {file} is a filename
                if (s.includes('created'))  return t('teamhub', '{user} uploaded {file}', { user: raw(user), file: raw(file) })
                // TRANSLATORS: activity line — {user} is a display name, {file} is a filename
                if (s.includes('changed'))  return t('teamhub', '{user} edited {file}', { user: raw(user), file: raw(file) })
                // TRANSLATORS: activity line — {user} is a display name, {file} is a filename
                if (s.includes('deleted'))  return t('teamhub', '{user} deleted {file}', { user: raw(user), file: raw(file) })
                // TRANSLATORS: activity line — {user} is a display name, {file} is a filename
                if (s.includes('restored')) return t('teamhub', '{user} restored {file}', { user: raw(user), file: raw(file) })
                // TRANSLATORS: activity line — {user} is a display name
                if (s.includes('shared'))   return t('teamhub', '{user} shared a file', { user: raw(user) })
                return user ? t('teamhub', '{user} · {detail}', { user: raw(user), detail: raw(file) }) : file
            }

            // Deck — exact subject strings from oc_activity
            if (item.app === 'deck') {
                // TRANSLATORS: activity line — {user} is a display name
                if (s === 'card_create')             return t('teamhub', '{user} created a card', { user: raw(user) })
                // TRANSLATORS: activity line — {user} is a display name
                if (s === 'card_update_title')       return t('teamhub', '{user} renamed a card', { user: raw(user) })
                // TRANSLATORS: activity line — {user} is a display name
                if (s === 'card_update_description') return t('teamhub', '{user} updated a card description', { user: raw(user) })
                // TRANSLATORS: activity line — {user} is a display name
                if (s === 'card_update_duedate')     return t('teamhub', '{user} set a card due date', { user: raw(user) })
                // TRANSLATORS: activity line — {user} is a display name
                if (s === 'card_update_archive')     return t('teamhub', '{user} archived a card', { user: raw(user) })
                // TRANSLATORS: activity line — {user} is a display name
                if (s === 'card_delete')             return t('teamhub', '{user} deleted a card', { user: raw(user) })
                // TRANSLATORS: activity line — {user} is a display name
                if (s === 'card_user_assign')        return t('teamhub', '{user} assigned a card', { user: raw(user) })
                // TRANSLATORS: activity line — {user} is a display name
                if (s === 'card_user_unassign')      return t('teamhub', '{user} unassigned a card', { user: raw(user) })
                // TRANSLATORS: activity line — {user} is a display name; "list" = a Deck column/stack, not a bullet list
                if (s === 'stack_create')            return t('teamhub', '{user} created a list', { user: raw(user) })
                // TRANSLATORS: activity line — {user} is a display name; "list" = a Deck column/stack, not a bullet list
                if (s === 'stack_update')            return t('teamhub', '{user} renamed a list', { user: raw(user) })
                // TRANSLATORS: activity line — {user} is a display name; "list" = a Deck column/stack, not a bullet list
                if (s === 'stack_delete')            return t('teamhub', '{user} deleted a list', { user: raw(user) })
                // TRANSLATORS: activity line — {user} is a display name; "board" = a Deck board
                if (s === 'board_create')            return t('teamhub', '{user} created the board', { user: raw(user) })
                // TRANSLATORS: activity line — {user} is a display name; "board" = a Deck board
                if (s === 'board_update')            return t('teamhub', '{user} updated the board', { user: raw(user) })
                // TRANSLATORS: activity line — {user} is a display name; "board" = a Deck board
                if (s === 'board_delete')            return t('teamhub', '{user} deleted the board', { user: raw(user) })
                // TRANSLATORS: activity line — {user} is a display name; "board" = a Deck board
                if (s === 'board_share')             return t('teamhub', '{user} shared the board', { user: raw(user) })
                // TRANSLATORS: activity line — {user} is a display name
                if (s === 'label_assign')            return t('teamhub', '{user} added a label', { user: raw(user) })
                // TRANSLATORS: activity line — {user} is a display name
                if (s === 'label_unassign')          return t('teamhub', '{user} removed a label', { user: raw(user) })
                return fallback
            }

            // Calendar / DAV — real subject strings from oc_activity
            if (item.app === 'calendar' || item.app === 'dav') {
                // TRANSLATORS: activity line — {user} is a display name
                if (s.includes('add_event') || s.includes('created')) return t('teamhub', '{user} created an event', { user: raw(user) })
                // TRANSLATORS: activity line — {user} is a display name
                if (s.includes('update_event') || s.includes('updated')) return t('teamhub', '{user} updated an event', { user: raw(user) })
                // TRANSLATORS: activity line — {user} is a display name
                if (s.includes('delete_event') || s.includes('deleted')) return t('teamhub', '{user} deleted an event', { user: raw(user) })
                // TRANSLATORS: activity line — {user} is a display name
                if (s === 'calendar_add_self' || s.includes('calendar_add')) return t('teamhub', '{user} added a calendar', { user: raw(user) })
                // TRANSLATORS: activity line — {user} is a display name
                if (s === 'calendar_update_self' || s.includes('calendar_update')) return t('teamhub', '{user} updated a calendar', { user: raw(user) })
                // TRANSLATORS: activity line — {user} is a display name
                if (s === 'calendar_delete_self' || s.includes('calendar_delete')) return t('teamhub', '{user} deleted a calendar', { user: raw(user) })
                const calDetail = s.replace(/_self$|_by$/g, '').replace(/_/g, ' ')
                return user ? t('teamhub', '{user} · {detail}', { user: raw(user), detail: raw(calDetail) }) : calDetail
            }

            // Talk
            if (item.app === 'spreed') {
                // TRANSLATORS: activity line — {user} is a display name
                if (s.includes('call'))    return t('teamhub', '{user} started a call', { user: raw(user) })
                // TRANSLATORS: activity line — {user} is a display name
                if (s.includes('message')) return t('teamhub', '{user} sent a message', { user: raw(user) })
                return fallback
            }

            return fallback
        },
        formatTime(datetime) {
            return fmtTime(datetime, { hour: '2-digit', minute: '2-digit' })
        },
    },
}
</script>

<style scoped>
.activity-feed {
    padding: 24px;
    max-width: 720px;
    height: 100%;
    overflow-y: auto;
    box-sizing: border-box;
}

.activity-feed__header {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-bottom: 24px;
}

.activity-feed__title {
    font-size: var(--th-font-heading-lg);
    font-weight: 600;
    margin: 0;
}

.activity-feed__subtitle {
    font-size: var(--th-font-meta);
    color: var(--color-text-maxcontrast);
    margin-inline-end: auto;
}

/* v3.100.15: the .activity-feed__refresh block was retired when the
   raw <button> became NcButton; NcButton owns hover / focus / sizing. */

.activity-feed__loading {
    display: flex;
    justify-content: center;
    padding: 40px;
}

.activity-feed__days {
    display: flex;
    flex-direction: column;
    gap: 24px;
}

.activity-feed__day-label {
    font-size: var(--th-font-meta);
    font-weight: 600;
    color: var(--color-text-maxcontrast);
    padding-bottom: 8px;
    border-bottom: 1px solid var(--color-border);
    margin-bottom: 4px;
}

.activity-feed__list {
    list-style: none;
    padding: 0;
    margin: 0;
}

.activity-feed__item {
    display: flex;
    align-items: flex-start;
    gap: 8px;
    padding: 8px 0;
    border-bottom: 1px solid var(--color-border-dark);
}

.activity-feed__item:last-child {
    border-bottom: none;
}

.activity-feed__badge {
    flex-shrink: 0;
    width: 28px;
    height: 28px;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    margin-top: 1px;
    background: var(--color-background-dark);
    color: var(--color-text-maxcontrast);
}

/* v3.100.16: previously a Google-Material palette (soft tinted
   backgrounds with dark-tone text) pinned in raw hex — see gui.md § 2.
   The badges are categorical source markers (Files / Deck / Calendar /
   Talk / Circles), not state signals; the badge's icon carries the
   visual distinction between apps, and the row typography carries the
   information. Every variant now shares one neutral surface using NC
   theme tokens so it renders correctly in light AND dark themes and
   follows any branded theme. */
.activity-feed__badge--circles,
.activity-feed__badge--files,
.activity-feed__badge--files_sharing,
.activity-feed__badge--deck,
.activity-feed__badge--calendar,
.activity-feed__badge--dav,
.activity-feed__badge--spreed {
    background: var(--color-background-dark);
    color: var(--color-main-text);
}

.activity-feed__body {
    flex: 1;
    min-width: 0;
}

.activity-feed__row {
    display: flex;
    align-items: center;
    gap: 8px;
}

.activity-feed__subject {
    font-size: var(--th-font-meta);
    color: var(--color-main-text);
    line-height: 1.4;
}

/* Clickable subject for file activities. Sits in the row exactly as the plain
   <span> does — the only visible difference is the hover underline and the
   focus ring, so the feed keeps its rhythm. */
.activity-feed__subject--open {
    color: var(--color-main-text);
    text-decoration: none;
    cursor: pointer;
    border-radius: var(--border-radius-small);
}
.activity-feed__subject--open:hover {
    text-decoration: underline;
}
/* Split from :hover per SKILLS.md § focus visibility — grouping them would
   silence the keyboard focus ring. */
.activity-feed__subject--open:focus-visible {
    text-decoration: underline;
    outline: 2px solid var(--color-primary-element);
    outline-offset: 2px;
}

.activity-feed__meta {
    display: flex;
    align-items: center;
    gap: 4px;
    margin-top: 4px;
    font-size: var(--th-font-meta);
    color: var(--color-text-maxcontrast);
}

.activity-feed__sep { opacity: 0.5; }

.activity-feed__link {
    display: inline-flex;
    align-items: center;
    color: var(--color-text-maxcontrast);
    opacity: 0.6;
    transition: opacity var(--animation-quick);
}

.activity-feed__link:hover { opacity: 1; color: var(--color-primary-element); }
</style>
