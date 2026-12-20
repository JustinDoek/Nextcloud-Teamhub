<template>
    <NcContent app-name="teamhub">
        <NcAppNavigation :aria-label="t('teamhub', 'Teams navigation')">
            <!-- v4.10.10 — the primary create action is NC's own "new" button
                 (NcAppNavigationNew, design guide § Navigation), not a styled
                 list item. It sits in the navigation's default slot, which NC
                 renders above the list and already clears the sidebar toggle. -->
            <NcAppNavigationNew
                v-if="canCreateTeam"
                :text="t('teamhub', 'New team')"
                @click="startCreateTeam">
                <template #icon>
                    <Plus :size="ICON_BODY" />
                </template>
            </NcAppNavigationNew>
            <!-- v4.10.22 — the same place, for the member who may not create a
                 team here: asking for one is their version of the same action,
                 so it belongs where the action is, not on a page they may
                 never open. It moved off the My Work header for that reason.
                 v4.12.4 — no longer conditional on being in a team: the
                 dialog stopped asking which team the request comes from, so
                 a member of none has nothing missing. It is still conditional
                 on a service team answering. -->
            <NcAppNavigationNew
                v-else-if="canRequestTeam"
                :text="t('teamhub', 'Request team')"
                @click="workflowStartOpen = true">
                <template #icon>
                    <AccountMultiplePlusOutline :size="ICON_BODY" />
                </template>
            </NcAppNavigationNew>
            <template #list>
                <!-- Spacer to clear the show/hide sidebar toggle button when
                     there is no "new" button above the list. -->
                <div v-if="!canCreateTeam && !canRequestTeam" class="teamhub-nav-spacer" />

                <!-- v4.21.6 — the way back to the home screen's Today
                     overview once a team is open (DESIGN §2.295). First in
                     the list: it is where TeamHub opens. Licensed only, like
                     Today itself; on an unlicensed instance the home screen is
                     the welcome message and needs no entry (CLAUDE.md §
                     Permissions). Opening it leaves the team loaded, so going
                     back to the team is instant. -->
                <NcAppNavigationItem
                    v-if="homeShowsToday"
                    :name="t('teamhub', 'Today')"
                    :active="todayNavActive"
                    @click="showToday">
                    <template #icon>
                        <CalendarToday :size="ICON_BODY" />
                    </template>
                </NcAppNavigationItem>

                <NcAppNavigationItem
                    :name="t('teamhub', 'Browse teams')"
                    :active="activeView === 'browse'"
                    @click="showView('browse')">
                    <template #icon>
                        <Magnify :size="ICON_BODY" />
                    </template>
                </NcAppNavigationItem>

                <!-- v4.2.12 — Personal "What’s new" feed. Aggregates recent
                     messages from every team the user is a member of plus
                     public messages from other teams. Sits under Browse
                     Teams because it's a cross-team view, not a per-team one.
                     v4.3.0 — gated behind an active TeamHub license. The
                     backend endpoint enforces the gate too (SKILLS §Security
                     standards: frontend is not a security boundary). -->
                <NcAppNavigationItem
                    v-if="isLicensed"
                    :name="t('teamhub', 'What’s new')"
                    :active="activeView === 'feed'"
                    @click="showView('feed')">
                    <template #icon>
                        <Rss :size="ICON_BODY" />
                    </template>
                </NcAppNavigationItem>

                <!-- v4.5.21 — My Work. Sits directly under What's new, per the
                     information architecture: What's new is what happened in
                     the teams, My Work is what the teams are waiting on from
                     you.
                     v4.10.15 — no licence gate any more: the built-in
                     workflows (WorkflowHub) live here and work on every
                     instance; the aggregated queue inside the view is what
                     the licence decides, and the view says so itself.
                     The counter shows Action Required only. Showing the total
                     would put a permanent double-digit badge on the sidebar
                     that nobody can ever clear; Action Required is the number
                     that is genuinely meant to reach zero. -->
                <NcAppNavigationItem
                    :name="t('teamhub', 'My Work')"
                    :active="activeView === 'mywork'"
                    @click="showMyWork">
                    <template #icon>
                        <ClipboardCheckOutline :size="ICON_BODY" />
                    </template>
                    <template v-if="actionRequiredCount > 0" #counter>
                        <NcCounterBubble type="highlighted" :count="actionRequiredCount" />
                    </template>
                </NcAppNavigationItem>

                <!-- v4.10.25 — the service catalogue, for everybody who can
                     start something. Where a request begins; My Work above it
                     is where it is followed. Absent when nothing can be
                     started — an unlicensed instance, or one where no team
                     holds the services — rather than a page that says so
                     (CLAUDE.md § Permissions). -->
                <NcAppNavigationItem
                    v-if="hasServiceCatalogue"
                    :name="t('teamhub', 'Service catalog')"
                    :active="activeView === 'services'"
                    @click="showServices">
                    <template #icon>
                        <ViewGridOutline :size="ICON_BODY" />
                    </template>
                </NcAppNavigationItem>

                <NcAppNavigationCaption :name="t('teamhub', 'My Teams')" />

                <!-- v4.7.3 — personal grouping. Groups first, then the teams
                     that are in none of them as loose rows. There is no
                     catch-all group on purpose: a user who has grouped
                     nothing sees exactly the flat list that shipped before
                     this feature, with one empty Favorites row above it. -->
                <TeamNavGroup
                    v-for="group in sidebarTeamGroups.groups"
                    :key="group.id"
                    :group="group"
                    :active-team-id="activeView === 'team' ? currentTeamId : null"
                    :expanded-teams="expandedTeams"
                    @toggle="onGroupToggle"
                    @rename="onGroupRename"
                    @delete="onGroupDelete"
                    @select="selectTeamFromSidebar"
                    @manage="onSidebarManageTeam"
                    @copy-link="onSidebarCopyLink"
                    @invite="onSidebarInvite"
                    @email-members="onSidebarEmailMembers"
                    @leave="onSidebarLeave"
                    @pick-group="onGroupPickerOpen"
                    @create-group="onGroupCreate"
                    @toggle-expanded="onTeamExpandToggle" />

                <!-- v4.7.3 — the line between "filed" and "not filed yet".
                     Only drawn when there is something on both sides of it:
                     before the grouping preference has loaded there are no
                     group rows at all, and a user who has filed every team
                     has nothing below it — a rule with one side is just a
                     stray mark. An <li> because NcAppNavigation renders its
                     #list slot inside a <ul>, and aria-hidden because the
                     division is already carried by the group rows
                     themselves; announcing it twice adds nothing. -->
                <li
                    v-if="sidebarTeamGroups.groups.length && sidebarTeamGroups.ungrouped.length"
                    class="teamhub-nav-divider"
                    aria-hidden="true" />

                <TeamNavItem
                    v-for="team in sidebarTeamGroups.ungrouped"
                    :key="team.id"
                    :team="team"
                    :active="team.id === currentTeamId && activeView === 'team'"
                    :active-team-id="activeView === 'team' ? currentTeamId : null"
                    :expanded="expandedTeams[team.id] === true"
                    current-group-id=""
                    @select="selectTeamFromSidebar"
                    @manage="onSidebarManageTeam"
                    @copy-link="onSidebarCopyLink"
                    @invite="onSidebarInvite"
                    @email-members="onSidebarEmailMembers"
                    @leave="onSidebarLeave"
                    @pick-group="onGroupPickerOpen"
                    @create-group="onGroupCreate"
                    @toggle-expanded="onTeamExpandToggle" />

                <!-- v4.4.3 — role-shaped copy. "Create your first team above"
                     is wrong for a user who cannot create teams: there is no
                     New Team item above them to act on. SKILLS.md § Permissions
                     hides restricted actions rather than disabling them; the
                     same rule applies to advice.
                     Deliberately no buttons here — New Team and Browse Teams
                     already sit three rows up in this same column, so a button
                     would be duplicate chrome in a narrow space. The
                     content-area empty state carries the actions. -->
                <NcEmptyContent
                    v-if="!loading.teams && teams.length === 0"
                    :name="t('teamhub', 'No teams yet')"
                    :description="canCreateTeam
                        ? t('teamhub', 'Create the first team above')
                        : t('teamhub', 'Browse teams to find one to join')">
                    <template #icon>
                        <AccountGroup :size="iconHero" />
                    </template>
                </NcEmptyContent>

                <!-- v4.2.6 — sidebar footer. Rendered only on UNLICENSED
                     instances: brand mark + wordmark + "Community version"
                     label above the docs/help ? button. On licensed instances
                     (Active/Trial/Grace) the whole block is hidden — no
                     brand, no version tag, no help button. License state
                     comes from the member-callable /api/v1/license/entitlements
                     endpoint (loaded once on mount). Fails-open: if the
                     entitlements call fails we assume unlicensed so the
                     branding still appears rather than silently vanishing. -->
                <template v-if="!isLicensed">
                    <div class="teamhub-feedback-separator" />

                    <!-- v4.5.0 — Announcement callout. Auto-visible whenever
                         there is at least one unread announcement matching
                         this instance's version and this user's role. Sits
                         above the getting-started hint so it's the first
                         thing an unlicensed user sees. Purely instructional:
                         the callout points at the envelope button in the
                         brand row (like the getting-started hint points at
                         the ? button), and the envelope is the interactive
                         element. Dismissal happens in the canvas view via
                         "Got it, don't show again" — there is deliberately
                         no X here, so the user must open and read the
                         message to make it go away. -->
                    <li v-if="hasAnnouncements" class="teamhub-announcement-hint">
                        <p class="teamhub-announcement-hint__lead">
                            {{ announcementLead }}
                        </p>
                        <p class="teamhub-announcement-hint__click">
                            <span>{{ t('teamhub', 'Click the') }}</span>
                            <EmailOutline :size="ICON_BODY" aria-hidden="true" />
                            <span>{{ t('teamhub', 'below') }}</span>
                        </p>
                    </li>

                    <!-- v4.4.12 — "Getting started" callout. An unlabelled ?
                         glyph in a sidebar footer is not an affordance anyone
                         acts on; this names the destination before the click.
                         Styled as a speech bubble whose tail points down-right
                         at the button, but it is an ordinary block in the list
                         flow — no portal, no positioning library, and it reads
                         in DOM order for screen readers.
                         Inside the !isLicensed block, so it inherits the same
                         licence gate as the help button it points at: no
                         licensed instance can ever render it. Per-user opt-out
                         lives in Settings → Personal → TeamHub. -->
                    <li v-if="showGettingStartedHint" class="teamhub-hint">
                        <!-- Raw <button>, not NcButton: at 20 px this is below
                             NcButton's 44 px touch-target minimum, the same
                             carve-out SKILLS.md § "NcButton is the default"
                             grants chip-remove buttons. Six-lock circle recipe
                             per SKILLS.md § "UI shapes" — NC's global button
                             reset sets min-width AND min-height to 44 px and
                             would otherwise stretch this into an oval. -->
                        <NcButton
                            class="teamhub-hint__close"
                            :title="t('teamhub', 'Close')"
                            :aria-label="t('teamhub', 'Close')"
                            @click="dismissGettingStartedHint"
                            variant="tertiary"
                            size="small">
                            <template #icon>
                                <Close :size="ICON_INLINE" aria-hidden="true" />
                            </template>
                        </NcButton>
                        <!-- v4.4.15 — second line reads "Click the [icon]
                             below", with the icon rendered inline between
                             two translated fragments so the sentence names
                             the button by its glyph. The icon is aria-hidden
                             — the accessible name for the action lives on
                             the help button itself; the callout is context,
                             not a target. -->
                        <p class="teamhub-hint__lead">
                            {{ t('teamhub', 'Need help getting started?') }}
                        </p>
                        <p class="teamhub-hint__click">
                            <span>{{ t('teamhub', 'Click the') }}</span>
                            <HelpCircleOutlineIcon :size="ICON_BODY" aria-hidden="true" />
                            <span>{{ t('teamhub', 'below') }}</span>
                        </p>
                        <p class="teamhub-hint__sub">
                            {{ t('teamhub', 'You can disable this message by unchecking “Getting started” under Personal settings → TeamHub.') }}
                        </p>
                    </li>

                    <!-- v4.2.8 — brand mark + wordmark + tagline + help button
                         collapsed into a single row. Help button sits on the
                         right, pushed there by margin-left:auto on the button
                         wrapper, so the wordmark + tagline stay left-aligned
                         and the ? affordance mirrors the sidebar header rhythm. -->
                    <!-- v4.10.10 — per-user settings live where NC puts app
                         settings: an entry at the bottom of the navigation that
                         opens NcAppSettingsDialog. The same panel still renders
                         under Settings → Personal → TeamHub (personal.js). -->
                    <NcAppNavigationItem
                        :name="t('teamhub', 'Settings')"
                        @click="settingsOpen = true">
                        <template #icon>
                            <CogOutline :size="ICON_BODY" />
                        </template>
                    </NcAppNavigationItem>
                    <li class="teamhub-brand-item">
                        <div class="teamhub-brand__mark" aria-hidden="true">
                            <!-- v4.9.21 — the TeamHub beeldmerk (2026-09 brand sheet),
                                 the same geometry as img/logo.svg, inlined so it costs
                                 no request. A Hub Blue tile split by a Signal Orange
                                 diagonal: the team on the light field, the hub on the
                                 blue. Brand colours are literal by design — the tile is
                                 the same in both themes, which is what makes it read as
                                 the icon. Keep in step with img/logo.svg. -->
                            <svg viewBox="0 0 64 64" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="TeamHub">
                                <defs>
                                    <clipPath id="th-brand-tile"><rect x="2" y="2" width="60" height="60" rx="13" /></clipPath>
                                    <clipPath id="th-brand-field"><path d="M2 2H62L2 62Z" /></clipPath>
                                </defs>
                                <rect x="2" y="2" width="60" height="60" rx="13" fill="#245C80" />
                                <g clip-path="url(#th-brand-tile)">
                                    <path d="M2 2H62L2 62Z" fill="#FFFFFF" />
                                    <g clip-path="url(#th-brand-field)">
                                        <g fill="#328FB7">
                                            <circle cx="8" cy="22" r="4.4" />
                                            <rect x="0.5" y="28.5" width="12.5" height="14" rx="6.25" />
                                        </g>
                                        <g fill="#7FDDEE">
                                            <circle cx="37" cy="18" r="4.4" />
                                            <rect x="28" y="25" width="14" height="14" rx="7" />
                                        </g>
                                        <circle cx="24" cy="14" r="6.4" fill="#FB5000" />
                                        <rect x="14" y="22.5" width="19" height="20" rx="9.5" fill="#245C80" />
                                    </g>
                                    <path d="M2 62L62 2L62 8L8 62Z" fill="#FB5000" />
                                    <g stroke="#FFFFFF" stroke-width="1.6" stroke-linecap="round">
                                        <line x1="46" y1="46" x2="34" y2="53" />
                                        <line x1="46" y1="46" x2="53" y2="34" />
                                        <line x1="46" y1="46" x2="56" y2="56" />
                                        <line x1="46" y1="46" x2="38" y2="40" />
                                    </g>
                                    <g fill="#FFFFFF">
                                        <circle cx="34" cy="53" r="2.6" />
                                        <circle cx="53" cy="34" r="2.6" />
                                        <circle cx="56" cy="56" r="2.6" />
                                        <circle cx="38" cy="40" r="2.6" />
                                    </g>
                                    <circle cx="46" cy="46" r="5.2" fill="#FB5000" stroke="#FFFFFF" stroke-width="1.6" />
                                </g>
                            </svg>
                        </div>
                        <div class="teamhub-brand__text">
                            <!-- The woordmerk: "Team" in Hub Blue (white on dark), "Hub"
                                 in Signal Orange in both themes, per the brand sheet. -->
                            <span class="teamhub-brand__wordmark">Team<span class="teamhub-brand__wordmark-hub">Hub</span></span>
                            <span class="teamhub-brand__tagline">{{ t('teamhub', 'Community version') }}</span>
                        </div>
                        <div class="teamhub-brand__help">
                            <!-- v4.5.0 — Announcements envelope. This is
                                 THE interactive affordance for announcements
                                 — the callout above (.teamhub-announcement-hint)
                                 is purely instructional and points here.
                                 Clicking opens the first unread in the
                                 canvas view. -->

                            <NcButton
                                v-if="hasAnnouncements"
                                variant="tertiary"
                                :title="announcementTitle"
                                :aria-label="announcementTitle"
                                @click="openFirstAnnouncement">
                                <template #icon>
                                    <EmailOutline :size="ICON_BODY" />
                                </template>
                            </NcButton>
                            <NcButton
                                variant="tertiary"
                                :title="t('teamhub', 'Help & Documentation')"
                                :aria-label="t('teamhub', 'Help & Documentation')"
                                @click="openDocs">
                                <template #icon>
                                    <HelpCircleOutlineIcon :size="ICON_BODY" />
                                </template>
                            </NcButton>
                        </div>
                    </li>
                </template>
            </template>
        </NcAppNavigation>

        <NcAppSettingsDialog
            v-model:open="settingsOpen"
            :name="t('teamhub', 'TeamHub settings')"
            :show-navigation="true">
            <NcAppSettingsSection id="teamhub-personal" :name="t('teamhub', 'Personal')">
                <PersonalSettingsPanel
                    :presence-module-enabled="presenceModuleEnabled"
                    :initial-getting-started-hint="gettingStartedHint"
                    :focus-section="settingsFocus" />
            </NcAppSettingsSection>
        </NcAppSettingsDialog>

        <NcAppContent>
            <AnnouncementView
                v-if="activeView === 'announcement' && announcementFilename"
                :filename="announcementFilename"
                @dismissed="onAnnouncementDismissed"
                @close="closeAnnouncement" />

            <CreateTeamView
                v-else-if="activeView === 'create'"
                @created="onTeamCreated"
                @cancel="onCreateCancel" />

            <ManageTeamView
                v-else-if="activeView === 'manage' && currentTeam"
                :team="currentTeam"
                @description-updated="onDescriptionUpdated"
                @team-deleted="onTeamDeleted"
                @ownership-transferred="onOwnershipTransferred" />

            <BrowseTeamsView
                v-else-if="activeView === 'browse'"
                @team-joined="onTeamJoined"
                @team-opened="selectTeamFromSidebar" />

            <!-- v4.6.17 — a shared team link, opened by somebody who is not in
                 the team. Checked before the !currentTeamId branch below, which
                 would otherwise swallow it with the generic welcome screen. -->
            <TeamJoinView
                v-else-if="activeView === 'join' && joinTeamId"
                :key="joinTeamId"
                :team-id="joinTeamId"
                @joined="onJoinedViaLink"
                @open-team="onJoinedViaLink"
                @browse="showView('browse')" />

            <WhatsHappeningView
                v-else-if="activeView === 'feed' && isLicensed"
                @open-team="selectTeamFromSidebar"
                @open-team-talk="onOpenTeamTalk"
                @open-item="onOpenFeedItem" />

            <!-- v4.10.15 — rendered on every instance; the view handles the
                 licence gate of its aggregated queue itself and always shows
                 the workflow sections. -->
            <MyWorkView
                v-else-if="activeView === 'mywork'"
                @open-team="selectTeamFromSidebar"
                @open-item="onOpenMyWorkItem"
                @counts-changed="actionRequiredCount = $event" />

            <!-- v4.10.25 — the catalogue: where a request starts. Rendered
                 whenever the view is asked for, including from a stale deep
                 link on an instance that has since lost its desk; the page
                 has its own empty state for that. -->
            <ServiceCatalogueView v-else-if="activeView === 'services'" />

            <!-- v4.3.0 — license-required fallback for the feed view.
                 Reachable via a stale ?feed deep-link on an instance
                 whose license was removed after the sidebar was rendered. -->
            <NcEmptyContent
                v-else-if="activeView === 'feed' && !isLicensed"
                :name="t('teamhub', 'License required')"
                :description="t('teamhub', 'What’s new requires an active TeamHub license. Add or renew a license in Admin settings → License to unlock the feed.')">
                <template #icon><Rss :size="ICON_XL" /></template>
            </NcEmptyContent>

            <!-- v4.4.3 — the "no team selected" state covers two situations
                 that used to share one message: a user with no teams at all,
                 who is at an onboarding moment and needs somewhere to go, and
                 a user who simply hasn't picked a team yet, who just needs to
                 pick one. Splitting them lets the first carry actions without
                 showing "create your first team" to someone who has five.
                 While the team list is still loading we fall through to the
                 neutral "select a team" branch rather than flashing the
                 onboarding copy and then replacing it. -->
            <!-- v4.21.6 — also when Today is asked for from the sidebar or
                 ?today while a team stays open in the store. -->
            <template v-else-if="showsHome">
                <NcEmptyContent
                    v-if="!loading.teams && teams.length === 0 && !setupTasksLeadToToday"
                    :name="t('teamhub', 'Welcome to TeamHub')"
                    :description="canCreateTeam
                        ? t('teamhub', 'Teams are shared spaces for messages, files, calendars and tasks. Create your first team, or browse the ones you can join.')
                        : t('teamhub', 'Browse the teams on this server to find one to join, or ask a team admin to add you.')">
                    <template #icon>
                        <AccountGroup :size="iconHero" />
                    </template>
                    <template #action>
                        <!-- v4.6.2 — the two buttons used to stack. NcEmptyContent's
                             own `.empty-content__action` is a plain block: the
                             `display: flex` that would lay them out in a row is
                             scoped to `.modal-wrapper .empty-content__action` in
                             NC's stylesheet, and NcButton renders as a block-level
                             flex box, so outside a modal each button takes its own
                             line. Fixed with our own flex row INSIDE the slot —
                             slot content carries this component's scope attribute,
                             so plain scoped CSS reaches it and we never have to
                             :deep() into an NC component's internals. -->
                        <div class="th-welcome-actions">
                            <NcButton
                                v-if="canCreateTeam"
                                variant="primary"
                                @click="startCreateTeam">
                                <template #icon><Plus :size="iconNav" /></template>
                                {{ t('teamhub', 'New team') }}
                            </NcButton>
                            <NcButton
                                :variant="canCreateTeam ? 'secondary' : 'primary'"
                                @click="showView('browse')">
                                <template #icon><Magnify :size="iconNav" /></template>
                                {{ t('teamhub', 'Browse teams') }}
                            </NcButton>
                        </div>

                        <!-- v4.6.2 — NC admins land here on a fresh install with
                             nothing configured yet. The setup checklist is the one
                             surface that says what is still unset, and nothing in
                             the app pointed at it, so an admin who never opened
                             Administration settings never learned it existed.
                             Admin-only: a member has no Administration settings to
                             open, and SKILLS.md § Permissions hides what a role
                             cannot act on rather than showing it disabled.
                             It gates a link, never an action — every admin surface
                             behind it enforces its own server-side admin check. -->
                        <NcNoteCard
                            v-if="isNcAdmin"
                            class="th-welcome-admin-note"
                            type="info"
                            :heading="t('teamhub', 'Finish setting up TeamHub')">
                            <!-- TRANSLATORS: the → characters separate a
                                 navigation path through the Nextcloud admin
                                 UI. All three names are labels that appear
                                 elsewhere in this file — "Setup checklist"
                                 especially — so translate them the same way
                                 here or the path will not match what the
                                 admin actually sees on screen. -->
                            <p class="th-welcome-admin-note__body">
                                {{ t('teamhub', 'You are a Nextcloud administrator. Administration settings → TeamHub → Setup checklist shows what still needs configuring on this server.') }}
                            </p>
                            <NcButton
                                variant="secondary"
                                :href="adminSettingsUrl">
                                <template #icon><CogOutline :size="iconNav" /></template>
                                {{ t('teamhub', 'Open setup checklist') }}
                            </NcButton>
                        </NcNoteCard>
                    </template>
                </NcEmptyContent>

                <!-- v4.21.5 — the licence answer is not in yet: draw nothing
                     rather than one home screen and then the other. -->
                <div v-else-if="!licenseChecked" />

                <!-- v4.21.5 — a licensed instance: the Today day overview,
                     with the administrators' welcome message under its
                     greeting (DESIGN §2.294). It moved here from My Work. -->
                <TodayHome
                    v-else-if="homeShowsToday"
                    :welcome-message="welcomeMessage"
                    @open-item="onOpenMyWorkItem"
                    @open-team="selectTeamFromSidebar"
                    @show-overdue="showMyWorkOverdue"
                    @show-upcoming="showMyWorkUpcoming"
                    @show-whats-new="showView('feed')"
                    @license-gated="todayGated = true"
                    @changed="refreshMyWorkCount"
                    @open-roster="openTeamRoster"
                    @open-workplace-settings="openWorkplaceSettings" />

                <!-- v4.13.56 — the subline here can be written by a Nextcloud
                     administrator (Admin → TeamHub → Team creation → Welcome
                     page message). Only this branch: the one above is
                     onboarding copy for somebody with no teams, and it
                     explains the two buttons under it, so replacing it with
                     an instance message would leave those buttons unexplained
                     on the one screen where they matter most.
                     v4.21.5 — this is the unlicensed home screen; a licensed
                     one shows TodayHome above, which carries the message.

                     `description` is left out when a message is set, because
                     NcEmptyContent renders that prop as text and the message
                     is markdown. The slot carries the rendered HTML instead;
                     passing both would print the subline twice. -->
                <NcEmptyContent
                    v-else
                    :name="t('teamhub', 'Welcome to TeamHub')"
                    :description="welcomeMessage ? '' : t('teamhub', 'Select a team from the sidebar to get started')">
                    <template #icon>
                        <AccountGroup :size="iconHero" />
                    </template>
                    <template v-if="welcomeMessage" #description>
                        <!-- Sanitised by `renderMarkdown`, the team-message
                             renderer: DOMPurify with a fixed tag allowlist and
                             an img-src hook. The author is a Nextcloud
                             administrator, who can already run markdown
                             through this app in a team message, so this adds
                             no reach they did not have. -->
                        <div class="th-welcome-message" v-html="renderedWelcomeMessage" />
                    </template>
                </NcEmptyContent>
            </template>

            <!-- v4.14.15 - a team this server does not own. Before the
                 TeamView branch, which would otherwise draw seven module tabs
                 over data that lives on the owning instance. -->
            <!-- v4.22.16 (DESIGN §2.325): until the owner has answered, or
                 when it cannot serve the team. Once it has, TeamView draws
                 the team and the proxy carries its calls to the owner. -->
            <RemoteTeamView
                v-else-if="currentTeamIsRemote && remoteTeamStatus !== 'ready'"
                :key="'remote-' + currentTeamId"
                :team-id="currentTeamId"
                :owner-status="remoteTeamStatus"
                :owner-message="remoteTeamMessage" />

            <TeamView
                v-else
                :key="currentTeamId"
                @show-manage-team="showView('manage')"
                @team-left="onTeamLeft" />
        </NcAppContent>

        <!-- v4.13.2 — compliments (DESIGN §2.186). Both dialogs are mounted
             here rather than in TeamView for the same reason the group picker
             below is: the Compliment entry lives in Nextcloud's contacts
             menu, which opens from an avatar anywhere in the app — a message
             card, a Deck card, a decision, My Work — and the party popup is
             not about a team at all. -->
        <ComplimentComposeDialog
            v-if="complimentTarget"
            :open="!!complimentTarget"
            :target="complimentTarget"
            :team-id="currentTeamId || ''"
            @update:open="onComplimentComposeOpen"
            @sent="complimentTarget = null" />

        <!-- v4.13.56 — the forced message to a Nextcloud administrator.
             Mounted at the app root, not inside a view: it is about the
             instance rather than about any team, and an administrator must
             meet it whichever screen they land on. Above the party dialogs so
             it is the one in front when both would fire on the same load. -->
        <AnnouncementDialog
            v-if="announcementPopup"
            :key="announcementPopup"
            :filename="announcementPopup"
            @closed="onAnnouncementPopupClosed"
            @dismissed="onAnnouncementPopupDismissed" />

        <BirthdayPartyDialog :open="birthdayPartyOpen && !partyOpen" :display-name="birthdayPartyName"
            @dismiss="dismissBirthdayParty" />
        <AnniversaryPartyDialog
            :open="!!anniversaryCelebrations.length && !partyOpen && !birthdayPartyOpen"
            :celebration="anniversaryCelebrations[0] || null"
            @dismiss="dismissAnniversaryParty" />

        <ComplimentPartyDialog
            :open="partyOpen"
            :total="unseenCompliments.total"
            :senders="unseenCompliments.senders"
            @dismiss="dismissCompliments" />

        <!-- v4.7.15 — filing a team under a sidebar group. Mounted here
             rather than in TeamView because it is reached from any team's
             row, including teams the reader is not currently looking at.
             v-if rather than an `open` prop so the radios are rebuilt for
             each team, matching how the rest of the app mounts a dialog. -->
        <TeamGroupPickerModal
            v-if="groupPicker"
            :team-id="groupPicker.teamId"
            :team-name="groupPicker.teamName"
            :current-group-id="groupPicker.groupId"
            :groups="sidebarTeamGroups.groups"
            @assign="onTeamAssignGroup"
            @close="groupPicker = null" />

        <!-- v4.10.22 — moved here with its button. v4.12.4 — it no longer
             asks which team is asking (a new team is asked for by a person);
             it asks for the name, the template, the profile and the reason,
             and the request is recorded against the desk that answers it. -->
        <!-- v4.20.19 — a meeting's wrap-up, opened from the organiser's My
             Work row (DESIGN §2.271). Over the team the row switched to. -->
        <MeetingWrapUpDialog
            v-if="wrapUp"
            :team-id="wrapUp.teamId"
            :object-id="wrapUp.objectId"
            :start="wrapUp.start"
            @close="wrapUp = null"
            @done="onWrapUpDone" />

        <WorkflowStartDialog
            v-if="workflowStartOpen"
            :busy="$store.state.workflows.busyId === 0"
            :error="workflowStartError"
            @close="workflowStartOpen = false; workflowStartError = ''"
            @submit="submitWorkflowStart" />

    </NcContent>
