<template>
    <div
        class="teamhub-home-view"
        :class="{
            'teamhub-home-view--editing': editMode,
            'teamhub-home-view--mobile': isMobile || isTablet,
            'teamhub-home-view--tablet': isTablet,
        }">

        <!-- Edit mode hint banner
             v3.100.15: the two Default-layout icon buttons now render as
             NcButton (variant="tertiary") so they inherit NC's hover /
             focus / circular sizing behaviour. The custom
             .teamhub-layout-default-btn CSS block was retired. -->
        <div v-if="editMode && !isMobile && !isTablet" class="teamhub-edit-banner">
            <ViewDashboardEdit :size="ICON_BODY" />
            <span class="teamhub-edit-banner-text">{{ t('teamhub', 'Drag widgets to rearrange. Use the resize icon in the bottom-right corner of each widget to resize.') }}</span>
            <!-- Default layout actions — always shown in edit mode so they are
                 always discoverable.

                 v4.13.34 — a menu rather than two icon buttons.

                 v4.13.35 — three entries, not five. The two that set
                 instance-wide and per-template defaults are gone from here and
                 live in Admin -> TeamHub -> Policy, with an editor of their
                 own. Justin, 2026-10-28: Nextcloud admin tasks belong in
                 Admin -> TeamHub rather than inside a team, because nothing
                 guarantees a Nextcloud administrator is a member of one. That
                 was the hole in capture-from-the-home: it needed the
                 administrator to be in a team of the very kind they were
                 configuring.

                 What stays is what belongs to somebody who is *in* the team:
                 their default for this template, and this team's layout if they administer
                 it. `closeMenuThen` closes the menu on the way out, which
                 clicking an action does not do on its own.

                 `canSetTeamDefault` is answered by the server, so the team
                 entry is hidden rather than disabled (CLAUDE.md) and the route
                 checks again anyway. -->
            <div class="teamhub-edit-banner-actions">
                <template v-if="editingTeamPreset">
                    <NcButton variant="primary" :disabled="layoutActionBusy" @click="$emit('publish-team-layout')">
                        {{ t('teamhub', 'Publish team layout') }}
                    </NcButton>
                    <NcButton variant="secondary" :disabled="layoutActionBusy" @click="$emit('cancel-team-layout')">
                        {{ t('teamhub', 'Cancel') }}
                    </NcButton>
                    <!-- Unlock retains the last published team layout, NOT the unsaved draft.
                         Only a team admin can enter this enforced-preset editor. -->
                    <NcButton
                        v-if="canSetTeamDefault && teamPreset?.mode === 'enforce'"
                        variant="tertiary"
                        :disabled="layoutActionBusy"
                        @click="$emit('unlock-team-layout')">
                        {{ t('teamhub', 'Unlock layout') }}
                    </NcButton>
                </template>
                <NcActions v-else
                    :open="layoutMenuOpen"
                    :aria-label="t('teamhub', 'Layout defaults')"
                    :title="t('teamhub', 'Layout defaults')"
                    @update:open="layoutMenuOpen = $event">
                    <template #icon>
                        <ContentSaveAll :size="ICON_BODY" />
                    </template>
                    <NcActionButton v-if="canSaveTypeDefault"
                        :title="t('teamhub', 'Use this layout for your other teams based on the same template.')"
                        @click="closeMenuThen('set-as-default')">
                        <template #icon><ContentSaveAll :size="ICON_BODY" /></template>
                        {{ t('teamhub', 'Save as my type default') }}
                    </NcActionButton>
                    <NcActionButton v-if="canSetTeamDefault" @click="closeMenuThen('set-as-team-default')">
                        <template #icon><AccountGroup :size="ICON_BODY" /></template>
                        {{ t('teamhub', 'Save as the layout for this team') }}
                    </NcActionButton>
                    <NcActionButton @click="closeMenuThen('reset-to-default')">
                        <template #icon><Restore :size="ICON_BODY" /></template>
                        {{ t('teamhub', 'Reset to template') }}
                    </NcActionButton>
                </NcActions>
            </div>
        </div>

        <!-- v4.13.34 — the team has a layout and is offering it rather than
             applying it (`suggest`). A notice and a button, in edit mode and
             out of it, because a member who has never opened edit mode is
             exactly the one who would want to take the team's arrangement.

             Dismissal is per viewer and per team and lives in localStorage:
             it is a convenience, not a decision, and nothing else needs to
             know it. A read that throws (private window, blocked site data)
             shows the notice, which is the safe way round for an offer. -->
        <NcNoteCard
            v-if="showTeamPresetOffer"
            type="info"
            class="teamhub-team-preset-note">
            <p>{{ t('teamhub', 'This team has a suggested home layout.') }}</p>
            <div class="teamhub-team-preset-note__actions">
                <NcButton variant="secondary" @click="$emit('apply-team-preset')">
                    <template #icon><ViewDashboardOutline :size="ICON_BODY" /></template>
                    {{ t('teamhub', 'Use the team layout') }}
                </NcButton>
                <NcButton variant="tertiary" @click="dismissTeamPresetOffer">
                    {{ t('teamhub', 'No thanks') }}
                </NcButton>
            </div>
        </NcNoteCard>

        <!-- v4.6.1 — vertical-compact is back ON. It was previously false, with
             TeamView.applySnap() standing in as a hand-rolled reflow. That
             reflow only ran on load and on resource change (never during a
             drag) and grouped columns by exact x equality, so a w=3 widget
             dragged from x=9 to x=8 became its own "column" and repacked to
             y=0 on top of the x=9 stack. The library's own compaction runs
             during the drag and resolves overlapping x-ranges correctly.
             applySnap has been deleted; this prop replaces it. -->
        <grid-layout
            v-if="!isMobile && !isTablet && layoutLoaded && gridLayout.length > 0"
            :layout="visibleLayout"
            :col-num="12"
            :row-height="80"
            :is-draggable="editMode"
            :is-resizable="editMode"
            :margin="[12, 12]"
            :use-css-transforms="true"
            :responsive="false"
            :vertical-compact="true"
            @update:layout="onLayoutUpdated">

            <!-- Message stream -->
            <grid-item
                v-if="showMessagesWidget && getGridItem('msgstream')"
                v-bind="getGridItem('msgstream')"
                class="teamhub-grid-item"
                :class="{ 'teamhub-grid-item--editing': editMode }">
                <div class="teamhub-widget-card teamhub-widget-card--stream">
                    <div
                        v-if="editMode"
                        class="teamhub-widget-drag-handle"
                        tabindex="0"
                        :aria-label="t('teamhub', 'Message stream') + ' — ' + t('teamhub', 'use arrow keys to move')"
                        @keydown.up.prevent="moveWidget('msgstream', 'up')"
                        @keydown.down.prevent="moveWidget('msgstream', 'down')"
                        @keydown.left.prevent="moveWidget('msgstream', 'left')"
                        @keydown.right.prevent="moveWidget('msgstream', 'right')">
                        <DragVariant :size="ICON_BODY" />
                        <span aria-hidden="true">{{ t('teamhub', 'Message stream') }}</span>
                    </div>
                    <div class="teamhub-widget-header">
                        <MessageOutline :size="ICON_LARGE" />
                        <h2 class="teamhub-widget-title">{{ t('teamhub', 'Team messages') }}</h2>
                        <!-- v4.0.0 — Post-message action moved out of the
                             stream's first row and into the widget header so
                             it matches File Center / Decisions header icons.
                             Only rendered for users who meet the team's
                             post-role minimum (canPost getter). -->
                        <NcButton
                            v-if="canPost"
                            class="teamhub-widget-header-btn"
                            :aria-label="t('teamhub', 'Post message')"
                            :title="t('teamhub', 'Post message')"
                            @click="openMessagePostForm"
                            variant="tertiary">
                            <template #icon>
                                <PlusIcon :size="ICON_BODY" aria-hidden="true" />
                            </template>
                        </NcButton>
                        <WidgetCollapseButton
                            v-if="teamPreset?.mode !== 'enforce' || editingTeamPreset"
                            :collapsed="isCollapsed('msgstream')"
                            :widget-name="t('teamhub', 'Team messages')"
                            @toggle="toggleCollapse('msgstream')" />
                    </div>
                    <MessageStream
                        ref="msgstream"
                        v-show="!isCollapsed('msgstream')"
                        :hide-header="true"
                        class="teamhub-widget-content" />
                </div>
            </grid-item>

            <!-- Team Info -->
            <grid-item
                v-if="getGridItem('widget-teaminfo')"
                v-bind="getGridItem('widget-teaminfo')"
                class="teamhub-grid-item"
                :class="{ 'teamhub-grid-item--editing': editMode }">
                <div class="teamhub-widget-card">
                    <div
                        v-if="editMode"
                        class="teamhub-widget-drag-handle"
                        tabindex="0"
                        :aria-label="t('teamhub', 'Team info') + ' — ' + t('teamhub', 'use arrow keys to move')"
                        @keydown.up.prevent="moveWidget('widget-teaminfo', 'up')"
                        @keydown.down.prevent="moveWidget('widget-teaminfo', 'down')"
                        @keydown.left.prevent="moveWidget('widget-teaminfo', 'left')"
                        @keydown.right.prevent="moveWidget('widget-teaminfo', 'right')">
                        <DragVariant :size="ICON_BODY" />
                        <span aria-hidden="true">{{ t('teamhub', 'Team info') }}</span>
                    </div>
                    <div class="teamhub-widget-header">
                        <InformationOutline :size="ICON_LARGE" />
                        <h2 class="teamhub-widget-title">{{ t('teamhub', 'Team info') }}</h2>
                        <!-- Actions (Manage team / Copy link / Invite / Leave)
                             moved to the sidebar team-item 3-dot menu so the
                             Team info widget can be hidden by the owner without
                             stranding them. -->
                        <WidgetCollapseButton
                            v-if="teamPreset?.mode !== 'enforce' || editingTeamPreset"
                            :collapsed="isCollapsed('widget-teaminfo')"
                            :widget-name="t('teamhub', 'Team info')"
                            @toggle="toggleCollapse('widget-teaminfo')" />
                    </div>

                    <!-- v4.13.1 — the resource-review, expiry and unfinished-
                         provisioning strips used to live here, between this
                         widget's header and its body. They moved to
                         TeamNotices, above the grid: this widget is hidden by
                         default since the banner carries the team's name and
                         description, and a warning that only shows while a
                         switched-off widget is on screen is not a warning
                         (DESIGN §2.185). Do not bring them back here. -->
                    <div v-show="!isCollapsed('widget-teaminfo')" class="teamhub-widget-content teamhub-widget-content--teaminfo">
                        <div class="teamhub-teaminfo-body">
                            <img
                                v-if="team.image_url"
                                :src="team.image_url"
                                :alt="team.name"
                                class="teamhub-teaminfo-logo" />
                            <p class="teamhub-team-description">{{ team.description || t('teamhub', 'No description') }}</p>
                        </div>
                        <div v-if="teamLabels.length" class="teamhub-team-labels" role="list" :aria-label="t('teamhub', 'Team type')">
                            <span
                                v-for="label in teamLabels"
                                :key="label.key"
                                :class="['teamhub-team-label', 'teamhub-team-label--' + label.tone]"
                                :title="label.tooltip"
                                role="listitem">
                                {{ label.text }}
                            </span>
                        </div>
                        <!-- v4.13.56 — was a single "Owner" row (DESIGN §2.223).
                             A team shows its team admins, and the person who
                             holds the team is simply first among them. Which
                             also fixes what the one-person row was bad at: on
                             a team with four admins it named the one member
                             nobody is expected to go to. -->
                        <div v-if="teamAdmins.length" class="teamhub-team-owner">
                            <span class="teamhub-info-label">{{ t('teamhub', 'Team admins') }}</span>
                            <div
                                v-for="admin in teamAdmins"
                                :key="admin.userId || admin.displayName"
                                class="teamhub-owner-row">
                                <NcAvatar
                                    v-if="admin.userId"
                                    :user="admin.userId"
                                    :display-name="admin.displayName"
                                    :hide-status="true"
                                    :size="24" />
                                <span class="teamhub-owner-name">{{ admin.displayName }}</span>
                            </div>
                        </div>
                    </div><!-- end teamhub-widget-content -->
                </div><!-- end teamhub-widget-card -->
            </grid-item>

            <!-- Members -->
            <grid-item
                v-if="getGridItem('widget-members')"
                v-bind="getGridItem('widget-members')"
                class="teamhub-grid-item"
                :class="{ 'teamhub-grid-item--editing': editMode }">
                <div class="teamhub-widget-card">
                    <div
                        v-if="editMode"
                        class="teamhub-widget-drag-handle"
                        tabindex="0"
                        :aria-label="t('teamhub', 'Members') + ' — ' + t('teamhub', 'use arrow keys to move')"
                        @keydown.up.prevent="moveWidget('widget-members', 'up')"
                        @keydown.down.prevent="moveWidget('widget-members', 'down')"
                        @keydown.left.prevent="moveWidget('widget-members', 'left')"
                        @keydown.right.prevent="moveWidget('widget-members', 'right')">
                        <DragVariant :size="ICON_BODY" />
                        <span aria-hidden="true">{{ t('teamhub', 'Members') }}</span>
                    </div>
                    <div class="teamhub-widget-header">
                        <AccountGroup :size="ICON_LARGE" />
                        <h2 class="teamhub-widget-title">{{ t('teamhub', 'Members') }} ({{ effectiveMemberCount }})</h2>
                        <NcButton
                            v-if="canInviteMembers && !editMode"
                            class="teamhub-widget-invite-btn"
                            :aria-label="t('teamhub', 'Invite members')"
                            :title="t('teamhub', 'Invite members')"
                            @click.stop="$emit('invite')"
                            variant="tertiary">
                            <template #icon>
                                <AccountPlus :size="ICON_BODY" />
                            </template>
                        </NcButton>
                        <WidgetCollapseButton
                            v-if="teamPreset?.mode !== 'enforce' || editingTeamPreset"
                            :collapsed="isCollapsed('widget-members')"
                            :widget-name="t('teamhub', 'Members')"
                            @toggle="toggleCollapse('widget-members')" />
                    </div>
                    <div v-show="!isCollapsed('widget-members')" class="teamhub-widget-content teamhub-widget-content--notoppad">
                        <MembersWidget @view-presence-calendar="$emit('set-view', 'presence')" />
                    </div>
                </div>
            </grid-item>

            <!-- Department birthdays; visibility and coordinates are governed
                 by the central active-widget set, like every other card. -->
            <grid-item
                v-if="getGridItem('widget-birthdays')"
                v-bind="getGridItem('widget-birthdays')"
                class="teamhub-grid-item"
                :class="{ 'teamhub-grid-item--editing': editMode }">
                <div class="teamhub-widget-card">
                    <div v-if="editMode" class="teamhub-widget-drag-handle" tabindex="0"
                        :aria-label="t('teamhub', 'Birthdays') + ' — ' + t('teamhub', 'use arrow keys to move')"
                        @keydown.up.prevent="moveWidget('widget-birthdays', 'up')"
                        @keydown.down.prevent="moveWidget('widget-birthdays', 'down')"
                        @keydown.left.prevent="moveWidget('widget-birthdays', 'left')"
                        @keydown.right.prevent="moveWidget('widget-birthdays', 'right')">
                        <DragVariant :size="ICON_BODY" /><span aria-hidden="true">{{ t('teamhub', 'Birthdays') }}</span>
                    </div>
                    <div class="teamhub-widget-header">
                        <CakeVariant :size="ICON_LARGE" />
                        <h2 class="teamhub-widget-title">{{ t('teamhub', 'Birthdays') }}</h2>
                        <WidgetCollapseButton
                            v-if="teamPreset?.mode !== 'enforce' || editingTeamPreset"
                            :collapsed="isCollapsed('widget-birthdays')"
                            :widget-name="t('teamhub', 'Birthdays')"
                            @toggle="toggleCollapse('widget-birthdays')" />
                    </div>
                    <div v-show="!isCollapsed('widget-birthdays')" class="teamhub-widget-content teamhub-widget-content--notoppad">
                        <BirthdaysWidget />
                    </div>
                </div>
            </grid-item>

            <!-- Calendar widget -->
            <grid-item
                v-if="activeWidgetIds.has('widget-calendar') && getGridItem('widget-calendar')"
                v-bind="getGridItem('widget-calendar')"
                class="teamhub-grid-item"
                :class="{ 'teamhub-grid-item--editing': editMode }">
                <div class="teamhub-widget-card">
                    <div
                        v-if="editMode"
                        class="teamhub-widget-drag-handle"
                        tabindex="0"
                        :aria-label="t('teamhub', 'Upcoming events') + ' — ' + t('teamhub', 'use arrow keys to move')"
                        @keydown.up.prevent="moveWidget('widget-calendar', 'up')"
                        @keydown.down.prevent="moveWidget('widget-calendar', 'down')"
                        @keydown.left.prevent="moveWidget('widget-calendar', 'left')"
                        @keydown.right.prevent="moveWidget('widget-calendar', 'right')">
                        <DragVariant :size="ICON_BODY" />
                        <span aria-hidden="true">{{ t('teamhub', 'Upcoming events') }}</span>
                    </div>
                    <div class="teamhub-widget-header">
                        <Calendar :size="ICON_LARGE" />
                        <h2 class="teamhub-widget-title">{{ t('teamhub', 'Upcoming events') }}</h2>
                        <!-- v4.22.19 — a team another server owns: these write to the
                             owner's calendar; the person's copy is edited in Calendar. -->
                        <NcActions v-if="!resources.remote" class="teamhub-widget-actions">
                            <NcActionButton close-after-click @click="$emit('add-event')">
                                <template #icon><CalendarPlus :size="ICON_BODY" /></template>
                                {{ t('teamhub', 'Add event') }}
                            </NcActionButton>
                            <!-- v4.20.12 — Add meeting is licensed; hidden, not disabled. -->
                            <NcActionButton close-after-click v-if="licensed" @click="$emit('add-meeting')">
                                <template #icon><AccountGroup :size="ICON_BODY" /></template>
                                {{ t('teamhub', 'Add meeting') }}
                            </NcActionButton>
                            <!-- v4.20.8 — licensed; hidden, not disabled, when unlicensed. -->
                            <NcActionButton close-after-click v-if="licensed" @click="$emit('free-room-now')">
                                <template #icon><DoorOpen :size="ICON_BODY" /></template>
                                {{ t('teamhub', 'Free room now') }}
                            </NcActionButton>
                        </NcActions>
                        <WidgetCollapseButton
                            v-if="teamPreset?.mode !== 'enforce' || editingTeamPreset"
                            :collapsed="isCollapsed('widget-calendar')"
                            :widget-name="t('teamhub', 'Upcoming events')"
                            @toggle="toggleCollapse('widget-calendar')" />
                    </div>
                    <div v-show="!isCollapsed('widget-calendar')" class="teamhub-widget-content">
                        <CalendarWidget ref="calendarWidget" />
                    </div>
                </div>
            </grid-item>

            <!-- Upcoming Tasks widget (Deck cards + NC Tasks VTODOs) -->
            <grid-item
                v-if="showTasksWidget && getGridItem('widget-deck')"
                v-bind="getGridItem('widget-deck')"
                class="teamhub-grid-item"
                :class="{ 'teamhub-grid-item--editing': editMode }">
                <div class="teamhub-widget-card">
                    <div
                        v-if="editMode"
                        class="teamhub-widget-drag-handle"
                        tabindex="0"
                        :aria-label="t('teamhub', 'Upcoming tasks') + ' — ' + t('teamhub', 'use arrow keys to move')"
                        @keydown.up.prevent="moveWidget('widget-deck', 'up')"
                        @keydown.down.prevent="moveWidget('widget-deck', 'down')"
                        @keydown.left.prevent="moveWidget('widget-deck', 'left')"
                        @keydown.right.prevent="moveWidget('widget-deck', 'right')">
                        <DragVariant :size="ICON_BODY" />
                        <span aria-hidden="true">{{ t('teamhub', 'Upcoming tasks') }}</span>
                    </div>
                    <div class="teamhub-widget-header">
                        <CardText :size="ICON_LARGE" />
                        <h2 class="teamhub-widget-title">{{ t('teamhub', 'Upcoming tasks') }}</h2>
                        <NcActions class="teamhub-widget-actions">
                            <!-- v4.22.19: not for boards another server shared; the quick-add
                                 form writes through Deck's REST route, which answers only for
                                 boards kept here. New cards go in Deck itself. -->
                            <NcActionButton close-after-click v-if="resources.deck && resources.deck.length > 0 && !resources.remote" @click="$emit('add-deck-task')">
                                <template #icon><CheckboxMarkedOutline :size="ICON_BODY" /></template>
                                {{ t('teamhub', 'Create Deck task') }}
                            </NcActionButton>
                            <NcActionButton close-after-click v-if="resources.tasks && resources.calendar && resources.calendar.length > 0" @click="$emit('add-personal-task')">
                                <template #icon><ClipboardPlusOutline :size="ICON_BODY" /></template>
                                {{ t('teamhub', 'Create personal task') }}
                            </NcActionButton>
                            <!-- v4.9.15 — only when OpenProject grants "add work
                                 packages" to this viewer (hidden, not disabled). -->
                            <NcActionButton close-after-click v-if="openProjectWorkActions.canCreate" @click="$emit('add-openproject-work-package')">
                                <template #icon><BriefcaseOutline :size="ICON_BODY" /></template>
                                {{ t('teamhub', 'Create work package') }}
                            </NcActionButton>
                        </NcActions>
                        <WidgetCollapseButton
                            v-if="teamPreset?.mode !== 'enforce' || editingTeamPreset"
                            :collapsed="isCollapsed('widget-deck')"
                            :widget-name="t('teamhub', 'Upcoming tasks')"
                            @toggle="toggleCollapse('widget-deck')" />
                    </div>
                    <div v-show="!isCollapsed('widget-deck')" class="teamhub-widget-content">
                        <DeckWidget ref="deckWidget" @openproject-actions="openProjectWorkActions = $event"
                            @edit-openproject-work-package="$emit('edit-openproject-work-package', $event)" />
                    </div>
                </div>
            </grid-item>

            <!-- Activity widget -->
            <grid-item
                v-if="getGridItem('widget-activity')"
                v-bind="getGridItem('widget-activity')"
                class="teamhub-grid-item"
                :class="{ 'teamhub-grid-item--editing': editMode }">
                <div class="teamhub-widget-card">
                    <div
                        v-if="editMode"
                        class="teamhub-widget-drag-handle"
                        tabindex="0"
                        :aria-label="t('teamhub', 'Team activity') + ' — ' + t('teamhub', 'use arrow keys to move')"
                        @keydown.up.prevent="moveWidget('widget-activity', 'up')"
                        @keydown.down.prevent="moveWidget('widget-activity', 'down')"
                        @keydown.left.prevent="moveWidget('widget-activity', 'left')"
                        @keydown.right.prevent="moveWidget('widget-activity', 'right')">
                        <DragVariant :size="ICON_BODY" />
                        <span aria-hidden="true">{{ t('teamhub', 'Team activity') }}</span>
                    </div>
                    <div class="teamhub-widget-header">
                        <ClockOutline :size="ICON_LARGE" />
                        <h2 class="teamhub-widget-title">{{ t('teamhub', 'Team activity') }}</h2>
                        <WidgetCollapseButton
                            v-if="teamPreset?.mode !== 'enforce' || editingTeamPreset"
                            :collapsed="isCollapsed('widget-activity')"
                            :widget-name="t('teamhub', 'Team activity')"
                            @toggle="toggleCollapse('widget-activity')" />
                    </div>
                    <div v-show="!isCollapsed('widget-activity')" class="teamhub-widget-content">
                        <ActivityWidget @show-more="$emit('set-view', 'activity')" />
                    </div>
                </div>
            </grid-item>

            <!-- Pages widget (v4.3.7) — unified surface for Intranet
                 (Intravox) + Wiki (Collectives). Renders whichever
                 section(s) are enabled and have content. Grid gate
                 activates when EITHER provider is on for the team. -->
            <grid-item
                v-if="(resources.intravox || collectivesConfig?.collectives_enabled) && getGridItem('widget-pages')"
                v-bind="getGridItem('widget-pages')"
                class="teamhub-grid-item"
                :class="{ 'teamhub-grid-item--editing': editMode }">
                <div class="teamhub-widget-card">
                    <div
                        v-if="editMode"
                        class="teamhub-widget-drag-handle"
                        tabindex="0"
                        :aria-label="t('teamhub', 'Pages') + ' — ' + t('teamhub', 'use arrow keys to move')"
                        @keydown.up.prevent="moveWidget('widget-pages', 'up')"
                        @keydown.down.prevent="moveWidget('widget-pages', 'down')"
                        @keydown.left.prevent="moveWidget('widget-pages', 'left')"
                        @keydown.right.prevent="moveWidget('widget-pages', 'right')">
                        <DragVariant :size="ICON_BODY" />
                        <span aria-hidden="true">{{ t('teamhub', 'Pages') }}</span>
                    </div>
                    <div class="teamhub-widget-header">
                        <FileDocumentOutline :size="ICON_LARGE" />
                        <h2 class="teamhub-widget-title">{{ t('teamhub', 'Pages') }}</h2>
                        <!-- Actions menu (v4.3.9). Intranet actions
                             (Create/Delete page) show when the Intranet
                             team-app is on; the Wiki create action shows
                             when the Wiki team-app is on. Both are
                             visible when both are on. Wiki management
                             beyond create still belongs in Collectives'
                             own UI — one click on a page link opens the
                             full editor there. -->
                        <!-- v4.13.62 — the two Intranet actions are a team
                             admin's, which is the gate their endpoints have
                             always had (`createIntravoxPage`,
                             `deleteIntravoxPage`, and now
                             `createIntravoxSubPage`). They were shown to
                             moderators and refused, which is the thing
                             CLAUDE.md's "hidden, not disabled, not left to
                             fail" rule exists to stop; Justin chose the admin
                             gate for the sub-page too (2026-10-31).

                             Per button, not on the menu: *Create Collectives
                             page* beside them is a moderator's and keeps its
                             own gate. The menu's own condition is the OR of
                             what is inside it, so a moderator on a team with
                             only the Intranet module gets no empty menu. An
                             admin is a moderator (level 8 ≥ 4), so the
                             Collectives entry needs no second check. -->
                        <NcActions v-if="!editMode && ((isTeamAdmin && resources.intravox) || (isTeamModerator && collectivesConfig?.collectives_enabled))" class="teamhub-widget-actions">
                            <NcActionButton close-after-click v-if="isTeamAdmin && resources.intravox" @click="$emit('create-page')">
                                <template #icon><FilePlus :size="ICON_BODY" /></template>
                                {{ t('teamhub', 'Create Intranet page') }}
                            </NcActionButton>
                            <NcActionButton close-after-click
                                v-if="isTeamAdmin && resources.intravox"
                                :disabled="!pagesData.teamPage"
                                @click="$emit('delete-page')">
                                <template #icon><TrashCan :size="ICON_BODY" /></template>
                                {{ t('teamhub', 'Delete Intranet page') }}
                            </NcActionButton>
                            <NcActionButton close-after-click v-if="collectivesConfig?.collectives_enabled" @click="$emit('create-wiki-page')">
                                <template #icon><FilePlus :size="ICON_BODY" /></template>
                                {{ t('teamhub', 'Create Collectives page') }}
                            </NcActionButton>
                        </NcActions>
                        <WidgetCollapseButton
                            v-if="teamPreset?.mode !== 'enforce' || editingTeamPreset"
                            :collapsed="isCollapsed('widget-pages')"
                            :widget-name="t('teamhub', 'Pages')"
                            @toggle="toggleCollapse('widget-pages')" />
                    </div>
                    <div v-show="!isCollapsed('widget-pages')" class="teamhub-widget-content">
                        <IntravoxWidget
                            ref="intravoxWidget"
                            :can-act="isTeamModerator"
                            @pages-loaded="$emit('pages-loaded', $event)"
                            @collective-loaded="$emit('collective-loaded', $event)" />
                    </div>
                </div>
            </grid-item>

            <!-- Files Center widget — Favourite / Recent / Shared in one tabbed widget -->
            <grid-item
                v-if="activeWidgetIds.has('widget-files-center') && getGridItem('widget-files-center')"
                v-bind="getGridItem('widget-files-center')"
                class="teamhub-grid-item"
                :class="{ 'teamhub-grid-item--editing': editMode }">
                <div class="teamhub-widget-card">
                    <div
                        v-if="editMode"
                        class="teamhub-widget-drag-handle"
                        tabindex="0"
                        :aria-label="t('teamhub', 'Files') + ' — ' + t('teamhub', 'use arrow keys to move')"
                        @keydown.up.prevent="moveWidget('widget-files-center', 'up')"
                        @keydown.down.prevent="moveWidget('widget-files-center', 'down')"
                        @keydown.left.prevent="moveWidget('widget-files-center', 'left')"
                        @keydown.right.prevent="moveWidget('widget-files-center', 'right')">
                        <DragVariant :size="ICON_BODY" />
                        <span aria-hidden="true">{{ t('teamhub', 'Files') }}</span>
                    </div>
                    <div class="teamhub-widget-header">
                        <Folder :size="ICON_LARGE" />
                        <h2 class="teamhub-widget-title">{{ t('teamhub', 'File center') }}</h2>
                        <!-- v4.6.25 — was an <a target="_blank"> to /apps/files,
                             which left TeamHub for a new browser tab. Every
                             other file affordance in this app opens in the
                             Files tab; this one did not, and the + read as
                             "create a file somewhere else". Raw <button> per
                             SKILLS' widget-header carve-out, matching the
                             Decisions header button directly below. -->
                        <NcButton
                            v-if="resources.files && resources.files.path"
                            class="teamhub-widget-header-btn"
                            :aria-label="t('teamhub', 'Open team folder in Files')"
                            @click="openTeamFolder"
                            variant="tertiary">
                            <template #icon>
                                <PlusIcon :size="ICON_BODY" aria-hidden="true" />
                            </template>
                        </NcButton>
                        <WidgetCollapseButton
                            v-if="teamPreset?.mode !== 'enforce' || editingTeamPreset"
                            :collapsed="isCollapsed('widget-files-center')"
                            :widget-name="t('teamhub', 'File center')"
                            @toggle="toggleCollapse('widget-files-center')" />
                    </div>
                    <div v-show="!isCollapsed('widget-files-center')" class="teamhub-widget-content teamhub-widget-content--notoppad">
                        <FilesWidget />
                    </div>
                </div>
            </grid-item>

            <!-- Decisions widget — gated on module + team-level enable flag -->
            <grid-item
                v-if="showDecisionsWidget && getGridItem('widget-decisions')"
                v-bind="getGridItem('widget-decisions')"
                class="teamhub-grid-item"
                :class="{ 'teamhub-grid-item--editing': editMode }">
                <div class="teamhub-widget-card">
                    <div
                        v-if="editMode"
                        class="teamhub-widget-drag-handle"
                        tabindex="0"
                        :aria-label="t('teamhub', 'Decisions') + ' — ' + t('teamhub', 'use arrow keys to move')"
                        @keydown.up.prevent="moveWidget('widget-decisions', 'up')"
                        @keydown.down.prevent="moveWidget('widget-decisions', 'down')"
                        @keydown.left.prevent="moveWidget('widget-decisions', 'left')"
                        @keydown.right.prevent="moveWidget('widget-decisions', 'right')">
                        <DragVariant :size="ICON_BODY" />
                        <span aria-hidden="true">{{ t('teamhub', 'Decisions') }}</span>
                    </div>
                    <div class="teamhub-widget-header">
                        <GavelIcon :size="ICON_LARGE" />
                        <h2 class="teamhub-widget-title">{{ t('teamhub', 'Decisions') }}</h2>
                        <NcButton
                            class="teamhub-widget-header-btn"
                            :aria-label="t('teamhub', 'Propose new decision')"
                            @click="$emit('propose-decision')"
                            variant="tertiary">
                            <template #icon>
                                <PlusIcon :size="ICON_BODY" aria-hidden="true" />
                            </template>
                        </NcButton>
                        <WidgetCollapseButton
                            v-if="teamPreset?.mode !== 'enforce' || editingTeamPreset"
                            :collapsed="isCollapsed('widget-decisions')"
                            :widget-name="t('teamhub', 'Decisions')"
                            @toggle="toggleCollapse('widget-decisions')" />
                    </div>
                    <div v-show="!isCollapsed('widget-decisions')" class="teamhub-widget-content teamhub-widget-content--notoppad">
                        <DecisionsWidget />
                    </div>
                </div>
            </grid-item>

            <!-- Project Health widget (v3.97.0, Track E Session 6) — gated on
                 Advanced-project + Execution phase + both Budget and Time
                 tab visibility. Payload gated server-side too. -->
            <grid-item
                v-if="showProjectHealthWidget && getGridItem('widget-project-health')"
                v-bind="getGridItem('widget-project-health')"
                class="teamhub-grid-item"
                :class="{ 'teamhub-grid-item--editing': editMode }">
                <div class="teamhub-widget-card">
                    <div
                        v-if="editMode"
                        class="teamhub-widget-drag-handle"
                        tabindex="0"
                        :aria-label="t('teamhub', 'Project health') + ' — ' + t('teamhub', 'use arrow keys to move')"
                        @keydown.up.prevent="moveWidget('widget-project-health', 'up')"
                        @keydown.down.prevent="moveWidget('widget-project-health', 'down')"
                        @keydown.left.prevent="moveWidget('widget-project-health', 'left')"
                        @keydown.right.prevent="moveWidget('widget-project-health', 'right')">
                        <DragVariant :size="ICON_BODY" />
                        <span aria-hidden="true">{{ t('teamhub', 'Project health') }}</span>
                    </div>
                    <div class="teamhub-widget-header">
                        <ViewDashboard :size="ICON_LARGE" />
                        <h2 class="teamhub-widget-title">{{ t('teamhub', 'Project health') }}</h2>
                        <WidgetCollapseButton
                            v-if="teamPreset?.mode !== 'enforce' || editingTeamPreset"
                            :collapsed="isCollapsed('widget-project-health')"
                            :widget-name="t('teamhub', 'Project health')"
                            @toggle="toggleCollapse('widget-project-health')" />
                    </div>
                    <div v-show="!isCollapsed('widget-project-health')" class="teamhub-widget-content teamhub-widget-content--notoppad">
                        <ProjectHealthWidget @open-tab="$emit('set-view', $event)" />
                    </div>
                </div>
            </grid-item>

            <!-- Project info (v4.9.3, Phase 1; renamed and given its action
                 menu in v4.9.5) — gated on the team's OpenProject link
                 (src/lib/activeWidgets.js). Data is fetched by the widget
                 itself, as the viewer; it reports the links OpenProject
                 granted through `actions`, and the header menu shows exactly
                 those. Every link leaves TeamHub for OpenProject in a new tab
                 (OpenProject refuses to be framed) and says so. -->
            <grid-item
                v-if="showOpenProjectWidgets && getGridItem('widget-openproject')"
                v-bind="getGridItem('widget-openproject')"
                class="teamhub-grid-item"
                :class="{ 'teamhub-grid-item--editing': editMode }">
                <div class="teamhub-widget-card">
                    <div
                        v-if="editMode"
                        class="teamhub-widget-drag-handle"
                        tabindex="0"
                        :aria-label="t('teamhub', 'Project info') + ' — ' + t('teamhub', 'use arrow keys to move')"
                        @keydown.up.prevent="moveWidget('widget-openproject', 'up')"
                        @keydown.down.prevent="moveWidget('widget-openproject', 'down')"
                        @keydown.left.prevent="moveWidget('widget-openproject', 'left')"
                        @keydown.right.prevent="moveWidget('widget-openproject', 'right')">
                        <DragVariant :size="ICON_BODY" />
                        <span aria-hidden="true">{{ t('teamhub', 'Project info') }}</span>
                    </div>
                    <div class="teamhub-widget-header">
                        <BriefcaseOutline :size="ICON_LARGE" />
                        <h2 class="teamhub-widget-title">{{ t('teamhub', 'Project info') }}</h2>
                        <NcActions class="teamhub-widget-actions">
                            <NcActionLink
                                v-if="openProjectActions.projectUrl"
                                :href="openProjectActions.projectUrl"
                                target="_blank"
                                rel="noopener noreferrer"
                                :title="t('teamhub', 'Opens in OpenProject')">
                                <template #icon><OpenInNew :size="ICON_BODY" /></template>
                                {{ t('teamhub', 'Open project') }}
                            </NcActionLink>
                            <NcActionLink
                                v-if="openProjectActions.workPackagesUrl"
                                :href="openProjectActions.workPackagesUrl"
                                target="_blank"
                                rel="noopener noreferrer"
                                :title="t('teamhub', 'Opens in OpenProject')">
                                <template #icon><FormatListChecks :size="ICON_BODY" /></template>
                                {{ t('teamhub', 'Work packages') }}
                            </NcActionLink>
                            <NcActionLink
                                v-if="openProjectActions.newWorkPackageUrl"
                                :href="openProjectActions.newWorkPackageUrl"
                                target="_blank"
                                rel="noopener noreferrer"
                                :title="t('teamhub', 'Opens in OpenProject')">
                                <template #icon><PlusBoxOutline :size="ICON_BODY" /></template>
                                {{ t('teamhub', 'New work package') }}
                            </NcActionLink>
                            <NcActionLink
                                v-if="openProjectActions.filesUrl"
                                :href="openProjectActions.filesUrl"
                                target="_blank"
                                rel="noopener noreferrer"
                                :title="t('teamhub', 'Opens in OpenProject')">
                                <template #icon><FolderOutline :size="ICON_BODY" /></template>
                                {{ t('teamhub', 'Project files') }}
                            </NcActionLink>
                            <NcActionButton close-after-click @click="refreshOpenProject">
                                <template #icon><Refresh :size="ICON_BODY" /></template>
                                {{ t('teamhub', 'Refresh project data') }}
                            </NcActionButton>
                        </NcActions>
                        <WidgetCollapseButton
                            v-if="teamPreset?.mode !== 'enforce' || editingTeamPreset"
                            :collapsed="isCollapsed('widget-openproject')"
                            :widget-name="t('teamhub', 'Project info')"
                            @toggle="toggleCollapse('widget-openproject')" />
                    </div>
                    <div v-show="!isCollapsed('widget-openproject')" class="teamhub-widget-content teamhub-widget-content--notoppad">
                        <OpenProjectOverviewWidget ref="openProjectWidget" @actions="openProjectActions = $event" />
                    </div>
                </div>
            </grid-item>

            <!-- v4.10.27 — the service team's queue and statistics
                 (`/service-teams`). Gated on serviceDeskConfig.isDesk
                 (src/lib/activeWidgets.js): a desk the viewer works. The
                 raw <button> in the tablet header below is the documented
                 tablet-collapse-row carve-out, like its siblings. -->
            <grid-item
                v-if="showServiceDeskWidgets && getGridItem('widget-service-queue')"
                v-bind="getGridItem('widget-service-queue')"
                class="teamhub-grid-item"
                :class="{ 'teamhub-grid-item--editing': editMode }">
                <div class="teamhub-widget-card">
                    <div
                        v-if="editMode"
                        class="teamhub-widget-drag-handle"
                        tabindex="0"
                        :aria-label="t('teamhub', 'Service requests') + ' — ' + t('teamhub', 'use arrow keys to move')"
                        @keydown.up.prevent="moveWidget('widget-service-queue', 'up')"
                        @keydown.down.prevent="moveWidget('widget-service-queue', 'down')"
                        @keydown.left.prevent="moveWidget('widget-service-queue', 'left')"
                        @keydown.right.prevent="moveWidget('widget-service-queue', 'right')">
                        <DragVariant :size="ICON_BODY" />
                        <span aria-hidden="true">{{ t('teamhub', 'Service requests') }}</span>
                    </div>
                    <div class="teamhub-widget-header">
                        <LifebuoyIcon :size="ICON_LARGE" />
                        <h2 class="teamhub-widget-title">{{ t('teamhub', 'Service requests') }}</h2>
                        <WidgetCollapseButton
                            v-if="teamPreset?.mode !== 'enforce' || editingTeamPreset"
                            :collapsed="isCollapsed('widget-service-queue')"
                            :widget-name="t('teamhub', 'Service requests')"
                            @toggle="toggleCollapse('widget-service-queue')" />
                    </div>
                    <div v-show="!isCollapsed('widget-service-queue')" class="teamhub-widget-content teamhub-widget-content--notoppad">
                        <ServiceQueueWidget />
                    </div>
                </div>
            </grid-item>

            <grid-item
                v-if="showServiceDeskWidgets && getGridItem('widget-service-stats')"
                v-bind="getGridItem('widget-service-stats')"
                class="teamhub-grid-item"
                :class="{ 'teamhub-grid-item--editing': editMode }">
                <div class="teamhub-widget-card">
                    <div
                        v-if="editMode"
                        class="teamhub-widget-drag-handle"
                        tabindex="0"
                        :aria-label="t('teamhub', 'Statistics') + ' — ' + t('teamhub', 'use arrow keys to move')"
                        @keydown.up.prevent="moveWidget('widget-service-stats', 'up')"
                        @keydown.down.prevent="moveWidget('widget-service-stats', 'down')"
                        @keydown.left.prevent="moveWidget('widget-service-stats', 'left')"
                        @keydown.right.prevent="moveWidget('widget-service-stats', 'right')">
                        <DragVariant :size="ICON_BODY" />
                        <span aria-hidden="true">{{ t('teamhub', 'Statistics') }}</span>
                    </div>
                    <div class="teamhub-widget-header">
                        <ChartBoxOutline :size="ICON_LARGE" />
                        <h2 class="teamhub-widget-title">{{ t('teamhub', 'Statistics') }}</h2>
                        <WidgetCollapseButton
                            v-if="teamPreset?.mode !== 'enforce' || editingTeamPreset"
                            :collapsed="isCollapsed('widget-service-stats')"
                            :widget-name="t('teamhub', 'Statistics')"
                            @toggle="toggleCollapse('widget-service-stats')" />
                    </div>
                    <div v-show="!isCollapsed('widget-service-stats')" class="teamhub-widget-content teamhub-widget-content--notoppad">
                        <ServiceStatsWidget />
                    </div>
                </div>
            </grid-item>

            <!-- v4.10.50 — teams made outside TeamHub, on the team that holds
                 the adoption service (the grid Admin → TeamHub also shows). -->
            <grid-item
                v-if="showAdoptionWidget && getGridItem('widget-team-adoption')"
                v-bind="getGridItem('widget-team-adoption')"
                class="teamhub-grid-item"
                :class="{ 'teamhub-grid-item--editing': editMode }">
                <div class="teamhub-widget-card">
                    <div
                        v-if="editMode"
                        class="teamhub-widget-drag-handle"
                        tabindex="0"
                        :aria-label="t('teamhub', 'Teams made outside TeamHub') + ' — ' + t('teamhub', 'use arrow keys to move')"
                        @keydown.up.prevent="moveWidget('widget-team-adoption', 'up')"
                        @keydown.down.prevent="moveWidget('widget-team-adoption', 'down')"
                        @keydown.left.prevent="moveWidget('widget-team-adoption', 'left')"
                        @keydown.right.prevent="moveWidget('widget-team-adoption', 'right')">
                        <DragVariant :size="ICON_BODY" />
                        <span aria-hidden="true">{{ t('teamhub', 'Teams made outside TeamHub') }}</span>
                    </div>
                    <div class="teamhub-widget-header">
                        <AccountMultipleCheckOutline :size="ICON_LARGE" />
                        <h2 class="teamhub-widget-title">{{ t('teamhub', 'Teams made outside TeamHub') }}</h2>
                        <WidgetCollapseButton
                            v-if="teamPreset?.mode !== 'enforce' || editingTeamPreset"
                            :collapsed="isCollapsed('widget-team-adoption')"
                            :widget-name="t('teamhub', 'Teams made outside TeamHub')"
                            @toggle="toggleCollapse('widget-team-adoption')" />
                    </div>
                    <div v-show="!isCollapsed('widget-team-adoption')" class="teamhub-widget-content">
                        <TeamAdoptionGrid compact />
                    </div>
                </div>
            </grid-item>

            <!-- v4.20.2 — the team conversation: threads, open polls, a running
                 call (TeamChatWidget). v4.20.5: named Communication, and Meet now. -->
            <grid-item
                v-if="showChatWidget && getGridItem('widget-talk')"
                v-bind="getGridItem('widget-talk')"
                class="teamhub-grid-item"
                :class="{ 'teamhub-grid-item--editing': editMode }">
                <div class="teamhub-widget-card">
                    <div
                        v-if="editMode"
                        class="teamhub-widget-drag-handle"
                        tabindex="0"
                        :aria-label="t('teamhub', 'Communication') + ' — ' + t('teamhub', 'use arrow keys to move')"
                        @keydown.up.prevent="moveWidget('widget-talk', 'up')"
                        @keydown.down.prevent="moveWidget('widget-talk', 'down')"
                        @keydown.left.prevent="moveWidget('widget-talk', 'left')"
                        @keydown.right.prevent="moveWidget('widget-talk', 'right')">
                        <DragVariant :size="ICON_BODY" />
                        <span aria-hidden="true">{{ t('teamhub', 'Communication') }}</span>
                    </div>
                    <div class="teamhub-widget-header">
                        <Chat :size="ICON_LARGE" />
                        <h2 class="teamhub-widget-title">{{ t('teamhub', 'Communication') }}</h2>
                        <NcActions class="teamhub-widget-actions">
                            <NcActionButton close-after-click v-if="chatCallAction" @click="$emit('start-call')">
                                <template #icon><Video :size="ICON_BODY" /></template>
                                <!-- TRANSLATORS: menu action that starts a video call with the team in its Talk conversation right now, or joins the one already running -->
                                {{ chatCallAction === 'join' ? t('teamhub', 'Join call') : t('teamhub', 'Meet now') }}
                            </NcActionButton>
                            <NcActionButton close-after-click @click="$emit('set-view', 'talk')">
                                <template #icon><Chat :size="ICON_BODY" /></template>
                                {{ t('teamhub', 'Open chat') }}
                            </NcActionButton>
                        </NcActions>
                        <WidgetCollapseButton
                            v-if="teamPreset?.mode !== 'enforce' || editingTeamPreset"
                            :collapsed="isCollapsed('widget-talk')"
                            :widget-name="t('teamhub', 'Communication')"
                            @toggle="toggleCollapse('widget-talk')" />
                    </div>
                    <div v-show="!isCollapsed('widget-talk')" class="teamhub-widget-content teamhub-widget-content--notoppad">
                        <TeamChatWidget ref="chatWidget" @open-talk="$emit('set-view', 'talk')" @start-call="$emit('start-call')" />
                    </div>
                </div>
            </grid-item>

            <!-- v4.20.39 — Shared with team: other apps' resources for this
                 team, from Nextcloud's Teams API (SharedWithTeamWidget). -->
            <grid-item
                v-if="showSharedWidget && getGridItem('widget-shared')"
                v-bind="getGridItem('widget-shared')"
                class="teamhub-grid-item"
                :class="{ 'teamhub-grid-item--editing': editMode }">
                <div class="teamhub-widget-card">
                    <div
                        v-if="editMode"
                        class="teamhub-widget-drag-handle"
                        tabindex="0"
                        :aria-label="t('teamhub', 'Shared with team') + ' — ' + t('teamhub', 'use arrow keys to move')"
                        @keydown.up.prevent="moveWidget('widget-shared', 'up')"
                        @keydown.down.prevent="moveWidget('widget-shared', 'down')"
                        @keydown.left.prevent="moveWidget('widget-shared', 'left')"
                        @keydown.right.prevent="moveWidget('widget-shared', 'right')">
                        <DragVariant :size="ICON_BODY" />
                        <span aria-hidden="true">{{ t('teamhub', 'Shared with team') }}</span>
                    </div>
                    <div class="teamhub-widget-header">
                        <ShareVariantOutline :size="ICON_LARGE" />
                        <h2 class="teamhub-widget-title">{{ t('teamhub', 'Shared with team') }}</h2>
                        <WidgetCollapseButton
                            v-if="teamPreset?.mode !== 'enforce' || editingTeamPreset"
                            :collapsed="isCollapsed('widget-shared')"
                            :widget-name="t('teamhub', 'Shared with team')"
                            @toggle="toggleCollapse('widget-shared')" />
                    </div>
                    <div v-show="!isCollapsed('widget-shared')" class="teamhub-widget-content teamhub-widget-content--notoppad">
                        <SharedWithTeamWidget />
                    </div>
                </div>
            </grid-item>


            <!-- Integration-package widgets (v4.13.23) — keyed by capability
                 id, so the grid position a team gives one survives the owning
                 app being disabled and re-enabled. The card itself is the same
                 IntegrationWidget as the legacy one: it reads `cap_id` and
                 talks to the package endpoints. Hidden capabilities are not in
                 this list at all, so no hidden widget's provider is called to
                 render the home view. -->
            <grid-item
                v-for="widget in packageWidgets"
                :key="'grid-cap-' + widget.cap_id"
                v-bind="getOrCreateIntegrationItem('cap-' + widget.cap_id, isCanvasWidget(widget))"
                class="teamhub-grid-item"
                :class="{ 'teamhub-grid-item--editing': editMode }">
                <div class="teamhub-widget-card">
                    <div
                        v-if="editMode"
                        class="teamhub-widget-drag-handle"
                        tabindex="0"
                        :aria-label="(widget.title || t('teamhub', 'Widget')) + ' — ' + t('teamhub', 'use arrow keys to move')"
                        @keydown.up.prevent="moveWidget('widget-int-cap-' + widget.cap_id, 'up')"
                        @keydown.down.prevent="moveWidget('widget-int-cap-' + widget.cap_id, 'down')"
                        @keydown.left.prevent="moveWidget('widget-int-cap-' + widget.cap_id, 'left')"
                        @keydown.right.prevent="moveWidget('widget-int-cap-' + widget.cap_id, 'right')">
                        <DragVariant :size="ICON_BODY" />
                        <span aria-hidden="true">{{ widget.title || t('teamhub', 'Widget') }}</span>
                    </div>
                    <div class="teamhub-widget-header">
                        <img
                            v-if="widget.app_id"
                            :src="appIconUrl(widget.app_id)"
                            :alt="widget.app_id"
                            class="teamhub-widget-app-icon"
                            @error="onAppIconError($event)" />
                        <Puzzle v-else :size="ICON_LARGE" />
                        <h2 class="teamhub-widget-title">{{ widget.title }}</h2>
                        <!-- v4.13.29 — both kinds of package widget can put
                             items here now. They come from different places
                             and behave differently, which is why the two
                             branches rather than one loop:

                             a row widget's actions arrive from its provider
                             at render time and open a TeamHub modal built
                             from `getActionForm()`;

                             a canvas widget's are declared at registration
                             and are links only — there is no channel into the
                             frame, so TeamHub can send the person to a
                             destination it knew in advance but can never act
                             on what the frame is currently showing. That
                             restriction is what makes a header menu on a
                             canvas safe; see
                             IframeWidgetCapabilityDefinition. -->
                        <NcActions
                            v-if="headerActionsFor(widget).length"
                            class="teamhub-widget-actions">
                            <template v-if="isCanvasWidget(widget)">
                                <NcActionLink
                                    v-for="action in headerActionsFor(widget)"
                                    :key="action.label"
                                    :href="action.url"
                                    target="_blank">
                                    <template #icon>
                                        <component
                                            :is="resolveWidgetActionIcon(action.icon)"
                                            :size="ICON_BODY" />
                                    </template>
                                    {{ action.label }}
                                </NcActionLink>
                            </template>
                            <template v-else>
                                <NcActionButton close-after-click
                                    v-for="action in headerActionsFor(widget)"
                                    :key="action.label"
                                    @click="triggerWidgetAction('cap-' + widget.cap_id, action)">
                                    <template #icon>
                                        <component
                                            :is="resolveWidgetActionIcon(action.icon)"
                                            :size="ICON_BODY" />
                                    </template>
                                    {{ action.label }}
                                </NcActionButton>
                            </template>
                        </NcActions>
                        <WidgetCollapseButton
                            v-if="teamPreset?.mode !== 'enforce' || editingTeamPreset"
                            :collapsed="isCollapsed('widget-int-cap-' + widget.cap_id)"
                            :widget-name="widget.title"
                            @toggle="toggleCollapse('widget-int-cap-' + widget.cap_id)" />
                    </div>
                    <div v-show="!isCollapsed('widget-int-cap-' + widget.cap_id)" class="teamhub-widget-content">
                        <!-- v4.13.24 — two kinds of card body. A `widget`
                             capability names a PHP class and gets the row list
                             back; a `widget_iframe` names a URL and draws its
                             own interior. The card around them is identical,
                             which is the whole point of the second type: a team
                             arranges, collapses, shows and hides both the same
                             way and does not have to know which is which. -->
                        <!-- v4.13.32 — `arranging` makes the frame take no
                             pointer events while the layout is being edited.
                             Without it the frame swallows the `pointermove`
                             that interact.js is listening for on the
                             document, and a drag or resize that crosses the
                             card body stops dead; the component's own
                             "pointer contract" comment has the mechanism. -->
                        <IntegrationCanvasWidget
                            v-if="isCanvasWidget(widget)"
                            :integration="widget"
                            :arranging="editMode" />
                        <IntegrationWidget
                            v-else
                            :ref="'intWidget-cap-' + widget.cap_id"
                            :integration="widget"
                            :team-id="currentTeamId"
                            @actions-loaded="onWidgetActionsLoaded" />
                    </div>
                </div>
            </grid-item>

            <!-- External integration widgets -->
            <grid-item
                v-for="widget in teamWidgets"
                :key="'grid-int-' + widget.registry_id"
                v-bind="getOrCreateIntegrationItem(widget.registry_id)"
                class="teamhub-grid-item"
                :class="{ 'teamhub-grid-item--editing': editMode }">
                <div class="teamhub-widget-card">
                    <div
                        v-if="editMode"
                        class="teamhub-widget-drag-handle"
                        tabindex="0"
                        :aria-label="(widget.title || t('teamhub', 'Widget')) + ' — ' + t('teamhub', 'use arrow keys to move')"
                        @keydown.up.prevent="moveWidget('widget-int-' + widget.registry_id, 'up')"
                        @keydown.down.prevent="moveWidget('widget-int-' + widget.registry_id, 'down')"
                        @keydown.left.prevent="moveWidget('widget-int-' + widget.registry_id, 'left')"
                        @keydown.right.prevent="moveWidget('widget-int-' + widget.registry_id, 'right')">
                        <DragVariant :size="ICON_BODY" />
                        <span aria-hidden="true">{{ widget.title || t('teamhub', 'Widget') }}</span>
                    </div>
                    <div class="teamhub-widget-header">
                        <img
                            v-if="widget.app_id"
                            :src="appIconUrl(widget.app_id)"
                            :alt="widget.app_id"
                            class="teamhub-widget-app-icon"
                            @error="onAppIconError($event)" />
                        <Puzzle v-else :size="ICON_LARGE" />
                        <h2 class="teamhub-widget-title">{{ widget.title }}</h2>
                        <NcActions
                            v-if="widgetDynamicActions[widget.registry_id] && widgetDynamicActions[widget.registry_id].length"
                            class="teamhub-widget-actions">
                            <NcActionButton close-after-click
                                v-for="action in widgetDynamicActions[widget.registry_id]"
                                :key="action.label"
                                @click="triggerWidgetAction(widget.registry_id, action)">
                                <template #icon>
                                    <component
                                        :is="resolveWidgetActionIcon(action.icon)"
                                        :size="ICON_BODY" />
                                </template>
                                {{ action.label }}
                            </NcActionButton>
                        </NcActions>
                        <WidgetCollapseButton
                            v-if="teamPreset?.mode !== 'enforce' || editingTeamPreset"
                            :collapsed="isCollapsed('widget-int-' + widget.registry_id)"
                            :widget-name="widget.title"
                            @toggle="toggleCollapse('widget-int-' + widget.registry_id)" />
                    </div>
                    <div v-show="!isCollapsed('widget-int-' + widget.registry_id)" class="teamhub-widget-content">
                        <IntegrationWidget
                            :ref="'intWidget-' + widget.registry_id"
                            :integration="widget"
                            :team-id="currentTeamId"
                            @actions-loaded="onWidgetActionsLoaded" />
                    </div>
                </div>
            </grid-item>

        </grid-layout>

        <!--
            Tablet landscape layout (≤1200px landscape).
            60/40 split: message stream left, widget column right.
            Uses the same widget data and collapse state as the desktop
            grid — the gridLayout array drives which widgets appear and in
            what order (top to bottom). Each widget is collapsible.
            Edit mode is not available (button hidden in TeamTabBar).
        -->
        <div
            v-if="isTablet && layoutLoaded"
            class="teamhub-tablet-layout">

            <!-- ── Left: message stream (60%) ───────────────────── -->
            <!-- v3.104.1 — tablet layout drops the stream column entirely
                 when Messages is disabled for the team so widgets fill the
                 space rather than leaving a blank slab. -->
            <div v-if="showMessagesWidget" class="teamhub-tablet-stream">
                <MessageStream />
            </div>

            <!-- ── Right: widget column (40%, or 100% when stream is off) ── -->
            <div class="teamhub-tablet-widgets" :class="{ 'teamhub-tablet-widgets--full': !showMessagesWidget }">

                <!-- Team info -->
                <div v-if="getGridItem('widget-teaminfo')" class="teamhub-tablet-widget">
                    <div class="teamhub-tablet-widget__header">
                        <button v-if="teamPreset?.mode !== 'enforce'" type="button" class="teamhub-tablet-widget__collapse" :aria-expanded="String(!isCollapsed('widget-teaminfo'))" @click="toggleCollapse('widget-teaminfo')">
                            <InformationOutline :size="ICON_BODY" />
                            <span>{{ t('teamhub', 'Team info') }}</span>
                            <ChevronDown :size="ICON_BODY" class="teamhub-tablet-widget__chevron" :class="{ 'teamhub-tablet-widget__chevron--collapsed': isCollapsed('widget-teaminfo') }" />
                        </button>
                        <!-- Actions moved to the sidebar team-item 3-dot menu.
                             See the desktop grid variant above for the note. -->
                    </div>
                    <div v-if="!isCollapsed('widget-teaminfo')" class="teamhub-tablet-widget__body">
                        <div class="teamhub-tablet-teaminfo">
                            <img v-if="team.image_url" :src="team.image_url" :alt="team.name" class="teamhub-tablet-teaminfo__logo" />
                            <p class="teamhub-tablet-teaminfo__description">{{ team.description || t('teamhub', 'No description') }}</p>
                        </div>
                    </div>
                </div>

                <!-- Members -->
                <div v-if="getGridItem('widget-members')" class="teamhub-tablet-widget">
                    <div class="teamhub-tablet-widget__header">
                        <button v-if="teamPreset?.mode !== 'enforce'" type="button" class="teamhub-tablet-widget__collapse" :aria-expanded="String(!isCollapsed('widget-members'))" @click="toggleCollapse('widget-members')">
                            <AccountGroup :size="ICON_BODY" />
                            <span>{{ t('teamhub', 'Members') }} ({{ effectiveMemberCount }})</span>
                            <ChevronDown :size="ICON_BODY" class="teamhub-tablet-widget__chevron" :class="{ 'teamhub-tablet-widget__chevron--collapsed': isCollapsed('widget-members') }" />
                        </button>
                        <NcButton
                            v-if="canInviteMembers"
                            class="teamhub-tablet-widget__action-icon"
                            :aria-label="t('teamhub', 'Invite members')"
                            :title="t('teamhub', 'Invite members')"
                            @click="$emit('invite')"
                            variant="tertiary">
                            <template #icon>
                                <AccountPlus :size="ICON_BODY" />
                            </template>
                        </NcButton>
                    </div>
                    <div v-if="!isCollapsed('widget-members')" class="teamhub-tablet-widget__body teamhub-tablet-widget__body--notoppad">
                        <MembersWidget @view-presence-calendar="$emit('set-view', 'presence')" />
                    </div>
                </div>

                <!-- Department birthdays -->
                <div v-if="getGridItem('widget-birthdays')" class="teamhub-tablet-widget">
                    <div class="teamhub-tablet-widget__header">
                        <button v-if="teamPreset?.mode !== 'enforce'" type="button"
                            class="teamhub-tablet-widget__collapse"
                            :aria-expanded="String(!isCollapsed('widget-birthdays'))"
                            @click="toggleCollapse('widget-birthdays')">
                            <CakeVariant :size="ICON_BODY" />
                            <span>{{ t('teamhub', 'Birthdays') }}</span>
                            <ChevronDown :size="ICON_BODY" class="teamhub-tablet-widget__chevron"
                                :class="{ 'teamhub-tablet-widget__chevron--collapsed': isCollapsed('widget-birthdays') }" />
                        </button>
                        <span v-else>{{ t('teamhub', 'Birthdays') }}</span>
                    </div>
                    <div v-if="!isCollapsed('widget-birthdays')" class="teamhub-tablet-widget__body">
                        <BirthdaysWidget />
                    </div>
                </div>

                <!-- Calendar -->
                <div v-if="getGridItem('widget-calendar') && activeWidgetIds.has('widget-calendar')" class="teamhub-tablet-widget">
                    <div class="teamhub-tablet-widget__header">
                        <button v-if="teamPreset?.mode !== 'enforce'" type="button" class="teamhub-tablet-widget__collapse" :aria-expanded="String(!isCollapsed('widget-calendar'))" @click="toggleCollapse('widget-calendar')">
                            <Calendar :size="ICON_BODY" />
                            <span>{{ t('teamhub', 'Upcoming events') }}</span>
                            <ChevronDown :size="ICON_BODY" class="teamhub-tablet-widget__chevron" :class="{ 'teamhub-tablet-widget__chevron--collapsed': isCollapsed('widget-calendar') }" />
                        </button>
                        <NcActions v-if="!resources.remote" class="teamhub-tablet-widget__actions">
                            <NcActionButton close-after-click @click="$emit('add-event')">
                                <template #icon><CalendarPlus :size="ICON_BODY" /></template>
                                {{ t('teamhub', 'Add event') }}
                            </NcActionButton>
                            <!-- v4.20.12 — Add meeting is licensed; hidden, not disabled. -->
                            <NcActionButton close-after-click v-if="licensed" @click="$emit('add-meeting')">
                                <template #icon><AccountGroup :size="ICON_BODY" /></template>
                                {{ t('teamhub', 'Add meeting') }}
                            </NcActionButton>
                            <!-- v4.20.8 — licensed; hidden, not disabled, when unlicensed. -->
                            <NcActionButton close-after-click v-if="licensed" @click="$emit('free-room-now')">
                                <template #icon><DoorOpen :size="ICON_BODY" /></template>
                                {{ t('teamhub', 'Free room now') }}
                            </NcActionButton>
                        </NcActions>
                    </div>
                    <div v-if="!isCollapsed('widget-calendar')" class="teamhub-tablet-widget__body">
                        <CalendarWidget ref="calendarWidgetTablet" />
                    </div>
                </div>

                <!-- Tasks / Deck -->
                <div v-if="getGridItem('widget-deck') && showTasksWidget" class="teamhub-tablet-widget">
                    <div class="teamhub-tablet-widget__header">
                        <button v-if="teamPreset?.mode !== 'enforce'" type="button" class="teamhub-tablet-widget__collapse" :aria-expanded="String(!isCollapsed('widget-deck'))" @click="toggleCollapse('widget-deck')">
                            <CardText :size="ICON_BODY" />
                            <span>{{ t('teamhub', 'Upcoming tasks') }}</span>
                            <ChevronDown :size="ICON_BODY" class="teamhub-tablet-widget__chevron" :class="{ 'teamhub-tablet-widget__chevron--collapsed': isCollapsed('widget-deck') }" />
                        </button>
                        <NcActions class="teamhub-tablet-widget__actions">
                            <NcActionButton close-after-click v-if="resources.deck && resources.deck.length > 0 && !resources.remote" @click="$emit('add-deck-task')">
                                <template #icon><CheckboxMarkedOutline :size="ICON_BODY" /></template>
                                {{ t('teamhub', 'Create Deck task') }}
                            </NcActionButton>
                            <NcActionButton close-after-click v-if="resources.tasks && resources.calendar && resources.calendar.length > 0" @click="$emit('add-personal-task')">
                                <template #icon><ClipboardPlusOutline :size="ICON_BODY" /></template>
                                {{ t('teamhub', 'Create personal task') }}
                            </NcActionButton>
                            <!-- v4.9.15 — only when OpenProject grants "add work
                                 packages" to this viewer (hidden, not disabled). -->
                            <NcActionButton close-after-click v-if="openProjectWorkActions.canCreate" @click="$emit('add-openproject-work-package')">
                                <template #icon><BriefcaseOutline :size="ICON_BODY" /></template>
                                {{ t('teamhub', 'Create work package') }}
                            </NcActionButton>
                        </NcActions>
                    </div>
                    <div v-if="!isCollapsed('widget-deck')" class="teamhub-tablet-widget__body">
                        <DeckWidget ref="deckWidgetTablet" @openproject-actions="openProjectWorkActions = $event"
                            @edit-openproject-work-package="$emit('edit-openproject-work-package', $event)" />
                    </div>
                </div>

                <!-- Activity — no actions -->
                <div v-if="getGridItem('widget-activity')" class="teamhub-tablet-widget">
                    <div class="teamhub-tablet-widget__header">
                        <button v-if="teamPreset?.mode !== 'enforce'" type="button" class="teamhub-tablet-widget__collapse" :aria-expanded="String(!isCollapsed('widget-activity'))" @click="toggleCollapse('widget-activity')">
                            <ClockOutline :size="ICON_BODY" />
                            <span>{{ t('teamhub', 'Team activity') }}</span>
                            <ChevronDown :size="ICON_BODY" class="teamhub-tablet-widget__chevron" :class="{ 'teamhub-tablet-widget__chevron--collapsed': isCollapsed('widget-activity') }" />
                        </button>
                    </div>
                    <div v-if="!isCollapsed('widget-activity')" class="teamhub-tablet-widget__body">
                        <ActivityWidget @show-more="$emit('set-view', 'activity')" />
                    </div>
                </div>

                <!-- Pages (Intranet + Wiki) — tablet (v4.3.7 unified) -->
                <div v-if="getGridItem('widget-pages') && (resources.intravox || collectivesConfig?.collectives_enabled)" class="teamhub-tablet-widget">
                    <div class="teamhub-tablet-widget__header">
                        <button v-if="teamPreset?.mode !== 'enforce'" type="button" class="teamhub-tablet-widget__collapse" :aria-expanded="String(!isCollapsed('widget-pages'))" @click="toggleCollapse('widget-pages')">
                            <FileDocumentOutline :size="ICON_BODY" />
                            <span>{{ t('teamhub', 'Pages') }}</span>
                            <ChevronDown :size="ICON_BODY" class="teamhub-tablet-widget__chevron" :class="{ 'teamhub-tablet-widget__chevron--collapsed': isCollapsed('widget-pages') }" />
                        </button>
                        <!-- Actions menu (v4.3.9) — same shape as desktop grid. -->
                        <!-- v4.13.62 — the admin gate, as on the desktop grid
                             above; the reasoning is there. -->
                        <NcActions v-if="(isTeamAdmin && resources.intravox) || (isTeamModerator && collectivesConfig?.collectives_enabled)" class="teamhub-tablet-widget__actions">
                            <NcActionButton close-after-click v-if="isTeamAdmin && resources.intravox" @click="$emit('create-page')">
                                <template #icon><FilePlus :size="ICON_BODY" /></template>
                                {{ t('teamhub', 'Create Intranet page') }}
                            </NcActionButton>
                            <NcActionButton close-after-click
                                v-if="isTeamAdmin && resources.intravox"
                                :disabled="!pagesData.teamPage"
                                @click="pagesData.teamPage && $emit('delete-page')">
                                <template #icon><TrashCan :size="ICON_BODY" /></template>
                                {{ t('teamhub', 'Delete Intranet page') }}
                            </NcActionButton>
                            <NcActionButton close-after-click v-if="collectivesConfig?.collectives_enabled" @click="$emit('create-wiki-page')">
                                <template #icon><FilePlus :size="ICON_BODY" /></template>
                                {{ t('teamhub', 'Create Collectives page') }}
                            </NcActionButton>
                        </NcActions>
                    </div>
                    <div v-if="!isCollapsed('widget-pages')" class="teamhub-tablet-widget__body">
                        <IntravoxWidget
                            :can-act="isTeamModerator"
                            @pages-loaded="$emit('pages-loaded', $event)"
                            @collective-loaded="$emit('collective-loaded', $event)" />
                    </div>
                </div>

                <!-- Files Center — tabbed widget -->
                <div v-if="getGridItem('widget-files-center') && activeWidgetIds.has('widget-files-center')" class="teamhub-tablet-widget">
                    <div class="teamhub-tablet-widget__header">
                        <button v-if="teamPreset?.mode !== 'enforce'" type="button" class="teamhub-tablet-widget__collapse" :aria-expanded="String(!isCollapsed('widget-files-center'))" @click="toggleCollapse('widget-files-center')">
                            <Folder :size="ICON_BODY" />
                            <span>{{ t('teamhub', 'File center') }}</span>
                            <ChevronDown :size="ICON_BODY" class="teamhub-tablet-widget__chevron" :class="{ 'teamhub-tablet-widget__chevron--collapsed': isCollapsed('widget-files-center') }" />
                        </button>
                    </div>
                    <div v-if="!isCollapsed('widget-files-center')" class="teamhub-tablet-widget__body teamhub-tablet-widget__body--notoppad">
                        <FilesWidget />
                    </div>
                </div>

                <!-- Decisions widget — tablet layout -->
                <div v-if="showDecisionsWidget && getGridItem('widget-decisions')" class="teamhub-tablet-widget">
                    <div class="teamhub-tablet-widget__header">
                        <button v-if="teamPreset?.mode !== 'enforce'" type="button" class="teamhub-tablet-widget__collapse" :aria-expanded="String(!isCollapsed('widget-decisions'))" @click="toggleCollapse('widget-decisions')">
                            <GavelIcon :size="ICON_BODY" />
                            <span>{{ t('teamhub', 'Decisions') }}</span>
                            <ChevronDown :size="ICON_BODY" class="teamhub-tablet-widget__chevron" :class="{ 'teamhub-tablet-widget__chevron--collapsed': isCollapsed('widget-decisions') }" />
                        </button>
                    </div>
                    <div v-if="!isCollapsed('widget-decisions')" class="teamhub-tablet-widget__body teamhub-tablet-widget__body--notoppad">
                        <DecisionsWidget />
                    </div>
                </div>

                <!-- v4.10.27 — service queue and statistics, tablet layout.
                     Raw <button>: the tablet collapse-row carve-out. -->
                <div v-if="showServiceDeskWidgets && getGridItem('widget-service-queue')" class="teamhub-tablet-widget">
                    <div class="teamhub-tablet-widget__header">
                        <button v-if="teamPreset?.mode !== 'enforce'" type="button" class="teamhub-tablet-widget__collapse" :aria-expanded="String(!isCollapsed('widget-service-queue'))" @click="toggleCollapse('widget-service-queue')">
                            <LifebuoyIcon :size="ICON_BODY" />
                            <span>{{ t('teamhub', 'Service requests') }}</span>
                            <ChevronDown :size="ICON_BODY" class="teamhub-tablet-widget__chevron" :class="{ 'teamhub-tablet-widget__chevron--collapsed': isCollapsed('widget-service-queue') }" />
                        </button>
                    </div>
                    <div v-if="!isCollapsed('widget-service-queue')" class="teamhub-tablet-widget__body teamhub-tablet-widget__body--notoppad">
                        <ServiceQueueWidget />
                    </div>
                </div>

                <div v-if="showServiceDeskWidgets && getGridItem('widget-service-stats')" class="teamhub-tablet-widget">
                    <div class="teamhub-tablet-widget__header">
                        <button v-if="teamPreset?.mode !== 'enforce'" type="button" class="teamhub-tablet-widget__collapse" :aria-expanded="String(!isCollapsed('widget-service-stats'))" @click="toggleCollapse('widget-service-stats')">
                            <ChartBoxOutline :size="ICON_BODY" />
                            <span>{{ t('teamhub', 'Statistics') }}</span>
                            <ChevronDown :size="ICON_BODY" class="teamhub-tablet-widget__chevron" :class="{ 'teamhub-tablet-widget__chevron--collapsed': isCollapsed('widget-service-stats') }" />
                        </button>
                    </div>
                    <div v-if="!isCollapsed('widget-service-stats')" class="teamhub-tablet-widget__body teamhub-tablet-widget__body--notoppad">
                        <ServiceStatsWidget />
                    </div>
                </div>

                <!-- v4.10.50 — teams made outside TeamHub, tablet layout. -->
                <div v-if="showAdoptionWidget && getGridItem('widget-team-adoption')" class="teamhub-tablet-widget">
                    <div class="teamhub-tablet-widget__header">
                        <!-- Raw button: tablet collapse row header (ui-standards carve-out). -->
                        <button v-if="teamPreset?.mode !== 'enforce'" type="button" class="teamhub-tablet-widget__collapse" :aria-expanded="String(!isCollapsed('widget-team-adoption'))" @click="toggleCollapse('widget-team-adoption')">
                            <AccountMultipleCheckOutline :size="ICON_BODY" />
                            <span>{{ t('teamhub', 'Teams made outside TeamHub') }}</span>
                            <ChevronDown :size="ICON_BODY" class="teamhub-tablet-widget__chevron" :class="{ 'teamhub-tablet-widget__chevron--collapsed': isCollapsed('widget-team-adoption') }" />
                        </button>
                    </div>
                    <div v-if="!isCollapsed('widget-team-adoption')" class="teamhub-tablet-widget__body">
                        <TeamAdoptionGrid compact />
                    </div>
                </div>

                <!-- v4.20.2 — the team conversation, tablet layout. -->
                <div v-if="showChatWidget && getGridItem('widget-talk')" class="teamhub-tablet-widget">
                    <div class="teamhub-tablet-widget__header">
                        <!-- Raw button: tablet collapse row header (ui-standards carve-out). -->
                        <button v-if="teamPreset?.mode !== 'enforce'" type="button" class="teamhub-tablet-widget__collapse" :aria-expanded="String(!isCollapsed('widget-talk'))" @click="toggleCollapse('widget-talk')">
                            <Chat :size="ICON_BODY" />
                            <span>{{ t('teamhub', 'Communication') }}</span>
                            <ChevronDown :size="ICON_BODY" class="teamhub-tablet-widget__chevron" :class="{ 'teamhub-tablet-widget__chevron--collapsed': isCollapsed('widget-talk') }" />
                        </button>
                        <NcActions class="teamhub-tablet-widget__actions">
                            <NcActionButton close-after-click v-if="chatCallAction" @click="$emit('start-call')">
                                <template #icon><Video :size="ICON_BODY" /></template>
                                <!-- TRANSLATORS: menu action that starts a video call with the team in its Talk conversation right now, or joins the one already running -->
                                {{ chatCallAction === 'join' ? t('teamhub', 'Join call') : t('teamhub', 'Meet now') }}
                            </NcActionButton>
                            <NcActionButton close-after-click @click="$emit('set-view', 'talk')">
                                <template #icon><Chat :size="ICON_BODY" /></template>
                                {{ t('teamhub', 'Open chat') }}
                            </NcActionButton>
                        </NcActions>
                    </div>
                    <div v-if="!isCollapsed('widget-talk')" class="teamhub-tablet-widget__body teamhub-tablet-widget__body--notoppad">
                        <TeamChatWidget ref="chatWidgetTablet" @open-talk="$emit('set-view', 'talk')" @start-call="$emit('start-call')" />
                    </div>
                </div>

                <!-- v4.20.39 — Shared with team, tablet layout. -->
                <div v-if="showSharedWidget && getGridItem('widget-shared')" class="teamhub-tablet-widget">
                    <div class="teamhub-tablet-widget__header">
                        <!-- Raw button: tablet collapse row header (ui-standards carve-out). -->
                        <button v-if="teamPreset?.mode !== 'enforce'" type="button" class="teamhub-tablet-widget__collapse" :aria-expanded="String(!isCollapsed('widget-shared'))" @click="toggleCollapse('widget-shared')">
                            <ShareVariantOutline :size="ICON_BODY" />
                            <span>{{ t('teamhub', 'Shared with team') }}</span>
                            <ChevronDown :size="ICON_BODY" class="teamhub-tablet-widget__chevron" :class="{ 'teamhub-tablet-widget__chevron--collapsed': isCollapsed('widget-shared') }" />
                        </button>
                    </div>
                    <div v-if="!isCollapsed('widget-shared')" class="teamhub-tablet-widget__body teamhub-tablet-widget__body--notoppad">
                        <SharedWithTeamWidget />
                    </div>
                </div>


                <!-- Project Health widget — tablet layout (v3.97.0) -->
                <div v-if="showProjectHealthWidget && getGridItem('widget-project-health')" class="teamhub-tablet-widget">
                    <div class="teamhub-tablet-widget__header">
                        <button v-if="teamPreset?.mode !== 'enforce'" type="button" class="teamhub-tablet-widget__collapse" :aria-expanded="String(!isCollapsed('widget-project-health'))" @click="toggleCollapse('widget-project-health')">
                            <ViewDashboard :size="ICON_BODY" />
                            <span>{{ t('teamhub', 'Project health') }}</span>
                            <ChevronDown :size="ICON_BODY" class="teamhub-tablet-widget__chevron" :class="{ 'teamhub-tablet-widget__chevron--collapsed': isCollapsed('widget-project-health') }" />
                        </button>
                    </div>
                    <div v-if="!isCollapsed('widget-project-health')" class="teamhub-tablet-widget__body teamhub-tablet-widget__body--notoppad">
                        <ProjectHealthWidget @open-tab="$emit('set-view', $event)" />
                    </div>
                </div>

                <!-- Project info — tablet layout (v4.9.3; menu v4.9.5). Same
                     links as the desktop header, from the same event. -->
                <div v-if="showOpenProjectWidgets && getGridItem('widget-openproject')" class="teamhub-tablet-widget">
                    <div class="teamhub-tablet-widget__header">
                        <button v-if="teamPreset?.mode !== 'enforce'" type="button" class="teamhub-tablet-widget__collapse" :aria-expanded="String(!isCollapsed('widget-openproject'))" @click="toggleCollapse('widget-openproject')">
                            <BriefcaseOutline :size="ICON_BODY" />
                            <span>{{ t('teamhub', 'Project info') }}</span>
                            <ChevronDown :size="ICON_BODY" class="teamhub-tablet-widget__chevron" :class="{ 'teamhub-tablet-widget__chevron--collapsed': isCollapsed('widget-openproject') }" />
                        </button>
                        <NcActions class="teamhub-tablet-widget__actions">
                            <NcActionLink
                                v-if="openProjectActions.projectUrl"
                                :href="openProjectActions.projectUrl"
                                target="_blank"
                                rel="noopener noreferrer"
                                :title="t('teamhub', 'Opens in OpenProject')">
                                <template #icon><OpenInNew :size="ICON_BODY" /></template>
                                {{ t('teamhub', 'Open project') }}
                            </NcActionLink>
                            <NcActionLink
                                v-if="openProjectActions.workPackagesUrl"
                                :href="openProjectActions.workPackagesUrl"
                                target="_blank"
                                rel="noopener noreferrer"
                                :title="t('teamhub', 'Opens in OpenProject')">
                                <template #icon><FormatListChecks :size="ICON_BODY" /></template>
                                {{ t('teamhub', 'Work packages') }}
                            </NcActionLink>
                            <NcActionLink
                                v-if="openProjectActions.newWorkPackageUrl"
                                :href="openProjectActions.newWorkPackageUrl"
                                target="_blank"
                                rel="noopener noreferrer"
                                :title="t('teamhub', 'Opens in OpenProject')">
                                <template #icon><PlusBoxOutline :size="ICON_BODY" /></template>
                                {{ t('teamhub', 'New work package') }}
                            </NcActionLink>
                            <NcActionLink
                                v-if="openProjectActions.filesUrl"
                                :href="openProjectActions.filesUrl"
                                target="_blank"
                                rel="noopener noreferrer"
                                :title="t('teamhub', 'Opens in OpenProject')">
                                <template #icon><FolderOutline :size="ICON_BODY" /></template>
                                {{ t('teamhub', 'Project files') }}
                            </NcActionLink>
                            <NcActionButton close-after-click @click="refreshOpenProject">
                                <template #icon><Refresh :size="ICON_BODY" /></template>
                                {{ t('teamhub', 'Refresh project data') }}
                            </NcActionButton>
                        </NcActions>
                    </div>
                    <div v-if="!isCollapsed('widget-openproject')" class="teamhub-tablet-widget__body teamhub-tablet-widget__body--notoppad">
                        <OpenProjectOverviewWidget ref="openProjectWidgetTablet" @actions="openProjectActions = $event" />
                    </div>
                </div>

                <!-- Integration-package widgets (v4.13.23) — no standard actions -->
                <div
                    v-for="cap in packageWidgets"
                    :key="'tablet-cap-' + cap.cap_id"
                    class="teamhub-tablet-widget">
                    <div class="teamhub-tablet-widget__header">
                        <button v-if="teamPreset?.mode !== 'enforce'" type="button" class="teamhub-tablet-widget__collapse" :aria-expanded="String(!isCollapsed('widget-int-cap-' + cap.cap_id))" @click="toggleCollapse('widget-int-cap-' + cap.cap_id)">
                            <Puzzle :size="ICON_BODY" />
                            <span>{{ cap.title || t('teamhub', 'Widget') }}</span>
                            <ChevronDown :size="ICON_BODY" class="teamhub-tablet-widget__chevron" :class="{ 'teamhub-tablet-widget__chevron--collapsed': isCollapsed('widget-int-cap-' + cap.cap_id) }" />
                        </button>
                    </div>
                    <div
                        v-if="!isCollapsed('widget-int-cap-' + cap.cap_id)"
                        class="teamhub-tablet-widget__body"
                        :class="{ 'teamhub-tablet-widget__body--frame': isCanvasWidget(cap) }">
                        <!-- v4.13.24 — same split as the desktop grid.
                             v4.13.26 — and the same split decides the body's
                             height: the frame one needs one, the row one must
                             not have one. -->
                        <IntegrationCanvasWidget
                            v-if="isCanvasWidget(cap)"
                            :integration="cap" />
                        <IntegrationWidget
                            v-else
                            :integration="cap"
                            :team-id="currentTeamId"
                            @actions-loaded="$emit('widget-actions-loaded', $event)" />
                    </div>
                </div>

                <!-- External integration widgets — no standard actions -->
                <div
                    v-for="ext in teamWidgets"
                    :key="'tablet-int-' + ext.registry_id"
                    class="teamhub-tablet-widget">
                    <div class="teamhub-tablet-widget__header">
                        <button v-if="teamPreset?.mode !== 'enforce'" type="button" class="teamhub-tablet-widget__collapse" :aria-expanded="String(!isCollapsed('widget-int-' + ext.registry_id))" @click="toggleCollapse('widget-int-' + ext.registry_id)">
                            <Puzzle :size="ICON_BODY" />
                            <span>{{ ext.title || t('teamhub', 'Widget') }}</span>
                            <ChevronDown :size="ICON_BODY" class="teamhub-tablet-widget__chevron" :class="{ 'teamhub-tablet-widget__chevron--collapsed': isCollapsed('widget-int-' + ext.registry_id) }" />
                        </button>
                    </div>
                    <div v-if="!isCollapsed('widget-int-' + ext.registry_id)" class="teamhub-tablet-widget__body">
                        <IntegrationWidget
                            :integration="ext"
                            :team-id="currentTeamId"
                            @actions-loaded="$emit('widget-actions-loaded', $event)" />
                    </div>
                </div>

            </div>
        </div>

        <!--
            Mobile single-canvas view. Active when the parent passes
            isMobile=true (viewport ≤ 768px). All event handlers below
            re-emit upward so TeamView (which owns the modals & navigation)
            handles them exactly the same way it does for the desktop grid.
        -->
        <MobileWidgetView
            v-if="isMobile && layoutLoaded"
            ref="mobileView"
            :team-labels="teamLabels"
            :team-admins="teamAdmins"
            :is-team-admin="isTeamAdmin"
            :is-team-moderator="isTeamModerator"
            :show-tasks-widget="showTasksWidget"
            :pages-data="pagesData"
            @manage-team="$emit('manage-team')"
            @copy-link="$emit('copy-link')"
            @invite="$emit('invite')"
            @leave-team="onLeaveTeamClick"
            @schedule-meeting="$emit('schedule-meeting')"
            @add-event="$emit('add-event')"
            @add-meeting="$emit('add-meeting')"
            @free-room-now="$emit('free-room-now')"
            @add-deck-task="$emit('add-deck-task')"
            @add-personal-task="$emit('add-personal-task')"
            @add-openproject-work-package="$emit('add-openproject-work-package')"
            @edit-openproject-work-package="$emit('edit-openproject-work-package', $event)"
            @create-page="$emit('create-page')"
            @delete-page="$emit('delete-page')"
            @create-wiki-page="$emit('create-wiki-page')"
            @pages-loaded="$emit('pages-loaded', $event)"
            @collective-loaded="$emit('collective-loaded', $event)"
            @set-view="$emit('set-view', $event)"
            @start-call="$emit('start-call')"
            @widget-actions-loaded="$emit('widget-actions-loaded', $event)" />

    </div>
