<template>
    <!-- v4.21.51 (DESIGN §2.314) — `my-workplace` is the anchor Today's
         People card opens TeamHub settings at; it also works as
         /settings/user/teamhub#my-workplace. -->
    <div id="my-workplace" class="my-presence-panel">
        <ExplainedTitle
            class="my-presence-panel__header"
            hint-id="my-week-hint"
            :topic="t('teamhub', 'My week')"
            :texts="[
                t('teamhub', 'When and where you normally work. Your teams, meeting suggestions and rosters use this week, and the hours are saved in Nextcloud too.'),
                t('teamhub', 'Roster means you can be planned for a shift in that time. It is advice: a team admin can still ask you at other times.'),
                t('teamhub', 'Everyone on this Nextcloud can look up your hours and the kind of workplace. Only your teams see the room.'),
            ]">
            <h2 ref="title" class="my-presence-panel__title" tabindex="-1">{{ t('teamhub', 'My week') }}</h2>
        </ExplainedTitle>

        <div v-if="loading" class="my-presence-loading">
            <NcLoadingIcon :size="ICON_LARGE" />
        </div>
        <div v-else-if="loadError" class="my-presence-error" role="alert">
            {{ loadError }}
        </div>

        <template v-else>
            <!-- v4.22.59 (DESIGN §2.338) — hours, workplaces and shift times
                 in one editor; it replaced the half-day grid here and the
                 shift availability grid under it. -->
            <MyWeekEditor
                :types="selectableTypes"
                :rooms="roomOptions"
                @loaded="$emit('loaded')"
                @saved="loadSlots" />

            <!-- Per-date overrides -->
            <section class="my-presence-section">
                <ExplainedTitle
                    class="my-presence-section__head"
                    hint-id="my-temporary-changes-hint"
                    :topic="t('teamhub', 'Temporary workplace changes')"
                    :texts="[t('teamhub', 'Change a workplace or mark vacation, sickness or other non-working time. Your usual workplace remains unchanged. Public holidays are managed by administrators.')]">
                    <h3 class="my-presence-section__title">{{ t('teamhub', 'Temporary workplace changes') }}</h3>
                </ExplainedTitle>
                <div class="presence-period">
                    <ExplainedTitle
                        class="presence-period__head"
                        hint-id="my-period-hint"
                        :topic="t('teamhub', 'Set a day or date range')"
                        :texts="[t('teamhub', 'Time off here blocks TeamHub meeting suggestions, but is not synchronized to Nextcloud Calendar. Update Nextcloud Absence separately if needed.')]">
                        <h4 class="presence-period__title">{{ t('teamhub', 'Set a day or date range') }}</h4>
                    </ExplainedTitle>
                    <div class="presence-period__fields">
                        <label class="presence-period__field">
                            <span>{{ t('teamhub', 'From') }}</span>
                            <input v-model="range.from" type="date" :min="today" required>
                        </label>
                        <label class="presence-period__field">
                            <span>{{ t('teamhub', 'To (inclusive)') }}</span>
                            <input v-model="range.to" type="date" :min="range.from || today" required>
                        </label>
                        <!-- v4.22.16: NcSelect, not a raw <select> (design guide
                             § Dropdown). A <div>, not a <label>: a label must not
                             wrap a composite widget; the combobox takes its name
                             from aria-label-combobox. -->
                        <div class="presence-period__field">
                            <span aria-hidden="true">{{ t('teamhub', 'Part of day') }}</span>
                            <NcSelect
                                v-model="range.part"
                                :aria-label-combobox="t('teamhub', 'Part of day')"
                                label-outside
                                :options="partOptions"
                                :reduce="o => o.id"
                                :clearable="false" />
                        </div>
                        <div class="presence-period__field">
                            <span aria-hidden="true">{{ t('teamhub', 'Temporary change') }}</span>
                            <NcSelect
                                v-model="range.typeSlug"
                                :aria-label-combobox="t('teamhub', 'Temporary change')"
                                label-outside
                                :options="rangeTypeOptions"
                                :reduce="o => o.id"
                                :clearable="false" />
                        </div>
                    </div>
                    <NcButton variant="primary" :disabled="savingRange || !rangeIsValid" @click="saveRange">
                        <template #icon><NcLoadingIcon v-if="savingRange" :size="ICON_BODY" /></template>
                        {{ t('teamhub', 'Apply temporary change') }}
                    </NcButton>
                </div>
                <div class="presence-legend__list">
                    <div v-for="type in selectableTypes" :key="type.id" class="presence-legend__item">
                        <span class="presence-legend__swatch" :style="{ background: type.color }" aria-hidden="true"></span>
                        <span>{{ type.label }}</span>
                    </div>
                    <div class="presence-legend__item">
                        <span class="presence-legend__swatch presence-legend__swatch--empty" aria-hidden="true"></span>
                        <span>{{ t('teamhub', 'Clear') }}</span>
                    </div>
                </div>
                <div v-if="loadingSlots" class="my-presence-loading">
                    <NcLoadingIcon :size="ICON_BODY" />
                </div>
                <PresenceCalendarView
                    v-else
                    :slots="calendarSlots"
                    @pick="onCalendarPick" />
            </section>
        </template>

        <!-- Shared picker dialog -->
        <NcDialog
            v-if="picker.open"
            :name="pickerTitle"
            size="small"
            @update:open="closePicker">
            <template #default>
                <ul class="presence-picker-list" role="listbox" :aria-label="t('teamhub', 'Select a workplace')">
                    <li
                        v-for="type in pickerTypes"
                        :key="type.id"
                        class="presence-picker-item"
                        :class="{ 'presence-picker-item--selected': picker.currentTypeId === type.id }"
                        role="option"
                        :aria-selected="picker.currentTypeId === type.id"
                        tabindex="0"
                        @click="selectType(type.id)"
                        @keydown.enter="selectType(type.id)"
                        @keydown.space.prevent="selectType(type.id)">
                        <span class="presence-picker-item__swatch" :style="{ background: type.color }" aria-hidden="true"></span>
                        <span class="presence-picker-item__label">{{ type.label }}</span>
                        <CheckIcon v-if="picker.currentTypeId === type.id" :size="ICON_BODY" class="presence-picker-item__check" />
                    </li>

                    <li v-if="selectedTypeRequiresLocation" class="presence-picker-location" role="presentation">
                        <label class="presence-picker-location__label">{{ t('teamhub', 'Location (optional)') }}</label>
                        <!-- v4.10.10: NcSelect (design guide § Dropdown). NcSelect has no
                             option groups, so the building and floor are part of each
                             room's label instead. -->
                        <NcSelect
                            v-model="picker.roomId"
                            @update:modelValue="onRoomPicked"
                            class="presence-picker-location__select"
                            :aria-label-combobox="t('teamhub', 'Select a room')"
                            label-outside
                            :options="roomOptions"
                            :reduce="o => o.id"
                            :clearable="false" />
                    </li>

                    <li
                        class="presence-picker-item presence-picker-item--clear"
                        :class="{ 'presence-picker-item--selected': picker.currentTypeId === null && !picker.justOpened }"
                        role="option"
                        :aria-selected="picker.currentTypeId === null && !picker.justOpened"
                        tabindex="0"
                        @click="selectType(null)"
                        @keydown.enter="selectType(null)"
                        @keydown.space.prevent="selectType(null)">
                        <span class="presence-picker-item__swatch presence-picker-item__swatch--empty" aria-hidden="true"></span>
                        <span class="presence-picker-item__label">{{ t('teamhub', 'Clear (no entry)') }}</span>
                    </li>
                </ul>
            </template>
            <template #actions>
                <NcButton @click="closePicker">{{ t('teamhub', 'Cancel') }}</NcButton>
                <NcButton variant="primary" :disabled="picker.justOpened" @click="confirmPicker">
                    {{ t('teamhub', 'Apply') }}
                </NcButton>
            </template>
        </NcDialog>
    </div>
