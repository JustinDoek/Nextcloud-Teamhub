<template>
    <section class="th-grid-section">
        <div class="th-grid-section__name">
            <h2 class="th-grid-section__title">{{ title }}</h2>
            <InfoHint
                v-if="texts.length > 0"
                :controls="hintId"
                :open="open"
                :label="t('teamhub', 'Explanation: {topic}', { topic: title })"
                @toggle="open = !open" />
        </div>
        <HintText
            v-if="open && texts.length > 0"
            :id="hintId"
            class="th-grid-section__hint"
            :texts="texts" />

        <div v-if="$slots.default" class="th-grid-section__wide">
            <slot />
        </div>
        <template v-for="row in rows" :key="row.key">
            <label :id="`${name}-${row.key}-label`" class="th-grid-section__text" :for="`${name}-${row.key}`">
                {{ row.label }}
            </label>
            <!-- The label is in the next column, so it names the switch by id. -->
            <NcCheckboxRadioSwitch
                :id="`${name}-${row.key}`"
                class="th-grid-section__switch"
                type="switch"
                :aria-labelledby="`${name}-${row.key}-label`"
                :model-value="row.value"
                :disabled="row.disabled"
                @update:model-value="onToggle(row.key, $event)" />
        </template>
    </section>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import { NcCheckboxRadioSwitch } from '@nextcloud/vue'
import HintText from './HintText.vue'
import InfoHint from './admin/InfoHint.vue'

/**
 * One section of the personal settings grid (v4.22.64, DESIGN §2.340): its
 * name, what each setting does, and the switch. The parent is the grid and
 * sets the three columns; every section takes them over with `subgrid`, so
 * the switches of all sections line up.
 *
 * The default slot is for a section without a switch and takes the second and
 * third column.
 */
export default {
    name: 'SettingsGridSection',
    components: { HintText, InfoHint, NcCheckboxRadioSwitch },
    props: {
        /** Unique on the page; the ids in the section start with it. */
        name: { type: String, required: true },
        title: { type: String, required: true },
        /** The explanation behind the (i), one entry per paragraph. */
        texts: { type: Array, default: () => [] },
        /** `{ key, label, value, disabled }`, one per switch. */
        rows: { type: Array, default: () => [] },
    },
    emits: ['toggle'],
    data() {
        return {
            open: false,
            /** The switch used last, until it has its focus back. */
            toggled: '',
        }
    },
    computed: {
        hintId() {
            return `${this.name}-hint`
        },
    },
    watch: {
        /**
         * A switch is disabled while it saves, and a disabled field loses the
         * focus. Without this the keyboard starts again at the top of the page
         * after every switch.
         */
        rows(rows) {
            const row = rows.find(one => one.key === this.toggled)
            if (!row || row.disabled) {
                return
            }
            this.toggled = ''
            this.$nextTick(() => {
                // Only when it was lost: somebody may have moved on already.
                if (document.activeElement === document.body) {
                    document.getElementById(`${this.name}-${row.key}`)?.focus()
                }
            })
        },
    },
    methods: {
        t,

        onToggle(key, value) {
            this.toggled = key
            this.$emit('toggle', key, value)
        },
    },
}
</script>

<style scoped>
.th-grid-section {
    display: grid;
    grid-column: 1 / -1;
    grid-template-columns: subgrid;
    align-items: center;
    padding-block: var(--th-space-xs);
    border-block-end: 1px solid var(--color-border);
}

.th-grid-section__name {
    display: flex;
    grid-column: 1;
    align-items: center;
    /* At the top, so the (i) stays under the pointer when it opens. */
    align-self: start;
    min-block-size: var(--default-clickable-area);
    min-inline-size: 0;
}

.th-grid-section__title {
    margin: 0;
    font-size: var(--th-font-body);
    font-weight: var(--th-font-weight-bold);
    line-height: var(--th-line-height-body);
}

.th-grid-section__hint,
.th-grid-section__wide {
    grid-column: 2 / -1;
}

.th-grid-section__hint {
    margin-block: var(--th-space-xs);
}

.th-grid-section__wide {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: var(--th-space-xs) var(--th-space-md);
}

.th-grid-section__text {
    grid-column: 2;
    min-inline-size: 0;
    padding-block: var(--th-space-xs);
    cursor: pointer;
}

.th-grid-section__switch {
    grid-column: 3;
}

/* One clickable area high, padding included, like the name beside it. */
.th-grid-section__switch :deep(.checkbox-content) {
    box-sizing: border-box;
}

/* A phone: the name gets a line of its own. */
@container (max-width: 560px) {
    .th-grid-section__name,
    .th-grid-section__hint,
    .th-grid-section__wide {
        grid-column: 1 / -1;
    }

    .th-grid-section__text {
        grid-column: 1 / 3;
    }
}
</style>