</template>

<script>
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import { templateDisplayName } from '../constants/policy.js'
import { generateUrl } from '@nextcloud/router'
import { getCurrentUser } from '@nextcloud/auth'
import { mapState, mapGetters } from 'vuex'
import { NcAvatar, NcActions, NcActionButton, NcActionLink, NcButton, NcNoteCard } from '@nextcloud/vue'
import { GridLayout, GridItem } from 'grid-layout-plus'
import { computeActiveWidgetIds, isProjectHealthActive, isCanvasCapability } from '../lib/activeWidgets.js'
import { callAction } from '../lib/talkChat.js'
import { packVisible, samePlacement, H_ROW, H_CANVAS } from '../lib/packLayout.js'
import ServiceQueueWidget from './ServiceQueueWidget.vue'
import ServiceStatsWidget from './ServiceStatsWidget.vue'
import TeamAdoptionGrid from './admin/TeamAdoptionGrid.vue'
import TeamChatWidget from './TeamChatWidget.vue'
import Chat from 'vue-material-design-icons/Chat.vue'
import ShareVariantOutline from 'vue-material-design-icons/ShareVariantOutline.vue'
import SharedWithTeamWidget from './SharedWithTeamWidget.vue'
import Video from 'vue-material-design-icons/Video.vue'
import AccountMultipleCheckOutline from 'vue-material-design-icons/AccountMultipleCheckOutline.vue'
import LifebuoyIcon from 'vue-material-design-icons/Lifebuoy.vue'
import ChartBoxOutline from 'vue-material-design-icons/ChartBoxOutline.vue'
import { ICON_BODY, ICON_INLINE, ICON_LARGE } from '../constants/uiTokens.js'

