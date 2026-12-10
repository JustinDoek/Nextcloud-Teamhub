<template>
    <li class="th-presence-row">
        <!-- Avatar (no presence dot — the Today and Tomorrow tabs are about schedule, not live status) -->
        <div class="th-presence-row__avatar-wrap">
            <NcAvatar
                :user="member.userId"
                :display-name="member.displayName"
                :hide-status="true"
                :disable-menu="false"
                :size="AVATAR_MD" />
        </div>

        <!-- Name -->
        <div class="th-presence-row__body">
            <div class="th-presence-row__name" :title="member.displayName">
                {{ member.displayName }}
            </div>
        </div>

        <!-- Two pills: morning and afternoon -->
        <div class="th-presence-row__pills" role="group" :aria-label="groupLabel">
            <span
                class="th-presence-row__pill"
                :class="morning ? '' : 'th-presence-row__pill--empty'"
                :style="pillStyle(morning)"
                :title="pillTitle(morning, 'morning')">
                {{ pillLabel(morning) }}
            </span>
            <span
                class="th-presence-row__pill"
                :class="afternoon ? '' : 'th-presence-row__pill--empty'"
                :style="pillStyle(afternoon)"
                :title="pillTitle(afternoon, 'afternoon')">
                {{ pillLabel(afternoon) }}
            </span>
        </div>
    </li>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import { NcAvatar } from '@nextcloud/vue'
import { AVATAR_MD } from '../../constants/uiTokens.js'
import { placeParts } from '../../lib/myWorkToday.js'
import { presenceFill } from '../../lib/presenceColor.js'

export default {
    name: 'MemberPresenceRow',

    components: { NcAvatar },

    data() { return { AVATAR_MD } },

    props: {
        member:    { type: Object, required: true },
        morning:   { type: Object, default: null }, // slot or null
        afternoon: { type: Object, default: null }, // slot or null
        /** v4.21.49 — which day the pills are for: 'today' or 'tomorrow'. */
        day: { type: String, default: 'tomorrow' },
    },

    computed: {
        groupLabel() {
            return this.day === 'today'
                // TRANSLATORS: screen-reader label of a member's morning and afternoon workplace for today
                ? t('teamhub', 'Scheduled presence today for {name}', { name: this.member.displayName })
                : t('teamhub', 'Scheduled presence tomorrow for {name}', { name: this.member.displayName })
        },
    },

    methods: {
        t,

        /**
         * Pill background colour comes from the slot's own colour (set on
         * the presence type by the admin). A half-day with no workplace on
         * it is time the member does not work, and the pill renders with
         * the empty modifier (faint neutral) instead of a type colour.
         */
        pillStyle(slot) {
            // v4.21.47 — a tint of the type colour, not the colour itself (DESIGN §2.310).
            return presenceFill(slot?.color)
        },

        pillLabel(slot) {
            // TRANSLATORS: a half-day of the week with no workplace on it — the member does not work then
            if (!slot) return t('teamhub', 'Not working')
            return slot.label || ''
        },

        /**
         * v4.21.49 — the day, the half and what is planned, with the place
         * when the member picked a room. Until now this ended in a sampled
         * free/busy verdict (`10:00–11:00: unknown`); the server stopped
         * sending that sample in 4.13.64 (DESIGN §2.230), so it only ever
         * said *unknown*.
         */
        pillTitle(slot, half) {
            const status = this.slotText(slot)
            if (this.day === 'today') {
                return half === 'morning'
                    // TRANSLATORS: tooltip on a member's morning workplace pill; {label} is the workplace, e.g. Office
                    ? t('teamhub', 'This morning: {label}', { label: status })
                    // TRANSLATORS: tooltip on a member's afternoon workplace pill; {label} is the workplace, e.g. Office
                    : t('teamhub', 'This afternoon: {label}', { label: status })
            }
            return half === 'morning'
                ? t('teamhub', 'Tomorrow morning: {label}', { label: status })
                : t('teamhub', 'Tomorrow afternoon: {label}', { label: status })
        },

        /** The workplace, with its place when there is one (as the People tab writes it). */
        slotText(slot) {
            if (!slot) return t('teamhub', 'Not working')
            const label = slot.label || ''
            const place = placeParts(slot.place).join(', ')
            if (!place || !label) return label
            return t('teamhub', '{workplace} ({place})', { workplace: label, place })
        },
    },
}
</script>

<style scoped>
.th-presence-row {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 8px 12px;
    border-bottom: 1px solid var(--color-border);
    min-width: 0;
}
.th-presence-row:last-child { border-bottom: none; }
.th-presence-row:hover { background: var(--color-background-hover); }

.th-presence-row__avatar-wrap {
    flex-shrink: 0;
    display: inline-flex;
}

.th-presence-row__body {
    flex: 1;
    min-width: 0;
}

.th-presence-row__name {
    font-size: var(--th-font-meta);
    font-weight: 500;
    color: var(--color-main-text);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.th-presence-row__pills {
    display: flex;
    align-items: center;
    gap: 4px;
    flex-shrink: 0;
}

.th-presence-row__pill {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 56px;
    height: 24px;
    padding: 0 8px;
    border-radius: var(--border-radius-small);
    font-size: var(--th-font-micro);
    font-weight: 600;
    line-height: 1;
    border: 1px solid transparent;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    max-width: 88px;
}

.th-presence-row__pill--empty {
    background: var(--color-background-dark);
    color: var(--color-text-maxcontrast);
    border-color: var(--color-border);
    font-weight: 500;
}
</style>
