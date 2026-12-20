<template>
    <NcModal :size="roomBrowser ? 'large' : 'normal'" @close="$emit('close')">
        <!-- v4.20.7 — the full room list replaces the wizard's content rather
             than opening a dialog on top of it (DESIGN §2.223, §2.262). The
             wizard stays mounted under v-show, so nothing typed is lost. -->
        <RoomBrowser
            v-if="roomBrowser"
            :team-id="teamId"
            :rooms="finderRooms"
            :recurrence="recurrenceParam"
            :model-value="selectedRoom"
            :date="eventDate"
            :start-time="eventStart"
            :end-time="eventEnd"
            :initial-building="roomBrowser.building"
            :initial-people="roomBrowser.people"
            :initial-features="roomBrowser.features || []"
            @pick="onRoomPicked"
            @back="closeRoomBrowser({})" />
        <!-- v4.22.52 (DESIGN §2.336) — one question per slide. The slides move
             sideways and all stay mounted (v-show), so going back loses
             nothing. Which slides there are and what each one needs is in
             src/lib/meetingSteps.js. -->
        <div v-show="!roomBrowser" ref="wizard" class="suggest-wizard">
            <header class="suggest-wizard__header">
                <p class="suggest-wizard__progress">
                    {{ headingLabel }} · {{ t('teamhub', 'Step {current} of {total}', { current: stepIndex + 1, total: steps.length }) }}
                </p>
                <!-- Takes the focus when the slide changes, so a screen reader
                     reads the new subject and Tab goes on from there. -->
                <h2 ref="heading" class="suggest-wizard__heading" tabindex="-1">{{ stepLabel(step) }}</h2>
            </header>

            <div class="suggest-wizard__viewport">
                <!-- What: title, online or office, description -->
                <Transition :name="slideName">
                    <section v-show="step === 'what'" class="suggest-wizard__slide" :aria-label="stepLabel('what')">
                        <p v-if="prefillBanner" class="suggest-wizard__hint">{{ prefillBanner }}</p>
                        <div>
                            <label class="suggest-wizard__label" for="meeting-title">{{ t('teamhub', 'Title') }}</label>
                            <NcTextField
                                id="meeting-title"
                                v-model="title"
                                :placeholder="t('teamhub', 'e.g. Weekly sync')"
                                :error="!!titleError"
                                :helper-text="titleError"
                                label-outside
                                @keydown.enter.prevent="next" />
                        </div>
                        <div>
                            <span class="suggest-wizard__label">{{ t('teamhub', 'Meeting type') }}</span>
                            <div class="suggest-wizard__pills" role="group" :aria-label="t('teamhub', 'Meeting type')">
                                <NcButton
                                    v-for="opt in meetingTypes"
                                    :key="opt.id"
                                    class="suggest-wizard__pill"
                                    :pressed="meetingType === opt.id"
                                    @click="onMeetingTypeChange(opt.id)">
                                    <template #icon><component :is="opt.icon" :size="ICON_BODY" /></template>
                                    {{ opt.label }}
                                </NcButton>
                            </div>
                        </div>
                        <!-- An approver meeting comes with its people. -->
                        <div v-if="lockAttendees">
                            <span class="suggest-wizard__label">{{ t('teamhub', 'Attendees') }}</span>
                            <NcLoadingIcon v-if="loadingMembers" :size="ICON_BODY" />
                            <p v-else class="suggest-wizard__text">{{ attendeeNames }}</p>
                        </div>
                        <div>
                            <label class="suggest-wizard__label" for="meeting-description">{{ t('teamhub', 'Description (optional)') }}</label>
                            <NcTextArea
                                id="meeting-description"
                                v-model="description"
                                rows="3"
                                label-outside />
                        </div>
                        <div>
                            <label class="suggest-wizard__label" for="meeting-category">{{ t('teamhub', 'Category (optional)') }}</label>
                            <NcTextField
                                id="meeting-category"
                                v-model="categories"
                                label-outside />
                        </div>
                    </section>
                </Transition>

                <!-- Who: the attendees -->
                <Transition :name="slideName">
                    <section v-show="step === 'who'" class="suggest-wizard__slide" :aria-label="stepLabel('who')">
                        <div class="suggest-wizard__bar">
                            <span class="suggest-wizard__hint" aria-live="polite">
                                {{ n('teamhub', '%n member selected', '%n members selected', selectedCount, { n: selectedCount }) }}
                            </span>
                            <NcButton v-if="members.length > 0" variant="tertiary" @click="toggleSelectAll">
                                {{ allSelected ? t('teamhub', 'Clear all') : t('teamhub', 'Select all') }}
                            </NcButton>
                        </div>
                        <NcTextField
                            v-if="members.length > memberSearchFrom"
                            v-model="memberQuery"
                            type="search"
                            :label="t('teamhub', 'Search members')" />
                        <NcLoadingIcon v-if="loadingMembers" :size="ICON_LARGE" />
                        <p v-else-if="members.length > 0 && displayedMembers.length === 0" class="suggest-wizard__hint">
                            {{ t('teamhub', 'No members match the search.') }}
                        </p>
                        <ul v-else class="suggest-wizard__members">
                            <li v-for="m in displayedMembers" :key="m.userId">
                                <NcCheckboxRadioSwitch
                                    :model-value="!!checked[m.userId]"
                                    @update:model-value="val => setChecked(m.userId, val)">
                                    {{ m.displayName || m.userId }}
                                </NcCheckboxRadioSwitch>
                            </li>
                        </ul>
                    </section>
                </Transition>

                <!-- When: a suggested half-day and time, or a date by hand -->
                <Transition :name="slideName">
                    <section v-show="step === 'when'" class="suggest-wizard__slide" :aria-label="stepLabel('when')">
                        <template v-if="presenceAvailable">
                            <div class="suggest-wizard__fields">
                                <div>
                                    <label class="suggest-wizard__label" for="suggest-date">{{ t('teamhub', 'Target date') }}</label>
                                    <input
                                        id="suggest-date"
                                        v-model="pickedDate"
                                        type="date"
                                        :min="todayDate"
                                        class="suggest-wizard__input"
                                        @change="onTargetDateChange">
                                </div>
                                <!-- v4.20.17 — the Roster template picker's fix
                                     (DESIGN §2.252): the select sits in a box of
                                     its own width and fills it. -->
                                <div class="suggest-wizard__duration">
                                    <label for="suggest-wizard-duration" class="suggest-wizard__label">{{ t('teamhub', 'Duration') }}</label>
                                    <div class="suggest-wizard__duration-field">
                                        <NcSelect
                                            v-model.number="durationMinutes"
                                            input-id="suggest-wizard-duration"
                                            :aria-label-combobox="t('teamhub', 'Duration')"
                                            label-outside
                                            :options="durationOptions"
                                            :reduce="o => o.id"
                                            :clearable="false"
                                            @update:model-value="fetchTimeslots" />
                                    </div>
                                </div>
                            </div>
                            <p class="suggest-wizard__hint">
                                {{ t('teamhub', 'We’ll suggest the best half-days within three working days of this date.') }}
                            </p>

                            <div aria-live="polite">
                                <NcLoadingIcon v-if="loadingSuggestions" :size="ICON_BODY" />
                                <p v-else-if="suggestions.length === 0" class="suggest-wizard__hint">
                                    {{ t('teamhub', 'No suitable half-days near that date. Try another date or meeting type.') }}
                                </p>
                                <!-- Selection tiles: a documented raw <button>
                                     carve-out (ui-standards). -->
                                <ul v-else class="suggest-wizard__suggestions">
                                    <li v-for="(s, i) in suggestions" :key="`half-${i}`" class="suggest-wizard__suggestion-row">
                                        <button
                                            type="button"
                                            class="suggest-wizard__suggestion"
                                            :class="{ 'suggest-wizard__suggestion--active': chosenIndex === i }"
                                            :aria-pressed="chosenIndex === i ? 'true' : 'false'"
                                            @click="chooseSuggestion(i)">
                                            <span class="suggest-wizard__suggestion-when">{{ formatSuggestion(s) }}</span>
                                            <span class="suggest-wizard__suggestion-why">{{ describeSuggestion(s) }}</span>
                                        </button>
                                        <!-- v4.20.14 — who cannot come, and why, on click. -->
                                        <UnavailableAttendees :people="s.unavailable || []" />
                                    </li>
                                </ul>
                            </div>

                            <div v-if="chosenIndex !== null" aria-live="polite">
                                <h3 class="suggest-wizard__label">{{ t('teamhub', 'Pick a time') }}</h3>
                                <NcLoadingIcon v-if="loadingTimeslots" :size="ICON_BODY" />
                                <p v-else-if="timeslots.length === 0" class="suggest-wizard__hint">
                                    {{ t('teamhub', 'No conflict-free windows in that half-day.') }}
                                </p>
                                <ul v-else class="suggest-wizard__suggestions">
                                    <li v-for="(ts, i) in timeslots" :key="`ts-${i}`" class="suggest-wizard__suggestion-row">
                                        <button
                                            type="button"
                                            class="suggest-wizard__suggestion"
                                            :class="{ 'suggest-wizard__suggestion--active': chosenTimeslotIndex === i }"
                                            :aria-pressed="chosenTimeslotIndex === i ? 'true' : 'false'"
                                            @click="chooseTimeslot(i)">
                                            <span class="suggest-wizard__suggestion-when">{{ ts.start }}-{{ ts.end }}</span>
                                            <span class="suggest-wizard__suggestion-why">{{ describeTimeslot(ts) }}</span>
                                        </button>
                                        <UnavailableAttendees :people="ts.unavailable || []" />
                                    </li>
                                </ul>
                            </div>
                        </template>

                        <!-- By hand: without the People module there is nothing to
                             suggest from. The same fields the submit reads. -->
                        <template v-else>
                            <div class="suggest-wizard__fields">
                                <div>
                                    <label class="suggest-wizard__label" for="manual-date">{{ t('teamhub', 'Date') }}</label>
                                    <input id="manual-date" v-model="eventDate" type="date" :min="todayDate" class="suggest-wizard__input">
                                </div>
                                <div>
                                    <label class="suggest-wizard__label" for="manual-start">{{ t('teamhub', 'Start time') }}</label>
                                    <input id="manual-start" v-model="eventStart" type="time" class="suggest-wizard__input">
                                </div>
                                <div>
                                    <label class="suggest-wizard__label" for="manual-end">{{ t('teamhub', 'End time') }}</label>
                                    <input id="manual-end" v-model="eventEnd" type="time" class="suggest-wizard__input">
                                </div>
                            </div>
                            <p class="suggest-wizard__hint">
                                {{ t('teamhub', 'Enable the People module for date/time suggestions.') }}
                            </p>
                        </template>

                        <!-- v4.20.8 — Repeat, as Nextcloud Calendar offers it.
                             Licensed: hidden on an unlicensed instance, and the
                             server refuses a series from one anyway. Before the
                             room, so the finder checks every date. -->
                        <div v-if="licensed">
                            <RecurrenceEditor v-model="recurrence" :date="eventDate" />
                        </div>
                    </section>
                </Transition>

                <!-- Where: a room or a location, and Talk. Built on the first
                     visit, so the room finder asks nothing before there is a
                     time to ask about. -->
                <Transition :name="slideName">
                    <section v-show="step === 'where'" class="suggest-wizard__slide" :aria-label="stepLabel('where')">
                        <template v-if="reached.includes('where')">
                            <div v-if="loadingRooms" class="suggest-wizard__hint">
                                <NcLoadingIcon :size="ICON_BODY" /> {{ t('teamhub', 'Looking up rooms…') }}
                            </div>
                            <!-- v4.20.8 — an online meeting books no room: the
                                 free-text location stays for a link. -->
                            <div v-else-if="rooms.length > 0 && meetingType !== 'online'">
                                <RoomFinder
                                    ref="roomFinder"
                                    v-model="selectedRoom"
                                    :team-id="teamId"
                                    :rooms="finderRooms"
                                    :recurrence="recurrenceParam"
                                    :date="eventDate"
                                    :start-time="eventStart"
                                    :end-time="eventEnd"
                                    :people-count="selectedCount + 1"
                                    :preferred-building="preferredBuilding"
                                    equipment
                                    @browse="v => roomBrowser = v" />
                            </div>
                            <div v-else>
                                <label class="suggest-wizard__label" for="meeting-location">{{ t('teamhub', 'Location (optional)') }}</label>
                                <NcTextField id="meeting-location" v-model="location" label-outside />
                            </div>
                            <div>
                                <NcCheckboxRadioSwitch
                                    type="checkbox"
                                    :model-value="effectiveIncludeTalk"
                                    :disabled="meetingType === 'online'"
                                    @update:model-value="v => includeTalkChoice = v">
                                    {{ t('teamhub', 'Add Talk meeting') }}
                                </NcCheckboxRadioSwitch>
                                <p v-if="meetingType === 'online'" class="suggest-wizard__hint">
                                    {{ t('teamhub', 'Always included for online meetings.') }}
                                </p>
                            </div>
                        </template>
                    </section>
                </Transition>

                <!-- Meeting notes (Add meeting) or Check (approver meeting),
                     with the whole meeting in one look. -->
                <Transition :name="slideName">
                    <section v-show="step === lastStep" class="suggest-wizard__slide" :aria-label="stepLabel(lastStep)">
                        <!-- Only Add meeting makes notes: the approver meeting
                             keeps the plain /calendar/events path. -->
                        <template v-if="!lockAttendees">
                            <p class="suggest-wizard__hint">
                                {{ t('teamhub', 'A notes file is created in the team Meetings folder and linked from the calendar event.') }}
                            </p>
                            <div>
                                <label class="suggest-wizard__label" for="meeting-filename">{{ t('teamhub', 'Notes filename') }}</label>
                                <NcTextField
                                    id="meeting-filename"
                                    v-model="filename"
                                    :helper-text="t('teamhub', 'Saved as {filename}.md', { filename: filename || '…' })"
                                    label-outside />
                            </div>

                            <!-- Agenda sources -->
                            <div class="suggest-wizard__agenda-grid">
                                <NcCheckboxRadioSwitch
                                    v-model="askAgenda"
                                    type="checkbox"
                                    :disabled="!effectiveIncludeTalk">
                                    {{ t('teamhub', 'Ask team for agenda items') }}
                                </NcCheckboxRadioSwitch>
                                <NcCheckboxRadioSwitch v-model="includeOverdueTasks" type="checkbox">
                                    {{ t('teamhub', 'Add overdue Deck tasks') }}
                                </NcCheckboxRadioSwitch>
                                <NcCheckboxRadioSwitch v-model="includeUnscheduledTasks" type="checkbox">
                                    {{ t('teamhub', 'Add unscheduled Deck tasks') }}
                                </NcCheckboxRadioSwitch>
                                <NcCheckboxRadioSwitch v-model="includeProposals" type="checkbox">
                                    {{ t('teamhub', 'Discuss proposals awaiting a decision') }}
                                </NcCheckboxRadioSwitch>
                            </div>
                            <p v-if="askAgenda && !effectiveIncludeTalk" class="suggest-wizard__hint suggest-wizard__hint--warn">
                                {{ t('teamhub', 'Asking for agenda items needs Talk. Turn on “Add Talk meeting” under Where.') }}
                            </p>

                            <!-- Which categories the proposals come from. All are
                                 on at first; none sends no filter, and the line
                                 below says so. -->
                            <div v-if="includeProposals && proposalCategories.length > 0">
                                <div class="suggest-wizard__bar">
                                    <span class="suggest-wizard__label">{{ t('teamhub', 'From categories') }}</span>
                                    <NcButton variant="tertiary" @click="toggleAllProposalCategories">
                                        {{ selectedProposalCategories.length === proposalCategories.length
                                            ? t('teamhub', 'Clear all')
                                            : t('teamhub', 'Select all') }}
                                    </NcButton>
                                </div>
                                <div class="suggest-wizard__cat-chips" role="group" :aria-label="t('teamhub', 'Proposal categories')">
                                    <NcButton
                                        v-for="cat in proposalCategories"
                                        :key="cat"
                                        :pressed="selectedProposalCategories.includes(cat)"
                                        @click="toggleProposalCategory(cat)">
                                        {{ cat }}
                                    </NcButton>
                                </div>
                                <p class="suggest-wizard__hint">{{ proposalCategoryHint }}</p>
                            </div>
                        </template>

                        <!-- v4.20.10 — each later date of a series gets its own
                             notes file and a reminder in the team chat this many
                             days before it (MeetingSeriesPrepJob). -->
                        <div v-if="recurrenceParam && !lockAttendees">
                            <label class="suggest-wizard__label" for="meeting-reminder-days">{{ t('teamhub', 'Notes and chat reminder') }}</label>
                            <NcSelect
                                v-model="reminderDays"
                                input-id="meeting-reminder-days"
                                label-outside
                                :options="reminderOptions"
                                :reduce="o => o.id"
                                :clearable="false"
                                :aria-label-combobox="t('teamhub', 'Notes and chat reminder')" />
                            <p class="suggest-wizard__hint">
                                {{ t('teamhub', 'Each meeting gets its own notes file, and the attendees are mentioned in the team chat with a link to it.') }}
                            </p>
                        </div>

                        <dl class="suggest-wizard__summary">
                            <div v-for="row in summaryRows" :key="row.key" class="suggest-wizard__summary-row">
                                <dt>
                                    <component :is="row.icon" :size="ICON_BODY" aria-hidden="true" />
                                    <span class="hidden-visually">{{ stepLabel(row.key) }}</span>
                                </dt>
                                <dd>{{ row.text }}</dd>
                                <dd v-if="steps.includes(row.key)" class="suggest-wizard__summary-edit">
                                    <NcButton
                                        variant="tertiary"
                                        size="small"
                                        :aria-label="t('teamhub', 'Edit {name}', { name: stepLabel(row.key) })"
                                        @click="goTo(row.key)">
                                        {{ t('teamhub', 'Edit') }}
                                    </NcButton>
                                </dd>
                            </div>
                        </dl>
                    </section>
                </Transition>
            </div>

            <!-- Always in view: the dialog scrolls behind it. -->
            <footer class="suggest-wizard__footer">
                <p v-if="problemText" class="suggest-wizard__problem" role="alert">{{ problemText }}</p>
                <div class="suggest-wizard__nav">
                    <div>
                        <NcButton v-if="stepIndex > 0" variant="tertiary" :disabled="busy" @click="back">
                            {{ t('teamhub', 'Back') }}
                        </NcButton>
                    </div>
                    <!-- Raw <button>: round step dots, a shape no NC component
                         has (ui-standards carve-out). -->
                    <ol class="suggest-wizard__dots">
                        <li v-for="key in steps" :key="key">
                            <button
                                type="button"
                                class="suggest-wizard__dot"
                                :class="{ 'suggest-wizard__dot--active': key === step }"
                                :aria-label="stepLabel(key)"
                                :title="stepLabel(key)"
                                :aria-current="key === step ? 'step' : null"
                                :disabled="busy || (key !== step && !canOpen(key))"
                                @click="goTo(key)" />
                        </li>
                    </ol>
                    <NcButton v-if="step !== lastStep" variant="primary" @click="next">
                        {{ t('teamhub', 'Next') }}
                    </NcButton>
                    <NcButton v-else variant="primary" :disabled="busy" @click="submit">
                        <template v-if="busy" #icon>
                            <NcLoadingIcon :size="ICON_BODY" />
                        </template>
                        {{ submitLabel }}
                    </NcButton>
                </div>
            </footer>
        </div>
    </NcModal>