/**
 * v4.6.1 — any saved y at or above this is a leftover parking position from
 * the removed applySnap(), not a real coordinate. Kept in sync with
 * LayoutController::PARK_Y_THRESHOLD, which unparks these on read.
 */
const PARK_Y_THRESHOLD = 1000

import MessageOutline from 'vue-material-design-icons/MessageOutline.vue'
import Folder from 'vue-material-design-icons/Folder.vue'
import Calendar from 'vue-material-design-icons/Calendar.vue'
import CalendarPlus from 'vue-material-design-icons/CalendarPlus.vue'
import CardText from 'vue-material-design-icons/CardText.vue'
import CheckboxMarkedOutline from 'vue-material-design-icons/CheckboxMarkedOutline.vue'
import InformationOutline from 'vue-material-design-icons/InformationOutline.vue'
import AccountGroup from 'vue-material-design-icons/AccountGroup.vue'
import DoorOpen from 'vue-material-design-icons/DoorOpen.vue'
import CakeVariant from 'vue-material-design-icons/CakeVariant.vue'
import BirthdaysWidget from './BirthdaysWidget.vue'
import ClockOutline from 'vue-material-design-icons/ClockOutline.vue'
import FileDocumentOutline from 'vue-material-design-icons/FileDocumentOutline.vue'
import ContentCopy from 'vue-material-design-icons/ContentCopy.vue'
import AccountPlus from 'vue-material-design-icons/AccountPlus.vue'
import PlusIcon    from 'vue-material-design-icons/Plus.vue'