</template>

<script>
import { mapState, mapActions, mapGetters, mapMutations } from 'vuex'
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import { emit } from '@nextcloud/event-bus'
import { generateUrl, getRootUrl } from '@nextcloud/router'
import { readTabLink } from './lib/pageLink.js'
import { MY_WORK_TAB, TODO_BAND, normaliseTab } from './lib/myWorkTabs.js'
import axios from '@nextcloud/axios'
import { loadState } from '@nextcloud/initial-state'
import logger from './logger.js'
import { NcContent, NcAppNavigation, NcAppNavigationNew, NcAppNavigationItem, NcAppNavigationCaption, NcAppSettingsDialog, NcAppSettingsSection, NcAppContent, NcEmptyContent, NcCounterBubble, NcButton, NcNoteCard } from '@nextcloud/vue'
import { showSuccess, showError, showInfo, showWarning } from '@nextcloud/dialogs'
import { getCurrentUser } from '@nextcloud/auth'
import AccountGroup from 'vue-material-design-icons/AccountGroup.vue'
import Plus from 'vue-material-design-icons/Plus.vue'
import AccountMultiplePlusOutline from 'vue-material-design-icons/AccountMultiplePlusOutline.vue'
import Magnify from 'vue-material-design-icons/Magnify.vue'
import Rss from 'vue-material-design-icons/Rss.vue'
import CalendarToday from 'vue-material-design-icons/CalendarToday.vue'
import HelpCircleOutlineIcon from 'vue-material-design-icons/HelpCircleOutline.vue'
import CogOutline from 'vue-material-design-icons/CogOutline.vue'
import Close from 'vue-material-design-icons/Close.vue'
// Also the icon on the sidebar's "Email all members" action (v4.6.26).
import EmailOutline from 'vue-material-design-icons/EmailOutline.vue'
import ClipboardCheckOutline from 'vue-material-design-icons/ClipboardCheckOutline.vue'
import { fileOpenUrl } from './lib/filesCollab.js'
// v4.13.56 — the team-message renderer, for the welcome page's
// admin-written subline. Not a second markdown pipeline: this is the
// same sanitiser the message stream and the feed already use.
import { renderMarkdown } from './lib/messageMarkdown.js'

