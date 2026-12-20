<?php
declare(strict_types=1);

namespace OCA\TeamHub\Notification;

use OCA\TeamHub\Workflow\WorkflowDefinitionRegistry;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

class Notifier implements INotifier {
    private IFactory $l10nFactory;
    private IURLGenerator $urlGenerator;

    public function __construct(
        IFactory $l10nFactory,
        IURLGenerator $urlGenerator,
        // v4.10.14 — workflow notifications name the workflow and its step in
        // the recipient's language through the definition.
        private WorkflowDefinitionRegistry $workflowDefinitions,
    ) {
        $this->l10nFactory = $l10nFactory;
        $this->urlGenerator = $urlGenerator;
    }

    public function getID(): string {
        return 'teamhub';
    }

    public function getName(): string {
        return $this->l10nFactory->get('teamhub')->t('TeamHub');
    }

    public function prepare(INotification $notification, string $languageCode): INotification {
        if ($notification->getApp() !== 'teamhub') {
            throw new UnknownNotificationException('Unknown app');
        }

        switch ($notification->getSubject()) {
            case 'new_message':
                $params = $notification->getSubjectParameters();
                $authorName = $params['author']  ?? 'Someone';
                $teamName   = $params['team']    ?? 'a team';
                $subject    = $params['subject'] ?? '';

                // setRichSubject replaces {placeholder} tokens with the rich objects.
                // This is the correct NC API — $l->t() with {foo} syntax does NOT interpolate.
                $notification->setRichSubject(
                    'New message from {author} in {team}',
                    [
                        'author' => [
                            'type'  => 'user',
                            'id'    => $params['authorId'] ?? $authorName,
                            'name'  => $authorName,
                        ],
                        'team' => [
                            'type'  => 'highlight',
                            'id'    => $params['teamId'] ?? $teamName,
                            'name'  => $teamName,
                        ],
                    ]
                );

                // Fallback plain text for clients that don't render rich subjects
                $notification->setParsedSubject(
                    'New message from ' . $authorName . ' in ' . $teamName
                );

                // Show the message subject as the notification body
                if ($subject !== '') {
                    $notification->setRichMessage('{subject}', [
                        'subject' => ['type' => 'highlight', 'id' => 'subject', 'name' => $subject],
                    ]);
                    $notification->setParsedMessage($subject);
                }

                $notification->setIcon($this->urlGenerator->getAbsoluteURL(
                    $this->urlGenerator->imagePath('teamhub', 'app.svg')
                ));

                // Link is set by MessageService with ?team= param — use it if present,
                // otherwise fall back to the app root.
                if (!$notification->getLink()) {
                    $notification->setLink($this->urlGenerator->linkToRouteAbsolute(
                        'teamhub.page.index'
                    ));
                }

                return $notification;

            case 'join_request':
                $params        = $notification->getSubjectParameters();
                $requesterName = $params['requesterName'] ?? ($params['requestingUid'] ?? 'Someone');
                $teamName      = $params['teamName']      ?? 'a team';
                $teamId        = $params['teamId']        ?? '';

                $notification->setRichSubject(
                    '{requester} wants to join {team}',
                    [
                        'requester' => [
                            'type' => 'user',
                            'id'   => $params['requestingUid'] ?? $requesterName,
                            'name' => $requesterName,
                        ],
                        'team' => [
                            'type' => 'highlight',
                            'id'   => $teamId,
                            'name' => $teamName,
                        ],
                    ]
                );
                $notification->setParsedSubject(
                    $requesterName . ' wants to join ' . $teamName
                );
                $notification->setIcon($this->urlGenerator->getAbsoluteURL(
                    $this->urlGenerator->imagePath('teamhub', 'app.svg')
                ));
                if (!$notification->getLink()) {
                    $notification->setLink($this->urlGenerator->linkToRouteAbsolute(
                        'teamhub.page.index'
                    ));
                }
                return $notification;

            // v4.13.18 — TeamHub's own invitation notification, with its own
            // Accept / Decline. Circles sends one of these too, but its
            // actions post to `LocalController`, which answers
            // `FrontendException('frontend disabled')` whenever an
            // administrator has used §2.190's switch — so from the switch's
            // first release until now, accepting an invitation on such an
            // instance failed with a raw exception. These actions go to
            // TeamHub routes, which reach Circles through its service layer.
            // See TeamInvitationService.
            case 'team_invitation': {
                $params      = $notification->getSubjectParameters();
                $l           = $this->l10nFactory->get('teamhub', $languageCode);
                $inviterName = $params['inviter'] ?? $l->t('Someone');
                $teamName    = $params['team']    ?? $l->t('a team');
                $teamId      = $params['teamId']  ?? '';

                $notification->setRichSubject(
                    $l->t('{inviter} invited you to join {team}'),
                    [
                        'inviter' => [
                            'type' => 'user',
                            'id'   => $params['inviterId'] ?? $inviterName,
                            'name' => $inviterName,
                        ],
                        'team' => [
                            'type' => 'highlight',
                            'id'   => $teamId,
                            'name' => $teamName,
                        ],
                    ]
                );
                $notification->setParsedSubject(
                    $l->t('%1$s invited you to join %2$s', [$inviterName, $teamName])
                );
                $notification->setIcon($this->urlGenerator->getAbsoluteURL(
                    $this->urlGenerator->imagePath('teamhub', 'app.svg')
                ));

                // The body link is the fallback for anything that cannot post
                // an action — a desktop or mobile client sends no CSRF token,
                // and these are ordinary app routes rather than OCS ones. It
                // opens the team's own page, where the same decision is
                // offered. Deliberately a link and not a second pair of
                // buttons: a button that fails is what this release is fixing.
                $notification->setLink(
                    $this->urlGenerator->linkToRouteAbsolute('teamhub.page.index')
                    . '?team=' . urlencode((string)$teamId)
                );

                if ($teamId !== '') {
                    // TRANSLATORS: button label on a notification, to accept an
                    // invitation to join a team
                    $accept = $notification->createAction();
                    $accept->setLabel('accept')
                        ->setParsedLabel($l->t('Accept'))
                        ->setLink(
                            $this->urlGenerator->linkToRouteAbsolute(
                                'teamhub.team.acceptInvitation',
                                ['teamId' => $teamId]
                            ),
                            'POST'
                        )
                        ->setPrimary(true);
                    $notification->addAction($accept);

                    // TRANSLATORS: button label on a notification, to refuse an
                    // invitation to join a team
                    $decline = $notification->createAction();
                    $decline->setLabel('decline')
                        ->setParsedLabel($l->t('Decline'))
                        ->setLink(
                            $this->urlGenerator->linkToRouteAbsolute(
                                'teamhub.team.declineInvitation',
                                ['teamId' => $teamId]
                            ),
                            'POST'
                        )
                        ->setPrimary(false);
                    $notification->addAction($decline);
                }

                return $notification;
            }

            case 'owner_assigned':
                $params      = $notification->getSubjectParameters();
                $adminName   = $params['adminName']  ?? ($params['adminUid'] ?? 'An administrator');
                $teamName    = $params['teamName']   ?? 'a team';
                $teamId      = $params['teamId']     ?? '';

                $notification->setRichSubject(
                    '{admin} assigned you as owner of {team}',
                    [
                        'admin' => [
                            'type' => 'user',
                            'id'   => $params['adminUid'] ?? $adminName,
                            'name' => $adminName,
                        ],
                        'team' => [
                            'type' => 'highlight',
                            'id'   => $teamId,
                            'name' => $teamName,
                        ],
                    ]
                );
                $notification->setParsedSubject(
                    $adminName . ' assigned you as owner of ' . $teamName
                );
                $notification->setIcon($this->urlGenerator->getAbsoluteURL(
                    $this->urlGenerator->imagePath('teamhub', 'app.svg')
                ));
                if (!$notification->getLink()) {
                    $notification->setLink($this->urlGenerator->linkToRouteAbsolute(
                        'teamhub.page.index'
                    ));
                }
                return $notification;

            // v4.6.13 — the outcome of an extension request, back to whoever
            // asked. Both branches use the recipient's own language via
            // $languageCode, which is what INotifier::prepare exists for and
            // what SKILLS.md § Translation standards requires of backend
            // strings sent to a specific user.
            case 'expiry_request_approved':
            case 'expiry_request_denied': {
                $params    = $notification->getSubjectParameters();
                $l         = $this->l10nFactory->get('teamhub', $languageCode);
                $adminName = $params['adminName'] ?? ($params['adminUid'] ?? $l->t('An administrator'));
                $teamName  = $params['teamName']  ?? $l->t('a team');
                $teamId    = $params['teamId']    ?? '';
                $grantedOn = $params['grantedOn'] ?? '';
                $approved  = $notification->getSubject() === 'expiry_request_approved';

                // Rich parameters only — no sprintf placeholders mixed in.
                // `{date}` is a rich parameter for the same reason `{team}` is:
                // the whole string is a template the renderer fills, and a
                // half-sprintf/half-rich string is one substitution pass away
                // from rendering a literal "%s" at somebody.
                $richParams = [
                    'admin' => [
                        'type' => 'user',
                        'id'   => $params['adminUid'] ?? $adminName,
                        'name' => $adminName,
                    ],
                    'team' => [
                        'type' => 'highlight',
                        'id'   => $teamId,
                        'name' => $teamName,
                    ],
                ];
                if ($approved) {
                    $richParams['date'] = [
                        'type' => 'highlight',
                        'id'   => $grantedOn,
                        'name' => $grantedOn,
                    ];
                }

                $notification->setRichSubject(
                    $approved
                        ? $l->t('{admin} extended {team} until {date}')
                        : $l->t('{admin} declined to extend {team}'),
                    $richParams,
                );
                $notification->setParsedSubject($approved
                    ? $l->t('%1$s extended %2$s until %3$s', [$adminName, $teamName, $grantedOn])
                    : $l->t('%1$s declined to extend %2$s', [$adminName, $teamName]));

                // The admin's note is the whole value of a denial, so it
                // becomes the message body rather than being dropped.
                $note = (string)($params['note'] ?? '');
                if ($note !== '') {
                    $notification->setParsedMessage($note);
                }

                $notification->setIcon($this->urlGenerator->getAbsoluteURL(
                    $this->urlGenerator->imagePath('teamhub', 'app.svg')
                ));
                if (!$notification->getLink()) {
                    $notification->setLink($this->urlGenerator->linkToRouteAbsolute(
                        'teamhub.page.index'
                    ));
                }
                return $notification;
            }

            // v4.22.16 (DESIGN §2.325) — a message posted in a team another
            // server owns, raised here by RemoteNotificationService when that
            // server told us. The author has no account here, so they are a
            // highlight with the owning server, never a `user` object, which
            // would draw a local account of the same name.
            case 'federated_message': {
                $params     = $notification->getSubjectParameters();
                $l          = $this->l10nFactory->get('teamhub', $languageCode);
                $authorName = (string)($params['author'] ?? '') !== '' ? (string)$params['author'] : $l->t('Someone');
                $teamName   = (string)($params['team'] ?? '') !== '' ? (string)$params['team'] : $l->t('a team');
                $subject    = (string)($params['subject'] ?? '');

                // TRANSLATORS: {author} is a person, {team} a team that belongs to another Nextcloud server
                $notification->setRichSubject($l->t('New message from {author} in {team}'), [
                    'author' => ['type' => 'highlight', 'id' => 'author', 'name' => $authorName],
                    'team'   => ['type' => 'highlight', 'id' => (string)($params['teamId'] ?? 'team'), 'name' => $teamName],
                ]);
                $notification->setParsedSubject($l->t('New message from %1$s in %2$s', [$authorName, $teamName]));
                if ($subject !== '') {
                    $notification->setRichMessage('{subject}', [
                        'subject' => ['type' => 'highlight', 'id' => 'subject', 'name' => $subject],
                    ]);
                    $notification->setParsedMessage($subject);
                }
                $notification->setIcon($this->urlGenerator->getAbsoluteURL(
                    $this->urlGenerator->imagePath('teamhub', 'app.svg')
                ));
                if (!$notification->getLink()) {
                    $notification->setLink($this->urlGenerator->linkToRouteAbsolute('teamhub.page.index'));
                }
                return $notification;
            }

            case 'message_mention':
                $params     = $notification->getSubjectParameters();
                $authorName = $params['author']   ?? 'Someone';

                $notification->setRichSubject(
                    '{author} mentioned you in a message',
                    [
                        'author' => [
                            'type' => 'user',
                            'id'   => $params['authorId'] ?? $authorName,
                            'name' => $authorName,
                        ],
                    ]
                );
                $notification->setParsedSubject($authorName . ' mentioned you in a message');
                $notification->setIcon($this->urlGenerator->getAbsoluteURL(
                    $this->urlGenerator->imagePath('teamhub', 'app.svg')
                ));
                if (!$notification->getLink()) {
                    $notification->setLink($this->urlGenerator->linkToRouteAbsolute(
                        'teamhub.page.index'
                    ));
                }
                return $notification;

            // v4.8.7 (GitHub #95) — a comment landed on a thread this
            // recipient subscribed to. Rendered through $languageCode like the
            // expiry cases above, rather than in hard-coded English like the
            // older cases in this file: SKILLS.md § Translation standards
            // requires a backend string sent to a specific user to be looked
            // up in *that user's* language, and this is a new surface, so it
            // starts correct rather than inheriting the gap.
            case 'message_comment': {
                $params     = $notification->getSubjectParameters();
                $l          = $this->l10nFactory->get('teamhub', $languageCode);
                $authorName = $params['author'] ?? $l->t('Someone');
                $teamName   = $params['team']   ?? $l->t('a team');
                $subject    = (string)($params['subject'] ?? '');

                $richParams = [
                    'author' => [
                        'type' => 'user',
                        'id'   => $params['authorId'] ?? $authorName,
                        'name' => $authorName,
                    ],
                    'team' => [
                        'type' => 'highlight',
                        'id'   => $params['teamId'] ?? $teamName,
                        'name' => $teamName,
                    ],
                ];

                // `subject` is notnull on teamhub_messages, so the second
                // branch should be unreachable — it exists because a
                // notification that renders "commented on" with a blank space
                // after it is worse than one that names the team instead.
                if ($subject !== '') {
                    $richParams['message'] = [
                        'type' => 'highlight',
                        'id'   => (string)($params['messageId'] ?? $subject),
                        'name' => $subject,
                    ];
                    // TRANSLATORS: {author} is a person, {message} is the title of the team message they commented on
                    $notification->setRichSubject($l->t('{author} commented on {message}'), $richParams);
                    $notification->setParsedSubject(
                        $l->t('%1$s commented on %2$s', [$authorName, $subject]),
                    );
                    // The team is the context that makes the title mean
                    // something when two teams both have a "Weekly update".
                    $notification->setRichMessage('{team}', [
                        'team' => $richParams['team'],
                    ]);
                    $notification->setParsedMessage($teamName);
                } else {
                    // TRANSLATORS: shown when the team message has no title; {author} is a person, {team} is the team name
                    $notification->setRichSubject($l->t('{author} commented on a message in {team}'), $richParams);
                    $notification->setParsedSubject(
                        $l->t('%1$s commented on a message in %2$s', [$authorName, $teamName]),
                    );
                }

                $notification->setIcon($this->urlGenerator->getAbsoluteURL(
                    $this->urlGenerator->imagePath('teamhub', 'app.svg')
                ));
                // MessageSubscriptionService sets a ?team=…&message=… link so
                // the bell lands on the thread rather than the team's home.
                if (!$notification->getLink()) {
                    $notification->setLink($this->urlGenerator->linkToRouteAbsolute(
                        'teamhub.page.index'
                    ));
                }
                return $notification;
            }

            // v4.8.18 — file reviews. Four subjects, all rendered through
            // $languageCode like `message_comment` above rather than in
            // hard-coded English like the oldest cases in this file.
            //
            // `file_review_closed` is the one that carries weight beyond
            // courtesy: a reviewer who never completed loses the item from
            // My Work the moment the requester closes, and this is the only
            // thing that tells them it happened. See FileReviewWorkProvider.
            case 'file_review_requested':
            case 'file_review_completed':
            case 'file_review_all_done':
            case 'file_review_closed': {
                $params    = $notification->getSubjectParameters();
                $l         = $this->l10nFactory->get('teamhub', $languageCode);
                $actorName = $params['actor'] ?? $l->t('Someone');
                $fileName  = (string)($params['file'] ?? '');
                $teamName  = $params['team'] ?? $l->t('a team');

                // A review always has a file name — it is snapshotted on the
                // row precisely so it survives the file being deleted — but a
                // notification that renders an empty gap would be worse than
                // one that says "a file", so the fallback stays.
                if ($fileName === '') {
                    $fileName = $l->t('a file');
                }

                $richParams = [
                    'actor' => [
                        'type' => 'user',
                        'id'   => $params['actorId'] ?? $actorName,
                        'name' => $actorName,
                    ],
                    'file' => [
                        'type' => 'highlight',
                        'id'   => (string)($params['fileId'] ?? $fileName),
                        'name' => $fileName,
                    ],
                    'team' => [
                        'type' => 'highlight',
                        'id'   => $params['teamId'] ?? $teamName,
                        'name' => $teamName,
                    ],
                ];

                switch ($notification->getSubject()) {
                    case 'file_review_requested':
                        // TRANSLATORS: {actor} is a person, {file} is a file name — they want you to review that file
                        $notification->setRichSubject($l->t('{actor} asked you to review {file}'), $richParams);
                        $notification->setParsedSubject(
                            $l->t('%1$s asked you to review %2$s', [$actorName, $fileName]),
                        );
                        break;

                    case 'file_review_completed':
                        // TRANSLATORS: {actor} is a person who finished reviewing {file}, a file name
                        $notification->setRichSubject($l->t('{actor} completed the review of {file}'), $richParams);
                        $notification->setParsedSubject(
                            $l->t('%1$s completed the review of %2$s', [$actorName, $fileName]),
                        );
                        break;

                    case 'file_review_all_done':
                        // TRANSLATORS: every reviewer has now finished; {file} is a file name
                        $notification->setRichSubject($l->t('All reviews of {file} are complete'), $richParams);
                        $notification->setParsedSubject(
                            $l->t('All reviews of %s are complete', [$fileName]),
                        );
                        break;

                    default:
                        // TRANSLATORS: {actor} is the person who asked for the review and has now ended it; {file} is a file name
                        $notification->setRichSubject($l->t('{actor} closed the review of {file}'), $richParams);
                        $notification->setParsedSubject(
                            $l->t('%1$s closed the review of %2$s', [$actorName, $fileName]),
                        );
                        break;
                }

                // The team is the context that makes a file name mean
                // something when two teams both have a "Budget.xlsx".
                $notification->setRichMessage('{team}', ['team' => $richParams['team']]);
                $notification->setParsedMessage($teamName);

                $notification->setIcon($this->urlGenerator->getAbsoluteURL(
                    $this->urlGenerator->imagePath('teamhub', 'app.svg')
                ));
                // FileReviewService sets a ?mywork link so the bell lands on
                // the queue the item lives in.
                if (!$notification->getLink()) {
                    $notification->setLink($this->urlGenerator->linkToRouteAbsolute(
                        'teamhub.page.index'
                    ));
                }
                return $notification;
            }

            // v4.10.1 — the team-space reconcile pass talking to Nextcloud
            // administrators (TeamSpaceReconcileService). Three subjects, one
            // shape: the team highlighted, a sentence of what happened, and a
            // link that depends on the licence — My Work carries the item with
            // the procedure on a licensed instance, the docs page carries it
            // everywhere else. Per-recipient language, like every case here
            // that reaches a person.
            case 'teamspace_shared_folder':
            case 'teamspace_shares_removed':
            case 'teamspace_conflict':
            case 'teamspace_task_assigned':
            case 'teamspace_task_completed': {
                $params   = $notification->getSubjectParameters();
                $l        = $this->l10nFactory->get('teamhub', $languageCode);
                $teamName = (string)($params['teamName'] ?? $l->t('a team'));
                $teamId   = (string)($params['teamId'] ?? '');
                $team     = ['type' => 'highlight', 'id' => $teamId !== '' ? $teamId : $teamName, 'name' => $teamName];

                switch ($notification->getSubject()) {
                    case 'teamspace_shared_folder':
                        $shared = (string)($params['sharedFolder'] ?? '');
                        $space  = (string)($params['spaceName'] ?? '');
                        $notification->setRichSubject($l->t('{team} still uses a shared folder'), ['team' => $team]);
                        $notification->setParsedSubject($l->t('%s still uses a shared folder', [$teamName]));
                        $notification->setParsedMessage($l->t(
                            'Nextcloud 35 gives every team a team space. TeamHub created the team space "%1$s" next to the shared folder "%2$s". Ask the team owner to move the files into the team space, connect it, and disconnect the shared folder.',
                            [$space, $shared],
                        ));
                        break;
                    case 'teamspace_shares_removed':
                        $folder  = (string)($params['folderName'] ?? '');
                        $removed = (string)($params['removed'] ?? '');
                        $count   = (int)($params['count'] ?? 0);
                        $notification->setRichSubject($l->t('The team folder of {team} is now a team space'), ['team' => $team]);
                        $notification->setParsedSubject($l->t('The team folder of %s is now a team space', [$teamName]));
                        $notification->setParsedMessage($l->t(
                            'A team space belongs to its team only. Access to "%1$s" was removed for %2$s: %3$s.',
                            [$folder, $l->n('%n group or team', '%n groups or teams', $count), $removed],
                        ));
                        break;
                    case 'teamspace_task_assigned': {
                        // To the team owner: a Nextcloud administrator handed
                        // them the move. The optional note is the body.
                        $adminName = (string)($params['adminName'] ?? $l->t('An administrator'));
                        $adminUid  = (string)($params['adminUid'] ?? $adminName);
                        $note      = (string)($params['note'] ?? '');
                        $notification->setRichSubject($l->t('{admin} asks you to move {team} into its team space'), [
                            'admin' => ['type' => 'user', 'id' => $adminUid, 'name' => $adminName],
                            'team'  => $team,
                        ]);
                        $notification->setParsedSubject($l->t('%1$s asks you to move %2$s into its team space', [$adminName, $teamName]));
                        $notification->setParsedMessage($note !== ''
                            ? $note
                            : $l->t('The steps are on the task in My Work → Team admin. Press Complete there when the files are moved and the shared folder is disconnected.'));
                        break;
                    }
                    case 'teamspace_task_completed': {
                        $ownerName = (string)($params['ownerName'] ?? $l->t('The team owner'));
                        $ownerUid  = (string)($params['ownerUid'] ?? $ownerName);
                        $notification->setRichSubject($l->t('{owner} moved {team} into its team space'), [
                            'owner' => ['type' => 'user', 'id' => $ownerUid, 'name' => $ownerName],
                            'team'  => $team,
                        ]);
                        $notification->setParsedSubject($l->t('%1$s moved %2$s into its team space', [$ownerName, $teamName]));
                        $notification->setParsedMessage($l->t('The task was reported done. Check the team and close the row in My Work → Administration.'));
                        break;
                    }
                    default:
                        $space  = (string)($params['spaceName'] ?? '');
                        $folder = (string)($params['folderName'] ?? '');
                        $notification->setRichSubject($l->t('{team} has two folders with content'), ['team' => $team]);
                        $notification->setParsedSubject($l->t('%s has two folders with content', [$teamName]));
                        $notification->setParsedMessage($l->t(
                            'The team space "%1$s" and the team folder "%2$s" both contain files, so TeamHub did not merge them. Move the files into one of them and disconnect or delete the other.',
                            [$space, $folder],
                        ));
                        break;
                }

                $notification->setIcon($this->urlGenerator->getAbsoluteURL(
                    $this->urlGenerator->imagePath('teamhub', 'app.svg')
                ));
                $licensed = (int)($params['licensed'] ?? 0) === 1;
                $notification->setLink($licensed
                    ? $this->urlGenerator->linkToRouteAbsolute('teamhub.page.index') . '?mywork'
                    : \OCA\TeamHub\Service\TeamSpaceReconcileService::DOCS_URL);
                return $notification;
            }

            // v4.11.15 — a task handed to a colleague, and that task coming
            // back finished (TaskNotificationService). Two subjects and no
            // more: a task somebody wrote for themselves or for the whole team
            // has no other party, so nothing is sent for it. Both link to My
            // Work, because that is where the row is and the row is the
            // workflow — the bell is only how you learn it appeared.
            case 'task_assigned':
            case 'task_completed': {
                $params    = $notification->getSubjectParameters();
                $l         = $this->l10nFactory->get('teamhub', $languageCode);
                $teamName  = (string)($params['teamName'] ?? '');
                $teamId    = (string)($params['teamId'] ?? '');
                $taskTitle = (string)($params['taskTitle'] ?? $l->t('a task'));
                $actorName = (string)($params['actorName'] ?? $l->t('A colleague'));
                $actorUid  = (string)($params['actorUid'] ?? $actorName);
                $actor     = ['type' => 'user', 'id' => $actorUid, 'name' => $actorName];
                $team      = [
                    'type' => 'highlight',
                    'id'   => $teamId !== '' ? $teamId : $teamName,
                    'name' => $teamName !== '' ? $teamName : $l->t('a team'),
                ];

                if ($notification->getSubject() === 'task_assigned') {
                    $notification->setRichSubject($l->t('{actor} gave you a task in {team}'), [
                        'actor' => $actor, 'team' => $team,
                    ]);
                    $notification->setParsedSubject($l->t('%1$s gave you a task in %2$s', [$actorName, $teamName]));

                    $dueAt = (int)($params['dueAt'] ?? 0);
                    $notification->setParsedMessage($dueAt > 0
                        ? $l->t('%1$s: due %2$s. It is in My Work → Tasks, where you can tick it off.', [
                            $taskTitle,
                            $this->l10nFactory->get('teamhub', $languageCode)
                                ->l('date', new \DateTime('@' . $dueAt)),
                        ])
                        : $l->t('%s: it is in My Work → Tasks, where you can tick it off.', [$taskTitle]));
                } else {
                    $notification->setRichSubject($l->t('{actor} completed a task you asked for'), [
                        'actor' => $actor, 'team' => $team,
                    ]);
                    $notification->setParsedSubject($l->t('%s completed a task you asked for', [$actorName]));
                    $notification->setParsedMessage($l->t('%s is done.', [$taskTitle]));
                }

                $notification->setIcon($this->urlGenerator->getAbsoluteURL(
                    $this->urlGenerator->imagePath('teamhub', 'app.svg')
                ));
                $notification->setLink(
                    $this->urlGenerator->linkToRouteAbsolute('teamhub.page.index') . '?mywork'
                );
                return $notification;
            }

            // v4.11.18 — the decision review cycle
            // (DecisionReviewNotificationService). Three subjects: a member
            // asked for a review, a review period fell due, and a review a
            // member asked for was answered. All three link to My Work,
            // because the row there is the workflow and carries the actions —
            // the bell is only how you learn it appeared.
            case 'decision_review_requested':
            case 'decision_review_due':
            case 'decision_review_completed': {
                $params   = $notification->getSubjectParameters();
                $l        = $this->l10nFactory->get('teamhub', $languageCode);
                $question = (string)($params['question'] ?? '');
                if ($question === '') {
                    $question = $l->t('a decision');
                }
                $category  = (string)($params['category'] ?? '');
                $actorName = (string)($params['actorName'] ?? '');
                $actorUid  = (string)($params['actorUid'] ?? $actorName);
                if ($actorName === '') {
                    $actorName = $l->t('A colleague');
                }
                $actor    = ['type' => 'user', 'id' => $actorUid !== '' ? $actorUid : $actorName, 'name' => $actorName];
                $subjectK = $notification->getSubject();

                if ($subjectK === 'decision_review_requested') {
                    // TRANSLATORS: notification — a team member asked the approvers to review an approved decision
                    $notification->setRichSubject($l->t('{actor} asked for a review of a decision'), [
                        'actor' => $actor,
                    ]);
                    $notification->setParsedSubject($l->t('%s asked for a review of a decision', [$actorName]));
                    $notification->setParsedMessage($category !== ''
                        // TRANSLATORS: notification body — %1$s is the decision, %2$s its category
                        ? $l->t('%1$s (%2$s). You are an approver for it. The review is in My Work.', [$question, $category])
                        : $l->t('%s. You are an approver for it. The review is in My Work.', [$question]));
                } elseif ($subjectK === 'decision_review_due') {
                    // TRANSLATORS: notification — a decision's review period has come round
                    $notification->setRichSubject($l->t('A decision is due for review'));
                    $notification->setParsedSubject($l->t('A decision is due for review'));

                    $dueAt = (int)($params['dueAt'] ?? 0);
                    $notification->setParsedMessage($dueAt > 0
                        // TRANSLATORS: notification body — %1$s is the decision, %2$s the date the review falls due
                        ? $l->t('%1$s: due %2$s. Keep it or archive it from My Work.', [
                            $question,
                            $l->l('date', new \DateTime('@' . $dueAt)),
                        ])
                        : $l->t('%s: keep it or archive it from My Work.', [$question]));
                } else {
                    $archived = (string)($params['outcome'] ?? '') === 'archived';
                    // TRANSLATORS: notification — an approver answered the review this person asked for
                    $notification->setRichSubject($l->t('{actor} answered your review request'), [
                        'actor' => $actor,
                    ]);
                    $notification->setParsedSubject($l->t('%s answered your review request', [$actorName]));
                    $notification->setParsedMessage($archived
                        // TRANSLATORS: notification body — %s is the decision
                        ? $l->t('%s has been archived.', [$question])
                        : $l->t('%s still stands.', [$question]));
                }

                $notification->setIcon($this->urlGenerator->getAbsoluteURL(
                    $this->urlGenerator->imagePath('teamhub', 'app.svg')
                ));
                $notification->setLink(
                    $this->urlGenerator->linkToRouteAbsolute('teamhub.page.index') . '?mywork'
                );
                return $notification;
            }

            // v4.10.50 — teams made outside TeamHub (TeamAdoptionService). The
            // notification is the fallback, never the workflow: it is sent
            // only where no request carries the answer — to the
            // administrators when the grid is the only place (no licence),
            // and to the owner when their team was accepted by itself or
            // decided in the grid without a request.
            case 'team_adoption_pending':
            case 'team_adoption_accepted':
            case 'team_adoption_declined': {
                $params   = $notification->getSubjectParameters();
                $l        = $this->l10nFactory->get('teamhub', $languageCode);
                $teamName = (string)($params['teamName'] ?? '');
                if ($teamName === '') {
                    $teamName = $l->t('a team');
                }
                $team = ['type' => 'highlight', 'id' => $notification->getObjectId(), 'name' => $teamName];

                switch ($notification->getSubject()) {
                    case 'team_adoption_pending':
                        // TRANSLATORS: notification to Nextcloud administrators; {team} is a team somebody made outside TeamHub
                        $notification->setRichSubject($l->t('{team} was made outside TeamHub'), ['team' => $team]);
                        $notification->setParsedSubject($l->t('%s was made outside TeamHub', [$teamName]));
                        $notification->setParsedMessage($l->t('Accept it with a template and a policy, or decline it, in Admin → TeamHub → Import/Export.'));
                        try {
                            $notification->setLink($this->urlGenerator->linkToRouteAbsolute(
                                'settings.AdminSettings.index',
                                ['section' => 'teamhub']
                            ) . '#team-adoption');
                        } catch (\Throwable $e) {
                            $notification->setLink($this->urlGenerator->linkToRouteAbsolute('teamhub.page.index'));
                        }
                        break;
                    case 'team_adoption_accepted':
                        // TRANSLATORS: notification to a team's owner; {team} is their team, now shown in TeamHub
                        $notification->setRichSubject($l->t('{team} is now in TeamHub'), ['team' => $team]);
                        $notification->setParsedSubject($l->t('%s is now in TeamHub', [$teamName]));
                        $notification->setLink($this->urlGenerator->linkToRouteAbsolute('teamhub.page.index')
                            . '?team=' . rawurlencode($notification->getObjectId()));
                        break;
                    default:
                        $reason = (string)($params['reason'] ?? '');
                        // TRANSLATORS: notification to a team's owner; {team} is their team, which will not be shown in TeamHub
                        $notification->setRichSubject($l->t('{team} was not added to TeamHub'), ['team' => $team]);
                        $notification->setParsedSubject($l->t('%s was not added to TeamHub', [$teamName]));
                        if ($reason !== '') {
                            $notification->setParsedMessage($reason);
                        }
                        break;
                }

                $notification->setIcon($this->urlGenerator->getAbsoluteURL(
                    $this->urlGenerator->imagePath('teamhub', 'app.svg')
                ));
                return $notification;
            }

            case 'license_over_seats':
                // Fired by LicenseExpiryNotificationJob when unique-team-member
                // count first crosses the licensed seat cap. Same notification
                // pushes on every transition from under → over so extending the
                // license doesn't require re-firing manually.
                $params = $notification->getSubjectParameters();
                $used   = (int)($params['seatsUsed'] ?? 0);
                $cap    = (int)($params['seatCap']   ?? 0);
                $lockAt = (int)($params['seatLockAt'] ?? (int)ceil($cap * 1.2));

                $notification->setRichSubject(
                    'TeamHub license is over its seat cap ({used} of {cap})',
                    [
                        'used' => ['type' => 'highlight', 'id' => 'used', 'name' => (string)$used],
                        'cap'  => ['type' => 'highlight', 'id' => 'cap',  'name' => (string)$cap],
                    ]
                );
                $notification->setParsedSubject(
                    'TeamHub license is over its seat cap (' . $used . ' of ' . $cap . ')'
                );
                $notification->setRichMessage(
                    'Upgrade the license or reduce unique team members. Advanced-team creation and writes lock at ' . $lockAt . ' users.',
                    []
                );
                $notification->setIcon($this->urlGenerator->getAbsoluteURL(
                    $this->urlGenerator->imagePath('teamhub', 'app.svg')
                ));
                try {
                    $notification->setLink($this->urlGenerator->linkToRouteAbsolute(
                        'settings.AdminSettings.index',
                        ['section' => 'teamhub']
                    ));
                } catch (\Throwable $e) {
                    $notification->setLink($this->urlGenerator->linkToRouteAbsolute('teamhub.page.index'));
                }
                return $notification;

            case 'morning_briefing': {
                // v4.21.48 (DESIGN §2.311) — the 07:00 briefing from
                // MorningBriefingService: Today's numbers, each sentence left
                // out when its number is zero, and a link to Today.
                $params = $notification->getSubjectParameters();
                $l      = $this->l10nFactory->get('teamhub', $languageCode);
                $action = max(0, (int)($params['action'] ?? 0));
                $due    = max(0, (int)($params['due'] ?? 0));
                $unread = max(0, (int)($params['unread'] ?? 0));

                $parts = [];
                if ($action > 0) {
                    // TRANSLATORS: morning notification; tasks, approvals and requests that wait for this person
                    $parts[] = $l->n('%n item needs your action.', '%n items need your action.', $action);
                }
                if ($due > 0) {
                    // TRANSLATORS: morning notification; work with a deadline today
                    $parts[] = $l->n('%n item is due today.', '%n items are due today.', $due);
                }
                if ($unread > 0) {
                    // TRANSLATORS: morning notification; team messages this person has not read yet
                    $parts[] = $l->n('%n unread message.', '%n unread messages.', $unread);
                }
                // TRANSLATORS: title of the morning notification that sums up what needs this person today
                $subject = $l->t('Today in TeamHub');
                $body    = implode(' ', $parts);

                $notification->setRichSubject($subject, []);
                $notification->setParsedSubject($subject);
                if ($body !== '') {
                    $notification->setRichMessage($body, []);
                    $notification->setParsedMessage($body);
                }
                $notification->setIcon($this->urlGenerator->getAbsoluteURL(
                    $this->urlGenerator->imagePath('teamhub', 'app.svg')
                ));
                // `?today` opens the Today home screen (PAGE_WORDS in src/lib/pageLink.js).
                $notification->setLink($this->urlGenerator->linkToRouteAbsolute('teamhub.page.index') . '?today');
                return $notification;
            }

            case 'license_trial_two_weeks':
            case 'license_expiring_trial':
                // v4.21.9 — the two notices of the six-week trial
                // (docs/licensing-model-2026-12.md), to every Nextcloud
                // administrator: week four (two weeks left, what the free
                // product keeps) and week five (contact sales). In the
                // recipient's language, unlike the paid notice below.
                $params = $notification->getSubjectParameters();
                $days   = max(0, (int)($params['daysRemaining'] ?? 0));
                $l      = $this->l10nFactory->get('teamhub', $languageCode);

                $subject = $l->n('Your TeamHub trial ends in %n day', 'Your TeamHub trial ends in %n days', $days);
                $body = $notification->getSubject() === 'license_trial_two_weeks'
                    // TRANSLATORS: sent to Nextcloud administrators two weeks before the automatic TeamHub trial ends.
                    ? $l->t('After the trial, TeamHub continues as the free version: teams with Deck, Talk, Files and Calendar. Licensed modules are hidden, and their data is kept until a license is installed.')
                    // TRANSLATORS: sent to Nextcloud administrators one week before the TeamHub trial ends.
                    : $l->t('To keep the full product, request a quote or contact sales from the License tab in the TeamHub administration settings. Without a license, licensed modules are hidden when the trial ends; their data is kept.');

                $notification->setRichSubject($subject, []);
                $notification->setParsedSubject($subject);
                $notification->setRichMessage($body, []);
                $notification->setParsedMessage($body);
                $notification->setIcon($this->urlGenerator->getAbsoluteURL(
                    $this->urlGenerator->imagePath('teamhub', 'app.svg')
                ));
                try {
                    $notification->setLink($this->urlGenerator->linkToRouteAbsolute(
                        'settings.AdminSettings.index',
                        ['section' => 'teamhub']
                    ));
                } catch (\Throwable $e) {
                    $notification->setLink($this->urlGenerator->linkToRouteAbsolute('teamhub.page.index'));
                }
                return $notification;

            case 'license_expiring_paid':
                // Fired by LicenseExpiryNotificationJob. Both variants share
                // the same shape and target audience; the copy differs so
                // "your paid entitlement ends in N days" reads distinctly
                // from "your trial ends in N days".
                $params = $notification->getSubjectParameters();
                $days   = (int)($params['daysRemaining'] ?? 0);
                $isTrial = $notification->getSubject() === 'license_expiring_trial';

                $rich = $isTrial
                    ? 'Your TeamHub trial ends in {days} days'
                    : 'Your TeamHub license paid entitlement ends in {days} days';
                $plain = $isTrial
                    ? 'Your TeamHub trial ends in ' . $days . ' days'
                    : 'Your TeamHub license paid entitlement ends in ' . $days . ' days';

                $notification->setRichSubject($rich, [
                    'days' => [
                        'type' => 'highlight',
                        'id'   => (string)$days,
                        'name' => (string)$days,
                    ],
                ]);
                $notification->setParsedSubject($plain);

                $notification->setRichMessage(
                    $isTrial
                        ? 'Install a paid license from your TeamHub admin panel to keep using Advanced features after the trial ends.'
                        : 'Renew your TeamHub license from your admin panel — after the paid entitlement ends the license enters its grace period, then Advanced features lock.',
                    []
                );

                $notification->setIcon($this->urlGenerator->getAbsoluteURL(
                    $this->urlGenerator->imagePath('teamhub', 'app.svg')
                ));
                // Deep-link to the License tab of TeamHub admin settings.
                // Falls back to the app root if the settings route isn't
                // resolvable — the licensing tab is discoverable from there.
                try {
                    $notification->setLink($this->urlGenerator->linkToRouteAbsolute(
                        'settings.AdminSettings.index',
                        ['section' => 'teamhub']
                    ));
                } catch (\Throwable $e) {
                    $notification->setLink($this->urlGenerator->linkToRouteAbsolute('teamhub.page.index'));
                }
                return $notification;

            case 'license_report_overdue':
                // v4.13.30 — the member-reporting ladder (DESIGN §2.203).
                // Fired by LicenseExpiryNotificationJob, once per rung.
                //
                // Unlike the two licence subjects above, this one goes
                // through l10nFactory in the recipient's own language, per
                // CLAUDE.md § PHP standards. Those two predate the rule and
                // still emit English literals; a new surface should not copy
                // that debt even while it sits next to it.
                $params  = $notification->getSubjectParameters();
                $state   = (string)($params['reportState'] ?? 'due');
                $days    = (int)($params['overdueDays'] ?? 0);
                $lockAt  = (int)($params['lockAt'] ?? 0);
                $l       = $this->l10nFactory->get('teamhub', $languageCode);

                // The three rungs say different things, and the escalation is
                // the point: a nudge, then a date, then what has stopped.
                if ($state === 'locked') {
                    $rich  = $l->t('TeamHub Advanced features are locked: no member report sent');
                    $body  = $l->n(
                        'No member count has reached the licensing service for %n day, so this licence cannot be honoured. Existing Advanced teams still work read-only.',
                        'No member count has reached the licensing service for %n days, so this licence cannot be honoured. Existing Advanced teams still work read-only.',
                        $days,
                    );
                } elseif ($state === 'overdue') {
                    $rich = $l->t('TeamHub member report overdue: action needed');
                    $body = $lockAt > 0
                        ? $l->t('No member count has reached the licensing service for %1$d days. If none arrives, Advanced features lock on %2$s.', [
                            $days,
                            $l->l('date', new \DateTime('@' . $lockAt)),
                        ])
                        : $l->n(
                            'No member count has reached the licensing service for %n day.',
                            'No member count has reached the licensing service for %n days.',
                            $days,
                        );
                } else {
                    $rich = $l->t('TeamHub member report not sent');
                    $body = $l->n(
                        'No member count has reached the licensing service for %n day. Check that this server can reach it, then send a report from the License tab.',
                        'No member count has reached the licensing service for %n days. Check that this server can reach it, then send a report from the License tab.',
                        $days,
                    );
                }

                $notification->setRichSubject($rich, []);
                $notification->setParsedSubject($rich);
                $notification->setRichMessage($body, []);
                $notification->setParsedMessage($body);
                $notification->setIcon($this->urlGenerator->getAbsoluteURL(
                    $this->urlGenerator->imagePath('teamhub', 'app.svg')
                ));
                try {
                    $notification->setLink($this->urlGenerator->linkToRouteAbsolute(
                        'settings.AdminSettings.index',
                        ['section' => 'teamhub']
                    ));
                } catch (\Throwable $e) {
                    $notification->setLink($this->urlGenerator->linkToRouteAbsolute('teamhub.page.index'));
                }
                return $notification;

            // v4.10.14 — WorkflowHub. One shape for the five subjects: the
            // workflow's title and the step's label come from the definition
            // in the recipient's language; the note or reason is the body;
            // the link is the app (no workflow surface exists yet). Per
            // recipient language, like every case here that reaches a person.
            case 'workflow_step_available':
            case 'workflow_status_requested':
            case 'workflow_information_requested':
            case 'workflow_information_provided':
            case 'workflow_ended':
            // v4.10.20 - a service agent handed a request to this person.
            case 'workflow_step_assigned':
            // v4.11.0 - a message on a service request.
            case 'workflow_message':
            // v4.20.58 - approvals on a service request.
            case 'workflow_approval_requested':
            case 'workflow_approval_answered':
            // v4.20.68 - a step past its deadline.
            case 'workflow_step_overdue':
                return $this->prepareWorkflow($notification, $languageCode);

            // v4.20.62 — a notice a service sends (WorkflowNoticeService). The
            // words are the team's own; it links to the request only for
            // somebody who could open it when it was sent.
            case 'service_notice': {
                $params = $notification->getSubjectParameters();
                $l      = $this->l10nFactory->get('teamhub', $languageCode);
                // TRANSLATORS: %1$s is the name of a service, %2$s the requester's own one-line summary
                $notification->setParsedSubject($l->t('%1$s: %2$s', [(string)($params['service'] ?? ''), (string)($params['subject'] ?? '')]));
                if (trim((string)($params['text'] ?? '')) !== '') {
                    $notification->setParsedMessage((string)$params['text']);
                }
                $notification->setIcon($this->urlGenerator->getAbsoluteURL(
                    $this->urlGenerator->imagePath('teamhub', 'app.svg')
                ));
                if (($params['open'] ?? '') === '1') {
                    $notification->setLink($this->urlGenerator->linkToRouteAbsolute('teamhub.page.index', ['mywork' => '1']));
                }
                return $notification;
            }

            // v4.14.8 — the roster tells the person it is about
            // (RosterNotificationService, DESIGN §2.250).
            case 'roster_published':
            case 'roster_withdrawn':
            case 'roster_assigned':
            case 'roster_unassigned':
            case 'roster_shift_removed':
            case 'roster_role_changed':
            case 'roster_handover_taken':
                return $this->prepareRoster($notification, $languageCode);

            default:
                throw new UnknownNotificationException('Unknown subject');
        }
    }

