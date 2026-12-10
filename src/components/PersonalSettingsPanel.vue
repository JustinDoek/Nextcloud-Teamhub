<template>
    <div class="th-personal">
        <!-- v4.4.12 — Getting started. Always rendered, independent of the
             Presence module, so Settings → Personal → TeamHub is never an
             empty page. -->
        <section class="th-personal__section">
            <h2 class="th-personal__title">{{ t('teamhub', 'Getting started') }}</h2>
            <p class="th-personal__desc">
                {{ t('teamhub', 'Show a short reminder in the TeamHub sidebar pointing at the help and documentation button.') }}
            </p>

            <NcCheckboxRadioSwitch
                :model-value="gettingStartedHint"
                :disabled="saving"
                type="switch"
                @update:model-value="onToggle">
                {{ t('teamhub', 'Getting started') }}
            </NcCheckboxRadioSwitch>

            <!-- v4.20.12 (DESIGN §2.265) — every section on this page saves
                 itself and says so in the same line. A failed write puts the
                 switch back, so Retry asks for the other position again. -->
            <AutosaveStatus
                :saving="saving"
                :saved="saved"
                :error="saveError"
                @retry="onToggle(!gettingStartedHint)" />
            <!-- The reminder only exists on instances without a licence, so
                 say so rather than letting a licensed user wonder why the
                 switch appears to do nothing. -->
            <p class="th-personal__note">
                {{ t('teamhub', 'The reminder only appears on instances without a TeamHub license.') }}
            </p>
        </section>

        <!-- v4.20.15 (DESIGN §2.267) — whether the team calendar may show
             this person's busy times to their teammates. Read on mount
             rather than seeded from the template, because the same panel
             also renders inside the app's settings dialog. -->
        <section class="th-personal__section">
            <h2 class="th-personal__title">{{ t('teamhub', 'Team calendars') }}</h2>
            <p class="th-personal__desc">
                {{ t('teamhub', 'The people on your teams can see when you are busy on the team calendar. Only the times are shown, never what the event is. Events you show as free in Calendar do not count.') }}
            </p>

            <NcCheckboxRadioSwitch
                :model-value="showBusy"
                :disabled="!busyPrefLoaded || busySaving"
                type="switch"
                @update:model-value="onBusyToggle">
                {{ t('teamhub', 'Show my busy times on team calendars') }}
            </NcCheckboxRadioSwitch>

            <AutosaveStatus
                :saving="busySaving"
                :saved="busySaved"
                :error="busySaveError"
                @retry="onBusyRetry" />
            <!-- Said plainly so the switch is not mistaken for more than it
                 is: Nextcloud's own free/busy is not TeamHub's to turn off. -->
            <p class="th-personal__note">
                {{ t('teamhub', 'This only affects TeamHub. Anyone who adds you to an event in Calendar can still see when you are busy, as Nextcloud always allows.') }}
            </p>
        </section>

        <!-- v4.21.48 (DESIGN §2.311) — the 07:00 briefing in the bell.
             Only on a licensed instance: Today, which it links to and
             whose numbers it carries, is licensed, so elsewhere nothing is
             ever sent and the switch would do nothing. -->
        <section v-if="briefingAvailable" class="th-personal__section">
            <h2 class="th-personal__title">{{ t('teamhub', 'Morning briefing') }}</h2>
            <p class="th-personal__desc">
                {{ t('teamhub', 'At 7:00 in your timezone, a notification says how many items need your action, how many are due today and how many messages are unread, with a link to Today. Nothing is sent when there is nothing to report or on a day you do not work.') }}
            </p>

            <NcCheckboxRadioSwitch
                :model-value="morningBriefing"
                :disabled="!briefingPrefLoaded || briefingSaving"
                type="switch"
                @update:model-value="onBriefingToggle">
                {{ t('teamhub', 'Send me a morning briefing') }}
            </NcCheckboxRadioSwitch>

            <AutosaveStatus
                :saving="briefingSaving"
                :saved="briefingSaved"
                :error="briefingSaveError"
                @retry="onBriefingToggle(!morningBriefing)" />
        </section>

        <!-- v4.13.5 — the viewer's own OpenProject account. Hidden entirely
             unless an administrator has configured a connection: a member
             on an instance with no OpenProject has no use for a section
             explaining one, and CLAUDE.md's rule is that what somebody
             cannot act on is hidden, not shown disabled. -->
        <!-- v4.13.21 — `id` so every Connect button in the app can land on
             this section rather than at the top of the page; `openProjectUrl`
             in src/lib/openProject.js builds that link. -->
        <section v-if="showOpenProject" id="openproject" class="th-personal__section">
            <h2 class="th-personal__title">{{ t('teamhub', 'OpenProject') }}</h2>

            <!-- v4.13.21 — this instance's OpenProject runs through the
                 official integration app, which owns the tokens. A Connect
                 button here would write a credential TeamHub's own transport
                 is not using, so the section says where the account actually
                 lives instead. The alternative — hiding the section — is what
                 produced the bug: every Connect button in the app pointed at
                 this page and this page had nothing on it. -->
            <template v-if="opViaIntegrationApp">
                <p class="th-personal__desc">
                    {{ t('teamhub', 'This instance connects to OpenProject through the OpenProject integration app, which is where your account is linked.') }}
                </p>
                <div class="th-personal__actions">
                    <NcButton variant="secondary" :href="integrationAppSettingsUrl()">
                        {{ t('teamhub', 'Open OpenProject settings') }}
                    </NcButton>
                </div>
            </template>

            <template v-else>
                <p class="th-personal__desc">
                    {{ opConn.connected
                        ? t('teamhub', 'Your OpenProject account is connected. TeamHub shows you only what OpenProject lets you see.')
                        : t('teamhub', 'Connect your OpenProject account to see your projects and work packages in TeamHub.') }}
                </p>

                <p v-if="opConn.connected && opConn.openProjectUser" class="th-personal__desc">
                    {{ t('teamhub', 'Connected as {name}', { name: opConn.openProjectUser }) }}
                </p>

                <div class="th-personal__actions">
                    <NcButton v-if="!opConn.connected" variant="primary" :disabled="opBusy" @click="connectOpenProject">
                        {{ t('teamhub', 'Connect OpenProject account') }}
                    </NcButton>
                    <NcButton v-else :disabled="opBusy" @click="disconnectOpenProject">
                        {{ t('teamhub', 'Disconnect') }}
                    </NcButton>
                </div>
            </template>

            <p v-if="opMessage" class="th-personal__note" role="status">{{ opMessage }}</p>
            <p v-if="opError" class="th-personal__error" role="alert">{{ opError }}</p>
        </section>

        <!-- People contains the former Presence schedules and the new optional collaboration profile. -->
        <template v-if="presenceModuleEnabled">
            <PeopleProfilePanel />
            <MyPresencePanel ref="workplace" @loaded="onWorkplaceLoaded" />
            <!-- v4.13.71 — when this person can be put on a shift. Shown with
                 the People module rather than behind the Shifts licence: it is
                 a statement about their own week, it costs nothing to keep,
                 and an instance that licenses Shifts later finds its people
                 have already answered. -->
            <ShiftAvailabilityPanel />
        </template>
    </div>
