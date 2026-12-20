<template>
    <AdminSection
        hint-id="admin-morning-briefing-about"
        :name="t('teamhub', 'Morning briefing')"
        :texts="[
            t('teamhub', 'At 7:00 in their own timezone, people get one notification with what needs their action, what is due today and how many messages are unread. It opens Today.'),
            t('teamhub', 'A choice somebody made in their own TeamHub settings goes before the default and is kept when you change this.'),
            t('teamhub', 'When it is off for everyone, the setting is hidden from people and briefings already in their notifications are removed. Other notifications stay as they are.'),
        ]">
        <div class="morning-briefing-policy">
            <label for="admin-morning-briefing-mode">
                {{ t('teamhub', 'Who gets the morning briefing') }}
            </label>
            <NcSelect
                input-id="admin-morning-briefing-mode"
                :model-value="selected"
                :options="options"
                :clearable="false"
                label-outside
                :aria-label-combobox="t('teamhub', 'Who gets the morning briefing')"
                @update:model-value="option => save(option.id)" />
            <AutosaveStatus
                :saving="saving"
                :saved="saved"
                :error="error"
                @retry="save(attempted)" />
        </div>
    </AdminSection>
</template>

<script>
import axios from '@nextcloud/axios'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { NcSelect } from '@nextcloud/vue'
import AutosaveStatus from '../AutosaveStatus.vue'
import AdminSection from './AdminSection.vue'

/**
 * Who gets the morning briefing (v4.22.68, DESIGN §2.342).
 *
 * Saves its own key and nothing else, not through the page's save(): that one
 * sends every setting as it was when the page opened, and this setting is also
 * made to be changed with occ, which an older page would then undo.
 */
export default {
    name: 'MorningBriefingPolicy',
    components: { AdminSection, AutosaveStatus, NcSelect },
    props: {
        /** `optout`, `optin` or `disabled`, as the server stores it. */
        modelValue: { type: String, required: true },
    },
    emits: ['update:modelValue'],
    data() {
        return {
            saving: false,
            saved: false,
            error: '',
            /** The mode of the last save, for Retry. */
            attempted: '',
            savedTimer: null,
        }
    },
    computed: {
        options() {
            return [
                // TRANSLATORS: who gets the morning briefing notification
                { id: 'optout', label: t('teamhub', 'Everyone, unless they turn it off') },
                // TRANSLATORS: who gets the morning briefing notification
                { id: 'optin', label: t('teamhub', 'Only people who turn it on') },
                // TRANSLATORS: who gets the morning briefing notification
                { id: 'disabled', label: t('teamhub', 'No one (off for everyone)') },
            ]
        },
        selected() {
            return this.options.find(option => option.id === this.modelValue) || this.options[0]
        },
    },
    beforeUnmount() {
        clearTimeout(this.savedTimer)
    },
    methods: {
        t,
        async save(mode) {
            // Not `disabled` while saving: that takes the keyboard focus away.
            if (this.saving || mode === this.modelValue) {
                return
            }
            this.attempted = mode
            this.saving = true
            this.saved = false
            this.error = ''
            try {
                await axios.post(generateUrl('/apps/teamhub/api/v1/admin/settings'), { morningBriefingMode: mode })
                this.$emit('update:modelValue', mode)
                this.saved = true
                clearTimeout(this.savedTimer)
                this.savedTimer = setTimeout(() => { this.saved = false }, 3000)
            } catch (error) {
                this.error = t('teamhub', 'Could not save {setting}. Try again.', { setting: t('teamhub', 'Morning briefing') })
            } finally {
                this.saving = false
            }
        },
    },
}
</script>

<style scoped>
.morning-briefing-policy {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: var(--th-space-xs);
}

.morning-briefing-policy :deep(.v-select.select) {
    inline-size: 100%;
    max-inline-size: calc(100 * var(--default-grid-baseline));
    min-inline-size: 0;
}
</style>