    /**
     * The seven roster notices. Every sentence is built here, in the
     * recipient's language, from the facts the service recorded; dates are
     * floating and formatted at noon so no timezone moves them a day
     * (DESIGN §2.4, §2.236). The link opens the team on its Roster tab.
     */
    private function prepareRoster(INotification $notification, string $languageCode): INotification {
        $params = $notification->getSubjectParameters();
        $l      = $this->l10nFactory->get('teamhub', $languageCode);
        $team   = (string)($params['teamName'] ?? '');
        $teamId = (string)($params['teamId'] ?? '');
        $actor  = (string)($params['actorName'] ?? '');
        $shift  = is_array($params['shift'] ?? null) ? $params['shift'] : [];
        $label  = (string)($shift['label'] ?? '');

        $date = static function (string $iso) use ($l): string {
            try {
                return (string)$l->l('date', new \DateTime($iso . ' 12:00:00'));
            } catch (\Throwable) {
                return $iso;
            }
        };
        $hours = static function (array $s) use ($l): string {
            $start = (string)($s['start'] ?? '');
            $end   = (string)($s['end'] ?? '');
            return ($start !== '' && $end !== '') ? $l->t('%1$s to %2$s', [$start, $end]) : '';
        };

        $anchor = (string)($params['from'] ?? ($shift['date'] ?? ''));

        switch ($notification->getSubject()) {
            case 'roster_published': {
                $notification->setParsedSubject($l->t('Your shifts for %1$s to %2$s in %3$s are published', [
                    $date((string)($params['from'] ?? '')), $date((string)($params['to'] ?? '')), $team,
                ]));
                $lines  = [];
                $listed = is_array($params['shifts'] ?? null) ? $params['shifts'] : [];
                foreach ($listed as $s) {
                    if (!is_array($s)) {
                        continue;
                    }
                    // TRANSLATORS: one line of a week's shifts in a notification. %1$s date, %2$s role or shift name, %3$s the hours ("07:00 to 15:00")
                    $lines[] = $l->t('%1$s: %2$s, %3$s', [$date((string)($s['date'] ?? '')), (string)($s['label'] ?? ''), $hours($s)]);
                }
                $more = (int)($params['count'] ?? 0) - count($lines);
                if ($more > 0) {
                    $lines[] = $l->n('And %n more shift on the roster.', 'And %n more shifts on the roster.', $more);
                }
                if ($lines !== []) {
                    $notification->setParsedMessage(implode("\n", $lines));
                }
                break;
            }
            case 'roster_withdrawn':
                $notification->setParsedSubject($l->t('The roster for %1$s to %2$s in %3$s is back in draft', [
                    $date((string)($params['from'] ?? '')), $date((string)($params['to'] ?? '')), $team,
                ]));
                $notification->setParsedMessage($l->t('Your shifts in that week may still change. You will be told when it is published again.'));
                break;
            case 'roster_assigned':
                $notification->setParsedSubject($l->t('%1$s put you on %2$s on %3$s in %4$s', [
                    $actor, $label, $date((string)($shift['date'] ?? '')), $team,
                ]));
                // Nextcloud refuses an empty message, and a removed shift
                // type has no hours to give.
                if ($hours($shift) !== '') {
                    $notification->setParsedMessage($hours($shift));
                }
                break;
            case 'roster_unassigned':
                $notification->setParsedSubject($l->t('%1$s took you off %2$s on %3$s in %4$s', [
                    $actor, $label, $date((string)($shift['date'] ?? '')), $team,
                ]));
                break;
            case 'roster_shift_removed':
                $notification->setParsedSubject($l->t('%1$s on %2$s in %3$s was removed from the roster', [
                    $label, $date((string)($shift['date'] ?? '')), $team,
                ]));
                break;
            case 'roster_role_changed':
                $notification->setParsedSubject($l->t('Your shift on %1$s in %2$s is now %3$s', [
                    $date((string)($shift['date'] ?? '')), $team, $label,
                ]));
                $notification->setParsedMessage($l->t('It was %s.', [(string)($shift['oldLabel'] ?? '')]));
                break;
            case 'roster_handover_taken':
                $notification->setParsedSubject($l->t('%1$s took over your %2$s shift on %3$s', [
                    $actor, $label, $date((string)($shift['date'] ?? '')),
                ]));
                break;
        }

        $notification->setIcon($this->urlGenerator->getAbsoluteURL(
            $this->urlGenerator->imagePath('teamhub', 'app.svg')
        ));
        $notification->setLink($this->urlGenerator->linkToRouteAbsolute('teamhub.page.index', array_filter([
            'team'   => $teamId,
            'roster' => $anchor,
        ], static fn (string $v): bool => $v !== '')));

        return $notification;
    }

