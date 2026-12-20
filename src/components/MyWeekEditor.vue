<template>
    <section class="my-week">
        <div v-if="loading" class="my-week__loading">
            <NcLoadingIcon :size="ICON_LARGE" />
        </div>
        <NcNoteCard v-else-if="loadError" type="error">
            {{ loadError }}
            <template #actions>
                <NcButton variant="secondary" @click="load">{{ t('teamhub', 'Try again') }}</NcButton>
            </template>
        </NcNoteCard>

        <template v-else>
            <NcNoteCard v-if="!saved" type="info">
                {{ t('teamhub', 'This is a suggestion, from your workplaces and your hours in Nextcloud. It counts once you keep it or change something.') }}
                <template #actions>
                    <NcButton variant="secondary" :disabled="saving || !valid" @click="keep">
                        {{ t('teamhub', 'Keep this week') }}
                    </NcButton>
                </template>
            </NcNoteCard>
            <NcNoteCard v-else-if="checkDays.length > 0" type="info">
                {{ t('teamhub', 'Your hours were changed in Nextcloud. Check where you work on {days}.', { days: checkDayNames }) }}
                <template #actions>
                    <NcButton variant="secondary" :disabled="saving || !valid" @click="keep">
                        {{ t('teamhub', 'Keep this week') }}
                    </NcButton>
                </template>
            </NcNoteCard>
            <NcNoteCard v-if="nextcloud === 'other'" type="warning">
                {{ t('teamhub', 'Nextcloud has working hours that do not fit in a week of times. They were left as they are, so your week is only saved in TeamHub.') }}
                <template #actions>
                    <NcButton variant="secondary" :disabled="saving || !valid" @click="writeToNextcloud">
                        {{ t('teamhub', 'Replace them') }}
                    </NcButton>
                </template>
            </NcNoteCard>
            <NcNoteCard v-else-if="saved && nextcloud === 'none' && work.length > 0" type="info">
                {{ t('teamhub', 'Nextcloud no longer has your working hours. Your week here still counts.') }}
                <template #actions>
                    <NcButton variant="secondary" :disabled="saving || !valid" @click="writeToNextcloud">
                        {{ t('teamhub', 'Save to Nextcloud') }}
                    </NcButton>
                </template>
            </NcNoteCard>

            <!-- The drawing repeats the list under it, so it is hidden from
                 a screen reader, which would only hear everything twice. -->
            <div class="my-week__drawing" aria-hidden="true">
                <template v-for="day in days" :key="day.index">
                    <span class="my-week__drawing-day">{{ day.short }}</span>
                    <div class="my-week__track">
                        <span
                            v-for="bar in barsOf(day.index)"
                            :key="bar.key"
                            class="my-week__bar"
                            :style="bar.style"
                            :title="bar.title">{{ bar.title }}</span>
                    </div>
                </template>
            </div>

            <WeekTimes
                :rows="work"
                :problems="problems"
                :days="days"
                :types="typeOptions"
                :rooms="rooms"
                @update:rows="onWork" />

            <!-- What Roster means and who can look up the hours is behind the
                 (i) beside My week, in MyPresencePanel (DESIGN §2.339). -->
            <p class="my-week__note">
                <a class="my-week__link" :href="availabilityUrl" target="_blank" rel="noopener noreferrer">{{ t('teamhub', 'Mute notifications outside these hours in Nextcloud') }} ↗</a>
            </p>

            <p v-if="!valid" class="my-week__invalid" role="status">
                {{ t('teamhub', 'Not saved. Check the times marked above.') }}
            </p>
            <AutosaveStatus
                v-else
                :saving="saving"
                :saved="justSaved"
                :error="saveError"
                @retry="saver.now()" />
        </template>
    </section>
</template>

<script>
import axios from '@nextcloud/axios'
import { getCurrentUser } from '@nextcloud/auth'
import { generateUrl } from '@nextcloud/router'
import { translate as t } from '@nextcloud/l10n'
import { NcButton, NcLoadingIcon, NcNoteCard } from '@nextcloud/vue'
import AutosaveStatus from './AutosaveStatus.vue'
import WeekTimes from './WeekTimes.vue'
import { ICON_LARGE } from '../constants/uiTokens.js'
import { createAutosaver } from '../lib/autosave.js'
import { formatIsoDate, timeZone } from '../lib/localDate.js'
import { presenceFill } from '../lib/presenceColor.js'
import { adoptHours, blockProblems, drawnDay, newRow, readRow, sameHours, suggestedWeek } from '../lib/weekBlocks.js'
import { readHours } from '../lib/workingHours.js'
import { loadAvailability, saveAvailability } from '../lib/workingHoursDav.js'