</template>

<script>
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import { todayIso, toIsoDate, formatIsoDate } from '../lib/localDate.js'
import { NcButton, NcLoadingIcon, NcDialog, NcSelect } from '@nextcloud/vue'
import CheckIcon            from 'vue-material-design-icons/Check.vue'
import ExplainedTitle       from './ExplainedTitle.vue'
import MyWeekEditor         from './MyWeekEditor.vue'
import PresenceCalendarView from './PresenceCalendarView.vue'
import { ICON_BODY, ICON_LARGE } from '../constants/uiTokens.js'

export default {
    name: 'MyPresencePanel',
    components: { NcButton, NcLoadingIcon, NcDialog, NcSelect, CheckIcon, ExplainedTitle, MyWeekEditor, PresenceCalendarView },
    emits: ['loaded'],
    data() {
        return {
            ICON_BODY,
            ICON_LARGE,
            loading: true,
            loadingSlots: true,
            loadError: null,
            types: [],
            locationTree: [],
            calendarSlots: [],
            picker: {
                open: false,
                iso: null, overrideHalf: null,
                currentTypeId: null,
                roomId: null,
                justOpened: true,
            },
            today: todayIso(),
            range: { from: todayIso(), to: todayIso(), part: 'all', typeSlug: 'vacation' },
            savingRange: false,
        }
    },
    computed: {
        /** Flat room list for the picker: "Building — Floor — Room", with a "no room" entry first. */
        roomOptions() {
            const out = [{ id: null, label: t('teamhub', 'Office location not specified'), short: t('teamhub', 'No room') }]
            for (const building of this.locationTree) {
                for (const floor of building.floors || []) {
                    for (const room of floor.rooms || []) {
                        out.push({ id: room.id, label: `${building.name} — ${floor.name} — ${room.name}`, short: room.name })
                    }
                }
            }
            return out
        },
        selectableTypes() {
            return this.types.filter(tp => tp.selectable_by_user && !tp.is_busy)
        },
        absenceTypes() {
            // Only these built-ins are allowed as time-off overrides. An admin
            // may rename their labels, but their slugs remain the stable keys.
            return this.types.filter(tp => tp.selectable_by_user && ['vacation', 'sick', 'non_working_day'].includes(tp.slug))
        },
        partOptions() {
            return [
                { id: 'all', label: t('teamhub', 'Full day') },
                { id: 'morning', label: t('teamhub', 'Morning') },
                { id: 'afternoon', label: t('teamhub', 'Afternoon') },
            ]
        },
        rangeTypeOptions() {
            return [
                ...this.absenceTypes.map(tp => ({ id: tp.slug, label: tp.label })),
                { id: 'restore', label: t('teamhub', 'Restore usual workplace') },
            ]
        },
        pickerTypes() {
            return [...this.selectableTypes, ...this.absenceTypes]
        },
        rangeIsValid() {
            if (!this.range.from || !this.range.to || this.range.to < this.range.from) return false
            if (this.range.typeSlug !== 'restore' && !this.absenceTypes.some(tp => tp.slug === this.range.typeSlug)) return false
            // Back-end enforces the exact 120-day cap; give immediate feedback.
            const days = Math.round((Date.parse(this.range.to) - Date.parse(this.range.from)) / 86400000) + 1
            return days >= 1 && days <= 120
        },
        pickerTitle() {
            if (!this.picker.iso) return t('teamhub', 'Select a workplace')
            const dateStr = formatIsoDate(this.picker.iso, { weekday: 'short', month: 'short', day: 'numeric' })
            const half = this.picker.overrideHalf === 0 ? t('teamhub', 'Morning') : t('teamhub', 'Afternoon')
            return `${dateStr} — ${half}`
        },
        selectedTypeRequiresLocation() {
            if (this.picker.currentTypeId === null) return false
            return this.types.find(tp => tp.id === this.picker.currentTypeId)?.requires_location || false
        },
    },
    mounted() { this.load() },
    methods: {
        t, n,

        async load() {
            this.loading = true
            this.loadError = null
            try {
                const [typesRes, locRes] = await Promise.all([
                    axios.get(generateUrl('/apps/teamhub/api/v1/presence/types')),
                    axios.get(generateUrl('/apps/teamhub/api/v1/presence/locations')),
                ])
                this.types        = typesRes.data || []
                this.locationTree = locRes.data   || []
            } catch (err) {
                this.loadError = err?.response?.data?.error || t('teamhub', 'Failed to load presence settings')
            } finally {
                this.loading = false
            }
            this.loadSlots()
        },

        /**
         * The slot window the panel loads: today through the end of the
         * fourth month out. Local-calendar dates — `slot_date` is a floating
         * date, so deriving it through UTC asked for the wrong first day
         * during the viewer's early hours.
         *
         * @return {{from: string, to: string}}
         */
        slotWindow() {
            const end = new Date()
            end.setMonth(end.getMonth() + 4)
            end.setDate(0) // last day of the 4th month from now
            return { from: todayIso(), to: toIsoDate(end) }
        },

        async loadSlots() {
            this.loadingSlots = true
            try {
                const { from: today, to: endDate } = this.slotWindow()
                const { data } = await axios.get(
                    generateUrl('/apps/teamhub/api/v1/presence/slots'),
                    { params: { from: today, to: endDate } },
                )
                this.calendarSlots = data || []
                // If any of the 4 months is completely empty, trigger a
                // materialisation so the calendar shows the template default.
                // This covers the case where the rolling-window cron hasn't
                // run yet for months 3–4, or the user just saved their template.
                if (this.calendarSlots.length === 0) {
                    await this.triggerMaterialise()
                }
            } catch (err) { /* non-fatal */ } finally {
                this.loadingSlots = false
            }
        },

        async triggerMaterialise() {
            try {
                await axios.post(generateUrl('/apps/teamhub/api/v1/presence/slots/materialise'))
                // Reload slots after materialisation.
                const { from: today, to: endDate } = this.slotWindow()
                const { data } = await axios.get(
                    generateUrl('/apps/teamhub/api/v1/presence/slots'),
                    { params: { from: today, to: endDate } },
                )
                this.calendarSlots = data || []
            } catch (err) { /* non-fatal — calendar stays with whatever it has */ }
        },

        onCalendarPick({ iso, half }) {
            const existing = this.calendarSlots.find(s => s.slot_date === iso && s.half_day === half)
            if (existing?.is_locked) return
            this.picker = { open: true, iso, overrideHalf: half,
                currentTypeId: existing?.presence_type_id || null, roomId: existing?.location_room_id || null, justOpened: true }
        },

        onRoomPicked(roomId) {
            // Selecting a different room is a real change even when Office was
            // already selected. Otherwise Apply stays disabled until the user
            // toggles Office → Home → Office.
            this.picker.roomId = roomId
            this.picker.justOpened = false
        },

        selectType(typeId) {
            this.picker.currentTypeId = typeId
            this.picker.justOpened   = false
            if (typeId === null || !this.selectedTypeRequiresLocation) this.picker.roomId = null
        },

        closePicker() {
            this.picker = { ...this.picker, open: false, justOpened: true }
        },

        async confirmPicker() {
            if (this.picker.justOpened) return
            const { iso, overrideHalf, currentTypeId, roomId } = this.picker
            this.closePicker()
            await this.saveOverride(iso, overrideHalf, currentTypeId, roomId)
        },

        async saveRange() {
            if (this.savingRange || !this.rangeIsValid) return
            this.savingRange = true
            try {
                const restore = this.range.typeSlug === 'restore'
                const type = this.absenceTypes.find(tp => tp.slug === this.range.typeSlug)
                const { data } = await axios.put(generateUrl('/apps/teamhub/api/v1/presence/slots/override-range'), {
                    from_date: this.range.from,
                    to_date: this.range.to,
                    part: this.range.part,
                    presence_type_id: restore ? null : type.id,
                    restore,
                })
                await this.loadSlots()
                showSuccess(t('teamhub', 'Temporary change saved'))
                if (data?.skipped > 0) showSuccess(t('teamhub', '{count} public holiday days were skipped', { count: data.skipped }))
            } catch (err) {
                showError(err?.response?.data?.error || t('teamhub', 'Failed to save temporary change'))
            } finally {
                this.savingRange = false
            }
        },

        async saveOverride(iso, half, typeId, roomId) {
            // Optimistic update — reflect the change immediately in the calendar
            // so the user sees feedback without waiting for the server round-trip.
            const typeObj = this.types.find(tp => tp.id === typeId) || null
            const optimisticSlot = typeId !== null ? {
                slot_date:           iso,
                half_day:            half,
                presence_type_id:    typeId,
                presence_type_label: typeObj?.label || null,
                presence_type_color: typeObj?.color || null,
                presence_type_slug:  typeObj?.slug  || null,
                is_locked:           false,
                source:              'override',
                location_room_id:    roomId,
            } : null

            // Apply optimistic update to calendarSlots.
            const idx = this.calendarSlots.findIndex(
                s => s.slot_date === iso && s.half_day === half
            )
            if (optimisticSlot) {
                if (idx >= 0) {
                    this.calendarSlots[idx] = optimisticSlot
                } else {
                    this.calendarSlots.push(optimisticSlot)
                }
            } else if (idx >= 0) {
                this.calendarSlots.splice(idx, 1)
            }

            try {
                await axios.put(generateUrl('/apps/teamhub/api/v1/presence/slots/override'), {
                    slot_date: iso, half_day: half,
                    presence_type_id: typeId,
                    location_room_id: typeId !== null ? roomId : null,
                })
                // Reload slots silently in the background to get server-confirmed state.
                this.loadSlots()
            } catch (err) {
                // Roll back the optimistic update on failure.
                this.loadSlots()
                if (err?.response?.status === 409) {
                    showError(t('teamhub', 'This slot is locked by a holiday and cannot be changed.'))
                } else {
                    showError(err?.response?.data?.error || t('teamhub', 'Failed to save override'))
                }
            }
        },
    },
}
</script>