    private function prepareWorkflow(INotification $notification, string $languageCode): INotification {
        $params     = $notification->getSubjectParameters();
        $l          = $this->l10nFactory->get('teamhub', $languageCode);
        $key        = (string)($params['definitionKey'] ?? '');
        $data       = is_array($params['data'] ?? null) ? $params['data'] : [];
        $definition = $key !== '' ? $this->workflowDefinitions->get($key) : null;
        $title      = $definition !== null ? $definition->getTitle($l, $data) : $key;
        $stepKey    = (string)($params['stepKey'] ?? '');
        $stepLabel  = ($definition !== null && $stepKey !== '' ? $definition->getStepLabel($l, $stepKey) : null)
            ?? (string)($params['stepLabel'] ?? $stepKey);
        $actorUid   = (string)($params['actorUid'] ?? '');
        $actorName  = (string)($params['actorName'] ?? $actorUid);
        $note       = trim((string)($params['note'] ?? ''));
        $workflow   = ['type' => 'highlight', 'id' => (string)($params['instanceId'] ?? $title), 'name' => $title];
        $actor      = ['type' => 'user', 'id' => $actorUid !== '' ? $actorUid : $actorName, 'name' => $actorName];

        switch ($notification->getSubject()) {
            case 'workflow_step_available':
                $notification->setRichSubject($l->t('{workflow}: the step "{step}" is waiting for you'), [
                    'workflow' => $workflow,
                    'step'     => ['type' => 'highlight', 'id' => $stepKey, 'name' => $stepLabel],
                ]);
                $notification->setParsedSubject($l->t('%1$s: the step "%2$s" is waiting for you', [$title, $stepLabel]));
                if ($actorName !== '') {
                    $notification->setParsedMessage($l->t('Handed over by %s.', [$actorName]));
                }
                break;
            case 'workflow_step_overdue':
                // TRANSLATORS: {workflow} is a service request, {step} the name of the step in it that is past its deadline
                $notification->setRichSubject($l->t('{workflow}: the step "{step}" is past its deadline'), [
                    'workflow' => $workflow,
                    'step'     => ['type' => 'highlight', 'id' => $stepKey, 'name' => $stepLabel],
                ]);
                // TRANSLATORS: %1$s is a service request, %2$s the name of the step in it that is past its deadline
                $notification->setParsedSubject($l->t('%1$s: the step "%2$s" is past its deadline', [$title, $stepLabel]));
                break;
            case 'workflow_step_assigned':
                // TRANSLATORS: {actor} is the agent who handed the request over, {workflow} the request's title
                $notification->setRichSubject($l->t('{actor} assigned {workflow} to you'), ['actor' => $actor, 'workflow' => $workflow]);
                $notification->setParsedSubject($l->t('%1$s assigned %2$s to you', [$actorName, $title]));
                $notification->setParsedMessage($l->t('The step "%s" is yours now.', [$stepLabel]));
                break;
            case 'workflow_status_requested':
                $notification->setRichSubject($l->t('{actor} asks for a status update on {workflow}'), ['actor' => $actor, 'workflow' => $workflow]);
                $notification->setParsedSubject($l->t('%1$s asks for a status update on %2$s', [$actorName, $title]));
                $notification->setParsedMessage($note !== '' ? $note : $l->t('The step "%s" is waiting for you.', [$stepLabel]));
                break;
            case 'workflow_information_requested':
                $notification->setRichSubject($l->t('{actor} needs information for {workflow}'), ['actor' => $actor, 'workflow' => $workflow]);
                $notification->setParsedSubject($l->t('%1$s needs information for %2$s', [$actorName, $title]));
                $notification->setParsedMessage($note);
                break;
            case 'workflow_information_provided':
                $notification->setRichSubject($l->t('{actor} answered on {workflow}'), ['actor' => $actor, 'workflow' => $workflow]);
                $notification->setParsedSubject($l->t('%1$s answered on %2$s', [$actorName, $title]));
                $notification->setParsedMessage($note);
                break;
            case 'workflow_message':
                // TRANSLATORS: {actor} wrote a message on the service request {workflow}
                $notification->setRichSubject($l->t('{actor} sent a message on {workflow}'), ['actor' => $actor, 'workflow' => $workflow]);
                $notification->setParsedSubject($l->t('%1$s sent a message on %2$s', [$actorName, $title]));
                $notification->setParsedMessage($note);
                break;
            case 'workflow_approval_requested':
                // TRANSLATORS: {actor} asks the recipient to approve the service request {workflow}
                $notification->setRichSubject($l->t('{actor} asks for your approval of {workflow}'), ['actor' => $actor, 'workflow' => $workflow]);
                $notification->setParsedSubject($l->t('%1$s asks for your approval of %2$s', [$actorName, $title]));
                $notification->setParsedMessage($note);
                break;
            case 'workflow_approval_answered':
                if (($params['approved'] ?? '') === '1') {
                    // TRANSLATORS: {actor} gave the approval the recipient asked for on the service request {workflow}
                    $notification->setRichSubject($l->t('{actor} approved {workflow}'), ['actor' => $actor, 'workflow' => $workflow]);
                    $notification->setParsedSubject($l->t('%1$s approved %2$s', [$actorName, $title]));
                } else {
                    // TRANSLATORS: {actor} refused the approval the recipient asked for on the service request {workflow}; the request itself goes on
                    $notification->setRichSubject($l->t('{actor} did not approve {workflow}'), ['actor' => $actor, 'workflow' => $workflow]);
                    $notification->setParsedSubject($l->t('%1$s did not approve %2$s', [$actorName, $title]));
                }
                $notification->setParsedMessage($note);
                break;
            default: {
                $outcome = (string)($params['outcome'] ?? '');
                switch ($outcome) {
                    case 'completed':
                        $rich = $l->t('{workflow} was completed');
                        $flat = $l->t('%s was completed', [$title]);
                        break;
                    case 'rejected':
                        $rich = $l->t('{workflow} was rejected by {actor}');
                        $flat = $l->t('%1$s was rejected by %2$s', [$title, $actorName]);
                        break;
                    default:
                        $rich = $l->t('{workflow} was cancelled by {actor}');
                        $flat = $l->t('%1$s was cancelled by %2$s', [$title, $actorName]);
                        break;
                }
                // v4.20.54 — a request TeamHub confirmed by itself has no actor.
                $notification->setRichSubject($rich, ['workflow' => $workflow] + ($actorName !== '' ? ['actor' => $actor] : []));
                $notification->setParsedSubject($flat);
                if ($note !== '') {
                    $notification->setParsedMessage($note);
                }
                break;
            }
        }

        $notification->setIcon($this->urlGenerator->getAbsoluteURL(
            $this->urlGenerator->imagePath('teamhub', 'app.svg')
        ));
        $notification->setLink($this->urlGenerator->linkToRouteAbsolute('teamhub.page.index'));
        return $notification;
    }
}