/**
 * My week: hours, workplaces and roster times in one list (v4.22.59, DESIGN
 * §2.338). Replaces the half-day workplace grid and the shift availability
 * grid.
 *
 * It saves itself: to Nextcloud first, then to TeamHub, so a failure halfway
 * leaves the hours where every other app looks for them and Retry finishes
 * the job. Until somebody has a week, it opens with one made from what they
 * told the older screens, and nothing is written before they say so.
 */
export default {
    name: 'MyWeekEditor',
    components: { AutosaveStatus, NcButton, NcLoadingIcon, NcNoteCard, WeekTimes },
    props: {
        /** The workplaces a person may pick, as `GET /presence/types` sends them. */
        types: { type: Array, required: true },
        /** `{ id, label, short }`, with "no room" first. */
        rooms: { type: Array, required: true },
    },
    emits: ['loaded', 'saved'],
    data() {
        return {
            ICON_LARGE,
            availabilityUrl: generateUrl('/settings/user/availability'),
            loading: true,
            loadError: '',
            /** Whether there is a week on the server, or only a suggestion. */
            saved: false,
            work: [],
            checkDays: [],
            /** What Nextcloud holds: `same`, `none`, `other` (not ours to overwrite) or `unread`. */
            nextcloud: 'unread',
            saver: null,
            saving: false,
            justSaved: false,
            savedTimer: null,
            saveError: '',
        }
    },
    computed: {
        /** 0 is Monday, as it is stored. 5 January 2026 was one. */
        days() {
            return [0, 1, 2, 3, 4, 5, 6].map(index => {
                const iso = `2026-01-${String(5 + index).padStart(2, '0')}`
                return {
                    index,
                    label: formatIsoDate(iso, { weekday: 'long' }),
                    short: formatIsoDate(iso, { weekday: 'short' }),
                }
            })
        },
        typeOptions() {
            return this.types.map(type => ({ id: type.id, label: type.label, hasRooms: !!type.requires_location }))
        },
        defaultTypeId() {
            return (this.types.find(type => type.slug === 'office') || this.types[0])?.id ?? null
        },
        workBlocks() {
            return this.work.map(readRow)
        },
        problems() {
            const out = {}
            blockProblems(this.workBlocks).forEach((problem, i) => {
                if (problem) {
                    out[this.work[i].key] = problem
                }
            })
            return out
        },
        valid() {
            return Object.keys(this.problems).length === 0
        },
        checkDayNames() {
            return this.checkDays.map(day => this.days[day].label).join(', ')
        },
        drawn() {
            return drawnDay(this.workBlocks)
        },
    },
    created() {
        this.saver = createAutosaver({ save: () => this.save(), delay: 800 })
    },
    mounted() {
        this.load()
    },
    beforeUnmount() {
        this.saver.flush()
        clearTimeout(this.savedTimer)
    },
    methods: {
        t,

        barsOf(day) {
            const { from, to } = this.drawn
            const percent = minutes => `${(100 * minutes) / (to - from)}%`
            return this.work.filter(row => row.day === day && !this.problems[row.key]).map(row => {
                const { start, end } = readRow(row)
                const type = this.types.find(tp => tp.id === row.typeId)
                return {
                    key: row.key,
                    title: `${type?.label || ''} ${row.from}-${row.to}`,
                    style: {
                        ...presenceFill(type?.color),
                        insetInlineStart: percent(start - from),
                        inlineSize: percent(end - start),
                    },
                }
            })
        },

        /** What Nextcloud holds, and the hours in it when they can be read. */
        async readNextcloud() {
            const hours = readHours(await loadAvailability(getCurrentUser()?.uid || ''))
            this.nextcloud = hours === null ? 'other' : hours.length === 0 ? 'none' : 'same'
            return hours || []
        },

        async load() {
            this.loading = true
            this.loadError = ''
            try {
                const [{ data: week }, hours] = await Promise.all([
                    axios.get(generateUrl('/apps/teamhub/api/v1/people/week')),
                    // Not readable now is read again before anything is written.
                    this.readNextcloud().catch(() => []),
                ])
                this.saved = week.saved
                this.checkDays = week.checkDays
                let adopted = false
                if (week.saved) {
                    if (hours.length > 0 && !sameHours(hours, week.work)) {
                        const followed = adoptHours(week.work, hours, this.defaultTypeId)
                        week.work = followed.work
                        this.checkDays = followed.checkDays
                        adopted = true
                    }
                } else {
                    week.work = suggestedWeek({
                        hours,
                        template: week.template,
                        shiftUnavailable: week.shiftUnavailable,
                        defaultTypeId: this.defaultTypeId,
                    })
                }
                this.work = week.work.map(block => newRow(this.withKnownPlace(block)))
                if (adopted) {
                    this.saver.now()
                }
            } catch (err) {
                this.loadError = err?.response?.data?.error || t('teamhub', 'Could not load your week.')
            } finally {
                this.loading = false
            }
            this.$nextTick(() => this.$emit('loaded'))
        },

        /** A workplace or room an administrator removed since is asked again. */
        withKnownPlace(block) {
            return {
                ...block,
                typeId: this.types.some(type => type.id === block.typeId) ? block.typeId : null,
                roomId: this.rooms.some(room => room.id === block.roomId) ? block.roomId : null,
            }
        },

        onWork(rows) {
            this.work = rows
            this.changed()
        },

        changed() {
            this.checkDays = []
            this.justSaved = false
            this.saveError = ''
            this.saver.schedule()
        },

        /** The week is right as it stands. */
        keep() {
            this.checkDays = []
            this.saver.now()
        },

        writeToNextcloud() {
            this.nextcloud = 'none'
            this.saver.now()
        },

        async save() {
            if (!this.valid) {
                return
            }
            this.saving = true
            this.saveError = ''
            this.justSaved = false
            try {
                if (this.nextcloud === 'unread') {
                    await this.readNextcloud()
                }
                const work = this.workBlocks
                if (this.nextcloud !== 'other') {
                    // The kind of workplace goes along, the room never does:
                    // everyone on the server can read this (§2.338).
                    await saveAvailability(getCurrentUser().uid, work.map(block => ({
                        ...block,
                        place: this.types.find(type => type.id === block.typeId)?.label,
                    })), timeZone())
                    this.nextcloud = work.length > 0 ? 'same' : 'none'
                }
                await axios.put(generateUrl('/apps/teamhub/api/v1/people/week'), {
                    work,
                    checkDays: this.checkDays,
                })
                this.saved = true
                this.justSaved = true
                clearTimeout(this.savedTimer)
                this.savedTimer = setTimeout(() => { this.justSaved = false }, 2000)
                this.$emit('saved')
            } catch (err) {
                this.saveError = err?.response?.data?.error || t('teamhub', 'Could not save your week.')
            } finally {
                this.saving = false
            }
        },
    },
}
</script>

