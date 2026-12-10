<template>
	<!-- v4.21.49 (DESIGN §2.309) — where a member works, behind an ⓘ on
	     their block in the People tab, instead of a second line of text.
	     Escape is handled on the trigger and in the panel, as in
	     UnavailableAttendees: NcPopover 9.8.0 never focuses a panel with
	     nothing focusable in it, so the panel alone would not see Escape. -->
	<NcPopover
		popup-role="dialog"
		:shown="shown"
		@update:shown="v => (shown = v)">
		<template #trigger>
			<NcButton
				variant="tertiary"
				size="small"
				class="th-place-info__trigger"
				:aria-label="label"
				:title="label"
				@click.stop
				@keydown.esc="shown = false">
				<template #icon>
					<InformationOutlineIcon :size="iconInline" />
				</template>
			</NcButton>
		</template>
		<p class="th-place-info" @keydown.esc="shown = false">
			{{ place }}
		</p>
	</NcPopover>
</template>

<script>
import { NcButton, NcPopover } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import InformationOutlineIcon from 'vue-material-design-icons/InformationOutline.vue'
import { ICON_INLINE } from '../constants/uiTokens.js'

export default {
	name: 'PresencePlaceInfo',
	components: { NcButton, NcPopover, InformationOutlineIcon },
	props: {
		/** Building, floor and room, already joined ("HQ, 2nd floor, Aquarium"). */
		place: { type: String, required: true },
	},
	data() {
		return {
			shown: false,
		}
	},
	computed: {
		iconInline() { return ICON_INLINE },
		label() {
			// TRANSLATORS: icon button on a member's workplace in the People tab; {place} is building, floor and room
			return t('teamhub', 'Location: {place}', { place: this.place })
		},
	},
	methods: { t },
}
</script>

<style scoped>
.th-place-info__trigger {
	flex-shrink: 0;
}

.th-place-info {
	margin: 0;
	max-inline-size: calc(var(--th-space-xxl) * 10);
	padding: var(--th-space-sm) var(--th-space-md);
	font-size: var(--th-font-body);
}
</style>
