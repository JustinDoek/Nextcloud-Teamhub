<template>
    <div class="week-times">
        <p v-if="lines.length === 0" class="week-times__empty">{{ t('teamhub', 'No working times yet.') }}</p>
        <ul v-else class="week-times__list">
            <li
                v-for="(row, i) in lines"
                :key="row.key"
                :ref="row === draft ? 'draft' : undefined"
                class="week-time"
                :class="{ 'week-time--new': row === draft, 'week-time--again': row !== draft && lines[i - 1]?.day === row.day }"
                :tabindex="row === draft ? -1 : undefined">
                <NcSelect
                    v-if="row === draft"
                    class="week-time__day week-time__select"
                    :model-value="row.day"
                    :aria-label-combobox="t('teamhub', 'Day')"
                    label-outside
                    :options="dayOptions"
                    :reduce="o => o.id"
                    :clearable="false"
                    @update:model-value="moveDraft" />
                <span v-else class="week-time__day week-time__day--name">{{ dayName(row) }}</span>

                <div class="week-time__clock">
                    <input
                        type="time"
                        class="week-time__input"
                        :value="row.from"
                        :aria-label="t('teamhub', '{day} from', { day: dayName(row) })"
                        :aria-invalid="problemOf(row) ? 'true' : undefined"
                        @change="change(row, { from: $event.target.value })">
                    <span aria-hidden="true">-</span>
                    <input
                        type="time"
                        class="week-time__input"
                        :value="row.to"
                        :aria-label="t('teamhub', '{day} until', { day: dayName(row) })"
                        :aria-invalid="problemOf(row) ? 'true' : undefined"
                        @change="change(row, { to: $event.target.value })">
                </div>

                <NcSelect
                    class="week-time__type week-time__select"
                    :model-value="row.typeId"
                    :aria-label-combobox="t('teamhub', 'Workplace on {day}', { day: dayName(row) })"
                    label-outside
                    :options="types"
                    :reduce="o => o.id"
                    :clearable="false"
                    @update:model-value="change(row, { typeId: $event, roomId: null })" />
                <NcSelect
                    v-if="hasRooms(row)"
                    class="week-time__room week-time__select"
                    :model-value="row.roomId"
                    :aria-label-combobox="t('teamhub', 'Room on {day}', { day: dayName(row) })"
                    label-outside
                    :options="rooms"
                    :reduce="o => o.id"
                    :clearable="false"
                    @update:model-value="change(row, { roomId: $event })">
                    <!-- The building and floor are in the list; here there is
                         only room for the room itself. -->
                    <template #selected-option="room">
                        <span class="week-time__room-name" :title="room.label">{{ room.short }}</span>
                    </template>
                </NcSelect>

                <NcCheckboxRadioSwitch
                    class="week-time__roster"
                    :model-value="row.forShifts"
                    :aria-label="t('teamhub', 'Roster on {day}', { day: dayName(row) })"
                    @update:model-value="change(row, { forShifts: $event })">
                    {{ t('teamhub', 'Roster') }}
                </NcCheckboxRadioSwitch>

                <div v-if="row !== draft" class="week-time__actions">
                    <NcButton
                        variant="tertiary"
                        :aria-label="removeLabel(row)"
                        :title="removeLabel(row)"
                        @click="remove(row)">
                        <template #icon><TrashIcon :size="ICON_BODY" /></template>
                    </NcButton>
                    <NcButton
                        v-if="row.day < 5"
                        variant="tertiary"
                        :disabled="!!problemOf(row)"
                        :aria-label="copyLabel(row)"
                        :title="t('teamhub', 'Copy to all weekdays')"
                        @click="$emit('update:rows', copyToWeekdays(rows, row))">
                        <template #icon><CopyIcon :size="ICON_BODY" /></template>
                    </NcButton>
                </div>

                <p v-if="problemOf(row)" class="week-time__problem" role="alert">{{ problemText(problemOf(row)) }}</p>

                <div v-if="row === draft" class="week-time__confirm">
                    <NcButton variant="secondary" :disabled="!!problemOf(row)" @click="addDraft">
                        {{ t('teamhub', 'Add time') }}
                    </NcButton>
                    <NcButton variant="tertiary" @click="closeDraft">{{ t('teamhub', 'Cancel') }}</NcButton>
                </div>
            </li>
        </ul>
        <div v-if="!draft" ref="add">
            <NcButton variant="secondary" @click="openDraft">
                <template #icon><PlusIcon :size="ICON_BODY" /></template>
                {{ t('teamhub', 'Add time') }}
            </NcButton>
        </div>
    </div>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import { NcButton, NcCheckboxRadioSwitch, NcSelect } from '@nextcloud/vue'
