<template>
    <section class="admin-section">
        <ExplainedTitle
            v-if="texts.length"
            class="admin-section__head"
            :hint-id="hintId"
            :topic="name"
            :texts="texts">
            <h2 class="admin-section__title">{{ name }}</h2>
        </ExplainedTitle>
        <h2 v-else class="admin-section__title admin-section__head">{{ name }}</h2>
        <slot />
    </section>
</template>

<script>
import ExplainedTitle from '../ExplainedTitle.vue'

/**
 * One section of the admin settings (v4.22.66, DESIGN §2.341).
 *
 * Replaces `NcSettingsSection`, which draws its heading itself and its
 * `description` as a paragraph under it, so there is no place for an (i)
 * beside the title. Measures and lines are that component's own, so a section
 * looks the same as on any other Nextcloud settings page.
 *
 * `texts` is for explanations. A state, a warning or an error goes in the slot.
 */
export default {
    name: 'AdminSection',
    components: { ExplainedTitle },
    props: {
        name: { type: String, required: true },
        /** Unique on the page. Needed when there are `texts`. */
        hintId: { type: String, default: '' },
        /** The explanation behind the (i), one entry per paragraph. */
        texts: { type: Array, default: () => [] },
    },
}
</script>

<style scoped>
/* The inline clearance is the admin page's own (`.teamhub-admin`), so a
   section has a block margin only. */
.admin-section {
    width: min(900px, 100%);
    margin-block: calc(var(--default-grid-baseline) * 7);
    padding-block-end: calc(var(--default-grid-baseline) * 5);
}

.admin-section:not(:last-child) {
    border-block-end: 1px solid var(--color-border);
}

.admin-section__title {
    margin: 0;
    font-size: var(--th-font-heading-lg);
    font-weight: var(--th-font-weight-bold);
    color: var(--color-main-text);
}

/* Twice: the title without an (i) is the head itself. */
.admin-section__head.admin-section__head {
    margin-block-end: var(--th-space-md);
}
</style>
