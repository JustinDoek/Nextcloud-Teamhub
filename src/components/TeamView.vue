<template>
    <div class="teamhub-team-view" :class="{ 'teamhub-team-view--flow': isTablet && currentView === 'msgstream' }">

        <!-- ── Tab bar ─────────────────────────────────────────────── -->
        <TeamTabBar
            v-model="orderedTabs"
            :edit-mode="editMode"
            :is-mobile="isMobile"
            :is-tablet="isTablet"
            :can-manage-links="canManageLinks && !$store.state.currentTeamIsRemote"
            :layout-enforced="layoutEnforced"
            :can-edit-enforced="canSetTeamDefault"
            :has-team-layout="hasTeamLayout"
            :layout-action-busy="teamLayoutActionBusy"
            :page-link="quickTaskLink"
            @reset-team-layout="resetTeamLayoutToTemplate"
            @tab-reorder="onTabReorder"
            @manage-links="showManageLinks = true"
            @toggle-edit-mode="toggleEditMode"
            @show-picker="onShowPicker"
            @preload="preloadView" />

        <!-- ── Team banner ── -->
        <!-- v4.13.1 — under the tab bar and above everything else, so it is
             the team's picture on every tab rather than a Home-view widget
             (Justin, 2026-10-16). Renders nothing at all when the team has no
             banner, and nothing on a phone: `.teamhub-content` is a
             fixed-height column, and anything stacked above MobileWidgetView
             pushes its icon bar and FAB off-screen — the same lesson the
             project phase stepper and the Compass panel below already carry. -->
        <TeamBanner
            v-if="!isMobile"
            :compact="isTablet"
            :work-view="currentView !== 'msgstream'" />

        <!-- ── Standing notices ── -->
        <!-- v4.13.1 — expiry, resources needing review and unfinished
             provisioning. They were inside the Team info widget's card until
             that widget became hidden by default; here they cannot be
             switched off. Mobile is excluded for the reason above — on a
             phone these three were unreachable before this move as well,
             because MobileWidgetView never rendered them. -->
        <TeamNotices
            v-if="!isMobile"
            @manage-team="openManageTeam"
            @provisioning-changed="loadLayout(currentTeamId)" />

        <!-- ── Content area ─────────────────────────────────────────── -->
        <div class="teamhub-content">

            <!-- Project phase stepper — advanced project teams only, on the Home view.
                 v3.103.5: hidden on mobile. On phones (isMobile) the stepper
                 stacks ABOVE MobileWidgetView inside .teamhub-content, which
                 has overflow:hidden — the stepper eats vertical space and
                 pushes the mobile icon-bar + FAB off-screen so users can't
                 reach the widget-picker or the Add-message button. Setup
                 flows belong on desktop; mobile is consumption. -->
            <ProjectPhaseStepper
                v-if="isAdvancedProject && !isMobile"
                v-show="currentView === 'msgstream'"
                :phase="project.phase"
                :can-manage="isTeamAdmin"
                @show-info="showProjectGuide = true" />

            <!-- Project Compass panel — v3.98.0, folds in the pre-3.98.0
                 auto-open ProjectPhaseGuide dialog behaviour. Advanced
                 project teams only, on Home view. Setup checklist + Next
                 up prompt; Walkthrough button opens the phase Guide on
                 demand.
                 v3.98.4 — moderator/admin only. Almost every checklist
                 item requires admin (advance phase, set dates, add
                 milestones, set budget total, define workstreams); a
                 regular member seeing a panel of buttons that all 403 is
                 friction, not guidance. Members still get the phase
                 stepper + health widget + message stream, which cover
                 read-only visibility. -->
            <!-- v3.103.5: also hidden on mobile — same reason as the phase
                 stepper above. The Compass is a substantial admin-only
                 setup surface (checklist + next-up prompt + jump-links to
                 Manage Team) that on a phone shoves the entire widget
                 icon-bar + FAB off-screen. Admins do project setup on
                 desktop; mobile users keep the raw MobileWidgetView. -->
            <ProjectCompassPanel
                v-if="isAdvancedProject && isTeamModerator && !isMobile"
                v-show="currentView === 'msgstream'"
                @open-manage-team-section="openManageTeam"
                @set-view="setView"
                @invite="showInviteModal = true"
                @advance-phase="onCompassAdvancePhase"
                @open-swimlanes-modal="showSwimlanesModal = true"
                @generate-closing-artifact="showClosingArtifactModal = true"
                @archive-team="showArchivePolicyModal = true"
                @open-add-meeting="showAddMeeting = true" />

            <!-- v3.99.0 — Closing artifact generator + archive-policy warning. -->
            <ClosingArtifactModal
                v-if="isAdvancedProject && isTeamAdmin"
                :open="showClosingArtifactModal"
                @update:open="showClosingArtifactModal = $event"
                @generated="onClosingArtifactGenerated" />

            <ArchivePolicyWarningModal
                v-if="isAdvancedProject"
                :open="showArchivePolicyModal"
                @update:open="showArchivePolicyModal = $event"
                @confirm="onArchivePolicyConfirmed" />

            <!-- v3.98.2 — Planning-phase "Define workstreams" modal.
                 Opens from the Compass; adds lanes to the team's Deck
                 board via POST /deck/stacks. Emits lanes-changed on
                 success so the Compass refetches readiness. -->
            <ProjectSwimlanesModal
                v-if="isAdvancedProject"
                :open="showSwimlanesModal"
                @update:open="showSwimlanesModal = $event"
                @lanes-changed="onLanesChanged" />

            <!-- Project phase Guide — v3.98.0 no longer auto-opens on team
                 creation. Kept as an on-demand walkthrough dialog, opened
                 from ProjectCompassPanel's Walkthrough button and from
                 the phase stepper info button. -->
            <ProjectPhaseGuide
                v-if="isAdvancedProject && isTeamAdmin"
                :open="showProjectGuide"
                :phase="project.phase"
                @update:open="showProjectGuide = $event"
                @open-project-settings="onOpenProjectSettingsFromGuide" />

            <!-- Home view — widget grid -->
            <TeamWidgetGrid
                v-show="currentView === 'msgstream'"
                ref="widgetGrid"
                :grid-layout="gridLayout"
                :layout-loaded="layoutLoaded"
                :edit-mode="editMode"
                :is-mobile="isMobile"
                :is-tablet="isTablet"
                :pages-data="pagesData"
                :widget-dynamic-actions="widgetDynamicActions"
                :layout-differs-from-default="layoutDiffersFromDefault"
                :layout-is-default="layoutIsDefault"
                :can-set-team-default="canSetTeamDefault"
                :can-save-type-default="Boolean(teamType)"
                :team-preset="teamPreset"
                :editing-team-preset="editingTeamPreset"
                :layout-action-busy="teamLayoutActionBusy"
                @unlock-team-layout="unlockTeamLayout"
                @publish-team-layout="publishTeamLayoutDraft"
                @cancel-team-layout="cancelTeamLayoutEdit"
                @layout-updated="onLayoutUpdated"
                @layout-arranged="onLayoutArranged"
                @set-as-team-default="saveAsTeamDefault"
                @apply-team-preset="applyTeamPreset"
                @manage-team="openManageTeam"
                @copy-link="copyTeamLink"
                @invite="showInviteModal = true"
                @schedule-meeting="showAddEvent = true"
                @add-event="showAddEvent = true"
                @add-meeting="showAddMeeting = true"
                @free-room-now="showFreeRoomNow = true"
                @add-deck-task="showAddTask = true"
                @add-personal-task="showAddPersonalTask = true"
                @add-openproject-work-package="openOpenProjectWorkPackage(0)"
                @edit-openproject-work-package="openOpenProjectWorkPackage($event?.workPackageId || 0)"
                @create-page="openCreatePage"
                @delete-page="openDeletePage"
                @create-wiki-page="openCreateWikiPage"
                @pages-loaded="onPagesLoaded"
                @collective-loaded="onCollectiveLoaded"
                @set-view="setView"
                @start-call="startTeamCall"
                @widget-actions-loaded="onWidgetActionsLoaded"
                @leave-team="onLeaveTeam"
                @set-as-default="setAsDefault"
                @reset-to-default="resetToDefault"
                @propose-decision="openCompose" />

            <!-- Activity feed -->
            <ActivityFeedView v-if="currentView === 'activity'" />

            <!-- Embedded NC app views.
                 v-if  = render when this view is active OR has been preloaded.
                 v-show = only display when it IS the active view.
                 Together: iframes stay alive in the DOM once rendered (instant
                 tab switches), but aren't created until needed or preloaded. -->
            <!-- v4.22.49 - an app of a team on another server that is not
                 switched on here: the tab says why instead of opening it. -->
            <RemoteAppNotice v-if="closedApp" :app="currentView" :reason="closedApp" />
            <AppEmbed
                v-if="(preloadedViews.has('talk') || currentView === 'talk') && resources.talk"
                v-show="currentView === 'talk'"
                :key="'talk-embed-' + talkCallNonce"
                :url="talkUrl"
                :show-bar="false"
                :intercept-file-links="true"
                link-self-type="talk"
                :label="t('teamhub', 'Chat')"
                @loaded="onEmbedLoaded('talk')"
                @open-target="onEmbedOpenTarget" />
            <AppEmbed
                v-if="((preloadedViews.has('files') || currentView === 'files') && resources.files) || filesEmbedFileUrl"
                v-show="currentView === 'files'"
                :url="filesUrl"
                :show-bar="false"
                :collab-sidebar="!isMobile"
                :intercept-file-links="true"
                :track-location="currentView === 'files'"
                link-self-type="file"
                :label="t('teamhub', 'Files')"
                @navigate="embedFrameUrls.files = $event"
                @loaded="onEmbedLoaded('files')"
                @open-target="onEmbedOpenTarget" />
            <!--
                Calendar tab (v4.6.20) — TeamHub's own grid, hosted inside
                AppEmbed so the toolbar is the same component every other tab
                uses. No `url` is passed, which is what removes "Open in new
                tab": there is no external page behind this view any more. The
                iframe it replaces could only show one calendar by pointing at
                the public share route, which required publishing every team
                calendar to the internet.
            -->
            <AppEmbed
                v-if="(preloadedViews.has('calendar') || currentView === 'calendar') && !resources.unavailable?.calendar"
                v-show="currentView === 'calendar'"
                ref="calendarEmbed"
                :hosted="true"
                :label="t('teamhub', 'Calendar')"
                :embed-actions="calendarEmbedActions"
                :embed-selects="calendarEmbedSelects"
                @action="onCalendarEmbedAction"
                @select="onCalendarEmbedSelect"
                @reload="reloadCalendarGrid">
                <TeamCalendarGrid
                    ref="calendarGrid"
                    :team-id="currentTeamId"
                    :view="calendarView"
                    :date="calendarDate"
                    :has-calendar="(resources.calendar || []).length > 0"
                    :busy-times="!$store.state.currentTeamIsRemote" />
            </AppEmbed>
            <AppEmbed
                v-if="(preloadedViews.has('deck') || currentView === 'deck') && resources.deck && resources.deck.length > 0"
                v-show="currentView === 'deck'"
                :url="deckUrl"
                :show-bar="false"
                :intercept-file-links="true"
                :track-location="currentView === 'deck'"
                link-self-type="deck"
                :label="t('teamhub', 'Deck')"
                @navigate="embedFrameUrls.deck = $event"
                @loaded="onEmbedLoaded('deck')"
                @open-target="onEmbedOpenTarget" />

            <!-- Collectives tab (v4.3.5) — iframes the team's collective.
                 Labelled "Wiki" from 4.3.5 until 4.6.9, when the whole
                 surface went back to the app's own name.

                 v4.8.8 — the page rail sits beside the frame. The embed
                 strips NC's app navigation, and in Collectives that
                 navigation is the page tree, so without this the tab shows
                 one page and no way to reach another. v-if/v-show moved up
                 to the wrapper so preloading still works exactly as before. -->
            <div
                v-if="(preloadedViews.has('collectives') || currentView === 'collectives') && collectivesConfig?.collectives_enabled"
                v-show="currentView === 'collectives'"
                class="th-collectives-tab">
                <CollectivesPageRail
                    ref="collectivesRail"
                    :team-id="currentTeamId"
                    :active-url="collectivesFrameUrl"
                    @open="onCollectivePageOpen"
                    @create="openCreateWikiPage" />
                <AppEmbed
                    ref="collectivesEmbed"
                    :url="collectivesUrl"
                    :show-bar="false"
                    :intercept-file-links="true"
                    :track-location="currentView === 'collectives'"
                    link-self-type="collectives"
                    :label="t('teamhub', 'Collectives')"
                    class="th-collectives-tab__frame"
                    @navigate="collectivesFrameUrl = $event"
                    @loaded="onEmbedLoaded('collectives')"
                    @open-target="onEmbedOpenTarget" />
            </div>

            <!-- Presence tab — rendered when module is enabled globally AND for this team -->
            <TeamPresenceView
                v-if="currentView === 'presence' && presenceModuleEnabled && presenceConfig.presence_enabled"
                :team-id="currentTeamId"
                :hide-reasons="presenceConfig.hide_reasons" />

            <!-- Roster tab — the same double gate as People (v4.13.67) -->
            <TeamRosterView
                v-if="currentView === 'roster' && presenceModuleEnabled && presenceConfig.presence_enabled && presenceConfig.shifts_enabled"
                :team-id="currentTeamId"
                :current-user-id="currentUid" />

            <!-- Decisions tab — rendered when module is enabled globally AND for this team -->
            <TeamDecisionsView
                v-if="currentView === 'decisions' && decisionsModuleEnabled && decisionsConfig.decisions_enabled"
                @propose-decision="openCompose" />

            <!-- Services tab (v4.10.41) — the service team's services and the
                 service builder on the whole tab. -->
            <!-- v4.11.7 — two panes: the team's services, and the desk's
                 request grid. `ServiceTeamTabView` owns the switch. -->
            <div v-if="currentView === 'services' && serviceDeskConfig.isServiceTeam" class="teamhub-services-tab">
                <ServiceTeamTabView />
            </div>

            <!-- Timeline tab — Advanced-mode projects get the Planning-phase
                 swimlane view (Session 3): a native Vue component with Deck
                 stacks as workstream lanes, instead of the classic
                 source-banded Timeline iframe below. -->
            <ProjectSwimlaneView
                v-if="(preloadedViews.has('timeline') || currentView === 'timeline') && currentTeamId && isAdvancedProject"
                v-show="currentView === 'timeline'" />

            <!-- Timeline tab (Basic-mode teams) — visual timeline of Calendar, Deck and
                 Decisions events. Uses the same AppEmbed iframe pattern as
                 Talk/Files/Calendar/Deck, with controls (period nav, view-mode dropdown,
                 source toggles) rendered in the embed bar exactly like Calendar's
                 pattern — the iframe itself holds no control UI, only the rendered
                 timeline canvas.
                 preload=false: the page fetches its own data, no need to warm it up. -->
            <AppEmbed
                v-else-if="(preloadedViews.has('timeline') || currentView === 'timeline') && currentTeamId"
                v-show="currentView === 'timeline'"
                ref="timelineEmbed"
                :url="timelineUrl"
                :label="t('teamhub', 'Timeline')"
                :embed-actions="timelineEmbedActions"
                :embed-selects="timelineEmbedSelects"
                :embed-menu="timelineEmbedMenu"
                @action="onTimelineEmbedAction"
                @select="onTimelineEmbedSelect"
                @menu-toggle="onTimelineEmbedMenuToggle"
                @loaded="onEmbedLoaded('timeline')" />

            <!-- Budget tab — Advanced-mode projects only. Per-lane
                 view_min_level filters visible lanes server-side; the tab is
                 registered for every Advanced project (owner can toggle a
                 lane's visibility down to admin-only from Manage Team). -->
            <ProjectBudgetView
                v-if="(preloadedViews.has('budget') || currentView === 'budget') && currentTeamId && isAdvancedProject"
                v-show="currentView === 'budget'"
                @open-project-settings="openManageTeam" />

            <!-- Time investment tab (v3.96.0) — Advanced-mode projects only.
                 timeConfig.can_view_time is precomputed server-side (role
                 floor OR project-member row). -->
            <ProjectTimeView
                v-if="(preloadedViews.has('time') || currentView === 'time') && currentTeamId && isAdvancedProject"
                v-show="currentView === 'time'"
                @open-project-settings="openManageTeam" />

            <!-- External menu_item integrations — preloaded by registry_id -->
            <template v-for="menuItem in externalMenuItems">
                <AppEmbed
                    v-if="(preloadedViews.has('ext-' + menuItem.registry_id) || currentView === 'ext-' + menuItem.registry_id) && menuItem.iframe_url"
                    v-show="currentView === 'ext-' + menuItem.registry_id"
                    :key="'ext-canvas-' + menuItem.registry_id"
                    :url="menuItemUrl(menuItem)"
                    :label="menuItem.title" />
            </template>

            <!-- Integration-package tabs (v4.13.23) — keyed by capability id.
                 Their URL arrives from the server with TeamHub's own verified
                 team id already appended, so there is no client-side
                 equivalent of menuItemUrl() here: the team id a tab is scoped
                 to is decided by the membership check that produced the list,
                 not by anything this component can influence. -->
            <template v-for="tab in packageTabs">
                <AppEmbed
                    v-if="(preloadedViews.has('pkgtab-' + tab.cap_id) || currentView === 'pkgtab-' + tab.cap_id) && tab.url"
                    v-show="currentView === 'pkgtab-' + tab.cap_id"
                    :key="'pkgtab-canvas-' + tab.cap_id"
                    :url="tab.url"
                    :label="tab.title" />
            </template>

            <!-- NC-relative web link tabs — shown in an iframe like built-in apps -->
            <template v-for="tab in ncRelativeLinkTabs">
                <AppEmbed
                    v-if="preloadedViews.has(tab.key) || currentView === tab.key"
                    v-show="currentView === tab.key"
                    :key="'link-canvas-' + tab.key"
                    :url="linkEmbedUrl(tab.url)"
                    :label="tab.label" />
            </template>
        </div>

        <!-- ── Modals ─────────────────────────────────────────────── -->
        <ManageLinksModal v-if="showManageLinks" @close="showManageLinks = false" />

        <!-- ── Multi-resource picker: Deck ──────────────────────────── -->
        <NcDialog
            v-if="showDeckPicker"
            :name="t('teamhub', 'Choose a board')"
            :open="showDeckPicker"
            @update:open="showDeckPicker = false">
            <div class="teamhub-resource-picker">
                <button
                    v-for="board in resources.deck"
                    :key="board.board_id"
                    class="teamhub-resource-picker__item"
                    @click="pickDeckBoard(board)">
                    <span
                        class="teamhub-resource-picker__color"
                        :style="{ background: board.color || 'var(--color-primary)' }"
                        aria-hidden="true" />
                    <span class="teamhub-resource-picker__name">{{ board.name }}</span>
                </button>
            </div>
        </NcDialog>

        <!-- ── Multi-resource picker: Calendar ──────────────────────── -->
        <NcDialog
            v-if="showCalendarPicker"
            :name="t('teamhub', 'Choose a calendar')"
            :open="showCalendarPicker"
            @update:open="showCalendarPicker = false">
            <div class="teamhub-resource-picker">
                <button
                    v-for="cal in resources.calendar"
                    :key="cal.id"
                    class="teamhub-resource-picker__item"
                    @click="pickCalendar(cal)">
                    <span class="teamhub-resource-picker__name">{{ cal.name }}</span>
                </button>
            </div>
        </NcDialog>

        <NcDialog
            v-if="showCreatePage"
            :name="t('teamhub', 'Create page')"
            :open="true"
            @update:open="showCreatePage = false">
            <template #default>
                <p class="teamhub-pages-hint">
                    {{ t('teamhub', 'The new page will be created inside the team folder in Intravox.') }}
                </p>
                <NcTextField
                    v-model="newPageTitle"
                    :label="t('teamhub', 'Page title')"
                    :placeholder="t('teamhub', 'Enter a title for the new page')"
                    autofocus
                    @keyup.enter="submitCreatePage" />
            </template>
            <template #actions>
                <NcButton variant="tertiary" @click="showCreatePage = false">
                    {{ t('teamhub', 'Cancel') }}
                </NcButton>
                <NcButton variant="primary" :disabled="!newPageTitle.trim() || creatingPage" @click="submitCreatePage">
                    <template #icon><NcLoadingIcon v-if="creatingPage" :size="ICON_BODY" /></template>
                    {{ t('teamhub', 'Create') }}
                </NcButton>
            </template>
        </NcDialog>

        <!-- Wiki (Collectives) page create modal (v4.3.9). On success the
             Wiki iframe tab opens on the new page via collectivesEmbedPageUrl. -->
        <NcDialog
            v-if="showCreateWikiPage"
            :name="t('teamhub', 'Create Collectives page')"
            :open="true"
            @update:open="showCreateWikiPage = false">
            <template #default>
                <p class="teamhub-pages-hint">
                    {{ t('teamhub', 'The new page will be created inside the team\'s collective in Collectives.') }}
                </p>
                <NcTextField
                    v-model="newWikiPageTitle"
                    :label="t('teamhub', 'Page title')"
                    :placeholder="t('teamhub', 'Enter a title for the new page')"
                    autofocus
                    @keyup.enter="submitCreateWikiPage" />
            </template>
            <template #actions>
                <NcButton variant="tertiary" @click="showCreateWikiPage = false">
                    {{ t('teamhub', 'Cancel') }}
                </NcButton>
                <NcButton variant="primary" :disabled="!newWikiPageTitle.trim() || creatingWikiPage" @click="submitCreateWikiPage">
                    <template #icon><NcLoadingIcon v-if="creatingWikiPage" :size="ICON_BODY" /></template>
                    {{ t('teamhub', 'Create') }}
                </NcButton>
            </template>
        </NcDialog>

        <NcDialog
            v-if="showDeletePage"
            :name="t('teamhub', 'Delete page')"
            :open="true"
            @update:open="showDeletePage = false">
            <template #default>
                <p class="teamhub-pages-hint">
                    {{ t('teamhub', 'Select a sub-page to delete. This cannot be undone.') }}
                </p>
                <div class="teamhub-page-delete-list">
                    <p v-if="pagesData.subPages.length === 0" class="teamhub-pages-hint teamhub-pages-hint--tight">
                        {{ t('teamhub', 'No sub-pages to delete. The main team page can only be removed by disabling the Pages app for this team.') }}
                    </p>
                    <NcRadioGroup
                        v-else
                        :model-value="deletePageTarget ? String(deletePageTarget.uniqueId) : ''"
                        :label="t('teamhub', 'Sub-page to delete')"
                        hide-label
                        @update:model-value="selectDeletePage">
                        <!-- v4.22.16: NcRadioGroup (design guide § Checkboxes
                             and radio buttons). The hand-rolled rows hid their
                             radios with display: none, so the list could not
                             be reached by keyboard. -->
                        <NcCheckboxRadioSwitch
                            v-for="page in pagesData.subPages"
                            :key="page.uniqueId"
                            :value="String(page.uniqueId)">
                            {{ page.title }}
                        </NcCheckboxRadioSwitch>
                    </NcRadioGroup>
                </div>
            </template>
            <template #actions>
                <NcButton variant="tertiary" @click="showDeletePage = false">{{ t('teamhub', 'Cancel') }}</NcButton>
                <NcButton variant="error" :disabled="!deletePageTarget || deletingPage" @click="submitDeletePage">
                    <template #icon><NcLoadingIcon v-if="deletingPage" :size="ICON_BODY" /></template>
                    {{ t('teamhub', 'Delete') }}
                </NcButton>
            </template>
        </NcDialog>

        <InviteMemberModal v-if="showInviteModal" :team-id="currentTeamId"
            @close="showInviteModal = false"
            @invited="$store.dispatch('fetchMembers', currentTeamId)" />

        <AddEventModal v-if="showAddEvent"
            :team-id="currentTeamId"
            :calendars="resources.calendar || []"
            @close="showAddEvent = false; $refs.widgetGrid?.refreshCalendar(); $refs.calendarEmbed?.reload()" />

        <!-- v4.20.12 — licensed: every route here is hidden unlicensed, and
             POST /meetings refuses it; the guard covers a stale menu. -->
        <SuggestMeetingWizard v-if="licensed && (showAddMeeting || showSuggestMeeting)"
            :team-id="currentTeamId"
            :calendars="resources.calendar || []"
            :resources="resources"
            @created="$refs.widgetGrid?.refreshCalendar(); $refs.calendarEmbed?.reload()"
            @close="showAddMeeting = false; showSuggestMeeting = false" />

        <!-- v4.20.8 — Free room now (licensed), from the Upcoming events menu. -->
        <FreeRoomNowModal v-if="showFreeRoomNow"
            :team-id="currentTeamId"
            @booked="$refs.widgetGrid?.refreshCalendar(); $refs.calendarEmbed?.reload()"
            @close="showFreeRoomNow = false" />

        <DeleteEventsModal v-if="showDeleteEvents"
            :team-id="currentTeamId"
            :calendars="resources.calendar || []"
            @close="showDeleteEvents = false"
            @deleted="$refs.widgetGrid?.refreshCalendar(); $refs.calendarEmbed?.reload()" />

        <AddTaskModal v-if="showAddTask"
            :boards="resources.deck || []"
            @close="showAddTask = false"
            @created="$store.dispatch('fetchDeckTasks', resources.deck || [])" />

        <AddPersonalTaskModal v-if="showAddPersonalTask"
            :team-id="currentTeamId"
            @close="showAddPersonalTask = false"
            @created="$store.dispatch('fetchTeamTasks', currentTeamId)" />

        <!-- v4.9.15 — the Upcoming tasks header's "Create OpenProject work
             package". After a create both OpenProject surfaces are one row
             behind: the widget's list and the Project info counts. -->
        <!-- v4.13.9 — one modal, two modes. `work-package-id` of 0 is a
             create; anything else changes that work package, and the key
             makes Vue build a fresh instance per work package so the form
             is never seeded from the previous one. -->
        <AddOpenProjectWorkPackageModal v-if="showAddOpenProjectWorkPackage"
            :key="'op-wp-' + editOpenProjectWorkPackageId"
            :team-id="currentTeamId"
            :project-name="openProjectConfig?.project?.name || ''"
            :work-package-id="editOpenProjectWorkPackageId"
            @close="showAddOpenProjectWorkPackage = false"
            @created="$refs.widgetGrid?.refreshOpenProjectWork(); $refs.widgetGrid?.refreshOpenProject()"
            @updated="$refs.widgetGrid?.refreshOpenProjectWork(); $refs.widgetGrid?.refreshOpenProject()" />

        <!-- Shared compose-decision modal — triggered by widget header `+`
             and by TeamDecisionsView's Propose button. Since v4.5.42 it is the
             *only* way to propose a decision (the message composer's Decision
             type is gone), and the proposer chooses inside it whether to
             finalize immediately or leave the proposal open for discussion. -->
        <ComposeDecisionModal
            :open="composeDecisionOpen"
            :context-prefill="composeDecisionPrefill"
            @close="closeCompose"
            @decision-created="onDecisionCreatedFromCompose" />

    </div>
</template>

<script>
import { ICON_BODY } from '../constants/uiTokens.js'
import { mapState, mapGetters, mapActions, mapMutations } from 'vuex'
import { translate as t } from '@nextcloud/l10n'
import { formatIsoDate, toIsoDate } from '../lib/localDate.js'
import { generateUrl, getRootUrl } from '@nextcloud/router'
import { buildPageLink, embedPathFor } from '../lib/pageLink.js'
import axios from '@nextcloud/axios'
import { showError, showSuccess, showWarning, showConfirmation } from '@nextcloud/dialogs'
import { getCurrentUser } from '@nextcloud/auth'
import { NcButton, NcDialog, NcTextField, NcLoadingIcon, NcRadioGroup, NcCheckboxRadioSwitch } from '@nextcloud/vue'
import {
    buildAllTabDescriptors,
    isNcRelativeUrl,
    orderTabDescriptors,
} from '../lib/teamTabs.js'

import CalendarPlus from 'vue-material-design-icons/CalendarPlus.vue'
import CalendarRemove from 'vue-material-design-icons/CalendarRemove.vue'
import CalendarClock from 'vue-material-design-icons/CalendarClock.vue'
import ChevronLeft from 'vue-material-design-icons/ChevronLeft.vue'
import ChevronRight from 'vue-material-design-icons/ChevronRight.vue'
import CalendarToday from 'vue-material-design-icons/CalendarToday.vue'
import CalendarIcon from 'vue-material-design-icons/Calendar.vue'
import GavelIcon from 'vue-material-design-icons/Gavel.vue'
import CardTextIcon from 'vue-material-design-icons/CardText.vue'
import FilterVariant from 'vue-material-design-icons/FilterVariant.vue'
import Printer from 'vue-material-design-icons/Printer.vue'

import CollectivesPageRail from './CollectivesPageRail.vue'
import TeamBanner from './TeamBanner.vue'
import TeamNotices from './TeamNotices.vue'
import TeamTabBar from './TeamTabBar.vue'
import TeamWidgetGrid from './TeamWidgetGrid.vue'
import ActivityFeedView from './ActivityFeedView.vue'
import ManageLinksModal from './ManageLinksModal.vue'
import InviteMemberModal from './InviteMemberModal.vue'
import AddEventModal from './AddEventModal.vue'
import SuggestMeetingWizard from './SuggestMeetingWizard.vue'
import FreeRoomNowModal from './FreeRoomNowModal.vue'
import DeleteEventsModal from './DeleteEventsModal.vue'
import AddTaskModal from './AddTaskModal.vue'
import AddOpenProjectWorkPackageModal from './AddOpenProjectWorkPackageModal.vue'
import AddPersonalTaskModal from './AddPersonalTaskModal.vue'
import AppEmbed from './AppEmbed.vue'
import TeamCalendarGrid from './TeamCalendarGrid.vue'
import RemoteAppNotice from './RemoteAppNotice.vue'
import ProjectSwimlaneView from './ProjectSwimlaneView.vue'
import ProjectBudgetView from './ProjectBudgetView.vue'
import ProjectTimeView from './ProjectTimeView.vue'
import TeamPresenceView   from './TeamPresenceView.vue'
import TeamRosterView    from './TeamRosterView.vue'
import TeamDecisionsView  from './TeamDecisionsView.vue'
import { debounce } from '../lib/debounce.js'
import { unavailableReason } from '../lib/remoteApps.js'
import { talkConversationPath, talkMessageHash } from '../lib/talkChat.js'
import ServicesWidget     from './ServicesWidget.vue'
import ServiceTeamTabView from './services/ServiceTeamTabView.vue'
import ComposeDecisionModal from './ComposeDecisionModal.vue'
import ProjectPhaseStepper from './ProjectPhaseStepper.vue'
import ProjectPhaseGuide from './ProjectPhaseGuide.vue'
import ProjectCompassPanel from './ProjectCompassPanel.vue'
import ProjectSwimlanesModal from './ProjectSwimlanesModal.vue'
import ClosingArtifactModal from './ClosingArtifactModal.vue'
import ArchivePolicyWarningModal from './ArchivePolicyWarningModal.vue'


// ── Timeline date helpers (module-level — needed in data() before `this` exists) ──
function TeamView_startOfWeek(d) {
    const r = new Date(d)
    r.setHours(0, 0, 0, 0)
    r.setDate(r.getDate() - ((r.getDay() + 6) % 7)) // Monday
    return r
}
function TeamView_startOfMonth(d) {
    return new Date(d.getFullYear(), d.getMonth(), 1, 0, 0, 0, 0)
}
function TeamView_snapWindow(d, mode) {
    return mode === '1W' ? TeamView_startOfWeek(d) : TeamView_startOfMonth(d)
}
function TeamView_addPeriod(d, mode) {
    const r = new Date(d)
    if (mode === '1W') r.setDate(r.getDate() + 7)
    else if (mode === '1M') r.setMonth(r.getMonth() + 1)
    else if (mode === '3M') r.setMonth(r.getMonth() + 3)
    else r.setMonth(r.getMonth() + 6)
    return r
}
function TeamView_subPeriod(d, mode) {
    const r = new Date(d)
    if (mode === '1W') r.setDate(r.getDate() - 7)
    else if (mode === '1M') r.setMonth(r.getMonth() - 1)
    else if (mode === '3M') r.setMonth(r.getMonth() - 3)
    else r.setMonth(r.getMonth() - 6)
    return r
}

/**
 * Sequential warm-up of the app tabs (v4.10.11) — see schedulePreload().
 *
 * SETTLE: how long after a frame's `load` the next app may start. `load` is the
 * document and its scripts; the app still lists its folder / fetches its board
 * and paints, and that first render is what the gap is for.
 *
 * LOAD_TIMEOUT: the longest one frame may hold the queue. Alone, the Files app
 * loads in ~6 s on the test instance; a frame that has not loaded in ten is
 * blocked on something the queue cannot fix, and the others should not wait.
 *
 * NATIVE_GAP: a view TeamHub draws itself costs a paint, not a boot.
 */
const PRELOAD_SETTLE_MS = 600
const PRELOAD_LOAD_TIMEOUT_MS = 10000
const PRELOAD_NATIVE_GAP_MS = 300

// v4.20.2 — how often the Chat tab's unread badge asks Talk for the room's
// state while the page is visible. A minute: a badge is a nudge, not a live
// feed, and Talk's own tab does the live part once opened.
const TALK_STATUS_REFRESH_MS = 60000

/**
 * The date a pinned calendar event falls on, from the URL the backend built
 * for it (v4.6.20).
 *
 * Those URLs end `…/edit/sidebar/{objectId}/{recurrenceId}`, and the recurrence
 * id is the instance's start as a Unix timestamp — so the last path segment is
 * the date, and no extra field has to be threaded through the store to carry
 * it. Returns null rather than an Invalid Date when the URL is not that shape,
 * so the caller can leave the grid where it is instead of jumping to 1970.
 */
function TeamView_pinnedEventDate(ev) {
    const last = String(ev?.url || '').split('?')[0].split('/').filter(Boolean).pop()
    if (!/^\d+$/.test(last || '')) {
        return null
    }
    const ts = Number(last)
    // Seconds, not milliseconds. A plausibility floor keeps a stray small
    // number (an id that happens to be all digits) from reading as 1970.
    const d = new Date(ts * 1000)
    return Number.isNaN(d.getTime()) || d.getFullYear() < 2000 ? null : d
}

export default {
    name: 'TeamView',

    components: {
        NcButton, NcDialog, NcTextField, NcLoadingIcon, NcRadioGroup, NcCheckboxRadioSwitch,
        CalendarPlus, CalendarRemove, CalendarClock,
        ChevronLeft, ChevronRight, CalendarToday,
        CalendarIcon, GavelIcon, CardTextIcon, FilterVariant, Printer,
        TeamTabBar, TeamBanner, TeamNotices, TeamWidgetGrid, CollectivesPageRail,
        ActivityFeedView, ManageLinksModal, InviteMemberModal,
        AddEventModal, SuggestMeetingWizard, FreeRoomNowModal, DeleteEventsModal, AddTaskModal, AddPersonalTaskModal, AddOpenProjectWorkPackageModal, AppEmbed, RemoteAppNotice, TeamCalendarGrid, ProjectSwimlaneView, ProjectBudgetView, ProjectTimeView,
        TeamPresenceView,
        TeamRosterView,
        TeamDecisionsView,
        ServicesWidget,
        ServiceTeamTabView,
        ComposeDecisionModal,
        ProjectPhaseStepper,
        ProjectPhaseGuide,
        ProjectCompassPanel,
        ProjectSwimlanesModal,
        ClosingArtifactModal,
        ArchivePolicyWarningModal,
    },

    data() {
        return {
            ICON_BODY,
            gridLayout: [],
            userDefaultLayout: [],
            // v4.13.33 — true while this team's home comes from the cascade
            // (a default) rather than from an arrangement of the member's own.
            // The grid packs a cascaded layout to the widgets the team shows
            // and nothing saves the result; the first drag flips it to false.
            layoutIsDefault: false,
            // v4.13.34 — which wider defaults this viewer may write, and what
            // this team's own layout is doing to them. Both from the layout
            // bundle; see LayoutController's `canSetTeamDefault` and `teamPreset`.
            canSetTeamDefault: false,
            teamLayoutActionBusy: false,
            teamPreset: { mode: null, hasLayout: false, layout: null, updatedAt: null },
            orderedTabs: [],
            editMode: false,
            editingTeamPreset: false,
            teamLayoutDraftSnapshot: null,
            teamLayoutDraftTabOrderSnapshot: null,
            teamLayoutDraftWasDefault: false,
            // A team-admin publish is not a personal layout edit. Do not let
            // the editMode watcher save a stale personal arrangement on exit.
            skipNextPersonalLayoutSave: false,
            layoutLoaded: false,
            // Team id the configured default tab has already been applied for
            // this open. Reset on team change so each fresh open re-applies.
            defaultTabAppliedFor: null,
            _debouncedSave: null,
            _debouncedUserSave: null,
            // ── Viewport flags ────────────────────────────────────────
            // isMobile: phone (≤768px any) OR tablet portrait (≤1024px portrait)
            //   → single-canvas layout with icon bar
            // isTablet: landscape ≤1200px AND NOT mobile
            //   → 60/40 split: message stream left, widget column right
            // Neither flag true → full desktop grid layout (unchanged)
            isMobile: false,
            isTablet: false,
            _mobileMql: null,
            _mobileMqlHandler: null,
            _tabletMql: null,
            _tabletMqlHandler: null,
            showManageLinks:     false,
            pagesData:          { teamPage: null, subPages: [], teamhubRoot: null, allPages: [] },
            // v4.3.5 — Wiki (Collectives) resolver cache; populated by the
            // unified Pages widget on first render via @collective-loaded so
            // the Wiki iframe tab can point at the team's own collective
            // without an extra fetch. Falls back to /apps/collectives/ index
            // when null.
            collectivesCollective: null,
            showCreatePage:     false,
            newPageTitle:       '',
            creatingPage:       false,
            showDeletePage:     false,
            deletingPage:       false,
            deletePageTarget:   null,
            // v4.3.9 — Wiki (Collectives) page-create modal state.
            // Where the Collectives iframe currently is, as AppEmbed reports
            // it (v4.8.8). Only the rail reads it, to mark the open page —
            // including a page reached by a link inside the page body, which
            // is navigation we never issued and would otherwise not see.
            collectivesFrameUrl: '',
            // v4.20.29 — where the Files and Deck frames are, the same way, so
            // a quick task made on one of those tabs links to the folder or
            // card on screen rather than to the tab's starting page.
            embedFrameUrls: { files: '', deck: '' },
            showCreateWikiPage: false,
            newWikiPageTitle:   '',
            creatingWikiPage:   false,
            showInviteModal:     false,
            showAddEvent:        false,
            // showSuggestMeeting is the legacy approver-meeting flow
            // (TeamDecisionsView opens the wizard with lockAttendees=true).
            // showAddMeeting is the new widget action (full Add Meeting wizard).
            // Both render the same SuggestMeetingWizard component.
            showSuggestMeeting:  false,
            showAddMeeting:      false,
            showFreeRoomNow:     false,
            showDeleteEvents:    false,
            calendarView:        'dayGridMonth',  // current calendar view mode
            calendarDate:        new Date(),      // current navigation date for the calendar iframe

            // Timeline tab state — mirrors the calendar pattern above. The
            // iframe itself holds no control state; all of it lives here and
            // drives timelineUrl, which the AppEmbed reload() call re-navigates to.
            timelineViewMode:    '1W',             // '1W' | '1M' | '3M' | '6M'
            timelineWindowStart: TeamView_startOfWeek(new Date()),
            timelineSources:     { calendar: true, decisions: true, deck: true, messages: true },
            // Connector overlays — all enabled by default (v3.78.9, per
            // Justin): showing every connector line alongside every source
            // and sub-filter maximizes how many dependencies/relationships
            // are visible on the timeline at once.
            //
            // Decision↔task connector (v3.78.5).
            timelineShowLinks:   true,
            // Deck card-dependency connector (v3.78.8) — NC 34 / Deck 1.18+
            // only. Harmless to default true on older installs: the toggle
            // itself only ever appears in the filter menu when
            // cardDependenciesSupported is true (see timelineEmbedMenu), and
            // with no meta.blockedByCardIds present anywhere there's simply
            // nothing for it to draw.
            timelineShowDepLinks: true,
            // Message↔decision connector (v3.78.9) — arrow from a
            // messageType='decision' post's chip to the decision's
            // "proposed" chip it announced.
            timelineShowMsgLinks: true,
            // Per-source sub-filter selections. All enabled by default
            // (v3.78.9, per Justin) — showing every lifecycle event
            // maximizes how many connector lines/dependencies are visible
            // at once. When both ends of a card's or decision's lifecycle
            // are visible the chips are connected with a thin bar so it
            // reads like a Gantt chart.
            timelineSubFilters: {
                deck:      { created: true, due: true, completed: true },
                decisions: { proposed: true, decided: true },
            },
            showAddTask:         false,
            // Multi-resource picker state (§10.1)
            showDeckPicker:      false,
            showCalendarPicker:  false,
            selectedCalendar:    null,   // { id, name } — set when picker chooses
            showAddPersonalTask: false,
            showAddOpenProjectWorkPackage: false,
            // v4.13.9 — 0 means create; a work package id means change it.
            editOpenProjectWorkPackageId: 0,
            // Compose-decision modal (Session A) — opened by widget header `+`
            // and by TeamDecisionsView's Propose button. Single instance.
            composeDecisionOpen: false,
            // v4.11.42 — markdown seeded into the composer's Context field,
            // or '' for the normal empty composer. Cleared on close so the
            // next *Propose decision* click opens a blank one.
            composeDecisionPrefill: '',
            // Project-owner onboarding (v3.90.x) — controls ProjectPhaseGuide visibility.
            showProjectGuide: false,
            // v3.98.2 — Planning-phase workstreams modal (opened from Compass).
            showSwimlanesModal: false,
            // v3.99.0 — Closing-phase modals (opened from Compass).
            showClosingArtifactModal: false,
            showArchivePolicyModal: false,
            widgetDynamicActions: {},
            // Set of view keys whose iframe has been rendered at least once.
            // Once a view is in this set the AppEmbed is kept in the DOM
            // (v-show) rather than destroyed, so tab switches are instant.
            preloadedViews: new Set(),
            // v4.20.5 — bumped by Meet now / Join call (startTeamCall). It is
            // the Talk frame's key and adds `#direct-call` to its URL, so the
            // frame loads afresh and Talk joins the call on arrival.
            talkCallNonce: 0,
            // Pending preload timers, cleared on re-schedule and on unmount.
            // The queue itself (`_preloadQueue`), the frames that have loaded
            // (`_loadedEmbeds`) and the view being waited on
            // (`_preloadAwaiting`) are plain instance fields set up by
            // schedulePreload() — not reactive, nothing renders from them.
            _preloadTimers: [],
            // Presence module — per-team config loaded from store (B3/B4)
        }
    },

    computed: {
        /**
         * The signed-in uid, for the roster's "may I drop this shift myself"
         * test. Read from @nextcloud/auth rather than threaded through the
         * store: it never changes for the life of the page.
         */
        currentUid() {
            return getCurrentUser()?.uid || ''
        },

        ...mapState([
            'currentTeamId', 'currentView', 'resources', 'webLinks', 'filesEmbedFileUrl', 'collectivesEmbedPageUrl',
            'calendarEmbedEvent', 'deckEmbedCardUrl', 'talkEmbedTarget',
            'members', 'loading', 'intravoxAvailable', 'teamWidgets', 'teamMenuItems',
            // v4.13.23 — the package model's tabs. A separate array from
            // teamMenuItems on purpose: see the store's own comment.
            'packageTabs',
            'selectedDeckBoard', 'presenceConfig', 'presenceModuleEnabled',
            // v4.20.12 — Add meeting is licensed.
            'licensed',
            'decisionsConfig', 'decisionsModuleEnabled',
            // v4.11.42 — { body, nonce } | null, set by the propose deep link.
            'decisionsComposePrefill',
            // v4.10.41 — the Services tab.
            'serviceDeskConfig',
            'timelineConfig', 'messagesConfig', 'collectivesConfig', 'budgetConfig', 'timeConfig', 'project', 'teamType',
            // Sidebar 3-dot action intent — TeamView consumes it after the
            // team's layout has loaded, then clears it.
            'dashboardConfig', 'dashboardLayoutRevision', 'pendingTeamAction',
            // v4.9.15 — the linked project's name for the create modal's title.
            'openProjectConfig',
        ]),
        ...mapGetters(['currentTeam', 'canManageLinks']),

        /**
         * Project Teams (v3.88.0) — true only for teams created from the Project
         * template in Advanced mode. Gates the phase stepper on the Home view.
         * Basic projects (and non-project teams) never show lifecycle UI.
         */
        isAdvancedProject() {
            return !!this.project?.isProject && this.project?.mode === 'advanced'
        },

        /**
         * Project-owner onboarding (v3.90.x) — same level-≥8 check as
         * TeamWidgetGrid's isTeamAdmin. Gates the phase-guide info button and
         * auto-popup: regular members can't act on "advance a phase" (that's
         * admin-gated server-side too), so showing them the guide would be
         * confusing rather than useful.
         */
        isTeamAdmin() {
            if (!this.members?.length) return false
            const uid = getCurrentUser()?.uid
            if (!uid) return false
            const m = this.members.find(m => m.userId === uid)
            return m && m.level >= 8
        },

        /**
         * v3.98.4 — level ≥ 4. Gate for the Project Compass panel — almost
         * every checklist item is admin-only, but Invite works from
         * moderator upward and this component's showInviteModal handler
         * is what the Compass emits into. Keeping the audience at
         * moderator+ instead of admin-only means Invite retains a useful
         * home for people at that level.
         */
        isTeamModerator() {
            if (!this.members?.length) return false
            const uid = getCurrentUser()?.uid
            if (!uid) return false
            const m = this.members.find(m => m.userId === uid)
            return m && m.level >= 4
        },

        /**
         * NC 34 / Deck 1.18+ only — whether deck_dependent_cards exists on
         * this install. Arrives bundled in timelineConfig (loaded once via
         * loadLayout(), well before the Timeline tab is even opened) rather
         * than a separate round-trip. Gates whether the "Deck card
         * dependencies" connector toggle appears in timelineEmbedMenu at
         * all (v3.78.8).
         */
        cardDependenciesSupported() {
            return !!this.timelineConfig?.card_dependencies_supported
        },

        /**
         * Why the open tab's app is closed here, or ''. A single file opened
         * from a link still has the Files embed: it may be anybody's file.
         */
        closedApp() {
            if (this.currentView === 'files' && this.filesEmbedFileUrl) return ''
            return unavailableReason(this.resources, this.currentView)
        },
        talkUrl() {
            const token = this.resources.talk?.token
            // Trailing slash on the no-token fallback for the same reason as
            // filesUrl below (GitHub #74) — a bare app root redirects, and a
            // redirected document is what Chromium blocks in an iframe.
            if (!token) {
                return generateUrl('/apps/spreed/')
            }
            // v4.20.5 — `#direct-call` is Talk's own "join the call on
            // arrival" (checked in Talk 25.0.8: MainView reads it once, when
            // the conversation view mounts, joins the call, starting one if
            // none runs, and clears the hash; its own event cards use it). Only
            // a fresh load reads it, which is why startTeamCall() also changes
            // the frame's key.
            // v4.20.22 — a thread row in the Communication widget opens that
            // thread (`?threadId=`); cleared again on leaving the tab.
            // v4.20.23 — a pinned message opens at the message
            // (`#message_{id}`, Talk's own quote links), which replaces the
            // call hash: the frame then routes in place, where Talk does not
            // read `#direct-call` anyway.
            const target = this.talkEmbedTarget
            const hash = target?.messageId
                ? talkMessageHash(target.messageId)
                : (this.talkCallNonce > 0 ? '#direct-call' : '')
            return generateUrl(talkConversationPath(token, target?.threadId)) + hash
        },
        /**
         * v4.20.29 — the address of what is on screen, for the quick task at
         * the end of the tab bar: the team, the tab, and for an embedded app
         * the page inside it. `embedPathFor` keeps only a path inside the app
         * that tab hosts; anything else falls back to the tab itself.
         */
        quickTaskLink() {
            const view = this.currentView
            const frame = view === 'collectives' ? this.collectivesFrameUrl : this.embedFrameUrls[view]
            return buildPageLink(generateUrl('/apps/teamhub/'), {
                view: 'team',
                teamId: this.currentTeamId,
                tab: view,
                embedPath: embedPathFor(view, frame, getRootUrl()) || '',
            })
        },

        filesUrl() {
            // A file widget may have requested a specific file be embedded
            // (opened in-app rather than a new tab). When set, that wins; it is
            // cleared by SET_VIEW when the user leaves the files view.
            if (this.filesEmbedFileUrl) {
                return this.filesEmbedFileUrl
            }
            const path = this.resources.files?.path || '/'
            // The trailing slash is load-bearing (GitHub #74). `/apps/files`
            // is not the canonical route — the server answers it with a 301 to
            // `/apps/files/`, and Chromium refuses to render the *redirected*
            // document inside an iframe ("This content is blocked. Contact the
            // site owner to fix the issue"), even though `X-Frame-Options:
            // SAMEORIGIN` and `frame-ancestors 'self'` both allow it and no CSP
            // violation is reported. Asking for the canonical URL up front means
            // there is no redirect left to block. Direct browser access and a
            // new tab were never affected, which is what made this look like a
            // proxy or CSP problem for the reporter rather than a URL problem.
            // v4.6.25 — this is now the only place the team-folder URL is
            // built. TeamWidgetGrid used to carry its own copy for the File
            // Center's "open folder" link; that link opens this view instead.
            return generateUrl('/apps/files/') + '?dir=' + encodeURIComponent(path)
        },
        // v4.6.20 — `calendarUrl()` was removed with the iframe it fed. It chose
        // between `/apps/calendar/p/{public_token}/…` and the plain user route,
        // and that choice is the whole reason team calendars were published
        // publicly: the token route was the only way to show one calendar. The
        // grid renders the team's events directly, so there is no URL to build
        // and no share to publish. `TeamCalendarGrid` receives `calendarView`
        // and `calendarDate` as props instead.

        /**
         * Human-readable label shown in the embed bar between prev/next buttons.
         * Format varies by view:
         *   Month / list-month  → "June 2026"
         *   Week / list-week    → "2–8 Jun 2026"
         *   Day / list-day      → "Mon 2 Jun 2026"
         */
        calendarDateLabel() {
            const d = this.calendarDate
            const view = this.calendarView
            // These are calendar *positions* built by local arithmetic, not
            // instants off the wire — the label has to name the day the grid
            // is showing. So they go through the floating-date path (which is
            // zone-immune) rather than the viewer's zone, which could shift
            // a locally-built midnight onto the previous day.
            if (view === 'dayGridMonth' || view === 'listMonth') {
                return formatIsoDate(toIsoDate(d), { month: 'long', year: 'numeric' })
            }
            if (view === 'timeGridDay' || view === 'listDay') {
                return formatIsoDate(toIsoDate(d), { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' })
            }
            // Week views — show Mon–Sun range
            const startOfWeek = new Date(d)
            const dow = d.getDay() // 0=Sun
            const diff = (dow === 0 ? -6 : 1 - dow) // shift to Monday
            startOfWeek.setDate(d.getDate() + diff)
            const endOfWeek = new Date(startOfWeek)
            endOfWeek.setDate(startOfWeek.getDate() + 6)
            const startFmt = formatIsoDate(toIsoDate(startOfWeek), { day: 'numeric', month: 'short' })
            const endFmt   = formatIsoDate(toIsoDate(endOfWeek), { day: 'numeric', month: 'short', year: 'numeric' })
            return `${startFmt} – ${endFmt}`
        },

        /**
         * Action buttons injected into the calendar AppEmbed bar.
         * Prev / date label / next / Today, then Add event, Delete events, optionally Suggest.
         */
        calendarEmbedActions() {
            // Each action provides:
            //   label      — full descriptive name; used for tooltip + aria-label
            //   shortLabel — one-verb visible label under the icon (3.81.10).
            //                Defaults to label when not set (Previous/Next/Today —
            //                already single words).
            return [
                {
                    id:    'cal-prev',
                    // TRANSLATORS: button to navigate to the previous month/week/day in the calendar embed
                    label: t('teamhub', 'Previous'),
                    icon:  ChevronLeft,
                },
                {
                    id:      'cal-date-label',
                    label:   this.calendarDateLabel,
                    icon:    null,
                    isLabel: true,
                },
                {
                    id:    'cal-next',
                    // TRANSLATORS: button to navigate to the next month/week/day in the calendar embed
                    label: t('teamhub', 'Next'),
                    icon:  ChevronRight,
                },
                {
                    id:    'cal-today',
                    // TRANSLATORS: button to jump back to today in the calendar embed
                    label: t('teamhub', 'Today'),
                    icon:  CalendarToday,
                },
                // v4.22.19 (DESIGN §2.327) — a team another server owns: its
                // calendar is the person's federated copy, edited in Calendar
                // itself; these write to the owner's calendar and are hidden.
                ...(this.resources?.remote ? [] : this.calendarWriteActions),
            ]
        },

        /** The calendar bar's write actions, for a team owned on this server. */
        calendarWriteActions() {
            return [
                {
                    id:         'add-event',
                    // TRANSLATORS: tooltip / accessible name for the add-event button in the calendar toolbar
                    label:      t('teamhub', 'Add event'),
                    // TRANSLATORS: short visible label under the add-event icon; single verb (full label is on hover/screen-reader)
                    shortLabel: t('teamhub', 'Add'),
                    icon:       CalendarPlus,
                },
                {
                    id:         'delete-events',
                    // TRANSLATORS: tooltip / accessible name for the delete-events button in the calendar toolbar
                    label:      t('teamhub', 'Delete events'),
                    // TRANSLATORS: short visible label under the delete-events icon; single verb (full label is on hover/screen-reader)
                    shortLabel: t('teamhub', 'Remove'),
                    icon:       CalendarRemove,
                },
                // v4.20.12 — opens the full Add meeting wizard, which is licensed.
                ...(this.licensed && this.presenceModuleEnabled && this.presenceConfig.presence_enabled
                    ? [{
                        id:         'suggest-meeting',
                        // TRANSLATORS: tooltip / accessible name for the suggest-meeting-times button in the calendar toolbar
                        label:      t('teamhub', 'Suggest meeting times'),
                        // TRANSLATORS: short visible label under the suggest-meeting-times icon; single verb (full label is on hover/screen-reader)
                        shortLabel: t('teamhub', 'Suggest'),
                        icon:       CalendarClock,
                    }]
                    : []),
            ]
        },

        /**
         * Select dropdowns injected into the calendar AppEmbed bar.
         * Allows the user to switch between calendar views.
         */
        calendarEmbedSelects() {
            return [
                {
                    id:    'calendar-view',
                    // TRANSLATORS: aria-label for the calendar view selector dropdown in the embed bar
                    label: t('teamhub', 'Calendar view'),
                    value: this.calendarView,
                    options: [
                        { value: 'dayGridMonth', label: t('teamhub', 'Month') },
                        { value: 'timeGridWeek', label: t('teamhub', 'Week') },
                        { value: 'timeGridDay',  label: t('teamhub', 'Day') },
                        { value: 'listMonth',    label: t('teamhub', 'List (month)') },
                        { value: 'listWeek',     label: t('teamhub', 'List (week)') },
                        { value: 'listDay',      label: t('teamhub', 'List (day)') },
                    ],
                },
            ]
        },
        deckUrl() {
            // v4.5.9 — one-shot card deep-link from the upcoming-tasks widget,
            // cleared by SET_VIEW on leaving the deck tab.
            if (this.deckEmbedCardUrl) {
                return this.deckEmbedCardUrl
            }
            const board = this.selectedDeckBoard || (this.resources.deck && this.resources.deck[0])
            return generateUrl('/apps/deck') + (board ? '/#/board/' + board.board_id : '/')
        },

        /**
         * URL of the Wiki (Collectives) iframe tab (v4.3.5). Resolves to the
         * team's own collective when the widget has cached it via
         * @collective-loaded; otherwise falls back to Collectives' index page
         * so the tab still renders instead of showing a blank iframe. The
         * widget always fires before the tab is opened (mounted with the
         * layout), so the fallback is only hit on the first render race.
         *
         * v4.3.9 — one-shot deep-link precedence: when the store has a
         * pending collectivesEmbedPageUrl (set by "Create Wiki page"), it
         * wins so the iframe opens directly on the new page. Cleared by
         * SET_VIEW when the user navigates away.
         */
        collectivesUrl() {
            // v4.3.11 — wrap the deep-link with generateUrl too. Backend
            // returns a relative path ('/apps/collectives/…?fileId=…');
            // installs with URL rewriting disabled need the index.php
            // prefix generateUrl adds. Without this the iframe silently
            // top-navigated on some NC setups instead of loading in place.
            if (this.collectivesEmbedPageUrl) {
                return generateUrl(this.collectivesEmbedPageUrl)
            }
            return this.collectivesCollective?.url
                ? generateUrl(this.collectivesCollective.url)
                : generateUrl('/apps/collectives/')
        },

        /**
         * URL of the standalone timeline iframe page served by PageController::timeline().
         * Encodes the current view mode, window start, and active sources as query
         * params so the page (and its external script, see vite entry 'timeline')
         * can render the correct window without needing any control UI of its own —
         * all controls live in the AppEmbed bar, exactly like the Calendar tab.
         */
        timelineUrl() {
            if (!this.currentTeamId) return ''
            const fromTs = Math.floor(this.timelineWindowStart.getTime() / 1000)
            const activeSources = Object.keys(this.timelineSources).filter(k => this.timelineSources[k])

            // Compute active sub-filters as a flat comma list of "<source>:<type>"
            // pairs. The iframe parses this into the same nested boolean
            // structure we have here and filters chips client-side.
            const subPairs = []
            for (const [src, types] of Object.entries(this.timelineSubFilters)) {
                for (const [type, on] of Object.entries(types)) {
                    if (on) subPairs.push(src + ':' + type)
                }
            }

            const params = new URLSearchParams({
                view: this.timelineViewMode,
                from: String(fromTs),
                sources: activeSources.join(','),
                sub: subPairs.join(','),
                links: this.timelineShowLinks ? '1' : '0',
                depLinks: this.timelineShowDepLinks ? '1' : '0',
                msgLinks: this.timelineShowMsgLinks ? '1' : '0',
            })
            return generateUrl('/apps/teamhub/timeline/' + this.currentTeamId) + '?' + params.toString()
        },

        /** Human-readable period label, mirroring calendarDateLabel's pattern. */
        timelinePeriodLabel() {
            const start = this.timelineWindowStart
            const end   = new Date(TeamView_addPeriod(start, this.timelineViewMode).getTime() - 1)
            // Calendar positions, same as calendarDateLabel — floating-date
            // path, not the viewer's zone.
            if (this.timelineViewMode === '1W') {
                const startFmt = formatIsoDate(toIsoDate(start), { day: 'numeric', month: 'short' })
                const endFmt   = formatIsoDate(toIsoDate(end), { day: 'numeric', month: 'short', year: 'numeric' })
                return `${startFmt} – ${endFmt}`
            }
            if (this.timelineViewMode === '1M') {
                return formatIsoDate(toIsoDate(start), { month: 'long', year: 'numeric' })
            }
            const startFmt = formatIsoDate(toIsoDate(start), { month: 'short', year: 'numeric' })
            const endFmt   = formatIsoDate(toIsoDate(end), { month: 'short', year: 'numeric' })
            return `${startFmt} – ${endFmt}`
        },

        /** Prev / date label / next / Today — identical pattern to calendarEmbedActions. */
        timelineEmbedActions() {
            return [
                {
                    id:    'tl-prev',
                    // TRANSLATORS: button to navigate to the previous period in the timeline embed
                    label: t('teamhub', 'Previous'),
                    icon:  ChevronLeft,
                },
                {
                    id:      'tl-date-label',
                    label:   this.timelinePeriodLabel,
                    icon:    null,
                    isLabel: true,
                },
                {
                    id:    'tl-next',
                    // TRANSLATORS: button to navigate to the next period in the timeline embed
                    label: t('teamhub', 'Next'),
                    icon:  ChevronRight,
                },
                {
                    id:    'tl-today',
                    // TRANSLATORS: button to jump back to today in the timeline embed
                    label: t('teamhub', 'Today'),
                    icon:  CalendarToday,
                },
                {
                    id:    'tl-print',
                    // TRANSLATORS: button to print the timeline view only (without surrounding NC/TeamHub chrome)
                    label: t('teamhub', 'Print timeline'),
                    icon:  Printer,
                },
            ]
        },

        /** View-mode dropdown — same UI pattern as calendarEmbedSelects. */
        timelineEmbedSelects() {
            return [
                {
                    id:    'timeline-view',
                    // TRANSLATORS: aria-label for the timeline period-length selector dropdown in the embed bar
                    label: t('teamhub', 'Timeline period'),
                    value: this.timelineViewMode,
                    options: [
                        { value: '1W', label: t('teamhub', '1 week') },
                        { value: '1M', label: t('teamhub', '1 month') },
                        { value: '3M', label: t('teamhub', '3 months') },
                        { value: '6M', label: t('teamhub', '6 months') },
                    ],
                },
            ]
        },

        /**
         * Filter dropdown — single button in the embed bar that opens an
         * NcActions popover. Two-level structure: top-level source toggles,
         * each followed by sub-filter checkboxes for that source's event
         * types. Sub-filters are visually grouped under an NcActionCaption
         * showing the source name. Disabled when the parent source is off.
         *
         * Default sub-filter state (set in data()) emits only the "resolved"
         * events: Deck due+completed, Decisions decided. Enabling created or
         * proposed adds a second chip per item and the timeline draws a
         * connecting bar between the two for Gantt-style readability.
         *
         * Each checkbox toggle emits 'menu-toggle' with the item id;
         * onTimelineEmbedMenuToggle dispatches based on prefix
         * (deck-*, decisions-*, or bare source name).
         */
        timelineEmbedMenu() {
            const sub = this.timelineSubFilters
            const items = [
                // Deck + its sub-filters
                { id: 'deck', label: t('teamhub', 'Deck'), active: this.timelineSources.deck },
                {
                    id: 'cap-deck', isCaption: true,
                    // TRANSLATORS: caption above the sub-filter checkboxes for Deck in the timeline filter menu
                    label: t('teamhub', '  Deck events'),
                },
                {
                    id: 'deck-created',
                    // TRANSLATORS: sub-filter — show "created" event chips for Deck cards on the timeline
                    label: t('teamhub', '  Created date'),
                    active: sub.deck.created,
                    disabled: !this.timelineSources.deck,
                },
                {
                    id: 'deck-due',
                    // TRANSLATORS: sub-filter — show "due" event chips for Deck cards on the timeline
                    label: t('teamhub', '  Due date'),
                    active: sub.deck.due,
                    disabled: !this.timelineSources.deck,
                },
                {
                    id: 'deck-completed',
                    // TRANSLATORS: sub-filter — show "completed" event chips for Deck cards on the timeline
                    label: t('teamhub', '  Completed date'),
                    active: sub.deck.completed,
                    disabled: !this.timelineSources.deck,
                },

                // Decisions + its sub-filters
                { id: 'decisions', label: t('teamhub', 'Decisions'), active: this.timelineSources.decisions },
                {
                    id: 'cap-decisions', isCaption: true,
                    // TRANSLATORS: caption above the sub-filter checkboxes for Decisions in the timeline filter menu
                    label: t('teamhub', '  Decisions events'),
                },
                {
                    id: 'decisions-proposed',
                    // TRANSLATORS: sub-filter — show "proposed" event chips for decisions on the timeline
                    label: t('teamhub', '  Proposed date'),
                    active: sub.decisions.proposed,
                    disabled: !this.timelineSources.decisions,
                },
                {
                    id: 'decisions-decided',
                    // TRANSLATORS: sub-filter — show "decided/approved" event chips for decisions on the timeline
                    label: t('teamhub', '  Approved date'),
                    active: sub.decisions.decided,
                    disabled: !this.timelineSources.decisions,
                },

                // Top-level source toggles — Messages and Calendar have no
                // sub-filters of their own (every post / every event always
                // shows), so they're bare checkboxes.
                { id: 'messages',  label: t('teamhub', 'Messages'),  active: this.timelineSources.messages  },
                { id: 'calendar',  label: t('teamhub', 'Calendar'),  active: this.timelineSources.calendar  },

                // Connector overlays — all on by default (v3.78.9). None of
                // these filter which chips appear; each draws a line between
                // two related chips that are already visible.
                {
                    id: 'cap-links', isCaption: true,
                    // TRANSLATORS: caption above the connector-overlay checkboxes in the timeline filter menu
                    label: t('teamhub', '  Connections'),
                },
                {
                    id: 'links',
                    // TRANSLATORS: toggle — draws an arrow between a decision and any Deck cards linked to it as tasks
                    label: t('teamhub', '  Decision ↔ task links'),
                    active: this.timelineShowLinks,
                },
                {
                    id: 'msgLinks',
                    // TRANSLATORS: toggle — draws an arrow from a decision-proposal stream post to the decision it announced
                    label: t('teamhub', '  Message ↔ decision links'),
                    active: this.timelineShowMsgLinks,
                },
                // Deck card-dependency connector overlay (v3.78.8) — NC 34 /
                // Deck 1.18+ only. Entirely absent from the menu (not just
                // disabled) on installs where Deck doesn't have this field,
                // so there's never a dead toggle to wonder about.
                ...(this.cardDependenciesSupported ? [{
                    id: 'depLinks',
                    // TRANSLATORS: toggle — draws an arrow from a Deck card to other cards it depends on (a Deck 1.18+ feature)
                    label: t('teamhub', '  Deck card dependencies'),
                    active: this.timelineShowDepLinks,
                }] : []),
            ]
            return {
                id:    'timeline-filter',
                // TRANSLATORS: button label in the timeline embed bar — opens a dropdown of source filter checkboxes
                label: t('teamhub', 'Filter'),
                icon:  FilterVariant,
                items,
            }
        },
        externalMenuItems() {
            return (this.teamMenuItems || []).filter(item => !item.is_builtin)
        },

        /** Link tabs whose URL is NC-relative — these open in an iframe. */
        ncRelativeLinkTabs() {
            return (this.orderedTabs || []).filter(t => t.key.startsWith('link-') && t.isNcRelative)
        },

        /**
         * True when this team's layout differs from the user's personal template-type default.
         * Compares sizes and column placement per widget — ignores y (determined by snap).
         * Controls visibility of "Set as default" / "Reset to default" buttons.
         */
        /**
         * v4.13.34 — a team admin has enforced this team's layout, so no
         * member arranges it. Greys the Edit layout control (TeamTabBar) and
         * keeps edit mode shut below.
         */
        layoutEnforced() {
            return this.teamPreset?.mode === 'enforce'
        },

        // LayoutController intentionally omits the layout coordinates for
        // enforced presets. Existence is a separate API field; never use the
        // optional `teamPreset.layout` payload to gate admin controls.
        hasTeamLayout() {
            return this.teamPreset?.hasLayout === true
                || (Array.isArray(this.teamPreset?.layout) && this.teamPreset.layout.length > 0)
                || this.layoutEnforced
        },

        layoutDiffersFromDefault() {
            // v4.13.33 — the server already told us this layout *is* a
            // default, so it cannot differ from one. Without this the
            // comparison below reads the packing pass as a member's edit
            // (packed coordinates are not the default's written ones) and
            // offers "Reset to default" on a home nobody has touched.
            if (this.layoutIsDefault) return false

            if (!this.userDefaultLayout || !this.userDefaultLayout.length || !this.gridLayout.length) {
                return false
            }

            const normalize = layout => {
                const map = {}
                layout.forEach(item => {
                    map[item.i] = {
                        x: item.x,
                        // y is included: vertical reordering is a genuine user preference
                        // (snap only closes gaps from inactive widgets; active order is
                        // intentional). Previously omitted, which hid the buttons when
                        // users changed only widget order — the most common edit.
                        y: item.y,
                        w: item.w,
                        h: item.h,
                        collapsed: !!item.collapsed,
                    }
                })
                return map
            }

            const current = normalize(this.gridLayout)
            const def     = normalize(this.userDefaultLayout)

            for (const id of Object.keys(def)) {
                const cur = current[id]
                if (!cur) continue // widget inactive in this team — skip
                const d = def[id]
                if (cur.x !== d.x || cur.y !== d.y || cur.w !== d.w || cur.h !== d.h || cur.collapsed !== d.collapsed) {
                    return true
                }
            }
            return false
        },
    },

    watch: {
        /**
         * v4.20.2 — the team conversation's unread count and call state, for
         * the Chat tab's badge and the Home view's Chat widget. Read when the
         * team's room becomes known (team open, team switch) and refreshed by
         * the timer started in mounted().
         */
        'resources.talk.token': {
            immediate: true,
            handler() {
                // A call asked for in the previous team must not follow the
                // viewer into this one: the Talk frame goes back to its plain
                // URL (v4.20.5).
                this.talkCallNonce = 0
                this.$store.dispatch('fetchTalkStatus')
            },
        },

        /**
         * Leaving the Chat tab is when the viewer has just read the
         * conversation in the iframe, so the badge is stale exactly then.
         */
        currentView(next, prev) {
            if (prev === 'talk' && next !== 'talk') {
                this.$store.dispatch('fetchTalkStatus')
            }
        },

        /**
         * v4.11.42 — somebody outside this view asked for the proposal
         * composer, with its Context field already written: today the
         * *Propose a decision* entry in the Files ⋯ menu, which arrives as
         * `?team=…&propose=1&file=…` and hands over a markdown link to the
         * file.
         *
         * Consumed and cleared, so switching teams afterwards does not reopen
         * it. `immediate` because the prefill can be set while this component
         * is still mounting — the deep-link reader selects the team first,
         * which is what renders this view.
         */
        decisionsComposePrefill: {
            immediate: true,
            handler(prefill) {
                if (!prefill?.body) {
                    return
                }
                this.composeDecisionPrefill = prefill.body
                this.composeDecisionOpen = true
                this.SET_DECISIONS_COMPOSE_PREFILL(null)
            },
        },
        // v4.10.11 — the warm-up queue cannot decide which tabs boot a frame
        // until the team's resources are known; resume it when they are (and
        // only if it is idle: nothing in flight, no timer pending).
        'loading.resources'(isLoading) {
            if (!isLoading && this._preloadQueue?.length > 0
                && !this._preloadAwaiting && this._preloadTimers?.length === 0) {
                this.advancePreload()
            }
        },
        // v4.6.20 — a pin now moves the grid to the event's date rather than
        // starting a watcher on an iframe that no longer exists.
        calendarEmbedEvent(ev) {
            if (ev?.url) {
                this.$nextTick(() => this.showPinnedCalendarEvent(ev))
            }
        },

        currentTeamId(newId) {
            if (newId) {
                this._debouncedSave?.cancel()
                this._debouncedUserSave?.cancel()
                this.editingTeamPreset = false
                this.teamLayoutDraftSnapshot = null
                this.teamLayoutDraftTabOrderSnapshot = null
                this.teamLayoutDraftWasDefault = false
                this.skipNextPersonalLayoutSave = false
                // v4.20.29 — the last team's folder is not this team's page.
                this.embedFrameUrls = { files: '', deck: '' }
                this.gridLayout = []
                this.orderedTabs = []
                this.layoutLoaded = false
                this.editMode = false
                this.defaultTabAppliedFor = null
                this.preloadedViews = new Set()
                // v4.5.10 — re-arm the preload for the new team. Without this
                // the schedule only ever ran once, in mounted(), so from the
                // first team switch onwards every tab was a cold load.
                this.schedulePreload()
                this.SET_PRESENCE_CONFIG({ presence_enabled: false, hide_reasons: false })
                this.SET_DECISIONS_CONFIG({ decisions_enabled: false })
                // loadLayout now includes presenceConfig in its response,
                // so a single request is all we need. No race conditions.
                this.loadLayout(newId)
            }
        },
        // Project-owner onboarding (v3.90.x) — members (and thus isTeamAdmin)
        // resolve independently of loadLayout's project fact; whichever finishes
        // last is the one that actually triggers the auto-popup (idempotent).
        isTeamAdmin() {
            this.maybeShowProjectGuideForNewTeam()
        },
        // When ManageTeamView updates presenceConfig in the store (e.g. enabling
        // the presence tab toggle), rebuild the tab list immediately so the
        // Presence tab appears/disappears without a page reload.
        presenceConfig: {
            deep: true,
            handler() {
                this.buildOrderedTabs(this.orderedTabs.map(t => t.key))
            },
        },
        // v4.2.0 — when the admin changes the team's default tab in Manage
        // Team → Settings → Dashboard, the store's dashboardConfig.default_tab
        // updates immediately via SET_DASHBOARD_CONFIG. Reset the one-shot
        // guard and re-run applyDefaultTab so the currently-open team jumps to
        // the new default without needing a browser reload. applyDefaultTab is
        // idempotent and only fires when the user is still on Home, so it
        // never yanks someone off a tab they navigated to themselves.
        'dashboardConfig.default_tab'() {
            if (!this.layoutLoaded) return
            this.defaultTabAppliedFor = null
            this.applyDefaultTab()
        },
        // Manage Team changes these in the store without refetching the
        // separate bundle. Reload so enforcement controls update immediately.
        dashboardLayoutRevision() {
            if (this.currentTeamId && this.layoutLoaded && !this.editingTeamPreset) {
                this._debouncedSave?.cancel()
                this._debouncedUserSave?.cancel()
                this.loadLayout(this.currentTeamId)
            }
        },
        // Same pattern for decisionsConfig — rebuild tabs when per-team toggle changes.
        decisionsConfig: {
            deep: true,
            handler() {
                this.buildOrderedTabs(this.orderedTabs.map(t => t.key))
            },
        },
        timelineConfig: {
            deep: true,
            handler() {
                this.buildOrderedTabs(this.orderedTabs.map(t => t.key))
            },
        },
        // v4.3.8 — same rebuild-on-flip pattern for the Wiki (Collectives)
        // per-team toggle. Without this the Wiki iframe tab never appears
        // in the tab bar until a page reload, even though buildAllTabDescriptors
        // already checks collectivesConfig.collectives_enabled. Recurring
        // gap when adding new config-gated tabs — see the presenceConfig /
        // decisionsConfig / timelineConfig watchers above.
        collectivesConfig: {
            deep: true,
            handler() {
                this.buildOrderedTabs(this.orderedTabs.map(t => t.key))
            },
        },
        // v4.10.41 — the Services tab appears with the layout bundle's
        // serviceDeskConfig; rebuild when it arrives, as for the configs above.
        serviceDeskConfig: {
            deep: true,
            handler() {
                this.buildOrderedTabs(this.orderedTabs.map(t => t.key))
            },
        },
        // Budget tab appears once (a) the project fact confirms Advanced mode
        // AND (b) budget_enabled is true. Both arrive with the layout bundle,
        // but project may commit slightly before budgetConfig, and the tab
        // list is initially built while `project` still says isProject=false.
        // Rebuild on either change so the tab shows up as soon as the flag
        // that finally unlocks it flips.
        budgetConfig: {
            deep: true,
            handler() {
                this.buildOrderedTabs(this.orderedTabs.map(t => t.key))
            },
        },
        // Same rebuild-on-flip pattern as budgetConfig — the Time tab appears
        // once (a) project fact confirms Advanced mode AND (b) time_enabled
        // is true AND (c) can_view_time is true. All arrive with the layout
        // bundle but may commit slightly out of order.
        timeConfig: {
            deep: true,
            handler() {
                this.buildOrderedTabs(this.orderedTabs.map(t => t.key))
            },
        },
        project: {
            deep: true,
            handler() {
                this.buildOrderedTabs(this.orderedTabs.map(t => t.key))
            },
        },
        // The three registered sources. Each arrives on its own request, so
        // each needs its own watcher: a team whose only tab comes from a
        // package never changes the legacy array, and vice versa.
        webLinks() { this.syncRegisteredTabs() },
        externalMenuItems() { this.syncRegisteredTabs() },
        packageTabs() { this.syncRegisteredTabs() },

        /**
         * Sidebar 3-dot menu can request an action (Invite / Leave team) on a
         * team that isn't open yet. App.vue selects the team, then sets this
         * flag. We fire once the team is actually mounted and its resources
         * have loaded — checking currentTeamId prevents a cold-start race
         * where the flag arrives before the watcher re-mounts. Cleared after
         * consumption so the same action doesn't fire twice.
         */
        pendingTeamAction: {
            immediate: true,
            handler(action) {
                if (!action || !this.currentTeamId) return
                if (action === 'invite') {
                    this.showInviteModal = true
                } else if (action === 'leave') {
                    this.onLeaveTeam()
                }
                this.$store.commit('SET_PENDING_TEAM_ACTION', null)
            },
        },

        /**
         * v4.6.1 — the snap call that used to live here is gone; the grid
         * compacts itself when visibleLayout changes, which is exactly what a
         * resource appearing or disappearing causes.
         */
        resources: {
            deep: true,
            handler() {
                // v4.2.2 — resource additions/removals change which built-in
                // tabs isBuiltinTabRenderable considers valid, so the store's
                // availableTabs (source for the Default-tab select) needs to
                // recompute. Cheap: same buildOrderedTabs call the config
                // watchers already use with the current savedOrder.
                if (this.layoutLoaded) {
                    this.buildOrderedTabs(this.orderedTabs.map(t => t.key))
                }
            },
        },

        /**
         * When the user exits edit mode (true → false), immediately save so the
         * server has the final positions. Without this, a user who drags quickly
         * and exits edit mode before the 1.2 s debounce fires would not have
         * their arrangement persisted.
         *
         * v4.6.1 — the applySnap() that used to run first is gone. The grid has
         * already compacted during the drag, so gridLayout is current.
         */
        /**
         * v4.13.34 — enforcement can arrive while a member is mid-edit (a team
         * admin sets it, the member reopens the team). Shut edit mode rather
         * than leaving them arranging a grid the next load will replace.
         */
        layoutEnforced(enforced) {
            if (enforced) {
                this._debouncedSave?.cancel()
                this._debouncedUserSave?.cancel()
                if (this.editMode && !this.editingTeamPreset) this.editMode = false
            } else if (this.editingTeamPreset) {
                this.cancelTeamLayoutEdit()
            }
        },

        editMode(newVal, oldVal) {
            if (!newVal && oldVal && !this.layoutEnforced && !this.editingTeamPreset && !this.skipNextPersonalLayoutSave) {
                this.$nextTick(() => {
                    // 'user': leaving edit mode is the end of an arrangement
                    // the member made, even if the debounce never fired.
                    this.saveLayout('user')
                })
            }
        },
    },

    created() {
        // Two debounces over one endpoint, because the two callers mean
        // different things by a save (v4.13.33): a drag is the member
        // arranging their home, a tab reorder is not. See saveLayout.
        this._debouncedSave     = debounce(() => this.saveLayout('auto'), 1200)
        this._debouncedUserSave = debounce(() => this.saveLayout('user'), 1200)
    },

    async mounted() {
        this.startTalkStatusRefresh()
        if (typeof window !== 'undefined' && window.matchMedia) {
            // Mobile: phone portrait/landscape (≤768px) OR tablet portrait (≤1024px portrait)
            const mobileQuery = '(max-width: 768px), (max-width: 1024px) and (orientation: portrait)'
            this._mobileMql = window.matchMedia(mobileQuery)
            this.isMobile = this._mobileMql.matches
            this._mobileMqlHandler = (e) => {
                this.isMobile = e.matches
                // isTablet is the middle zone — recalculate when mobile changes
                this.isTablet = !e.matches && this._tabletMql?.matches
            }
            if (typeof this._mobileMql.addEventListener === 'function') {
                this._mobileMql.addEventListener('change', this._mobileMqlHandler)
            } else if (typeof this._mobileMql.addListener === 'function') {
                this._mobileMql.addListener(this._mobileMqlHandler)
            }

            // Tablet landscape: ≤1200px landscape AND not already mobile
            const tabletQuery = '(max-width: 1200px) and (orientation: landscape)'
            this._tabletMql = window.matchMedia(tabletQuery)
            this.isTablet = !this.isMobile && this._tabletMql.matches
            this._tabletMqlHandler = (e) => {
                this.isTablet = !this.isMobile && e.matches
            }
            if (typeof this._tabletMql.addEventListener === 'function') {
                this._tabletMql.addEventListener('change', this._tabletMqlHandler)
            } else if (typeof this._tabletMql.addListener === 'function') {
                this._tabletMql.addListener(this._tabletMqlHandler)
            }
        }

        // The dashboard layout is the critical first request. Previously a
        // slow optional Intravox capability probe held it up (including the
        // 3-second fallback request when that app was absent), making a new
        // team's Home look empty after creation. Start layout loading first.
        if (this.currentTeamId) {
            this.loadLayout(this.currentTeamId)
        }
        await this.$store.dispatch('checkIntravox')
        this.schedulePreload()

        // Timeline crowding-badge navigation (v3.78.4) — the timeline.php
        // iframe has no navigation state of its own (view mode + window
        // start live here, in timelineViewMode/timelineWindowStart, exactly
        // like the Calendar tab). When a count-badge inside the iframe is
        // clicked, it can't just navigate itself; it posts a message up to
        // this window instead, and we react by switching the view here —
        // which then flows back down through the timelineUrl computed
        // property and reloads the iframe at the new view/window.
        this._onTimelineMessage = (event) => {
            if (event.origin !== window.location.origin) return
            const data = event.data
            if (!data || data.app !== 'teamhub' || data.type !== 'timeline-navigate') return
            if (typeof data.from !== 'number') return
            this.timelineViewMode = '1W'
            this.timelineWindowStart = TeamView_snapWindow(new Date(data.from * 1000), '1W')
        }
        window.addEventListener('message', this._onTimelineMessage)
    },

    // v4.5.10 — was beforeDestroy(), which Vue 3 never calls, so the media-query
    // listeners and the timeline message listener below leaked on unmount. The
    // preload timers added here need real teardown, so this file is fixed too;
    // the remaining components with the dead hook are logged in HANDOFF.
    beforeUnmount() {
        this.cancelPreload()
        for (const key of ['_mobileMql', '_tabletMql']) {
            const mql = this[key]
            const handler = this[key.replace('Mql', 'MqlHandler')]
            if (mql && handler) {
                if (typeof mql.removeEventListener === 'function') {
                    mql.removeEventListener('change', handler)
                } else if (typeof mql.removeListener === 'function') {
                    mql.removeListener(handler)
                }
            }
            this[key] = null
            this[key.replace('Mql', 'MqlHandler')] = null
        }
        if (this._onTimelineMessage) {
            window.removeEventListener('message', this._onTimelineMessage)
            this._onTimelineMessage = null
        }
        this.stopTalkStatusRefresh()
    },

    methods: {
        /**
         * v4.20.2 — keep `talkStatus` current while the team is open: once a
         * minute while the page is visible, and at once when it becomes
         * visible again. A hidden tab asks nothing, so a team left open in a
         * background tab all day costs Talk no requests. One room request
         * per refresh; the widget fetches messages only when the room's last
         * message id changes.
         */
        startTalkStatusRefresh() {
            if (typeof document === 'undefined') return
            this._talkStatusTimer = setInterval(() => {
                if (document.visibilityState === 'visible') {
                    this.$store.dispatch('fetchTalkStatus')
                }
            }, TALK_STATUS_REFRESH_MS)
            this._onTalkVisibility = () => {
                if (document.visibilityState === 'visible') {
                    this.$store.dispatch('fetchTalkStatus')
                }
            }
            document.addEventListener('visibilitychange', this._onTalkVisibility)
        },

        stopTalkStatusRefresh() {
            clearTimeout(this._talkCallRefresh)
            if (this._talkStatusTimer) {
                clearInterval(this._talkStatusTimer)
                this._talkStatusTimer = null
            }
            if (this._onTalkVisibility) {
                document.removeEventListener('visibilitychange', this._onTalkVisibility)
                this._onTalkVisibility = null
            }
        },

        t,
        ...mapActions(['selectTeam']),
        // v4.6.15 — the layout bundle's commits moved to the store's
        // loadTeamLayout action, so the mutations this component mapped only to
        // unpack that response went with them. What is left is what TeamView
        // still writes itself.
        ...mapMutations(['SET_VIEW', 'SET_PRESENCE_CONFIG', 'SET_DECISIONS_CONFIG', 'SET_DECISIONS_TARGET', 'SET_DECISIONS_COMPOSE_PREFILL', 'SET_PROJECT', 'SET_PROJECT_TAB_FOCUS']),

        setView(view) { this.SET_VIEW(view) },

        /**
         * v4.20.5 — Meet now / Join call from the Communication widget: open
         * the Chat tab with Talk joining the call (starting one when none
         * runs). A viewer already in the call only gets the tab: reloading
         * the frame would drop them from the call they are in.
         */
        startTeamCall() {
            if (!this.resources.talk?.token) {
                return
            }
            if (!this.$store.state.talkStatus?.inCall) {
                this.talkCallNonce += 1
                // The badge and the widget learn about the call without
                // waiting for the minute timer.
                clearTimeout(this._talkCallRefresh)
                this._talkCallRefresh = setTimeout(() => this.$store.dispatch('fetchTalkStatus'), 15000)
            }
            this.SET_VIEW('talk')
        },

        /**
         * v4.13.9 — open the OpenProject work-package modal. `0` creates;
         * an id changes that work package.
         *
         * The id is set before the flag, so the `:key` is already right
         * when the modal mounts — otherwise Vue would build it for the
         * previous id and immediately rebuild it.
         *
         * @param {number} workPackageId 0 to create, otherwise the id
         */
        openOpenProjectWorkPackage(workPackageId = 0) {
            this.editOpenProjectWorkPackageId = Number(workPackageId) || 0
            this.showAddOpenProjectWorkPackage = true
        },

        /**
         * Mark a view as preloaded so its iframe is created (and starts
         * loading) before the user asks for it. Idempotent; replaces the Set so
         * the v-ifs that read it stay reactive.
         */
        preloadView(view) {
            if (!view || this.preloadedViews.has(view)) {
                return
            }
            const next = new Set(this.preloadedViews)
            next.add(view)
            this.preloadedViews = next
        },

        /**
         * Warm the built-in app tabs after a team is opened, so clicking one is
         * instant rather than a cold NC app boot — **one app at a time, Files
         * first** (v4.10.11).
         *
         * Runs on mount AND on every team switch — `preloadedViews` is cleared
         * per team, so a schedule that only fired once left every tab cold from
         * the first switch onwards (fixed v4.5.10).
         *
         * Why sequential and not a timer stagger: measured on the test
         * instance, a Files page is ~20 MB of JavaScript from every app that
         * hooks into Files, Talk ~32 MB, Deck ~30 MB, Collectives ~25 MB — all
         * cached, all parsed and executed on the parent's own main thread,
         * because same-origin frames share it. The old 400 ms stagger had four
         * of those booting together within three seconds of arrival: Files
         * took 7.3 s instead of the 5.9 s it takes alone, and the Home tab the
         * user was actually looking at was janky throughout. Now the next app
         * starts only when the previous frame has fired `load` and had a
         * moment to render (or a timeout has passed, so a frame that never
         * loads cannot hold the rest hostage). The tab on screen always goes
         * first; hover intent (TeamTabBar's `preload` event) still jumps the
         * queue for the tab the user is reaching for.
         */
        schedulePreload() {
            this.cancelPreload()
            // Files first, per the decision of 2026-09-21: it is the tab most
            // often opened from a widget and the one whose cold boot is felt.
            // Calendar and the Advanced-project timeline are native views and
            // cost only a paint; Collectives goes last because its per-team
            // config rides on the layout bundle, which may land after the
            // resources do.
            this._preloadQueue = ['files', 'talk', 'deck', 'calendar', 'timeline', 'collectives']
            this._loadedEmbeds = new Set()
            this.advancePreload()
        },

        /**
         * Start the next warm-up, or wait for the one in flight.
         *
         * Nothing starts until the team's resources are known: whether a view
         * boots a frame at all depends on them, and deciding on an empty
         * `resources` would skip every app tab (the `loading.resources`
         * watcher calls back in).
         */
        advancePreload() {
            this.clearPreloadWait()
            if (this.loading?.resources) {
                return
            }
            // The tab on screen always goes first: if the user opened an app
            // tab that is still booting, nothing else may compete with it.
            const active = this.currentView
            if (this.embedBoots(active) && !this._loadedEmbeds.has(active)) {
                this.awaitEmbed(active)
                return
            }
            while (this._preloadQueue.length > 0) {
                const view = this._preloadQueue.shift()
                if (this._loadedEmbeds.has(view)) {
                    continue
                }
                this.preloadView(view)
                if (this.embedBoots(view)) {
                    this.awaitEmbed(view)
                    return
                }
                // A native view: give it one frame's worth of breathing room
                // and move on.
                this._preloadTimers.push(setTimeout(() => this.advancePreload(), PRELOAD_NATIVE_GAP_MS))
                return
            }
        },

        /**
         * Does this view boot a Nextcloud app in an iframe for this team?
         * False for native views (the Calendar grid, an Advanced project's
         * timeline) and for app tabs the team has no resource for — those
         * never mount, so they must never be waited on.
         *
         * @param {string} view
         * @return {boolean}
         */
        embedBoots(view) {
            switch (view) {
            case 'talk':        return !!this.resources?.talk
            case 'files':       return !!this.resources?.files
            case 'deck':        return (this.resources?.deck || []).length > 0
            case 'collectives': return !!this.collectivesConfig?.collectives_enabled
            case 'timeline':    return !!this.currentTeamId && !this.isAdvancedProject
            default:            return false
            }
        },

        /** Wait for `view`'s frame to load, bounded. */
        awaitEmbed(view) {
            this._preloadAwaiting = view
            this._preloadTimers.push(setTimeout(() => {
                this._preloadAwaiting = null
                this.advancePreload()
            }, PRELOAD_LOAD_TIMEOUT_MS))
        },

        /**
         * An embed's frame fired `load`. Marks it warm (so it is kept alive
         * across tab switches even when opened by a click rather than the
         * queue) and, if it was the one being waited on, lets the queue move
         * on once the app has had a moment to fetch and render.
         *
         * @param {string} view
         */
        onEmbedLoaded(view) {
            this._loadedEmbeds?.add(view)
            this.preloadView(view)
            if (view !== this._preloadAwaiting) {
                return
            }
            this.clearPreloadWait()
            this._preloadTimers.push(setTimeout(() => this.advancePreload(), PRELOAD_SETTLE_MS))
        },

        /** Drop the in-flight wait and any pending timers. */
        clearPreloadWait() {
            this._preloadAwaiting = null
            if (Array.isArray(this._preloadTimers)) {
                this._preloadTimers.forEach(id => clearTimeout(id))
            }
            this._preloadTimers = []
        },

        /** Abandon the queue so a previous team's schedule can't fire late. */
        cancelPreload() {
            this.clearPreloadWait()
            this._preloadQueue = []
            this._loadedEmbeds = new Set()
        },

        /**
         * Apply the team's configured default tab on first open. The owner/admin
         * picks it in Manage Team → Settings → Dashboard; it rides in on the
         * layout bundle as dashboardConfig.default_tab. Fires at most once per
         * team open (defaultTabAppliedFor guard, reset on team change), only
         * while the user is still on Home — so it never yanks them off a tab a
         * deep-link already opened — and only when the target tab is actually
         * available. Anything unavailable falls back to Home (msgstream) by
         * simply doing nothing.
         */
        applyDefaultTab() {
            if (this.defaultTabAppliedFor === this.currentTeamId) return
            this.defaultTabAppliedFor = this.currentTeamId

            const target = this.dashboardConfig?.default_tab || 'msgstream'
            if (target === 'msgstream') return
            // Never override a view a deep-link (or the user) already switched to.
            if (this.currentView !== 'msgstream') return
            // Fall back to Home when the configured tab isn't currently available
            // (integration removed, project left advanced mode, etc.).
            if (!(this.orderedTabs || []).some(tab => tab.key === target)) return

            this.SET_VIEW(target)
        },
        /**
         * v4.13.34 — the second half of the enforced-layout gate. The button
         * is already greyed (TeamTabBar), and this is the boundary: a disabled
         * control is a presentation and a keyboard, a stale prop or a
         * re-render can all get past one.
         *
         * The server does not need this check — an enforced layout is served
         * regardless of what the client thinks, and a save would be overridden
         * on the next load — but a member who got into edit mode and dragged a
         * card would watch their work disappear, which is worse than not
         * getting in.
         */
        toggleEditMode() {
            if (this.teamLayoutActionBusy) return
            // A team-admin draft has its own publish/cancel lifecycle. Treat
            // the top-bar Done as Publish; the Cancel action in the edit banner
            // explicitly discards the draft. Never change the meaning of a
            // personal Done button halfway through a save.
            if (this.editingTeamPreset) {
                this.publishTeamLayoutDraft()
                return
            }
            if (this.layoutEnforced) {
                if (!this.canSetTeamDefault || !this.layoutLoaded) return
                this._debouncedSave?.cancel()
                this._debouncedUserSave?.cancel()
                this.teamLayoutDraftSnapshot = this.gridLayout.map(item => ({ ...item }))
                this.teamLayoutDraftTabOrderSnapshot = this.orderedTabs.map(tab => tab.key)
                this.teamLayoutDraftWasDefault = this.layoutIsDefault
                this.layoutIsDefault = false // never repack an admin draft
                this.editingTeamPreset = true
                this.editMode = true
                return
            }
            this.editMode = !this.editMode
        },

        /** Close any editor without writing a personal grid to the server. */
        async closeEditModeForTeamPublish() {
            this.skipNextPersonalLayoutSave = true
            this.editMode = false
            await this.$nextTick() // let the editMode watcher observe the guard
            this.skipNextPersonalLayoutSave = false
        },

        async publishTeamLayoutDraft() {
            if (!this.editingTeamPreset || !this.canSetTeamDefault || !this.currentTeamId || this.teamLayoutActionBusy) return
            const teamId = this.currentTeamId
            this.teamLayoutActionBusy = true
            try {
                await axios.put(generateUrl(`/apps/teamhub/api/v1/teams/${teamId}/dashboard/config`), {
                    team_layout: this.gridLayout,
                    team_tab_order: this.orderedTabs.map(t => t.key),
                    team_layout_mode: this.teamPreset?.mode || 'enforce',
                })
                if (teamId !== this.currentTeamId) return
                await this.closeEditModeForTeamPublish()
                this.editingTeamPreset = false
                this.teamLayoutDraftSnapshot = null
                this.teamLayoutDraftTabOrderSnapshot = null
                await this.loadLayout(teamId)
                showSuccess(t('teamhub', 'Team layout published'))
            } catch (err) {
                // Keep the draft editable after a rejected publish; nothing
                // has been written as a personal layout.
                showError(err?.response?.data?.error || t('teamhub', 'Failed to save the default layout'))
            } finally {
                this.teamLayoutActionBusy = false
            }
        },

        async cancelTeamLayoutEdit() {
            if (!this.editingTeamPreset) return
            this.gridLayout = (this.teamLayoutDraftSnapshot || []).map(item => ({ ...item }))
            this.buildOrderedTabs(this.teamLayoutDraftTabOrderSnapshot || [])
            this.layoutIsDefault = this.teamLayoutDraftWasDefault
            // Restore the enforced lock BEFORE Vue gets a chance to repack
            // the restored grid. A team-admin draft is not a template recipe.
            this.editingTeamPreset = false
            await this.closeEditModeForTeamPublish()
            this.teamLayoutDraftSnapshot = null
            this.teamLayoutDraftTabOrderSnapshot = null
        },

        // v4.11.18 — `openDecisionCompose(supersedesId)` is gone with the
        // open-proposal *Supersede* button it existed for. Nothing else ever
        // called it, and a proposal cannot name what it will replace: that is
        // now an approver's act on the approved decision being retired.
        // `PostMessageForm` still reads the handshake global for the plain
        // "open in decision mode" case.

        // Session A — open the focused compose modal.
        openCompose() {
            // v4.11.42 — blank: the prefill belongs to the deep link that set
            // it, not to the next person who presses *Propose decision*.
            this.composeDecisionPrefill = ''
            this.composeDecisionOpen = true
        },

        /** v4.11.42 — one place to close it, so the prefill never outlives it. */
        closeCompose() {
            this.composeDecisionOpen = false
            this.composeDecisionPrefill = ''
        },

        // Fired by ComposeDecisionModal after a successful proposal.
        // The payload is the new message object with .decision embedded.
        // We navigate to the Decisions tab and select the new decision
        // so the user lands on its detail view immediately.
        async onDecisionCreatedFromCompose(message) {
            const decision = message?.decision || null
            this.closeCompose()
            // Switch to the Decisions view.
            this.SET_VIEW('decisions')
            // Hand the messageId off via the store mutation so TeamDecisionsView's
            // watcher picks it up and scrolls/selects on next render.
            if (decision && decision.messageId) {
                this.$nextTick(() => {
                    this.SET_DECISIONS_TARGET(decision.messageId)
                })
            }
        },

        // ── Layout load / save ──────────────────────────────────────

        /**
         * v4.6.15 — the bundle's GET and the thirteen per-team commits that
         * follow it moved to the store's `loadTeamLayout` action, because
         * Manage Team needs the same facts on the paths where this component
         * never mounts. What stays here is what is genuinely this component's:
         * the widget grid and the tab arrangement.
         */
        async loadLayout(teamId) {
            try {
                const data = await this.$store.dispatch('loadTeamLayout', teamId)
                this.gridLayout        = Array.isArray(data.layout)      ? data.layout      : []
                this.userDefaultLayout = Array.isArray(data.userDefault) ? data.userDefault : []
                // v4.13.33 — the server says whether this came from the
                // cascade. It has been on the response since the endpoint was
                // written and nothing read it, which is why a default could
                // never be told apart from an arrangement once it was on
                // screen.
                this.layoutIsDefault   = data.isDefault === true
                this.canSetTeamDefault = data.canSetTeamDefault === true
                this.teamPreset        = data.teamPreset
                    || { mode: null, hasLayout: false, layout: null, updatedAt: null }
                // Project-owner onboarding (v3.90.x) — project is ready now; members
                // may or may not be (fetchMembers resolves independently via the
                // store's selectTeam action) — the isTeamAdmin watcher below covers
                // that ordering. Idempotent, so calling from both places is safe.
                this.maybeShowProjectGuideForNewTeam()
                this.buildOrderedTabs(Array.isArray(data.tabOrder) ? data.tabOrder : [])
                this.layoutLoaded = true
                this.applyDefaultTab()
            } catch (err) {
                console.warn('[TeamHub][TeamView] loadLayout: failed', err?.message)
                this.gridLayout = []
                this.layoutIsDefault = false
                this.canSetTeamDefault = false
                this.teamPreset = { mode: null, hasLayout: false, layout: null, updatedAt: null }
                this.buildOrderedTabs([])
                this.layoutLoaded = true
            }
        },

        /**
         * Persist this team's layout and tab order.
         *
         * v4.13.33 — `origin` says whether a person arranged what is being
         * saved. The server only ever promotes it, so a tab reorder (which
         * says nothing about the grid) cannot mark a cascaded layout as
         * arranged, and cannot un-mark one that is. Every caller that saves
         * because the member moved, resized or collapsed a card passes
         * `'user'`; see LayoutMapper::upsert.
         */
        async saveLayout(origin = 'auto') {
            if (!this.currentTeamId || !this.layoutLoaded || this.layoutEnforced || this.editingTeamPreset) return
            const tabOrder = this.orderedTabs.map(t => t.key)
            try {
                await axios.put(
                    generateUrl(`/apps/teamhub/api/v1/teams/${this.currentTeamId}/layout`),
                    { layout: this.gridLayout, tabOrder, origin },
                )
                if (origin === 'user') this.layoutIsDefault = false
            } catch (err) {
                console.warn('[TeamHub][TeamView] saveLayout: failed', err?.response?.status, err?.message)
            }
        },

        /**
         * The grid moved something. In edit mode that is the member dragging
         * or resizing a card, which is an arrangement of their own; outside it
         * this fires on the library's own recomputes and is not saved at all.
         */
        onLayoutUpdated(newLayout) {
            if (this.layoutEnforced && !this.editingTeamPreset) return
            this.gridLayout = newLayout
            if (this.editingTeamPreset) return // draft, published through dashboard/config only
            if (this.editMode && this.layoutLoaded) {
                // Flipped here and not when the save returns: the save is
                // debounced by 1.2 s, and for that whole window the grid would
                // otherwise still consider this a cascaded layout and be free
                // to repack over the drag that is in progress.
                this.layoutIsDefault = false
                this._debouncedUserSave()
            }
        },

        /**
         * v4.13.33 — the grid arranged itself: a cascaded layout packed to the
         * widgets this team shows, or a canvas card brought up to its size.
         *
         * **Deliberately not saved.** A packed default is computed from the
         * order the server sends and the widgets the team has, both of which
         * this client already holds, so recomputing it on every load costs
         * nothing — and not saving it is what keeps the member on the cascade,
         * where a later change to the default can still reach them. Saving it
         * is exactly what v4.0.8's auto-fit pass did, and it froze every
         * member's home on first open (DESIGN §2.206).
         */
        onLayoutArranged(newLayout) {
            this.gridLayout = newLayout
        },

        onTabReorder() {
            if (!this.layoutLoaded || this.editingTeamPreset) return
            // Tab navigation is always a personal choice, even on an enforced
            // team grid. The dedicated endpoint never changes the saved grid.
            this._debouncedSave?.cancel()
            this._debouncedUserSave?.cancel()
            this.saveTabOrder()
        },

        async saveTabOrder() {
            if (!this.currentTeamId || !this.layoutLoaded) return
            try {
                await axios.put(generateUrl(`/apps/teamhub/api/v1/teams/${this.currentTeamId}/layout/tabs`), {
                    tabOrder: this.orderedTabs.map(tab => tab.key),
                })
            } catch (err) {
                console.warn('[TeamHub][TeamView] saveTabOrder: failed', err?.response?.status, err?.message)
            }
        },

        // ── Team-wide layout controls (issue #109, v4.13.36) ────────────

        /**
         * All team-wide layout actions use the same admin-gated endpoint.
         * The server authoritatively checks team-admin permissions. Keep
         * personal saves and draft publishing out of this path, and reload
         * the layout bundle after a successful policy change so the toolbar
         * and grid always reflect the new enforcement state.
         */
        async changeTeamLayout(payload, successMessage) {
            if (!this.currentTeamId || !this.canSetTeamDefault || this.teamLayoutActionBusy || this.editMode) return
            const teamId = this.currentTeamId
            this.teamLayoutActionBusy = true
            this._debouncedSave?.cancel()
            this._debouncedUserSave?.cancel()
            try {
                const { data } = await axios.put(
                    generateUrl(`/apps/teamhub/api/v1/teams/${teamId}/dashboard/config`),
                    payload,
                )
                if (teamId !== this.currentTeamId) return
                this.$store.commit('SET_DASHBOARD_CONFIG', data)
                await this.loadLayout(teamId)
                showSuccess(successMessage)
            } catch (err) {
                if (teamId === this.currentTeamId) {
                    showError(err?.response?.data?.error || t('teamhub', 'Failed to save the default layout'))
                }
            } finally {
                this.teamLayoutActionBusy = false
            }
        },

        /**
         * A team admin unlocks from the enforced layout's draft editor.
         * Keep the LAST PUBLISHED team layout; never publish the work-in-progress
         * grid as a side effect of changing permissions. Existing member-specific
         * layouts may reappear after the enforced policy is removed.
         */
        async unlockTeamLayout() {
            if (!this.layoutEnforced || !this.hasTeamLayout || !this.canSetTeamDefault
                || !this.editingTeamPreset || !this.currentTeamId || this.teamLayoutActionBusy) return
            const teamId = this.currentTeamId

            // An admin may have moved or resized widgets in the draft. Require
            // confirmation before discarding those unpublished changes.
            const draftChanged = JSON.stringify(this.gridLayout) !== JSON.stringify(this.teamLayoutDraftSnapshot)
                || JSON.stringify(this.orderedTabs.map(tab => tab.key)) !== JSON.stringify(this.teamLayoutDraftTabOrderSnapshot)
            if (draftChanged) {
                const confirmed = await showConfirmation({
                    name: t('teamhub', 'Unlock layout'),
                    text: t('teamhub', 'Unlocking will discard unpublished layout changes. Continue?'),
                    labelConfirm: t('teamhub', 'Unlock layout'),
                    labelReject: t('teamhub', 'Cancel'),
                })
                if (!confirmed || teamId !== this.currentTeamId || !this.editingTeamPreset || this.teamLayoutActionBusy) return
            }

            this.teamLayoutActionBusy = true
            this._debouncedSave?.cancel()
            this._debouncedUserSave?.cancel()
            try {
                const { data } = await axios.put(
                    generateUrl(`/apps/teamhub/api/v1/teams/${teamId}/dashboard/config`),
                    { team_layout_mode: 'apply_once' },
                )
                if (teamId !== this.currentTeamId) return
                // Discard the draft BEFORE updating enforcement in the store;
                // otherwise the enforcement watcher would race the editor close.
                await this.cancelTeamLayoutEdit()
                this.$store.commit('SET_DASHBOARD_CONFIG', data)
                await this.loadLayout(teamId)
                showSuccess(t('teamhub', 'Unlock layout'))
            } catch (err) {
                if (teamId === this.currentTeamId) {
                    showError(err?.response?.data?.error || t('teamhub', 'Failed to save the default layout'))
                }
            } finally {
                this.teamLayoutActionBusy = false
            }
        },

        async resetTeamLayoutToTemplate() {
            if (!this.hasTeamLayout) return
            // Keep the current enforce/apply mode; server resolves the team's
            // template, applies the recipe, and compact-packs missing widgets.
            await this.changeTeamLayout(
                { reset_team_layout: true },
                t('teamhub', 'Reset to template'),
            )
        },

        // ── Widget gating ───────────────────────────────────────────

        // v4.6.15 — getActiveWidgetIds() and buildDashboardWidgetCatalog() moved
        // to src/lib/teamTabs.js. Both existed only to feed the store, and the
        // store is now what builds them, so Manage Team gets the same lists on
        // the paths where this component never mounts.

        // v4.6.1 — applySnap() removed. It reimplemented the compaction that
        // grid-layout-plus already does, and got it wrong in two ways: it
        // grouped columns by exact x equality (so a w=3 widget dragged from
        // x=9 to x=8 became its own column and repacked to y=0 over the x=9
        // stack), and it parked inactive widgets at y=9999, which then leaked
        // into every "bottom of the column" calculation and pushed newly-added
        // widgets thousands of rows down the page. The grid now runs with
        // :vertical-compact="true" and compacts during the drag instead.

        // ── Default layout actions ──────────────────────────────────

        /**
         * Save a personal default for this team's template ONLY. The server
         * validates membership and derives the type rather than using a
         * client-provided template key. Other team types are unaffected.
         */
        async setAsDefault() {
            if (!this.currentTeamId || !this.teamType || this.layoutEnforced) return
            const teamId = this.currentTeamId
            // Avoid a queued personal save marking this very grid as a local
            // override immediately after the server rolls out the type default.
            this._debouncedSave?.cancel()
            this._debouncedUserSave?.cancel()
            try {
                const tabOrder = this.orderedTabs.map(t => t.key)
                await axios.put(
                    generateUrl('/apps/teamhub/api/v1/layout/default'),
                    { teamId, layout: this.gridLayout, tabOrder },
                )
                if (teamId !== this.currentTeamId) return
                await this.closeEditModeForTeamPublish()
                await this.loadLayout(teamId)
                showSuccess(t('teamhub', 'Type default layout saved'))
            } catch (err) {
                showError(err?.response?.data?.error || t('teamhub', 'Failed to save default layout'))
            }
        },

        /**
         * v4.13.34 — make the arrangement in front of us this team's own
         * default (issue #109 phase 3).
         *
         * Publishing a team-wide default enforces that exact edited layout;
         * it is the only way to establish a lock. No separate Lock action
         * exists. Once saved, exit the personal editor before loading policy.
         * To unlock later, an admin edits the enforced preset and chooses Unlock.
         */
        async saveAsTeamDefault() {
            if (!this.canSetTeamDefault || !this.currentTeamId) return
            const teamId = this.currentTeamId
            // A personal edit may have a queued debounce. Cancel it BEFORE
            // the request so it cannot write while enforcement is changing.
            this._debouncedSave?.cancel()
            this._debouncedUserSave?.cancel()
            const saved = await this.saveLayoutDefault(
                `/apps/teamhub/api/v1/teams/${teamId}/dashboard/config`,
                {
                    team_layout: this.gridLayout,
                    team_tab_order: this.orderedTabs.map(t => t.key),
                    team_layout_mode: 'enforce',
                },
                t('teamhub', 'Team layout saved.'),
            )
            if (!saved || teamId !== this.currentTeamId) return

            // The save can turn a flexible layout into an enforced preset.
            // Exit the old PERSONAL editor before loading that policy; keeping
            // it open made Done turn into Cancel and could schedule a personal
            // layout write that the API (correctly) rejects with 403.
            await this.closeEditModeForTeamPublish()
            await this.loadLayout(teamId)
        },

        /**
         * One PUT, one toast, one error path.
         *
         * v4.13.35 — one caller left. `saveAsTemplateDefault` and
         * `saveAsInstanceDefault` are gone: those are Nextcloud administrator
         * tasks and they belong in Admin -> TeamHub -> Policy, not in whichever
         * team the administrator happens to be a member of (Justin,
         * 2026-10-28). Kept as a helper rather than inlined because the error
         * handling is the part worth keeping: the server's own message is
         * shown when it sends one, since the refusals that matter here are
         * specific and worth reading.
         */
        async saveLayoutDefault(url, payload, successMessage) {
            try {
                await axios.put(generateUrl(url), payload)
                showSuccess(successMessage)
                return true
            } catch (err) {
                showError(err?.response?.data?.error || t('teamhub', 'Failed to save the default layout'))
                return false
            }
        },

        /**
         * v4.13.34 — the member takes the team's suggested layout.
         *
         * Saved as their own arrangement (`origin: 'user'`), because that is
         * what it now is: they chose it. It therefore survives a later change
         * to the suggestion, which is the difference between taking an offer
         * and following a default.
         */
        async applyTeamPreset() {
            if (this.layoutEnforced) return
            const preset = this.teamPreset?.layout
            if (!Array.isArray(preset) || preset.length === 0) return

            this.gridLayout = preset.map(item => ({ ...item }))
            await this.saveLayout('user')
            showSuccess(t('teamhub', 'Team layout applied.'))
        },

        /**
         * Explicitly reset this one team to its Nextcloud admin template.
         * This bypasses the user's type default without changing that default
         * for their other teams. The server stores a template-reset marker
         * and keeps tab ordering personal. An enforced preset cannot be reset
         * by an ordinary member; team admins reset the team-wide layout from
         * the actions beside Edit team layout on Home.
         */
        async resetToDefault() {
            if (!this.currentTeamId || this.layoutEnforced) return
            const teamId = this.currentTeamId
            this._debouncedSave?.cancel()
            this._debouncedUserSave?.cancel()
            // Leaving edit mode normally saves a personal grid. Suppress it:
            // such a save would race and undo the reset to the template.
            await this.closeEditModeForTeamPublish()
            try {
                await axios.delete(generateUrl(`/apps/teamhub/api/v1/teams/${teamId}/layout`))
                if (teamId === this.currentTeamId) await this.loadLayout(teamId)
            } catch (err) {
                showError(err?.response?.data?.error || t('teamhub', 'Failed to reset layout'))
            }
        },

        // ── Tab management ──────────────────────────────────────────

        /**
         * Rebuild this component's tab arrangement and republish the store's
         * dashboard pickers from it.
         *
         * v4.6.15 — the gates and the ordering rule moved to
         * src/lib/teamTabs.js; `orderedTabs` stays here because the user can
         * drag-reorder it, and it stays unfiltered so a temporary resource
         * dropout never rewrites the saved tab order. The publish step passes
         * that arrangement through so the picker matches the tab bar exactly.
         */
        buildOrderedTabs(savedOrder) {
            this.orderedTabs = orderTabDescriptors(buildAllTabDescriptors(this.$store.state), savedOrder)
            this.$store.dispatch('publishTeamTabs', {
                teamId: this.currentTeamId,
                ordered: this.orderedTabs,
            })
        },

        async loadPresenceConfig(teamId) {
            if (!teamId) return
            try {
                const { data } = await axios.get(
                    generateUrl(`/apps/teamhub/api/v1/teams/${teamId}/presence/config`)
                )
                this.SET_PRESENCE_CONFIG(data)
                this.buildOrderedTabs(this.orderedTabs.map(t => t.key))
            } catch (err) {
                this.SET_PRESENCE_CONFIG({ presence_enabled: false, hide_reasons: false })
            }
        },

        /**
         * v4.13.24 — `syncLinkTabs()` and `syncExtTabs()` are both this one
         * call now, and the duplication they carried is gone with them.
         *
         * Each used to splice its own slice into `orderedTabs` from its own
         * copy of the descriptor mapping: three mappings for the same three
         * sources `buildAllTabDescriptors` already reads, and each new kind of
         * tab needing a fourth. Worse, a splice is not a rebuild — the nine
         * config watchers below *do* rebuild, from the builder, and the
         * builder did not know about package tabs. So every package tab was
         * wiped the moment presence, decisions, timeline, collectives, budget,
         * time, the project facts or the service-desk facts arrived, whichever
         * came last. That is the whole of "the iframe does not render": there
         * was no tab left to click. The v4.10.45 note in the old body
         * described the same failure for the Services tab.
         *
         * The builder emits all of them now, so a rebuild is the correct
         * response to any of the three arriving, and it goes through
         * `buildOrderedTabs` — which also republishes `availableTabs`, so an
         * app's tab finally shows up in Manage team's Default-tab picker.
         */
        syncRegisteredTabs() {
            this.buildOrderedTabs(this.orderedTabs.map(t => t.key))
        },

        // ── URLs ────────────────────────────────────────────────────

        menuItemUrl(menuItem) {
            if (!menuItem.iframe_url) return ''
            const raw = String(menuItem.iframe_url).trim()

            // Defence in depth: backend already validates at registration time,
            // but never trust stored data on the way out either. We accept only:
            //   - https:// absolute URLs
            //   - /apps/... or /index.php/... NC-relative paths
            // Anything else (javascript:, data:, http://, file://, //evil.com)
            // is rejected outright. Empty string causes <iframe> to render with
            // no src and AppEmbed shows the loading skeleton without ever
            // navigating — visible failure mode rather than silent risk.
            const isHttps    = raw.startsWith('https://')
            const isAppRel   = raw.startsWith('/apps/')
            const isIndexRel = raw.startsWith('/index.php/')
            if (!isHttps && !isAppRel && !isIndexRel) {
                return ''
            }

            const sep = raw.includes('?') ? '&' : '?'
            return raw + sep + 'teamId=' + encodeURIComponent(this.currentTeamId)
        },

        // ── Widget / team actions ───────────────────────────────────

        onWidgetActionsLoaded({ registryId, actions }) {
            this.widgetDynamicActions[registryId] = actions || []
        },

        openManageTeam() { this.$emit('show-manage-team') },

        /**
         * Project-owner onboarding (v3.90.x) — one-shot auto-popup right after an
         * Advanced project team is created. Called from both loadLayout (once
         * `project` is ready) and the isTeamAdmin watcher (once `members` is
         * ready) since the two resolve independently and whichever finishes
         * last is the one that actually shows the guide. Idempotent: no-ops
         * unless the store's justCreatedAdvancedProjectTeamId flag matches this
         * exact team, and clears the flag on success so it never fires again.
         */
        /**
         * v3.98.0 — auto-opening of the ProjectPhaseGuide dialog is folded
         * into the ProjectCompassPanel. Landing on the Compass gives the
         * owner the persistent setup checklist immediately; the phase
         * walkthrough is still reachable on demand via the Compass
         * "Walkthrough" button and the stepper's info button, but no
         * longer pops up unprompted. This method still clears the
         * one-shot flag so it doesn't linger in the store — kept as a
         * no-op-except-cleanup for backward compat with legacy state.
         */
        maybeShowProjectGuideForNewTeam() {
            const flagTeamId = this.$store.state.justCreatedAdvancedProjectTeamId
            if (flagTeamId && flagTeamId === this.currentTeamId) {
                this.$store.commit('SET_JUST_CREATED_ADVANCED_PROJECT', null)
            }
        },

        /**
         * Compass "Advance phase" CTA — fires the setPhase endpoint with
         * the next phase. Frontend gates the button on admin already, but
         * the backend still requires admin level (defence-in-depth).
         */
        async onCompassAdvancePhase(nextPhase) {
            if (!nextPhase) return
            if (!this.isTeamAdmin) return
            try {
                const { data } = await axios.put(
                    generateUrl(`/apps/teamhub/api/v1/teams/${this.currentTeamId}/project/phase`),
                    { phase: nextPhase },
                )
                this.SET_PROJECT(data)
            } catch (e) {
                showError(t('teamhub', 'Failed to advance phase: {error}', {
                    error: e?.response?.data?.error || e?.message || t('teamhub', 'Unknown error'),
                }))
            }
        },

        /**
         * v3.98.2 — a workstream lane was created via ProjectSwimlanesModal.
         * Re-commit the current project fact so the Compass's watch on
         * `project` fires and it refetches the readiness envelope; the
         * workstreams_defined item flips to done once the stack count > 1.
         * Cheaper than plumbing a dedicated "refresh compass" signal —
         * the store already recomputes on project mutation.
         */
        onLanesChanged() {
            this.SET_PROJECT({ ...this.project })
        },

        /**
         * v3.99.0 — the Closing artifact was just generated. Update the
         * project fact so closing_artifact_at reflects the fresh time,
         * which flips the closing_artifact readiness item to done. The
         * modal itself shows the file path — we don't need to open it.
         */
        onClosingArtifactGenerated(data) {
            this.SET_PROJECT({
                ...this.project,
                closingArtifactAt: data.generatedAt,
            })
        },

        /**
         * v3.99.0 — user confirmed team archival via the policy warning
         * modal. Fires the existing archive endpoint. On success, App.vue
         * will clear the current team on the next fetch.
         */
        async onArchivePolicyConfirmed() {
            this.showArchivePolicyModal = false
            try {
                await axios.post(
                    generateUrl(`/apps/teamhub/api/v1/teams/${this.currentTeamId}/archive`),
                )
                showSuccess(t('teamhub', 'Team archive started'))
                // Bounce the user out of the team view — the team is
                // gone (or soft-deleted). Emitting team-left tells
                // App.vue to clear currentTeamId and show the sidebar.
                this.$emit('team-left')
            } catch (e) {
                showError(t('teamhub', 'Failed to archive team: {error}', {
                    error: e?.response?.data?.error || e?.message || t('teamhub', 'Unknown error'),
                }))
            }
        },

        /**
         * "Open Project settings" clicked inside ProjectPhaseGuide — reuses the
         * same deep-link-to-a-tab pattern as the resource-warning strip's
         * "Open settings →" (SET_RESOURCE_WARNING_FOCUS), but for the Project tab.
         */
        onOpenProjectSettingsFromGuide() {
            this.SET_PROJECT_TAB_FOCUS(true)
            this.showProjectGuide = false
            this.$emit('show-manage-team')
        },

        /**
         * Returns true when a stored link URL is a Nextcloud-relative path
         * that should open in an iframe rather than a new browser tab.
         * Mirrors the normalisation in WebLinkService::normaliseUrl().
         */
        // v4.6.15 — the rule lives in src/lib/teamTabs.js, which builds the link
        // tab descriptors that carry the same flag.
        isNcRelativeUrl,

        /**
         * Build the final iframe src for an NC-relative link tab.
         * The URL is already normalised (leading slash guaranteed by the backend).
         * We prepend the NC base path via generateUrl to handle sub-directory installs.
         */
        linkEmbedUrl(url) {
            // generateUrl('/apps/foo') → /nextcloud/apps/foo (handles sub-dir installs)
            // Strip the leading slash from our stored path before passing to generateUrl
            // so we don't end up with a double slash.
            const path = url.startsWith('/') ? url.slice(1) : url
            return generateUrl('/' + path)
        },

        /**
         * An internal link was clicked inside one of the embedded NC apps
         * (v4.5.6, generalised v4.5.11).
         *
         * Talk posts shared files as `/f/{id}` links with target="_blank", and
         * Deck / Calendar / Wiki do the same for their own objects — so clicking
         * one used to throw the user into a separate browser window, out of the
         * team context. Route it into the tab that owns it instead.
         *
         * The embed has already checked `canOpenInEmbed` and skipped links to
         * its own app, so by here the target is known-openable.
         */
        onEmbedOpenTarget(target) {
            this.$store.dispatch('openInEmbed', target)
        },

        onCalendarEmbedAction(actionId) {
            // v4.5.9 — any navigation in the embed bar ends the one-shot event
            // deep-link, so moving the window does not fight a pin that keeps
            // pulling it back to the pinned event's date.
            if (this.calendarEmbedEvent && actionId.startsWith('cal-')) {
                this.$store.commit('SET_CALENDAR_EMBED_EVENT', null)
            }
            if (actionId === 'add-event') {
                this.showAddEvent = true
            } else if (actionId === 'delete-events') {
                this.showDeleteEvents = true
            } else if (actionId === 'suggest-meeting') {
                this.showSuggestMeeting = true
            } else if (actionId === 'cal-today') {
                this.calendarDate = new Date()
                // v4.6.20 — no reload. The grid watches `date`, calls
                // gotoDate(), and refetches from its own `datesSet` only when
                // the new window falls outside what it already holds. Forcing a
                // reload here would put a request behind every arrow press,
                // including the ones that move within a month already loaded.
            } else if (actionId === 'cal-prev' || actionId === 'cal-next') {
                const dir = actionId === 'cal-next' ? 1 : -1
                const d = new Date(this.calendarDate)
                const view = this.calendarView
                if (view === 'dayGridMonth' || view === 'listMonth') {
                    // Advance by one calendar month, keeping day=1 to avoid
                    // Feb-28→Mar-31 overshoot when navigating back.
                    d.setDate(1)
                    d.setMonth(d.getMonth() + dir)
                } else if (view === 'timeGridDay' || view === 'listDay') {
                    d.setDate(d.getDate() + dir)
                } else {
                    // Week views: advance by 7 days
                    d.setDate(d.getDate() + dir * 7)
                }
                this.calendarDate = d
            }
        },

        onCalendarEmbedSelect({ id, value }) {
            if (id === 'calendar-view') {
                // Picking a view means the user is done with the pinned event.
                if (this.calendarEmbedEvent) {
                    this.$store.commit('SET_CALENDAR_EMBED_EVENT', null)
                }
                this.calendarView = value
                // v4.6.20 — the date is deliberately NOT reset to today. The
                // iframe needed that because each view was a separate URL and
                // the pinned-event route had to be escaped; the grid keeps its
                // own position, and throwing the user back to today every time
                // they switched Month → Week was never the intent.
            }
        },

        /**
         * Reload button on the calendar tab (v4.6.20).
         *
         * AppEmbed's Reload has nothing to rebind in hosted mode, so it emits
         * and the grid refetches the window it is showing.
         */
        reloadCalendarGrid() {
            this.$refs.calendarGrid?.refresh()
        },

        onTimelineEmbedAction(actionId) {
            if (actionId === 'tl-today') {
                this.timelineWindowStart = TeamView_snapWindow(new Date(), this.timelineViewMode)
                this.$nextTick(() => this.$refs.timelineEmbed?.reload())
            } else if (actionId === 'tl-prev' || actionId === 'tl-next') {
                // Step by one unit at a time, regardless of view width:
                //   1W view → step 1 week
                //   1M / 3M / 6M views → step 1 month
                // This makes the wider views feel like a sliding window
                // ("show me what was happening one month earlier/later") rather
                // than jumping by the full view span (which would skip 3 or 6
                // months in one click).
                const stepMode = (this.timelineViewMode === '1W') ? '1W' : '1M'
                this.timelineWindowStart = actionId === 'tl-next'
                    ? TeamView_addPeriod(this.timelineWindowStart, stepMode)
                    : TeamView_subPeriod(this.timelineWindowStart, stepMode)
                this.$nextTick(() => this.$refs.timelineEmbed?.reload())
            } else if (actionId === 'tl-print') {
                // Print the iframe's own document, not the parent NC window.
                // The iframe is same-origin (we serve it from /apps/teamhub/
                // ourselves), so contentWindow is fully accessible. Calling
                // print() on the iframe window respects its own @media print
                // rules, which we use in templates/timeline.php to hide
                // section labels' tinted backgrounds for ink saving and to
                // make the canvas span its full natural width regardless of
                // the current iframe viewport.
                try {
                    const frame = this.$refs.timelineEmbed?.$el?.querySelector('iframe')
                    if (frame && frame.contentWindow) {
                        frame.contentWindow.focus()
                        frame.contentWindow.print()
                    } else {
                        console.warn('[TeamHub][TeamView] timeline print: iframe not ready')
                    }
                } catch (err) {
                    console.error('[TeamHub][TeamView] timeline print failed', err)
                }
            }
        },

        onTimelineEmbedSelect({ id, value }) {
            if (id === 'timeline-view') {
                this.timelineViewMode    = value
                this.timelineWindowStart = TeamView_snapWindow(new Date(), value)
                this.$nextTick(() => this.$refs.timelineEmbed?.reload())
            }
        },

        /**
         * Filter checkbox toggled. Two id shapes are handled:
         *   • bare source name ('calendar', 'deck', ...) → toggles top-level
         *   • '<source>-<type>' ('deck-due', 'decisions-decided') → sub-filter
         * Iframe is reloaded with the updated URL each time.
         */
        onTimelineEmbedMenuToggle(itemId) {
            if (itemId === 'links') {
                this.timelineShowLinks = !this.timelineShowLinks
                this.$nextTick(() => this.$refs.timelineEmbed?.reload())
                return
            }
            if (itemId === 'depLinks') {
                this.timelineShowDepLinks = !this.timelineShowDepLinks
                this.$nextTick(() => this.$refs.timelineEmbed?.reload())
                return
            }
            if (itemId === 'msgLinks') {
                this.timelineShowMsgLinks = !this.timelineShowMsgLinks
                this.$nextTick(() => this.$refs.timelineEmbed?.reload())
                return
            }
            if (itemId in this.timelineSources) {
                this.timelineSources[itemId] = !this.timelineSources[itemId]
                this.$nextTick(() => this.$refs.timelineEmbed?.reload())
                return
            }
            const dash = itemId.indexOf('-')
            if (dash > 0) {
                const src  = itemId.slice(0, dash)
                const type = itemId.slice(dash + 1)
                if (this.timelineSubFilters[src] && type in this.timelineSubFilters[src]) {
                    this.timelineSubFilters[src][type] = !this.timelineSubFilters[src][type]
                    this.$nextTick(() => this.$refs.timelineEmbed?.reload())
                }
            }
        },

        onShowPicker(app) {
            if (app === 'deck') {
                this.showDeckPicker = true
            } else if (app === 'calendar') {
                this.showCalendarPicker = true
            }
        },

        /**
         * Show an event that something else asked us to open (v4.6.20).
         *
         * Replaces `watchCalendarReturn()`, which existed only because the tab
         * was an iframe. The old flow could not show an event in the team's
         * agenda at all: an event id resolves only in the personal Calendar
         * route family, so opening one navigated the frame out of the team
         * calendar, and a polling watcher waited for the user to leave the
         * event route so the tab could be put back. Two versions (v4.5.10,
         * v4.5.13) tried to avoid that and could not — see DESIGN.
         *
         * With the grid there is nothing to navigate away from. The event is on
         * screen already, so all this has to do is move the window to the date
         * it falls on. The date comes off the end of the URL the backend built:
         * its last segment is the recurrence id, which is the instance's own
         * start as a Unix timestamp.
         */
        showPinnedCalendarEvent(ev) {
            const when = TeamView_pinnedEventDate(ev)
            if (when) {
                this.calendarDate = when
            }
            const cal = (this.resources.calendar || [])
                .find(c => String(c.id) === String(ev?.calendarId))
            if (cal) {
                this.selectedCalendar = cal
            }
            // One-shot: the grid has been moved, and leaving the pin set would
            // drag the view back to this date on the next unrelated re-render.
            this.$store.commit('SET_CALENDAR_EMBED_EVENT', null)
        },

        // v4.5.12 — both pickers must drop whatever a widget had pinned.
        // SET_VIEW only clears a pin when moving to a *different* view, and
        // these run while the tab is already open, so the pin survived: picking
        // another calendar rebuilt the URL around an event belonging to the
        // calendar you just left, and the app quietly showed nothing. Going
        // Home and back appeared to "fix" it only because leaving the tab
        // cleared the pin.
        pickDeckBoard(board) {
            this.$store.commit('SET_DECK_EMBED_CARD_URL', null)
            this.$store.commit('SET_SELECTED_DECK_BOARD', board)
            this.showDeckPicker = false
            this.$store.commit('SET_VIEW', 'deck')
        },

        pickCalendar(cal) {
            this.$store.commit('SET_CALENDAR_EMBED_EVENT', null)
            this.selectedCalendar = cal
            this.showCalendarPicker = false
            this.$store.commit('SET_VIEW', 'calendar')
        },

        async onLeaveTeam() {
            try {
                const { data } = await axios.post(generateUrl(`/apps/teamhub/api/v1/teams/${this.currentTeamId}/leave`), {})

                // v4.4.8 — the direct membership is gone but a group or sub-team
                // still grants access, so the team stays in the sidebar. Bouncing
                // the user out and saying "you have left" would be a lie they can
                // disprove by looking at the sidebar. Refresh instead, so the row
                // comes back at level 0 and the Leave action correctly disappears.
                if (data?.stillMember) {
                    showWarning(t('teamhub', 'You are no longer a direct member, but you still have access to this team through a group or another team.'))
                    await this.$store.dispatch('fetchTeams')
                    return
                }

                showSuccess(t('teamhub', 'You have left the team'))
                this.$store.commit('SET_CURRENT_TEAM', null)
                await this.$store.dispatch('fetchTeams')
                this.$emit('team-left')
            } catch (error) {
                const msg = error.response?.data?.error || ''
                // 'indirect_member' is a backend sentinel, not a message — it
                // reached the toast verbatim before v4.4.8.
                if (msg === 'indirect_member') {
                    showError(t('teamhub', 'You were added via a group or team. Ask your administrator to remove you.'))
                    return
                }
                showError(msg || t('teamhub', 'Failed to leave team'))
            }
        },

        onPagesLoaded(data) {
            this.pagesData.teamPage    = data.teamPage    || null
            this.pagesData.subPages    = data.subPages    || []
            this.pagesData.teamhubRoot = data.teamhubRoot || null
            this.pagesData.allPages    = data.allPages    || []
        },

        /**
         * Cache the team's collective so the Wiki iframe tab can deep-link
         * to it without an extra fetch (v4.3.5). Idempotent — the widget
         * emits on mount and on refresh(); either payload is fine.
         */
        onCollectiveLoaded(data) {
            this.collectivesCollective = data?.collective || null
        },

        openCreatePage() { this.newPageTitle = ''; this.showCreatePage = true },
        openDeletePage() { this.deletePageTarget = null; this.showDeletePage = true },
        selectDeletePage(uniqueId) {
            this.deletePageTarget = this.pagesData.subPages.find(p => String(p.uniqueId) === uniqueId) || null
        },
        /**
         * A page picked in the rail. Commits the deep-link and nothing else:
         * we are already on the Collectives view, so SET_VIEW would be a
         * no-op, and the store's clear-on-leave only fires for a view that
         * is not this one. AppEmbed routes the frame in place from there.
         *
         * v4.20.50: when that resolves to the URL AppEmbed already has (the
         * page was opened before and a link inside it was followed since, or
         * it is the landing page), its watcher never fires, so the frame has
         * to be told directly.
         */
        onCollectivePageOpen(url) {
            const before = this.collectivesUrl
            this.$store.commit('SET_COLLECTIVES_EMBED_PAGE_URL', url)
            if (this.collectivesUrl === before) {
                this.$refs.collectivesEmbed?.returnToUrl()
            }
        },

        openCreateWikiPage() { this.newWikiPageTitle = ''; this.showCreateWikiPage = true },

        /**
         * Create a new page inside the team's collective (v4.3.9). On
         * success, sets the store's one-shot collectivesEmbedPageUrl so the
         * Wiki iframe opens directly on the new page, then switches the
         * view to 'collectives'. The store clears the deep-link on the next
         * SET_VIEW away from 'collectives' so a later re-open of the tab
         * lands on the collective's landing page.
         */
        async submitCreateWikiPage() {
            const title = this.newWikiPageTitle.trim()
            if (!title) return
            this.creatingWikiPage = true
            try {
                const { data } = await axios.post(
                    generateUrl(`/apps/teamhub/api/v1/teams/${this.currentTeamId}/collectives/pages`),
                    { title },
                )
                if (data?.url) {
                    // v4.3.11 — commit the deep-link BEFORE showing the
                    // Wiki view so the AppEmbed mounts with the new URL in
                    // place, not with the collective's landing URL that
                    // then swaps a beat later. The old sequence (setView
                    // before URL commit, or preloadedViews miss) was the
                    // "opens in a new window" report — some browsers
                    // navigated top when the iframe's src changed
                    // mid-mount.
                    this.$store.commit('SET_COLLECTIVES_EMBED_PAGE_URL', data.url)
                    // Prime the preload set so the AppEmbed's v-if is
                    // already true before we flip currentView, avoiding
                    // any render race.
                    this.preloadedViews.add('collectives')
                }
                showSuccess(t('teamhub', 'Collectives page "{title}" created', { title: data?.title || title }))
                this.showCreateWikiPage = false
                // Refresh the widget so the new page shows up in its list too.
                this.$refs.widgetGrid?.refreshIntravox()
                // The rail is built from a fetch, so a page created here is
                // invisible to it until it refetches.
                this.$refs.collectivesRail?.refresh()
                // Jump to the Wiki tab — collectivesUrl computed picks up
                // the deep-link automatically.
                this.setView('collectives')
            } catch (e) {
                const msg = e?.response?.data?.error || e?.response?.data?.message || ''
                showError(msg
                    ? t('teamhub', 'Failed to create Collectives page: {error}', { error: msg })
                    : t('teamhub', 'Failed to create Collectives page'))
            } finally {
                this.creatingWikiPage = false
            }
        },

        /**
         * Create a page under this team's intranet page (v4.13.62).
         *
         * One POST to TeamHub, which owns the whole operation: the parent path,
         * the slug, and creating the team's own page first when it is missing
         * — the state that produced IntraVox's **"Permission denied: cannot
         * create pages in this location"**, which reads like a rights problem
         * and was not one. See `IntravoxService::createSubPage()`.
         *
         * v4.13.61 did the same thing from here, in three requests, with this
         * component deriving `{parentPath}/{teamSlug}` and its own slug of the
         * title and POSTing straight to `/apps/intravox/api/pages`. That was
         * the only place in the app that named an IntraVox route from the
         * browser, and it is why there were two slug rules over one page tree.
         */
        async submitCreatePage() {
            const title = this.newPageTitle.trim()
            if (!title) return
            this.creatingPage = true
            try {
                const teamId = this.currentTeam?.id
                if (!teamId) {
                    showError(t('teamhub', 'Cannot create page: team name not available'))
                    return
                }
                const { data } = await axios.post(
                    generateUrl(`/apps/teamhub/api/v1/teams/${teamId}/intravox/subpage`),
                    { title },
                )
                showSuccess(data?.result?.team_page_created
                    // TRANSLATORS: {title} is the page the user asked for. Said
                    // when this team had no intranet page of its own yet, so one
                    // was created to hold the new page.
                    ? t('teamhub', 'Page "{title}" created, in a new intranet page for this team', { title })
                    : t('teamhub', 'Page "{title}" created', { title }))
                this.showCreatePage = false
                this.$refs.widgetGrid?.refreshIntravox()
            } catch (e) {
                const msg = e?.response?.data?.error || e?.response?.data?.message || ''
                showError(msg ? t('teamhub', 'Failed to create page: {error}', { error: msg }) : t('teamhub', 'Failed to create page'))
            } finally {
                this.creatingPage = false
            }
        },

        async submitDeletePage() {
            if (!this.deletePageTarget) return
            const page = this.deletePageTarget
            this.deletingPage = true
            try {
                const deleteId = page.id
                    || (page.title || '').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/, '')
                    || page.uniqueId
                await axios.delete(generateUrl(`/apps/intravox/api/pages/${deleteId}`))
                showSuccess(t('teamhub', 'Page "{title}" deleted', { title: page.title }))
                this.showDeletePage = false
                this.deletePageTarget = null
                this.$refs.widgetGrid?.refreshIntravox()
            } catch (e) {
                const msg = e?.response?.data?.message || e?.response?.data?.error || ''
                showError(msg ? t('teamhub', 'Failed to delete page: {error}', { error: msg }) : t('teamhub', 'Failed to delete page'))
            } finally {
                this.deletingPage = false
            }
        },

        copyTeamLink() {
            const url = window.location.origin + generateUrl(`/apps/teamhub?team=${this.currentTeamId}`)
            if (navigator.clipboard?.writeText) {
                navigator.clipboard.writeText(url)
                    .then(() => showSuccess(t('teamhub', 'Team link copied to clipboard')))
                    .catch(() => this.fallbackCopy(url))
            } else {
                this.fallbackCopy(url)
            }
        },

        fallbackCopy(text) {
            const ta = document.createElement('textarea')
            ta.value = text
            ta.style.cssText = 'position:fixed;left:-999999px'
            document.body.appendChild(ta)
            ta.select()
            try {
                document.execCommand('copy')
                showSuccess(t('teamhub', 'Team link copied to clipboard'))
            } catch {
                showError(t('teamhub', 'Could not copy link'))
            }
            document.body.removeChild(ta)
        },
    },
}
</script>

<style scoped>
/* v4.10.10: replaced four inline style="" hints so the size comes from the token scale. */
.teamhub-pages-hint {
    margin: 0 0 var(--th-space-md);
    font-size: var(--th-font-meta);
    color: var(--color-text-maxcontrast);
}
.teamhub-pages-hint--tight {
    margin: 0;
}
/* Resource picker modal */
.teamhub-resource-picker {
    display: flex;
    flex-direction: column;
    gap: 8px;
    padding: 8px 0;
    min-width: 260px;
}
.teamhub-resource-picker__item {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 8px 12px;
    border: 1px solid var(--color-border);
    border-radius: var(--border-radius-small);
    background: var(--color-background-hover);
    cursor: pointer;
    text-align: start;
    font-size: var(--th-font-body);
    color: var(--color-main-text);
    transition: background var(--animation-quick);
}
.teamhub-resource-picker__item:hover {
    background: var(--color-primary-light);
}
.teamhub-resource-picker__item:focus-visible {
    outline: 2px solid var(--color-primary);
}
.teamhub-resource-picker__color {
    width: 12px;
    height: 12px;
    border-radius: 50%;
    flex-shrink: 0;
}
.teamhub-resource-picker__name {
    flex: 1;
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.teamhub-team-view {
    display: flex;
    flex-direction: column;
    height: 100%;
    overflow: hidden;
}

.teamhub-content {
    flex: 1;
    overflow: hidden;
    min-height: 0;
    position: relative;
}

/* v4.22.52 — the home on a tablet in landscape is one scrolling page. The
   banner, the phase stepper and the Project Compass stood still above two
   separately scrolling columns, which left about 230px of a 768px screen for
   the messages. Only on Home: every other tab keeps the fixed-height column
   its embedded app needs. The tab bar stays in view. */
.teamhub-team-view--flow {
    overflow-x: hidden;
    overflow-y: auto;
}

.teamhub-team-view--flow > * {
    flex-shrink: 0;
}

.teamhub-team-view--flow > .teamhub-tab-bar {
    position: sticky;
    inset-block-start: 0;
    z-index: 20;
}

.teamhub-team-view--flow > .teamhub-content {
    flex: 0 0 auto;
    overflow: visible;
}

/* Services tab (v4.10.41): the content area is a fixed-height column
   (.teamhub-content hides overflow), so the tab scrolls itself. */
.teamhub-services-tab {
    height: 100%;
    overflow-y: auto;
    box-sizing: border-box;
    padding: var(--th-space-lg, 16px) var(--th-space-xl, 24px);
}

/* v4.10.43 — not the whole width (Justin, 2026-09-25). */
.teamhub-services-tab > * {
    max-width: var(--th-page-width, 960px);
}

/* Collectives tab: page rail beside the frame (v4.8.8). The rail is a
   fixed column and the frame takes the rest; min-width:0 on the frame is
   what stops a wide page inside the iframe from pushing the rail off. */
.th-collectives-tab {
    display: flex;
    align-items: stretch;
    height: 100%;
    min-height: 0;
    overflow: hidden;
}

.th-collectives-tab__frame {
    flex: 1 1 auto;
    min-width: 0;
}

/* Narrow: the rail is a bar above the frame, and its panel is positioned
   against this tab. KEEP IN SYNC with COMPACT_QUERY in CollectivesPageRail. */
@media only screen and (max-width: 1024px) {
    .th-collectives-tab {
        position: relative;
        flex-direction: column;
        isolation: isolate;
    }

    /* v4.20.51: AppEmbed's iframe and loading skeleton carry z-index 1 and 2
       inside a viewport that is no stacking context, so they painted over the
       open page list and the Pages button looked dead. Isolated here, they
       stay below it whatever their numbers. */
    .th-collectives-tab__frame {
        min-height: 0;
        isolation: isolate;
    }
}

.teamhub-page-delete-list {
    display: flex;
    flex-direction: column;
    gap: 8px;
    max-height: 260px;
    overflow-y: auto;
}

</style>

<style>
/* v3.100.16: the dark-mode background override was retired.
   .teamhub-home-view now uses --color-background-dark which is already
   theme-aware (dark in dark mode, light-grey in light mode), so the
   explicit #000000 override became redundant. The mobile override
   remains because MobileWidgetView owns its own canvas and shouldn't
   inherit the parent backdrop. */
body[data-themes*="dark"] .teamhub-home-view--mobile {
    background: var(--color-main-background);
}
</style>