// Canonical Circles config bit values — see src/constants/circlesConfig.js
import {
    CFG_VISIBLE,
    CFG_OPEN,
    CFG_INVITE,
    CFG_REQUEST,
    CFG_PROTECTED,
} from '../constants/circlesConfig.js'
import Cog from 'vue-material-design-icons/Cog.vue'
import Puzzle from 'vue-material-design-icons/Puzzle.vue'
import GavelIcon from 'vue-material-design-icons/Gavel.vue'
import ViewDashboardEdit from 'vue-material-design-icons/ViewDashboardEdit.vue'
import DragVariant from 'vue-material-design-icons/DragVariant.vue'
import ChartBar from 'vue-material-design-icons/ChartBar.vue'
import Bell from 'vue-material-design-icons/Bell.vue'
import ViewDashboard from 'vue-material-design-icons/ViewDashboard.vue'
import CheckCircle from 'vue-material-design-icons/CheckCircle.vue'
import FileDocument from 'vue-material-design-icons/FileDocument.vue'
// v3.100.14: ChevronUp import removed — the 12 desktop collapse buttons
// that used it were extracted into WidgetCollapseButton. ChevronDown stays
// because it is still used inline in the tablet layout below.
import ChevronDown from 'vue-material-design-icons/ChevronDown.vue'
import Delete from 'vue-material-design-icons/Delete.vue'
import AlertCircle from 'vue-material-design-icons/AlertCircle.vue'
import ArrowRight from 'vue-material-design-icons/ArrowRight.vue'
import LocationExit from 'vue-material-design-icons/LocationExit.vue'
import FormatListBulleted from 'vue-material-design-icons/FormatListBulleted.vue'
import Minus from 'vue-material-design-icons/Minus.vue'
import FilePlus from 'vue-material-design-icons/FilePlus.vue'
import TrashCan from 'vue-material-design-icons/TrashCan.vue'
import ContentSaveAll from 'vue-material-design-icons/ContentSaveAll.vue'
import Restore from 'vue-material-design-icons/Restore.vue'
import ViewDashboardOutline from 'vue-material-design-icons/ViewDashboardOutline.vue'
import ClipboardPlusOutline from 'vue-material-design-icons/ClipboardPlusOutline.vue'
import BriefcaseOutline from 'vue-material-design-icons/BriefcaseOutline.vue'
// v4.9.5 — the Project info header menu: the links into OpenProject.
import OpenInNew from 'vue-material-design-icons/OpenInNew.vue'
import FormatListChecks from 'vue-material-design-icons/FormatListChecks.vue'
import PlusBoxOutline from 'vue-material-design-icons/PlusBoxOutline.vue'
import FolderOutline from 'vue-material-design-icons/FolderOutline.vue'
import Refresh from 'vue-material-design-icons/Refresh.vue'