</template>

<script>
import { mapState } from 'vuex'
import { NcModal, NcButton, NcLoadingIcon, NcCheckboxRadioSwitch, NcTextField, NcTextArea, NcSelect } from '@nextcloud/vue'
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import { formatIsoDate, zonedIsoDate } from '../lib/localDate.js'
import { todayIso } from '../lib/localDate.js'
import { generateUrl } from '@nextcloud/router'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { getCurrentUser } from '@nextcloud/auth'
import axios from '@nextcloud/axios'
import AccountGroupIcon from 'vue-material-design-icons/AccountGroup.vue'
import CalendarClock from 'vue-material-design-icons/CalendarClock.vue'
import MapMarkerIcon from 'vue-material-design-icons/MapMarker.vue'
import OfficeBuildingIcon from 'vue-material-design-icons/OfficeBuilding.vue'
import TextIcon from 'vue-material-design-icons/Text.vue'
import VideoIcon from 'vue-material-design-icons/Video.vue'
import RecurrenceEditor from './RecurrenceEditor.vue'
import RoomBrowser from './RoomBrowser.vue'
import RoomFinder from './RoomFinder.vue'
import UnavailableAttendees from './UnavailableAttendees.vue'
import { ICON_BODY, ICON_LARGE } from '../constants/uiTokens.js'
import { canOpenStep, firstOpenStep, meetingSteps, stepProblem } from '../lib/meetingSteps.js'
import { defaultRecurrence, isRecurring, recurrenceProblem, serializeRecurrence, weekdayCode } from '../lib/meetingRecurrence.js'

