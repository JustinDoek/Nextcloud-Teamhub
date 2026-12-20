<?php
declare(strict_types=1);

return [
    'routes' => [
        // Main page route
        ['name' => 'page#index',    'url' => '/',                  'verb' => 'GET'],
        // Read-only, member-gated People profile reachable from Nextcloud profile actions.
        ['name' => 'peoplePublic#profile', 'url' => '/people/{userId}', 'verb' => 'GET'],
        ['name' => 'peoplePublic#directory', 'url' => '/api/v1/people/directory/{userId}', 'verb' => 'GET'],
        // Standalone iframe page — visual timeline
        ['name' => 'page#timeline', 'url' => '/timeline/{teamId}', 'verb' => 'GET'],

        // ----------------------------------------------------------------
        // Team routes
        // ----------------------------------------------------------------
        ['name' => 'team#listTeams',             'url' => '/api/v1/teams',                                    'verb' => 'GET'],
        ['name' => 'team#browseAllTeams',         'url' => '/api/v1/teams/browse',                            'verb' => 'GET'],
        ['name' => 'team#getTeam',                'url' => '/api/v1/teams/{teamId}',                          'verb' => 'GET'],
        // Non-member view of a team, for a shared team link. See TeamController.
        ['name' => 'team#getTeamPreview',         'url' => '/api/v1/teams/{teamId}/preview',                  'verb' => 'GET'],
        ['name' => 'team#createTeam',             'url' => '/api/v1/teams',                                    'verb' => 'POST'],
        // v4.8.7 — the last step of creation: member roles, and the handover
        // when somebody else was appointed owner. Gated on owning the team.
        ['name' => 'team#applyCreationRoles',     'url' => '/api/v1/teams/{teamId}/creation-roles',             'verb' => 'POST'],
        // v4.8.7 — may this user see the bulk create tab? Licence + creator group.
        ['name' => 'team#bulkCreateEntitlement',  'url' => '/api/v1/teams-bulk-entitlement',                    'verb' => 'GET'],

        // ----------------------------------------------------------------
        // Bulk team creation from the GUI table (v4.8.9).
        //
        // A second front end onto TeamImportService — same validation, same
        // durable run, same provisioning — with the bulk gate rather than the
        // CSV importer's administrator gate. See BulkTeamController.
        // ----------------------------------------------------------------
        ['name' => 'bulkTeam#validateRows', 'url' => '/api/v1/teams/bulk/validate',              'verb' => 'POST'],
        ['name' => 'bulkTeam#show',         'url' => '/api/v1/teams/bulk/{importId}',            'verb' => 'GET'],
        ['name' => 'bulkTeam#start',        'url' => '/api/v1/teams/bulk/{importId}/start',      'verb' => 'POST'],
        ['name' => 'bulkTeam#process',      'url' => '/api/v1/teams/bulk/{importId}/process',    'verb' => 'POST'],
        ['name' => 'bulkTeam#destroy',      'url' => '/api/v1/teams/bulk/{importId}',            'verb' => 'DELETE'],
        ['name' => 'team#updateTeam',             'url' => '/api/v1/teams/{teamId}',                          'verb' => 'PUT'],
        ['name' => 'team#deleteTeam',             'url' => '/api/v1/teams/{teamId}',                          'verb' => 'DELETE'],
        ['name' => 'team#transferOwner',          'url' => '/api/v1/teams/{teamId}/transfer-owner',           'verb' => 'POST'],

        // Admin settings
        ['name' => 'team#getAdminSettings',       'url' => '/api/v1/admin/settings',                         'verb' => 'GET'],
        ['name' => 'team#saveAdminSettings',      'url' => '/api/v1/admin/settings',                         'verb' => 'POST'],
        ['name' => 'team#intravoxDiagnostic',     'url' => '/api/v1/admin/intravox-diagnostic',              'verb' => 'GET'],
        ['name' => 'team#collectivesDiagnostic',  'url' => '/api/v1/admin/collectives-diagnostic',           'verb' => 'GET'],
        ['name' => 'team#deckDiagnostic',         'url' => '/api/v1/admin/deck-diagnostic',                  'verb' => 'GET'],
        ['name' => 'team#searchAdminGroups',      'url' => '/api/v1/admin/groups/search',                    'verb' => 'GET'],
        ['name' => 'team#getAllowedInviteTypes',  'url' => '/api/v1/invite-types',                            'verb' => 'GET'],

        // Team members
        ['name' => 'team#getTeamMembers',         'url' => '/api/v1/teams/{teamId}/members',                 'verb' => 'GET'],
        ['name' => 'team#getAllEffectiveMembers',   'url' => '/api/v1/teams/{teamId}/members/all',             'verb' => 'GET'],
        ['name' => 'team#getMembersForManage',     'url' => '/api/v1/teams/{teamId}/members/manage',          'verb' => 'GET'],
        // v4.13.16 — membership recertification (DESIGN §2.193). Team-admin
        // gated in MemberReviewService; the POST is the attestation and is
        // deliberately CSRF-protected.
        ['name' => 'team#memberReviewStatus',      'url' => '/api/v1/teams/{teamId}/members/review',          'verb' => 'GET'],
        ['name' => 'team#attestMemberReview',      'url' => '/api/v1/teams/{teamId}/members/review',          'verb' => 'POST'],
        // v4.6.26 — literal segment, like /all and /manage above. Safe beside
        // the {userId} route below it: that one is DELETE-only.
        ['name' => 'team#getTeamMailComposeUrl',   'url' => '/api/v1/teams/{teamId}/members/mail',            'verb' => 'GET'],
        ['name' => 'team#removeMember',           'url' => '/api/v1/teams/{teamId}/members/{userId}',        'verb' => 'DELETE'],
        ['name' => 'team#updateMemberLevel',      'url' => '/api/v1/teams/{teamId}/members/{userId}/level',  'verb' => 'PUT'],
        ['name' => 'team#getPendingRequests',     'url' => '/api/v1/teams/{teamId}/pending-requests',        'verb' => 'GET'],
        ['name' => 'team#approveRequest',         'url' => '/api/v1/teams/{teamId}/approve/{userId}',        'verb' => 'POST'],
        ['name' => 'team#rejectRequest',          'url' => '/api/v1/teams/{teamId}/reject/{userId}',         'verb' => 'POST'],

        // Team resources & activity
        ['name' => 'team#getTeamResources',       'url' => '/api/v1/teams/{teamId}/resources',               'verb' => 'GET'],
        ['name' => 'federatedGrant#forMember',    'url' => '/api/v1/teams/{teamId}/federated-resources',     'verb' => 'GET'],

        // Tasks (NC Tasks app — VTODO objects in the team calendar)
        ['name' => 'team#getTeamTasks',           'url' => '/api/v1/teams/{teamId}/tasks',                   'verb' => 'GET'],
        ['name' => 'team#createTeamTask',         'url' => '/api/v1/teams/{teamId}/tasks',                   'verb' => 'POST'],
        ['name' => 'team#getTimeline',            'url' => '/api/v1/teams/{teamId}/timeline',                'verb' => 'GET'],
        ['name' => 'team#getTeamActivity',        'url' => '/api/v1/teams/{teamId}/activity',                'verb' => 'GET'],
        ['name' => 'team#getTeamCalendarEvents',  'url' => '/api/v1/teams/{teamId}/calendar/events',         'verb' => 'GET'],
        ['name' => 'team#createCalendarEvent',    'url' => '/api/v1/teams/{teamId}/calendar/events',         'verb' => 'POST'],
        ['name' => 'team#listRooms',              'url' => '/api/v1/teams/{teamId}/rooms',                   'verb' => 'GET'],
        // v4.20.0 — free/busy per room for the room finder.
        ['name' => 'team#getRoomAvailability',    'url' => '/api/v1/teams/{teamId}/rooms/availability',      'verb' => 'GET'],
        ['name' => 'team#getFreeRoomsNow',        'url' => '/api/v1/teams/{teamId}/rooms/free-now',          'verb' => 'GET'],
        ['name' => 'team#getCalendarEventsForWeek', 'url' => '/api/v1/teams/{teamId}/calendar/events/week',  'verb' => 'GET'],
        // v4.6.20 — arbitrary-window reader behind the team calendar grid.
        ['name' => 'team#getCalendarEventsInRange', 'url' => '/api/v1/teams/{teamId}/calendar/events/range', 'verb' => 'GET'],
        // v4.20.15 — whose busy times the grid may ask Nextcloud's free/busy
        // about (DESIGN §2.267). The busy times never pass through TeamHub.
        ['name' => 'teamBusy#getBusyPeople',      'url' => '/api/v1/teams/{teamId}/calendar/busy-people',    'verb' => 'GET'],
        // v4.20.39 — the "Shared with team" card: other apps' team resources, read-only.
        ['name' => 'teamSharedResource#getSharedResources', 'url' => '/api/v1/teams/{teamId}/shared-resources', 'verb' => 'GET'],
        // v4.20.19 — meeting wrap-up (DESIGN §2.271).
        ['name' => 'meetingWrapUp#getWrapUp',      'url' => '/api/v1/teams/{teamId}/meetings/wrap-up/{objectId}/{start}', 'verb' => 'GET'],
        ['name' => 'meetingWrapUp#completeWrapUp', 'url' => '/api/v1/teams/{teamId}/meetings/wrap-up/{objectId}/{start}', 'verb' => 'POST'],
        ['name' => 'team#deleteCalendarEvents',   'url' => '/api/v1/teams/{teamId}/calendar/events',         'verb' => 'DELETE'],

        // Files widgets — favourite files and recently modified files
        ['name' => 'team#getTeamFavoriteFiles',   'url' => '/api/v1/teams/{teamId}/files/favorites',         'verb' => 'GET'],
        ['name' => 'team#getTeamRecentFiles',      'url' => '/api/v1/teams/{teamId}/files/recent',            'verb' => 'GET'],
        // Shared files widget — files/folders shared directly with the team circle
        ['name' => 'team#getTeamSharedFiles',      'url' => '/api/v1/teams/{teamId}/files/shared',            'verb' => 'GET'],

        // Team apps (enable/disable per team)
        ['name' => 'team#getTeamApps',            'url' => '/api/v1/teams/{teamId}/apps',                    'verb' => 'GET'],
        ['name' => 'team#updateTeamApps',         'url' => '/api/v1/teams/{teamId}/apps',                    'verb' => 'PUT'],
        ['name' => 'team#deleteTeamResource',     'url' => '/api/v1/teams/{teamId}/resources/{app}',         'verb' => 'DELETE'],

        // Connect existing resources to a team (team admin required)
        ['name' => 'resource_connect#connect',     'url' => '/api/v1/teams/{teamId}/resources/{app}/connect', 'verb' => 'POST'],
        // v4.10.2's team_space#requestQuota is gone (v4.10.29): the quota request
        // is a Nextcloud service and starts on the engine's own route,
        // POST /api/v1/teams/{teamId}/workflows/teamspace_quota.

        // Resource state — pending/ignored management (team admin required)
        ['name' => 'resource_state#getPanelData',    'url' => '/api/v1/teams/{teamId}/resources/panel',                          'verb' => 'GET'],
        ['name' => 'resource_state#acceptResource',  'url' => '/api/v1/teams/{teamId}/resources/{app}/{resourceId}/accept',       'verb' => 'POST'],
        ['name' => 'resource_state#ignoreResource',  'url' => '/api/v1/teams/{teamId}/resources/{app}/{resourceId}/ignore',       'verb' => 'POST'],
        ['name' => 'resource_state#unignoreResource','url' => '/api/v1/teams/{teamId}/resources/{app}/{resourceId}/unignore',     'verb' => 'POST'],
        ['name' => 'resource_state#dismissResource', 'url' => '/api/v1/teams/{teamId}/resources/{app}/{resourceId}/dismiss',     'verb' => 'POST'],
        ['name' => 'resource_state#removeAccess',    'url' => '/api/v1/teams/{teamId}/resources/{app}/{resourceId}/remove',       'verb' => 'DELETE'],
        ['name' => 'resource_state#deleteResource',  'url' => '/api/v1/teams/{teamId}/resources/{app}/{resourceId}/delete',       'verb' => 'DELETE'],

        // Resource pickers — list resources owned by current user (any authenticated user)
        ['name' => 'picker#listCalendars',         'url' => '/api/v1/pickers/calendar',                       'verb' => 'GET'],
        ['name' => 'picker#listDeckBoards',        'url' => '/api/v1/pickers/deck',                           'verb' => 'GET'],
        ['name' => 'picker#listTalkRooms',         'url' => '/api/v1/pickers/talk',                           'verb' => 'GET'],
        ['name' => 'picker#listFileFolders',       'url' => '/api/v1/pickers/files',                          'verb' => 'GET'],
        ['name' => 'team#createIntravoxPage',     'url' => '/api/v1/teams/{teamId}/intravox/page',           'verb' => 'POST'],
        ['name' => 'team#deleteIntravoxPage',     'url' => '/api/v1/teams/{teamId}/intravox/page',           'verb' => 'DELETE'],
        ['name' => 'team#createIntravoxSubPage',  'url' => '/api/v1/teams/{teamId}/intravox/subpage',        'verb' => 'POST'],
        ['name' => 'team#getIntravoxSubPages',    'url' => '/api/v1/teams/{teamId}/intravox/subpages',       'verb' => 'GET'],
        ['name' => 'team#getIntravoxTeamPage',    'url' => '/api/v1/teams/{teamId}/intravox/team-page',      'verb' => 'GET'],
        ['name' => 'team#invalidateIntravoxCache', 'url' => '/api/v1/teams/{teamId}/intravox/subpages/cache', 'verb' => 'DELETE'],

        // Collectives (v4.3.3) — parallel shape to Intravox above, but talks
        // to \OCA\Collectives\Service\CollectiveService + PageService in
        // process. See lib/Service/CollectivesService.php for the full
        // dispatch story (toggle-on auto-create, toggle-off archive-policy
        // routing, and the two currently-deferred pieces).
        ['name' => 'team#getCollectivesConfig',    'url' => '/api/v1/teams/{teamId}/collectives/config',           'verb' => 'GET'],
        ['name' => 'team#saveCollectivesConfig',   'url' => '/api/v1/teams/{teamId}/collectives/config',           'verb' => 'PUT'],
        ['name' => 'team#getCollectivesTeamRow',   'url' => '/api/v1/teams/{teamId}/collectives/team-collective',  'verb' => 'GET'],
        ['name' => 'team#getCollectivesSubPages',  'url' => '/api/v1/teams/{teamId}/collectives/subpages',         'verb' => 'GET'],
        ['name' => 'team#getCollectivesPageTree',  'url' => '/api/v1/teams/{teamId}/collectives/page-tree',        'verb' => 'GET'],
        ['name' => 'team#invalidateCollectivesCache', 'url' => '/api/v1/teams/{teamId}/collectives/subpages/cache', 'verb' => 'DELETE'],
        ['name' => 'team#createCollectivesPage',   'url' => '/api/v1/teams/{teamId}/collectives/pages',            'verb' => 'POST'],

        // Team actions
        ['name' => 'team#requestJoinTeam',        'url' => '/api/v1/teams/{teamId}/join',                    'verb' => 'POST'],
        // v4.13.18 — the two decisions an invited user can take. Separate from
        // requestJoinTeam because that one refuses an invite-only team, which
        // is the whole point of an invitation. These are also the targets of
        // the invitation notification's Accept / Decline, so their route names
        // are load-bearing: Notifier.php builds the action links from them.
        ['name' => 'team#acceptInvitation',       'url' => '/api/v1/teams/{teamId}/invitation/accept',       'verb' => 'POST'],
        ['name' => 'team#declineInvitation',      'url' => '/api/v1/teams/{teamId}/invitation/decline',      'verb' => 'POST'],
        ['name' => 'team#leaveTeam',              'url' => '/api/v1/teams/{teamId}/leave',                   'verb' => 'POST'],
        ['name' => 'team#markTeamSeen',           'url' => '/api/v1/teams/{teamId}/seen',                    'verb' => 'POST'],
        ['name' => 'team#createTeamResources',    'url' => '/api/v1/teams/{teamId}/create-resources',        'verb' => 'POST'],
        ['name' => 'team#inviteMembers',          'url' => '/api/v1/teams/{teamId}/invite-members',          'verb' => 'POST'],

        // Team config
        ['name' => 'team#getTeamConfig',          'url' => '/api/v1/teams/{teamId}/config',                  'verb' => 'GET'],
        ['name' => 'team#updateTeamConfig',       'url' => '/api/v1/teams/{teamId}/config',                  'verb' => 'PUT'],
        ['name' => 'team#updateTeamDescription',  'url' => '/api/v1/teams/{teamId}/description',             'verb' => 'PUT'],

        // User
        ['name' => 'team#searchUsers',            'url' => '/api/v1/users/search',                           'verb' => 'GET'],
        ['name' => 'team#checkApps',              'url' => '/api/v1/apps/check',                             'verb' => 'GET'],
        ['name' => 'team#canCreateTeam',          'url' => '/api/v1/user/can-create-team',                   'verb' => 'GET'],

        // ----------------------------------------------------------------
        // Message stream routes
        // ----------------------------------------------------------------
        ['name' => 'message#listMessages',        'url' => '/api/v1/teams/{teamId}/messages',                'verb' => 'GET'],
        ['name' => 'message#createMessage',       'url' => '/api/v1/teams/{teamId}/messages',                'verb' => 'POST'],
        // Messages module — per-team enable flag (v3.104.6).
        // MUST come BEFORE the `{messageId}` catchall PUT/DELETE below —
        // otherwise `PUT /messages/config` matches `updateMessage` with
        // messageId='config' and 400s. Stored as app-config:
        // messages_enabled_<teamId> = "1" or "0". Default enabled.
        ['name' => 'team#getMessagesConfig',      'url' => '/api/v1/teams/{teamId}/messages/config',        'verb' => 'GET'],
        ['name' => 'team#saveMessagesConfig',     'url' => '/api/v1/teams/{teamId}/messages/config',        'verb' => 'PUT'],
        // {messageId} is digits only (4.22.2): without it the DELETE below
        // swallowed DELETE …/messages/image-cache (declared further down),
        // so "Clear image cache" reached deleteMessage(0) and answered 500.
        ['name' => 'message#updateMessage',       'url' => '/api/v1/teams/{teamId}/messages/{messageId}',   'verb' => 'PUT',    'requirements' => ['messageId' => '\d+']],
        ['name' => 'message#deleteMessage',       'url' => '/api/v1/teams/{teamId}/messages/{messageId}',   'verb' => 'DELETE', 'requirements' => ['messageId' => '\d+']],
        ['name' => 'message#pinMessage',          'url' => '/api/v1/teams/{teamId}/messages/{messageId}/pin',   'verb' => 'POST', 'requirements' => ['messageId' => '\d+']],
        ['name' => 'message#unpinMessage',        'url' => '/api/v1/teams/{teamId}/messages/{messageId}/unpin', 'verb' => 'POST', 'requirements' => ['messageId' => '\d+']],
        ['name' => 'message#getMessageSettings',  'url' => '/api/v1/teams/{teamId}/messages/settings',      'verb' => 'GET'],
        ['name' => 'message#saveMessageSettings', 'url' => '/api/v1/teams/{teamId}/messages/settings',      'verb' => 'POST'],
        ['name' => 'message#getAggregatedMessages','url' => '/api/v1/messages/aggregated',                   'verb' => 'GET'],
        // v4.2.11 — public feed: is_public messages across every team on
        // this instance. Member-callable (any authenticated user). MUST
        // remain above the `{messageId}` catch-alls below, otherwise the
        // path `public` would be captured by votePoll/getPollResults etc.
        ['name' => 'message#listPublicMessages',  'url' => '/api/v1/messages/public',                        'verb' => 'GET'],
        // v4.2.12 — personal "What's happening" feed: team + public in
        // one paginated call. Same routing rule as `public` above — this
        // fixed segment must stay above the `{messageId}` catchalls.
        ['name' => 'message#getPersonalFeed',     'url' => '/api/v1/messages/feed',                          'verb' => 'GET'],
        // v4.5.26 — the Feed control rail's "Save as default". Personal, no
        // team scope, stored in oc_preferences. Same fixed-segment rule as
        // `feed` and `public` above: it must stay ahead of the {messageId}
        // catch-alls, otherwise `feed` is read as a message id.
        ['name' => 'message#getFeedPreferences',  'url' => '/api/v1/messages/feed/preferences',              'verb' => 'GET'],
        ['name' => 'message#saveFeedPreferences', 'url' => '/api/v1/messages/feed/preferences',              'verb' => 'PUT'],
        // v4.21.24 — opening What's new marks every team seen (Today's Unread
        // messages count). Same fixed-segment rule as `feed` above.
        ['name' => 'message#markFeedSeen',        'url' => '/api/v1/messages/feed/seen',                     'verb' => 'POST'],
        ['name' => 'message#votePoll',            'url' => '/api/v1/messages/{messageId}/vote',              'verb' => 'POST'],
        ['name' => 'message#getPollResults',      'url' => '/api/v1/messages/{messageId}/poll-results',      'verb' => 'GET'],
        ['name' => 'message#closePoll',           'url' => '/api/v1/messages/{messageId}/close-poll',        'verb' => 'POST'],
        ['name' => 'message#markQuestionSolved',  'url' => '/api/v1/messages/{messageId}/mark-solved',       'verb' => 'POST'],
        ['name' => 'message#unmarkQuestionSolved','url' => '/api/v1/messages/{messageId}/unmark-solved',     'verb' => 'POST'],
        ['name' => 'message#registerAttachment',  'url' => '/api/v1/messages/{messageId}/attachments',       'verb' => 'POST'],
        ['name' => 'message#cacheImage',          'url' => '/api/v1/teams/{teamId}/messages/cache-image',   'verb' => 'POST'],
        ['name' => 'message#clearImageCache',     'url' => '/api/v1/teams/{teamId}/messages/image-cache',   'verb' => 'DELETE'],

        // ----------------------------------------------------------------
        // My Work (v4.5.21) — personal, cross-team work queue.
        //
        // No route carries a {teamId}: My Work is cross-team by definition and
        // the team boundary is resolved server-side from the session user's own
        // memberships. Actions POST their target in the body rather than the
        // path, because provider item ids are opaque strings and NC's routing
        // strips trailing suffixes from path segments as format hints.
        // ----------------------------------------------------------------
        ['name' => 'myWork#getWork',          'url' => '/api/v1/mywork',             'verb' => 'GET'],
        ['name' => 'myWork#getCounts',        'url' => '/api/v1/mywork/counts',      'verb' => 'GET'],
        ['name' => 'myWork#getProviders',     'url' => '/api/v1/mywork/providers',   'verb' => 'GET'],
        // v4.21.2 — the Today tab's agenda.
        ['name' => 'myWork#getAgenda',        'url' => '/api/v1/mywork/agenda',      'verb' => 'GET'],
        // v4.21.3 — where you work today, and who is there.
        ['name' => 'myWork#getWorkplace',     'url' => '/api/v1/mywork/workplace',   'verb' => 'GET'],
        // v4.21.6 — the home screen's Today: the Shifts widget and each
        // person's own widget layout (DESIGN §2.295). Licence-gated.
        ['name' => 'myWork#getShifts',        'url' => '/api/v1/mywork/shifts',       'verb' => 'GET'],
        ['name' => 'myWork#getTodayLayout',   'url' => '/api/v1/mywork/today-layout', 'verb' => 'GET'],
        ['name' => 'myWork#saveTodayLayout',  'url' => '/api/v1/mywork/today-layout', 'verb' => 'PUT'],
        ['name' => 'myWork#resetTodayLayout', 'url' => '/api/v1/mywork/today-layout', 'verb' => 'DELETE'],
        ['name' => 'myWork#getPreferences',   'url' => '/api/v1/mywork/preferences', 'verb' => 'GET'],
        ['name' => 'myWork#savePreferences',  'url' => '/api/v1/mywork/preferences', 'verb' => 'PUT'],
        ['name' => 'myWork#executeAction',    'url' => '/api/v1/mywork/action',      'verb' => 'POST'],
        // v4.21.10 — the day a person first opened TeamHub: their setup tasks' due date.
        ['name' => 'setupTask#seed',          'url' => '/api/v1/setup-tasks/seed',   'verb' => 'POST'],

        // My Work administration — instance-admin only, enforced by the
        // absence of #[NoAdminRequired] on every method of the controller.
        ['name' => 'myWorkAdmin#getConfig',    'url' => '/api/v1/admin/mywork/config',                'verb' => 'GET'],
        ['name' => 'myWorkAdmin#saveConfig',   'url' => '/api/v1/admin/mywork/config',                'verb' => 'PUT'],
        ['name' => 'myWorkAdmin#getStatus',    'url' => '/api/v1/admin/mywork/status',                'verb' => 'GET'],
        ['name' => 'myWorkAdmin#saveProvider', 'url' => '/api/v1/admin/mywork/providers/{providerId}', 'verb' => 'PUT'],

        // ----------------------------------------------------------------
        // WorkflowHub (v4.10.14) — the built-in workflows over the engine
        // (docs/workflowhub-architecture.md §7). Every route resolves the
        // caller from the session; no route carries an actor, a participant
        // or a status. The fixed `definitions` path is registered before
        // `{id}`, and `{id}` is digits only, so the two never collide. No
        // licence gate: usable on every instance.
        // ----------------------------------------------------------------
        ['name' => 'workflow#index',              'url' => '/api/v1/workflows',                                  'verb' => 'GET'],
        ['name' => 'workflow#definitions',        'url' => '/api/v1/workflows/definitions',                      'verb' => 'GET'],
        ['name' => 'workflow#show',               'url' => '/api/v1/workflows/{id}',                             'verb' => 'GET',  'requirements' => ['id' => '\d+']],
        ['name' => 'workflow#start',              'url' => '/api/v1/teams/{teamId}/workflows/{definitionKey}',   'verb' => 'POST'],
        ['name' => 'workflow#complete',           'url' => '/api/v1/workflows/{id}/complete',                    'verb' => 'POST', 'requirements' => ['id' => '\d+']],
        ['name' => 'workflow#reject',             'url' => '/api/v1/workflows/{id}/reject',                      'verb' => 'POST', 'requirements' => ['id' => '\d+']],
        ['name' => 'workflow#requestInformation', 'url' => '/api/v1/workflows/{id}/request-information',         'verb' => 'POST', 'requirements' => ['id' => '\d+']],
        ['name' => 'workflow#provideInformation', 'url' => '/api/v1/workflows/{id}/provide-information',         'verb' => 'POST', 'requirements' => ['id' => '\d+']],
        ['name' => 'workflow#message',            'url' => '/api/v1/workflows/{id}/message',                     'verb' => 'POST', 'requirements' => ['id' => '\d+']],        // v4.11.0
        ['name' => 'workflow#requestApproval',    'url' => '/api/v1/workflows/{id}/approval',                    'verb' => 'POST', 'requirements' => ['id' => '\d+']],        // v4.20.58
        ['name' => 'workflow#delegateApproval',   'url' => '/api/v1/workflows/{id}/approval/delegate',           'verb' => 'POST', 'requirements' => ['id' => '\d+']],        // v4.20.58
        ['name' => 'workflow#cancel',            'url' => '/api/v1/workflows/{id}/cancel',                      'verb' => 'POST', 'requirements' => ['id' => '\d+']],
        ['name' => 'workflow#requestStatus',      'url' => '/api/v1/workflows/{id}/status-request',              'verb' => 'POST', 'requirements' => ['id' => '\d+']],

        // ----------------------------------------------------------------
        // Service Teams (v4.10.20) — the agent's side. Ordinary members with
        // a job, so every method is #[NoAdminRequired]; eligibility and the
        // licence are decided in ServiceTeamService, never here. The four
        // queue verbs hang off /workflows/{id} because that is what they act
        // on — a step of one workflow — while the listings hang off
        // /service-teams. The fixed `catalogue` path is registered before
        // `{teamId}` so the two never collide.
        // ----------------------------------------------------------------
        // v4.10.50 — the grid of teams made outside TeamHub (Admin → TeamHub
        // and the holding service team's widget). Every route checks
        // TeamAdoptionDecisionService::mayDecide().
        ['name' => 'teamAdoption#index',       'url' => '/api/v1/team-adoptions',                      'verb' => 'GET'],
        ['name' => 'teamAdoption#update',      'url' => '/api/v1/team-adoptions/{id}',                 'verb' => 'PUT'],
        ['name' => 'teamAdoption#accept',      'url' => '/api/v1/team-adoptions/{id}/accept',          'verb' => 'POST'],
        ['name' => 'teamAdoption#decline',     'url' => '/api/v1/team-adoptions/{id}/decline',         'verb' => 'POST'],
        // v4.14.15 — a team another server owns (DESIGN §2.256). Read-only
        // and its own controller: every /teams/{teamId} route above answers
        // for a team this server owns and runs through the registry gate.
        ['name' => 'federatedTeam#show',       'url' => '/api/v1/federated-teams/{teamId}',            'verb' => 'GET'],
        // v4.22.16 — a call on that team, forwarded signed to the server that
        // owns it (DESIGN §2.325). `path` takes the rest of the URL.
        ['name' => 'federatedTeam#proxyBanner', 'url' => '/api/v1/federated-teams/{teamId}/banner', 'verb' => 'GET'],
        ['name' => 'federatedTeam#proxyGet',   'url' => '/api/v1/federated-teams/{teamId}/proxy/{path}', 'verb' => 'GET',    'requirements' => ['path' => '.+']],
        ['name' => 'federatedTeam#proxyPost',  'url' => '/api/v1/federated-teams/{teamId}/proxy/{path}', 'verb' => 'POST',   'requirements' => ['path' => '.+']],
        ['name' => 'federatedTeam#proxyPut',   'url' => '/api/v1/federated-teams/{teamId}/proxy/{path}', 'verb' => 'PUT',    'requirements' => ['path' => '.+']],
        ['name' => 'federatedTeam#federationStatus', 'url' => '/api/v1/admin/federation/status', 'verb' => 'GET'],
        ['name' => 'federatedTeam#setFederationStatus', 'url' => '/api/v1/admin/federation/status/{key}', 'verb' => 'PUT', 'requirements' => ['key' => '\w+']],
        ['name' => 'federatedTeam#proxyDelete', 'url' => '/api/v1/federated-teams/{teamId}/proxy/{path}', 'verb' => 'DELETE', 'requirements' => ['path' => '.+']],
        // v4.11.32 — directory groups waiting for a team (DESIGN §2.166).
        // Admin-only, one home; see IdpGroupController's note on why these
        // are not #[NoAdminRequired] the way the adoption routes are.
        ['name' => 'idpGroup#index',           'url' => '/api/v1/admin/idp-groups',                    'verb' => 'GET'],
        ['name' => 'idpGroup#create',          'url' => '/api/v1/admin/idp-groups/{id}/create',        'verb' => 'POST'],
        ['name' => 'idpGroup#decline',         'url' => '/api/v1/admin/idp-groups/{id}/decline',       'verb' => 'POST'],
        ['name' => 'serviceTeam#index',        'url' => '/api/v1/service-teams',                       'verb' => 'GET'],
        ['name' => 'serviceTeam#catalogue',    'url' => '/api/v1/service-teams/catalogue',             'verb' => 'GET'],
        ['name' => 'serviceTeam#claimStatus',  'url' => '/api/v1/service-teams/claim-status',          'verb' => 'GET'],
        // v4.10.29 — the teams the caller may ask more storage for (the quota card's team picker).
        ['name' => 'serviceTeam#quotaTeams',   'url' => '/api/v1/service-teams/quota-teams',           'verb' => 'GET'],
        // v4.10.45 — the teams the caller may ask more time for.
        ['name' => 'serviceTeam#expiryTeams',  'url' => '/api/v1/service-teams/expiry-teams',          'verb' => 'GET'],
        // v4.10.45 — Settings → TeamHub → Services: categories and links.
        ['name' => 'serviceAdmin#settings',       'url' => '/api/v1/admin/services/settings',            'verb' => 'GET'],
        ['name' => 'serviceAdmin#saveCategories', 'url' => '/api/v1/admin/services/settings/categories', 'verb' => 'PUT'],
        ['name' => 'serviceAdmin#saveLinks',      'url' => '/api/v1/admin/services/settings/links',      'verb' => 'PUT'],
        ['name' => 'serviceTeam#queue',        'url' => '/api/v1/service-teams/{teamId}/queue',        'verb' => 'GET'],
        // v4.11.7 — the whole history behind the widget's glance, filtered.
        ['name' => 'serviceTeam#requests',     'url' => '/api/v1/service-teams/{teamId}/requests',     'verb' => 'GET'],
        ['name' => 'serviceTeam#statistics',   'url' => '/api/v1/service-teams/{teamId}/statistics',   'verb' => 'GET'],        // v4.10.27
        ['name' => 'serviceTeam#claim',        'url' => '/api/v1/workflows/{id}/claim',                'verb' => 'POST', 'requirements' => ['id' => '\d+']],
        ['name' => 'serviceTeam#assign',       'url' => '/api/v1/workflows/{id}/assign',               'verb' => 'POST', 'requirements' => ['id' => '\d+']],
        ['name' => 'serviceTeam#release',      'url' => '/api/v1/workflows/{id}/release',              'verb' => 'POST', 'requirements' => ['id' => '\d+']],
        ['name' => 'serviceTeam#internalNote', 'url' => '/api/v1/workflows/{id}/internal-note',        'verb' => 'POST', 'requirements' => ['id' => '\d+']],
        // v4.10.31 — an admin of the service team closes a request, at any step.
        ['name' => 'serviceTeam#close',        'url' => '/api/v1/workflows/{id}/close-request',        'verb' => 'POST', 'requirements' => ['id' => '\d+']],
        // v4.11.12 — the decisions behind a request. The list is readable on a
        // closed request too (the grid is the desk's whole history); linking
        // and unlinking need it open, like every other desk write.
        ['name' => 'serviceTeam#decisions',       'url' => '/api/v1/workflows/{id}/decisions',                'verb' => 'GET',    'requirements' => ['id' => '\d+']],
        ['name' => 'serviceTeam#linkDecision',    'url' => '/api/v1/workflows/{id}/decisions',                'verb' => 'POST',   'requirements' => ['id' => '\d+']],
        ['name' => 'serviceTeam#unlinkDecision',  'url' => '/api/v1/workflows/{id}/decisions/{decisionId}',   'verb' => 'DELETE', 'requirements' => ['id' => '\d+', 'decisionId' => '\d+']],
        // The picker behind *Link a decision*: the desk's own public decisions.
        ['name' => 'serviceTeam#publicDecisions', 'url' => '/api/v1/service-teams/{teamId}/public-decisions', 'verb' => 'GET'],

        // ----------------------------------------------------------------
        // Manage team → Services (v4.10.23) — where a team claims the
        // Nextcloud services. Team admins of a Service-template team, both
        // re-checked in TeamServiceController::requireServiceTeamAdmin();
        // #[NoAdminRequired] because a Nextcloud administrator has no part
        // in this. The creation wizard posts to the same claim route.
        // ----------------------------------------------------------------
        ['name' => 'teamService#show',           'url' => '/api/v1/teams/{teamId}/services',               'verb' => 'GET'],
        ['name' => 'teamService#claim',          'url' => '/api/v1/teams/{teamId}/services',               'verb' => 'POST'],
        ['name' => 'teamService#release',        'url' => '/api/v1/teams/{teamId}/services',               'verb' => 'DELETE'],

        // ----------------------------------------------------------------
        // The service builder (v4.10.33, docs/service-builder.md) — the
        // services a service team builds and publishes itself. Members read,
        // team admins write; both re-checked in
        // ServiceBuilderController::requireServiceTeam().
        // ----------------------------------------------------------------
        ['name' => 'serviceBuilder#index',     'url' => '/api/v1/teams/{teamId}/built-services',                       'verb' => 'GET'],
        ['name' => 'serviceBuilder#create',    'url' => '/api/v1/teams/{teamId}/built-services',                       'verb' => 'POST'],
        ['name' => 'serviceBuilder#update',    'url' => '/api/v1/teams/{teamId}/built-services/{serviceId}',           'verb' => 'PUT',    'requirements' => ['serviceId' => '\d+']],
        ['name' => 'serviceBuilder#destroy',   'url' => '/api/v1/teams/{teamId}/built-services/{serviceId}',           'verb' => 'DELETE', 'requirements' => ['serviceId' => '\d+']],
        ['name' => 'serviceBuilder#publish',   'url' => '/api/v1/teams/{teamId}/built-services/{serviceId}/publish',   'verb' => 'POST',   'requirements' => ['serviceId' => '\d+']],
        ['name' => 'serviceBuilder#unpublish', 'url' => '/api/v1/teams/{teamId}/built-services/{serviceId}/unpublish', 'verb' => 'POST',   'requirements' => ['serviceId' => '\d+']],

        // ----------------------------------------------------------------
        // Service Teams — what a Nextcloud administrator keeps (v4.10.23):
        // which team holds the Nextcloud services, on the Setup checklist,
        // and the release that takes an instance-wide claim back. Enforced
        // by the absence of #[NoAdminRequired] on every method of
        // ServiceTeamAdminController (a separate class so the gate is a
        // property of the file). Licensed like the agent half.
        // ----------------------------------------------------------------
        ['name' => 'serviceTeamAdmin#index',     'url' => '/api/v1/admin/service-teams',                   'verb' => 'GET'],
        ['name' => 'serviceTeamAdmin#destroy',   'url' => '/api/v1/admin/service-teams/{teamId}',          'verb' => 'DELETE'],

        // ----------------------------------------------------------------
        // The workflow archive (v4.10.21) — WorkflowHub phase 6.
        // docs/workflow-archiving.md. Every method #[NoAdminRequired]: an
        // archive belongs to the team that asked and the desk that
        // answered, not to the server's administrators. `audience` is a
        // query parameter and a *request*, never a grant — the service
        // decides what the caller may read as that audience, and the
        // requesting-team reading carries no internal note for anybody.
        // The fixed `by-instance` path is registered before `{id}` so the
        // two never collide. Documents hang off /workflows/{id} because
        // that is what they are attached to, and only while it is open.
        // ----------------------------------------------------------------
        ['name' => 'workflowArchive#index',       'url' => '/api/v1/archive/workflows',                                'verb' => 'GET'],
        ['name' => 'workflowArchive#byInstance',  'url' => '/api/v1/archive/workflows/by-instance/{instanceId}',       'verb' => 'GET',    'requirements' => ['instanceId' => '\d+']],
        ['name' => 'workflowArchive#show',        'url' => '/api/v1/archive/workflows/{id}',                           'verb' => 'GET',    'requirements' => ['id' => '\d+']],
        ['name' => 'workflowArchive#record',      'url' => '/api/v1/archive/workflows/{id}/record',                    'verb' => 'GET',    'requirements' => ['id' => '\d+']],
        ['name' => 'workflowArchive#attachments', 'url' => '/api/v1/workflows/{id}/attachments',                       'verb' => 'GET',    'requirements' => ['id' => '\d+']],
        ['name' => 'workflowArchive#attach',      'url' => '/api/v1/workflows/{id}/attachments',                       'verb' => 'POST',   'requirements' => ['id' => '\d+']],
        ['name' => 'workflowArchive#detach',      'url' => '/api/v1/workflows/{id}/attachments/{attachmentId}',        'verb' => 'DELETE', 'requirements' => ['id' => '\d+', 'attachmentId' => '\d+']],

        // ----------------------------------------------------------------
        // Team image — upload, remove, serve
        // ----------------------------------------------------------------
        ['name' => 'teamImage#upload', 'url' => '/api/v1/teams/{teamId}/image', 'verb' => 'POST'],
        ['name' => 'teamImage#remove', 'url' => '/api/v1/teams/{teamId}/image', 'verb' => 'DELETE'],
        ['name' => 'teamImage#serve',  'url' => '/api/v1/teams/{teamId}/image', 'verb' => 'GET'],

        // ----------------------------------------------------------------
        // Team banner — upload, remove, serve (v4.13.1). The wide picture
        // above the team's content; upload/remove are moderator-gated, serve
        // is member-gated. Same shape as the team image above.
        // ----------------------------------------------------------------
        ['name' => 'teamBanner#upload', 'url' => '/api/v1/teams/{teamId}/banner', 'verb' => 'POST'],
        ['name' => 'teamBanner#remove', 'url' => '/api/v1/teams/{teamId}/banner', 'verb' => 'DELETE'],
        ['name' => 'teamBanner#serve',  'url' => '/api/v1/teams/{teamId}/banner', 'verb' => 'GET'],

        // ----------------------------------------------------------------
        // Compliments (v4.13.2). No {teamId} in the path on purpose: a
        // compliment is between two people, and the gate that matters is
        // "do they share a team", which is about the pair. Every method
        // takes its sender or recipient from the session.
        // ----------------------------------------------------------------
        ['name' => 'compliment#send',   'url' => '/api/v1/compliments',        'verb' => 'POST'],
        ['name' => 'compliment#unseen', 'url' => '/api/v1/compliments/unseen', 'verb' => 'GET'],
        ['name' => 'compliment#seen',   'url' => '/api/v1/compliments/seen',   'verb' => 'POST'],

        // ----------------------------------------------------------------
        // Team expiration — team-admin half (v4.6.13). Every method is
        // #[NoAdminRequired] and gated inside TeamExpiryService by
        // MemberService::requireAdminLevel().
        // ----------------------------------------------------------------
        ['name' => 'teamExpiry#status',           'url' => '/api/v1/teams/{teamId}/expiry',         'verb' => 'GET'],
        ['name' => 'teamExpiry#requestExtension', 'url' => '/api/v1/teams/{teamId}/expiry/request', 'verb' => 'POST'],
        ['name' => 'teamExpiry#withdrawRequest',  'url' => '/api/v1/teams/{teamId}/expiry/request', 'verb' => 'DELETE'],

        // ----------------------------------------------------------------
        // Maintenance & telemetry (NC admin only)
        // ----------------------------------------------------------------
        ['name' => 'maintenance#getAllTeams',        'url' => '/api/v1/admin/maintenance/teams',                                'verb' => 'GET'],
        ['name' => 'maintenance#getOrphanedTeams',  'url' => '/api/v1/admin/maintenance/orphaned-teams',                       'verb' => 'GET'],
        ['name' => 'maintenance#deleteOrphanedTeam','url' => '/api/v1/admin/maintenance/orphaned-teams/{teamId}',              'verb' => 'DELETE'],
        ['name' => 'maintenance#assignOwner',        'url' => '/api/v1/admin/maintenance/orphaned-teams/{teamId}/assign-owner','verb' => 'POST'],
        // v4.13.16 — the integrations register: where this instance's team
        // data goes. Read-only; see IntegrationRegisterService.
        ['name' => 'maintenance#integrationRegister',       'url' => '/api/v1/admin/integrations/register',          'verb' => 'GET'],
        ['name' => 'maintenance#integrationRegisterDetail', 'url' => '/api/v1/admin/integrations/register/{appId}',  'verb' => 'GET'],
        ['name' => 'maintenance#getTelemetry',       'url' => '/api/v1/admin/telemetry',                                       'verb' => 'GET'],
        ['name' => 'maintenance#saveTelemetry',      'url' => '/api/v1/admin/telemetry',                                       'verb' => 'PUT'],
        ['name' => 'maintenance#searchUsers',        'url' => '/api/v1/admin/users/search',                                    'verb' => 'GET'],
        ['name' => 'maintenance#checkMembershipIntegrity',  'url' => '/api/v1/admin/maintenance/membership-check',                   'verb' => 'GET'],
        ['name' => 'maintenance#repairMembershipCache',     'url' => '/api/v1/admin/maintenance/membership-repair/{teamId}',         'verb' => 'POST'],
        ['name' => 'maintenance#fixDisplayName',             'url' => '/api/v1/admin/maintenance/fix-display-name/{teamId}',        'verb' => 'POST'],
        ['name' => 'maintenance#repairMissingOwner',         'url' => '/api/v1/admin/maintenance/assign-owner/{teamId}',           'verb' => 'POST'],
        ['name' => 'maintenance#repairDuplicateMember',      'url' => '/api/v1/admin/maintenance/repair-duplicate-member/{teamId}', 'verb' => 'POST'],
        ['name' => 'maintenance#clearCfgSingle',            'url' => '/api/v1/admin/maintenance/clear-cfg-single/{teamId}',         'verb' => 'POST'],
        ['name' => 'maintenance#repairInvalidMemberIds',    'url' => '/api/v1/admin/maintenance/repair-member-ids/{teamId}',        'verb' => 'POST'],
        ['name' => 'maintenance#removeNestedTeam',          'url' => '/api/v1/admin/maintenance/nested-team',                       'verb' => 'DELETE'],
        ['name' => 'maintenance#findGhostMembers',          'url' => '/api/v1/admin/maintenance/ghost-members',                     'verb' => 'GET'],
        ['name' => 'maintenance#removeGhostMember',         'url' => '/api/v1/admin/maintenance/ghost-members/{userId}',            'verb' => 'DELETE'],
        ['name' => 'maintenance#resetTeamConfig',           'url' => '/api/v1/admin/maintenance/reset-team-config/{teamId}',        'verb' => 'POST'],
        ['name' => 'maintenance#checkConfigIntegrity',      'url' => '/api/v1/admin/maintenance/config-check',                      'verb' => 'GET'],
        ['name' => 'maintenance#listTeamsForUser',          'url' => '/api/v1/admin/maintenance/users/{userId}/teams',              'verb' => 'GET'],
        ['name' => 'maintenance#removeUserFromTeams',       'url' => '/api/v1/admin/maintenance/users/{userId}/remove-from-teams', 'verb' => 'POST'],

        // Team expiration dates (v4.6.13) — NC admin half. The team-admin half
        // lives on teamExpiry# below. Registered before the generic
        // /maintenance/teams GET is irrelevant here: the paths differ by depth,
        // not by prefix ambiguity.
        ['name' => 'maintenance#setTeamExpiry',        'url' => '/api/v1/admin/maintenance/teams/{teamId}/expiry',              'verb' => 'PUT'],
        // v4.9.4 — the one route that removes a team's OpenProject link
        // (OPENPROJECT.md §3.4). NC admin only; nothing in OpenProject changes.
        ['name' => 'maintenance#unlinkOpenProject',    'url' => '/api/v1/admin/maintenance/teams/{teamId}/openproject-link',    'verb' => 'DELETE'],
        ['name' => 'maintenance#listExpiryRequests',   'url' => '/api/v1/admin/maintenance/expiry-requests',                    'verb' => 'GET'],
        ['name' => 'maintenance#approveExpiryRequest', 'url' => '/api/v1/admin/maintenance/expiry-requests/{requestId}/approve','verb' => 'POST'],
        ['name' => 'maintenance#denyExpiryRequest',    'url' => '/api/v1/admin/maintenance/expiry-requests/{requestId}/deny',   'verb' => 'POST'],

        // ----------------------------------------------------------------
        // Bulk team import (v4.6.6) — NC admin only. Every method in
        // TeamImportController carries #[AuthorizedAdminSetting] and the
        // service re-checks; there is no #[NoAdminRequired] in that file.
        //
        // Order matters: /template and /validate are registered before
        // /{id}, otherwise the literal segments would be captured as an id.
        // Same trap as the messages/config note further down this file.
        // ----------------------------------------------------------------
        ['name' => 'teamImport#template', 'url' => '/api/v1/admin/import/teams/template',      'verb' => 'GET'],
        ['name' => 'teamImport#validate', 'url' => '/api/v1/admin/import/teams/validate',      'verb' => 'POST'],
        ['name' => 'teamImport#start',    'url' => '/api/v1/admin/import/teams/{id}/start',    'verb' => 'POST'],
        ['name' => 'teamImport#process',  'url' => '/api/v1/admin/import/teams/{id}/process',  'verb' => 'POST'],
        ['name' => 'teamImport#show',     'url' => '/api/v1/admin/import/teams/{id}',          'verb' => 'GET'],
        ['name' => 'teamImport#destroy',  'url' => '/api/v1/admin/import/teams/{id}',          'verb' => 'DELETE'],
        ['name' => 'teamImport#index',    'url' => '/api/v1/admin/import/teams',               'verb' => 'GET'],
        // v4.13.58 — clears the Recent imports list. Kept beside the {id}
        // DELETE above so the difference between "discard this run" and
        // "clear the history" is readable from one place.
        ['name' => 'teamImport#clearHistory', 'url' => '/api/v1/admin/import/teams',           'verb' => 'DELETE'],

        // ----------------------------------------------------------------
        // Microsoft 365 import (v4.21.12, docs/m365-backup-sync.md § 6).
        // NC admin only: every method in SyncRunController carries
        // #[AuthorizedAdminSetting] and SyncRunService checks again. Called
        // by the client's own script with an app password.
        // ----------------------------------------------------------------
        ['name' => 'syncRun#index',   'url' => '/api/v1/admin/sync/runs',            'verb' => 'GET'],
        ['name' => 'syncRun#create',  'url' => '/api/v1/admin/sync/runs',            'verb' => 'POST'],
        ['name' => 'syncRun#start',   'url' => '/api/v1/admin/sync/runs/{id}/start', 'verb' => 'POST'],
        // v4.21.16: the script does the work instead of waiting for cron.
        ['name' => 'syncRun#work',    'url' => '/api/v1/admin/sync/runs/{id}/work',  'verb' => 'POST'],
        ['name' => 'syncRun#show',    'url' => '/api/v1/admin/sync/runs/{id}',       'verb' => 'GET'],
        ['name' => 'syncRun#destroy', 'url' => '/api/v1/admin/sync/runs/{id}',       'verb' => 'DELETE'],

        // ----------------------------------------------------------------
        // Bulk team export (v4.6.14) — the read side of the same CSV
        // contract. NC admin only, on the same terms as the importer above:
        // every method in TeamExportController carries
        // #[AuthorizedAdminSetting] and TeamExportService re-checks.
        //
        // No {id} route here, so the literal-before-placeholder ordering trap
        // the importer block documents does not apply.
        // ----------------------------------------------------------------
        ['name' => 'teamExport#selectable', 'url' => '/api/v1/admin/export/teams/selectable', 'verb' => 'GET'],
        ['name' => 'teamExport#preview',    'url' => '/api/v1/admin/export/teams/preview',    'verb' => 'POST'],
        ['name' => 'teamExport#download',   'url' => '/api/v1/admin/export/teams/download',   'verb' => 'GET'],

        // ----------------------------------------------------------------
        // Link preview — server-side Open Graph metadata resolver
        // ----------------------------------------------------------------
        ['name' => 'linkPreview#resolve',    'url' => '/api/v1/preview',       'verb' => 'GET'],
        // Image proxy — serves external OG images through TeamHub to avoid NC CSP violations
        ['name' => 'linkPreview#proxyImage', 'url' => '/api/v1/preview/image', 'verb' => 'GET'],

        // ----------------------------------------------------------------
        // Web links routes
        // ----------------------------------------------------------------
        ['name' => 'webLink#listLinks',           'url' => '/api/v1/teams/{teamId}/links',                   'verb' => 'GET'],
        ['name' => 'webLink#createLink',          'url' => '/api/v1/teams/{teamId}/links',                   'verb' => 'POST'],
        ['name' => 'webLink#updateLink',          'url' => '/api/v1/teams/{teamId}/links/{linkId}',          'verb' => 'PUT'],
        ['name' => 'webLink#deleteLink',          'url' => '/api/v1/teams/{teamId}/links/{linkId}',          'verb' => 'DELETE'],

        // ----------------------------------------------------------------
        // Comment routes
        // ----------------------------------------------------------------
        ['name' => 'comment#listComments',        'url' => '/api/v1/messages/{messageId}/comments',          'verb' => 'GET'],
        ['name' => 'comment#createComment',       'url' => '/api/v1/messages/{messageId}/comments',          'verb' => 'POST'],
        ['name' => 'comment#updateComment',       'url' => '/api/v1/comments/{commentId}',                   'verb' => 'PUT'],
        ['name' => 'comment#deleteComment',       'url' => '/api/v1/comments/{commentId}',                   'verb' => 'DELETE'],

        // ----------------------------------------------------------------
        // v4.8.7 — comment-notification subscriptions (GitHub #95).
        // No GET: the current state ships on every message row, and both
        // writes answer with the state they produced.
        // ----------------------------------------------------------------
        ['name' => 'messageSubscription#subscribe',   'url' => '/api/v1/messages/{messageId}/subscription',  'verb' => 'PUT'],
        ['name' => 'messageSubscription#unsubscribe', 'url' => '/api/v1/messages/{messageId}/subscription',  'verb' => 'DELETE'],

        // ----------------------------------------------------------------
        // v4.20.27 — emoji reactions on messages and comments. The emoji
        // travels as a parameter (body on POST, query on DELETE), never in
        // the path. Each write answers with the target's reactions.
        // ----------------------------------------------------------------
        ['name' => 'reaction#addMessageReaction',    'url' => '/api/v1/messages/{messageId}/reactions', 'verb' => 'POST',   'requirements' => ['messageId' => '\d+']],
        ['name' => 'reaction#removeMessageReaction', 'url' => '/api/v1/messages/{messageId}/reactions', 'verb' => 'DELETE', 'requirements' => ['messageId' => '\d+']],
        ['name' => 'reaction#addCommentReaction',    'url' => '/api/v1/comments/{commentId}/reactions', 'verb' => 'POST',   'requirements' => ['commentId' => '\d+']],
        ['name' => 'reaction#removeCommentReaction', 'url' => '/api/v1/comments/{commentId}/reactions', 'verb' => 'DELETE', 'requirements' => ['commentId' => '\d+']],

        // ----------------------------------------------------------------
        // v4.5.26 — "What's new" Talk interaction. Reply inside a thread and
        // vote on a poll without leaving the feed.
        //
        // Every one of these resolves {token} back to a team the caller is a
        // member of before doing anything — the same room→team mapping the
        // feed used to decide the row was theirs to see. Talk then applies its
        // own participant and read-only rules on top. Two independent gates:
        // neither one alone is the boundary.
        // ----------------------------------------------------------------
        ['name' => 'feedTalk#listThreadReplies', 'url' => '/api/v1/feed/talk/{token}/threads/{threadId}/replies', 'verb' => 'GET'],
        ['name' => 'feedTalk#replyToThread',     'url' => '/api/v1/feed/talk/{token}/threads/{threadId}/replies', 'verb' => 'POST'],
        ['name' => 'feedTalk#votePoll',          'url' => '/api/v1/feed/talk/{token}/polls/{pollId}/vote',        'verb' => 'POST'],

        // ----------------------------------------------------------------
        // Layout — per-user, per-team Home-view grid + tab order
        // ----------------------------------------------------------------
        ['name' => 'layout#getLayout',         'url' => '/api/v1/teams/{teamId}/layout', 'verb' => 'GET'],
        ['name' => 'layout#saveLayout',        'url' => '/api/v1/teams/{teamId}/layout', 'verb' => 'PUT'],
        // v4.13.33 — drop this member's own arrangement of this team, so the
        // default cascade applies to it again. What "Reset to the default
        // layout" calls.
        ['name' => 'layout#resetLayout',       'url' => '/api/v1/teams/{teamId}/layout', 'verb' => 'DELETE'],
        ['name' => 'layout#saveTabOrder',      'url' => '/api/v1/teams/{teamId}/layout/tabs', 'verb' => 'PUT'],
        // v4.13.34 — issue #109 phase 2: the default home layout for one kind
        // of team. A team's own default is a Manage team setting and rides
        // `teams/{teamId}/dashboard/config` instead. Gated by
        // `#[AuthorizedAdminSetting]` alone, so a delegated TeamHub admin may
        // write them; see LayoutDefaultController's docblock.
        //
        // v4.13.36 — the instance-wide default and its three routes are gone.
        // Justin, 2026-10-28: *"This should be set per template and no default
        // for all templates."* A width between "every team" and "this team"
        // that nobody asked to configure is a width to keep working.
        ['name' => 'layoutDefault#getTemplateDefault',   'url' => '/api/v1/admin/policy/templates/{templateKey}/layout', 'verb' => 'GET'],
        ['name' => 'layoutDefault#saveTemplateDefault',  'url' => '/api/v1/admin/policy/templates/{templateKey}/layout', 'verb' => 'PUT'],
        ['name' => 'layoutDefault#clearTemplateDefault', 'url' => '/api/v1/admin/policy/templates/{templateKey}/layout', 'verb' => 'DELETE'],
        // User personal default layout — stored in oc_preferences, no team scope.
        ['name' => 'layout#getDefaultLayout',  'url' => '/api/v1/layout/default',        'verb' => 'GET'],
        ['name' => 'layout#saveDefaultLayout', 'url' => '/api/v1/layout/default',        'verb' => 'PUT'],

        // ----------------------------------------------------------------
        // Team meeting action — notes file + calendar event + Talk room
        // ----------------------------------------------------------------
        ['name' => 'meeting#createTeamMeeting',  'url' => '/api/v1/teams/{teamId}/meetings',          'verb' => 'POST'],
        ['name' => 'meeting#replyToMeeting',     'url' => '/api/v1/teams/{teamId}/meetings/reply',    'verb' => 'POST'],
        ['name' => 'meeting#getMeetingSettings', 'url' => '/api/v1/teams/{teamId}/meetings/settings', 'verb' => 'GET'],
        ['name' => 'meeting#saveMeetingSettings','url' => '/api/v1/teams/{teamId}/meetings/settings', 'verb' => 'PUT'],

        // ----------------------------------------------------------------
        // Feedback & feature requests
        // ----------------------------------------------------------------
        ['name' => 'feedback#submit', 'url' => '/api/v1/feedback', 'verb' => 'POST'],

        // ----------------------------------------------------------------
        // Per-user UI preferences (v4.4.12) — oc_preferences, no team scope.
        // ----------------------------------------------------------------
        ['name' => 'birthdays#upcoming', 'url' => '/api/v1/teams/{teamId}/people/birthdays', 'verb' => 'GET'],
        ['name' => 'birthdays#celebration', 'url' => '/api/v1/people/birthday/celebration', 'verb' => 'GET'],
        ['name' => 'birthdays#acknowledge', 'url' => '/api/v1/people/birthday/acknowledge', 'verb' => 'POST'],
        ['name' => 'anniversaries#celebrations', 'url' => '/api/v1/people/anniversaries', 'verb' => 'GET'],
        ['name' => 'anniversaries#acknowledge', 'url' => '/api/v1/people/anniversaries/acknowledge', 'verb' => 'POST'],
        ['name' => 'peopleProfile#show', 'url' => '/api/v1/people/profile', 'verb' => 'GET'],
        ['name' => 'peopleProfile#save', 'url' => '/api/v1/people/profile', 'verb' => 'PUT'],
        ['name' => 'preferences#getPreferences',  'url' => '/api/v1/preferences', 'verb' => 'GET'],
        // v4.13.56 — the welcome page's admin-written subline. Readable by
        // every authenticated user because it is shown to every user; written
        // on the NC-admin-gated /admin/settings endpoint. See the controller
        // for why it is not a field on the preferences response.
        ['name' => 'preferences#getWelcomeMessage', 'url' => '/api/v1/welcome-message', 'verb' => 'GET'],
        ['name' => 'preferences#savePreferences', 'url' => '/api/v1/preferences', 'verb' => 'PUT'],

        // ----------------------------------------------------------------
        // Personal sidebar grouping of teams (v4.7.3) — oc_preferences.
        // ----------------------------------------------------------------
        // {groupId} only ever matches an id this app issued ('favorites' or
        // 'g' + 12 hex); the service rejects anything else, so no literal
        // segment can be shadowed by it.
        ['name' => 'teamGroup#getGroups',   'url' => '/api/v1/team-groups',           'verb' => 'GET'],
        ['name' => 'teamGroup#createGroup', 'url' => '/api/v1/team-groups',           'verb' => 'POST'],
        ['name' => 'teamGroup#updateGroup', 'url' => '/api/v1/team-groups/{groupId}', 'verb' => 'PUT'],
        ['name' => 'teamGroup#deleteGroup', 'url' => '/api/v1/team-groups/{groupId}', 'verb' => 'DELETE'],
        // v4.12.2 - the sub-team chevron, remembered per reader. Under
        // /team-groups because it is the same preference blob and the same
        // service, not because it is a group.
        ['name' => 'teamGroup#setTeamExpanded', 'url' => '/api/v1/team-groups/teams/{teamId}/expanded', 'verb' => 'PUT'],
        // Which group a team sits in is a property of the (team, user) pair,
        // so it lives under the team rather than beside the group list —
        // which also keeps it clear of the {groupId} slot above.
        ['name' => 'teamGroup#assignTeam',  'url' => '/api/v1/teams/{teamId}/group',  'verb' => 'PUT'],

        // ----------------------------------------------------------------
        // In-app announcements (v4.4.17) — unlicensed instances only.
        // ----------------------------------------------------------------
        // filename passed as ?filename= / body param — NC's Symfony routing
        // treats a trailing .md as a request format on {filename} URL slots.
        ['name' => 'announcement#list',    'url' => '/api/v1/announcements',         'verb' => 'GET'],
        ['name' => 'announcement#get',     'url' => '/api/v1/announcements/body',    'verb' => 'GET'],
        ['name' => 'announcement#dismiss', 'url' => '/api/v1/announcements/dismiss', 'verb' => 'POST'],
        // v4.13.56 — the forced popup's four counters (shown / read / ack /
        // optout). Fixed segment like the two above, for the reason DESIGN
        // §2.66 records: a `{filename}` segment ending in `.md` is treated by
        // Symfony as a request-format hint and stripped.
        ['name' => 'announcement#seen',    'url' => '/api/v1/announcements/seen',    'verb' => 'POST'],

        // ----------------------------------------------------------------
        // Integration API — external-app registration (NC admin required)
        // ----------------------------------------------------------------
        ['name' => 'integration#listRegisteredIntegrations', 'url' => '/api/v1/ext/integrations',          'verb' => 'GET'],
        ['name' => 'integration#registerIntegration',        'url' => '/api/v1/ext/integrations/register', 'verb' => 'POST'],
        ['name' => 'integration#deregisterIntegration',      'url' => '/api/v1/ext/integrations/{appId}',  'verb' => 'DELETE'],

        // Integration — team render endpoints (called on team select)
        ['name' => 'integration#getEnabledIntegrations', 'url' => '/api/v1/teams/{teamId}/integrations',                              'verb' => 'GET'],
        ['name' => 'integration#getWidgetData',          'url' => '/api/v1/teams/{teamId}/integrations/widget-data/{registryId}',     'verb' => 'GET'],
        ['name' => 'integration#getActionForm',          'url' => '/api/v1/teams/{teamId}/integrations/action-form/{registryId}',     'verb' => 'GET'],
        ['name' => 'integration#submitAction',           'url' => '/api/v1/teams/{teamId}/integrations/action-submit/{registryId}',   'verb' => 'POST'],

        // Integration — Manage Team → Integrations tab
        ['name' => 'integration#getIntegrationRegistry', 'url' => '/api/v1/teams/{teamId}/integrations/registry',                    'verb' => 'GET'],
        ['name' => 'integration#toggleIntegration',      'url' => '/api/v1/teams/{teamId}/integrations/{registryId}/toggle',         'verb' => 'POST'],
        ['name' => 'integration#reorderIntegrations',    'url' => '/api/v1/teams/{teamId}/integrations/reorder',                     'verb' => 'PUT'],

        // ----------------------------------------------------------------
        // Integration packages (v4.13.23) — the package/capability model.
        //
        // Addressed by stable identity (app_id / integration_key /
        // capability_key), never by a database id, so a per-team preference
        // survives an app being disabled, upgraded and reinstalled.
        //
        // Order matters: `/presentation/reorder` and
        // `/packages/all-widget-data` are declared before the parameterised
        // forms below them, or `reorder` matches `{capId}` and
        // `all-widget-data` matches `{appId}`. The same lesson as the
        // `/template` and `/validate` routes at line 432.
        // ----------------------------------------------------------------

        // Team administrator — presentation only. There is deliberately no
        // route here that can enable, disable, include or remove a package,
        // or touch My Work.
        ['name' => 'integration#getPresentation',      'url' => '/api/v1/teams/{teamId}/integrations/presentation',                 'verb' => 'GET'],
        ['name' => 'integration#reorderCapabilities',  'url' => '/api/v1/teams/{teamId}/integrations/presentation/reorder',         'verb' => 'PUT'],
        ['name' => 'integration#showCapability',       'url' => '/api/v1/teams/{teamId}/integrations/presentation/{capId}/show',    'verb' => 'POST'],
        ['name' => 'integration#hideCapability',       'url' => '/api/v1/teams/{teamId}/integrations/presentation/{capId}/hide',    'verb' => 'POST'],

        // Team member — what renders.
        ['name' => 'integration#getTeamPackages',         'url' => '/api/v1/teams/{teamId}/integrations/packages',                  'verb' => 'GET'],
        ['name' => 'integration#getAllPackageWidgetData', 'url' => '/api/v1/teams/{teamId}/integrations/packages/all-widget-data',  'verb' => 'GET'],
        ['name' => 'integration#getPackageWidgetData',    'url' => '/api/v1/teams/{teamId}/integrations/packages/{appId}/{integrationKey}/{capabilityKey}/data',   'verb' => 'GET'],
        ['name' => 'integration#getPackageActionForm',    'url' => '/api/v1/teams/{teamId}/integrations/packages/{appId}/{integrationKey}/{capabilityKey}/form',   'verb' => 'GET'],
        ['name' => 'integration#submitPackageAction',     'url' => '/api/v1/teams/{teamId}/integrations/packages/{appId}/{integrationKey}/{capabilityKey}/submit', 'verb' => 'POST'],

        // ----------------------------------------------------------------
        // Integration governance (v4.13.23) — Nextcloud administrator only.
        //
        // Enablement and template inclusion. Every method carries
        // #[AuthorizedAdminSetting] and its service re-checks
        // IGroupManager::isAdmin, following PolicyController verbatim.
        // ----------------------------------------------------------------
        // v4.20.40 — per-provider switch for the Shared with team card (admin only).
        ['name' => 'sharedResourceAdmin#listProviders',      'url' => '/api/v1/admin/shared-resources/providers',              'verb' => 'GET'],
        ['name' => 'sharedResourceAdmin#setProviderEnabled', 'url' => '/api/v1/admin/shared-resources/providers/{providerId}', 'verb' => 'PUT'],
        // v4.20.48 — which apps may claim Team folders as their own (admin only).
        ['name' => 'managedFolderAdmin#listApps',      'url' => '/api/v1/admin/managed-folders/apps',               'verb' => 'GET'],
        ['name' => 'managedFolderAdmin#setAppEnabled', 'url' => '/api/v1/admin/managed-folders/apps/{claimingApp}', 'verb' => 'PUT'],
        ['name' => 'integrationAdmin#index',           'url' => '/api/v1/admin/integrations',                              'verb' => 'GET'],
        ['name' => 'integrationAdmin#templates',       'url' => '/api/v1/admin/integrations/templates',                    'verb' => 'GET'],
        ['name' => 'integrationAdmin#disablePreview',  'url' => '/api/v1/admin/integrations/{pkgId}/disable-preview',      'verb' => 'GET'],
        ['name' => 'integrationAdmin#enable',          'url' => '/api/v1/admin/integrations/{pkgId}/enable',               'verb' => 'POST'],
        ['name' => 'integrationAdmin#disable',         'url' => '/api/v1/admin/integrations/{pkgId}/disable',              'verb' => 'POST'],
        ['name' => 'integrationAdmin#templatePreview',   'url' => '/api/v1/admin/integrations/templates/{templateKey}/preview/{pkgId}',   'verb' => 'GET'],
        ['name' => 'integrationAdmin#includeInTemplate', 'url' => '/api/v1/admin/integrations/templates/{templateKey}/include/{pkgId}',   'verb' => 'POST'],
        ['name' => 'integrationAdmin#removeFromTemplate','url' => '/api/v1/admin/integrations/templates/{templateKey}/include/{pkgId}',   'verb' => 'DELETE'],
        ['name' => 'integrationAdmin#reconcile',         'url' => '/api/v1/admin/integrations/templates/{templateKey}/reconcile/{pkgId}', 'verb' => 'POST'],

        // ----------------------------------------------------------------
        // Audit log — admin governance (NC admin required)
        // ----------------------------------------------------------------
        ['name' => 'audit#listTeams',     'url' => '/api/v1/admin/audit/teams',                          'verb' => 'GET'],
        // v4.11.39 — every team plus the instance scope, the team as a filter.
        ['name' => 'audit#listAllEvents', 'url' => '/api/v1/admin/audit/events',                         'verb' => 'GET'],
        ['name' => 'audit#listEvents',    'url' => '/api/v1/admin/audit/teams/{teamId}/events',         'verb' => 'GET'],
        ['name' => 'audit#exportTeam',    'url' => '/api/v1/admin/audit/teams/{teamId}/export',         'verb' => 'GET'],
        // v4.13.16 — recompute the tamper-evidence chain. Real work, so it is
        // a button rather than part of the Compliance tab's summary fetch.
        ['name' => 'audit#integrity',     'url' => '/api/v1/admin/audit/integrity',                      'verb' => 'GET'],
        ['name' => 'audit#getRetention',  'url' => '/api/v1/admin/audit/retention',                      'verb' => 'GET'],
        ['name' => 'audit#saveRetention', 'url' => '/api/v1/admin/audit/retention',                      'verb' => 'PUT'],

        // ----------------------------------------------------------------
        // Compliance — code-integrity check (v4.2.0)
        // Admin-only. Verifies shipped files against appinfo/integrity.json.
        // ----------------------------------------------------------------
        ['name' => 'integrity#check',     'url' => '/api/v1/admin/integrity',                            'verb' => 'GET'],

        // v4.2.10 — Aggregated governance-risk counts (ghost memberships
        // + orphan teams) for the Compliance-tab summary pills.
        ['name' => 'maintenance#complianceSummary', 'url' => '/api/v1/admin/compliance/summary',         'verb' => 'GET'],

        // ----------------------------------------------------------------
        // Archive — owner initiation + admin governance
        // ----------------------------------------------------------------
        // Owner: initiate archive-and-delete for the team.
        ['name' => 'archive#archiveTeam',             'url' => '/api/v1/teams/{teamId}/archive',                          'verb' => 'POST'],
        ['name' => 'archive#softDeleteTeam',          'url' => '/api/v1/teams/{teamId}/soft-delete',                      'verb' => 'POST'],
        // Owner or admin: poll the pending-deletion status of a team.
        ['name' => 'archive#getArchiveStatus',        'url' => '/api/v1/teams/{teamId}/archive/status',                   'verb' => 'GET'],
        // Admin: list all pending-deletion rows (paginated).
        ['name' => 'archive#listPendingDeletions',    'url' => '/api/v1/admin/archive/pending',                           'verb' => 'GET'],
        // Admin: restore a team within its grace period.
        ['name' => 'archive#restorePendingDeletion',  'url' => '/api/v1/admin/archive/pending/{id}/restore',              'verb' => 'POST'],
        // Admin: force immediate hard-delete regardless of remaining grace period.
        ['name' => 'archive#purgePendingDeletion',    'url' => '/api/v1/admin/archive/pending/{id}/purge',                'verb' => 'POST'],
        // Admin: discard a failed archive row without deleting the team.
        ['name' => 'archive#discardFailedArchive',    'url' => '/api/v1/admin/archive/pending/{id}',                     'verb' => 'DELETE'],
        // Admin: retry a failed archive (admin-level, bypasses owner check).
        ['name' => 'archive#retryArchive',            'url' => '/api/v1/admin/archive/pending/{id}/retry',               'verb' => 'POST'],
        // Admin: read archive settings.
        ['name' => 'archive#getAdminArchiveSettings', 'url' => '/api/v1/admin/archive/settings',                          'verb' => 'GET'],
        // Admin: save archive settings.
        ['name' => 'archive#saveAdminArchiveSettings','url' => '/api/v1/admin/archive/settings',                          'verb' => 'PUT'],

        // ----------------------------------------------------------------
        // Presence module — admin (v3.42.0, Session B1)
        // All routes are #[AuthorizedAdminSetting] inside the controller;
        // path-level admin scoping is encoded in the URL prefix.
        // ----------------------------------------------------------------
        // Status types
        ['name' => 'presenceAdmin#listTypes',        'url' => '/api/v1/admin/presence/types',                            'verb' => 'GET'],
        ['name' => 'presenceAdmin#createType',       'url' => '/api/v1/admin/presence/types',                            'verb' => 'POST'],
        ['name' => 'presenceAdmin#updateType',       'url' => '/api/v1/admin/presence/types/{id}',                       'verb' => 'PUT'],
        ['name' => 'presenceAdmin#deleteType',       'url' => '/api/v1/admin/presence/types/{id}',                       'verb' => 'DELETE'],
        // Locations — tree read + per-level CRUD
        ['name' => 'presenceAdmin#getLocationTree',  'url' => '/api/v1/admin/presence/locations',                        'verb' => 'GET'],
        ['name' => 'presenceAdmin#createBuilding',   'url' => '/api/v1/admin/presence/buildings',                        'verb' => 'POST'],
        ['name' => 'presenceAdmin#updateBuilding',   'url' => '/api/v1/admin/presence/buildings/{id}',                   'verb' => 'PUT'],
        ['name' => 'presenceAdmin#deleteBuilding',   'url' => '/api/v1/admin/presence/buildings/{id}',                   'verb' => 'DELETE'],
        ['name' => 'presenceAdmin#createFloor',      'url' => '/api/v1/admin/presence/floors',                           'verb' => 'POST'],
        ['name' => 'presenceAdmin#updateFloor',      'url' => '/api/v1/admin/presence/floors/{id}',                      'verb' => 'PUT'],
        ['name' => 'presenceAdmin#deleteFloor',      'url' => '/api/v1/admin/presence/floors/{id}',                      'verb' => 'DELETE'],
        ['name' => 'presenceAdmin#createRoom',       'url' => '/api/v1/admin/presence/rooms',                            'verb' => 'POST'],
        ['name' => 'presenceAdmin#updateRoom',       'url' => '/api/v1/admin/presence/rooms/{id}',                       'verb' => 'PUT'],
        ['name' => 'presenceAdmin#deleteRoom',       'url' => '/api/v1/admin/presence/rooms/{id}',                       'verb' => 'DELETE'],
        // Holidays
        ['name' => 'presenceAdmin#listHolidays',     'url' => '/api/v1/admin/presence/holidays',                         'verb' => 'GET'],
        ['name' => 'presenceAdmin#previewHoliday',   'url' => '/api/v1/admin/presence/holidays/preview',                 'verb' => 'POST'],
        ['name' => 'presenceAdmin#addHoliday',       'url' => '/api/v1/admin/presence/holidays',                         'verb' => 'POST'],
        ['name' => 'presenceAdmin#deleteHoliday',    'url' => '/api/v1/admin/presence/holidays/{id}',                    'verb' => 'DELETE'],
        // Presence module — user (v3.43.0, Session B2)
        // Authenticated users only; no admin required; data scoped to current user.
        ['name' => 'presenceUser#getTemplate',       'url' => '/api/v1/presence/template',          'verb' => 'GET'],
        ['name' => 'presenceUser#getTypes',          'url' => '/api/v1/presence/types',             'verb' => 'GET'],
        ['name' => 'presenceUser#getLocations',      'url' => '/api/v1/presence/locations',         'verb' => 'GET'],
        ['name' => 'presenceUser#materialiseNow',    'url' => '/api/v1/presence/slots/materialise','verb' => 'POST'],
        ['name' => 'presenceUser#getSlots',          'url' => '/api/v1/presence/slots',             'verb' => 'GET'],
        ['name' => 'presenceUser#overrideSlot',      'url' => '/api/v1/presence/slots/override',   'verb' => 'PUT'],
        ['name' => 'presenceUser#overrideRange',     'url' => '/api/v1/presence/slots/override-range', 'verb' => 'PUT'],

        // Presence module — team (v3.44.0, Session B3)
        // Team-member-gated; config writes require team admin.
        ['name' => 'presenceTeam#getTeamGrid', 'url' => '/api/v1/teams/{teamId}/presence',        'verb' => 'GET'],
        ['name' => 'presenceTeam#getConfig',   'url' => '/api/v1/teams/{teamId}/presence/config', 'verb' => 'GET'],
        ['name' => 'presenceTeam#suggestTimes', 'url' => '/api/v1/teams/{teamId}/presence/suggest-times', 'verb' => 'GET'],

        // ── Roster (v4.13.67) ────────────────────────────────────────────
        // Reading needs team membership; every write needs team admin, except
        // claim/unassign-self which a member does to themselves. DESIGN §2.233.
        ['name' => 'roster#index',        'url' => '/api/v1/teams/{teamId}/roster',                             'verb' => 'GET'],
        ['name' => 'roster#createShift',  'url' => '/api/v1/teams/{teamId}/roster/shifts',                      'verb' => 'POST'],
        ['name' => 'roster#updateShift',  'url' => '/api/v1/teams/{teamId}/roster/shifts/{shiftId}',            'verb' => 'PUT'],
        ['name' => 'roster#deleteShift',  'url' => '/api/v1/teams/{teamId}/roster/shifts/{shiftId}',            'verb' => 'DELETE'],
        ['name' => 'roster#assign',       'url' => '/api/v1/teams/{teamId}/roster/shifts/{shiftId}/assign',     'verb' => 'POST'],
        ['name' => 'roster#unassign',     'url' => '/api/v1/teams/{teamId}/roster/shifts/{shiftId}/unassign',   'verb' => 'POST'],
        ['name' => 'roster#claim',        'url' => '/api/v1/teams/{teamId}/roster/shifts/{shiftId}/claim',      'verb' => 'POST'],
        ['name' => 'roster#publish',      'url' => '/api/v1/teams/{teamId}/roster/publish',                     'verb' => 'POST'],
        // v4.13.68 — concept/publish, the announcement and hand-overs.
        ['name' => 'roster#unpublish',        'url' => '/api/v1/teams/{teamId}/roster/unpublish',                             'verb' => 'POST'],
        ['name' => 'roster#notify',           'url' => '/api/v1/teams/{teamId}/roster/notify',                                'verb' => 'POST'],
        ['name' => 'roster#requestHandover',  'url' => '/api/v1/teams/{teamId}/roster/shifts/{shiftId}/handover',             'verb' => 'POST'],
        ['name' => 'roster#claimHandover',    'url' => '/api/v1/teams/{teamId}/roster/handovers/{requestId}/claim',           'verb' => 'POST'],
        ['name' => 'roster#withdrawHandover', 'url' => '/api/v1/teams/{teamId}/roster/handovers/{requestId}/withdraw',        'verb' => 'POST'],
        // v4.13.74 — the team's own week templates, managed from Manage team,
        // Module settings. Team admin, not Nextcloud admin: the shift types
        // are the instance's, the templates built from them are the team's
        // (DESIGN §2.238).
        ['name' => 'roster#listTemplates',    'url' => '/api/v1/teams/{teamId}/roster/templates',                           'verb' => 'GET'],
        ['name' => 'roster#createTemplate',   'url' => '/api/v1/teams/{teamId}/roster/templates',                           'verb' => 'POST'],
        ['name' => 'roster#updateTemplate',   'url' => '/api/v1/teams/{teamId}/roster/templates/{templateId}',              'verb' => 'PUT'],
        ['name' => 'roster#deleteTemplate',   'url' => '/api/v1/teams/{teamId}/roster/templates/{templateId}',              'verb' => 'DELETE'],
        ['name' => 'roster#applyTemplate',    'url' => '/api/v1/teams/{teamId}/roster/apply-template',                      'verb' => 'POST'],

        // Shift types — Nextcloud administrator only (no NoAdminRequired).
        // The four `/admin/shift-schedules` routes beside these were removed
        // in v4.14.4 with the instance-wide weekly pattern; the week belongs
        // to the team and is written in Manage team (DESIGN §2.247).
        ['name' => 'shiftType#index',   'url' => '/api/v1/admin/shift-types',      'verb' => 'GET'],
        ['name' => 'shiftType#create',  'url' => '/api/v1/admin/shift-types',      'verb' => 'POST'],
        ['name' => 'shiftType#update',  'url' => '/api/v1/admin/shift-types/{id}', 'verb' => 'PUT'],
        ['name' => 'shiftType#destroy', 'url' => '/api/v1/admin/shift-types/{id}', 'verb' => 'DELETE'],

        // v4.13.71 — statistics and staffing.
        ['name' => 'roster#myStats',   'url' => '/api/v1/teams/{teamId}/roster/stats/me',                      'verb' => 'GET'],
        ['name' => 'roster#teamStats', 'url' => '/api/v1/teams/{teamId}/roster/stats/team',                    'verb' => 'GET'],
        ['name' => 'roster#staffing',  'url' => '/api/v1/teams/{teamId}/roster/shifts/{shiftId}/staffing',     'verb' => 'GET'],
        // v4.14.8 — a member's published week into their own calendar, one
        // action, busy or free. Member level, own shifts only (DESIGN §2.250).
        ['name' => 'roster#calendarWeek',     'url' => '/api/v1/teams/{teamId}/roster/calendar',  'verb' => 'GET'],
        ['name' => 'roster#exportToCalendar', 'url' => '/api/v1/teams/{teamId}/roster/calendar',  'verb' => 'POST'],
        // v4.22.59 — My week: the caller's own hours, workplaces and shift times.
        ['name' => 'personalWeek#show', 'url' => '/api/v1/people/week', 'verb' => 'GET'],
        ['name' => 'personalWeek#save', 'url' => '/api/v1/people/week', 'verb' => 'PUT'],
        ['name' => 'presenceTeam#suggestTimeslots', 'url' => '/api/v1/teams/{teamId}/presence/suggest-timeslots', 'verb' => 'GET'],
        ['name' => 'presenceTeam#saveConfig',  'url' => '/api/v1/teams/{teamId}/presence/config', 'verb' => 'PUT'],

        // Decisions module — team config (v3.64.0, Session A)
        // Both endpoints require the global module flag to be on AND team membership.
        // saveConfig additionally requires team admin.
        ['name' => 'decision#getConfig',  'url' => '/api/v1/teams/{teamId}/decisions/config', 'verb' => 'GET'],
        ['name' => 'decision#saveConfig', 'url' => '/api/v1/teams/{teamId}/decisions/config', 'verb' => 'PUT'],

        // Timeline module — per-team enable flag (v3.77.20)
        // Stored as app-config: timeline_enabled_<teamId> = "1" or "0".
        // Default is enabled. Disabling hides the Timeline tab for that team.
        ['name' => 'team#getTimelineConfig',  'url' => '/api/v1/teams/{teamId}/timeline/config', 'verb' => 'GET'],
        ['name' => 'team#saveTimelineConfig', 'url' => '/api/v1/teams/{teamId}/timeline/config', 'verb' => 'PUT'],

        // Team template label (v4.0.2) — collaboration | project | department.
        // Written once by the create wizard; read by the Team info widget and
        // Browse Teams to render a template badge.
        // ── Sub-teams (v4.12.2, DESIGN §2.175) ───────────────────────────
        // Nested under the parent because the parent id IS the authority: a
        // sub-team has no administration of its own, so every one of these
        // starts by checking admin of {teamId} — and then that {subTeamId} is
        // really a child of it, or the authority would reach any sub-team on
        // the instance. Ship 1 was read + create; the rest is Ship 2 (v4.12.5).
        //
        // `candidates` is declared before the `{subTeamId}` routes on purpose:
        // the router matches in order, so the reverse would read the literal
        // word "candidates" as a sub-team id.
        ['name' => 'subTeam#index',      'url' => '/api/v1/teams/{teamId}/sub-teams',            'verb' => 'GET'],
        ['name' => 'subTeam#candidates', 'url' => '/api/v1/teams/{teamId}/sub-teams/candidates', 'verb' => 'GET'],
        ['name' => 'subTeam#create',     'url' => '/api/v1/teams/{teamId}/sub-teams',            'verb' => 'POST'],
        ['name' => 'subTeam#members',      'url' => '/api/v1/teams/{teamId}/sub-teams/{subTeamId}/members',          'verb' => 'GET'],
        ['name' => 'subTeam#addMembers',   'url' => '/api/v1/teams/{teamId}/sub-teams/{subTeamId}/members',          'verb' => 'POST'],
        ['name' => 'subTeam#removeMember', 'url' => '/api/v1/teams/{teamId}/sub-teams/{subTeamId}/members/{userId}', 'verb' => 'DELETE'],
        ['name' => 'subTeam#update',       'url' => '/api/v1/teams/{teamId}/sub-teams/{subTeamId}',                  'verb' => 'PUT'],
        ['name' => 'subTeam#destroy',      'url' => '/api/v1/teams/{teamId}/sub-teams/{subTeamId}',                  'verb' => 'DELETE'],

        ['name' => 'team#getTeamType',  'url' => '/api/v1/teams/{teamId}/type', 'verb' => 'GET'],
        ['name' => 'team#saveTeamType', 'url' => '/api/v1/teams/{teamId}/type', 'verb' => 'PUT'],

        // Team-wide dashboard customization — hidden widgets + default tab.
        // Stored as app-config: dashboard_hidden_<teamId> (JSON array) and
        // dashboard_tab_<teamId> (string). Read by members, written by admins.
        ['name' => 'team#getDashboardConfig',  'url' => '/api/v1/teams/{teamId}/dashboard/config', 'verb' => 'GET'],
        ['name' => 'team#saveDashboardConfig', 'url' => '/api/v1/teams/{teamId}/dashboard/config', 'verb' => 'PUT'],

        // Project Teams (v3.88.0) — persisted project-ness + Basic/Advanced mode
        // + PMC phase. get is team-member-gated; save + setPhase require team admin.
        // setPhase is valid only on advanced projects.
        ['name' => 'project#get',       'url' => '/api/v1/teams/{teamId}/project',        'verb' => 'GET'],
        ['name' => 'project#save',      'url' => '/api/v1/teams/{teamId}/project',        'verb' => 'PUT'],
        ['name' => 'project#setPhase',  'url' => '/api/v1/teams/{teamId}/project/phase',  'verb' => 'PUT'],
        ['name' => 'project#getHealth',    'url' => '/api/v1/teams/{teamId}/project/health',    'verb' => 'GET'],
        ['name' => 'project#getReadiness',             'url' => '/api/v1/teams/{teamId}/project/readiness',              'verb' => 'GET'],
        ['name' => 'project#setMark',                  'url' => '/api/v1/teams/{teamId}/project/marks/{markType}',       'verb' => 'PUT'],
        ['name' => 'project#generateClosingArtifact',  'url' => '/api/v1/teams/{teamId}/project/closing/generate',       'verb' => 'POST'],
        ['name' => 'project#getClosingStatus',         'url' => '/api/v1/teams/{teamId}/project/closing/status',         'verb' => 'GET'],
        ['name' => 'project#getArchivePolicy',         'url' => '/api/v1/teams/{teamId}/project/closing/archive-policy', 'verb' => 'GET'],

        // Project Budget (v3.92.0, Track E Session 4) — Execution-phase budget
        // page. get is member-gated (per-lane view_min_level filters the
        // response inside the service). setTotal + updateLane require team
        // admin. Expense CRUD is per-lane edit_min_level-gated.
        ['name' => 'team#getBudgetConfig',  'url' => '/api/v1/teams/{teamId}/budget/config',                                  'verb' => 'GET'],
        ['name' => 'team#saveBudgetConfig', 'url' => '/api/v1/teams/{teamId}/budget/config',                                  'verb' => 'PUT'],
        ['name' => 'budget#get',           'url' => '/api/v1/teams/{teamId}/budget',                                          'verb' => 'GET'],
        ['name' => 'budget#setTotal',      'url' => '/api/v1/teams/{teamId}/budget',                                          'verb' => 'PUT'],
        ['name' => 'budget#updateLane',    'url' => '/api/v1/teams/{teamId}/budget/lanes/{laneId}',                            'verb' => 'PUT'],
        ['name' => 'budget#addExpense',    'url' => '/api/v1/teams/{teamId}/budget/lanes/{laneId}/expenses',                   'verb' => 'POST'],
        ['name' => 'budget#updateExpense', 'url' => '/api/v1/teams/{teamId}/budget/lanes/{laneId}/expenses/{expenseId}',       'verb' => 'PUT'],
        ['name' => 'budget#deleteExpense', 'url' => '/api/v1/teams/{teamId}/budget/lanes/{laneId}/expenses/{expenseId}',       'verb' => 'DELETE'],

        // Project Time investment (v3.96.0, Track E Session 5) — Execution-phase
        // per-member available hours + per-Deck-card time logs. get is member +
        // tab-visibility gated (view-floor OR project-member row). Config
        // writes require team admin. Log writes require the caller to be a
        // live Deck-card assignee (admins can log on behalf).
        ['name' => 'team#getTimeConfig',   'url' => '/api/v1/teams/{teamId}/time/config',                    'verb' => 'GET'],
        ['name' => 'team#saveTimeConfig',  'url' => '/api/v1/teams/{teamId}/time/config',                    'verb' => 'PUT'],
        ['name' => 'time#get',             'url' => '/api/v1/teams/{teamId}/time',                           'verb' => 'GET'],
        ['name' => 'time#setConfig',       'url' => '/api/v1/teams/{teamId}/time',                           'verb' => 'PUT'],
        ['name' => 'time#loggableCards',   'url' => '/api/v1/teams/{teamId}/time/loggable-cards',            'verb' => 'GET'],
        ['name' => 'time#upsertMember',    'url' => '/api/v1/teams/{teamId}/time/members/{userId}',          'verb' => 'PUT'],
        ['name' => 'time#removeMember',    'url' => '/api/v1/teams/{teamId}/time/members/{userId}',          'verb' => 'DELETE'],
        ['name' => 'time#getMemberLogs',   'url' => '/api/v1/teams/{teamId}/time/members/{userId}/logs',     'verb' => 'GET'],
        ['name' => 'time#addLog',          'url' => '/api/v1/teams/{teamId}/time/logs',                      'verb' => 'POST'],
        ['name' => 'time#updateLog',       'url' => '/api/v1/teams/{teamId}/time/logs/{logId}',              'verb' => 'PUT'],
        ['name' => 'time#deleteLog',       'url' => '/api/v1/teams/{teamId}/time/logs/{logId}',              'verb' => 'DELETE'],

        // Timeline Milestones (v3.78.2) — admin-managed marker lines on the
        // Timeline tab. Managed from Manage Team → Integration settings.
        ['name' => 'team#getMilestones',    'url' => '/api/v1/teams/{teamId}/milestones',                'verb' => 'GET'],
        ['name' => 'team#pickMilestones',   'url' => '/api/v1/teams/{teamId}/milestones/pick',           'verb' => 'GET'],
        ['name' => 'team#createDeckStack',  'url' => '/api/v1/teams/{teamId}/deck/stacks',               'verb' => 'POST'],
        ['name' => 'team#createMilestone',  'url' => '/api/v1/teams/{teamId}/milestones',                'verb' => 'POST'],
        ['name' => 'team#updateMilestone',  'url' => '/api/v1/teams/{teamId}/milestones/{milestoneId}', 'verb' => 'PUT'],
        ['name' => 'team#deleteMilestone',  'url' => '/api/v1/teams/{teamId}/milestones/{milestoneId}', 'verb' => 'DELETE'],

        // Decisions module — feature endpoints (v3.65.0, Session B)
        // All require global flag on, per-team flag on, and team membership.
        // Mark/withdraw additionally require proposer OR admin level.
        ['name' => 'decision#index',      'url' => '/api/v1/teams/{teamId}/decisions',                          'verb' => 'GET'],
        ['name' => 'decision#propose',    'url' => '/api/v1/teams/{teamId}/decisions',                          'verb' => 'POST'],
        ['name' => 'decision#categories', 'url' => '/api/v1/teams/{teamId}/decisions/categories',               'verb' => 'GET'],
        ['name' => 'decision#sources',    'url' => '/api/v1/teams/{teamId}/decisions/{decisionId}/sources',    'verb' => 'GET'],

        // v3.71.10 — proposal source file content (read-only viewer)
        ['name' => 'decision#fileContent', 'url' => '/api/v1/files/{fileId}/content',                          'verb' => 'GET'],

        // Session G — predefined-category management (admin-only writes).
        ['name' => 'decision#listCategories',   'url' => '/api/v1/teams/{teamId}/decisions/manage/categories',                  'verb' => 'GET'],
        ['name' => 'decision#createCategory',   'url' => '/api/v1/teams/{teamId}/decisions/manage/categories',                  'verb' => 'POST'],
        ['name' => 'decision#updateCategory',   'url' => '/api/v1/teams/{teamId}/decisions/manage/categories/{categoryId}',     'verb' => 'PUT'],
        ['name' => 'decision#deleteCategory',   'url' => '/api/v1/teams/{teamId}/decisions/manage/categories/{categoryId}',     'verb' => 'DELETE'],
        ['name' => 'decision#show',       'url' => '/api/v1/teams/{teamId}/decisions/{decisionId}',             'verb' => 'GET'],
        // Session H — lifecycle endpoints.
        // 'finalize' replaces the legacy 'mark' route. Old clients in flight
        // before upgrade get a 404; intended — we wipe test data per Session G plan.
        ['name' => 'decision#finalize',   'url' => '/api/v1/teams/{teamId}/decisions/{decisionId}/finalize',    'verb' => 'POST'],
        ['name' => 'decision#refreshProposal', 'url' => '/api/v1/teams/{teamId}/decisions/{decisionId}/refresh-proposal', 'verb' => 'POST'],
        // v4.5.42 — the discussion phase: edit an open proposal, finalize it
        // from its own body, and record where it is being discussed.
        ['name' => 'decision#updateProposal',   'url' => '/api/v1/teams/{teamId}/decisions/{decisionId}/proposal',          'verb' => 'PUT'],
        ['name' => 'decision#finalizeProposal', 'url' => '/api/v1/teams/{teamId}/decisions/{decisionId}/finalize-proposal', 'verb' => 'POST'],
        ['name' => 'decision#share',            'url' => '/api/v1/teams/{teamId}/decisions/{decisionId}/share',             'verb' => 'POST'],
        ['name' => 'decision#withdraw',   'url' => '/api/v1/teams/{teamId}/decisions/{decisionId}/withdraw',    'verb' => 'POST'],
        // v4.11.12 — publish a decision to every logged-in account on the
        // instance, or take it back into the team.
        ['name' => 'decision#setPublic',  'url' => '/api/v1/teams/{teamId}/decisions/{decisionId}/public',      'verb' => 'PUT'],
        ['name' => 'decision#approve',    'url' => '/api/v1/teams/{teamId}/decisions/{decisionId}/approve',     'verb' => 'POST'],
        ['name' => 'decision#deny',       'url' => '/api/v1/teams/{teamId}/decisions/{decisionId}/deny',        'verb' => 'POST'],
        // Session J — audit timeline (read-only).
        ['name' => 'decision#audit',      'url' => '/api/v1/teams/{teamId}/decisions/{decisionId}/audit',       'verb' => 'GET'],

        // v4.11.18 — the review and retirement cycle of an approved
        // decision. Reviews are a collection on the decision, so they are a
        // GET and a POST on one URL; completing one is a POST on the review
        // that is open, which the server resolves rather than the client
        // naming an id it would have to fetch first.
        ['name' => 'decision#listReviews',    'url' => '/api/v1/teams/{teamId}/decisions/{decisionId}/reviews',          'verb' => 'GET'],
        ['name' => 'decision#requestReview',  'url' => '/api/v1/teams/{teamId}/decisions/{decisionId}/reviews',          'verb' => 'POST'],
        ['name' => 'decision#completeReview', 'url' => '/api/v1/teams/{teamId}/decisions/{decisionId}/reviews/complete', 'verb' => 'POST'],
        ['name' => 'decision#archive',        'url' => '/api/v1/teams/{teamId}/decisions/{decisionId}/archive',          'verb' => 'POST'],
        // v4.11.30 — move a miscategorised decision into the right category.
        ['name' => 'decision#moveCategory',   'url' => '/api/v1/teams/{teamId}/decisions/{decisionId}/category',         'verb' => 'POST'],
        ['name' => 'decision#supersede',      'url' => '/api/v1/teams/{teamId}/decisions/{decisionId}/supersede',        'verb' => 'POST'],
        ['name' => 'decision#supersedeOptions', 'url' => '/api/v1/teams/{teamId}/decisions/{decisionId}/supersede-options', 'verb' => 'GET'],

        // Session B — decision ↔ task links
        ['name' => 'decision#listTasks',   'url' => '/api/v1/teams/{teamId}/decisions/{decisionId}/tasks',            'verb' => 'GET'],
        ['name' => 'decision#createTask',  'url' => '/api/v1/teams/{teamId}/decisions/{decisionId}/tasks',            'verb' => 'POST'],
        ['name' => 'decision#deleteTask',  'url' => '/api/v1/teams/{teamId}/decisions/{decisionId}/tasks/{taskId}',   'verb' => 'DELETE'],

        // Session C — decision ↔ decision links
        ['name' => 'decision#listDecisionLinks',   'url' => '/api/v1/teams/{teamId}/decisions/{decisionId}/links',           'verb' => 'GET'],
        ['name' => 'decision#createDecisionLink',  'url' => '/api/v1/teams/{teamId}/decisions/{decisionId}/links',           'verb' => 'POST'],
        ['name' => 'decision#deleteDecisionLink',  'url' => '/api/v1/teams/{teamId}/decisions/{decisionId}/links/{linkId}',  'verb' => 'DELETE'],

        // Session — approver meetings on a proposal (v3.74.10)
        ['name' => 'decision#listApprovers',      'url' => '/api/v1/teams/{teamId}/decisions/{decisionId}/approvers', 'verb' => 'GET'],
        ['name' => 'decision#listMeetings',       'url' => '/api/v1/teams/{teamId}/decisions/{decisionId}/meetings',  'verb' => 'GET'],
        ['name' => 'decision#createMeeting',      'url' => '/api/v1/teams/{teamId}/decisions/{decisionId}/meetings',  'verb' => 'POST'],

        // External decision links (v3.75.2)
        ['name' => 'decision#listExternalLinks',   'url' => '/api/v1/teams/{teamId}/decisions/{decisionId}/external-links',          'verb' => 'GET'],
        ['name' => 'decision#createExternalLink',  'url' => '/api/v1/teams/{teamId}/decisions/{decisionId}/external-links',          'verb' => 'POST'],
        ['name' => 'decision#deleteExternalLink',  'url' => '/api/v1/teams/{teamId}/decisions/{decisionId}/external-links/{linkId}', 'verb' => 'DELETE'],

        // ----------------------------------------------------------------
        // Licensing (v3.100.0, Track F). Admin endpoints are admin-gated
        // in the controller; entitlements is member-callable so the
        // CreateTeamView wizard can grey out Advanced upfront.
        // ----------------------------------------------------------------
        ['name' => 'license#getStatus',    'url' => '/api/v1/admin/license',         'verb' => 'GET'],
        ['name' => 'license#saveKey',      'url' => '/api/v1/admin/license',         'verb' => 'PUT'],
        ['name' => 'license#requestQuote', 'url' => '/api/v1/admin/license/quote',   'verb' => 'POST'],
        ['name' => 'license#requestTrial', 'url' => '/api/v1/admin/license/trial',   'verb' => 'POST'],
        ['name' => 'license#entitlements', 'url' => '/api/v1/license/entitlements',  'verb' => 'GET'],

        // ----------------------------------------------------------------
        // Templates and policy profiles (v4.8.2, Track F2a). Admin-only,
        // gated with #[AuthorizedAdminSetting] on the controller AND
        // requireNcAdmin() in the service.
        //
        // Definitions only — nothing here assigns a profile to a team or
        // writes a team's settings. Assignment is F2b, the drift scan F2c,
        // reclassification F2d.
        // ----------------------------------------------------------------
        ['name' => 'policy#fields',         'url' => '/api/v1/admin/policy/fields',                    'verb' => 'GET'],
        // v4.8.15 — counts for the Team-creation tab's setup checklist. Must
        // stay ABOVE the {profileKey} route below: /profiles/{profileKey} would
        // otherwise be a candidate for nothing here, but keeping the literal
        // segments together is the same ordering discipline the import block
        // documents at line 264.
        ['name' => 'policy#summary',        'url' => '/api/v1/admin/policy/summary',                   'verb' => 'GET'],
        ['name' => 'policy#listProfiles',   'url' => '/api/v1/admin/policy/profiles',                  'verb' => 'GET'],
        ['name' => 'policy#createProfile',  'url' => '/api/v1/admin/policy/profiles',                  'verb' => 'POST'],
        ['name' => 'policy#showProfile',    'url' => '/api/v1/admin/policy/profiles/{profileKey}',     'verb' => 'GET'],
        ['name' => 'policy#updateProfile',  'url' => '/api/v1/admin/policy/profiles/{profileKey}',     'verb' => 'PUT'],
        ['name' => 'policy#destroyProfile', 'url' => '/api/v1/admin/policy/profiles/{profileKey}',     'verb' => 'DELETE'],
        ['name' => 'policy#listTemplates',  'url' => '/api/v1/admin/policy/templates',                 'verb' => 'GET'],
        // v4.13.24 — create and delete a template. There was no create path
        // at all before: `teamhub_template` only ever gained rows from the
        // seed, so the shipped five were the only kinds of team an estate
        // could have. No migration behind either route — `template_key` is
        // the table's primary key and team creation reads the table live.
        //
        // The collection POST is declared before the parameterised routes
        // below for the reason the integration block at line 576 records:
        // `/templates` must not be matched as `/templates/{templateKey}`.
        ['name' => 'policy#createTemplate', 'url' => '/api/v1/admin/policy/templates',                 'verb' => 'POST'],
        // v4.8.3 — member-callable. The create-team wizard fetches the whole
        // template set once on mount, which is what retires the
        // TeamTemplates ↔ CreateTeamView mirror.
        ['name' => 'policy#templatesForCreation', 'url' => '/api/v1/templates',                       'verb' => 'GET'],
        // v4.8.4 — the wizard's classification context. Member-callable, and
        // what it returns depends on whether the caller is an NC admin.
        ['name' => 'policy#creationContext',   'url' => '/api/v1/policy/creation',                    'verb' => 'GET'],
        // `policy#setDefaultProfile` was here in v4.8.4. Removed in v4.8.5 —
        // the default policy is per template now and rides updateTemplate.
        ['name' => 'policy#updateTemplate', 'url' => '/api/v1/admin/policy/templates/{templateKey}',   'verb' => 'PUT'],
        ['name' => 'policy#destroyTemplate','url' => '/api/v1/admin/policy/templates/{templateKey}',   'verb' => 'DELETE'],
        ['name' => 'policy#conflicts',      'url' => '/api/v1/admin/policy/conflicts',                 'verb' => 'GET'],

        // v4.13.16 — the Nextcloud Teams (Circles) frontend switch. On the
        // Policy tab, and writing another app's config value: see
        // TeamsFrontendService for what the one value reaches.
        ['name' => 'policy#teamsFrontend',    'url' => '/api/v1/admin/policy/teams-frontend',          'verb' => 'GET'],
        ['name' => 'policy#setTeamsFrontend', 'url' => '/api/v1/admin/policy/teams-frontend',          'verb' => 'PUT'],

        // v4.8.27 — rolling a saved change out to the teams that carry it. The
        // plan comes back from the PUT above, because compliance is measured
        // against the definition's previous values and those are gone once it
        // is stored; these two apply the teams the administrator picked.
        ['name' => 'policy#propagateProfile',  'url' => '/api/v1/admin/policy/profiles/{profileKey}/propagate',   'verb' => 'POST'],
        ['name' => 'policy#propagateTemplate', 'url' => '/api/v1/admin/policy/templates/{templateKey}/propagate', 'verb' => 'POST'],
        // v4.8.16 (Track F2b) — assignment to an EXISTING team. Unlike everything
        // above, these write the team's own settings: TRACK-F2-DESIGN §4.3 makes
        // assignment a write rather than a label. The preview is a GET and
        // changes nothing; the other two are state-changing and stay
        // CSRF-protected.
        ['name' => 'policy#previewAssignment', 'url' => '/api/v1/admin/policy/teams/{teamId}/preview', 'verb' => 'GET'],
        ['name' => 'policy#applyProfile',      'url' => '/api/v1/admin/policy/teams/{teamId}',        'verb' => 'POST'],
        ['name' => 'policy#clearProfile',      'url' => '/api/v1/admin/policy/teams/{teamId}',        'verb' => 'DELETE'],

        // ----------------------------------------------------------------
        // Files ⋯ menu (v4.11.42)
        // ----------------------------------------------------------------
        // Called from the Nextcloud Files app, by the two file actions TeamHub
        // registers there, rather than from a TeamHub page. `scopes` answers
        // for both actions in one request — the entry runs on every Files page
        // load, so a second round trip would be a second cost on a page
        // TeamHub only visits. It replaced `fileReview#getScopes` in v4.11.42;
        // see FileActionController's docblock for why the gate had to move off
        // the endpoint and onto each action.
        ['name' => 'fileAction#scopes',         'url' => '/api/v1/file-actions/scopes',                        'verb' => 'GET'],
        ['name' => 'fileAction#proposeContext', 'url' => '/api/v1/teams/{teamId}/file-actions/propose-context', 'verb' => 'GET'],

        // File reviews (v4.8.17) — FILE-REVIEW-PLAN.md §3.2
        // ----------------------------------------------------------------
        // `review-context` is the other one called from the Files app, by the
        // review dialog on click. Gated exactly like the rest: it refuses a
        // file the caller cannot read before it returns anybody's name.
        ['name' => 'fileReview#reviewContext', 'url' => '/api/v1/files/{fileId}/review-context', 'verb' => 'GET'],
        // Team-scoped. The team id is part of the path on the single-review
        // verbs too, and is checked against the review's own team — see the
        // controller's docblock for why that is not redundant.
        // Per-team switch: read by any member, written by team admins.
        // Declared before the {reviewId} routes so `config` is never parsed as
        // a review id.
        ['name' => 'fileReview#getConfig',  'url' => '/api/v1/teams/{teamId}/file-reviews/config',              'verb' => 'GET'],
        ['name' => 'fileReview#saveConfig', 'url' => '/api/v1/teams/{teamId}/file-reviews/config',              'verb' => 'PUT'],
        ['name' => 'fileReview#index',    'url' => '/api/v1/teams/{teamId}/file-reviews',                       'verb' => 'GET'],
        ['name' => 'fileReview#create',   'url' => '/api/v1/teams/{teamId}/file-reviews',                       'verb' => 'POST'],
        ['name' => 'fileReview#show',     'url' => '/api/v1/teams/{teamId}/file-reviews/{reviewId}',            'verb' => 'GET'],
        ['name' => 'fileReview#complete', 'url' => '/api/v1/teams/{teamId}/file-reviews/{reviewId}/complete',   'verb' => 'POST'],
        ['name' => 'fileReview#close',    'url' => '/api/v1/teams/{teamId}/file-reviews/{reviewId}/close',      'verb' => 'POST'],

        // ----------------------------------------------------------------
        // OpenProject integration, Phase 1 (v4.9.3) — OPENPROJECT.md
        // ----------------------------------------------------------------
        // `capabilities` is per user, not per team: whether the official
        // integration app is usable does not depend on which team asks.
        // `projects` is per user too — the creation wizard's picker runs
        // before the team exists — and is gated on the right to create one.
        ['name' => 'openProject#capabilities',   'url' => '/api/v1/openproject/capabilities',               'verb' => 'GET'],
        ['name' => 'openProject#searchProjects', 'url' => '/api/v1/openproject/projects',                   'verb' => 'GET'],
        // Team-scoped. Reads are member-gated; the connection test is
        // team-admin gated. No link write here (v4.9.4): the link is made
        // by `POST /teams` (`openProjectId`, with the `openproject`
        // template) as part of creating the team, and removed only by an NC
        // admin through maintenance#unlinkOpenProject above. There is no
        // change and no re-link route: the project is configured at
        // creation only. The one member-level write (v4.9.15) is
        // createWorkPackage below — as the viewer, OpenProject deciding.
        ['name' => 'openProject#getLink',        'url' => '/api/v1/teams/{teamId}/openproject/link',        'verb' => 'GET'],
        ['name' => 'openProject#testConnection', 'url' => '/api/v1/teams/{teamId}/openproject/test',        'verb' => 'POST'],
        ['name' => 'openProject#overview',       'url' => '/api/v1/teams/{teamId}/openproject/overview',    'verb' => 'GET'],
        ['name' => 'openProject#work',           'url' => '/api/v1/teams/{teamId}/openproject/work',        'verb' => 'GET'],
        // Phase 3 (v4.9.7) — cross-team intelligence. The project's upcoming
        // meetings for the Upcoming events widget (shown beside the calendar,
        // never copied into it); the attention block is the Project info
        // widget's summary of the viewer's own work, from the My Work
        // provider's read. Both member-gated. OPENPROJECT.md §6.
        ['name' => 'openProject#meetings',       'url' => '/api/v1/teams/{teamId}/openproject/meetings',    'verb' => 'GET'],
        ['name' => 'openProject#attention',      'url' => '/api/v1/teams/{teamId}/openproject/attention',   'verb' => 'GET'],
        // v4.9.15 — the Upcoming tasks widget's "Create OpenProject work
        // package": OpenProject's own form (types, assignees) and the create.
        // ----------------------------------------------------------------
        // TeamHub's own OpenProject connection (v4.13.5) — see
        // OpenProjectOAuthController and OPENPROJECT.md §3.1a.
        //
        // `oauthCallback` is the one route in the app that OpenProject
        // redirects a browser to, so it cannot carry a Nextcloud CSRF
        // token; `state` is the defence and the controller documents it.
        // It lives outside /api/v1 because it is a browser destination,
        // not an API call, and its URL is registered by an administrator
        // in OpenProject and must stay stable.
        // ----------------------------------------------------------------
        ['name' => 'openProjectOAuth#status',          'url' => '/api/v1/openproject/connection',        'verb' => 'GET'],
        ['name' => 'openProjectOAuth#connect',         'url' => '/api/v1/openproject/connection',        'verb' => 'POST'],
        ['name' => 'openProjectOAuth#disconnect',      'url' => '/api/v1/openproject/connection',        'verb' => 'DELETE'],
        ['name' => 'openProjectOAuth#callback',        'url' => '/openproject/oauth/callback',           'verb' => 'GET'],
        ['name' => 'openProjectOAuth#adminConfig',     'url' => '/api/v1/admin/openproject/connection',  'verb' => 'GET'],
        ['name' => 'openProjectOAuth#saveAdminConfig', 'url' => '/api/v1/admin/openproject/connection',  'verb' => 'POST'],

        ['name' => 'openProject#workPackageForm',   'url' => '/api/v1/teams/{teamId}/openproject/work-packages/form', 'verb' => 'GET'],
        ['name' => 'openProject#createWorkPackage', 'url' => '/api/v1/teams/{teamId}/openproject/work-packages',      'verb' => 'POST'],
        // v4.13.9 — the edit path. PATCH on the route as well as to
        // OpenProject: the verb says what it does, and a connection that
        // cannot send PATCH upstream answers 501 rather than pretending.
        ['name' => 'openProject#workPackageEditForm', 'url' => '/api/v1/teams/{teamId}/openproject/work-packages/{workPackageId}/form', 'verb' => 'GET'],
        ['name' => 'openProject#updateWorkPackage',   'url' => '/api/v1/teams/{teamId}/openproject/work-packages/{workPackageId}',      'verb' => 'PATCH'],

        // ----------------------------------------------------------------
        // OpenProject integration, Phase 2 (v4.9.6) — blueprint-driven
        // provisioning. OPENPROJECT.md §5.
        // ----------------------------------------------------------------
        // The wizard's reads, per creator, gated on the right to create a
        // team. `options` probes the integration and lists the OpenProject
        // templates the creator may copy; `preview` matches members to
        // OpenProject users without creating anything.
        ['name' => 'provisioning#options',    'url' => '/api/v1/provisioning/options',       'verb' => 'GET'],
        ['name' => 'provisioning#parents',    'url' => '/api/v1/provisioning/parents',       'verb' => 'GET'],
        ['name' => 'provisioning#identifier', 'url' => '/api/v1/provisioning/identifier',    'verb' => 'GET'],
        ['name' => 'provisioning#preview',    'url' => '/api/v1/provisioning/preview',       'verb' => 'POST'],
        // The operation: start records it; `run` is the browser pump
        // (ProvisioningJob is the safety net); status is what a reload
        // reads; retry and rollback are the recovery tools. Creator or
        // NC admin for the writes, plus the team's admins for the read.
        ['name' => 'provisioning#mine',       'url' => '/api/v1/provisioning',               'verb' => 'GET'],
        ['name' => 'provisioning#start',      'url' => '/api/v1/provisioning',               'verb' => 'POST'],
        ['name' => 'provisioning#status',     'url' => '/api/v1/provisioning/{id}',          'verb' => 'GET', 'requirements' => ['id' => '\d+']],
        ['name' => 'provisioning#run',        'url' => '/api/v1/provisioning/{id}/run',      'verb' => 'POST', 'requirements' => ['id' => '\d+']],
        ['name' => 'provisioning#retry',      'url' => '/api/v1/provisioning/{id}/retry',    'verb' => 'POST', 'requirements' => ['id' => '\d+']],
        ['name' => 'provisioning#acknowledge', 'url' => '/api/v1/provisioning/{id}/acknowledge', 'verb' => 'POST', 'requirements' => ['id' => '\d+']],
        ['name' => 'provisioning#rollback',   'url' => '/api/v1/provisioning/{id}/rollback', 'verb' => 'POST', 'requirements' => ['id' => '\d+']],
        // The team page's banner (members) and the membership tools (team admins).
        ['name' => 'provisioning#forTeam',         'url' => '/api/v1/teams/{teamId}/provisioning',                  'verb' => 'GET'],
        ['name' => 'provisioning#membershipDrift', 'url' => '/api/v1/teams/{teamId}/openproject/membership-drift', 'verb' => 'GET'],
        ['name' => 'provisioning#membershipSync',  'url' => '/api/v1/teams/{teamId}/openproject/membership-sync',  'verb' => 'POST'],
        // Administration: the operations list and the blueprint editor.
        ['name' => 'provisioning#adminList',      'url' => '/api/v1/admin/provisioning',                                 'verb' => 'GET'],
        ['name' => 'provisioning#adminRoles',     'url' => '/api/v1/admin/policy/openproject-roles',                     'verb' => 'GET'],
        ['name' => 'provisioning#getBlueprint',   'url' => '/api/v1/admin/policy/templates/{templateKey}/blueprint',     'verb' => 'GET'],
        ['name' => 'provisioning#saveBlueprint',  'url' => '/api/v1/admin/policy/templates/{templateKey}/blueprint',     'verb' => 'PUT'],
        ['name' => 'provisioning#resetBlueprint', 'url' => '/api/v1/admin/policy/templates/{templateKey}/blueprint',     'verb' => 'DELETE'],
    ],
];
// Note: just checking structure
