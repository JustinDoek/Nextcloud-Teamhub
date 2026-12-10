<template>
    <button
        class="presence-cell"
        :class="{
            'presence-cell--filled': cell.presence_type_id !== null,
            'presence-cell--saving': saving,
            'presence-cell--dirty':  dirty,
        }"
        :style="cellStyle"
        :aria-label="ariaLabel"
        :aria-busy="saving"
        :disabled="saving"
        @click="$emit('pick', $event)">

        <NcLoadingIcon v-if="saving" :size="ICON_INLINE" class="presence-cell__spinner" />
        <template v-else-if="typeInfo">
            <span class="presence-cell__label">{{ typeInfo.label }}</span>
        </template>
        <span v-else class="presence-cell__empty">
            +
        </span>
    </button>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import { NcLoadingIcon } from '@nextcloud/vue'
import { ICON_INLINE } from '../constants/uiTokens.js'
import { presenceFill } from '../lib/presenceColor.js'

/**
 * Single cell in the 7×2 week template grid.
 *
 * Displays the presence type colour and label when set, or an empty
 * placeholder when not. Emits 'pick' when clicked so the parent
 * can open the type-picker dialog.
 *
 * Intentionally stateless — all state lives in MyPresencePanel.
 */
export default {
    name: 'PresenceCell',
    components: { NcLoadingIcon },
    props: {
        cell: {
            type: Object,
            required: true,
        },
        types: {
            type: Array,
            required: true,
        },
        saving: {
            type: Boolean,
            default: false,
        },
        // When true, this cell has a pending draft change not yet saved.
        // Shown as an amber outline while the autosave is in flight, and
        // after a failed one until Retry or Discard changes (v4.20.12).
        dirty: {
            type: Boolean,
            default: false,
        },
        halfDayLabel: {
            type: String,
            required: true,
        },
        dayLabel: {
            type: String,
            required: true,
        },
    },
    emits: ['pick'],
    data() {
        return {
            ICON_INLINE,
        }
    },

    computed: {
        typeInfo() {
            if (this.cell.presence_type_id === null) return null
            return this.types.find(t => t.id === this.cell.presence_type_id) || null
        },
        cellStyle() {
            if (!this.typeInfo) return {}
            // v4.21.47 — a tint of the type colour, not the colour itself (DESIGN §2.310).
            const fill = presenceFill(this.typeInfo.color)
            return fill.backgroundColor ? fill : {
                backgroundColor: 'var(--color-background-dark)',
                borderColor: 'var(--color-border)',
                color: 'var(--color-main-text)',
            }
        },
        ariaLabel() {
            const base = t('teamhub', '{day} {half}', {
                day: this.dayLabel,
                half: this.halfDayLabel,
            })
            if (this.typeInfo) {
                return t('teamhub', '{cell}: {type}. Click to change.', {
                    cell: base,
                    type: this.typeInfo.label,
                })
            }
            // TRANSLATORS: {cell} is a day and half-day, e.g. "Monday morning" — the half-day carries no workplace, so it reads as time the member does not work
            return t('teamhub', '{cell}: not working. Click to set.', { cell: base })
        },
    },
    methods: {
        t,
    },
}
</script>

<style scoped>
.presence-cell {
    width: 100%;
    min-height: 52px;
    border-radius: var(--border-radius-small);
    border: 2px dashed var(--color-border);
    background: var(--color-main-background);
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    transition: filter var(--animation-quick), transform var(--animation-quick);
    padding: 4px;
    font-size: var(--th-font-micro);
    line-height: 1.2;
    text-align: center;
    word-break: break-word;
    overflow: hidden;
}

.presence-cell:hover:not(:disabled) {
    filter: brightness(0.92);
    transform: scale(1.03);
}

.presence-cell:focus-visible {
    outline: 2px solid var(--color-primary);
    outline-offset: 2px;
}

.presence-cell--filled {
    border-style: solid;
    border-width: 0;
}

.presence-cell--saving {
    opacity: 0.6;
    cursor: wait;
}

/* Unsaved draft change — amber outline. v3.100.16: dropped the hex
   fallback (NC always defines --color-warning). */
.presence-cell--dirty {
    outline: 2px solid var(--color-warning);
    outline-offset: 1px;
}

.presence-cell:disabled {
    cursor: not-allowed;
}

.presence-cell__label {
    font-weight: 500;
    /* ensures long labels don't overflow the cell */
    overflow: hidden;
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
}

.presence-cell__empty {
    font-size: var(--th-font-heading);
    color: var(--color-text-maxcontrast);
    line-height: 1;
}

.presence-cell__spinner {
    flex-shrink: 0;
}
</style>
