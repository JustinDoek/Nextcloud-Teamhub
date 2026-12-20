<template>
    <div class="th-personal">
        <!-- v4.22.64 (DESIGN §2.340): one line per setting, with the name of
             the section, what it does and the switch in three columns. The
             explanations are behind the (i) beside the name (§2.339). -->
        <div class="th-personal__box">
            <div class="th-personal__grid">
                <!-- Always there, with or without People, so Settings →
                     Personal → TeamHub is never an empty page (v4.4.12). -->
                <SettingsGridSection
                    v-for="section in switchSections"
                    :key="section.name"
                    :name="section.name"
                    :title="section.title"
                    :texts="section.texts"
                    :rows="section.rows"
                    @toggle="(key, value) => onGridToggle(section, key, value)" />

                <!-- v4.13.5 — the viewer's own OpenProject account. Hidden
                     unless an administrator has configured a connection: what
                     somebody cannot act on is hidden, not shown disabled.
                     v4.13.21 — `id` so every Connect button in the app can
                     land on this section; `openProjectUrl` in
                     src/lib/openProject.js builds that link. -->
                <SettingsGridSection
                    v-if="showOpenProject"
                    id="openproject"
                    name="th-personal-openproject"
                    :title="t('teamhub', 'OpenProject')"
                    :texts="opConn.connected
                        ? [t('teamhub', 'Your OpenProject account is connected. TeamHub shows you only what OpenProject lets you see.')]
                        : []">
                    <div class="th-personal__openproject">
                        <p v-if="!opConn.connected">
                            {{ t('teamhub', 'Connect your OpenProject account to see your projects and work packages in TeamHub.') }}
                        </p>
                        <p v-else-if="opConn.openProjectUser">
                            {{ t('teamhub', 'Connected as {name}', { name: opConn.openProjectUser }) }}
                        </p>
                        <p v-if="opMessage" class="th-personal__note" role="status">{{ opMessage }}</p>
                        <p v-if="opError" class="th-personal__error" role="alert">{{ opError }}</p>
                    </div>
                    <NcButton v-if="!opConn.connected" variant="primary" :disabled="opBusy" @click="connectOpenProject">
                        {{ t('teamhub', 'Connect OpenProject account') }}
                    </NcButton>
                    <NcButton v-else :disabled="opBusy" @click="disconnectOpenProject">
                        {{ t('teamhub', 'Disconnect') }}
                    </NcButton>
                </SettingsGridSection>
            </div>

            <!-- v4.20.12 (DESIGN §2.265) — the switches save themselves. One
                 status line for the whole grid: one per section would give
                 every section an empty line. A failed write puts the switch
                 back, so Retry asks for the other position again. -->
            <AutosaveStatus
                :saving="saveStatus.saving"
                :saved="saveStatus.saved"
                :error="saveStatus.error"
                @retry="saveStatus.retry()" />
        </div>

        <!-- People contains the former Presence schedules and the new optional collaboration profile. -->
        <template v-if="presenceModuleEnabled">
            <PeopleProfilePanel ref="profile" @privacy="privacy = $event" />
            <MyPresencePanel ref="workplace" @loaded="onWorkplaceLoaded" />
        </template>
    </div>
</template>

<script>
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import { NcButton } from '@nextcloud/vue'
import AutosaveStatus from './AutosaveStatus.vue'
import MyPresencePanel from './MyPresencePanel.vue'
import PeopleProfilePanel from './PeopleProfilePanel.vue'
import SettingsGridSection from './SettingsGridSection.vue'