<style scoped>
.my-week {
    margin-block-end: var(--th-space-xxl);
}

.my-week__loading {
    display: flex;
    justify-content: center;
    padding: var(--th-space-xxl);
}

.my-week__drawing {
    display: grid;
    grid-template-columns: max-content minmax(0, 1fr);
    align-items: center;
    gap: var(--th-space-xs) var(--th-space-md);
    margin-block: var(--th-space-md) var(--th-space-lg);
    font-size: var(--th-font-meta);
}

.my-week__drawing-day {
    color: var(--color-text-maxcontrast);
}

.my-week__track {
    position: relative;
    box-sizing: border-box;
    block-size: 24px;
    overflow: hidden;
    border: 1px solid var(--color-border);
    border-radius: var(--border-radius-small);
    background: var(--color-background-hover);
}

.my-week__bar {
    position: absolute;
    inset-block: 0;
    box-sizing: border-box;
    padding-inline: var(--th-space-sm);
    overflow: hidden;
    border: 1px solid transparent;
    border-radius: var(--border-radius-small);
    line-height: 20px;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.my-week__note {
    margin-block: var(--th-space-sm) var(--th-space-md);
    font-size: var(--th-font-meta);
    color: var(--color-text-maxcontrast);
}

.my-week__link {
    color: var(--color-main-text);
    text-decoration: underline;
}

.my-week__invalid {
    min-block-size: var(--default-clickable-area);
    margin: 0;
    font-size: var(--th-font-meta);
    line-height: var(--default-clickable-area);
    color: var(--color-text-error);
}
</style>