import MessageStream from './MessageStream.vue'
import DeckWidget from './DeckWidget.vue'
import CalendarWidget from './CalendarWidget.vue'
import IntravoxWidget from './IntravoxWidget.vue'
import ActivityWidget from './ActivityWidget.vue'
import IntegrationWidget from './IntegrationWidget.vue'
// v4.13.24 — the blank-canvas widget's body: the owning app's own
// iframe inside a card TeamHub still owns.
import IntegrationCanvasWidget from './IntegrationCanvasWidget.vue'
import FilesWidget          from './FilesWidget.vue'
import DecisionsWidget      from './DecisionsWidget.vue'
import MembersWidget        from './MembersWidget.vue'
import ProjectHealthWidget  from './ProjectHealthWidget.vue'
// v4.9.3 — OpenProject Phase 1: the Project info widget. (The My OpenProject
// work widget of 4.9.3 is gone in 4.9.5 — its rows are in My Work now.)
import OpenProjectOverviewWidget from './OpenProjectOverviewWidget.vue'
import MobileWidgetView from './MobileWidgetView.vue'
// v3.100.14: shared chevron toggle for every desktop widget header.
// See gui.md § 6 — this replaces 12 copies of the same 5-line button.
import WidgetCollapseButton from './WidgetCollapseButton.vue'