export default {
    name: 'SuggestMeetingWizard',
    components: {
        NcSelect, NcTextArea, NcTextField, NcModal, NcButton, NcLoadingIcon, NcCheckboxRadioSwitch,
        RecurrenceEditor, RoomBrowser, RoomFinder, UnavailableAttendees,
    },
    props: {
        teamId: { type: String, required: true },
        calendars: { type: Array, default: () => [] },
        // Resources object — used to read the team Talk room token so the
        // /meetings call can post the agenda-request message without a
        // second lookup, and so the Talk toggle has accurate room info.
        resources: { type: Object, default: () => ({}) },
        // Prefill props — used by the approver-meeting flow on a proposal.
        prefilledAttendees:   { type: Array,  default: () => [] },
        prefilledTitle:       { type: String, default: '' },
        prefilledDescription: { type: String, default: '' },
        prefilledCategory:    { type: String, default: '' },
        prefillBanner:        { type: String, default: '' },
        // When true (approver-meeting flow): attendees locked, notes block
        // hidden, submits to /calendar/events. When false (Add Meeting):
        // notes always created, submits to /meetings.
        lockAttendees:        { type: Boolean, default: false },
    },
    data() {
        const iso = todayIso()
        return {
            ICON_BODY,
            ICON_LARGE,
            // The open slide, the ones opened so far, and which way it moves.
            step: 'what',
            reached: ['what'],
            slideName: 'slide-next',
            // What is missing, set when Next or Create is pressed too early.
            problem: '',
            members: [],
            memberQuery: '',
            // A search field above the list from this many members.
            memberSearchFrom: 10,
            checked: {},
            loadingMembers: false,
            meetingType: 'online',
            pickedDate: iso,
            todayDate: iso,
            loadingSuggestions: false,
            suggestions: [],
            chosenIndex: null,
            // Event fields — initialised from prefill props (empty by default).
            title: this.prefilledTitle || '',
            eventDate: iso,
            eventStart: '10:00',
            eventEnd: '11:00',
            location: '',
            description: this.prefilledDescription || '',
            categories: this.prefilledCategory || '',
            filename: '',
            includeTalkChoice: false,
            busy: false,
            durationMinutes: 60,
            loadingTimeslots: false,
            timeslots: [],
            chosenTimeslotIndex: null,
            loadingRooms: false,
            rooms: [],
            // v4.20.0 — the picked `/rooms` entry from RoomFinder, or null.
            selectedRoom: null,
            // v4.20.7: while the full room list is open, the filters it opened
            // with ({ building, people }); null while the wizard shows.
            roomBrowser: null,
            // v4.20.8 — the Repeat field (src/lib/meetingRecurrence.js).
            recurrence: defaultRecurrence(iso),
            // v4.20.10 — days before each date of a series (1 to 7).
            reminderDays: 2,
            // New Add-Meeting features (not surfaced in approver-meeting flow):
            askAgenda: false,
            includeOverdueTasks: false,
            includeUnscheduledTasks: false,
            includeProposals: false,
            // Proposal category filter — list of category names loaded from
            // the decisions/categories endpoint; selectedProposalCategories
            // is the user's pick (empty = no filter = all categories).
            loadingProposalCategories: false,
            proposalCategories: [],
            selectedProposalCategories: [],
        }
    },

    computed: {
        ...mapState(['presenceModuleEnabled', 'presenceConfig', 'licensed']),

        steps() {
            return meetingSteps(this.lockAttendees)
        },
        stepIndex() {
            return this.steps.indexOf(this.step)
        },
        lastStep() {
            return this.steps[this.steps.length - 1]
        },
        /** What src/lib/meetingSteps.js judges a slide by. */
        stepForm() {
            return {
                title: this.title,
                attendees: this.selectedCount,
                suggesting: this.presenceAvailable,
                timeChosen: this.chosenIndex !== null && this.chosenTimeslotIndex !== null,
                date: this.eventDate,
                start: this.eventStart,
                end: this.eventEnd,
                repeatBlocked: this.recurrenceBlocked,
            }
        },
        titleError() {
            return this.problem === 'title' ? t('teamhub', 'Title is required') : ''
        },
        /** The missing thing in words, above the buttons. The title says it at its own field. */
        problemText() {
            switch (this.problem) {
            case 'attendees': return t('teamhub', 'Pick at least one attendee to see suggested times.')
            case 'pick-time': return t('teamhub', 'Pick a time')
            case 'time-range': return t('teamhub', 'End time must be after start time')
            case 'repeat': return t('teamhub', 'Check the repeat settings first.')
            default: return ''
            }
        },
        meetingTypes() {
            return [
                { id: 'online', label: t('teamhub', 'Online'), icon: VideoIcon },
                { id: 'office', label: t('teamhub', 'Office'), icon: OfficeBuildingIcon },
            ]
        },
        durationOptions() {
            return [
                { id: 30, label: t('teamhub', '30 min') },
                { id: 45, label: t('teamhub', '45 min') },
                { id: 60, label: t('teamhub', '1 hour') },
                { id: 90, label: t('teamhub', '1.5 hours') },
                { id: 120, label: t('teamhub', '2 hours') },
            ]
        },
        /** The whole meeting on the last slide, each line with its way back. */
        summaryRows() {
            const room = this.meetingType !== 'online' && this.selectedRoom ? this.selectedRoom.displayName : ''
            const type = this.meetingTypes.find(o => o.id === this.meetingType).label
            const join = parts => parts.filter(Boolean).join(' · ')
            return [
                { key: 'what', icon: TextIcon, text: this.title },
                {
                    key: 'who',
                    icon: AccountGroupIcon,
                    text: n('teamhub', '%n attendee', '%n attendees', this.selectedCount, { n: this.selectedCount }),
                },
                {
                    key: 'when',
                    icon: CalendarClock,
                    text: join([this.formatChosenWhen(), this.recurrenceParam ? t('teamhub', 'Repeats') : '']),
                },
                {
                    key: 'where',
                    icon: MapMarkerIcon,
                    text: join([room || this.location.trim() || type, this.effectiveIncludeTalk ? t('teamhub', 'Talk') : '']),
                },
            ]
        },
        attendeeNames() {
            return this.members.filter(m => this.checked[m.userId]).map(m => m.displayName || m.userId).join(', ')
        },

        /**
         * v4.20.8 — the repeat setting as sent to the server, or '' for a
         * single meeting. Always '' on an unlicensed instance.
         */
        recurrenceParam() {
            return this.licensed ? (serializeRecurrence(this.recurrence) || '') : ''
        },
        /** v4.20.10 — "2 days before", 1 to 7. */
        reminderOptions() {
            return [1, 2, 3, 4, 5, 6, 7].map(d => ({
                id: d,
                // TRANSLATORS: when a repeating meeting's notes are created and the team chat is reminded, e.g. "2 days before"
                label: n('teamhub', '%n day before', '%n days before', d, { n: d }),
            }))
        },
        /** v4.20.8 — a Repeat setting that cannot be sent yet. */
        recurrenceBlocked() {
            return this.licensed && recurrenceProblem(this.recurrence, this.eventDate) !== ''
        },
        /**
         * v4.20.8 — the rooms the finder offers. A series cannot book a
         * RoomVox room (RoomVox books one date per call), so only rooms from
         * Nextcloud's own resource management are offered for one.
         */
        finderRooms() {
            return this.recurrenceParam ? this.rooms.filter(r => r.source === 'crm') : this.rooms
        },
        /**
         * The building RoomFinder opens on (v4.20.0): where most attendees are
         * on site, as the presence suggestion worked out for an office meeting.
         * The timeslot's answer is the more precise one when there is one.
         */
        preferredBuilding() {
            if (this.meetingType !== 'office') return ''
            const ts = this.chosenTimeslotIndex !== null ? this.timeslots[this.chosenTimeslotIndex] : null
            if (ts?.bestBuildingName) return ts.bestBuildingName
            const s = this.chosenIndex !== null ? this.suggestions[this.chosenIndex] : null
            return s?.bestBuildingName || ''
        },
        /**
         * Presence-driven suggestions only make sense when the module is
         * enabled globally AND for this team. Otherwise we silently skip
         * the suggestion API and fall back to a manual date/start/end
         * picker, with a one-line hint pointing the user at the setting.
         */
        presenceAvailable() {
            return !!this.presenceModuleEnabled
                && !!(this.presenceConfig && this.presenceConfig.presence_enabled)
        },
        headingLabel() {
            return this.lockAttendees
                ? t('teamhub', 'Meeting wizard')
                : t('teamhub', 'Add meeting')
        },
        submitLabel() {
            return this.lockAttendees
                ? t('teamhub', 'Create event')
                : t('teamhub', 'Create meeting')
        },
        selectedCount() {
            return Object.values(this.checked).filter(Boolean).length
        },
        allSelected() {
            return this.members.length > 0 && this.selectedCount === this.members.length
        },
        selectedIds() {
            return this.members.map(m => m.userId).filter(id => this.checked[id])
        },
        displayedMembers() {
            const query = this.memberQuery.trim().toLowerCase()
            if (!query) return this.members
            return this.members.filter(m => `${m.displayName || ''} ${m.userId}`.toLowerCase().includes(query))
        },
        effectiveIncludeTalk() {
            return this.meetingType === 'online' ? true : !!this.includeTalkChoice
        },
        /**
         * Helper text below the proposal category chips. We surface three
         * states explicitly so "no proposals will appear" doesn't surprise
         * anyone after they've ticked the master toggle.
         */
        /**
         * True when the user has narrowed the selection to a real subset.
         * We only send the filter in that case — "all" and "none" both fall
         * back to the no-filter default on the backend (every awaiting
         * proposal). This keeps the payload small and the intent explicit.
         */
        shouldSendProposalCategoryFilter() {
            const total  = this.proposalCategories.length
            const picked = this.selectedProposalCategories.length
            return picked > 0 && picked < total
        },
        proposalCategoryHint() {
            const total = this.proposalCategories.length
            const picked = this.selectedProposalCategories.length
            if (picked === total) {
                return t('teamhub', 'All categories: every awaiting proposal will be added.')
            }
            if (picked === 0) {
                return t('teamhub', 'No categories picked: every awaiting proposal will be added.')
            }
            return n(
                'teamhub',
                'Only proposals in the %n selected category will be added.',
                'Only proposals in the %n selected categories will be added.',
                picked,
                { n: picked }
            )
        },
    },
    watch: {
        // Auto-derive filename from title + meeting date until the user
        // touches it directly (any manual edit detaches it from the title).
        title() { this.updateFilename() },
        // A named problem goes away once it is solved.
        stepForm() {
            if (this.problem && this.problem !== stepProblem(this.step, this.stepForm)) this.problem = ''
        },
        eventDate(value) {
            this.updateFilename()
            // An unrepeated meeting that moves keeps repeating on its own day
            // once Repeat is switched on.
            if (!isRecurring(this.recurrence)) {
                const code = weekdayCode(value)
                this.recurrence = { ...this.recurrence, byDay: code ? [code] : [] }
            }
        },
        // v4.20.8 — an online meeting books no room.
        meetingType(value) {
            if (value === 'online') this.selectedRoom = null
        },
        // v4.20.8 — a RoomVox room cannot be booked for a series.
        recurrenceParam(value) {
            if (value && this.selectedRoom && this.selectedRoom.source !== 'crm') {
                this.selectedRoom = null
            }
        },
    },
    mounted() {
        this.loadMembers()
        this.loadRooms()
        this.updateFilename()
        // Only the full Add Meeting flow can use the proposal category
        // filter; the approver-meeting flow has no notes block at all.
        if (!this.lockAttendees) {
            this.loadProposalCategories()
        }
    },
    methods: {
        t,
        n,

        async loadMembers() {
            this.loadingMembers = true
            try {
                const { data } = await axios.get(
                    generateUrl(`/apps/teamhub/api/v1/teams/${this.teamId}/members/all`)
                )
                const list = Array.isArray(data) ? data : (Array.isArray(data?.members) ? data.members : [])
                const me = (getCurrentUser()?.uid || '').toLowerCase()
                this.members = me
                    ? list.filter(m => (m.userId || '').toLowerCase() !== me)
                    : list

                if (Array.isArray(this.prefilledAttendees) && this.prefilledAttendees.length > 0) {
                    const presetIds = new Set(
                        this.prefilledAttendees
                            .map(id => (id || '').toLowerCase())
                            .filter(Boolean),
                    )
                    const next = { ...this.checked }
                    this.members.forEach(m => {
                        const uid = (m.userId || '').toLowerCase()
                        if (presetIds.has(uid)) {
                            next[m.userId] = true
                            presetIds.delete(uid)
                        }
                    })
                    this.checked = next
                } else if (!this.lockAttendees) {
                    // Default for the new Add Meeting flow: pre-select everyone
                    // so the common case ("invite the whole team") doesn't need
                    // the user to click "Select all" first.
                    const next = {}
                    for (const m of this.members) next[m.userId] = true
                    this.checked = next
                }
                // Trigger an initial suggestions fetch now that we have
                // members + the default date + meeting type. Skipped when
                // presence isn't available — the manual schedule pickers
                // already have sensible defaults from data().
                if (this.selectedCount > 0 && this.presenceAvailable) {
                    this.fetchSuggestions()
                }
            } catch (e) {
                showError(t('teamhub', 'Could not load team members'))
            } finally {
                this.loadingMembers = false
            }
        },

        async loadRooms() {
            this.loadingRooms = true
            try {
                const { data } = await axios.get(
                    generateUrl(`/apps/teamhub/api/v1/teams/${this.teamId}/rooms`)
                )
                this.rooms = Array.isArray(data?.rooms) ? data.rooms : []
            } catch (e) {
                this.rooms = []
            } finally {
                this.loadingRooms = false
            }
        },

        /**
         * Load the team's decision categories so the user can scope the
         * proposals agenda section. Default selection is all categories
         * ticked. Two endpoints can satisfy this — accept either shape:
         *  - /decisions/categories returns { categories: [string, …] }
         *    (the distinct set already present on the team's decisions —
         *    matches the natural source of truth for the filter).
         *  - /decisions/manage/categories returns { items: [{name, …}, …] }
         *    (the predefined-category list — kept as a fallback shape so
         *    a future endpoint swap doesn't silently break this UI).
         * Endpoint failure (404 when the module isn't enabled for this
         * team, network errors, etc.) degrades silently: the chip block
         * just doesn't render.
         */
        async loadProposalCategories() {
            this.loadingProposalCategories = true
            try {
                const { data } = await axios.get(
                    generateUrl(`/apps/teamhub/api/v1/teams/${this.teamId}/decisions/categories`)
                )
                let names = []
                if (Array.isArray(data?.categories)) {
                    names = data.categories
                        .map(c => String(c || '').trim())
                        .filter(Boolean)
                } else if (Array.isArray(data?.items)) {
                    names = data.items
                        .map(c => String(c?.name || '').trim())
                        .filter(Boolean)
                }
                // Dedupe + stable sort so the chip order doesn't shuffle
                // between calls.
                this.proposalCategories = [...new Set(names)].sort((a, b) =>
                    a.localeCompare(b, undefined, { sensitivity: 'base' }))
                // Default: all ticked. Reapplied every load (re-mounting
                // the modal resets the user's previous selection — that's
                // intentional, the default-all expectation outweighs the
                // remembered subset).
                this.selectedProposalCategories = [...this.proposalCategories]
            } catch (e) {
                this.proposalCategories = []
                this.selectedProposalCategories = []
            } finally {
                this.loadingProposalCategories = false
            }
        },

        toggleProposalCategory(name) {
            const idx = this.selectedProposalCategories.indexOf(name)
            if (idx === -1) {
                this.selectedProposalCategories = [...this.selectedProposalCategories, name]
            } else {
                this.selectedProposalCategories = this.selectedProposalCategories.filter(c => c !== name)
            }
        },
        toggleAllProposalCategories() {
            if (this.selectedProposalCategories.length === this.proposalCategories.length) {
                this.selectedProposalCategories = []
            } else {
                this.selectedProposalCategories = [...this.proposalCategories]
            }
        },

        setChecked(userId, val) {
            this.checked = { ...this.checked, [userId]: !!val }
            this.refetchSuggestionsSoon()
        },
        toggleSelectAll() {
            const target = !this.allSelected
            const next = {}
            for (const m of this.members) next[m.userId] = target
            this.checked = next
            this.refetchSuggestionsSoon()
        },
        onMeetingTypeChange(v) {
            this.meetingType = v
            this.refetchSuggestionsSoon()
        },
        onTargetDateChange() {
            this.refetchSuggestionsSoon()
        },
        // Debounce auto-fetch so rapid checkbox toggles don't fire a request
        // per click. 250 ms is a comfortable interaction window. No-op when
        // presence isn't available — the manual schedule pickers are the
        // only source of truth in that case.
        refetchSuggestionsSoon() {
            if (!this.presenceAvailable) return
            if (this.selectedCount === 0) {
                this.suggestions = []
                this.chosenIndex = null
                this.timeslots = []
                this.chosenTimeslotIndex = null
                return
            }
            clearTimeout(this._suggestTimer)
            this._suggestTimer = setTimeout(() => this.fetchSuggestions(), 250)
        },

        stepLabel(key) {
            switch (key) {
            case 'what': return t('teamhub', 'What')
            case 'who': return t('teamhub', 'Who')
            case 'when': return t('teamhub', 'When')
            case 'where': return t('teamhub', 'Where')
            case 'notes': return t('teamhub', 'Meeting notes')
            default: return t('teamhub', 'Check')
            }
        },
        canOpen(key) {
            return canOpenStep(this.steps, key, this.reached, this.stepForm)
        },
        back() {
            if (this.stepIndex > 0) this.goTo(this.steps[this.stepIndex - 1])
        },
        next() {
            this.problem = stepProblem(this.step, this.stepForm)
            if (this.problem || this.step === this.lastStep) return
            this.goTo(this.steps[this.stepIndex + 1])
        },
        /** Slide to a step, forward or back, and start the reader at its top. */
        goTo(key) {
            const index = this.steps.indexOf(key)
            if (index === -1 || index === this.stepIndex) return
            this.slideName = index > this.stepIndex ? 'slide-next' : 'slide-back'
            this.problem = ''
            if (!this.reached.includes(key)) this.reached = [...this.reached, key]
            this.step = key
            this.$nextTick(() => {
                this.$refs.wizard?.closest('.modal-container__content')?.scrollTo({ top: 0 })
                this.$refs.heading?.focus({ preventScroll: true })
            })
        },

        async fetchSuggestions() {
            this.loadingSuggestions = true
            this.suggestions = []
            this.chosenIndex = null
            this.timeslots = []
            this.chosenTimeslotIndex = null
            try {
                const { data } = await axios.get(
                    generateUrl(`/apps/teamhub/api/v1/teams/${this.teamId}/presence/suggest-times`),
                    {
                        params: {
                            date: this.pickedDate,
                            type: this.meetingType,
                            attendees: this.selectedIds.join(','),
                        },
                    }
                )
                this.suggestions = Array.isArray(data?.suggestions) ? data.suggestions : []
            } catch (e) {
                const msg = e?.response?.data?.error || ''
                showError(msg
                    ? t('teamhub', 'Could not get suggestions: {error}', { error: msg })
                    : t('teamhub', 'Could not get suggestions'))
            } finally {
                this.loadingSuggestions = false
            }
        },

        chooseSuggestion(i) {
            this.chosenIndex = i
            const s = this.suggestions[i]
            if (!s) return
            this.eventDate = s.date
            if (s.half === 0) {
                this.eventStart = '10:00'
                this.eventEnd = '11:00'
            } else {
                this.eventStart = '14:00'
                this.eventEnd = '15:00'
            }
            this.fetchTimeslots()
        },

        async fetchTimeslots() {
            const s = this.suggestions[this.chosenIndex]
            if (!s) {
                this.timeslots = []
                this.chosenTimeslotIndex = null
                return
            }
            this.loadingTimeslots = true
            this.timeslots = []
            this.chosenTimeslotIndex = null
            try {
                const { data } = await axios.get(
                    generateUrl(`/apps/teamhub/api/v1/teams/${this.teamId}/presence/suggest-timeslots`),
                    {
                        params: {
                            date: s.date,
                            half: s.half,
                            duration: this.durationMinutes,
                            attendees: this.selectedIds.join(','),
                            type: this.meetingType,
                            buildingName: (this.meetingType === 'office' && s.bestBuildingName) ? s.bestBuildingName : '',
                        },
                    }
                )
                this.timeslots = Array.isArray(data?.suggestions) ? data.suggestions : []
                // Auto-select the first timeslot — users overwhelmingly pick
                // it, and pre-selecting completes the When slide (meetingSteps.js)
                // without forcing an extra click.
                if (this.timeslots.length > 0) {
                    this.chooseTimeslot(0)
                }
            } catch (e) {
                const msg = e?.response?.data?.error || ''
                showError(msg
                    ? t('teamhub', 'Could not get timeslot suggestions: {error}', { error: msg })
                    : t('teamhub', 'Could not get timeslot suggestions'))
            } finally {
                this.loadingTimeslots = false
            }
        },

        chooseTimeslot(i) {
            this.chosenTimeslotIndex = i
            const ts = this.timeslots[i]
            if (!ts) return
            this.eventStart = ts.start
            this.eventEnd = ts.end
        },

        describeTimeslot(ts) {
            let line = t('teamhub', '{available} of {total} available', {
                available: ts.availableCount,
                total: ts.attendeeCount,
            })
            line += this.unavailableSummary(ts)
            if (ts.bestBuildingName) {
                // TRANSLATORS: appended to a timeslot suggestion when the meeting is in-office; {building} is the building name with the most attendees on site
                line += ' · ' + t('teamhub', 'most suitable location: {building}', { building: ts.bestBuildingName })
            }
            return line
        },

        formatSuggestion(s) {
            // v4.20.0: two whole sentences rather than `${day} — ${half}`.
            // The dash broke the no-dash rule out of reach of check:dashes, and
            // a joined label gives a translator no way to move the day.
            const day = formatIsoDate(s.date, { weekday: 'short', day: 'numeric', month: 'short' })
            return s.half === 0
                // TRANSLATORS: a suggested meeting half-day; {day} is a short date such as "Fri, Oct 30"
                ? t('teamhub', '{day} in the morning', { day })
                // TRANSLATORS: a suggested meeting half-day; {day} is a short date such as "Fri, Oct 30"
                : t('teamhub', '{day} in the afternoon', { day })
        },

        describeSuggestion(s) {
            if (this.meetingType === 'office') {
                const building = s.bestBuildingName || t('teamhub', 'an office')
                let line = t('teamhub', '{available} of {total} available, {count} at {building}', {
                    available: s.availableCount,
                    total: s.attendeeCount,
                    count: s.bestBuildingCount,
                    building,
                })
                if (s.remoteCount > 0) {
                    line += ' · ' + n('teamhub', '%n could join online', '%n could join online', s.remoteCount, { n: s.remoteCount })
                }
                return line + this.unavailableSummary(s)
            }
            const line = t('teamhub', '{available} of {total} available', {
                available: s.availableCount,
                total: s.attendeeCount,
            })
            return line + this.unavailableSummary(s)
        },

        /**
         * v4.20.14 (DESIGN §2.266) — the people a suggestion leaves out, by
         * reason, so "cannot be checked" no longer reads as a conflict. Falls
         * back to the plain conflict count for a response without the list.
         */
        unavailableSummary(s) {
            const people = Array.isArray(s.unavailable) ? s.unavailable : null
            if (people === null) {
                return s.conflictCount > 0
                    ? ' · ' + n('teamhub', '%n has a conflict', '%n have a conflict', s.conflictCount, { n: s.conflictCount })
                    : ''
            }
            const count = reason => people.filter(p => p.reason === reason).length
            const off = count('off')
            const hours = count('hours')
            const calendar = count('calendar')
            const unchecked = count('unchecked')
            let out = ''
            if (off > 0) {
                // TRANSLATORS: part of a meeting suggestion, e.g. "2 of 3 available · 1 is not working"
                out += ' · ' + n('teamhub', '%n is not working', '%n are not working', off, { n: off })
            }
            if (hours > 0) {
                // TRANSLATORS: part of a meeting suggestion, e.g. "2 of 3 available · 1 is outside working hours"
                out += ' · ' + n('teamhub', '%n is outside working hours', '%n are outside working hours', hours, { n: hours })
            }
            if (calendar > 0) {
                out += ' · ' + n('teamhub', '%n has a calendar conflict', '%n have a calendar conflict', calendar, { n: calendar })
            }
            if (unchecked > 0) {
                // TRANSLATORS: part of a meeting suggestion; Nextcloud could not check this many attendees' calendars
                out += ' · ' + n('teamhub', '%n cannot be checked', '%n cannot be checked', unchecked, { n: unchecked })
            }
            return out
        },

        formatChosenWhen() {
            // Manual-schedule mode reads straight from the form fields,
            // since there is no suggestion to anchor against.
            const haveTimes = this.eventDate && this.eventStart && this.eventEnd
            if (!haveTimes) return t('teamhub', 'not chosen yet')
            if (!this.presenceAvailable || this.chosenIndex !== null) {
                const dayLabel = formatIsoDate(this.eventDate,
                    { weekday: 'long', day: 'numeric', month: 'long' })
                return `${dayLabel} · ${this.eventStart}-${this.eventEnd}`
            }
            return t('teamhub', 'not chosen yet')
        },

        updateFilename() {
            if (!this.title) {
                this.filename = ''
                return
            }
            const slug = this.title
                .toLowerCase()
                .replace(/[^a-z0-9\s]/g, '')
                .trim()
                .replace(/\s+/g, '-')
                .substring(0, 60)
            this.filename = `${this.eventDate}-${slug}`
        },

        async submit() {
            // Going back can undo an earlier answer: other attendees clear the
            // chosen time. Open that slide and say what is missing.
            const open = firstOpenStep(this.steps, this.stepForm)
            if (open) {
                this.goTo(open)
                this.problem = stepProblem(open, this.stepForm)
                return
            }
            this.busy = true
            try {
                const picked = this.meetingType === 'online' ? null : this.selectedRoom
                if (this.lockAttendees) {
                    // Legacy approver-meeting path — write a calendar event,
                    // no notes file. Matches pre-3.81 behaviour exactly.
                    await this.submitCalendarOnly(picked)
                } else {
                    // New Add Meeting path — write notes file + calendar event
                    // + optional agenda sections.
                    await this.submitFullMeeting(picked)
                }
            } finally {
                this.busy = false
            }
        },

        async submitCalendarOnly(picked) {
            try {
                const startDt = new Date(`${this.eventDate}T${this.eventStart}:00`)
                const endDt = new Date(`${this.eventDate}T${this.eventEnd}:00`)
                const payload = {
                    title: this.title.trim(),
                    start: startDt.toISOString(),
                    end: endDt.toISOString(),
                    location: picked ? '' : this.location.trim(),
                    description: this.description.trim(),
                    categories: this.categories.trim(),
                    includeTalk: this.effectiveIncludeTalk ? 1 : 0,
                    roomEmail: picked ? picked.email : '',
                    roomName: picked ? picked.displayName : '',
                    roomId: (picked && (picked.source === 'roomvox' || picked.source === 'mixed'))
                        ? picked.id : '',
                    attendees: this.selectedIds.join(','),
                    calendarId: this.calendars[0]?.id ?? null,
                }
                if (this.recurrenceParam) payload.recurrence = this.recurrenceParam
                const { data: created } = await axios.post(
                    generateUrl(`/apps/teamhub/api/v1/teams/${this.teamId}/calendar/events`),
                    payload
                )
                showSuccess(t('teamhub', 'Event added to calendar'))
                this.$emit('created', {
                    eventUid: created?.eventUid || '',
                    start: created?.start || '',
                    title: created?.title || this.title.trim(),
                })
                this.$emit('close')
            } catch (e) {
                if (this.reportRoomBusy(e) || this.reportLicenseGate(e)) return
                const msg = e?.response?.data?.error || ''
                showError(msg
                    ? t('teamhub', 'Failed to add event: {error}', { error: msg })
                    : t('teamhub', 'Failed to add event'))
            }
        },

        /**
         * v4.20.7: a room picked on the full list. Picking it on another day
         * moves the meeting to that day, as the list said it would.
         *
         * @param {{ room: object, date: string, people: number, features: string[] }} result the pick
         */
        onRoomPicked({ room, date, people, features }) {
            this.selectedRoom = room
            if (date && date !== this.eventDate) this.eventDate = date
            this.closeRoomBrowser({ people, features })
        },

        closeRoomBrowser(result) {
            this.roomBrowser = null
            this.$nextTick(() => this.$refs.roomFinder?.returnFromBrowser(result))
        },

        /**
         * v4.20.0 — the server refused because the picked room was taken
         * between the finder loading and Create. Says so in the user's
         * language and opens the Where slide, so another room can be picked.
         * True when it handled the error.
         */
        reportRoomBusy(e) {
            const data = e?.response?.data
            if (e?.response?.status !== 409 || data?.code !== 'room_busy') return false
            this.goTo('where')
            const room = data.room || this.selectedRoom?.displayName || ''
            const dates = Array.isArray(data.dates) ? data.dates : []
            if (dates.length > 0) {
                // v4.20.8 — a series: name the first few clashing dates.
                const shown = dates.slice(0, 3).map(d => formatIsoDate(zonedIsoDate(d))).join(', ')
                showError(n('teamhub', '{room} is booked on %n date of this series ({dates}). Pick another room.', '{room} is booked on %n dates of this series ({dates}). Pick another room.', dates.length, { n: dates.length, room, dates: shown }))
                return true
            }
            showError(t('teamhub', '{room} is booked at this time. Pick another room or time.', { room }))
            return true
        },

        /**
         * v4.20.8 — a licensed feature (a recurring meeting) refused by an
         * instance whose licence lapsed after the page loaded. True when it
         * handled the error.
         */
        reportLicenseGate(e) {
            if (e?.response?.status !== 403 || !e?.response?.data?.licenseGate) return false
            showError(t('teamhub', 'Recurring meetings need an active TeamHub licence.'))
            return true
        },

        async submitFullMeeting(picked) {
            try {
                const payload = {
                    title: this.title.trim(),
                    date: this.eventDate,
                    startTime: this.eventStart,
                    endTime: this.eventEnd,
                    location: picked ? '' : this.location.trim(),
                    description: this.description.trim(),
                    categories: this.categories.trim(),
                    filename: this.filename.trim() || this.title.trim(),
                    includeTalk: this.effectiveIncludeTalk ? 1 : 0,
                    talkToken: (this.effectiveIncludeTalk && this.resources?.talk?.token)
                        ? this.resources.talk.token : '',
                    askAgenda: (this.effectiveIncludeTalk && this.askAgenda) ? 1 : 0,
                    attendees: this.selectedIds.join(','),
                    roomEmail: picked ? picked.email : '',
                    roomName: picked ? picked.displayName : '',
                    roomId: (picked && (picked.source === 'roomvox' || picked.source === 'mixed'))
                        ? picked.id : '',
                    includeOverdueTasks: this.includeOverdueTasks ? 1 : 0,
                    includeUnscheduledTasks: this.includeUnscheduledTasks ? 1 : 0,
                    includeProposals: this.includeProposals ? 1 : 0,
                    // Only send a category filter when the user has narrowed
                    // the selection to a real subset; empty payload means
                    // "no filter" (all categories), matching the default.
                    proposalCategories: this.shouldSendProposalCategoryFilter
                        ? this.selectedProposalCategories.join(',')
                        : '',
                }
                if (this.recurrenceParam) {
                    payload.recurrence = this.recurrenceParam
                    payload.reminderDays = this.reminderDays
                }
                const { data: created } = await axios.post(
                    generateUrl(`/apps/teamhub/api/v1/teams/${this.teamId}/meetings`),
                    payload
                )
                showSuccess(t('teamhub', 'Meeting created'))
                this.$emit('created', {
                    eventUid: created?.eventUid || '',
                    start: `${this.eventDate}T${this.eventStart}:00`,
                    title: this.title.trim(),
                })
                this.$emit('close')
            } catch (e) {
                if (this.reportRoomBusy(e) || this.reportLicenseGate(e)) return
                const status = e?.response?.status
                const msg = e?.response?.data?.error || ''
                if (status === 403) {
                    showError(t('teamhub', 'You do not have permission to create team meetings.'))
                } else if (status === 422) {
                    showError(t('teamhub', 'Team setup incomplete: {error}', { error: msg }))
                } else {
                    showError(msg
                        ? t('teamhub', 'Failed to create meeting: {error}', { error: msg })
                        : t('teamhub', 'Failed to create meeting'))
                }
            }
        },
    },
}
</script>

