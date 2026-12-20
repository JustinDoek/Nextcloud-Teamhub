<template>
    <div class="th-explained">
        <div class="th-explained__line">
            <slot />
            <InfoHint
                :controls="hintId"
                :open="open"
                :label="buttonLabel"
                @toggle="open = !open" />
        </div>
        <HintText v-if="open" :id="hintId" class="th-explained__hint" :texts="texts" />
    </div>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import HintText from './HintText.vue'
import InfoHint from './admin/InfoHint.vue'

/**
 * A heading or a field label with its explanation behind an (i) (v4.22.63,
 * DESIGN §2.339). The slot is the heading or the `<label>` itself, so the
 * button sits beside it and never inside it: a button in a label becomes
 * part of the field's name.
 *
 * Only for explanations. A state, an error or a choice stays on the screen.
 */
export default {
    name: 'ExplainedTitle',
    components: { HintText, InfoHint },
    props: {
        /** Unique on the page; `aria-controls` points at it. */
        hintId: { type: String, required: true },
        /** What is explained, as the slot shows it. Names the button. */
        topic: { type: String, required: true },
        /** The explanation, one entry per paragraph. */
        texts: { type: Array, required: true },
    },
    data() {
        return { open: false }
    },
    computed: {
        buttonLabel() {
            // TRANSLATORS: name of the info icon beside a setting; {topic} is the name of that setting, such as "Morning briefing"
            return t('teamhub', 'Explanation: {topic}', { topic: this.topic })
        },
    },
    methods: { t },
}
</script>

<style scoped>
.th-explained__line {
    display: flex;
    align-items: center;
}

/* The line sets the distance; a heading's own margin would push the icon off
   its centre. */
.th-explained__line > :slotted(*) {
    margin-block: 0;
}

.th-explained__hint {
    margin-block: var(--th-space-xs) var(--th-space-sm);
}
</style>