export default {
    name: 'TeamWidgetGrid',

    components: {
        NcAvatar, NcActions, NcActionButton, NcActionLink, NcButton, NcNoteCard,
        // v4.10.27 — the service team's queue and statistics.
        ServiceQueueWidget, ServiceStatsWidget, LifebuoyIcon, ChartBoxOutline,
        TeamAdoptionGrid, AccountMultipleCheckOutline,
        // v4.20.2 — the team conversation.
        TeamChatWidget, Chat, Video,
        SharedWithTeamWidget, ShareVariantOutline,
        GridLayout, GridItem,
        MessageOutline, Folder, Calendar, CalendarPlus, CardText, DoorOpen,
        CheckboxMarkedOutline, InformationOutline, AccountGroup,
        ClockOutline, FileDocumentOutline, ContentCopy, AccountPlus, PlusIcon,
        Cog, Puzzle, GavelIcon, ViewDashboardEdit, DragVariant,
        ChartBar, Bell, ViewDashboard, CheckCircle, FileDocument, CakeVariant, BirthdaysWidget,
        ChevronDown, Delete, AlertCircle, ArrowRight, LocationExit,
        FormatListBulleted, Minus, FilePlus, TrashCan,
        ContentSaveAll, Restore, ViewDashboardOutline,
        ClipboardPlusOutline, BriefcaseOutline,
        OpenInNew, FormatListChecks, PlusBoxOutline, FolderOutline, Refresh,
        MessageStream, DeckWidget, CalendarWidget, IntravoxWidget,
        ActivityWidget, IntegrationWidget, IntegrationCanvasWidget,
        FilesWidget, DecisionsWidget, MembersWidget,
        ProjectHealthWidget,
        OpenProjectOverviewWidget,
        MobileWidgetView,
        WidgetCollapseButton,
    },

    props: {
        gridLayout:    { type: Array,   required: true },
        layoutLoaded:  { type: Boolean, default: false },
        editMode:      { type: Boolean, default: false },
        pagesData:     { type: Object,  default: () => ({ teamPage: null, subPages: [], teamhubRoot: null, allPages: [] }) },
        widgetDynamicActions: { type: Object, default: () => ({}) },
        // True when this team's layout differs from the user's personal template-type default.
        // Controls visibility of the "Set as default" / "Reset to default" buttons.
        layoutDiffersFromDefault: { type: Boolean, default: false },
        // v4.13.33 — true when this layout came from the cascade (a template
        // or instance default, the member's personal default, or the system
        // one) rather than from an arrangement of their own. Only a cascaded
        // layout is packed: a saved arrangement is the member's, holes and
        // all. The server decides this; see LayoutController::resolveTeamLayout.
        layoutIsDefault: { type: Boolean, default: false },
        // v4.13.35 — whether this viewer administers this team, and may
        // therefore set its layout. Answered by the server (the layout
        // bundle), never derived from a role here: the entry is absent for
        // everybody else, and the route checks again regardless.
        canSetTeamDefault: { type: Boolean, default: false },
        canSaveTypeDefault: { type: Boolean, default: false },
        editingTeamPreset: { type: Boolean, default: false },
        layoutActionBusy: { type: Boolean, default: false },
        // v4.13.34 — this team's own default layout and what it is doing:
        // { mode: 'suggest'|'apply_once'|'enforce'|null, layout, updatedAt }.
        // Only `suggest` carries a layout, because it is the only mode that
        // asks the member to choose.
        teamPreset: {
            type: Object,
            default: () => ({ mode: null, layout: null, updatedAt: null }),
        },
        // True when the viewport is ≤ 768px. Switches rendering to the
        // MobileWidgetView (single canvas + icon bar) instead of the
        // vue-grid-layout. Edit-mode banner is also hidden in this mode.
        isMobile: { type: Boolean, default: false },
        // True when tablet landscape (≤1200px landscape). Switches rendering
        // to the 60/40 split view (message stream left, widget column right).
        // Edit-mode is suppressed in this mode.
        isTablet: { type: Boolean, default: false },
    },

    emits: [
        'layout-updated', 'layout-arranged', 'manage-team', 'copy-link', 'invite',
        // v4.13.34 — this team's own layout, beside 'set-as-default' (the
        // member's own) further down this list. The instance and per-template
        // defaults left this component in v4.13.35 for Admin -> TeamHub.
        'set-as-team-default', 'apply-team-preset', 'publish-team-layout', 'cancel-team-layout', 'unlock-team-layout',
        'schedule-meeting', 'add-event', 'add-meeting', 'free-room-now', 'add-deck-task', 'add-personal-task',
        // v4.9.15 — the Upcoming tasks header's "Create work package" (labelled without "OpenProject" since v4.9.18).
        'add-openproject-work-package',
        // v4.13.9 — `{ workPackageId }`, raised by a row's pencil.
        'edit-openproject-work-package',
        'create-page', 'delete-page', 'create-wiki-page', 'pages-loaded', 'collective-loaded', 'set-view',
        // v4.20.5 — Meet now / Join call from the Communication widget.
        'start-call',
        'widget-actions-loaded',
        'set-as-default',
        'reset-to-default',
        'propose-decision',
    ],

    data() {
        return {
            // v4.13.34 — this viewer has waved away the team's suggested
            // layout on this team. Read from localStorage on mount; see
            // showTeamPresetOffer.
            teamPresetDismissed: false,
            // v4.13.35 — NcActions does not close when an action runs, and a
            // menu left hanging over the grid the action just rearranged reads
            // as a click that did nothing. Justin, 2026-10-28.
            layoutMenuOpen: false,
            ICON_BODY,
            ICON_INLINE,
            ICON_LARGE,
            // v4.9.5 — the links the Project info widget currently has, as
            // it reports them (`actions` event); the header menu renders
            // exactly these. All null until the widget's first payload.
            openProjectActions: { projectUrl: null, workPackagesUrl: null, newWorkPackageUrl: null, filesUrl: null },
            // v4.9.15 — what the Upcoming tasks widget reported about the
            // viewer's OpenProject rights (`openproject-actions` event):
            // the header's create item shows exactly when this is true.
            openProjectWorkActions: { canCreate: false },
        }
    },

    computed: {
        ...mapState([
            'currentTeamId', 'resources', 'members',
            // v4.22.16 — a team another server owns shows only the widgets
            // its owner serves (computeActiveWidgetIds, REMOTE_TEAM_WIDGETS).
            'currentTeamIsRemote',
            // v4.20.8 — gates the Free room now action.
            'licensed',
            // v4.20.5 — for the Communication widget's Meet now item.
            'talkStatus',
            'effectiveMemberCount',
            'teamWidgets', 'packageWidgets', 'isCurrentUserDirectMember',
            'messageTarget',
            'presenceModuleEnabled', 'presenceConfig',
            'decisionsModuleEnabled', 'decisionsConfig',
            // v3.104.1 — per-team Messages toggle; drives the msgstream widget
            // and tablet-mode stream column so a team without messages doesn't
            // render either surface.
            'messagesConfig',
            // v4.3.5 — per-team Wiki (Collectives) toggle. Contributes to
            // the widget-pages gate (unified Pages widget renders when
            // EITHER Intranet or Wiki is enabled). `collectives_installed`
            // is a separate flag consumed by the Manage Team toggle to
            // render "Not installed" instead of erroring when the NC app
            // is absent.
            'collectivesConfig',
            // Team-wide dashboard customization — hidden_widgets removes widgets
            // from every member's grid; default_tab is consumed on team open.
            'dashboardConfig',
            // v4.0.2 — team template from CreateTeamView. Renders as the
            // leading badge in the Team info widget's labels row.
            //
            // v4.13.28 — `teamTemplate`, not the bare `teamType` key this
            // mapped before: the badge needs the label and whether the
            // template is seeded, because an administrator can create and
            // rename one. The key is still on the store for other readers;
            // this component has no use for it on its own.
            'teamTemplate', 'teamType',
            // v3.97.0 — gate for the project-health widget. Both flags are
            // precomputed on the layout bundle; project.mode + phase come
            // with the same bundle. The widget also self-checks the payload,
            // but gating here avoids a needless fetch on non-eligible views.
            'budgetConfig', 'timeConfig', 'project',
            // v4.9.3 — OpenProject link facts; gate for both OpenProject widgets.
            'openProjectConfig',
            // v4.10.27 — the service desk facts; gate for the queue and statistics.
            'serviceDeskConfig',
        ]),
        ...mapGetters(['currentTeam', 'canPost']),

        team() { return this.currentTeam || {} },

        /**
         * Show the Upcoming Tasks widget when Deck is active for the team
         * OR when the NC Tasks app is installed and the team has a calendar.
         * The widget renders whichever subset of tasks is available.
         */
        showTasksWidget() {
            // v4.9.5 — or an OpenProject team: the widget then lists the
            // project's work packages by due date (DeckWidget's third source).
            return !!((this.resources.deck && this.resources.deck.length > 0)
                || this.resources.unavailable?.deck
                || (this.resources.tasks && this.resources.calendar && this.resources.calendar.length > 0)
                || this.showOpenProjectWidgets)
        },

        /**
         * Show the Decisions widget when the module is globally enabled
         * AND enabled for this specific team.
         */
        showDecisionsWidget() {
            return !!(this.decisionsModuleEnabled && this.decisionsConfig && this.decisionsConfig.decisions_enabled)
        },

        /**
         * v3.104.1 — per-team Messages toggle. Default true, so a team that
         * never touches the setting keeps its stream.
         */
        /**
         * v4.13.35 — the team's Messages switch, read from the one place that
         * now owns it (`src/lib/activeWidgets.js`) rather than tested a second
         * time here.
         *
         * The tablet column below still needs the answer as a boolean of its
         * own, so this stays — but it is now the *same* answer the packer and
         * the grid filter use, which is the whole point. A second test of
         * `messages_enabled` here is what put a nine-column hole at the top of
         * every team that had Messages off (DESIGN §2.208).
         */
        showMessagesWidget() {
            return this.activeWidgetIds.has('msgstream')
        },

        /**
         * Show the Project Health widget for Advanced projects currently in
         * Planning or Execution phase, where the viewer sees BOTH the Budget
         * and Time tabs. Both flags are precomputed on the layout bundle
         * (LayoutController.getLayout), so this is a synchronous store read.
         * Widget content is also gated server-side; the frontend gate just
         * prevents an unnecessary fetch on non-eligible views.
         *
         * Planning included (v3.97.0 tweak): admins want the same
         * budget/time/milestone overview while they're still setting up the
         * work, not only once execution starts.
         */
        showProjectHealthWidget() {
            return isProjectHealthActive(this)
        },

        /**
         * v4.9.3 — the Project info widget renders exactly when the team is
         * of the OpenProject template and linked. Not gated on the
         * integration being usable for this viewer: the widget itself
         * explains what is missing (see activeWidgets.js). Also what puts
         * OpenProject rows into the Upcoming tasks widget (v4.9.5).
         */
        showOpenProjectWidgets() {
            return !!(this.openProjectConfig?.eligible && this.openProjectConfig?.linked)
        },

        /** v4.10.27 — a service desk the viewer works; see activeWidgets.js. */
        showServiceDeskWidgets() {
            return !!this.serviceDeskConfig?.isDesk
        },

        /** v4.10.50 — this team holds the adoption service; see activeWidgets.js. */
        showAdoptionWidget() {
            return !!this.serviceDeskConfig?.handlesAdoption
        },

        /** v4.20.2 — the team has a Talk room; see activeWidgets.js. */
        showChatWidget() {
            return this.activeWidgetIds.has('widget-talk')
        },

        /** v4.20.39 — Shared with team; see activeWidgets.js. */
        showSharedWidget() {
            return this.activeWidgetIds.has('widget-shared')
        },

        /**
         * v4.20.5 — the Communication header's call item: 'start' (Meet now),
         * 'join' (a call is running) or null, when Talk would refuse this
         * viewer, which hides the item rather than disabling it.
         */
        chatCallAction() {
            return callAction(this.talkStatus)
        },

        /** v4.10.34 — any Service-template team, desk or not yet; see activeWidgets.js. */

        /**
         * The set of widget IDs that are currently active (their v-if would be
         * true). Gating rules live in src/lib/activeWidgets.js — the single
         * source of truth shared with TeamView. Do not inline a rule here.
         *
         * applyHidden defaults to true: the grid must not render a widget the
         * admin has hidden.
         */
        activeWidgetIds() {
            return computeActiveWidgetIds(this)
        },

        /**
         * The layout slice passed to <grid-layout>.
         * Contains only active widgets — inactive ones are kept in gridLayout
         * (the full prop) for position memory but excluded here so VGL's total
         * height calculation stays reasonable and the scrollbar stays accurate.
         */
        visibleLayout() {
            return this.gridLayout.filter(item => this.activeWidgetIds.has(item.i))
        },

        /**
         * v4.1.0 — stable string key over the SET of currently-visible widget
         * ids. Sorted so the value only changes when membership changes, not
         * when order shuffles inside the array. Consumed by the auto-fit
         * watcher so a widget that becomes visible mid-session (e.g. Project
         * Health after phase advance) gets its one-shot fit pass.
         */
        visibleWidgetIds() {
            return this.visibleLayout.map(item => item.i).sort().join(',')
        },

        /**
         * v4.13.34 — whether to offer this team's suggested layout.
         *
         * Only in `suggest` mode, only with a layout behind it, only on the
         * desktop grid (the mobile and tablet views are not arrangeable, so an
         * offer to rearrange them is an offer of nothing), and only until this
         * viewer waves it away.
         */
        showTeamPresetOffer() {
            return !this.isMobile
                && !this.isTablet
                && this.layoutLoaded
                && this.teamPreset?.mode === 'suggest'
                && Array.isArray(this.teamPreset?.layout)
                && this.teamPreset.layout.length > 0
                && !this.teamPresetDismissed
        },

        // v4.6.25 — `teamFolderUrl()` removed with the <a target="_blank"> it
        // fed. The team folder now opens in TeamHub's own Files tab, whose URL
        // `TeamView::filesUrl` already builds; a second copy of that
        // construction here was the thing the two had to be kept "in step".

        /**
         * Human-readable labels derived from the Circles config bitmask (team.config).
         *
         * Uses the canonical Circles bit values (imported from circlesConfig.js).
         * Real meanings:
         *   8   CFG_VISIBLE   — discoverable (public listing)
         *   16  CFG_OPEN      — anyone can join
         *   32  CFG_INVITE    — members can invite others
         *   64  CFG_REQUEST   — join requests need moderator approval (only with OPEN)
         *   256 CFG_PROTECTED — password-protected file shares
         *
         * Strategy: conditional — we only surface a label when it tells the member
         * something meaningful. `CFG_VISIBLE=0` (hidden) and `CFG_INVITE=0` (no
         * member invitations) are the defaults and get no label. `CFG_OPEN` is
         * shown in both states because "open to join" vs "invite-only" is a
         * first-class "what kind of team is this" fact.
         *
         * tone → CSS class → colour:
         *   success (green)  — welcoming / openness
         *   primary (blue)   — informational / neutral-positive state
         *   warning (amber)  — requires attention / friction
         *   neutral (grey)   — default / restrictive / niche
         */
        teamLabels() {
            const config = Number(this.team?.config || 0)
            if (!this.currentTeamId) return []

            const labels = []

            // v4.0.2 — template label from CreateTeamView. Leading position
            // so it reads as the team's identity. Legacy teams
            // (teamTemplate=null) render no template badge — legacyFallback
            // picked by Justin.
            //
            // v4.13.28 — one label from the server's facts, where this was a
            // four-arm `if` chain over the seeded keys. That chain had no arm
            // for `service` (shipped v4.10.23) and none for a template an
            // administrator created (possible since v4.13.24), so a team of
            // either showed no badge at all. `templateDisplayName()` is the
            // rule the admin panels already use for exactly this question.
            const templateText = this.teamTemplate?.key
                ? templateDisplayName(this.teamTemplate.key, this.teamTemplate.label, this.teamTemplate.isSeeded)
                : ''
            if (templateText) {
                labels.push({
                    key: 'type-template',
                    text: templateText,
                    // TRANSLATORS: {template} is the name of the team template, e.g. "Collaboration"
                    tooltip: t('teamhub', 'Created from the {template} template.', { template: templateText }),
                    tone: 'primary',
                })
            }

            // Join mode — always shown (either state is informative)
            if (config & CFG_OPEN) {
                labels.push({
                    key: 'open',
                    text: t('teamhub', 'Open to join'),
                    tooltip: t('teamhub', 'Anyone can join this team without an invitation.'),
                    tone: 'success',
                })
            } else {
                labels.push({
                    key: 'invite-only',
                    text: t('teamhub', 'Invite-only'),
                    tooltip: t('teamhub', 'Only invited users can become members of this team.'),
                    tone: 'neutral',
                })
            }

            // Approval required — only meaningful together with OPEN
            if ((config & CFG_OPEN) && (config & CFG_REQUEST)) {
                labels.push({
                    key: 'request',
                    text: t('teamhub', 'Approval required'),
                    tooltip: t('teamhub', 'Join requests must be approved by a moderator before membership is granted.'),
                    tone: 'warning',
                })
            }

            // Member-driven invitations
            if (config & CFG_INVITE) {
                labels.push({
                    key: 'invite',
                    text: t('teamhub', 'Members can invite'),
                    tooltip: t('teamhub', 'Any member can invite other users to join this team.'),
                    tone: 'primary',
                })
            }

            // Discoverability
            if (config & CFG_VISIBLE) {
                labels.push({
                    key: 'visible',
                    text: t('teamhub', 'Public'),
                    tooltip: t('teamhub', 'This team is visible to everyone in the Browse Teams list.'),
                    tone: 'primary',
                })
            }

            // Password-protected shares
            if (config & CFG_PROTECTED) {
                labels.push({
                    key: 'protected',
                    text: t('teamhub', 'Password-protected'),
                    tooltip: t('teamhub', 'Files shared with this team are protected by a password.'),
                    tone: 'warning',
                })
            }

            // Note: no "No nested teams" label any more. That restriction is enforced
            // server-side for all teams via the invite-members controller — it is not
            // a per-team toggle and was previously misrepresented as CFG_SINGLE.

            return labels
        },

        /**
         * The team's admins for the Team info card (v4.13.56), level 9 first.
         *
         * Level 9 is included and not labelled: it is a team admin like the
         * others as far as anything inside a team says. Sorted so the person
         * who holds the team heads the list, which is the only trace of the
         * distinction left on this surface and costs nothing to read.
         *
         * Groups and nested teams cannot hold a level-8 row, so every entry
         * here is a person. `members` can be absent while the team loads, so
         * the guard stays.
         */
        teamAdmins() {
            if (!this.members || !Array.isArray(this.members)) return []
            return this.members
                .filter(m => m.level >= 8)
                .slice()
                .sort((a, b) => (b.level - a.level)
                    || String(a.displayName || '').localeCompare(String(b.displayName || '')))
        },

        isTeamAdmin() {
            // v4.22.16 - on a team another server owns, managing, inviting
            // and creating pages are the owner's routes, not federated
            // (appinfo/federation-routes.json): hidden, not left to fail.
            if (this.currentTeamIsRemote) return false
            if (!this.members?.length) return false
            const uid = getCurrentUser()?.uid
            if (!uid) return false
            const m = this.members.find(m => m.userId === uid)
            return m && m.level >= 8
        },

        isTeamModerator() {
            if (this.currentTeamIsRemote) return false
            if (!this.members?.length) return false
            const uid = getCurrentUser()?.uid
            if (!uid) return false
            const m = this.members.find(m => m.userId === uid)
            return m && m.level >= 4
        },

        /**
         * v4.21.13 — Invite members, from moderator up, unless Microsoft 365
         * manages this team's membership (docs/m365-backup-sync.md § 5.4):
         * then the button is hidden, as the server refuses the invite.
         */
        canInviteMembers() {
            return this.isTeamModerator && this.currentTeam?.m365Managed !== true
        },
    },

    watch: {
        /**
         * v4.5.26 — a deep link is about to scroll to a message. If the stream
         * widget is collapsed the target is `display: none` and the scroll
         * silently does nothing, so open it first. MessageStream itself does
         * the loading and highlighting; this only clears its way.
         */
        messageTarget(target) {
            if (target?.messageId) {
                this.expandWidget('msgstream')
            }
        },

        /**
         * v4.13.33 — the layout is hydrated, so arrange it.
         *
         * immediate:true catches the case where layoutLoaded was already true
         * when this component mounted (e.g. a team switch while the previous
         * layout was cached).
         *
         * This replaces v4.0.8's auto-fit pass, which measured every widget
         * here and grew the ones whose content overflowed. It could never have
         * worked: the node it measured, `.teamhub-widget-card`, carries
         * `overflow: hidden` and the scrolling lives on its
         * `.teamhub-widget-content` child, so `scrollHeight` always equalled
         * `clientHeight` and nothing ever grew. What the pass did instead was
         * save a layout row on first open — which took the member off the
         * default cascade for that team, permanently. See DESIGN §2.206.
         */
        layoutLoaded: {
            immediate: true,
            handler(newVal) {
                if (newVal) this.arrangeLayout()
            },
        },

        /**
         * v4.13.34 — a team switch re-reads whether this viewer has waved away
         * that team's suggested layout. Per team, not per session: waving away
         * one team's suggestion says nothing about another's.
         */
        currentTeamId: {
            immediate: true,
            handler() {
                this.teamPresetDismissed = this.readTeamPresetDismissed()
            },
        },

        /**
         * v4.1.0 — rearrange whenever the visible-widget set changes. A widget
         * can appear long after the layout loaded: Project Health when a phase
         * advances, an integration package's widget when its request lands, a
         * widget an admin un-hides. Each of those changes which columns are
         * free, which is the whole input to the pack.
         *
         * Watching a joined id string rather than the array reference so we
         * fire only when the SET of visible widgets actually changes — Vue's
         * default deep-watch on visibleLayout would fire on every h/w mutation
         * from the grid library itself and repack during a drag.
         */
        visibleWidgetIds: {
            handler() {
                this.arrangeLayout()
            },
        },
    },

    methods: {
        /**
         * v4.9.5 — the Project info header menu's Refresh. Whichever copy
         * of the widget is mounted (desktop grid or tablet column) owns the
         * request; the other ref is absent.
         */
        refreshOpenProject() {
            const widget = this.$refs.openProjectWidget || this.$refs.openProjectWidgetTablet
            if (widget && typeof widget.refresh === 'function') widget.refresh()
        },

        /**
         * v4.9.15 — re-read the Upcoming tasks widget's OpenProject rows
         * (TeamView calls this after a work package was created), on
         * whichever of the desktop, tablet or mobile widgets is mounted.
         */
        refreshOpenProjectWork() {
            const widget = this.$refs.deckWidget || this.$refs.deckWidgetTablet
                || this.$refs.mobileView?.$refs?.deckWidget
            if (widget && typeof widget.refreshOpenProject === 'function') widget.refreshOpenProject()
        },

        t, n,


        /**
         * v4.0.0 — desktop Messages widget header + button. Delegates to
         * MessageStream's public openPostForm() method so the composer opens
         * inside the stream (same behaviour the removed row-1 button had).
         * The ref is stable across collapse toggles because MessageStream
         * uses v-show, not v-if.
         */
        openMessagePostForm() {
            const stream = this.$refs.msgstream
            if (stream && typeof stream.openPostForm === 'function') {
                stream.openPostForm()
            }
        },

        onLayoutUpdated(newLayout) {
            // VGL only knows about visibleLayout (active items). Merge their
            // updated positions back into the full gridLayout so inactive
            // items keep their remembered position instead of being dropped.
            // (v4.6.1 — inactive items are no longer parked at y=9999; they
            // simply aren't in visibleLayout. The merge is still required.)
            const updatedMap = {}
            newLayout.forEach(item => { updatedMap[item.i] = item })

            const merged = this.gridLayout.map(item =>
                updatedMap[item.i] ? { ...updatedMap[item.i] } : item,
            )
            // Defensive: if VGL added a brand-new item not yet in gridLayout, include it.
            newLayout.forEach(item => {
                if (!merged.find(m => m.i === item.i)) merged.push({ ...item })
            })

            this.$emit('layout-updated', merged)
        },

        onLeaveTeamClick() {
            this.$emit('leave-team')
        },

        /**
         * Whether this capability draws its own card body — v4.13.24.
         *
         * v4.13.26: the test itself moved to `src/lib/activeWidgets.js`, so
         * the mobile canvas and this grid cannot disagree about what a frame
         * is. Kept as a method because three places in the template ask it.
         *
         * @param {object} widget a capability descriptor from packageWidgets
         * @return {boolean}
         */
        isCanvasWidget(widget) {
            return isCanvasCapability(widget)
        },

        getGridItem(id) {
            // v4.2.3 — source from visibleLayout, not gridLayout. visibleLayout
            // already drops widgets whose resource gate is false OR that the
            // admin hid via dashboardConfig.hidden_widgets. Every widget's
            // v-if in this template calls getGridItem, so switching the source
            // makes toggling a widget off in Manage Team → Settings → Widgets
            // actually unmount the widget instead of just removing it from
            // the layout prop while the grid-item stayed rendered.
            return this.visibleLayout.find(item => item.i === id) || null
        },

        getOrCreateIntegrationItem(registryId, isCanvas = false) {
            const id = 'widget-int-' + registryId
            const existing = this.gridLayout.find(item => item.i === id)
            if (existing) return existing

            // v4.6.1 — ignore parked rows when finding the bottom edge. Layouts
            // saved before this version may still hold items at y=9999 (the old
            // applySnap parking position); one of those would put a new widget
            // at y≈10002, which is the "new widgets land far off the grid"
            // symptom. The server unparks on read, so this is belt-and-braces
            // for a layout already in memory when the fix ships.
            const maxBottom = this.gridLayout.reduce(
                (acc, item) => {
                    const y = item.y || 0
                    if (y >= PARK_Y_THRESHOLD) return acc
                    return Math.max(acc, y + (item.h || 3))
                }, 0,
            )
            // v4.13.26 — a blank canvas is four columns and H_CANVAS rows; a
            // row-listing widget is three columns and H_ROW, the same height
            // every other list gets. Both are stated rather than measured: the
            // canvas because its iframe reports whatever height it is given,
            // and the rest because measuring never worked (DESIGN §2.206).
            //
            // v4.13.33 — H_ROW rather than the three rows this used to take.
            // An integration's list had one row less than TeamHub's own, for
            // no reason anybody chose.
            const size = isCanvas
                ? { w: 4, h: H_CANVAS, minW: 2, minH: 3, hSaved: H_CANVAS }
                : { w: 3, h: H_ROW, minW: 2, minH: 1, hSaved: H_ROW }
            const newItem = {
                i: id,
                // A placeholder: on a cascaded layout `arrangeLayout()` packs
                // this card into the first space that fits it. On a layout the
                // member arranged, the bottom of the right-hand column is
                // where a new card belongs — beside the others, below what is
                // already there.
                x: 9, y: maxBottom,
                isResizable: true,
                collapsed: false,
                ...size,
            }
            this.gridLayout.push(newItem)
            this.$nextTick(() => this.arrangeLayout())
            return newItem
        },

        /**
         * v4.13.33 — arrange the home grid for the widgets this team shows.
         *
         * Two things, in this order, and both are rules rather than
         * measurements:
         *
         *  1. **Heights.** A canvas card is brought up to the canvas size if it
         *     was created before that size existed. Everything else already
         *     carries the height the default states.
         *  2. **Positions.** A *cascaded* layout is packed (src/lib/packLayout.js)
         *     so the widgets the team actually has fill the grid. A layout the
         *     member arranged is left exactly as they left it.
         *
         * Runs on every load and on every change of the visible set, and is
         * idempotent: with nothing to change it emits nothing, so a repack
         * that produces the arrangement already on screen is free.
         */
        arrangeLayout() {
            // An enforced team layout is a deliberately positioned grid, not
            // a recipe. Packing it again would undo the team admin's work.
            if (this.teamPreset?.mode === 'enforce' && !this.editingTeamPreset) return
            let next = this.normaliseCanvasItems(this.gridLayout)

            if (this.layoutIsDefault) {
                const packed = packVisible(next, this.activeWidgetIds)
                if (!samePlacement(packed, next)) next = packed
            }

            if (next !== this.gridLayout) {
                // `layout-arranged`, not `layout-updated`: TeamView gates the
                // latter on edit mode, and this is not an edit. Nothing here
                // is saved either — a packed default is recomputed on every
                // load, which is the whole reason a member can be given a new
                // one. See TeamView.onLayoutArranged.
                this.$emit('layout-arranged', next)
            }
        },

        /**
         * v4.13.26 — bring a canvas card saved before 4.13.26 up to the
         * canvas defaults, once.
         *
         * The canvas default in `getOrCreateIntegrationItem()` only reaches a
         * card the first time it appears, and every canvas card that existed
         * when 4.13.26 shipped was created by the row-widget branch: three
         * rows, floor of one. Leaving those alone would have meant the fix was
         * invisible on exactly the teams that already had the widget — the
         * report it answered came from one of them.
         *
         * A canvas is the one card no rule about content can size, because its
         * body is an iframe at `height: 100%`: it reports exactly the space it
         * is given, whatever the embedded document does inside it.
         *
         * `minH === 1` is the mark of that provenance and the reason this is
         * safe to run on every load: a card created since carries a floor of
         * 3, so it is skipped, and so is this one on its next load. Height is
         * only ever raised. A collapsed card keeps its single row and gets the
         * new height in `hSaved`, so it expands to the right size.
         *
         * v4.13.33 — returns a new array rather than mutating and emitting, so
         * the pack can run on its result in the same pass. Returns the array it
         * was given, unchanged, when there is nothing to normalise.
         *
         * @param {Array<object>} layout
         * @return {Array<object>}
         */
        normaliseCanvasItems(layout) {
            const grown = new Map()
            ;(this.packageWidgets || [])
                .filter(cap => isCanvasCapability(cap))
                .forEach(cap => {
                    const item = layout.find(g => g.i === 'widget-int-cap-' + cap.cap_id)
                    if (!item || item.minH !== 1) return
                    const next = { ...item, minW: Math.max(item.minW || 2, 2), minH: 3 }
                    if (!next.collapsed && (next.h || 3) < H_CANVAS) next.h = H_CANVAS
                    next.hSaved = Math.max(next.hSaved || 0, H_CANVAS)
                    grown.set(item.i, next)
                })

            if (grown.size === 0) return layout
            return layout.map(item => grown.get(item.i) || item)
        },

        /**
         * v4.13.34 — the storage key for "this viewer does not want this
         * team's suggested layout". Per team so each is answered once.
         */
        teamPresetDismissKey() {
            return 'teamhub.teamPresetDismissed.' + (this.currentTeamId || '') + '.' + (this.teamPreset?.updatedAt ?? 'unknown')
        },

        /**
         * Wrapped because localStorage is not guaranteed to be there: a private
         * window, blocked site data, or a thumbnail capture can make the read
         * throw rather than return nothing. An offer nobody can dismiss is a
         * smaller problem than a home that will not render, so a failed read
         * reads as "not dismissed".
         */
        readTeamPresetDismissed() {
            try {
                return window.localStorage.getItem(this.teamPresetDismissKey()) === '1'
            } catch (e) {
                return false
            }
        },

        /**
         * Close the layout menu, then emit. Both, in that order, because the
         * emitted action can replace the whole grid underneath the open menu.
         */
        closeMenuThen(event) {
            this.layoutMenuOpen = false
            this.$emit(event)
        },

        dismissTeamPresetOffer() {
            this.teamPresetDismissed = true
            try {
                window.localStorage.setItem(this.teamPresetDismissKey(), '1')
            } catch (e) {
                // The notice is gone for this visit either way; it will come
                // back on the next one, which is the acceptable failure.
            }
        },

        isCollapsed(id) {
            const item = this.gridLayout.find(g => g.i === id)
            return item ? !!item.collapsed : false
        },

        /**
         * v4.6.25 — File Center header button. The store action clears any
         * pinned file first, so this lands on the team folder rather than
         * whatever file was last opened from a widget.
         */
        openTeamFolder() {
            this.$store.dispatch('openTeamFolderInEmbed')
        },

        /**
         * v4.5.26 — expand a widget that a deep link is about to scroll into.
         *
         * The message stream can be collapsed to its header, and `v-show`
         * leaves it in the DOM with `display: none` — where `scrollIntoView()`
         * does nothing and the landing highlight is invisible. So "Open" from
         * "What's new" would silently appear to do nothing for anyone who had
         * collapsed the stream. Unlike toggleCollapse() this only ever opens.
         */
        expandWidget(id) {
            const item = this.gridLayout.find(g => g.i === id)
            if (!item || !item.collapsed) return
            this.toggleCollapse(id)
        },

        toggleCollapse(id) {
            if (this.teamPreset?.mode === 'enforce' && !this.editingTeamPreset) return
            const item = this.gridLayout.find(g => g.i === id)
            if (!item) return
            if (item.collapsed) {
                item.h = item.hSaved || 3
                item.collapsed = false
            } else {
                item.hSaved = item.h
                item.h = 1
                item.collapsed = true
            }
            this.gridLayout[this.gridLayout.indexOf(item)] = { ...item } // Vue 3: direct assignment
            this.$emit('layout-updated', this.gridLayout)
        },

        /**
         * Move a widget one step in the given direction.
         * WCAG 2.5.7: keyboard/pointer alternative to drag-and-drop reordering.
         *
         * Grid is 12 columns (col-num=12). x is clamped to [0, 12-w].
         * y is adjusted by ±1; vue-grid-layout resolves vertical collisions
         * automatically by pushing other items down.
         *
         * @param {string} id       - The widget's gridLayout i-key
         * @param {'up'|'down'|'left'|'right'} direction
         */
        moveWidget(id, direction) {
            if (this.teamPreset?.mode === 'enforce' && !this.editingTeamPreset) return
            const idx = this.gridLayout.findIndex(g => g.i === id)
            if (idx === -1) return
            const item = { ...this.gridLayout[idx] }
            const cols = 12

            if (direction === 'left') {
                // Horizontal nudge — not affected by vertical compaction
                if (item.x <= 0) return
                this.gridLayout[idx] = { ...item, x: Math.max(0, item.x - 1) } // Vue 3

            } else if (direction === 'right') {
                if (item.x + item.w >= cols) return
                this.gridLayout[idx] = { ...item, x: Math.min(cols - item.w, item.x + 1) } // Vue 3

            } else {
                // Up / down: simple y nudge is cancelled by vue-grid-layout's vertical
                // compaction. Instead we sort all items by their current y (then x) to
                // get a logical reading order and swap positions with the neighbour.
                const sorted = [...this.gridLayout].sort((a, b) =>
                    a.y !== b.y ? a.y - b.y : a.x - b.x,
                )
                const sortedIdx = sorted.findIndex(g => g.i === id)
                const neighbourSortedIdx = direction === 'up' ? sortedIdx - 1 : sortedIdx + 1

                if (neighbourSortedIdx < 0 || neighbourSortedIdx >= sorted.length) return

                const neighbour = sorted[neighbourSortedIdx]
                const neighbourIdx = this.gridLayout.findIndex(g => g.i === neighbour.i)

                // Swap both x and y so the two widgets exchange grid positions exactly
                this.gridLayout[idx] = { ...item, x: neighbour.x, y: neighbour.y } // Vue 3
                this.gridLayout[neighbourIdx] = { ...neighbour, x: item.x, y: item.y } // Vue 3
            }

            this.$emit('layout-updated', this.gridLayout)
        },

        appIconUrl(appId) {
            return generateUrl(`/apps/${appId}/img/app.svg`)
        },

        onAppIconError(event) {
            const img = event.target
            if (img.src.endsWith('.svg')) {
                img.src = img.src.replace('.svg', '.png')
            } else {
                img.style.display = 'none'
            }
        },

        /**
         * What goes in a package widget's 3-dot header menu — v4.13.29.
         *
         * One question, one answer, rather than the `v-if` chain the template
         * would otherwise carry: a canvas widget's actions ride on the
         * capability payload (declared at registration, validated and
         * team-id-stamped by `IntegrationPresentationService`), a row
         * widget's arrive later over `actions-loaded` from its provider.
         *
         * Returns an array either way, so the template asks `.length` once
         * and never has to know which kind it is holding.
         */
        headerActionsFor(widget) {
            if (this.isCanvasWidget(widget)) {
                return Array.isArray(widget.actions) ? widget.actions : []
            }
            return this.widgetDynamicActions['cap-' + widget.cap_id] || []
        },

        triggerWidgetAction(registryId, action) {
            if (!action) return
            const refKey = 'intWidget-' + registryId
            const widgetRefs = this.$refs[refKey]
            const widget = Array.isArray(widgetRefs) ? widgetRefs[0] : widgetRefs
            if (widget && typeof widget.openAction === 'function') {
                widget.openAction(action)
            } else if (action.url) {
                window.open(action.url, '_blank', 'noopener')
            }
        },

        onWidgetActionsLoaded({ registryId, actions }) {
            this.$emit('widget-actions-loaded', { registryId, actions })
        },

        resolveWidgetActionIcon(iconName) {
            const ICONS = {
                Puzzle: Puzzle, CalendarMonth: Calendar,
                ViewDashboard, AccountGroup, ChartBar, Bell,
                FileDocument, CheckCircle, AlertCircle,
                Message: MessageOutline, Folder, Plus: AccountPlus,
                ArrowRight, FormatListBulleted, Delete, Minus,
            }
            return (iconName && ICONS[iconName]) ? ICONS[iconName] : Puzzle
        },

        /** Expose intravoxWidget ref so parent can call refresh() and await it */
        refreshIntravox() {
            return this.$refs.intravoxWidget?.refresh() || Promise.resolve()
        },

        /** Expose calendarWidget ref so parent can reload events after an event is created */
        refreshCalendar() {
            return this.$refs.calendarWidget?.refresh() || Promise.resolve()
        },
    },
}
</script>