<style scoped>
.my-presence-panel { max-width: 900px; }
.my-presence-panel__title { font-size: var(--th-font-heading-lg); font-weight: 600; }
.my-presence-panel__header { margin-block-end: var(--th-space-md); }

.my-presence-loading { display: flex; justify-content: center; padding: 40px; }
.my-presence-error { padding: 12px 16px; background: var(--color-error-background, var(--color-background-hover)); color: var(--color-text-error); border-radius: var(--border-radius-small); }

.my-presence-section { margin-bottom: 36px; }
.my-presence-section__title { font-size: var(--th-font-heading); font-weight: 600; }
.my-presence-section__head { margin-block-end: var(--th-space-md); }

.presence-legend__list { display: flex; flex-wrap: wrap; gap: 12px; margin-block-end: var(--th-space-md); }
.presence-legend__item { display: flex; align-items: center; gap: 6px; font-size: var(--th-font-meta); }
.presence-legend__swatch { width: 14px; height: 14px; border-radius: 50%; flex-shrink: 0; display: inline-block; }
.presence-legend__swatch--empty { border: 2px dashed var(--color-border-dark); background: transparent; }

.presence-picker-list { list-style: none; margin: 0; padding: 4px 0; }
.presence-picker-item { display: flex; align-items: center; gap: 10px; padding: 8px 12px; border-radius: var(--border-radius-small); cursor: pointer; user-select: none; }
.presence-picker-item:hover { background: var(--color-background-hover); }
/* v3.100.14 WCAG 2.4.7: previously grouped with :hover and set outline: none,
   which silenced the keyboard focus ring entirely. Give focus its own ring. */