import CopyIcon from 'vue-material-design-icons/ContentCopy.vue'
import PlusIcon from 'vue-material-design-icons/Plus.vue'
import TrashIcon from 'vue-material-design-icons/TrashCanOutline.vue'
import { ICON_BODY } from '../constants/uiTokens.js'
import { blockProblems, copyToWeekdays, newRow, proposedRow, readRow, sortRows } from '../lib/weekBlocks.js'

/**
 * The times of My week: one line per time, with its workplace and whether it
 * is for the roster (v4.22.61, DESIGN §2.338). One button adds a time; until
 * it is added the new line is a draft here, so the parent never sees it and
 * never saves half of it.
 *
 * Every change emits the whole list; the parent checks and saves it.
 */
export default {
    name: 'WeekTimes',
    components: { CopyIcon, NcButton, NcCheckboxRadioSwitch, NcSelect, PlusIcon, TrashIcon },
    props: {
        rows: { type: Array, required: true },
        /** Row key to a problem code of `blockProblems()`. */
        problems: { type: Object, required: true },
        /** `{ index, label }`, Monday first. */
        days: { type: Array, required: true },
        /** `{ id, label, hasRooms }` */
        types: { type: Array, required: true },
        /** `{ id, label, short }`, with "no room" first. */
        rooms: { type: Array, required: true },
    },
    emits: ['update:rows'],
    data() {
        return { ICON_BODY, draft: null }
    },
    computed: {
        lines() {
            return this.draft ? [...this.rows, this.draft] : this.rows
        },
        dayOptions() {
            return this.days.map(day => ({ id: day.index, label: day.label }))
        },
        draftProblem() {
            return this.draft ? blockProblems([...this.rows, this.draft].map(readRow)).pop() : ''
        },
    },
    methods: {
        t, copyToWeekdays,

        dayName(row) {
            return this.days[row.day].label
        },

        problemOf(row) {
            return row === this.draft ? this.draftProblem : this.problems[row.key]
        },

        /** A workplace that asks for a location, on an instance with rooms. */
        hasRooms(row) {
            return this.rooms.length > 1 && this.types.some(type => type.id === row.typeId && type.hasRooms)
        },

        change(row, fields) {
            if (row === this.draft) {
                this.draft = { ...row, ...fields }
                return
            }
            // Not sorted while somebody is typing in it: the line would move.
            this.$emit('update:rows', this.rows.map(r => r.key === row.key ? { ...r, ...fields } : r))
        },

        openDraft() {
            this.draft = newRow({ typeId: this.types[0]?.id, ...proposedRow(this.rows) })
            this.$nextTick(() => this.$refs.draft?.[0]?.focus())
        },

        /** Another day keeps what was filled in, unless that time is taken there. */
        moveDraft(day) {
            this.draft = { ...this.draft, day }
            if (this.draftProblem === 'overlap') {
                const { from, to } = newRow(proposedRow(this.rows, day))
                this.draft = { ...this.draft, from, to }
            }
        },

        addDraft() {
            this.$emit('update:rows', sortRows([...this.rows, this.draft]))
            this.closeDraft()
        },

        closeDraft() {
            this.draft = null
            this.focusAdd()
        },

        /** The button that had the focus goes with its line. */
        remove(row) {
            this.$emit('update:rows', this.rows.filter(r => r.key !== row.key))
            this.focusAdd()
        },

        focusAdd() {
            this.$nextTick(() => this.$refs.add?.querySelector('button')?.focus())
        },

        removeLabel(row) {
            return t('teamhub', 'Remove {from} to {to} on {day}', { from: row.from, to: row.to, day: this.dayName(row) })
        },

        copyLabel(row) {
            return t('teamhub', 'Copy {day} {from} to {to} to all weekdays', { day: this.dayName(row), from: row.from, to: row.to })
        },

        problemText(code) {
            switch (code) {
            case 'incomplete': return t('teamhub', 'Fill in both times.')
            case 'order': return t('teamhub', 'The end must be later than the start.')
            case 'overlap': return t('teamhub', 'These times overlap.')
            default: return t('teamhub', 'Choose a workplace.')
            }
        },
    },
}
</script>