// v4.4.12 — session-scoped "user closed the Getting started callout" flag.
// Wrapped because sessionStorage throws in Safari private mode and is absent
// in SSR/test contexts; a storage failure must never take down the sidebar.
const HINT_CLOSED_KEY = 'teamhub:getting-started-closed'

/**
 * The session key that keeps a cleared announcement popup closed until the
 * next sign-in (v4.13.56). Per filename, and a filename is pinned to one app
 * version by `announcements/registry.json`, so a new version's message is a
 * new key and comes back as it should.
 */
function announcementAckKey(filename) {
    return 'teamhub:announce-ack:' + filename
}

function readSessionFlag(key) {
    try {
        return window.sessionStorage?.getItem(key) === '1'
    } catch (e) {
        return false
    }
}

function writeSessionFlag(key) {
    try {
        window.sessionStorage?.setItem(key, '1')
    } catch (e) {
        // Non-fatal: the callout simply reappears on the next page load.
    }
}
import TeamView from './components/TeamView.vue'
// v4.14.15 - a team another server owns. Rendered instead of TeamView, never
// inside it: every module in TeamView reads and writes TeamHub tables on this
// instance, and a team owned elsewhere keeps its data on the owner's
// (DESIGN 2.256).
import RemoteTeamView from './components/RemoteTeamView.vue'
import BrowseTeamsView from './components/BrowseTeamsView.vue'
import ManageTeamView from './components/ManageTeamView.vue'
import CreateTeamView from './components/CreateTeamView.vue'
import WhatsHappeningView from './components/WhatsHappeningView.vue'
import TodayHome from './components/TodayHome.vue'
import AnnouncementView from './components/AnnouncementView.vue'
import AnnouncementDialog from './components/AnnouncementDialog.vue'
import ComplimentComposeDialog from './components/ComplimentComposeDialog.vue'
import ComplimentPartyDialog from './components/ComplimentPartyDialog.vue'
import BirthdayPartyDialog from './components/BirthdayPartyDialog.vue'
import AnniversaryPartyDialog from './components/AnniversaryPartyDialog.vue'
import MyWorkView from './components/MyWorkView.vue'
import ServiceCatalogueView from './components/ServiceCatalogueView.vue'
import ViewGridOutline from 'vue-material-design-icons/ViewGridOutline.vue'
import TeamJoinView from './components/TeamJoinView.vue'
import TeamGroupPickerModal from './components/TeamGroupPickerModal.vue'
import WorkflowStartDialog from './components/mywork/WorkflowStartDialog.vue'
import MeetingWrapUpDialog from './components/MeetingWrapUpDialog.vue'
import TeamNavGroup from './components/TeamNavGroup.vue'
import TeamNavItem from './components/TeamNavItem.vue'
import PersonalSettingsPanel from './components/PersonalSettingsPanel.vue'
import { loadClaimStatus } from './api/serviceTeams.js'
import { todayIso } from './lib/localDate.js'
import { followNextcloudHours } from './lib/workingHoursDav.js'
import { ICON_NAV, ICON_HERO, ICON_BODY, ICON_INLINE, ICON_XL } from './constants/uiTokens.js'
import { OPEN_KIND, OPEN_PAGE, TEAMHUB_VIEW_TARGETS } from './constants/myWork.js'