.presence-picker-item:focus-visible {
    background: var(--color-background-hover);
    outline: 2px solid var(--color-primary-element);
    outline-offset: -2px;
}
.presence-picker-item--selected { background: var(--color-primary-light); }
.presence-picker-item--clear { margin-top: 8px; border-top: 1px solid var(--color-border); border-radius: 0; padding-top: 12px; }
.presence-picker-item__swatch { width: 18px; height: 18px; border-radius: 50%; flex-shrink: 0; }
.presence-picker-item__swatch--empty { border: 2px dashed var(--color-border-dark); background: transparent; }
.presence-picker-item__label { flex: 1; }
.presence-picker-item__check { color: var(--color-primary); }
.presence-picker-location { padding: 12px 12px 4px; display: flex; flex-direction: column; gap: 6px; }
.presence-picker-location__label { font-size: var(--th-font-meta); color: var(--color-text-maxcontrast); }
.presence-picker-location__select { width: 100%; }
.presence-period { padding: 16px; margin: 0 0 18px; border: 1px solid var(--color-border); border-radius: var(--border-radius-large); }
.presence-period__head { margin-block-end: var(--th-space-md); }
.presence-period__title { font-size: var(--th-font-body); font-weight: 600; }
.presence-period__fields { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 12px; margin-bottom: 12px; }
.presence-period__field { display: flex; flex-direction: column; gap: 4px; font-size: var(--th-font-meta); }
/* NcSelect's own minimum is 260px, wider than this box: it lay over the next field. */
.presence-period__field :deep(.v-select.select) {
    inline-size: 100%;
    min-inline-size: 0;
    margin: 0;
}
.presence-period__field input { width: 100%; min-height: 38px; color: var(--color-main-text); background: var(--color-main-background); border: 1px solid var(--color-border-dark); border-radius: var(--border-radius-small); padding: 6px; }
</style>