<style scoped>
.suggest-wizard {
    padding: var(--th-space-xl) var(--th-space-xl) 0;
}

.suggest-wizard__header {
    /* Clear of the dialog's own close button. */
    padding-inline-end: var(--default-clickable-area);
    margin-block-end: var(--th-space-lg);
}

.suggest-wizard__progress {
    margin: 0;
    font-size: var(--th-font-meta);
    color: var(--color-text-maxcontrast);
}

.suggest-wizard__heading {
    margin: 0;
    font-size: var(--th-font-title);
    line-height: var(--th-line-height-tight);
}

/* Focused by script on every slide. It is not a control, so it has no ring. */
.suggest-wizard__heading:focus {
    outline: none;
}

/* ── The slides ─────────────────────────────────────────────────────────── */

/* A floor under the height, so a short slide does not make the dialog jump.
   Clipped, not hidden: `hidden` would make a second scroller, and the dialog
   scrolls once (widget-tokens.css). The margin keeps focus rings whole. */
.suggest-wizard__viewport {
    --suggest-wizard-dir: 1;
    position: relative;
    min-height: calc(90 * var(--default-grid-baseline));
    overflow: clip;
    overflow-clip-margin: var(--th-space-xs);
}

[dir="rtl"] .suggest-wizard__viewport {
    --suggest-wizard-dir: -1;
}

