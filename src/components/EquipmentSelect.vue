<template>
    <!-- The equipment filter of the room finder and the full room list. NcSelect
         shows no placeholder on a multiple select and draws an empty one 8px
         taller than the fields beside it; this corrects both (DESIGN §2.336). -->
    <div class="equipment-select" :class="{ 'equipment-select--empty': modelValue.length === 0 }">
        <NcSelect
            :input-id="inputId"
            label-outside
            :multiple="true"
            :close-on-select="false"
            :model-value="modelValue"
            :options="options"
            :reduce="o => o.id"
            :aria-label-combobox="t('teamhub', 'Equipment')"
            @update:model-value="v => $emit('update:modelValue', Array.isArray(v) ? v : [])" />
        <span v-if="modelValue.length === 0" class="equipment-select__hint" aria-hidden="true">
            {{ t('teamhub', 'Any equipment') }}
        </span>
    </div>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import { NcSelect } from '@nextcloud/vue'

export default {
    name: 'EquipmentSelect',
    components: { NcSelect },
    props: {
        /** Ids of the chosen equipment. */
        modelValue: { type: Array, required: true },
        /** `{ id, label }` rows. */
        options: { type: Array, required: true },
        inputId: { type: String, required: true },
    },
    emits: ['update:modelValue'],
    methods: { t },
}
</script>

<style scoped>
.equipment-select {
    position: relative;
}

.equipment-select :deep(.v-select.select) {
    inline-size: 100%;
    min-inline-size: 0;
    margin: 0;
}

/* As tall as a single select. `.vs--multiple` is in both: without it the second
   rule weighs the same as NcSelect's own, which loads later. */
.equipment-select--empty :deep(.v-select.select.vs--multiple .vs__dropdown-toggle) {
    padding-block: 0;
}

.equipment-select--empty :deep(.v-select.select.vs--multiple .vs__search .input-field__main-wrapper) {
    margin-block: 1px;
}

.equipment-select__hint {
    position: absolute;
    inset-block: 0;
    inset-inline-start: var(--th-space-md);
    display: flex;
    align-items: center;
    color: var(--color-text-maxcontrast);
    pointer-events: none;
}

/* Out of the way of what is being typed. */
.equipment-select:focus-within .equipment-select__hint {
    display: none;
}
</style>