export default {
    name: 'App',
    components: {
        NcContent, NcAppNavigation, NcAppNavigationNew, NcAppNavigationItem, NcAppNavigationCaption, NcAppSettingsDialog, NcAppSettingsSection, NcAppContent, NcEmptyContent, NcCounterBubble, NcButton, NcNoteCard,
        PersonalSettingsPanel,
        AccountGroup, Plus, Magnify, Rss, CalendarToday, HelpCircleOutlineIcon,
        CogOutline, Close, EmailOutline,
        ClipboardCheckOutline,
        TeamView, RemoteTeamView, BrowseTeamsView, ManageTeamView, CreateTeamView, WhatsHappeningView, TodayHome, AnnouncementView, AnnouncementDialog,
        ComplimentComposeDialog, ComplimentPartyDialog, BirthdayPartyDialog, AnniversaryPartyDialog,
        MyWorkView, ServiceCatalogueView, ViewGridOutline,
        TeamGroupPickerModal, TeamJoinView, TeamNavGroup, TeamNavItem,
        AccountMultiplePlusOutline, WorkflowStartDialog, MeetingWrapUpDialog,
    },
    data() {
        return {
            ICON_BODY,
            ICON_INLINE,
            ICON_XL,
            activeView: null,
            // v4.7.15 — the team whose sidebar group is being picked, as
            // { teamId, teamName, groupId }. Null whenever the dialog is shut.
            groupPicker: null,
            // v4.20.19 — the meeting being wrapped up, as
            // { teamId, objectId, start }. Null whenever the dialog is shut.
            wrapUp: null,
            // v4.21.10 — the setup tasks of a fresh installation (DESIGN
            // §2.298), from the page's initial state: whether to record today
            // as their due date, and how many are open. Open tasks put a
            // person with no teams on Today instead of the welcome screen.
            setupTasks: loadState('teamhub', 'setupTasks', { seed: false, open: 0 }),
            // v4.13.2 — the person being complimented, as
            // { uid, displayName }, set by the contacts-menu entry. Null
            // whenever the composer is shut.
            complimentTarget: null,
            // v4.13.2 — compliments waiting for this person, fetched once on
            // mount. `partyOpen` is separate from `total > 0` so closing the
            // popup does not depend on the payload having been cleared, and
            // so the ids are still here when the "mark seen" call is made.
            unseenCompliments: { total: 0, ids: [], senders: [] },
            partyOpen: false,
            birthdayPartyOpen: false,
            birthdayPartyName: '',
            anniversaryCelebrations: [],
            // v4.6.17 — team behind a shared ?team= link that the current user
            // is not in. Drives TeamJoinView; null at every other moment.
            joinTeamId: null,
            canCreateTeam: true,
            // v4.10.22 — the "Request a new team" dialog, moved here from the
            // My Work header with its button.
            workflowStartOpen: false,
            workflowStartError: '',
            // v4.10.23 — does a licensed instance have a team answering the
            // Nextcloud services? Starts FALSE and stays false if the read
            // fails: this one fails CLOSED, unlike canCreateTeam above.
            teamRequestAnswerable: false,
            // v4.12.4 — and which team that is. A request for a new team
            // names no asking team any more, so it is opened against the
            // desk itself — the same team id the Services page sends for a
            // personal request (ServiceRequestDialog, v4.10.44).
            teamRequestDeskId: '',
            // v4.6.2 — is the current user an NC admin? Rides the existing
            // can-create-team fetch. Starts FALSE and stays false if that call
            // fails: canCreateTeam fails OPEN because hiding a button a user is
            // entitled to press is the worse error, but this one fails CLOSED —
            // pointing a non-admin at Administration settings is a dead end,
            // and the checklist pointer going quiet costs nothing.
            isNcAdmin: false,
            // True when the NC sidebar renders as an overlay that should
            // auto-close on selection: phone portrait (≤768px) OR tablet
            // portrait (≤1024px and orientation:portrait).
            isMobileSidebar: false,
            _mobileSidebarMql: null,
            _mobileSidebarMqlHandler: null,
            // v4.2.7 — license state for the sidebar footer. Read once on
            // mount via /api/v1/license/entitlements (member-callable, unlike
            // /admin/license which requires admin). enforcementLevel is one
            // of: 'none' (fully active) | 'grace' | 'soft-lock' | 'unlicensed'.
            // Kept nullable — `null` means "not yet loaded or errored"; the
            // isLicensed computed treats null as licensed=true so the brand
            // block on licensed instances never flashes before hiding.
            licenseEntitlements: null,
            // v4.21.5 — true once the entitlements answered (or failed). The
            // home screen draws Today or the welcome message by that answer
            // and neither before it, so a licensed user never sees the
            // welcome screen flash and turn into Today.
            licenseChecked: false,
            // v4.21.5 — Today answered the licence gate while open (a licence
            // that lapsed mid-session): the home falls back to the welcome
            // message until the next reload.
            todayGated: false,
            // v4.4.12 — per-user "Getting started" callout above the help
            // button. Starts FALSE and is switched on by the preferences
            // fetch, so a user who turned it off never sees it flash back on
            // during load. Errors leave it false — a hint that silently
            // stays hidden is a better failure than one that reappears
            // after the user opted out.
            gettingStartedHint: false,
            settingsOpen: false,
            // v4.21.51 — the section the settings dialog scrolls to when it is
            // opened from somewhere that names one (Today's People card).
            settingsFocus: null,
            // v4.4.12 — the X closes the callout for the rest of the browser
            // session. Deliberately NOT the same thing as the personal-settings
            // switch: the callout's own copy points the user at that switch for
            // a permanent opt-out, so making X write the preference would make
            // that sentence wrong. sessionStorage rather than component state
            // so an F5 doesn't bring it straight back.
            gettingStartedHintClosed: readSessionFlag(HINT_CLOSED_KEY),
            // v4.4.17 — in-app announcements from TeamHub HQ. Unlicensed-only,
            // filtered server-side by version + role + dismissal state. Empty
            // array while the fetch is in flight so the envelope never flashes
            // on a licensed instance that briefly appears unlicensed during load.
            announcements: [],
            // Which announcement is currently open in the main canvas. `null`
            // when the announcement view is not active.
            announcementFilename: null,
            // v4.13.56 — the welcome page's subline as a Nextcloud
            // administrator wrote it, '' when none is set. Fetched on mount
            // rather than when the welcome branch first renders: the fetch is
            // one small GET and a lazy one would show the shipped line and
            // then swap it, which looks like a glitch on the first screen a
            // user sees.
            welcomeMessage: '',
            // v4.13.56 — the announcement being forced on a Nextcloud
            // administrator, or null. A different surface from the canvas view
            // above and they never run together: `role: 'admin'` announcements
            // become this dialog, `role: 'everyone'` ones stay on the envelope.
            // See AnnouncementDialog.vue for why.
            announcementPopup: null,
            // v4.5.21 — Action Required count for the My Work sidebar badge.
            // Fetched once on mount and refreshed whenever the user leaves the
            // My Work view, deliberately NOT polled: the counts endpoint fans
            // out to every provider, and a per-minute fan-out for every logged
            // in user is a real cost for a number that changes slowly. The
            // badge is therefore "correct when you arrive and after you act",
            // not live.
            actionRequiredCount: 0,
        }
    },
    computed: {
        ...mapState(['teams', 'currentTeamId', 'loading', 'presenceModuleEnabled']),
        ...mapGetters(['currentTeam', 'sidebarTeamGroups']),

        /**
         * v4.14.15 - is the open team one another server owns? The server
         * sets `is_remote` on those sidebar rows and on no others, so this is
         * false on every instance that does not federate and on every local
         * team. It decides which view renders; the store's `selectTeam`
         * reads the same field to skip the module fetches.
         */
        currentTeamIsRemote() {
            return this.currentTeam?.is_remote === true
        },

        /** v4.22.16 - `loading`, `ready` or `unavailable` for the open remote team. */
        remoteTeamStatus() {
            const remote = this.$store.state.remoteTeamState
            return remote?.teamId === this.currentTeamId ? remote.status : 'loading'
        },

        remoteTeamMessage() {
            const remote = this.$store.state.remoteTeamState
            return remote?.teamId === this.currentTeamId ? (remote.message || '') : ''
        },

        /**
         * v4.12.2 - which teams have their sub-team list open. Read straight
         * off the store rather than through a getter: it is a plain map and
         * the sidebar hands it to every row at once.
         */
        expandedTeams() {
            return this.$store.state.expandedTeams || {}
        },
        // v4.10.25 — `hasCatalogue` is the Services entry: something can be
        // started.
        // v4.10.26 — the global *Service desk* entry beside it is gone: the
        // desk is worked on the service team itself (`/service-teams`), where
        // the page cannot be ambiguous about which team it means.
        ...mapGetters('serviceTeams', {
            hasServiceCatalogue: 'hasCatalogue',
        }),

        /**
         * Show "Request team" only to somebody who cannot create one here.
         * The two are the same intent at different permission levels, which
         * is why they share the one place in the navigation and are never
         * both present.
         *
         * v4.12.4 — the "member of at least one team" condition is gone with
         * the *Ask from team* field it existed for. The request is recorded
         * against the service team that answers it, so somebody in no team
         * can ask, which is the person most likely to need to.
         */
        canRequestTeam() {
            return !this.canCreateTeam
                // v4.10.23 — and somebody answers. Without a licence, or
                // with no team holding the Nextcloud services, the server
                // refuses the workflow at `canStart()` and the button would
                // open a dialog whose only outcome is an error.
                // v4.12.4 — the desk's id is what the request is opened
                // against, so without it there is nothing to open.
                && this.teamRequestAnswerable
                && this.teamRequestDeskId !== ''
        },
        // Icon-size tokens for the template. MDI's :size prop needs a number
        // at compile time and cannot read a CSS variable, so the scale is
        // mirrored in JS (src/constants/uiTokens.js). Exposed as computeds to
        // match the pattern in WidgetCollapseButton.vue.
        iconNav() { return ICON_NAV },
        iconHero() { return ICON_HERO },

        /**
         * v4.6.2 — deep link to Administration settings → TeamHub. The section
         * id comes from Settings\AdminSection::getID(); built through
         * generateUrl so it survives a sub-directory install rather than
         * hardcoding an absolute path.
         */
        adminSettingsUrl() {
            return generateUrl('/settings/admin/teamhub')
        },
        /**
         * True when a currently-honoured license is installed (Active, Trial,
         * or Grace). Determines whether the sidebar hides the branding + help
         * footer.
         *
         * v4.2.7 — defaults to TRUE while the entitlements call is in-flight
         * or if it errored, so the branding never briefly flashes on a
         * licensed instance before hiding. The trade-off is that a genuinely
         * unlicensed instance won't see the brand block for the few hundred
         * milliseconds it takes the endpoint to respond — an acceptable
         * silence on unlicensed vs a broken-looking flicker on licensed.
         */
        isLicensed() {
            if (this.licenseEntitlements === null) return true
            const level = this.licenseEntitlements.enforcementLevel
            return level === 'none' || level === 'grace'
        },

        /**
         * v4.21.5 — the home screen shows Today (DESIGN §2.294). Licensed
         * only, and an unknown answer counts as unlicensed: Today's five
         * reads would each answer 403, so it is hidden rather than left to
         * fail (CLAUDE.md § Permissions). The server gates every one of them.
         */
        /**
         * v4.21.6 — the home branch's condition: no team open, or Today asked
         * for by name (its sidebar entry, `?today`). Only reached in the
         * template after every named view above it, so a view those branches
         * could not draw (Manage team without a team) still falls through to
         * the home screen, as before.
         */
        showsHome() {
            return this.activeView === 'today' || !this.currentTeamId
        },

        /**
         * v4.21.6 — the Today sidebar entry is highlighted only when the home
         * screen is what is on screen, not when My Work or another named view
         * is open without a team.
         */
        todayNavActive() {
            if (this.activeView === 'today') {
                return true
            }
            const named = ['create', 'browse', 'feed', 'mywork', 'services']
            return !this.currentTeamId && !named.includes(this.activeView)
                && !(this.activeView === 'announcement' && this.announcementFilename)
                && !(this.activeView === 'join' && this.joinTeamId)
                && !(this.activeView === 'manage' && this.currentTeam)
        },

        /**
         * v4.21.10 — somebody with no teams but open setup tasks gets Today,
         * where the tasks are, instead of the welcome screen (Justin,
         * 2026-12-04, DESIGN §2.298). While the licence answer is still out
         * the welcome screen is held back too, so it does not flash before
         * Today; without a licence there is no Today and the welcome screen
         * stays.
         */
        setupTasksLeadToToday() {
            return (Number(this.setupTasks?.open) || 0) > 0
                && (!this.licenseChecked || this.homeShowsToday)
        },

        homeShowsToday() {
            const level = this.licenseEntitlements?.enforcementLevel
            return this.licenseChecked && !this.todayGated && (level === 'none' || level === 'grace')
        },

        // v4.4.17 — sidebar envelope visibility. The server already filters
        // by license state, but keep the frontend guard so the envelope
        // never renders on a licensed instance if the /announcements call
        // races the /entitlements one.
        hasAnnouncements() {
            return !this.isLicensed && this.announcements.length > 0
        },

        announcementTitle() {
            return n(
                'teamhub',
                'A new message from TeamHub',
                '{n} new messages from TeamHub',
                this.announcements.length,
                { n: this.announcements.length },
            )
        },

        announcementLead() {
            return n(
                'teamhub',
                'A new message from TeamHub is waiting for you.',
                '{n} new messages from TeamHub are waiting for you.',
                this.announcements.length,
                { n: this.announcements.length },
            )
        },

        /**
         * The welcome page's subline, rendered (v4.13.56).
         *
         * `renderMarkdown` with no member map: a notice written by a
         * Nextcloud administrator has no team to resolve an `@name` against,
         * and an empty map is the renderer's own default anyway. Its output is
         * DOMPurify-sanitised, which is what makes `v-html` acceptable on
         * this one.
         */
        renderedWelcomeMessage() {
            return this.welcomeMessage ? renderMarkdown(this.welcomeMessage) : ''
        },

        /**
         * v4.4.12 — true when the content area is showing the "Welcome to
         * TeamHub" landing state rather than a team, the wizard, Browse or
         * the feed.
         *
         * Mirrors the template's else-if chain exactly: the landing branch is
         * `v-else-if="!currentTeamId"` after create / manage / browse / feed.
         * `manage` is deliberately NOT excluded here — its branch also
         * requires `currentTeam`, which cannot be set while `currentTeamId`
         * is empty, so a stray `activeView === 'manage'` with no team falls
         * through to the landing state and should still count as landing.
         */
        isLandingView() {
            if (this.currentTeamId) return false
            return this.activeView !== 'create'
                && this.activeView !== 'browse'
                && this.activeView !== 'feed'
        },

        /**
         * v4.4.12 — the callout renders only when all four hold:
         *   - the instance is positively known to be unlicensed
         *   - the user hasn't opted out in personal settings
         *   - they haven't closed it this browser session
         *   - they are on the landing page, not inside a team
         *
         * The template already sits inside `v-if="!isLicensed"`; repeating
         * the condition here keeps the rule readable at the single place that
         * decides it, and means a future move of the block can't silently
         * drop the gate.
         */
        showGettingStartedHint() {
            return !this.isLicensed
                && this.gettingStartedHint
                && !this.gettingStartedHintClosed
                && this.isLandingView
        },
    },
    watch: {
        /** v4.21.51 — a plain open of the dialog lands at the top again. */
        settingsOpen(open) {
            if (!open) {
                this.settingsFocus = null
            }
        },
        /**
         * v4.5.21 — refresh the My Work badge whenever the user leaves the
         * view. A watcher rather than a hook inside showView(), because
         * activeView is also set directly by selectTeamFromSidebar,
         * startCreateTeam and onOpenMyWorkItem — and "leaving My Work by
         * opening one of its items" is precisely the case where the count has
         * most likely just changed.
         */
        activeView(next, previous) {
            if (previous === 'mywork' && next !== 'mywork') {
                this.refreshMyWorkCount()
            }
        },
    },

    async mounted() {
        // v4.21.52 — People's availability from the page, so Today's settings
        // dialog shows My workplace before any team's layout has set it.
        this.$store.commit('SET_PRESENCE_MODULE_ENABLED', loadState('teamhub', 'presenceModuleEnabled', false) === true)
        // Detect viewport states where NC's sidebar renders as an overlay.
        // We auto-close it after the user selects a team / action, matching
        // expected mobile nav behaviour without building a custom drawer.
        // Matches: phone (≤768px any orientation) OR tablet portrait (≤1024px portrait).
        if (typeof window !== 'undefined' && window.matchMedia) {
            const query = '(max-width: 768px), (max-width: 1024px) and (orientation: portrait)'
            this._mobileSidebarMql = window.matchMedia(query)
            this.isMobileSidebar = this._mobileSidebarMql.matches
            this._mobileSidebarMqlHandler = (e) => { this.isMobileSidebar = e.matches }
            if (typeof this._mobileSidebarMql.addEventListener === 'function') {
                this._mobileSidebarMql.addEventListener('change', this._mobileSidebarMqlHandler)
            } else if (typeof this._mobileSidebarMql.addListener === 'function') {
                this._mobileSidebarMql.addListener(this._mobileSidebarMqlHandler)
            }
        }

        await Promise.all([
            this.fetchTeams(),
            this.fetchCanCreateTeam(),
            // v4.10.23 — whether "Request team" has anybody to go to, and
            // (v4.12.4) which desk that is, since the request is opened on it.
            this.fetchServiceClaim(),
            // v4.7.3 — in parallel, not after: the sidebar needs the teams
            // and their grouping together, and the getter falls back to a
            // flat list until this lands, so a slow read degrades rather
            // than blocks.
            this.fetchTeamGroups(),
            // v4.10.25 — what any desk offers, for the Services nav entry.
            // Silent on every failure: an unlicensed instance answers 403
            // and the entry is simply absent.
            this.$store.dispatch('serviceTeams/loadCatalogue'),
            // v4.10.27 — the desks this person works, for the unclaimed badge
            // behind each service team's name. Teams only, no queue: the
            // queue is read by the widget on the team's own home.
            this.$store.dispatch('serviceTeams/loadDesks'),
            // v4.13.2 — compliments waiting since this person's last visit.
            // In this batch and not after the deep link: the popup is about
            // them, not about whichever team the URL happens to open.
            this.fetchUnseenCompliments(),
            // v4.21.5 — in the first batch, not after the deep link: the home
            // screen shows Today or the welcome message by this answer, and
            // draws neither until it is in.
            this.fetchLicenseEntitlements(),
            // v4.21.10 — record today as the setup tasks' due date, once.
            this.seedSetupTasks(),
        ])

        // Birthday party waits until the compliments check has completed. If
        // both exist, the compliments dialog is shown first, followed by the
        // birthday greeting when it closes — never two modal dialogs at once.
        await this.fetchBirthdayCelebration()
        await this.fetchAnniversaryCelebrations()

        // v3.75.1 — consume ?team=…&decision=… deep link.
        // Used by approver-meeting descriptions and any future "open this
        // proposal" entry point (Talk message, email link, etc).
        // Done after fetchTeams so the team list is available before we
        // try to select one.
        await this.consumeDeepLink()

        // Poll for new messages every 60s so the unread badge stays current
        // without requiring a page reload. Uses refreshUnreadCounts (silent —
        // no loading spinner) rather than fetchTeams to avoid UI flicker.
        //
        // v4.13.18 — and not while the tab is hidden. This fired once a minute
        // for every open tab of every user for as long as the browser was
        // running, including the dozen tabs nobody has looked at since
        // Tuesday, and nothing reads a counter bubble that is not on screen.
        // The `visibilitychange` handler below refreshes on the way back in,
        // so a backgrounded tab costs nothing and is still current the moment
        // it is looked at.
        this._unreadPollInterval = setInterval(() => {
            if (document.visibilityState !== 'visible') return
            this.$store.dispatch('refreshUnreadCounts')
            // v4.13.20 — and the open team's own stream, which until now was
            // the one thing the badge pointed at and nothing refreshed. The
            // action no-ops unless a team is open on page 1, so this costs a
            // second GET only while somebody is actually reading a team.
            if (this.activeView === 'team') {
                this.$store.dispatch('refreshMessages')
            }
        }, 60000)

        // v4.2.6 — the licence entitlements: since v4.21.5 fetched in the
        // first batch above (fetchLicenseEntitlements), because the home
        // screen waits on the answer to choose between Today and the
        // welcome message.

        // v4.4.12 — per-user preferences for the sidebar "Getting started"
        // callout. Fetched after the entitlements call because the callout
        // can only render on an unlicensed instance anyway; a licensed
        // instance pays one extra GET on load and renders nothing, which is
        // cheaper than threading the preference through the licence
        // endpoint's response shape. Errors leave the hint hidden.
        try {
            const { data } = await axios.get(generateUrl('/apps/teamhub/api/v1/preferences'))
            this.gettingStartedHint = !!data?.gettingStartedHint
        } catch (e) {
            this.gettingStartedHint = false
        }

        // v4.13.56 — the welcome page's admin-written subline. Its own
        // endpoint because the preferences response above is per-user by
        // contract and this value belongs to the instance; see
        // PreferencesController::getWelcomeMessage(). An error leaves it ''
        // and the page shows the line TeamHub ships.
        try {
            const { data } = await axios.get(generateUrl('/apps/teamhub/api/v1/welcome-message'))
            this.welcomeMessage = String(data?.welcomeMessage || '')
        } catch (e) {
            this.welcomeMessage = ''
        }

        // v4.4.17 — in-app announcements. Server filters by license state,
        // version, role, and per-user dismissals — a licensed instance
        // always gets []. Errors leave the envelope hidden.
        await this.refreshAnnouncements()

        // v4.5.21 — My Work badge. After the entitlements call, because the
        // queue endpoint is licence-gated; v4.10.15 — the workflow half of
        // the badge exists on every instance, so the refresh always runs and
        // decides inside what to ask.
        {
            this.refreshMyWorkCount()

            // v4.5.26 — and again whenever the tab comes back to the
            // foreground. Work arrives from other people while this page sits
            // open; without this the badge is only ever as fresh as the last
            // reload. Deliberately not a timer: a poll would fire for every
            // open tab of every user forever, and coming back to the tab is
            // exactly when the number starts being looked at.
            this._visibilityHandler = () => {
                if (document.visibilityState !== 'visible') return
                if (this.activeView !== 'mywork') {
                    this.refreshMyWorkCount()
                }
                // v4.13.18 — the sidebar too, for the same reason the badge is
                // here: teams are joined, and left, by other people while this
                // page sits open. Without it the team list and its unread
                // counts were only ever as fresh as the last 60s tick, and the
                // tick no longer runs while the tab is hidden — so coming back
                // to the tab is now the only thing that makes a backgrounded
                // tab current, and it has to cover both.
                this.$store.dispatch('refreshUnreadCounts')
                // v4.13.20 — and the stream, for the same reason.
                if (this.activeView === 'team') {
                    this.$store.dispatch('refreshMessages')
                }
            }
            document.addEventListener('visibilitychange', this._visibilityHandler)
            window.addEventListener('focus', this._visibilityHandler)
        }
    },

    /**
     * v4.5.26 — was `beforeDestroy()`, a Vue 2 hook that Vue 3 never calls, so
     * none of this teardown had been running: the unread poll interval and the
     * media-query listener both outlived the component. Renamed rather than
     * left alone because the listeners added above would have leaked the same
     * way. (HANDOFF lists other components still carrying the dead hook.)
     */
    beforeUnmount() {
        if (this._unreadPollInterval) {
            clearInterval(this._unreadPollInterval)
            this._unreadPollInterval = null
        }
        if (this._visibilityHandler) {
            document.removeEventListener('visibilitychange', this._visibilityHandler)
            window.removeEventListener('focus', this._visibilityHandler)
            this._visibilityHandler = null
        }
        if (this._mobileSidebarMql && this._mobileSidebarMqlHandler) {
            if (typeof this._mobileSidebarMql.removeEventListener === 'function') {
                this._mobileSidebarMql.removeEventListener('change', this._mobileSidebarMqlHandler)
            } else if (typeof this._mobileSidebarMql.removeListener === 'function') {
                this._mobileSidebarMql.removeListener(this._mobileSidebarMqlHandler)
            }
            this._mobileSidebarMql = null
            this._mobileSidebarMqlHandler = null
        }
    },
    methods: {
        t,
        n,
        ...mapActions(['fetchTeams', 'fetchTeamGroups', 'selectTeam']),
        ...mapMutations(['SET_VIEW', 'SET_DECISIONS_TARGET', 'SET_DECISIONS_COMPOSE_PREFILL', 'SET_PENDING_TEAM_ACTION', 'SET_MESSAGE_TARGET']),

        // ------------------------------------------------------------------
        // v4.13.2 — compliments (DESIGN §2.186)
        // ------------------------------------------------------------------

        /**
         * The contacts-menu entry was clicked. `main.js` registered the
         * action with this method, so the click arrives here from anywhere
         * in the app without an event bus.
         *
         * @param {object} person { uid, displayName }
         */
        openComplimentComposer(person) {
            if (!person?.uid) return
            this.complimentTarget = { uid: person.uid, displayName: person.displayName || person.uid }
        },

        /** Cancelling or sending closes the composer by clearing its target. */
        onComplimentComposeOpen(isOpen) {
            if (!isOpen) {
                this.complimentTarget = null
            }
        },

        /**
         * What is waiting, asked once per app load. Silent on every failure:
         * a compliment nobody can fetch is a missing party popup, not a
         * reason to put an error in front of somebody.
         */
        async fetchUnseenCompliments() {
            try {
                const { data } = await axios.get(generateUrl('/apps/teamhub/api/v1/compliments/unseen'))
                if (!data || !data.total) return
                this.unseenCompliments = {
                    total: Number(data.total) || 0,
                    ids: Array.isArray(data.ids) ? data.ids : [],
                    senders: Array.isArray(data.senders) ? data.senders : [],
                }
                this.partyOpen = this.unseenCompliments.total > 0
            } catch (e) {
                logger.debug('[TeamHub][compliments] could not load waiting compliments', { error: e })
            }
        },

        /**
         * Close the popup and mark exactly the ids it showed as seen.
         *
         * The order matters: the popup closes first, so a slow or failing
         * request never leaves it on screen. And the marking is of the ids
         * that were *shown*, not "everything unseen now" — a compliment that
         * arrived while the popup was open is still waiting afterwards.
         */
        async fetchBirthdayCelebration() {
            try {
                const { data } = await axios.get(generateUrl('/apps/teamhub/api/v1/people/birthday/celebration'))
                if (data?.celebrate && data.displayName) {
                    this.birthdayPartyName = data.displayName
                    this.birthdayPartyOpen = true
                }
            } catch (e) {
                logger.debug('[TeamHub][people] birthday celebration lookup failed', { error: e })
            }
        },

        async dismissBirthdayParty() {
            this.birthdayPartyOpen = false
            this.birthdayPartyName = ''
            try {
                await axios.post(generateUrl('/apps/teamhub/api/v1/people/birthday/acknowledge'))
            } catch (e) {
                logger.debug('[TeamHub][people] birthday celebration acknowledgement failed', { error: e })
            }
        },

        async fetchAnniversaryCelebrations() {
            try {
                const { data } = await axios.get(generateUrl('/apps/teamhub/api/v1/people/anniversaries'))
                this.anniversaryCelebrations = Array.isArray(data?.celebrations) ? data.celebrations : []
            } catch (e) {
                logger.debug('[TeamHub][people] anniversary celebration lookup failed', { error: e })
            }
        },

        async dismissAnniversaryParty(celebration) {
            // Validate the event payload: a modal close and its footer action
            // can both emit dismiss before Vue has drawn the next item.
            if (!celebration || this.anniversaryCelebrations[0]?.teamId !== celebration.teamId
                || this.anniversaryCelebrations[0]?.years !== celebration.years) return
            this.anniversaryCelebrations = this.anniversaryCelebrations.slice(1)
            try {
                await axios.post(generateUrl('/apps/teamhub/api/v1/people/anniversaries/acknowledge'), {
                    teamId: celebration.teamId,
                    years: celebration.years,
                })
            } catch (e) {
                // An unacknowledged milestone will appear next visit; don't lose it.
                logger.debug('[TeamHub][people] anniversary acknowledgement failed', { error: e })
            }
        },

        async dismissCompliments() {
            const ids = this.unseenCompliments.ids
            this.partyOpen = false
            this.unseenCompliments = { total: 0, ids: [], senders: [] }

            if (!ids.length) return
            try {
                await axios.post(generateUrl('/apps/teamhub/api/v1/compliments/seen'), { ids })
            } catch (e) {
                // Left unseen on purpose: they will be shown again next time,
                // which is far better than losing them silently.
                logger.debug('[TeamHub][compliments] could not mark compliments as seen', { error: e })
            }
        },

        // ------------------------------------------------------------------
        // v4.7.3 — sidebar grouping
        //
        // Every one of these is a thin wrapper over a store action. They live
        // here rather than in the nav components because the components hold
        // no app state by design, and because a failed write has to reach the
        // user as a toast — the store deliberately rethrows on mutations so
        // that this layer, which knows about `showError`, can do it.
        // ------------------------------------------------------------------

        /**
         * The chevron and the "Expanded by default" checkbox both land here;
         * they write one stored value, so a group stays how it was left.
         */
        /**
         * v4.12.2 - the sub-team chevron on a team row. Mirrors
         * onGroupToggle: the store commits optimistically, so a failed write
         * self-corrects on the next load rather than leaving the chevron and
         * the stored state permanently out of step.
         */
        async onTeamExpandToggle({ teamId, expanded }) {
            try {
                await this.$store.dispatch('setTeamExpanded', { teamId, expanded })
            } catch (e) {
                showError(t('teamhub', 'Could not save the team state'))
            }
        },

        async onGroupToggle({ groupId, expanded }) {
            try {
                await this.$store.dispatch('setTeamGroupExpanded', { groupId, expanded })
            } catch (e) {
                showError(t('teamhub', 'Could not save the group state'))
            }
        },

        /**
         * Create a group and move the team that asked for it straight in.
         * `teamId` always arrives from a team's action menu — that is the
         * only place a group can be created from.
         */
        async onGroupCreate({ name, teamId }) {
            if (this.groupNameTaken(name)) {
                showError(t('teamhub', 'You already have a group called “{name}”', { name }))
                return
            }
            try {
                await this.$store.dispatch('createTeamGroup', { name, teamId })
                showSuccess(t('teamhub', 'Group “{name}” created', { name }))
            } catch (e) {
                showError(t('teamhub', 'Could not create the group'))
            }
        },

        async onGroupRename({ groupId, name }) {
            if (this.groupNameTaken(name, groupId)) {
                showError(t('teamhub', 'You already have a group called “{name}”', { name }))
                return
            }
            try {
                await this.$store.dispatch('renameTeamGroup', { groupId, name })
            } catch (e) {
                showError(t('teamhub', 'Could not rename the group'))
            }
        },

        /**
         * The duplicate-name check the service also performs.
         *
         * Duplicated on purpose, and not as a security boundary — the server
         * remains the one that decides. It is here so the user gets a
         * translated message naming the group, instantly. Reading the
         * server's own message into the toast instead would put a new
         * untranslated English string in front of every non-English reader,
         * which is the backlog HANDOFF tracks under Track C.
         *
         * @param {string} name candidate name
         * @param {string|null} exceptGroupId ignore this group (a rename is not a clash with itself)
         * @return {boolean}
         */
        groupNameTaken(name, exceptGroupId = null) {
            const candidate = (name || '').trim().toLowerCase()
            return this.sidebarTeamGroups.groups.some(g => (
                !g.builtin
                && g.id !== exceptGroupId
                && (g.name || '').toLowerCase() === candidate
            ))
        },

        /**
         * No confirmation step: nothing is destroyed. The teams inside are
         * untouched and reappear as loose rows, so the action is one
         * re-create away from undone — SKILLS.md asks for a confirm on
         * destructive actions, and this one is not.
         */
        async onGroupDelete(groupId) {
            try {
                await this.$store.dispatch('deleteTeamGroup', groupId)
            } catch (e) {
                showError(t('teamhub', 'Could not delete the group'))
            }
        },

        /**
         * v4.7.15 — opens the group picker for one team.
         *
         * @param {{teamId: string, teamName: string, groupId: string}} payload
         *   from TeamNavItem, which carries the name so the dialog can be
         *   titled without a second lookup
         */
        onGroupPickerOpen(payload) {
            this.groupPicker = payload
        },

        async onTeamAssignGroup({ teamId, groupId }) {
            try {
                await this.$store.dispatch('assignTeamToGroup', { teamId, groupId })
            } catch (e) {
                showError(t('teamhub', 'Could not move the team'))
            }
        },

        /**
         * v4.5.26 — open one row of "What's new" where it actually lives.
         *
         * Until now this just selected the team, which is not what "Open"
         * means when the row is a specific message. Three destinations, and
         * which one is used is decided by what the row *is*:
         *
         *  - a **decision** goes to the team's Decisions tab with the proposal
         *    selected, reusing the mechanism the decisions widget and the
         *    stream already drive (`SET_DECISIONS_TARGET`);
         *  - a **Talk poll or thread** goes to the team's Talk tab, because
         *    that is the only place its conversation exists;
         *  - anything else goes to the team's stream, on the page that holds
         *    the message, highlighted (`SET_MESSAGE_TARGET`).
         *
         * The team is selected first and awaited: the tab has to exist before
         * a target set on it means anything.
         */
        async onOpenFeedItem(item) {
            if (!item?.team_id) {
                return
            }

            // v4.9.7 — an OpenProject news row lives in OpenProject: the same
            // hand-off My Work's OpenProject rows make, with the same "you
            // are leaving TeamHub" notice and the same scheme check.
            if (item.source === 'openproject') {
                this.openMyWorkItemExternally({ resourceUrl: item.news?.url || '' })
                return
            }

            if (item.source === 'talk-poll' || item.source === 'talk-thread') {
                this.onOpenTeamTalk(item.team_id)
                return
            }

            this.activeView = 'team'
            if (this.currentTeamId !== item.team_id) {
                await this.selectTeam(item.team_id)
            }

            if (item.messageType === 'decision') {
                this.SET_VIEW('decisions')
                // nextTick for the same reason consumeDeepLink and
                // openTeamHubView need it — the target has to land after the
                // tab has rendered, or its watcher never sees the change.
                this.$nextTick(() => this.SET_DECISIONS_TARGET(Number(item.id)))
            } else {
                // 'msgstream' is the team's Home view — the one that renders
                // the widget grid, and the message stream inside it.
                this.SET_VIEW('msgstream')
                // v4.10.4 — the mutation wraps whatever it gets (a bare id or
                // this object) into `{ messageId, nonce }`; the nonce is what
                // lets the same message be opened twice in a row and still
                // re-fire. 4.8.7 switched this call from a bare number to the
                // object while the mutation still did `Number(payload)` — NaN —
                // so the watchers never fired; see SET_MESSAGE_TARGET.
                this.$nextTick(() => this.SET_MESSAGE_TARGET({
                    messageId: Number(item.id),
                    nonce: Date.now(),
                }))
            }

            this.closeSidebarIfOverlay()
        },

        // ── Sidebar 3-dot actions (moved from the Team-info widget) ─────
        //
        // Manage/Invite/Leave rely on the currently-open team's state, so we
        // always select the team first (no-op when it's already active).
        // Invite + Leave publish a one-shot intent flag that TeamView consumes
        // after mount, which handles the cold-start case where the team hasn't
        // been opened this session yet.

        /** Manage team — jump to the Manage Team view for the picked team. */
        onSidebarManageTeam(teamId) {
            this.openManageTeam(teamId)
            this.closeSidebarIfOverlay()
        },

        /**
         * Switch to Manage Team, making sure its Dashboard section describes
         * THIS team.
         *
         * v4.6.15 — TeamView is the `v-else` of the same chain that renders
         * ManageTeamView, so on every path that lands here without opening the
         * team first it never mounts, and the Settings → Dashboard pickers were
         * left reading whatever the store still held: nothing on a cold load,
         * which rendered a Default-tab `<select>` with no options that could
         * never fire `@change` — no team on the test instance had ever managed
         * to store a default tab — or the previously-opened team's tabs, which
         * is worse, because saving then wrote them against this team.
         *
         * `SET_CURRENT_TEAM` is committed synchronously at the top of
         * `selectTeam`, so `currentTeam` is already correct when the view
         * switches below; what is awaited is the resource / link / integration
         * fetches the tab list is built from. `ensureTeamDashboardFacts` is a
         * no-op when TeamView already published for this team.
         *
         * @param {string}      teamId   team to manage
         * @param {object|null} deepLink optional { tab, section } to land on
         */
        async openManageTeam(teamId, deepLink = null) {
            const selecting = this.currentTeamId !== teamId ? this.selectTeam(teamId) : null
            this.activeView = 'manage'
            if (deepLink) {
                this.$store.commit('SET_MANAGE_TEAM_DEEP_LINK', deepLink)
            }
            if (selecting) {
                await selecting
            }
            await this.$store.dispatch('ensureTeamDashboardFacts', teamId)
        },

        /** Copy the deep-link that opens this team on any device. */
        onSidebarCopyLink(teamId) {
            const url = window.location.origin + generateUrl(`/apps/teamhub?team=${teamId}`)
            const done = () => showSuccess(t('teamhub', 'Team link copied to clipboard'))
            if (navigator.clipboard?.writeText) {
                navigator.clipboard.writeText(url).then(done).catch(() => this.fallbackCopy(url, done))
            } else {
                this.fallbackCopy(url, done)
            }
            this.closeSidebarIfOverlay()
        },

        /**
         * v4.6.26 — write to every member of a team who has an email address.
         *
         * **Resolved on click, not on load.** The sidebar lists every team the
         * user is in; asking each one for its member addresses up front would
         * be a membership walk per team on every page load, for an action
         * almost nobody takes on any given visit. One request, when asked.
         *
         * The consequence is that the item cannot be hidden when a team has no
         * reachable addresses — we do not know until we ask. That is the right
         * trade here: SKILLS.md § Permissions is about hiding what a *role*
         * may not do, and this is a data condition, not a permission. So the
         * action is always offered and answers honestly when there is nobody
         * to write to.
         *
         * The server decides between Nextcloud Mail and the OS handler and
         * hands back one URL — see `MailClientService`. Both are ordinary
         * navigations: `mailto:` must not go through `window.open`, which
         * leaves an orphaned blank tab behind in Firefox and Safari when the
         * OS handler takes over.
         */
        async onSidebarEmailMembers(teamId) {
            this.closeSidebarIfOverlay()
            try {
                const { data } = await axios.get(
                    generateUrl(`/apps/teamhub/api/v1/teams/${teamId}/members/mail`),
                )

                if (!data?.url) {
                    showError(t('teamhub', 'No member of this team has an email address on their account.'))
                    return
                }

                // Tell the sender who is NOT going to receive it before the
                // composer opens. Silent when everyone is reachable —
                // confirming the expected case is noise.
                //
                // One count, so one plural selector. An earlier draft put both
                // the recipient and the missing count in a single string, which
                // reads correctly only when the two happen to take the same
                // plural form — `n()` selects on one number for the whole
                // sentence.
                const missing = (data.memberCount || 0) - (data.recipientCount || 0)
                if (missing > 0) {
                    // TRANSLATORS: shown before a mail composer opens. {n} is the number of team members who have no email address on their Nextcloud account.
                    showWarning(n('teamhub',
                        '{n} team member has no email address and will not receive this.',
                        '{n} team members have no email address and will not receive this.',
                        missing,
                        { n: missing }))
                }

                window.location.href = data.url
            } catch (e) {
                // v4.20.0 — a team admin switched it off after this page
                // loaded. Say so, and refresh the rows so the action goes.
                if (e?.response?.status === 403) {
                    showError(t('teamhub', 'Emailing all members is switched off for this team.'))
                    this.$store.dispatch('fetchTeams')
                    return
                }
                showError(t('teamhub', 'Could not work out who to write to. Try again.'))
            }
        },

        /** Open the Invite modal for the picked team (opens Team view first). */
        onSidebarInvite(teamId) {
            if (this.currentTeamId !== teamId) {
                this.selectTeam(teamId)
            }
            this.activeView = 'team'
            this.SET_PENDING_TEAM_ACTION('invite')
            this.closeSidebarIfOverlay()
        },

        /**
         * v4.4.12 — close the Getting started callout for this browser
         * session. Does not touch the stored preference: the callout tells
         * the user that Personal settings → TeamHub is where it gets turned
         * off for good, and this button would contradict that.
         */
        dismissGettingStartedHint() {
            this.gettingStartedHintClosed = true
            writeSessionFlag(HINT_CLOSED_KEY)
        },

        /** Fire the leave flow via TeamView (which handles routing + toast). */
        onSidebarLeave(teamId) {
            if (this.currentTeamId !== teamId) {
                this.selectTeam(teamId)
            }
            this.activeView = 'team'
            this.SET_PENDING_TEAM_ACTION('leave')
            this.closeSidebarIfOverlay()
        },

        /**
         * document.execCommand('copy') fallback for the sparse browsers that
         * still block Clipboard API on non-secure origins. Matches the pattern
         * TeamView.fallbackCopy uses so both entry points behave identically.
         */
        fallbackCopy(text, onDone) {
            const ta = document.createElement('textarea')
            ta.value = text
            ta.style.cssText = 'position:fixed;left:-999999px'
            document.body.appendChild(ta)
            ta.select()
            try {
                document.execCommand('copy')
                onDone && onDone()
            } catch (e) {
                showError(t('teamhub', 'Copy failed'))
            } finally {
                document.body.removeChild(ta)
            }
        },

        /**
         * v3.75.1 — Consume the ?team=…&decision=… deep link in the URL.
         *
         * Used by approver-meeting calendar descriptions and any future
         * external link into a specific proposal (Talk message, email, etc).
         *
         *   ?team=<teamId>                       → open the team's home view
         *   ?team=<teamId>&decision=<decisionId> → open the team, switch to
         *                                          the Decisions tab, and
         *                                          pre-select the proposal
         *   ?team=<teamId>&propose=1&file=<id>   → open the team's Decisions
         *                                          tab with the proposal
         *                                          composer open and the file
         *                                          linked in its Context
         *                                          field (v4.11.42 — the
         *                                          *Propose a decision* entry
         *                                          in the Files ⋯ menu)
         *
         * The decision id is resolved to its messageId via a single fetch;
         * decisionsTargetMessageId then drives the existing scroll/select
         * behaviour in TeamDecisionsView.
         */
        async consumeDeepLink() {
            try {
                const params = new URLSearchParams(window.location.search || '')
                const teamId     = params.get('team')
                const decisionId = params.get('decision')
                // v4.8.7 (GitHub #95) — the comment-notification bell links
                // to ?team=…&message=…, so the reader lands on the thread
                // somebody replied in rather than on the team's home.
                const messageId  = params.get('message')

                // v4.5.21 — ?mywork opens the personal work queue. Checked
                // before the team branch because My Work is cross-team: a link
                // to it deliberately carries no team id.
                if (params.has('mywork')) {
                    // v4.20.31 — `?mywork=waiting` / `?mywork=completed` open
                    // that tab; anything else is To do.
                    this.$store.commit('SET_MYWORK_TAB', normaliseTab(params.get('mywork')))
                    this.activeView = 'mywork'
                    return
                }

                // v4.11.11 — ?services opens the service catalog. What a
                // unified-search hit on a service links to: the card is not
                // separately addressable, so the page is the destination.
                // Cross-team like My Work, so it carries no team id, and it
                // is checked before the team branch for the same reason.
                if (params.has('services')) {
                    this.activeView = 'services'
                    return
                }

                // v4.20.29 — the other two pages across teams, so every page a
                // quick task can be made on has an address (src/lib/pageLink.js).
                if (params.has('feed') || params.has('browse')) {
                    this.activeView = params.has('feed') ? 'feed' : 'browse'
                    return
                }
                // v4.21.6 — the home screen's Today, from a bookmark or a link.
                // An unlicensed instance lands on the welcome message, which is
                // that instance's home screen.
                if (params.has('today')) {
                    this.activeView = 'today'
                    return
                }

                if (!teamId) return

                // Not one of the user's teams — which is the normal case for a
                // link somebody was given, not a broken one. TeamJoinView reads
                // the team's join policy and offers whatever it allows: join,
                // ask a moderator, or an explanation that the team is invite
                // only. It handles a genuinely dead id too, so this branch does
                // not need to tell the two apart.
                //
                // v4.6.17 — until this version the same condition logged a
                // warning and returned, leaving the recipient on the generic
                // welcome screen with no indication that the link had meant
                // anything. `teams` covers indirect membership via a group or
                // sub-team, so nobody who can already open the team lands here.
                const known = (this.teams || []).some(t => t.id === teamId)
                if (!known) {
                    this.joinTeamId = teamId
                    this.activeView = 'join'
                    return
                }

                await this.selectTeam(teamId)
                this.activeView = 'team'

                // v4.13.68 — the link in the Talk message a colleague posts
                // when asking to be replaced on a shift. It opens the team's
                // Roster tab, where the shift carries the take-over button.
                // The request id rides along so a later version can scroll to
                // it; opening the right tab is what the link has to do today.
                //
                // v4.14.8 — `roster` does the same for the roster
                // notifications and for the link inside a shift copied into a
                // member's calendar (DESIGN §2.250).
                if (params.has('shiftRequest') || params.has('roster')) {
                    this.SET_VIEW('roster')
                    return
                }

                // v4.20.29 — `tab` opens one of the team's tabs, and `open` the
                // page an embedded app (Files, Deck, Wiki) was showing: the
                // link a quick task stores for the page it was made on.
                // `readTabLink` drops an `open` that is not a path inside the
                // app that tab hosts, so a link cannot make a tab load
                // somebody else's page. Not checked against the team's tabs:
                // the link was made on a tab the person had, and a tab the team
                // has since switched off shows an empty pane with the tab bar
                // above it, which is one click from Home.
                const tabLink = readTabLink(params, getRootUrl())
                if (tabLink.tab && !decisionId && !messageId && !params.has('propose')) {
                    this.SET_VIEW(tabLink.tab)
                    if (tabLink.open) {
                        const commitFor = {
                            files:       'SET_FILES_EMBED_FILE_URL',
                            deck:        'SET_DECK_EMBED_CARD_URL',
                            collectives: 'SET_COLLECTIVES_EMBED_PAGE_URL',
                        }[tabLink.tab]
                        this.$store.commit(commitFor, tabLink.open)
                    }
                    return
                }

                if (params.has('propose')) {
                    // v4.11.42 — the Files ⋯ menu's *Propose a decision*. The
                    // entry deliberately opens the real composer here rather
                    // than a second one of its own on the Files page; see
                    // `src/filesactionsBoot.js`.
                    //
                    // First in the chain for the same reason the two below are
                    // exclusive: all three want the active tab, and a link
                    // carrying more than one would have them fighting over it.
                    await this.openProposalForFile(teamId, params.get('file'))
                } else if (decisionId) {
                    // Resolve the decision's messageId so the existing
                    // scrollAndSelectTarget watcher in TeamDecisionsView
                    // can highlight the right card.
                    try {
                        const { data } = await axios.get(
                            generateUrl(`/apps/teamhub/api/v1/teams/${teamId}/decisions/${decisionId}`),
                        )
                        const messageId = data?.messageId
                        if (messageId) {
                            // Switch to the Decisions tab and set the target.
                            // The order matters: setting the target before the
                            // view ensures the watcher in TeamDecisionsView
                            // sees the change after the view renders.
                            this.SET_VIEW('decisions')
                            this.$nextTick(() => {
                                this.SET_DECISIONS_TARGET(messageId)
                            })
                        }
                    } catch (e) {
                        console.warn('[TeamHub][App] consumeDeepLink: decision fetch failed', e?.message)
                    }
                } else if (messageId) {
                    // Reuses the mechanism the "What's new" feed uses rather
                    // than adding a second way to point at a message:
                    // MessageStream's watcher loads the page holding it
                    // (`aroundMessageId`), scrolls to it and highlights it,
                    // and TeamWidgetGrid expands the stream widget first if it
                    // is collapsed. Same $nextTick reason as the decision
                    // branch — the target has to land after the tab renders.
                    //
                    // `else if` because a link carrying both would have the
                    // two branches fighting over the active tab. Nothing emits
                    // both today; this makes that explicit rather than
                    // order-dependent.
                    const numericId = Number(messageId)
                    if (Number.isInteger(numericId) && numericId > 0) {
                        this.SET_VIEW('msgstream')
                        this.$nextTick(() => this.SET_MESSAGE_TARGET({
                            messageId: numericId,
                            nonce: Date.now(),
                        }))
                    }
                }
            } catch (e) {
                // Never let a bad URL crash the app.
                console.warn('[TeamHub][App] consumeDeepLink: failed', e?.message)
            }
        },

        /**
         * v4.11.42 — open the proposal composer with one file quoted in it.
         *
         * The team is already selected by the time this runs. What is left is
         * the file: whether it may be quoted in a proposal for this team, and
         * what it is called. Both come from the server rather than from the
         * link, because the name goes into markdown and a name carried in a
         * URL is a name anybody can choose.
         *
         * The Context field gets a markdown link and nothing else — the field
         * is the proposer's own reasoning, and a sentence we wrote around their
         * link would be ours to maintain in six languages for no gain. The
         * brackets in the file name are escaped so a file called `report [v2]`
         * does not end the link text early.
         *
         * An ineligible file lands on the Decisions tab with a warning instead
         * of an open composer: the entry's prefix test can disagree with the
         * server (the module switched off, the folder detached, the file gone
         * between the click and this request), and that is a sentence to show,
         * not a modal to open on nothing.
         *
         * @param {string} teamId the team the link named, already selected
         * @param {string|null} fileIdRaw the `file` parameter, unvalidated
         */
        async openProposalForFile(teamId, fileIdRaw) {
            this.SET_VIEW('decisions')

            const fileId = Number(fileIdRaw)
            if (!Number.isInteger(fileId) || fileId <= 0) {
                return
            }

            let context
            try {
                const { data } = await axios.get(
                    generateUrl('/apps/teamhub/api/v1/teams/{teamId}/file-actions/propose-context', { teamId }),
                    { params: { fileId } },
                )
                context = data
            } catch (e) {
                console.warn('[TeamHub][App] openProposalForFile: context fetch failed', e?.message)
                showWarning(t('teamhub', 'The file could not be added to a proposal.'))
                return
            }

            if (!context?.eligible) {
                showWarning(t('teamhub', 'This file cannot be added to a proposal in this team.'))
                return
            }

            const label = String(context.fileName || '').replace(/[[\]]/g, '')
            const link  = `[${label}](${generateUrl('/f/{id}', { id: fileId })})`

            // $nextTick for the same reason the decision branch above uses one:
            // the prefill has to land after the tab has rendered, so TeamView's
            // watcher is there to see it.
            this.$nextTick(() => this.SET_DECISIONS_COMPOSE_PREFILL(link))
        },

        /**
         * v4.10.22 — open the `team_request` workflow. Moved here from
         * MyWorkView with the button; the store action is unchanged.
         *
         * v4.12.4 — the payload is the name, the reason and the shape of the
         * team asked for; the team it is opened against is the desk.
         */
        async submitWorkflowStart({ teamName, reason, templateKey, profileKey }) {
            this.workflowStartError = ''
            try {
                const created = await this.$store.dispatch('workflows/start', {
                    // v4.12.4 — the desk, not a team the requester picked:
                    // the dialog no longer asks, and `canStart()` admits any
                    // signed-in user on the desk's own id.
                    teamId: this.teamRequestDeskId,
                    definitionKey: 'team_request',
                    data: { teamName, reason, templateKey, profileKey },
                })
                this.workflowStartOpen = false
                showSuccess(t('teamhub', 'Request sent: {title}', { title: created?.title || teamName }))
            } catch (e) {
                // status 0 is the store's "already busy" signal, not a failure
                // the member did anything about.
                if (e?.status === 0) {
                    return
                }
                this.workflowStartError = e?.message || t('teamhub', 'The request could not be sent.')
            }
        },

        /**
         * v4.10.23 — is *Request a new team* answerable on this instance?
         *
         * It is one of the six Nextcloud services, so it needs a licence
         * and a team holding the bundle. Both come back in one read, and
         * both fail CLOSED: a start point that opens a request nobody would
         * ever answer is worse than a missing button, which is the opposite
         * of `canCreateTeam`'s posture above and deliberately so.
         */
        async fetchServiceClaim() {
            try {
                const status = await loadClaimStatus()
                this.teamRequestAnswerable = !!status.available && !!status.claimed
                this.teamRequestDeskId = status.holderTeamId || ''
            } catch (e) {
                this.teamRequestAnswerable = false
                this.teamRequestDeskId = ''
            }
        },

        async fetchCanCreateTeam() {
            try {
                const { data } = await axios.get(generateUrl('/apps/teamhub/api/v1/user/can-create-team'))
                this.canCreateTeam = !!data.canCreate
                this.isNcAdmin     = !!data.isAdmin
            } catch (e) {
                // If the endpoint fails, default to showing the button
                this.canCreateTeam = true
                // …but never guess someone into an admin pointer they can't use.
                this.isNcAdmin = false
            }
        },

        /**
         * v4.2.6 — one-shot license entitlements fetch for the sidebar
         * footer's brand + help gate. Member-callable endpoint (no admin).
         * Errors are swallowed silently — the sidebar just keeps its
         * fails-open "assume unlicensed" state.
         *
         * v4.21.5 — its own method so mounted() can run it with the first
         * batch; `licenseChecked` tells the home screen the answer is in.
         */
        async fetchLicenseEntitlements() {
            try {
                const { data } = await axios.get(generateUrl('/apps/teamhub/api/v1/license/entitlements'))
                this.licenseEntitlements = data || null
            } catch (e) {
                this.licenseEntitlements = null
            }
            // v4.20.8 — licensed meeting features (recurring meetings, attendee
            // replies, room details, Free room now) read this from the store.
            // Unlike isLicensed above, an unknown answer counts as unlicensed.
            const level = this.licenseEntitlements?.enforcementLevel
            this.$store.commit('SET_LICENSED', level === 'none' || level === 'grace')
            this.licenseChecked = true
            if (this.$store.state.licensed && this.presenceModuleEnabled) {
                this.checkWorkingHours()
            }
        },

        /**
         * v4.22.59 (DESIGN §2.338) — once a day: did somebody change their
         * hours on Nextcloud's own page? Then My week follows, and says so,
         * because the workplaces are a guess until they are looked at.
         */
        async checkWorkingHours() {
            const uid = getCurrentUser()?.uid
            const key = `teamhub-week-checked-${uid}`
            if (!uid || localStorage.getItem(key) === todayIso()) {
                return
            }
            try {
                if (await followNextcloudHours(uid)) {
                    showInfo(t('teamhub', 'Your working hours were changed in Nextcloud. Check your workplaces in My week, in the settings.'))
                }
                localStorage.setItem(key, todayIso())
            } catch (e) {
                // Tried again the next time TeamHub opens.
            }
        },

        /**
         * v4.21.6 — a team name in Today's Shifts widget: that team's
         * Roster tab, as the `?team=…&roster` deep link opens it.
         */
        async openTeamRoster(teamId) {
            this.activeView = 'team'
            if (this.currentTeamId !== teamId) {
                await this.selectTeam(teamId)
            }
            // Somebody clicked elsewhere while the team was loading.
            if (this.currentTeamId !== teamId || this.activeView !== 'team') {
                return
            }
            this.SET_VIEW('roster')
            this.closeSidebarIfOverlay()
        },

        /**
         * v4.21.5 — the Missed number on the home screen's Today: My Work on
         * To do, with its Overdue band open (it starts open; this undoes a
         * collapse the person made earlier, for this visit only).
         */
        showMyWorkOverdue() {
            const collapsed = this.$store.state.myWork.collapsedGroups || []
            if (collapsed.includes(TODO_BAND.OVERDUE)) {
                this.$store.commit('SET_MYWORK_COLLAPSED_GROUPS', collapsed.filter(key => key !== TODO_BAND.OVERDUE))
            }
            this.$store.commit('SET_MYWORK_TAB', MY_WORK_TAB.TODO)
            this.showMyWork()
        },

        /**
         * v4.21.21 — the Due tomorrow number on Today: My Work on To do,
         * scrolled to its Upcoming section, which MyWorkView opens for this
         * visit if the person had folded it (`myWork.focusGroup`).
         */
        /**
         * v4.21.51 (DESIGN §2.314) — Today's People card: open TeamHub
         * settings at the person's usual workplace week.
         */
        openWorkplaceSettings() {
            this.settingsFocus = 'my-workplace'
            this.settingsOpen = true
        },

        showMyWorkUpcoming() {
            this.$store.commit('SET_MYWORK_FOCUS_GROUP', 'upcoming')
            this.$store.commit('SET_MYWORK_TAB', MY_WORK_TAB.TODO)
            this.showMyWork()
        },

        showView(view) {
            this.activeView = view
            this.closeSidebarIfOverlay()
        },

        /**
         * v4.21.6 — back to the home screen's Today. The team stays selected
         * in the store; `showsHome` draws the home screen over it.
         */
        showToday() {
            this.activeView = 'today'
            this.closeSidebarIfOverlay()
        },

        /** v4.5.21 — open the personal work queue. */
        showMyWork() {
            this.activeView = 'mywork'
            this.closeSidebarIfOverlay()
        },

        /** v4.10.25 — the catalogue. The view refreshes its own list on mount. */
        showServices() {
            this.activeView = 'services'
            this.closeSidebarIfOverlay()
        },

        /**
         * v4.5.21 — Action Required badge. Fails silently: a badge that
         * cannot load should be absent, never an error toast on page load.
         */
        async refreshMyWorkCount() {
            let queue = 0
            // The aggregated queue is licence-gated; an unlicensed instance
            // would only 403, so it is not asked.
            if (this.isLicensed) {
                try {
                    const { data } = await axios.get(generateUrl('/apps/teamhub/api/v1/mywork/counts'))
                    queue = Number(data?.counts?.action_required) || 0
                } catch (e) {
                    queue = 0
                }
            }
            // v4.10.15 — plus the workflow steps waiting on the viewer, which
            // exist on every instance. The store keeps the list for the view.
            await this.$store.dispatch('workflows/load')
            this.actionRequiredCount = queue + (this.$store.getters['workflows/actionRequiredCount'] || 0)
        },

        /**
         * v4.5.21 — open a My Work item without leaving TeamHub.
         *
         * The team is selected first so the team view mounts with its tabs and
         * resources, then the existing one-shot embed pin (DESIGN.md §4.5.9)
         * puts the specific card or file into that team's own tab. My Work's
         * filters, sorting and scroll position live in the Vuex store, so the
         * sidebar entry brings the user straight back to where they were.
         *
         * v4.5.24 — the branch is on the item's `openTarget.kind`, not on its
         * resource type. The provider names one of four mechanisms and this
         * method knows how to drive each; before, opening was inferred here,
         * so every TeamHub-native source cost another `else if` (DESIGN.md
         * §2.71 → §2.72). A provider that names a mechanism TeamHub cannot
         * drive falls through to its own app, and says so first — silently
         * opening a new tab would leave the user wondering where TeamHub went.
         */
        async onOpenMyWorkItem(item) {
            // v4.21.10 — a page outside any team (the setup tasks): no team
            // to select first.
            if (item?.openTarget?.kind === OPEN_KIND.PAGE) {
                this.openMyWorkPage(item, item.openTarget.page)
                this.closeSidebarIfOverlay()
                return
            }
            if (!item?.teamId) {
                return
            }

            this.activeView = 'team'
            if (this.currentTeamId !== item.teamId) {
                // Awaited: openDeckCardInEmbed pre-selects a board, and the
                // team's resources must be loaded before that means anything.
                await this.selectTeam(item.teamId)
                // v4.20.52 (issue 102) - they went to another team while this
                // one loaded: the card must not open there.
                if (this.currentTeamId !== item.teamId) {
                    return
                }
            }

            const target = item.openTarget || {}
            switch (target.kind) {
            case OPEN_KIND.DECK_CARD:
                this.$store.dispatch('openDeckCardInEmbed', {
                    boardId: Number(target.boardId) || null,
                    cardId: Number(target.cardId) || null,
                    boardName: target.boardName || '',
                })
                break

            case OPEN_KIND.FILE:
                this.$store.dispatch('openFileInEmbed', fileOpenUrl(Number(target.fileId)))
                break

            case OPEN_KIND.CALENDAR_EVENT:
                this.$store.dispatch('openEventInEmbed', {
                    url: target.url,
                    calendarId: Number(target.calendarId) || null,
                })
                break

            case OPEN_KIND.TEAMHUB_VIEW:
                this.openTeamHubView(item, target)
                break

            // v4.20.19 — a meeting's wrap-up: a dialog over the team.
            case OPEN_KIND.MEETING_WRAP_UP:
                this.wrapUp = {
                    teamId: item.teamId,
                    objectId: Number(target.objectId) || 0,
                    start: Number(target.start) || 0,
                }
                break

            // v4.5.45 — Manage team at a tab/section, via the deep-link
            // mechanism the Project Compass has used since v3.98.0. The team
            // was already switched to above, so this only has to change screen.
            case OPEN_KIND.MANAGE_TEAM:
                // 'manage' is the shell's key for ManageTeamView — see the
                // v-else-if in the template above. The team was already
                // switched to above, so openManageTeam only has to change
                // screen and publish the dashboard facts.
                this.openManageTeam(item.teamId, {
                    tab: String(target.tab || ''),
                    section: target.section ? String(target.section) : null,
                })
                break

            default:
                this.openMyWorkItemExternally(item)
            }

            this.closeSidebarIfOverlay()
        },

        /**
         * v4.20.19 — the wrap-up is done. My Work re-reads next time it shows,
         * so the row has moved to Completed by then.
         */
        onWrapUpDone() {
            this.wrapUp = null
            this.$store.commit('SET_MYWORK_PAYLOAD', null)
        },

        /**
         * Open a TeamHub tab for a My Work item, optionally selecting a row.
         *
         * `TEAMHUB_VIEW_TARGETS` is the registry of tabs a provider may point
         * at. An absent key means the tab does not exist — a provider bug, and
         * one that must not silently do nothing, so it degrades to the item's
         * own URL like any other unopenable row.
         */
        openTeamHubView(item, target) {
            // hasOwnProperty, not a bare lookup: `view` arrives over the wire,
            // and a value like "constructor" would otherwise resolve to an
            // inherited member and read as a registered view.
            const view = String(target.view || '')
            if (!Object.prototype.hasOwnProperty.call(TEAMHUB_VIEW_TARGETS, view)) {
                this.openMyWorkItemExternally(item)
                return
            }
            const mutation = TEAMHUB_VIEW_TARGETS[view]

            this.SET_VIEW(view)
            const targetId = Number(target.targetId) || 0
            if (mutation && targetId > 0) {
                // The nextTick matters for the same reason it does in
                // consumeDeepLink — the target has to be set after the tab has
                // rendered, or its watcher never sees the change.
                this.$nextTick(() => this.$store.commit(mutation, targetId))
            }
        },

        /**
         * Last resort: the row opens in whichever app actually owns it.
         *
         * v4.9.5 — an absolute URL is opened as it is: OpenProject rows point
         * at the administrator's OpenProject host, not at a Nextcloud path,
         * and generateUrl() would prefix it with this server's base.
         */
        openMyWorkItemExternally(item) {
            if (!item.resourceUrl) {
                return
            }
            // v4.9.7 — an absolute URL is opened only when it is http(s); a
            // relative one goes through generateUrl. Nothing else is handed to
            // the browser, whatever the row carried.
            let url
            if (/^[a-z][a-z0-9+.-]*:/i.test(item.resourceUrl)) {
                if (!/^https?:\/\//i.test(item.resourceUrl)) {
                    return
                }
                url = item.resourceUrl
            } else {
                url = generateUrl(item.resourceUrl)
            }
            showError(t('teamhub', 'This item opens in another app. You are leaving TeamHub.'))
            window.open(url, '_blank', 'noopener,noreferrer')
        },

        openDocs() {
            window.open('https://teamhub.doekworks.eu/docs/', '_blank', 'noopener,noreferrer')
            this.closeSidebarIfOverlay()
        },

        /**
         * v4.4.17 — announcements.
         *
         * @param {boolean} force v4.13.56 — may this refresh open the forced
         *   popup for an administrator? False after one has just been cleared:
         *   a second admin announcement opening the instant the first is
         *   dismissed reads as a dialog that will not go away. The next one
         *   arrives with the next refresh, which in practice is the next
         *   sign-in.
         */
        async refreshAnnouncements(force = true) {
            try {
                const { data } = await axios.get(generateUrl('/apps/teamhub/api/v1/announcements'))
                this.announcements = Array.isArray(data?.announcements) ? data.announcements : []
            } catch (e) {
                this.announcements = []
            }
            if (force) {
                this.maybeForceAnnouncement()
            }
        },

        /**
         * v4.13.56 — put an administrator-targeted announcement in front of
         * the administrator, rather than waiting for them to notice an
         * envelope.
         *
         * Three conditions, all of them already decided elsewhere:
         *
         *  - the entry's role is `admin`. The server has already filtered the
         *    list by licence, version, role and this user's dismissals, so an
         *    `admin` entry reaching here means this user is an instance admin
         *    and has not ticked the box. Nothing is re-checked client side.
         *  - this browser session has not already had it cleared with OK.
         *  - no popup is open, so a list with two admin entries shows them one
         *    at a time rather than stacking two undismissable dialogs.
         *
         * `role: 'everyone'` entries are left to the sidebar envelope and the
         * canvas view. A scroll gate in front of every member of every
         * instance is not a thing a team app should do, and the envelope has
         * always been the right surface for a message that is merely news.
         */
        maybeForceAnnouncement() {
            if (this.announcementPopup) return
            const forced = this.announcements.find(a =>
                a?.role === 'admin' && !readSessionFlag(announcementAckKey(a.filename)))
            this.announcementPopup = forced ? forced.filename : null
        },

        /** OK, box unticked: gone for this browser session, back at next login. */
        onAnnouncementPopupClosed() {
            if (this.announcementPopup) {
                writeSessionFlag(announcementAckKey(this.announcementPopup))
            }
            this.announcementPopup = null
        },

        /** OK with the box ticked: the server row is written, so re-read. */
        async onAnnouncementPopupDismissed() {
            this.announcementPopup = null
            await this.refreshAnnouncements(false)
        },

        openAnnouncement(filename) {
            this.announcementFilename = filename
            this.activeView = 'announcement'
            this.closeSidebarIfOverlay()
        },

        // v4.5.0 — envelope in the brand row opens the first unread
        // announcement's canvas view. In practice most instances will have
        // zero or one active announcement at a time; if there are multiple,
        // opening the first is a defensible default — Got-it in the canvas
        // view dismisses that one and the envelope re-fires on the next.
        openFirstAnnouncement() {
            const first = this.announcements[0]
            if (first) this.openAnnouncement(first.filename)
        },

        closeAnnouncement() {
            this.announcementFilename = null
            this.activeView = this.currentTeamId ? 'team' : null
        },

        async onAnnouncementDismissed() {
            await this.refreshAnnouncements()
            this.closeAnnouncement()
        },

        startCreateTeam() {
            this.activeView = 'create'
            this.closeSidebarIfOverlay()
        },

        /**
         * v4.21.10 — the first time a person opens TeamHub on a fresh
         * installation, their setup tasks become due today. A POST, because
         * the page load (a GET) must not write. Silent: until it lands the
         * tasks are due today anyway.
         */
        async seedSetupTasks() {
            if (!this.setupTasks?.seed) {
                return
            }
            try {
                await axios.post(generateUrl('/apps/teamhub/api/v1/setup-tasks/seed'))
            } catch (e) {
                logger.warn('[TeamHub][App] Setup tasks seed failed', { error: e?.message })
            }
        },

        /**
         * v4.21.10 — a row that opens a page outside any team: the setup
         * tasks (OpenTarget::PAGE). The set of pages is closed; anything
         * else falls back to the row's own URL.
         */
        openMyWorkPage(item, page) {
            switch (page) {
            case OPEN_PAGE.CREATE_TEAM:
                this.startCreateTeam()
                return
            case OPEN_PAGE.DOCS:
                this.openDocs()
                return
            case OPEN_PAGE.ADMIN_SETTINGS:
                window.location.assign(generateUrl('/settings/admin/teamhub'))
                return
            case OPEN_PAGE.PERSONAL_SETTINGS:
                window.location.assign(generateUrl('/settings/user/teamhub'))
                return
            default:
                this.openMyWorkItemExternally(item)
            }
        },

        selectTeamFromSidebar(teamId) {
            this.activeView = 'team'
            // Guard against re-clicking the currently open team. selectTeam's
            // store action unconditionally resets SET_PROJECT to isProject:false,
            // then relies on TeamView's `currentTeamId` watcher to re-run
            // loadLayout so the project fact + budgetConfig + timeConfig come
            // back. When teamId is unchanged the watcher doesn't fire, so we
            // would leave advanced-project state empty (phase stepper, Budget
            // + Time tabs, Manage Team → Project tab all vanish) until the
            // user reloads. If they were already on 'admin' or 'create' view
            // and clicked their team, activeView above is enough — no need to
            // touch team state.
            if (this.currentTeamId !== teamId) {
                this.selectTeam(teamId)
            }
            this.closeSidebarIfOverlay()
        },

        /**
         * v4.2.14 — feed click-through for Talk items. Opens the team's
         * home view and switches its currentView to 'talk' so the Talk
         * tab is the one rendered on arrival. Deep-linking to a specific
         * message id inside the Talk embed is out of scope; the user
         * lands in the room and can scroll or reply from there.
         */
        onOpenTeamTalk(teamId) {
            this.activeView = 'team'
            if (this.currentTeamId !== teamId) {
                this.selectTeam(teamId)
            }
            // TeamView reads currentView from the store; set it after
            // selectTeam has committed so the view switch doesn't get
            // overwritten by the team-load default-tab logic.
            this.$nextTick(() => {
                this.SET_VIEW('talk')
            })
            this.closeSidebarIfOverlay()
        },

        /**
         * Close NC's sidebar when it is in overlay mode (phone / tablet portrait).
         * v9 NcAppNavigation has no `open` prop — its open state is internal and
         * controlled via the `toggle-navigation` event bus event.
         */
        closeSidebarIfOverlay() {
            if (this.isMobileSidebar) {
                emit('toggle-navigation', { open: false })
            }
        },

        /**
         * v4.4.5 — the create wizard's success hand-off (onboarding plan § 3.3)
         * can now finish in one of three places, so it passes an intent
         * alongside the team.
         *
         *   'invite'  → team home with the invite modal queued
         *   'manage'  → Manage team, for reviewing connected apps
         *   null      → team home (the previous behaviour, still the default)
         *
         * 'invite' reuses the same one-shot pending-action flag the sidebar
         * menu uses; TeamView consumes it after mount, which handles the cold
         * start where the team has never been opened this session.
         */
        async onTeamCreated(team, intent = null) {
            if (!team?.id) return

            // Creation returns the team's id before the sidebar list is
            // refreshed. Seed that list immediately: otherwise a slow or
            // eventually consistent GET /teams can leave the new dashboard
            // without its team's name/metadata until the next refresh.
            if (!this.teams.some(t => t.id === team.id)) {
                this.$store.commit('SET_TEAMS', [...this.teams, team])
            }

            // selectTeam commits the id and Home tab synchronously, before
            // its resource requests start. Switch views NOW instead of
            // awaiting them: any slow integration endpoint must not strand
            // the user in a completed creation wizard or on a blank page.
            const selecting = this.selectTeam(team.id)
            this.activeView = intent === 'manage' ? 'manage' : 'team'
            if (intent === 'invite') {
                this.SET_PENDING_TEAM_ACTION('invite')
            }
            this.closeSidebarIfOverlay()

            // Refresh server-authoritative team data independently of the
            // dashboard transition. TeamView loads its own layout bundle on
            // mount, so the selected template's layout is shown normally.
            const refreshing = this.fetchTeams().then(() => {
                // Freshly created Circles teams may not appear in the next
                // membership-list response yet. Retain the created team in
                // the sidebar until the server list catches up.
                if (this.currentTeamId === team.id && !this.teams.some(t => t.id === team.id)) {
                    this.$store.commit('SET_TEAMS', [...this.teams, team])
                }
            })

            try {
                await Promise.all([selecting, refreshing])
                if (intent === 'manage' && this.currentTeamId === team.id) {
                    await this.$store.dispatch('ensureTeamDashboardFacts', team.id)
                }
            } catch (error) {
                // Navigation already succeeded; a failed secondary load must
                // not bounce the user back to the wizard.
                logger.error('[TeamHub] Loading a newly created team failed', { error })
            }
        },

        onCreateCancel() {
            this.activeView = this.currentTeamId ? 'team' : null
        },

        onTeamJoined() {
            this.fetchTeams()
            this.activeView = null
        },

        /**
         * v4.6.17 — a link recipient who just joined (or who turned out to be a
         * member already). Unlike Browse Teams' join, which returns the user to
         * a list they were deliberately looking at, somebody who followed a link
         * to one specific team came here to be in that team — so we open it.
         *
         * fetchTeams has to complete first: selectTeam populates from the team
         * list, and the team is not in it until the join is reflected there.
         */
        async onJoinedViaLink(teamId) {
            await this.fetchTeams()
            this.joinTeamId = null
            this.selectTeamFromSidebar(teamId)
        },

        onDescriptionUpdated(newDescription) {
            if (this.currentTeam) {
                this.currentTeam.description = newDescription
            }
        },

        async onTeamDeleted() {
            this.$store.commit('SET_CURRENT_TEAM', null)
            await this.$store.dispatch('fetchTeams')
            this.activeView = 'default'
        },

        /**
         * The user just handed their team to somebody else (v4.6.20).
         *
         * Back to the team, not to the app default the way `onTeamDeleted`
         * goes: they are still a member, they are simply no longer its owner.
         * Manage team is the one place they can no longer be — the transfer
         * demotes them to moderator and every surface on that screen requires
         * admin — so staying there produced a 403 under a success toast.
         *
         * `fetchTeams` is awaited before the view changes because the sidebar's
         * per-team level badges and the tab set are both derived from it, and
         * both are now stale by exactly this transfer.
         */
        /**
         * The team was handed to somebody else, so this user is no longer its
         * admin.
         *
         * v4.13.56 — the member list is refetched too. `fetchTeams` alone
         * refreshed the sidebar, but every admin affordance on the team page
         * (`TeamView.isTeamAdmin`, `TeamWidgetGrid.isTeamAdmin`) is derived
         * from the store's `members`, which still held the level-9 row this
         * user had a moment ago. So the Manage team entry and the edit
         * controls stayed drawn on a team they now hold nothing on, until the
         * next team switch or a page reload. Hand-over drops them to member
         * (level 1), which makes the stale level the most misleading it can
         * be.
         */
        async onOwnershipTransferred() {
            const teamId = this.currentTeamId
            await this.$store.dispatch('fetchTeams')
            if (teamId) {
                await this.$store.dispatch('fetchMembers', teamId)
            }
            this.activeView = 'team'
        },

        async onTeamLeft() {
            this.$store.commit('SET_CURRENT_TEAM', null)
            await this.$store.dispatch('fetchTeams')
            this.activeView = null
        },
    },
}
</script>