export default {
    name: 'PersonalSettingsPanel',
    components: {
        AutosaveStatus, NcButton, MyPresencePanel, PeopleProfilePanel, SettingsGridSection,
    },
    props: {
        presenceModuleEnabled: {
            type: Boolean,
            default: false,
        },
        initialGettingStartedHint: {
            type: Boolean,
            default: true,
        },
        /**
         * v4.21.51 (DESIGN §2.314) — a section to open at: `my-workplace`
         * (Today's People card). Without it, `#my-workplace` in the URL does
         * the same on the Nextcloud settings page.
         */
        focusSection: {
            type: String,
            default: null,
        },
    },
    data() {
        return {
            // Seeded from the template's data attribute so the switch renders
            // in its correct position immediately — no GET on mount, no flash
            // of the default-on state for a user who turned it off.
            gettingStartedHint: this.initialGettingStartedHint,
            saving: false,
            saved: false,
            saveError: '',
            savedTimer: null,
            // v4.20.15 — busy times on team calendars. Default on, the
            // server's default too; the switch stays disabled until the GET
            // says what this user chose.
            showBusy: true,
            busyPrefLoaded: false,
            busySaving: false,
            busySaved: false,
            busySaveError: '',
            busySavedTimer: null,
            // v4.21.48 — the morning briefing. Default on, as on the server;
            // shown once the licence answered, enabled once the GET did.
            briefingAvailable: false,
            // v4.22.68 — false while an administrator has it off for everyone.
            briefingAllowed: false,
            morningBriefing: true,
            briefingPrefLoaded: false,
            briefingSaving: false,
            briefingSaved: false,
            briefingSaveError: '',
            briefingSavedTimer: null,
            // v4.22.18 - what members on other servers may see. Off by
            // default, as on the server; the section shows once the GET
            // says the administrator allows teams across servers.
            federatedTeamsEnabled: false,
            sharePresence: false,
            shareContact: false,
            federatedPrefLoaded: false,
            federatedSaving: false,
            federatedSaved: false,
            federatedSaveError: '',
            federatedSavedTimer: null,
            // The section of the grid that was changed last, by name.
            lastSection: '',
            // v4.22.64 - the privacy switches of the collaboration profile,
            // as PeopleProfilePanel reports them. The profile is saved as a
            // whole, so that panel keeps the values and does the saving.
            privacy: {
                loaded: false,
                shareBirthday: true,
                shareAnniversary: true,
                shareHobbies: true,
                saving: false,
                saved: false,
                error: '',
            },
            // v4.13.5 — the viewer's own OpenProject connection.
            opConn: {
                configured: false,
                connected: false,
                openProjectUser: null,
            },
            opBusy: false,
            opMessage: '',
            opError: '',
        }
    },
    computed: {
        /**
         * Show the section when TeamHub's OpenProject connection is set up
         * (since v4.22.39 the only one). Hidden otherwise: a member on an
         * instance with no OpenProject has no use for a section explaining
         * one, and CLAUDE.md's rule is that what somebody cannot act on is
         * hidden.
         */
        showOpenProject() {
            return this.opConn.configured
        },

        /** The sections with switches, in the order they are shown. */
        switchSections() {
            const sections = [{
                name: 'th-personal-getting-started',
                title: t('teamhub', 'Getting started'),
                // Said, so that somebody on a licensed instance does not
                // wonder why the switch appears to do nothing.
                texts: [t('teamhub', 'The reminder only appears on instances without a TeamHub license.')],
                rows: [{
                    key: 'hint',
                    label: t('teamhub', 'Show a short reminder in the TeamHub sidebar pointing at the help and documentation button.'),
                    value: this.gettingStartedHint,
                    disabled: this.saving,
                }],
                toggle: (key, value) => this.onToggle(value),
            }, {
                // v4.20.15 (DESIGN §2.267) — busy times on team calendars.
                name: 'th-personal-busy',
                title: t('teamhub', 'Team calendars'),
                texts: [
                    t('teamhub', 'The people on your teams can see when you are busy on the team calendar, and which hours are outside the working hours you set in Nextcloud. Only the times are shown, never what the event is. Events you show as free in Calendar do not count.'),
                    t('teamhub', 'This only affects TeamHub. Anyone who adds you to an event in Calendar can still see when you are busy, as Nextcloud always allows.'),
                ],
                rows: [{
                    key: 'show',
                    label: t('teamhub', 'Show my busy times on team calendars'),
                    value: this.showBusy,
                    disabled: !this.busyPrefLoaded || this.busySaving,
                }],
                toggle: (key, value) => this.onBusyToggle(value),
            }]
            // v4.21.48 (DESIGN §2.311) — only on a licensed instance: Today,
            // whose numbers the briefing carries, is licensed, so elsewhere
            // nothing is ever sent.
            if (this.briefingAvailable && this.briefingAllowed) {
                sections.push({
                    name: 'th-personal-briefing',
                    title: t('teamhub', 'Morning briefing'),
                    texts: [t('teamhub', 'At 7:00 in your timezone, a notification says how many items need your action, how many are due today and how many messages are unread, with a link to Today. Nothing is sent when there is nothing to report or on a day you do not work.')],
                    rows: [{
                        key: 'send',
                        label: t('teamhub', 'Send me a morning briefing'),
                        value: this.morningBriefing,
                        disabled: !this.briefingPrefLoaded || this.briefingSaving,
                    }],
                    toggle: (key, value) => this.onBriefingToggle(value),
                })
            }
            // v4.22.18 (DESIGN §2.326) — only while the administrator lets
            // teams cross servers. Nextcloud's online status never crosses
            // and is not offered.
            if (this.federatedTeamsEnabled) {
                const disabled = !this.federatedPrefLoaded || this.federatedSaving
                sections.push({
                    name: 'th-personal-federated',
                    title: t('teamhub', 'Teams on other servers'),
                    texts: [
                        t('teamhub', 'Some of your teams have members on another Nextcloud server, which another organisation may run. Choose what those members can see about you.'),
                        t('teamhub', 'Your online status is never shown on another server.'),
                    ],
                    rows: [{
                        key: 'sharePresenceWithOtherServers',
                        label: t('teamhub', 'Show my week in People to members on other servers'),
                        value: this.sharePresence,
                        disabled,
                    }, {
                        key: 'shareContactWithOtherServers',
                        label: t('teamhub', 'Show my email address and phone number to members on other servers'),
                        value: this.shareContact,
                        disabled,
                    }],
                    toggle: (key, value) => this.onFederatedToggle(key, value),
                })
            }
            if (this.presenceModuleEnabled) {
                const row = (key, label) => ({ key, label, value: this.privacy[key], disabled: !this.privacy.loaded })
                sections.push({
                    name: 'th-personal-privacy',
                    title: t('teamhub', 'People and celebrations privacy'),
                    texts: [t('teamhub', 'Birthday and anniversary sharing control personal celebrations. People-directory sharing will be used by future features.')],
                    rows: [
                        row('shareBirthday', t('teamhub', 'Allow my birthday in a department birthday widget')),
                        row('shareAnniversary', t('teamhub', 'Allow my work anniversary celebration')),
                        row('shareHobbies', t('teamhub', 'Allow colleagues to see my interests in a future people directory')),
                    ],
                    toggle: (key, value) => this.$refs.profile.setField(key, value),
                })
            }
            return sections
        },

        /** What the status line under the grid says: a failure first, then a save under way. */
        saveStatus() {
            const all = [
                { name: 'th-personal-getting-started', saving: this.saving, saved: this.saved, error: this.saveError, retry: () => this.onToggle(!this.gettingStartedHint) },
                { name: 'th-personal-busy', saving: this.busySaving, saved: this.busySaved, error: this.busySaveError, retry: () => this.onBusyRetry() },
                { name: 'th-personal-briefing', saving: this.briefingSaving, saved: this.briefingSaved, error: this.briefingSaveError, retry: () => this.onBriefingToggle(!this.morningBriefing) },
                { name: 'th-personal-federated', saving: this.federatedSaving, saved: this.federatedSaved, error: this.federatedSaveError, retry: () => this.loadBusyPreference() },
                { name: 'th-personal-privacy', ...this.privacy, retry: () => this.$refs.profile.retry() },
            ]
            // The section changed last goes first, so its failure is not
            // hidden behind an older one.
            all.sort((a, b) => (b.name === this.lastSection) - (a.name === this.lastSection))
            return all.find(one => one.error) || all.find(one => one.saving) || all.find(one => one.saved) || all[0]
        },
    },
    watch: {
        /** The dialog stays mounted between opens: a new request scrolls again. */
        focusSection(section) {
            if (section) {
                this.focusOnSection()
            }
        },
    },
    mounted() {
        this.focusOnSection()
        this.loadBusyPreference()
        this.loadBriefingAvailability()
        this.loadOpenProjectConnection()
        this.readOpenProjectCallbackResult()
    },
    beforeUnmount() {
        clearTimeout(this.savedTimer)
        clearTimeout(this.busySavedTimer)
        clearTimeout(this.briefingSavedTimer)
        clearTimeout(this.federatedSavedTimer)
    },
    methods: {
        t,
        n,

        /** The section asked for, by prop or by URL hash; only ones we know. */
        requestedSection() {
            const wanted = this.focusSection || (window.location.hash || '').slice(1)
            return wanted === 'my-workplace' && this.presenceModuleEnabled ? wanted : null
        },

        /**
         * Scroll the requested section to the top and move focus to its
         * heading, so a keyboard or screen-reader user lands there too. Run
         * at once and again when the workplace panel has loaded, because the
         * panel only reaches its full height then.
         */
        focusOnSection() {
            if (!this.requestedSection()) {
                return
            }
            this.$nextTick(() => {
                const panel = this.$refs.workplace
                const el = panel?.$el
                if (!el || typeof el.scrollIntoView !== 'function') {
                    return
                }
                el.scrollIntoView({ block: 'start' })
                panel.$refs?.title?.focus?.({ preventScroll: true })
            })
        },

        onWorkplaceLoaded() {
            this.focusOnSection()
        },

        onGridToggle(section, key, value) {
            this.lastSection = section.name
            section.toggle(key, value)
        },

        async onToggle(value) {
            const previous = this.gettingStartedHint
            this.gettingStartedHint = value
            this.saving = true
            this.saved = false
            this.saveError = ''
            try {
                await axios.put(generateUrl('/apps/teamhub/api/v1/preferences'), {
                    gettingStartedHint: value,
                })
                this.saved = true
                clearTimeout(this.savedTimer)
                this.savedTimer = setTimeout(() => { this.saved = false }, 2000)
            } catch (error) {
                // Revert so the switch never shows a state the server rejected.
                this.gettingStartedHint = previous
                this.saveError = t('teamhub', 'Could not save {setting}. Try again.', { setting: t('teamhub', 'Getting started') })
            } finally {
                this.saving = false
            }
        },

        // ── Morning briefing (v4.21.48) ──────────────────────────────────

        /** Licensed as App decides it: `none` or `grace`; an unknown answer is not. */
        async loadBriefingAvailability() {
            try {
                const { data } = await axios.get(generateUrl('/apps/teamhub/api/v1/license/entitlements'))
                const level = data?.enforcementLevel
                this.briefingAvailable = level === 'none' || level === 'grace'
            } catch (error) {
                this.briefingAvailable = false
            }
        },

        async onBriefingToggle(value) {
            const previous = this.morningBriefing
            this.morningBriefing = value
            this.briefingSaving = true
            this.briefingSaved = false
            this.briefingSaveError = ''
            try {
                await axios.put(generateUrl('/apps/teamhub/api/v1/preferences'), {
                    morningBriefing: value,
                })
                this.briefingSaved = true
                clearTimeout(this.briefingSavedTimer)
                this.briefingSavedTimer = setTimeout(() => { this.briefingSaved = false }, 2000)
            } catch (error) {
                this.morningBriefing = previous
                this.briefingSaveError = t('teamhub', 'Could not save {setting}. Try again.', { setting: t('teamhub', 'Morning briefing') })
            } finally {
                this.briefingSaving = false
            }
        },

        // ── Busy times on team calendars (v4.20.15) ──────────────────────

        async loadBusyPreference() {
            try {
                const { data } = await axios.get(generateUrl('/apps/teamhub/api/v1/preferences'))
                this.showBusy = data?.showBusyOnTeamCalendars !== false
                this.busyPrefLoaded = true
                // v4.21.48 — the same answer carries the briefing switch.
                this.morningBriefing = data?.morningBriefing !== false
                this.briefingAllowed = data?.morningBriefingAllowed !== false
                this.briefingPrefLoaded = true
                // v4.22.18 - and what members on other servers may see.
                this.federatedTeamsEnabled = data?.federatedTeamsEnabled === true
                this.sharePresence = data?.sharePresenceWithOtherServers === true
                this.shareContact = data?.shareContactWithOtherServers === true
                this.federatedPrefLoaded = true
                this.federatedSaveError = ''
            } catch (error) {
                // Left disabled: a switch whose position is a guess must not
                // be the one somebody flips.
                this.busySaveError = t('teamhub', 'Could not load the setting.')
            }
        },

        /** Retry loads when the load failed, and otherwise repeats the write. */
        onBusyRetry() {
            if (!this.busyPrefLoaded) {
                this.busySaveError = ''
                this.loadBusyPreference()
                return
            }
            this.onBusyToggle(!this.showBusy)
        },

        async onBusyToggle(value) {
            const previous = this.showBusy
            this.showBusy = value
            this.busySaving = true
            this.busySaved = false
            this.busySaveError = ''
            try {
                await axios.put(generateUrl('/apps/teamhub/api/v1/preferences'), {
                    showBusyOnTeamCalendars: value,
                })
                this.busySaved = true
                clearTimeout(this.busySavedTimer)
                this.busySavedTimer = setTimeout(() => { this.busySaved = false }, 2000)
            } catch (error) {
                this.showBusy = previous
                this.busySaveError = t('teamhub', 'Could not save {setting}. Try again.', { setting: t('teamhub', 'Team calendars') })
            } finally {
                this.busySaving = false
            }
        },

        // ── Teams on other servers (v4.22.18) ────────────────────────────

        /**
         * Save one of the two switches. A failed write puts it back, so the
         * switch never shows what the server did not store.
         *
         * @param {string} key sharePresenceWithOtherServers or shareContactWithOtherServers
         * @param {boolean} value the new position
         */
        async onFederatedToggle(key, value) {
            const field = key === 'sharePresenceWithOtherServers' ? 'sharePresence' : 'shareContact'
            const previous = this[field]
            this[field] = value
            this.federatedSaving = true
            this.federatedSaved = false
            this.federatedSaveError = ''
            try {
                await axios.put(generateUrl('/apps/teamhub/api/v1/preferences'), { [key]: value })
                this.federatedSaved = true
                clearTimeout(this.federatedSavedTimer)
                this.federatedSavedTimer = setTimeout(() => { this.federatedSaved = false }, 2000)
            } catch (error) {
                this[field] = previous
                this.federatedSaveError = t('teamhub', 'Could not save {setting}. Try again.', { setting: t('teamhub', 'Teams on other servers') })
            } finally {
                this.federatedSaving = false
            }
        },

        // ── OpenProject (v4.13.5) ────────────────────────────────────────

        async loadOpenProjectConnection() {
            try {
                const { data } = await axios.get(generateUrl('/apps/teamhub/api/v1/openproject/connection'))
                this.opConn.configured = !!data?.configured && !!data?.methodSupported
                this.opConn.connected = !!data?.connected
                this.opConn.openProjectUser = data?.openProjectUser || null
            } catch (error) {
                // A 403 here is the ordinary case on an instance where the
                // OpenProject module is off — the section stays hidden and
                // nothing is said, which is the right outcome.
                this.opConn.configured = false
            }
        },

        /**
         * The callback redirects back here with `?openprojectResult=…`.
         * Read it, say what happened, and strip it from the URL so a
         * reload does not repeat a stale message.
         */
        readOpenProjectCallbackResult() {
            const params = new URLSearchParams(window.location.search)
            const result = params.get('openprojectResult')
            if (!result) {
                return
            }
            if (result === 'connected') {
                this.opMessage = t('teamhub', 'Your OpenProject account is connected.')
            } else if (result === 'declined') {
                this.opError = t('teamhub', 'The connection was not approved in OpenProject.')
            } else if (result === 'state_mismatch') {
                this.opError = t('teamhub', 'That took too long, or the response did not match. Try connecting again.')
            } else {
                this.opError = t('teamhub', 'OpenProject did not complete the connection. Ask your administrator to check the OpenProject connection settings.')
            }
            params.delete('openprojectResult')
            const query = params.toString()
            window.history.replaceState({}, '', window.location.pathname + (query ? '?' + query : '') + window.location.hash)
        },

        async connectOpenProject() {
            this.opBusy = true
            this.opError = ''
            this.opMessage = ''
            try {
                const { data } = await axios.post(generateUrl('/apps/teamhub/api/v1/openproject/connection'))
                if (data?.authorizeUrl) {
                    // A full navigation, not a popup: the authorization
                    // happens on the OpenProject origin and comes back to
                    // this page through the callback.
                    window.location.href = data.authorizeUrl
                    return
                }
                this.opError = t('teamhub', 'OpenProject did not complete the connection. Ask your administrator to check the OpenProject connection settings.')
            } catch (error) {
                this.opError = error?.response?.data?.error
                    || t('teamhub', 'OpenProject did not complete the connection. Ask your administrator to check the OpenProject connection settings.')
            } finally {
                this.opBusy = false
            }
        },

        async disconnectOpenProject() {
            this.opBusy = true
            this.opError = ''
            this.opMessage = ''
            try {
                await axios.delete(generateUrl('/apps/teamhub/api/v1/openproject/connection'))
                this.opConn.connected = false
                this.opConn.openProjectUser = null
                this.opMessage = t('teamhub', 'Your OpenProject account is disconnected.')
            } catch (error) {
                this.opError = t('teamhub', 'Could not disconnect. Try again.')
            } finally {
                this.opBusy = false
            }
        },
    },
}
</script>

