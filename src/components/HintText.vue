<template>
    <div :id="id" class="th-hint">
        <p v-for="(text, index) in texts" :key="index">{{ text }}</p>
    </div>
</template>

<script>
/** The text an (i) opens in the personal settings (DESIGN §2.339). */
export default {
    name: 'HintText',
    props: {
        id: { type: String, required: true },
        /** One entry per paragraph. */
        texts: { type: Array, required: true },
    },
}
</script>

<style scoped>
.th-hint {
    padding: var(--th-space-sm) var(--th-space-md);
    border-radius: var(--th-radius-card);
    background: var(--color-background-hover);
    font-size: var(--th-font-meta);
    font-weight: var(--th-font-weight-regular);
    line-height: var(--th-line-height-body);
    color: var(--color-main-text);
}

.th-hint p {
    margin: 0;
}

.th-hint p + p {
    margin-block-start: var(--th-space-sm);
}
</style>