<style scoped lang="scss">
// v3.100.17: moved from inline style="height: 44px" (gui.md § 13).
// Spacer at the top of the sidebar list that clears the NC show/hide
// sidebar toggle button so its icon doesn't overlap the first nav item.
.teamhub-nav-spacer {
    height: 44px;
    flex-shrink: 0;
}

/* v4.10.11 — no scrollbar beside "New team".
   @nextcloud/vue 9.8 renders the default slot (where NcAppNavigationNew
   belongs, per its own slot docs) in `.app-navigation__body` with
   `overflow-y: scroll`, and the #list slot with `height: 100%`. In the nav's
   flex column the list then claims the whole height and the body — whose
   minimum size is 0 because it is not overflow: visible — is squeezed to
   less than its one button (47 px around 50 px, measured on NC 35), which
   puts a scrollbar next to the button; on Windows the `scroll` value shows
   the track even without overflow. NC's own Files app never hits this
   because it puts nothing in the default slot. The body holds one button
   here, so it may keep its natural height and needs no scrolling of its
   own; the list keeps `overflow-y: auto` and scrolls exactly as before. */
:deep(#app-navigation-vue > .app-navigation__body) {
    overflow-y: visible;
    flex-shrink: 0;
}

/* v4.7.3 — divides the grouped teams from the loose ones.
   Deliberately quiet: a hairline in NC's standard border colour rather
   than a heading or a gap. A caption ("Other teams") would have named a
   bucket that does not exist — the point of the design is that an
   ungrouped team is not in anything — and whitespace alone reads as a
   rendering accident at this density.
   Inset on both sides so it reads as a division inside the list rather
   than a frame drawn around it. No :deep() needed: unlike the group and
   team rows, this <li> is App.vue's own element. */
