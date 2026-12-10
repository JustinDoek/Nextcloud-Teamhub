<template>
	<NcDialog
		:name="t('teamhub', 'Change for today')"
		:open="open"
		size="small"
		@update:open="onOpenChange">
		<template #default>
			<div v-if="loading" class="today-workplace__loading">
				<NcLoadingIcon :size="iconBody" />
			</div>
			<NcNoteCard v-else-if="loadError" type="error">
				<p class="today-workplace__note">{{ t('teamhub', 'Failed to load presence settings') }}</p>
				<NcButton variant="secondary" @click="loadOptions">
					{{ t('teamhub', 'Retry') }}
				</NcButton>
			</NcNoteCard>
			<form
				v-else
				class="today-workplace"
				novalidate
				@submit.prevent="save">
				<p class="today-workplace__note">
					{{ t('teamhub', 'Only today changes. Your usual workplace stays as it is.') }}
				</p>

				<fieldset class="today-workplace__fieldset">
					<legend class="today-workplace__label">{{ t('teamhub', 'Part of day') }}</legend>
					<NcCheckboxRadioSwitch
						v-for="option in partOptions"
						:key="option.id"
						v-model="part"
						:value="option.id"
						name="teamhub_today_workplace_part"
						type="radio">
						{{ option.label }}
					</NcCheckboxRadioSwitch>
				</fieldset>

				<div class="today-workplace__field">
					<label class="today-workplace__label" for="teamhub-today-workplace-type">
						<!-- TRANSLATORS: label of the field where a person picks where they work (office, home and so on) -->
						{{ t('teamhub', 'Workplace') }}
					</label>
					<NcSelect
						v-model="typeId"
						input-id="teamhub-today-workplace-type"
						:options="typeOptions"
						:reduce="o => o.id"
						:clearable="false"
						:searchable="false"
						:placeholder="t('teamhub', 'Select a workplace')"
						label-outside
						:aria-label-combobox="t('teamhub', 'Workplace')" />
				</div>

				<div v-if="requiresLocation" class="today-workplace__field">
					<label class="today-workplace__label" for="teamhub-today-workplace-room">
						{{ t('teamhub', 'Location (optional)') }}
					</label>
					<NcSelect
						v-model="roomId"
						input-id="teamhub-today-workplace-room"
						:options="roomOptions"
						:reduce="o => o.id"
						:clearable="false"
						label-outside
						:aria-label-combobox="t('teamhub', 'Location (optional)')" />
				</div>

				<NcNoteCard v-if="saveError" type="error">
					<p class="today-workplace__note">{{ saveError }}</p>
				</NcNoteCard>
			</form>
		</template>

		<template #actions>
			<NcButton variant="tertiary" :disabled="saving" @click="close">
				{{ t('teamhub', 'Cancel') }}
			</NcButton>
			<NcButton variant="primary" :disabled="!canSave" @click="save">
				<template #icon>
					<NcLoadingIcon v-if="saving" :size="iconBody" />
				</template>
				{{ t('teamhub', 'Apply') }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script>
import { NcButton, NcCheckboxRadioSwitch, NcDialog, NcLoadingIcon, NcNoteCard, NcSelect } from '@nextcloud/vue'
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import axios from '@nextcloud/axios'
import { ICON_BODY } from '../../constants/uiTokens.js'

/** `half_day` of each part of the day, as `PresenceSlotService` stores it. */
const PART_HALVES = Object.freeze({ all: [0, 1], morning: [0], afternoon: [1] })

/**
 * Today → Where you work → *Change for today* (v4.21.45, DESIGN §2.308).
 *
 * Writes today's half-days through the existing per-date override
 * (`PUT /presence/slots/override`, the route My presence uses for one day),
 * so the weekly workplace and every other day stay as they are. Workplaces
 * only: vacation, sickness and non-working time stay in My presence and
 * Nextcloud Absence (Justin, 2026-12-10). The way back, *Restore usual
 * workplace*, is the card's own button, not part of this dialog.
 *
 * Emits `changed` after any write that landed, a half-finished one included,
 * so the card reloads and shows what the server has.
 */
export default {
	name: 'TodayWorkplaceDialog',

	components: { NcButton, NcCheckboxRadioSwitch, NcDialog, NcLoadingIcon, NcNoteCard, NcSelect },

	props: {
		open: { type: Boolean, default: false },
		/** The viewer's today, YYYY-MM-DD. */
		date: { type: String, required: true },
		/** `workplace.today` from `GET /mywork/workplace`: `{ halves: [am, pm] }`. */
		day: { type: Object, default: null },
	},

	emits: ['close', 'changed'],

	data() {
		return {
			loading: false,
			loadError: false,
			loaded: false,
			types: [],
			locationTree: [],
			part: 'all',
			typeId: null,
			roomId: null,
			saving: false,
			saveError: '',
		}
	},

	computed: {
		iconBody() { return ICON_BODY },

		partOptions() {
			return [
				{ id: 'all', label: t('teamhub', 'Full day') },
				{ id: 'morning', label: t('teamhub', 'Morning') },
				{ id: 'afternoon', label: t('teamhub', 'Afternoon') },
			]
		},

		/** Workplaces a person may choose: no time off, nothing admin-only. */
		workplaceTypes() {
			return this.types.filter((type) => type.selectable_by_user && !type.is_busy)
		},

		typeOptions() {
			return this.workplaceTypes.map((type) => ({ id: type.id, label: type.label }))
		},

		requiresLocation() {
			return !!this.workplaceTypes.find((type) => type.id === this.typeId)?.requires_location
		},

		/** The same rooms as My presence offers, joined the way Today shows a place. */
		roomOptions() {
			const out = [{ id: null, label: t('teamhub', 'Office location not specified') }]
			for (const building of this.locationTree) {
				for (const floor of building.floors || []) {
					for (const room of floor.rooms || []) {
						out.push({ id: room.id, label: [building.name, floor.name, room.name].filter(Boolean).join(', ') })
					}
				}
			}
			return out
		},

		canSave() {
			return !this.saving && !this.loading && this.loaded && this.typeId !== null
		},
	},

	watch: {
		open(now) {
			if (now) {
				this.reset()
			}
		},
		/** A part of the day starts from what that part holds now. */
		part() {
			this.prefill()
		},
	},

	mounted() {
		if (this.open) {
			this.reset()
		}
	},

	methods: {
		t,
		n,

		reset() {
			this.part = 'all'
			this.saving = false
			this.saveError = ''
			this.prefill()
			if (!this.loaded) {
				this.loadOptions()
			}
		},

		/** Start from the first half of the chosen part that holds a workplace. */
		prefill() {
			const halves = this.day?.halves || [null, null]
			const slot = PART_HALVES[this.part].map((half) => halves[half]).find((s) => s && !s.away) || null
			this.typeId = slot?.typeId ?? null
			this.roomId = slot?.roomId ?? null
			if (this.loaded && !this.workplaceTypes.some((type) => type.id === this.typeId)) {
				this.typeId = null
			}
		},

		async loadOptions() {
			this.loading = true
			this.loadError = false
			try {
				const [types, locations] = await Promise.all([
					axios.get(generateUrl('/apps/teamhub/api/v1/presence/types')),
					axios.get(generateUrl('/apps/teamhub/api/v1/presence/locations')),
				])
				this.types = Array.isArray(types.data) ? types.data : []
				this.locationTree = Array.isArray(locations.data) ? locations.data : []
				this.loaded = true
				this.prefill()
			} catch (e) {
				this.loadError = true
			} finally {
				this.loading = false
			}
		},

		onOpenChange(value) {
			if (!value) {
				this.close()
			}
		},

		close() {
			if (this.saving) {
				return
			}
			this.$emit('close')
		},

		async save() {
			if (!this.canSave) {
				return
			}
			this.saving = true
			this.saveError = ''
			const roomId = this.requiresLocation ? this.roomId : null
			let written = 0
			try {
				// One half at a time: the route takes one slot. A refusal on
				// the second half leaves the first changed, and `changed`
				// below makes the card show exactly that.
				for (const half of PART_HALVES[this.part]) {
					await axios.put(generateUrl('/apps/teamhub/api/v1/presence/slots/override'), {
						slot_date: this.date,
						half_day: half,
						presence_type_id: this.typeId,
						location_room_id: roomId,
					})
					written++
				}
			} catch (e) {
				// The server's reason is English and for the log; the
				// person gets one sentence.
				this.saveError = t('teamhub', 'Your workplace for today could not be saved. Try again.')
			} finally {
				this.saving = false
			}
			if (written > 0) {
				this.$emit('changed')
			}
			if (!this.saveError) {
				this.$emit('close')
			}
		},
	},
}
</script>

<style scoped>
.today-workplace {
	display: flex;
	flex-direction: column;
	gap: var(--th-space-lg);
	padding-block-end: var(--th-space-sm);
}

.today-workplace__loading {
	display: flex;
	justify-content: center;
	padding: var(--th-space-lg);
}

.today-workplace__note {
	margin: 0;
	font-size: var(--th-font-body);
	line-height: var(--th-line-height-body);
}

.today-workplace__fieldset {
	display: flex;
	flex-direction: column;
	gap: var(--th-space-xs);
	margin: 0;
	padding: 0;
	border: 0;
}

.today-workplace__field {
	display: flex;
	flex-direction: column;
	gap: var(--th-space-xs);
}

.today-workplace__label {
	padding: 0;
	font-weight: var(--th-font-weight-semibold, 600);
}
</style>