</template>

<script>
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import { NcButton, NcCheckboxRadioSwitch } from '@nextcloud/vue'
import { integrationAppSettingsUrl } from '../lib/openProject.js'
import AutosaveStatus from './AutosaveStatus.vue'
import MyPresencePanel from './MyPresencePanel.vue'
import PeopleProfilePanel from './PeopleProfilePanel.vue'
import ShiftAvailabilityPanel from './ShiftAvailabilityPanel.vue'

export default {
    name: 'PersonalSettingsPanel',
    components: {
        AutosaveStatus, NcButton, NcCheckboxRadioSwitch, MyPresencePanel, PeopleProfilePanel,
        ShiftAvailabilityPanel,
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
            morningBriefing: true,
            briefingPrefLoaded: false,
            briefingSaving: false,
            briefingSaved: false,
            briefingSaveError: '',
            briefingSavedTimer: null,
            // v4.13.5 — the viewer's own OpenProject connection.
            opConn: {
                configured: false,
                connected: false,
                openProjectUser: null,
                // v4.13.21 — 'direct' | 'integration_app' | null. See
                // showOpenProject.
                transport: null,
            },
            opBusy: false,
            opMessage: '',
            opError: '',
        }
    },
    computed: {
        /**
         * v4.13.21 — whether this instance's OpenProject runs through the
         * official integration app rather than TeamHub's own transport.
         */
        opViaIntegrationApp() {
            return this.opConn.transport === 'integration_app'
        },

        /**
         * Show the section when there is anything true to say about this
         * viewer's OpenProject account.
         *
         * `configured` alone was the old condition, and it answers a narrower
         * question than it looks: it is about **TeamHub's own** OAuth client,
         * so it is false on a perfectly working instance whose OpenProject
         * goes through the official app. That is what produced the v4.13.21
         * bug from the other end — every Connect button in the app was sent
         * to this page, and on exactly those instances this page had nothing
         * on it.
         *
         * Still hidden when neither is true: a member on an instance with no
         * OpenProject at all has no use for a section explaining one, and
         * CLAUDE.md's rule is that what somebody cannot act on is hidden.
         */
        showOpenProject() {
            return this.opConn.configured || this.opViaIntegrationApp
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
    },
    methods: {
        t,
        n,
        integrationAppSettingsUrl,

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
                this.saveError = t('teamhub', 'Could not save the setting. Try again.')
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
                this.briefingSaveError = t('teamhub', 'Could not save the setting. Try again.')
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
                this.briefingPrefLoaded = true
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
                this.busySaveError = t('teamhub', 'Could not save the setting. Try again.')
            } finally {
                this.busySaving = false
            }
        },

        // ── OpenProject (v4.13.5) ────────────────────────────────────────

        async loadOpenProjectConnection() {
            try {
                const { data } = await axios.get(generateUrl('/apps/teamhub/api/v1/openproject/connection'))
                this.opConn.configured = !!data?.configured && !!data?.methodSupported
                this.opConn.connected = !!data?.connected
                this.opConn.openProjectUser = data?.openProjectUser || null
                this.opConn.transport = data?.transport || null
            } catch (error) {
                // A 403 here is the ordinary case on an instance where the
                // OpenProject module is off — the section stays hidden and
                // nothing is said, which is the right outcome.
                this.opConn.configured = false
                this.opConn.transport = null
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

.th-personal__section {
    margin-bottom: 24px;
    max-width: 700px;
}

.th-personal__title {
    font-size: var(--th-font-heading);
    font-weight: var(--th-font-weight-bold);
    margin: 0 0 4px;
}

.th-personal__desc {
    font-size: var(--th-font-body);
    color: var(--color-text-maxcontrast);
    line-height: var(--th-line-height-body);
    margin: 0 0 8px;
}

.th-personal__note {
    font-size: var(--th-font-meta);
    color: var(--color-text-maxcontrast);
    margin: 8px 0 0;
}

.th-personal__error {
    font-size: var(--th-font-meta);
    color: var(--color-text-error);
    margin: 8px 0 0;
}

/* v4.13.5 — the OpenProject connect/disconnect button row. */
.th-personal__actions {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
    margin-top: 8px;
}
</style>