<style scoped>
/* The settings page and the settings dialog differ in width, so the lines
   follow the room they get, not the window. */
/* Room for trash and copy, also on a line that has only one or none. */
.week-times {
    --week-actions: calc(2 * var(--default-clickable-area) + var(--th-space-xs));
    container-type: inline-size;
}

.week-times__empty {
    color: var(--color-text-maxcontrast);
}

.week-times__list {
    margin: 0 0 var(--th-space-md);
    padding: 0;
    list-style: none;
    border-block-end: 1px solid var(--color-border);
}

.week-time {
    display: grid;
    grid-template-columns: 160px max-content minmax(0, 1fr) minmax(0, 1fr) max-content var(--week-actions);
    align-items: center;
    gap: var(--th-space-xs) var(--th-space-sm);
    padding-block: var(--th-space-xs);
    border-block-start: 1px solid var(--color-border);
}

.week-time--new {
    padding-block: var(--th-space-md);
}

/* A day with more than one time is one group, named once. The fields keep
   the day in their own names. */
.week-time--again {
    border-block-start-color: transparent;
}

.week-time--again .week-time__day--name {
    visibility: hidden;
}

.week-time__day { grid-column: 1; }
.week-time__clock { grid-column: 2; }
.week-time__type { grid-column: 3; }
.week-time__room { grid-column: 4; }
.week-time__roster { grid-column: 5; }
.week-time__actions { grid-column: 6; }

.week-time__day--name {
    font-weight: 500;
}

.week-time__clock,
.week-time__actions,
.week-time__confirm {
    display: flex;
    align-items: center;
    gap: var(--th-space-xs);
}

.week-time__actions {
    inline-size: var(--week-actions);
}

.week-time__input {
    inline-size: 112px;
    min-block-size: var(--default-clickable-area);
    margin: 0;
}

.week-time__input[aria-invalid] {
    border-color: var(--color-border-error, var(--color-element-error));
}

/* NcSelect's own minimum is 260px, which leaves no room for the times. */
.week-time__select.v-select.select {
    inline-size: 100%;
    min-inline-size: 0;
    margin: 0;
}

.week-time__room-name {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.week-time__problem,
.week-time__confirm {
    grid-column: 2 / -1;
}

.week-time__problem {
    margin: 0;
    font-size: var(--th-font-meta);
    color: var(--color-text-error);
}

/* Two lines: the workplace under the times. */
@container (max-width: 860px) {
    .week-time {
        grid-template-columns: 160px 152px minmax(96px, 1fr) max-content var(--week-actions);
    }

    .week-time__clock { grid-column: 2 / 4; grid-row: 1; }
    .week-time__roster { grid-column: 4; grid-row: 1; }
    .week-time__actions { grid-column: 5; grid-row: 1; }
    .week-time__type { grid-column: 2; grid-row: 2; }
    .week-time__room { grid-column: 3; grid-row: 2; }
}

/* A phone. */
@container (max-width: 620px) {
    .week-time {
        grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
    }

    /* The name shares its line with the buttons here. */
    .week-time--again { border-block-start-color: var(--color-border); }
    .week-time--again .week-time__day--name { visibility: visible; }

    .week-time__day { grid-column: 1; grid-row: 1; }
    .week-time__actions { grid-column: 2; grid-row: 1; justify-self: end; }
    .week-time__clock { grid-column: 1 / -1; grid-row: 2; }
    .week-time__type { grid-column: 1; grid-row: 3; }
    .week-time__room { grid-column: 2; grid-row: 3; }
    .week-time__roster { grid-column: 1 / -1; grid-row: 4; }
    .week-time__problem,
    .week-time__confirm { grid-column: 1 / -1; }
}
</style>