.teamhub-nav-divider {
    height: 0;
    margin: 8px 12px;
    border-top: 1px solid var(--color-border);
    list-style: none;
}

// Visual separator above the feedback item at the bottom of the list.
.teamhub-feedback-separator {
    height: 1px;
    margin: 4px 12px;
    background-color: var(--color-border);
}

// Icon-only feedback button — sits in the nav list but shows only the icon.
// The button itself is now NcButton; only the <li> wrapper's centring stays here.
// v3.100.15: the custom .teamhub-feedback-btn CSS block (44×44 pill with
// bespoke hover / focus-visible rules) was retired because NcButton owns
// all of that behaviour natively.
.teamhub-feedback-item {
    list-style: none;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 4px 0;
}

/* v4.2.6 — Sidebar brand block (unlicensed instances only).
   v4.9.21 — the beeldmerk from the 2026-09 brand sheet (inline SVG in the
   template, literal brand colours, same in both themes) + the two-tone
   wordmark + tagline.
     --th-brand-hub      #245C80  "Team" on light, #FFFFFF on dark
     --th-brand-signal   #FB5000  "Hub", both themes
     --th-brand-tagline  muted secondary label
   The brand hexes live here and nowhere else in scoped CSS — they are the
   brand, not the theme, and must not follow NC's --color-* tokens. */
