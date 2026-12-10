<template>
    <NcAppNavigationItem
        :name="team.name"
        :active="active"
        :allow-collapse="hasSubTeams"
        :open="hasSubTeams ? expanded : undefined"
        @update:open="$emit('toggle-expanded', { teamId: team.id, expanded: $event })"
        @click="$emit('select', team.id)">
        <template #icon>
            <!-- v4.14.15 — a team another server owns reads as a globe, the
                 same glyph family PersonRow and InviteMemberModal already use
                 for a person from another instance. The row's name is the
                 team's, so the icon's whole job is to say where it lives; the
                 server's hostname rides along as the icon's own title, which
                 vue-material-design-icons renders as an SVG <title> and so
                 reaches a screen reader as well as a hover. -->
            <Earth
                v-if="isRemote"
                :size="iconNav"
                :title="remoteTitle" />
            <AccountGroup v-else :size="iconNav" />
        </template>
        <template v-if="team.unread > 0 || unclaimed > 0" #counter>
            <!-- NcCounterBubble reads its number from the `count` prop, NOT
                 from the default slot. Passing it via `{{ }}` silently sets
                 the prop to undefined → Intl.NumberFormat formats it as
                 the literal string "NaN" (root cause of the 3.81.x bug). -->
            <!-- v4.10.27 — a service team's unclaimed requests, like unread
                 messages (`/service-teams`). Outlined so it reads apart from
                 the unread bubble when a team has both; the title and the
                 hidden text say which number is which. -->
            <span class="th-nav-item__counters">
                <span
                    v-if="unclaimed > 0"
                    class="th-nav-item__unclaimed"
                    :title="n('teamhub', '{n} unclaimed request', '{n} unclaimed requests', unclaimed, { n: unclaimed })">
                    <NcCounterBubble type="outlined" :count="unclaimed" />
                    <span class="hidden-visually">{{ n('teamhub', '{n} unclaimed request', '{n} unclaimed requests', unclaimed, { n: unclaimed }) }}</span>
                </span>
                <NcCounterBubble v-if="team.unread > 0" type="highlighted" :count="team.unread" />
            </span>
        </template>
        <!-- Team actions — moved here from the Team-info widget so
             Team info can be hidden without losing Manage/Invite/
             Leave. Role-gated per team via team.level (0 = indirect,
             1 = member, 4 = moderator, 8 = admin, 9 = owner).

             v4.14.15 — on a team another server owns, four of them are
             hidden rather than left to fail (CLAUDE.md § Permissions).
             Manage team and Invite would write to TeamHub tables on *this*
             instance for a team whose own tables live on the owner's; Leave
             team deletes the circles_member row with raw SQL, which would
             leave the two servers disagreeing about who is in the team; and
             Email all members reads the local roster only, so on a team
             whose people mostly live elsewhere it would address a handful of
             them and look like the whole list.

             Copy link stays: it points at this instance's own view of the
             team, which is a real page for anybody here who is in it. So do
             the two sidebar-group actions, which are the reader's own filing
             and touch nothing on either server. -->

        <template #actions>
            <!-- v4.2.2: NcActionButton.closeAfterClick defaults
                 to FALSE in @nextcloud/vue 9, so the popover
                 would otherwise stay open after our handler
                 runs. Explicit true on all four so the menu
                 collapses as soon as the user picks an action. -->
            <NcActionButton
                v-if="(team.level || 0) >= 8 && !isRemote"
                close-after-click
                :aria-label="t('teamhub', 'Manage team')"
                @click="$emit('manage', team.id)">
                <template #icon><CogOutline :size="iconNav" /></template>
                {{ t('teamhub', 'Manage team') }}
            </NcActionButton>
            <NcActionButton
                close-after-click
                :aria-label="t('teamhub', 'Copy team link')"
                @click="$emit('copy-link', team.id)">
                <template #icon><LinkVariant :size="iconNav" /></template>
                {{ t('teamhub', 'Copy link') }}
            </NcActionButton>
            <NcActionButton
                v-if="(team.level || 0) >= 4 && !isRemote && !team.m365Managed"
                close-after-click
                :aria-label="t('teamhub', 'Invite members')"
                @click="$emit('invite', team.id)">
                <template #icon><AccountPlus :size="iconNav" /></template>
                {{ t('teamhub', 'Invite members') }}
            </NcActionButton>
            <!-- v4.6.26 — no role gate. Writing to the people you
                 work with is not a privileged act, and the roster
                 of addresses is already member-visible in the
                 Members widget. Ungated like Copy link above,
                 rather than moderator-gated like Invite.
                 v4.20.0 — unless the team switched it off under Manage
                 team → Settings; then hidden for everyone, not left to
                 fail. Only an explicit false is off. -->
            <NcActionButton
                v-if="!isRemote && team.member_mail_enabled !== false"
                close-after-click
                :aria-label="t('teamhub', 'Email all team members')"
                @click="$emit('email-members', team.id)">
                <template #icon><EmailOutline :size="iconNav" /></template>
                {{ t('teamhub', 'Email all members') }}
            </NcActionButton>
            <NcActionButton
                v-if="(team.level || 0) >= 1 && (team.level || 0) < 9 && !isRemote"
                close-after-click
                :aria-label="t('teamhub', 'Leave team')"
                @click="$emit('leave', team.id)">
                <template #icon><LocationExit :size="iconNav" /></template>
                {{ t('teamhub', 'Leave team') }}
            </NcActionButton>

            <!-- v4.7.3 — which sidebar group this team sits in.
                 v4.7.15 — one button opening a dialog, where it used to be
                 a radio per group. The radio list read well at two or three
                 groups and turned the menu into mostly group list at ten.

                 A dropdown was tried first and does not work here:
                 NcActionInput's multiselect hard-codes `appendToBody: false`
                 on its NcSelect, so the option list is drawn inside the
                 popover and clipped by `.v-popper__inner`'s `overflow:
                 auto` — observed, not theorised. Forcing `append-to-body`
                 fixes the clipping and breaks selection instead, because a
                 teleported list is outside the popper and clicking it
                 dismisses the menu. A native <select> escapes the clip
                 (the browser draws its list as OS chrome) but needs a raw
                 <li> in the menu, and NcActions reads its children to pick
                 the menu's ARIA semantics — one non-NcAction child turns
                 the whole menu from `menu` to `unknown`.

                 So the list moves out of the popover entirely. A dialog
                 has room to grow, and the radios are the right control
                 again once they have somewhere to sit. -->
            <NcActionSeparator />
            <NcActionButton
                close-after-click
                @click="onPickGroup">
                <template #icon><FolderMoveOutline :size="iconNav" /></template>
                <!-- TRANSLATORS: opens a dialog for filing this team under one
                     of the reader's own sidebar groups; the ellipsis marks it
                     as opening a dialog rather than acting immediately -->
                {{ t('teamhub', 'Move to group…') }}
            </NcActionButton>
            <!-- Creating from here also moves the team in — a group
                 created from a team's menu and left empty would be a
                 dead end, since nothing else drops teams into one.

                 v4.7.15 — `label-outside` plus a visually hidden label.
                 The label used to render as a line of text above the
                 field, which pushed the row to two lines and threw the
                 folder icon out of line with the input: `.action-input`
                 lays out `align-items: flex-start` while the icon wrapper
                 sets `align-self: center`, so the icon centres on
                 label+field rather than on the field. `label-outside`
                 also stops NcInputField reserving space for a floating
                 label, so the field returns to its normal height and the
                 icon lands on its centre.

                 The <label> element itself stays in the DOM and is only
                 hidden visually. NcActionInput's own `aria-label` prop is
                 declared but never rendered anywhere in 9.8.0 — it is
                 inert, which is why it is gone from here — so this real
                 `for`/`id` pair is the field's only accessible name, and
                 SKILLS.md § WCAG asks for a label rather than a
                 placeholder. The default slot becomes the placeholder:
                 NcActionInput reads its text and passes it down. -->
            <NcActionInput
                class="th-nav-item__hidden-label"
                :model-value="newGroupName"
                label-outside
                :label="t('teamhub', 'New group')"
                show-trailing-button
                :trailing-button-label="t('teamhub', 'Create group')"
                @update:model-value="newGroupName = $event"
                @submit="onCreateGroup">
                <template #icon><FolderPlusOutline :size="iconNav" /></template>
                {{ t('teamhub', 'New group') }}
            </NcActionInput>

            <!-- A "Request a sub-team" action belongs here - the opening
                 action goes where the subject is, and a plain member has no
                 Manage team to put it in (`/mywork-workflows` rule 2). It
                 ships with the workflow that answers it
                 (`SubTeamRequestDefinition`), not before: an action whose
                 only outcome is "not available yet" is a dead end, and
                 CLAUDE.md asks for hidden rather than failing. The
                 `can_have_sub_teams` field it needs is already on the
                 payload. -->
        </template>

        <!-- v4.12.2 - the team's sub-teams, nested one level. `SubTeamNavItem`
             is a leaf and there is no third level: a sub-team cannot have
             sub-teams. The rows are in the default slot, so they appear only
             while the parent is expanded, and they follow the parent into
             whatever personal sidebar group it is filed under. -->
        <SubTeamNavItem
            v-for="sub in subTeams"
            :key="sub.id"
            :team="sub"
            :active="sub.id === activeTeamId"
            @select="$emit('select', $event)"
            @copy-link="$emit('copy-link', $event)"
            @invite="$emit('invite', $event)"
            @email-members="$emit('email-members', $event)"
            @leave="$emit('leave', $event)" />
    </NcAppNavigationItem>
</template>

<script>
import { NcAppNavigationItem, NcCounterBubble, NcActionButton, NcActionInput, NcActionSeparator } from '@nextcloud/vue'
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import AccountGroup from 'vue-material-design-icons/AccountGroup.vue'
import AccountPlus from 'vue-material-design-icons/AccountPlus.vue'
import CogOutline from 'vue-material-design-icons/CogOutline.vue'
import Earth from 'vue-material-design-icons/Earth.vue'
import EmailOutline from 'vue-material-design-icons/EmailOutline.vue'
import FolderMoveOutline from 'vue-material-design-icons/FolderMoveOutline.vue'
import FolderPlusOutline from 'vue-material-design-icons/FolderPlusOutline.vue'
import LinkVariant from 'vue-material-design-icons/LinkVariant.vue'
import LocationExit from 'vue-material-design-icons/LocationExit.vue'
import SubTeamNavItem from './SubTeamNavItem.vue'
import { ICON_NAV } from '../constants/uiTokens.js'

/**
 * One team row in the sidebar (v4.7.3).
 *
 * Extracted from App.vue when sidebar grouping landed: the row is now
 * rendered from two places — loose in the list, and nested inside a
 * TeamNavGroup — and a ~70-line block of role-gated actions is not something
 * to keep in two copies.
 *
 * Every action is emitted rather than handled. App.vue still owns what a
 * click means (it holds the modals, the router state and the store
 * dispatches); this component owns only what the row looks like.
 */
export default {
    name: 'TeamNavItem',

    components: {
        NcAppNavigationItem, NcCounterBubble, NcActionButton,
        NcActionInput, NcActionSeparator,
        AccountGroup, AccountPlus, CogOutline, Earth, EmailOutline, FolderMoveOutline,
        FolderPlusOutline, LinkVariant, LocationExit,
        SubTeamNavItem,
    },

    props: {
        team: {
            type: Object,
            required: true,
        },
        active: {
            type: Boolean,
            default: false,
        },
        /** Id of the group the team is in now; '' when it is loose. */
        currentGroupId: {
            type: String,
            default: '',
        },
        /**
         * v4.12.2 - the selected team, so a nested sub-team row can mark
         * itself active. Separate from `active` above, which is about *this*
         * row: a parent is not active because its child is.
         */
        activeTeamId: {
            type: String,
            default: null,
        },
        /** v4.12.2 - is this team's sub-team list showing? */
        expanded: {
            type: Boolean,
            default: false,
        },
    },

    emits: ['select', 'manage', 'copy-link', 'invite', 'email-members', 'leave', 'pick-group', 'create-group', 'toggle-expanded'],

    data() {
        return {
            newGroupName: '',
        }
    },

    computed: {
        /**
         * v4.10.27 — unclaimed requests in this team's queue, when it is a
         * service desk the viewer works; 0 otherwise. Loaded once on page
         * load (`serviceTeams/loadDesks`) and kept in step by the queue
         * widget, like the unread count beside it.
         */
        unclaimed() {
            return this.$store.getters['serviceTeams/unclaimedFor'](this.team.id)
        },

        iconNav() {
            return ICON_NAV
        },

        /**
         * v4.14.15 - is this a team another server owns? The server sets
         * `is_remote` on the sidebar row and on nothing else, so a row
         * without the field is a local team, which is every row on an
         * instance that does not federate.
         */
        isRemote() {
            return this.team.is_remote === true
        },

        /**
         * The globe's accessible name and hover text. Names the server when
         * the row carries one, which it does for every row the server built;
         * the bare sentence is the fallback for a row that somehow has the
         * flag without the hostname, so the icon is never unlabelled.
         */
        remoteTitle() {
            const instance = this.team.remote_instance || ''
            return instance
                // TRANSLATORS: {instance} is the hostname of another Nextcloud
                // server, for example dev.example.com. Shown on the globe icon
                // beside a team that lives on that server rather than this one.
                ? t('teamhub', 'Team on {instance}', { instance })
                : t('teamhub', 'Team on another server')
        },

        /**
         * v4.12.2 - the sub-teams the server nested into this row.
         *
         * Includes the `listed_only` ones a reader can see but is not in, so
         * the chevron appears for them too: being told a sub-team exists is
         * the whole point of that visibility.
         */
        subTeams() {
            return this.team.sub_teams || []
        },

        /**
         * Only a team with sub-teams gets a chevron. Without this guard every
         * team in the sidebar would grow a collapse control that opens an
         * empty list.
         */
        hasSubTeams() {
            return this.subTeams.length > 0
        },
    },

    methods: {
        t,
        n,

        /**
         * Carries the team's name as well as its id so App.vue can title the
         * dialog without looking the team up again — the same reason every
         * other action here emits rather than resolves.
         */
        onPickGroup() {
            this.$emit('pick-group', {
                teamId: this.team.id,
                teamName: this.team.name,
                groupId: this.currentGroupId,
            })
        },

        onCreateGroup() {
            const name = (this.newGroupName || '').trim()
            if (!name) {
                return
            }
            this.$emit('create-group', { name, teamId: this.team.id })
            this.newGroupName = ''
        },
    },
}
</script>

<style scoped lang="scss">
/* Hide the New-group field's label without removing it.
 *
 * `label-outside` is what stops NcInputField reserving room for a floating
 * label, which is what puts the folder icon back on the field's centre line
 * — but it is also the only condition under which NcActionInput renders the
 * outer <label for>. So the element we want gone is produced by the very
 * prop that fixes the alignment, and hiding it here is cheaper than
 * reimplementing the control.
 *
 * These are the declarations from @nextcloud/vue's own
 * `.action-input__text-label--hidden` modifier, which NcActionInput applies
 * only on a branch this one cannot reach (it is added when `labelOutside`
 * is false, and the element only exists when it is true).
 *
 * :deep() is required — the label lives inside NcActionInput's own scoped
 * template and so never carries this component's scope attribute. Same
 * reason as .th-nav-group in TeamNavGroup.vue. */
.th-nav-item__hidden-label :deep(.action-input__text-label) {
    position: absolute;
    inset-inline-start: 0;
    width: 1px;
    height: 1px;
    overflow: hidden;
    z-index: -1;
    opacity: 0;
}

/* v4.10.27 — the unclaimed and unread bubbles side by side. */
.th-nav-item__counters,
.th-nav-item__unclaimed {
    display: inline-flex;
    align-items: center;
    gap: var(--th-space-xs, 4px);
}
</style>