.suggest-wizard__slide {
    display: flex;
    flex-direction: column;
    gap: var(--th-space-lg);
}

.slide-next-enter-active,
.slide-next-leave-active,
.slide-back-enter-active,
.slide-back-leave-active {
    transition: transform var(--animation-slow) ease;
}

/* The slide that leaves lies beside the one that comes, not above it. */
.slide-next-leave-active,
.slide-back-leave-active {
    position: absolute;
    inset-block-start: 0;
    inset-inline: 0;
}

.slide-next-enter-from,
.slide-back-leave-to {
    transform: translateX(calc(var(--suggest-wizard-dir) * (100% + var(--th-space-xl))));
}

.slide-next-leave-to,
.slide-back-enter-from {
    transform: translateX(calc(var(--suggest-wizard-dir) * -1 * (100% + var(--th-space-xl))));
}

@media (prefers-reduced-motion: reduce) {
    .slide-next-enter-active,
    .slide-next-leave-active,
    .slide-back-enter-active,
    .slide-back-leave-active {
        transition: none;
    }
}

/* ── Fields ─────────────────────────────────────────────────────────────── */

.suggest-wizard__label {
    display: block;
    margin: 0 0 var(--th-space-xs);
    font-size: var(--th-font-body);
    font-weight: var(--th-font-weight-semibold);
}