/* v4.4.12 — "Getting started" callout above the brand + help row.
   Speech-bubble styling with a tail pointing down-right at the ? button,
   but structurally just an <li> in the nav list: no portal, no absolute
   positioning against a moving target, and it reads in DOM order.
   Uses the primary-element-light tint + a solid border, the same
   selected/informational pattern SKILLS.md § multi-select tiles calls for
   rather than a full-saturation state fill. */
.teamhub-hint {
    list-style: none;
    position: relative;
    margin: 4px 12px 8px;
    padding: 8px 12px;
    border: 1px solid var(--color-primary-element);
    border-radius: var(--th-radius-card, var(--border-radius-element));
    background: var(--color-primary-element-light);
    color: var(--color-main-text);
}
/* Tail: a rotated square straddling the bottom edge, positioned toward the
   right so it points at the help button rather than the wordmark. Border
   on two sides only, so the bubble's outline appears continuous. */
.teamhub-hint::after {
    content: '';
    position: absolute;
    bottom: -5px;
    inset-inline-end: 18px;
    width: 8px;
    height: 8px;
    transform: rotate(45deg);
    background: var(--color-primary-element-light);
    border-inline-end: 1px solid var(--color-primary-element);
    border-bottom: 1px solid var(--color-primary-element);
}
/* Six-lock circular icon button — SKILLS.md § "UI shapes: circles, not
   ellipses". NC's global button rule sets BOTH min-width and min-height to
   44 px and per CSS spec min-* beats an unqualified width/height, so all six
   locks are required or this renders as an oval on the deployed instance
   even though it looks correct in dev. Proven pattern, copied from
   .phase-stepper__info in ProjectPhaseStepper.vue. */