<style scoped>
/* v3.100.16: theme-safe canvas backdrop (was #f4f4f4 — a light-grey
   pinned in raw hex that made the home view read as a bright rectangle
   in dark mode). */
.teamhub-home-view {
    height: 100%;
    overflow-y: auto;
    overflow-x: hidden;
    padding: 12px;
    box-sizing: border-box;
    background: var(--color-background-dark);
}

/*
 * Mobile mode: the MobileWidgetView component owns its own canvas, FAB
 * placement, and background. The wrapper just needs to give it the full
 * viewport — no padding, no grey backdrop. overflow:hidden because the
 * mobile view manages its own scrolling internally.
 */
.teamhub-home-view--mobile {
    padding: 0;
    background: var(--color-main-background);
    overflow: hidden;
}

/* v4.22.52 — on a tablet the page scrolls, not this box (TeamView's
   `--flow`): as tall as its content, nothing clipped. */
.teamhub-home-view--tablet {
    height: auto;
    overflow: visible;
}

.teamhub-home-view--editing {
    background-image: repeating-linear-gradient(
        180deg,
        transparent 0px,
        transparent 79px,
        var(--color-border) 79px,
        var(--color-border) 80px
    );
}

.teamhub-edit-banner {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
    padding: 8px 12px;
    margin-bottom: 8px;
    background: var(--color-background-info, var(--color-background-hover));
    border: 1px solid var(--color-border);
    border-radius: var(--border-radius-small);
    font-size: var(--th-font-meta);
    color: var(--color-main-text);
}

