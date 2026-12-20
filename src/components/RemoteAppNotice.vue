<template>
    <!-- In a widget: the sentence, as the widgets' other empty states. -->
    <div v-if="compact" class="th-widget__state th-widget__state--empty">
        <span class="th-widget__state-text">{{ text }}</span>
    </div>
    <NcEmptyContent v-else class="th-remote-app-notice" :name="title" :description="text">
        <template #icon><component :is="icon" :size="ICON_HERO" /></template>
    </NcEmptyContent>
</template>

<script>
import { NcEmptyContent } from '@nextcloud/vue'
import CalendarRemoveOutline from 'vue-material-design-icons/CalendarRemoveOutline.vue'
import CardOffOutline from 'vue-material-design-icons/CardOffOutline.vue'
import FolderOffOutline from 'vue-material-design-icons/FolderOffOutline.vue'
import MessageOffOutline from 'vue-material-design-icons/MessageOffOutline.vue'
import { ICON_HERO } from '../constants/uiTokens.js'
import { unavailableText, unavailableTitle } from '../lib/remoteApps.js'

const ICONS = {
    talk: 'MessageOffOutline',
    files: 'FolderOffOutline',
    calendar: 'CalendarRemoveOutline',
    deck: 'CardOffOutline',
}

/**
 * v4.22.49 (DESIGN §2.334): an app of a team on another server that is not
 * switched on here. One component for the tabs and the widgets, so they give
 * the same reason.
 */
export default {
    name: 'RemoteAppNotice',
    components: { NcEmptyContent, CalendarRemoveOutline, CardOffOutline, FolderOffOutline, MessageOffOutline },
    props: {
        /** talk | files | calendar | deck | tables */
        app: { type: String, required: true },
        /** From `resources.unavailable` (src/lib/remoteApps.js). */
        reason: { type: String, required: true },
        /** A widget's one line instead of a tab's full page. */
        compact: { type: Boolean, default: false },
    },
    data() {
        return { ICON_HERO }
    },
    computed: {
        icon() { return ICONS[this.app] || 'FolderOffOutline' },
        title() { return unavailableTitle(this.app) },
        text() { return unavailableText(this.app, this.reason) },
    },
}
</script>

<style scoped>
.th-remote-app-notice {
    height: 100%;
}
</style>