<style scoped>
/* ── Wrapper ─────────────────────────────────────────────────────────────── */
/* v4.13.74 — the same left edge the admin panel took in v4.13.58, for the same
   reason: Nextcloud positions its navigation-toggle button over the top-left
   of the settings content whenever the settings navigation is closed, and this
   page carried no inline padding at all, so the first heading sat under it.
   The value is copied from `.teamhub-admin` deliberately rather than guessed,
   so Settings → Personal → TeamHub and Settings → Administration → TeamHub
   line up on the same edge when somebody moves between them. */
.th-personal {
    display: flex;
    flex-direction: column;
    box-sizing: border-box;
    padding-inline: calc(var(--default-clickable-area) + var(--th-space-xl)) var(--th-space-lg);
}

/* The sections measure this box: the dialog is narrower than the page. */
.th-personal__box {
    container-type: inline-size;
    max-inline-size: 900px;
    margin-block-end: var(--th-space-lg);
}

.th-personal__grid {
    display: grid;
    grid-template-columns: minmax(0, 260px) minmax(0, 1fr) max-content;
    column-gap: var(--th-space-lg);
}

.th-personal__openproject {
    flex: 1 1 240px;
    min-inline-size: 0;
}

.th-personal__openproject p {
    margin: 0;
}

.th-personal__note {
    font-size: var(--th-font-meta);
    color: var(--color-text-maxcontrast);
}

.th-personal__error {
    font-size: var(--th-font-meta);
    color: var(--color-text-error);
}
</style>