/* Doubled to outrank NcButton's own `position: relative` (v4.22.52). */
.teamhub-hint__close.teamhub-hint__close {
    position: absolute;
    top: 4px;
    inset-inline-end: 4px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex: 0 0 auto;          /* 1. no flex-grow inside a flex container */
    box-sizing: border-box;  /* 2. border is inside the pinned box */
    width: 20px;
    max-width: 20px;         /* 5. content can't push it wider */
    margin: 0;
}
/* Split from :hover so the keyboard ring is never silenced — SKILLS.md
   § "Focus visibility standard". */

.teamhub-hint__lead {
    margin: 0;
    /* Clear the close button so a long first line never runs under it. */
    padding-inline-end: 20px;
    font-size: var(--th-font-meta);
    font-weight: var(--th-font-weight-semibold);
    line-height: var(--th-line-height-body);
}
/* v4.4.14 — the "Click here for help [icon]" line. Icon sits inline with
   the text baseline so the visual reads left-to-right as one clause. */
.teamhub-hint__click {
    display: flex;
    align-items: center;
    gap: 4px;
    margin: 4px 0 0;
    font-size: var(--th-font-meta);
    line-height: var(--th-line-height-body);
}
.teamhub-hint__click .material-design-icon {
    color: var(--color-main-text);
}
.teamhub-hint__sub {
    margin: 4px 0 0;
    font-size: var(--th-font-micro);
    line-height: var(--th-line-height-body);
    color: var(--color-text-maxcontrast);
}

.teamhub-brand-item {
    list-style: none;
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 8px 12px 4px;
    --th-brand-hub: #245C80;
    --th-brand-signal: #FB5000;
    --th-brand-tagline: var(--color-text-maxcontrast);
}
[data-theme-dark] .teamhub-brand-item,
[data-theme-dark-highcontrast] .teamhub-brand-item,
body.theme--dark .teamhub-brand-item {
    --th-brand-hub: #FFFFFF;
}
@media (prefers-color-scheme: dark) {
    .teamhub-brand-item {
        --th-brand-hub: #FFFFFF;
    }
}
.teamhub-brand__mark {
    flex: 0 0 28px;
    width: 28px;
    height: 28px;
    display: block;
    line-height: 0;
}
.teamhub-brand__mark svg {
    width: 100%;
    height: 100%;
    display: block;
}
.teamhub-brand__text {
    display: flex;
    flex-direction: column;
    gap: 0;
    min-width: 0;
}
.teamhub-brand__wordmark {
    font-family: 'Inter', 'Inter var', system-ui, -apple-system, 'Segoe UI', sans-serif;
    font-weight: 700;
    font-size: var(--th-font-body);
    letter-spacing: -0.02em;
    line-height: 1.1;
    color: var(--th-brand-hub);
}
.teamhub-brand__wordmark-hub {
    color: var(--th-brand-signal);
}
.teamhub-brand__tagline {
    font-size: var(--th-font-micro, 11px);
    font-weight: 500;
    line-height: 1.2;
    color: var(--th-brand-tagline);
    margin-top: 1px;
}
// v4.2.8 — help button sits on the same row, aligned to the right end.
// margin-inline-start:auto lets the text column keep its natural width and pushes
// the help affordance against the sidebar's right edge.
.teamhub-brand__help {
    margin-inline-start: auto;
    flex: 0 0 auto;
    display: flex;
    align-items: center;
    gap: 4px;
}

/* v4.5.0 — Announcement callout. Mirrors .teamhub-hint's speech-bubble
   styling but stacks above it (announcement first per session choice)
   and carries no close button — dismissal is "Got it, don't show
   again" in the canvas view only, by design. Purely instructional:
   points at the envelope button in the brand row via a "Click the
   [envelope] below" second line, matching the getting-started
   callout's pointer pattern. */
.teamhub-announcement-hint {
    list-style: none;
    position: relative;
    margin: 4px 12px 8px;
    padding: 8px 12px;
    border: 1px solid var(--color-primary-element);
    border-radius: var(--th-radius-card, var(--border-radius-element));
    background: var(--color-primary-element-light);
    color: var(--color-main-text);
}

.teamhub-announcement-hint__lead {
    margin: 0;
    font-size: var(--th-font-meta);
    font-weight: var(--th-font-weight-semibold);
    line-height: var(--th-line-height-body);
}

/* "Click the [envelope] below" — same pattern as .teamhub-hint__click.
   Icon sits inline with the text baseline so the sentence reads
   left-to-right as one clause. */
.teamhub-announcement-hint__click {
    display: flex;
    align-items: center;
    gap: 4px;
    margin: 4px 0 0;
    font-size: var(--th-font-meta);
    line-height: var(--th-line-height-body);
}
.teamhub-announcement-hint__click .material-design-icon {
    color: var(--color-main-text);
}

/* ── Welcome empty state (v4.6.2) ────────────────────────────────────────
   New Team and Browse Teams sit on one row. See the template comment: NC
   only flexes `.empty-content__action` inside a modal, so outside one the
   buttons stack. This row is our own element inside the slot, so it carries
   the scope attribute and needs no :deep().
   Wraps rather than overflowing — the two labels are long in de/nl/fr and a
   narrow canvas must break the row, not scroll it sideways. */
.th-welcome-actions {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: center;
    gap: 8px;
}

/* v4.13.56 — the admin-written welcome message, in NcEmptyContent's
   description slot. Centred like the subline it replaces, but left-aligned
   inside the measure once it runs to more than a line: a centred paragraph of
   several lines is harder to read than the one sentence this slot was built
   for, and an administrator who writes a list wants a list. */
.th-welcome-message {
    max-width: 52ch;
    margin: 0 auto;
    text-align: start;
    font-size: var(--th-font-body);
    line-height: var(--th-line-height-relaxed);
    color: var(--color-text-maxcontrast);
}
.th-welcome-message :deep(p) { margin: 0 0 var(--th-space-sm); }
.th-welcome-message :deep(p:last-child) { margin-bottom: 0; }
.th-welcome-message :deep(ul),
.th-welcome-message :deep(ol) {
    margin: 0 0 var(--th-space-sm);
    padding-inline-start: var(--th-space-xl);
    text-align: start;
}
.th-welcome-message :deep(a) {
    color: var(--color-primary-element);
    text-decoration: underline;
}
.th-welcome-message :deep(a:focus-visible) {
    outline: 2px solid var(--color-primary-element);
    outline-offset: 2px;
    border-radius: var(--border-radius-small);
}

/* Admin-only pointer at the setup checklist. Width-capped so the sentence
   wraps at a readable measure instead of spanning a wide canvas, and centred
   under the buttons to stay in the empty state's single column. */
.th-welcome-admin-note {
    max-width: 480px;
    margin: 16px auto 0;
    text-align: start;
}
.th-welcome-admin-note__body {
    margin: 0 0 8px;
    line-height: var(--th-line-height-body);
}
</style>

<!--
    Global (non-scoped) styles for the Tribute.js @-mention autocomplete dropdown.
    NcRichContenteditable appends the .tribute-container ul to document.body so
    scoped styles never reach it. NC vue 8.x uses CSS modules (hashed class names)
    internally but the outer container also retains the plain `tribute-container`
    class. We set explicit colors here so the dropdown is readable in all themes.
-->
<style>
/* Outer container — appended to document.body by Tribute.js */
ul.tribute-container,
[class*="tribute-container"] {
    background-color: var(--color-main-background) !important;
    border: 1px solid var(--color-border) !important;
    border-radius: var(--border-radius-element) !important;
    box-shadow: 0 2px 12px var(--color-box-shadow) !important;
    z-index: 10000 !important;
    max-height: 240px !important;
    overflow-y: auto !important;
}

ul.tribute-container li,
[class*="tribute-container"] li {
    background-color: var(--color-main-background) !important;
    color: var(--color-main-text) !important;
    cursor: pointer !important;
}

ul.tribute-container li.highlight,
ul.tribute-container li:hover,
[class*="tribute-container"] li.highlight,
[class*="tribute-container"] li:hover {
    background-color: var(--color-background-hover) !important;
    color: var(--color-main-text) !important;
}

/* NC vue renders items inside a div with id="nc-rich-contenteditable-tribute-item-*" */
[id^="nc-rich-contenteditable-tribute-item-"] {
    color: var(--color-main-text) !important;
    background-color: transparent !important;
    display: flex !important;
    align-items: center !important;
    gap: 8px !important;
    padding: 8px 12px !important;
    font-size: var(--th-font-meta) !important;
}

[id^="nc-rich-contenteditable-tribute-item-"] * {
    color: var(--color-main-text) !important;
}
</style>