.suggest-wizard__text {
    margin: 0;
}

.suggest-wizard__hint {
    margin: 0;
    font-size: var(--th-font-meta);
    color: var(--color-text-maxcontrast);
}

.suggest-wizard__hint--warn {
    color: var(--color-warning-text);
}

.suggest-wizard__fields {
    display: flex;
    flex-wrap: wrap;
    gap: var(--th-space-md) var(--th-space-lg);
}

.suggest-wizard__fields > * {
    flex: 1 1 calc(36 * var(--default-grid-baseline));
    min-width: 0;
}

.suggest-wizard__input {
    width: 100%;
    margin: 0;
    box-sizing: border-box;
}

.suggest-wizard__pills {
    display: flex;
    gap: var(--th-space-sm);
}

.suggest-wizard__pill {
    flex: 1;
}

.suggest-wizard__bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--th-space-sm);
}

.suggest-wizard__members {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(min(100%, calc(55 * var(--default-grid-baseline))), 1fr));
    gap: 0 var(--th-space-lg);
    margin: 0;
    padding: 0;
    list-style: none;
}

/* ── When ───────────────────────────────────────────────────────────────── */

/* v4.20.17 — the Roster template picker's fix (DESIGN §2.252): the width
   belongs to a box around the select and the select fills it, so closed, open
   and the menu are one width. */