.teamhub-edit-banner-text {
    flex: 1 1 280px;
    min-width: 0;
}

.teamhub-edit-banner-actions {
    display: flex;
    flex-wrap: wrap;
    justify-content: flex-end;
    align-items: center;
    gap: 4px;
    margin-inline-start: auto;
}

/* v3.100.15: .teamhub-layout-default-btn was the CSS for the two raw
   <button>s in the edit-mode banner that are now NcButtons; NcButton
   owns the sizing, hover, focus, and cursor behaviour, so the block is
   retired. */

.teamhub-team-preset-note { margin: 0 0 12px; }

.teamhub-team-preset-note__actions {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
    margin-block-start: 8px;
}

.teamhub-grid-item { touch-action: none; }
.teamhub-grid-item--editing { cursor: move; }

.teamhub-widget-card {
    display: flex;
    flex-direction: column;
    height: 100%;
    background: var(--color-main-background);
    border: 1px solid var(--color-border);
    border-radius: var(--border-radius-element);
    overflow: hidden;
    box-sizing: border-box;
}

.teamhub-widget-drag-handle {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 4px 8px;
    background: var(--color-background-hover);
    border-bottom: 1px solid var(--color-border);
    cursor: grab;
    font-size: var(--th-font-meta);
    color: var(--color-text-maxcontrast);
    flex-shrink: 0;
    user-select: none;
}

.teamhub-widget-drag-handle:active { cursor: grabbing; }

/* Keyboard focus ring — Tab to reach the handle, then arrow keys to move (WCAG 2.5.7) */
.teamhub-widget-drag-handle:focus-visible {
    outline: 2px solid var(--color-primary-element);
    outline-offset: -2px;
}

.teamhub-widget-header {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 8px 8px;
    border-bottom: 1px solid var(--color-border);
    flex-shrink: 0;
}

.teamhub-widget-header :deep(svg) {
    color: var(--color-primary-element);
    fill: var(--color-primary-element);
}

.teamhub-widget-title {
    /* Reset browser h2 defaults — element changed from span to h2 for WCAG 1.3.1 */
    margin: 0;
    padding: 0;
    font-weight: 600;
    font-size: var(--th-font-heading);
    color: var(--color-primary-element);
    flex: 1;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.teamhub-widget-actions { margin-inline-start: auto; flex-shrink: 0; }

.teamhub-widget-app-icon {
    width: 25px;
    height: 25px;
    object-fit: contain;
    flex-shrink: 0;
}

.teamhub-widget-collapse-btn,
.teamhub-widget-invite-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 24px;
    opacity: 0.8;
    flex-shrink: 0;
}

.teamhub-widget-invite-btn { margin-inline-end: 2px; }

.teamhub-widget-collapse-btn:hover,
.teamhub-widget-invite-btn:hover {
    opacity: 1;
}

.teamhub-widget-content {
    flex: 1;
    overflow-y: auto;
    min-height: 0;
}

/* Consolidated widgets (e.g. Files Center) manage their own internal padding
   via the tab bar — no extra padding needed at the content wrapper level. */
.teamhub-widget-content--notoppad { padding-top: 0; }

.teamhub-widget-content--teaminfo { padding: 0 12px 10px; }

/* Small icon-button in widget header (e.g. "open in Files" on Files Center) */
.teamhub-widget-header-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 28px;
    margin-inline-start: auto;
    flex-shrink: 0;
}

.teamhub-team-description {
    padding: 8px 0 4px;
    color: var(--color-text-maxcontrast);
    font-size: var(--th-font-meta);
    margin: 0;
}

/* Config-bitmask-derived "team type" labels (CFG_OPEN, CFG_VISIBLE, etc.) */
.teamhub-team-labels {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 8px;
    padding: 4px 0;
}

.teamhub-team-label {
    display: inline-flex;
    align-items: center;
    height: 22px;
    padding: 0 8px;
    border-radius: var(--border-radius-container);
    font-size: var(--th-font-micro);
    font-weight: 500;
    line-height: 1;
    white-space: nowrap;
    cursor: help;
    border: 1px solid transparent;
    user-select: none;
}

/* v3.100.16: dropped the #1a1a1a hex fallbacks on the -text tokens —
   NC always defines --color-success-text / --color-warning-text, so
   the fallback was dead code that pinned a colour regardless of theme. */
.teamhub-team-label--success {
    background-color: var(--color-success);
    color: var(--color-success-text);
    border-color: var(--color-success);
}

.teamhub-team-label--primary {
    background-color: var(--color-primary-element);
    color: var(--color-primary-element-text);
    border-color: var(--color-primary-element);
}

.teamhub-team-label--warning {
    background-color: var(--color-warning);
    color: var(--color-warning-text);
    border-color: var(--color-warning);
}

.teamhub-team-label--neutral {
    background-color: var(--color-background-dark);
    color: var(--color-text-maxcontrast);
    border-color: var(--color-border);
}

.teamhub-info-label {
    display: block;
    font-size: var(--th-font-micro);
    color: var(--color-text-maxcontrast);
    margin-bottom: 4px;
}

.teamhub-team-owner { margin-top: 12px; }

.teamhub-owner-row {
    display: flex;
    align-items: center;
    gap: 8px;
}

.teamhub-owner-name { font-size: var(--th-font-meta); color: var(--color-main-text); }

/* Resource warning strip — directly under widget header, matches DeckWidget
   unassigned pattern.
   v3.100.16: full-saturation warning per SKILLS.md § "State-coloured
   backgrounds" (was --color-warning-soft with rgba fallback — neither is
   an NC canonical token; the fallback fired because --color-warning-soft
   doesn't exist). --color-warning-element-light was similar; both are
   retired in favour of the fill + border pair using --color-warning /
   --color-warning-text. Also dropped the raw hex fallbacks on the -text
   / fill tokens (NC always defines the canonical variants). */
/* v4.13.1 — the `.teamhub-resource-warning*` rules that were here moved to
   TeamNotices with the strips they styled (DESIGN §2.185). */

.teamhub-teaminfo-body {
    display: flex;
    align-items: flex-start;
    gap: 12px;
    padding-top: 8px;
}

.teamhub-teaminfo-logo {
    width: 56px;
    height: 56px;
    border-radius: var(--border-radius-element);
    object-fit: cover;
    border: 1px solid var(--color-border);
    flex-shrink: 0;
}

:deep(.vgl-item__resizer) { display: none; }

/* grid-layout-plus draws a default corner triangle via ::before — hide it,
   we render our own diagonal-arrows icon via ::after below. */
.teamhub-home-view--editing :deep(.vgl-item__resizer)::before {
    display: none;
}

/* Resize handle — small corner icon, bottom-right of each widget card. */
.teamhub-home-view--editing :deep(.vgl-item__resizer) {
    display: block;
    position: absolute;
    width: 28px;
    height: 28px;
    bottom: 4px;
    inset-inline-end: 4px;
    inset-inline-start: auto;
    background-image: none;
    border: none;
    background: transparent;
    cursor: se-resize;
    z-index: 10;
    border-radius: var(--border-radius-small);
    transition: background var(--animation-quick);
}

.teamhub-home-view--editing :deep(.vgl-item__resizer:hover) {
    background: var(--color-primary-element);
    color: var(--color-primary-element-text);
}

/* The diagonal-arrows icon rendered as an inline SVG via ::after. */
.teamhub-home-view--editing :deep(.vgl-item__resizer)::after {
    content: '';
    position: absolute;
    inset: 0;
    /* Diagonal expand arrows — matches the two-arrow icon in the design spec. */
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'%3E%3Cpath fill='%23555' d='M5 3h4V1H3a2 2 0 0 0-2 2v6h2V5.4l5.3 5.3 1.4-1.4L4.4 4H5V3zm14 16h-.6l-5.3-5.3-1.4 1.4 5.3 5.3V19h2v-6h-2v4zM19 3h-.6l-5.3 5.3 1.4 1.4L19.6 4H21V3h-4V1h6v6h-2V3zM5 19v-4H3v6h6v-2H5.4l5.3-5.3-1.4-1.4L4 19.6V19H5z'/%3E%3C/svg%3E");
    background-repeat: no-repeat;
    background-position: center;
    background-size: 16px 16px;
    opacity: 0.55;
    transition: opacity var(--animation-quick);
    pointer-events: none;
}

.teamhub-home-view--editing :deep(.vgl-item__resizer:hover)::after {
    opacity: 1;
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'%3E%3Cpath fill='%23ffffff' d='M5 3h4V1H3a2 2 0 0 0-2 2v6h2V5.4l5.3 5.3 1.4-1.4L4.4 4H5V3zm14 16h-.6l-5.3-5.3-1.4 1.4 5.3 5.3V19h2v-6h-2v4zM19 3h-.6l-5.3 5.3 1.4 1.4L19.6 4H21V3h-4V1h6v6h-2V3zM5 19v-4H3v6h6v-2H5.4l5.3-5.3-1.4-1.4L4 19.6V19H5z'/%3E%3C/svg%3E");
}

:deep(.vgl-item--placeholder) {
    background: var(--color-primary-element);
    color: var(--color-primary-element-text);
    border: 2px dashed var(--color-primary-element);
    border-radius: var(--border-radius-element);
    opacity: 0.4;
}

/* ─── Tablet landscape layout ──────────────────────────────── */

/*
 * 60/40 side-by-side layout for landscape viewports ≤ 1200px.
 * v4.22.52 — both columns are as tall as their content and the page around
 * them scrolls (TeamView's `--flow`). The widget column never gets narrower
 * than 300px: with the navigation open on a 1024px screen, 40% was 283px and
 * cut the widgets' own tabs off.
 */
.teamhub-tablet-layout {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(300px, 40%);
    width: 100%;
    background: var(--color-main-background);
}

.teamhub-tablet-stream {
    min-width: 0;
    border-inline-end: 1px solid var(--color-border);
}

.teamhub-tablet-widgets {
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 8px;
    padding: 12px 8px;
    box-sizing: border-box;
}

/* v3.104.1 — take the full width when the message stream column is hidden
   because Messages is disabled for the team. */
.teamhub-tablet-widgets--full {
    grid-column: 1 / -1;
}

/* ─── Individual tablet widget card ───────────────────────── */

.teamhub-tablet-widget {
    border: 1px solid var(--color-border);
    border-radius: var(--border-radius-element);
    flex-shrink: 0;
    overflow: hidden;
    background: var(--color-main-background);
}

/* Header is now a flex row div — collapse button on left, NcActions on right */
.teamhub-tablet-widget__header {
    display: flex;
    align-items: center;
    border-bottom: 1px solid transparent; /* space placeholder — visible when expanded */
}

/* The collapse button takes all remaining width */
.teamhub-tablet-widget__collapse {
    flex: 1 1 auto;
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 8px 16px;
    font-size: var(--th-font-meta);
    font-weight: 600;
    cursor: pointer;
    user-select: none;
    background: transparent;
    border: none;
    text-align: start;
    color: var(--color-main-text);
    min-width: 0;
    transition: background var(--animation-quick) ease;
}

.teamhub-tablet-widget__collapse:hover {
    background: var(--color-background-hover);
}

.teamhub-tablet-widget__collapse:focus-visible {
    outline: 2px solid var(--color-primary-element);
    outline-offset: -2px;
}

/* The title only. MDI icons are spans too, and one that grows pushes the title
   to the middle of the header. */
.teamhub-tablet-widget__collapse > span:not(.material-design-icon) {
    flex: 1 1 auto;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

/* NcActions sits flush to the right of the header */
.teamhub-tablet-widget__actions {
    flex-shrink: 0;
    margin-inline-end: 4px;
}

/* Single icon-button action (e.g. members invite) — matches NcActions visual weight */
.teamhub-tablet-widget__action-icon {
    flex-shrink: 0;
    width: 36px;
    margin-inline-end: 4px;
    display: flex;
    align-items: center;
    justify-content: center;
}

.teamhub-tablet-widget__chevron {
    transition: transform var(--animation-quick) ease;
    color: var(--color-text-maxcontrast);
    flex-shrink: 0;
}

.teamhub-tablet-widget__chevron--collapsed {
    transform: rotate(-90deg);
}

.teamhub-tablet-widget__body {
    padding: 0 0 8px;
    border-top: 1px solid var(--color-border);
}
/* FilesWidget manages its own top chrome (tab bar) — no extra top border needed */
.teamhub-tablet-widget__body--notoppad {
    border-top: none;
}

/* v4.13.26 — a blank-canvas widget's body on the tablet stack.
 *
 * Every other body here is as tall as its rows, which is right for rows and
 * impossible for a frame: an iframe has no content height, so this body gave
 * it `auto` and the frame sat at its intrinsic 150px — the embedded page then
 * rendered for a 150px viewport inside a card several hundred pixels wide and
 * could not scroll, because a page that scrolls its own panes has nothing
 * left to scroll when the viewport is shorter than its header.
 *
 * The tablet surface is a vertical stack with no row count to read, so the
 * height is simply stated once, as a token. `display: flex` is what lets the
 * card's `height: 100%` resolve against it. */
.teamhub-tablet-widget__body--frame {
    display: flex;
    flex-direction: column;
    height: var(--th-canvas-frame-height);
    box-sizing: border-box;
}

/* ─── Tablet inline widget content ────────────────────────── */

.teamhub-tablet-teaminfo {
    padding: 0 16px 8px;
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.teamhub-tablet-teaminfo__logo {
    width: 40px;
    height: 40px;
    border-radius: var(--border-radius-element);
    object-fit: cover;
}

.teamhub-tablet-teaminfo__description {
    margin: 0;
    font-size: var(--th-font-meta);
    line-height: 1.5;
    color: var(--color-text-maxcontrast);
}
</style>