.suggest-wizard__duration-field {
    inline-size: calc(40 * var(--default-grid-baseline));
    max-inline-size: 100%;
}

/* (0,4,0) through :deep(), so it beats @nextcloud/vue's own (0,2,0) rule
   wherever the stylesheets land (TeamRosterView carries the same note). */
.suggest-wizard__duration-field :deep(.v-select.select) {
    inline-size: 100%;
    min-inline-size: 0;
    margin-block-end: 0;
    margin-block-start: 0;
}

.suggest-wizard__suggestions {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(min(100%, calc(60 * var(--default-grid-baseline))), 1fr));
    gap: var(--th-space-sm);
    margin: 0;
    padding: 0;
    list-style: none;
}

/* v4.20.14 — the card and the "who cannot come" icon side by side. The icon is
   a sibling, not inside the card: a button inside a button is invalid. */
.suggest-wizard__suggestion-row {
    display: flex;
    align-items: center;
    gap: var(--th-space-xs);
    min-width: 0;
}

.suggest-wizard__suggestion {
    display: flex;
    flex: 1 1 auto;
    flex-direction: column;
    align-self: stretch;
    gap: var(--th-space-xs);
    min-width: 0;
    margin: 0;
    padding: var(--th-space-sm) var(--th-space-md);
    border: 2px solid var(--color-border);
    border-radius: var(--th-radius-control);
    background: var(--color-main-background);
    color: var(--color-main-text);
    /* Nextcloud sets every raw button to bold. */
    font-weight: var(--th-font-weight-regular);
    text-align: start;
    white-space: normal;
    cursor: pointer;
}

/* Nextcloud's own margin on a raw button outweighs one class. */
.suggest-wizard__suggestion.suggest-wizard__suggestion,
.suggest-wizard__dot.suggest-wizard__dot {
    margin: 0;
}

.suggest-wizard__suggestion:hover {
    background: var(--color-background-hover);
}

.suggest-wizard__suggestion:focus-visible {
    outline: 2px solid var(--color-primary-element);
    outline-offset: 2px;
}

.suggest-wizard__suggestion--active {
    border-color: var(--color-primary-element);
    background: var(--color-primary-element-light);
}

.suggest-wizard__suggestion-when {
    font-weight: var(--th-font-weight-semibold);
}

.suggest-wizard__suggestion-why {
    font-size: var(--th-font-meta);
    color: var(--color-text-maxcontrast);
}

/* ── Notes and the summary ──────────────────────────────────────────────── */

.suggest-wizard__agenda-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(min(100%, calc(60 * var(--default-grid-baseline))), 1fr));
    gap: 0 var(--th-space-lg);
}

.suggest-wizard__cat-chips {
    display: flex;
    flex-wrap: wrap;
    gap: var(--th-space-sm);
    margin-block: var(--th-space-xs);
}

.suggest-wizard__summary {
    margin: 0;
    padding: var(--th-space-sm) var(--th-space-lg);
    border-radius: var(--th-radius-card);
    background: var(--color-background-dark);
}

.suggest-wizard__summary-row {
    display: flex;
    align-items: center;
    gap: var(--th-space-sm);
    min-height: var(--default-clickable-area);
}

.suggest-wizard__summary-row dt {
    display: inline-flex;
    flex: 0 0 auto;
    width: auto;
    padding: 0;
}

.suggest-wizard__summary-row dd {
    min-width: 0;
    margin: 0;
    padding: 0;
    overflow-wrap: anywhere;
}

.suggest-wizard__summary-row .suggest-wizard__summary-edit {
    flex: 0 0 auto;
    margin-inline-start: auto;
}

/* ── Back, where you are, Next ──────────────────────────────────────────── */

.suggest-wizard__footer {
    position: sticky;
    inset-block-end: 0;
    z-index: 1;
    margin-block-start: var(--th-space-lg);
    margin-inline: calc(-1 * var(--th-space-xl));
    padding: var(--th-space-md) var(--th-space-xl);
    border-block-start: 1px solid var(--color-border);
    background: var(--color-main-background);
}

.suggest-wizard__problem {
    margin: 0 0 var(--th-space-sm);
    color: var(--color-text-error);
}

/* The dots stay in the middle whatever the two buttons say. */
.suggest-wizard__nav {
    display: grid;
    grid-template-columns: 1fr auto 1fr;
    align-items: center;
    gap: var(--th-space-sm);
}

.suggest-wizard__nav > :last-child {
    justify-self: end;
}

.suggest-wizard__dots {
    display: flex;
    margin: 0;
    padding: 0;
    list-style: none;
}

/* A 24px target around a 12px dot. Six locks: Nextcloud's raw-button rule sets
   a minimum width and height (ui-standards, round shapes). */
.suggest-wizard__dot {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex: 0 0 auto;
    box-sizing: border-box;
    width: var(--clickable-area-small);
    height: var(--clickable-area-small);
    min-width: var(--clickable-area-small);
    min-height: var(--clickable-area-small);
    max-width: var(--clickable-area-small);
    max-height: var(--clickable-area-small);
    margin: 0;
    padding: 0;
    border: none;
    border-radius: 50%;
    background: transparent;
    cursor: pointer;
}

.suggest-wizard__dot::before {
    content: '';
    box-sizing: border-box;
    width: var(--th-space-md);
    height: var(--th-space-md);
    border: 2px solid var(--color-primary-element);
    border-radius: 50%;
}

/* Nextcloud fills a disabled or hovered raw button; the dot shows the state. */
.suggest-wizard__dot:hover,
.suggest-wizard__dot:disabled {
    background: transparent;
}

.suggest-wizard__dot:disabled {
    cursor: default;
    opacity: 1;
}

.suggest-wizard__dot:disabled::before {
    border-color: var(--color-border-maxcontrast);
}

.suggest-wizard__dot:hover:not(:disabled)::before {
    background: var(--color-primary-element-light);
}

.suggest-wizard__dot--active::before,
.suggest-wizard__dot--active:hover:not(:disabled)::before {
    background: var(--color-primary-element);
}

.suggest-wizard__dot:focus-visible {
    outline: 2px solid var(--color-primary-element);
}

@media (max-width: 768px) {
    .suggest-wizard {
        padding: var(--th-space-lg) var(--th-space-lg) 0;
    }

    .suggest-wizard__footer {
        margin-inline: calc(-1 * var(--th-space-lg));
        padding-inline: var(--th-space-lg);
    }
}
</style>
