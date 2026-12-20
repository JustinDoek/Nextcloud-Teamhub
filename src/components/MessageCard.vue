<template>
    <div class="message-card" :class="{
        'message-card--priority': isPriority,
        'message-card--question-solved': isQuestionSolved,
        'message-card--pinned': isPinnedSlot,
        'message-card--decision': isDecision,
        'message-card--decision-denied':     isDecision && decisionStatus === 'denied',
        'message-card--decision-withdrawn':  isDecision && decisionStatus === 'withdrawn',
    }">
        <!-- Header -->
        <div class="message-card__header">
            <NcAvatar
                :user="message.author_id"
                :display-name="message.author_display_name || message.author_id"
                :disable-menu="false"
                :size="AVATAR_MD" />
            <div class="message-card__meta">
                <span class="message-card__author">{{ message.author_display_name || message.author_id }}</span>
                <span class="message-card__date">{{ formattedDate }}</span>
            </div>
            <span v-if="isPriority" class="message-card__priority-badge">
                🔴 {{ t('teamhub', 'Priority') }}
            </span>
            <!-- Question badge -->
            <span v-if="message.messageType === 'question'" class="message-card__question-badge-subtle">
                <HelpCircleOutline :size="ICON_BODY" />
            </span>
            <!-- Decision badge with impact + status -->
            <span
                v-if="isDecision"
                class="message-card__decision-badge"
                :class="'message-card__decision-badge--' + (decision.impact || 'medium')"
                :title="decisionBadgeTitle">
                <GavelIcon :size="ICON_INLINE" />
                <span class="message-card__decision-badge-impact">{{ impactLabel(decision.impact) }}</span>
                <span class="message-card__decision-badge-dot" aria-hidden="true">·</span>
                <span class="message-card__decision-badge-status">{{ statusLabel(decisionStatus) }}</span>
            </span>
            <!-- v4.22.52 — the buttons as one group, so a narrow card moves them
                 to their own line together instead of over the date. -->
            <div class="message-card__actions">
                <!-- v4.8.7 (GitHub #95) — follow this thread's comments.
                     Ungated: every member of the team may decide for themselves
                     whether they hear about replies, and the server re-checks
                     membership before it sends anything.

                     A real toggle button, not two actions sharing a slot: the
                     label is stable and names the thing being toggled, `pressed`
                     carries the state (NcButton turns that into `aria-pressed`
                     plus the checked style), and the icon shows the same state so
                     it is not conveyed by styling alone. DESIGN §2.75 is why that
                     distinction is spelled out here — the Follow toggle removed in
                     v4.5.40 failed because its two ends were different actions
                     rather than each other's undo. Subscribe and unsubscribe are
                     exact inverses. -->
                <NcButton
                    variant="tertiary"
                    :pressed="isSubscribed"
                    :disabled="subscriptionSaving"
                    :aria-label="t('teamhub', 'Notify me about new comments')"
                    :title="t('teamhub', 'Notify me about new comments')"
                    @click="toggleSubscription">
                    <template #icon>
                        <BellOutline v-if="isSubscribed" :size="iconBody" />
                        <BellOffOutline v-else :size="iconBody" />
                    </template>
                </NcButton>
                <!-- Unpin button — shown on the pinned slot to users who can moderate -->
                <NcButton
                    v-if="canManage && isPinnedSlot"
                    variant="tertiary"
                    :aria-label="t('teamhub', 'Unpin message')"
                    :title="t('teamhub', 'Unpin message')"
                    @click="doUnpin">
                    <template #icon><PinOff :size="ICON_BODY" /></template>
                </NcButton>
                <!-- Pin button — shown on regular messages to users who can moderate -->
                <NcButton
                    v-else-if="canManage && !isPinnedSlot"
                    variant="tertiary"
                    :aria-label="t('teamhub', 'Pin message')"
                    :title="t('teamhub', 'Pin message')"
                    @click="doPin">
                    <template #icon><Pin :size="ICON_BODY" /></template>
                </NcButton>
                <!-- v4.20.30 — a follow-up task on this message: for yourself, a
                     colleague or the team, titled from the message and linking
                     back to it. Every member may, like the tab bar's quick task;
                     shown only where a task can be stored. -->
                <QuickTaskButton
                    v-if="canCreateTeamTask && !editing"
                    :team-id="$store.state.currentTeamId || ''"
                    :label="t('teamhub', 'Create follow-up task')"
                    :link="followUpLink"
                    :link-label="t('teamhub', 'this message')"
                    :initial-title="followUpTitle" />
                <!-- v4.7.4 — the author always, plus anyone clearing the team's
                     moderation floor. Hidden rather than disabled, per SKILLS.md
                     § Permissions. The service re-checks both. -->
                <NcButton
                    v-if="canEditThis"
                    variant="tertiary"
                    :aria-label="t('teamhub', 'Edit message')"
                    @click="startEdit">
                    <template #icon><Pencil :size="ICON_BODY" /></template>
                </NcButton>
                <NcButton
                    v-if="canEditThis"
                    variant="tertiary"
                    :aria-label="t('teamhub', 'Delete message')"
                    @click="confirmDelete">
                    <template #icon><Delete :size="ICON_BODY" /></template>
                </NcButton>
            </div>
        </div>

        <!-- Edit mode -->
        <div v-if="editing" class="message-card__edit">
            <label class="message-card__edit-label" :for="'edit-subject-' + message.id">
                {{ t('teamhub', 'Subject') }}
            </label>
            <NcTextField
                :id="'edit-subject-' + message.id"
                v-model="editSubject"
                class="message-card__edit-subject"
                :placeholder="t('teamhub', 'Subject')"
                label-outside />
            <label class="message-card__edit-label" :for="'edit-body-' + message.id">
                {{ t('teamhub', 'Message') }}
            </label>
            <NcRichContenteditable
                :id="'edit-body-' + message.id"
                ref="editBodyRef"
                v-model="editBody"
                :placeholder="t('teamhub', 'Write a message (@ to mention)')"
                :multiline="true"
                :link-autocomplete="true"
                :auto-complete="editMentionAutoComplete"
                :user-data="mentionsObj" />
            <!-- Markdown formatting toolbar for the edit body.
                 @mousedown.prevent keeps the editor's selection alive while
                 the button click is processed. The insertion mechanics are
                 shared with the composer and the comment box — see
                 src/lib/markdownToolbar.js. -->
            <div class="message-card__edit-md-toolbar" role="toolbar" :aria-label="t('teamhub', 'Formatting')">
                <NcButton
                    variant="tertiary"
                    :title="t('teamhub', 'Bold (Ctrl+B)')"
                    :aria-label="t('teamhub', 'Bold')"
                    @mousedown.prevent
                    @click="applyEditMarkdown('**', '**')">
                    <template #icon><FormatBold :size="ICON_BODY" /></template>
                </NcButton>
                <NcButton
                    variant="tertiary"
                    :title="t('teamhub', 'Italic (Ctrl+I)')"
                    :aria-label="t('teamhub', 'Italic')"
                    @mousedown.prevent
                    @click="applyEditMarkdown('*', '*')">
                    <template #icon><FormatItalic :size="ICON_BODY" /></template>
                </NcButton>
                <NcButton
                    variant="tertiary"
                    :title="t('teamhub', 'Inline code')"
                    :aria-label="t('teamhub', 'Inline code')"
                    @mousedown.prevent
                    @click="applyEditMarkdown('`', '`')">
                    <template #icon><CodeTags :size="ICON_BODY" /></template>
                </NcButton>
                <NcButton
                    variant="tertiary"
                    :title="t('teamhub', 'Code block')"
                    :aria-label="t('teamhub', 'Code block')"
                    @mousedown.prevent
                    @click="applyEditMarkdown('```\n', '\n```')">
                    <template #icon><CodeBraces :size="ICON_BODY" /></template>
                </NcButton>
                <NcButton
                    variant="tertiary"
                    :title="t('teamhub', 'Heading')"
                    :aria-label="t('teamhub', 'Heading')"
                    @mousedown.prevent
                    @click="applyEditMarkdown('## ', '')">
                    <template #icon><FormatHeader2 :size="ICON_BODY" /></template>
                </NcButton>
                <NcButton
                    variant="tertiary"
                    :title="t('teamhub', 'Bullet list')"
                    :aria-label="t('teamhub', 'Bullet list')"
                    @mousedown.prevent
                    @click="applyEditList(false)">
                    <template #icon><FormatListBulleted :size="ICON_BODY" /></template>
                </NcButton>
                <NcButton
                    variant="tertiary"
                    :title="t('teamhub', 'Numbered list')"
                    :aria-label="t('teamhub', 'Numbered list')"
                    @mousedown.prevent
                    @click="applyEditList(true)">
                    <template #icon><FormatListNumbered :size="ICON_BODY" /></template>
                </NcButton>
                <NcButton
                    variant="tertiary"
                    :title="t('teamhub', 'Link')"
                    :aria-label="t('teamhub', 'Insert link')"
                    @mousedown.prevent
                    @click="applyEditLink">
                    <template #icon><LinkVariant :size="ICON_BODY" /></template>
                </NcButton>
                <NcButton
                    variant="tertiary"
                    :title="t('teamhub', 'Insert image by URL')"
                    :aria-label="t('teamhub', 'Insert image')"
                    @mousedown.prevent
                    @click="openImageDialog">
                    <template #icon><ImageIcon :size="ICON_BODY" /></template>
                </NcButton>
            </div>
            <div class="message-card__edit-actions">
                <NcButton variant="primary" :disabled="saving" @click="saveEdit">
                    <template #icon><NcLoadingIcon v-if="saving" :size="ICON_BODY" /></template>
                    {{ t('teamhub', 'Save') }}
                </NcButton>
                <NcButton variant="tertiary" @click="cancelEdit">{{ t('teamhub', 'Cancel') }}</NcButton>
            </div>
        </div>

        <!-- View mode -->
        <template v-else>
            <!-- Subject -->
            <h3 class="message-card__subject">{{ message.subject }}</h3>

            <!-- Body (markdown rendered) -->
            <!-- eslint-disable-next-line vue/no-v-html -->
            <div class="message-card__body" v-html="renderedMessage" @click="onBodyClick" @keydown="onBodyKeydown" />
        </template>

        <!-- Link / attachment previews -->
        <!-- Delegated so the internal-link takeover covers every preview card
             without repeating a handler on each anchor. -->
        <div v-if="previews.length" class="message-card__previews" @click="openInternalLink">
            <template v-for="(preview, i) in previews">

                <!-- Image thumbnail — full-width when the URL is a direct image -->
                <a
                    v-if="preview.type === 'image'"
                    :key="'img-' + i"
                    :href="preview.url"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="message-preview message-preview--image-only">
                    <img
                        :src="preview.url"
                        :alt="preview.title || t('teamhub', 'Image attachment')"
                        class="message-preview__thumbnail" />
                    <span class="message-preview__image-caption">{{ preview.title }}</span>
                </a>

                <!-- Rich OG card — title + optional description + optional image -->
                <a
                    v-else-if="preview.type === 'og' || preview.type === 'rich'"
                    :key="'og-' + i"
                    :href="preview.url"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="message-preview message-preview--og">
                    <img
                        v-if="preview.image"
                        :src="preview.image"
                        :alt="preview.title || t('teamhub', 'Preview')"
                        class="message-preview__og-image" />
                    <div class="message-preview__body">
                        <span v-if="preview.site_name" class="message-preview__provider">{{ preview.site_name }}</span>
                        <span class="message-preview__title">{{ preview.title || preview.url }}</span>
                        <span v-if="preview.description" class="message-preview__desc">{{ preview.description }}</span>
                    </div>
                </a>

                <!-- File fallback card — for attachments that could not be resolved -->
                <a
                    v-else-if="preview.type === 'file'"
                    :key="'file-' + i"
                    :href="preview.url"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="message-preview message-preview--file">
                    <PaperclipIcon :size="ICON_LARGE" class="message-preview__file-icon" />
                    <div class="message-preview__body">
                        <span class="message-preview__title">{{ preview.title }}</span>
                        <span class="message-preview__desc">{{ t('teamhub', 'Click to open attachment') }}</span>
                    </div>
                </a>

            </template>
        </div>

        <!-- Poll rendering (if messageType === 'poll') -->
        <div v-if="message.messageType === 'poll' && pollOptions.length" class="poll-widget">
            <div
                v-for="(option, index) in pollOptions"
                :key="index"
                class="poll-option"
                :class="{
                    'poll-option--voted': pollResults.userVote === index,
                    'poll-option--clickable': !isPollClosed && pollResults.userVote !== index
                }"
                :role="isPollClosed ? 'listitem' : 'button'"
                :tabindex="isPollClosed || pollResults.userVote === index ? -1 : 0"
                :aria-pressed="!isPollClosed ? pollResults.userVote === index : undefined"
                :aria-label="isPollClosed
                    ? t('teamhub', '{option}: {votes}', { option, votes: getPollVotes(index) })
                    : (pollResults.userVote === index
                        ? t('teamhub', '{option}: your vote', { option })
                        : t('teamhub', 'Vote for: {option}', { option }))"
                :aria-disabled="isPollClosed || pollResults.userVote === index ? 'true' : undefined"
                @click="isPollClosed ? null : vote(index)"
                @keydown.enter.prevent="isPollClosed ? null : vote(index)"
                @keydown.space.prevent="isPollClosed ? null : vote(index)">
                
                <div class="poll-option__bar" :style="{ width: getPercentage(index) + '%' }" />
                
                <div class="poll-option__content">
                    <span class="poll-option__text">{{ option }}</span>
                    <span class="poll-option__right">
                        <!-- Visible non-color indicator for "your vote" (WCAG 1.4.1) -->
                        <CheckCircleOutline
                            v-if="pollResults.userVote === index"
                            :size="ICON_BODY"
                            class="poll-option__voted-icon"
                            aria-hidden="true" />
                        <span class="poll-option__votes">{{ getPollVotes(index) }}</span>
                    </span>
                </div>
            </div>
            
            <div class="poll-footer">
                <ClipboardCheckOutline :size="ICON_INLINE" />
                <span v-if="isPollClosed" class="poll-closed-label">
                    {{
                        // TRANSLATORS: total vote count when poll is closed, e.g. "1 total vote – Poll closed"
                        n('teamhub', '{total} total vote: Poll closed', '{total} total votes: Poll closed', pollResults.totalVotes, { total: pollResults.totalVotes })
                    }}
                </span>
                <span v-else>
                    {{
                        // TRANSLATORS: live vote count while poll is open, e.g. "1 total vote"
                        n('teamhub', '{total} total vote', '{total} total votes', pollResults.totalVotes, { total: pollResults.totalVotes })
                    }}
                </span>
                <NcButton
                    v-if="isAuthor && !isPollClosed"
                    variant="tertiary"
                    :aria-label="t('teamhub', 'Close poll')"
                    @click="closePoll">
                    <template #icon><Lock :size="ICON_BODY" /></template>
                    {{ t('teamhub', 'Close poll') }}
                </NcButton>
            </div>
        </div>

        <!-- Decision: meta strip (category) and status banner -->
        <div v-if="isDecision" class="decision-block">
            <!-- Meta strip — currently only category. The source_type/source_ref
                 columns exist for future contexts (e.g. decisions created from
                 meeting notes or external systems); the in-stream compose
                 form does not surface them. -->
            <div v-if="decision.category" class="decision-meta">
                <span class="decision-meta__category" :title="t('teamhub', 'Category')">
                    {{ decision.category }}
                </span>
            </div>

            <!-- Open: action buttons (proposer or admin) -->
            <div
                v-if="(decisionStatus === 'open' || decisionStatus === 'proposed') && canManageDecision"
                class="decision-actions">
                <NcButton
                    variant="secondary"
                    :aria-label="t('teamhub', 'Withdraw this decision proposal')"
                    @click="openWithdrawDialog">
                    <template #icon><Close :size="ICON_BODY" /></template>
                    {{ t('teamhub', 'Withdraw proposal') }}
                </NcButton>
                <span class="decision-actions__hint">
                    {{ t('teamhub', 'Post your final wording as a comment below, then click the gavel on that comment to finalize.') }}
                </span>
            </div>

            <!-- Finalized banner (discussion closed, awaiting approval) -->
            <div v-if="decisionStatus === 'finalized'" class="decision-banner decision-banner--finalized" role="status">
                <GavelIcon :size="ICON_BODY" />
                <div class="decision-banner__body">
                    <strong>{{ t('teamhub', 'Finalized: awaiting approval') }}</strong>
                    <span v-if="decision.answeredBy" class="decision-banner__sub">
                        {{ t('teamhub', 'Final wording by {name}', { name: decision.answeredBy }) }}
                    </span>
                </div>
                <NcButton
                    variant="tertiary"
                    :title="t('teamhub', 'View this decision in the Decisions tab')"
                    :aria-label="t('teamhub', 'View in Decisions tab')"
                    @click="viewInDecisionsTab">
                    {{ t('teamhub', 'View in Decisions tab') }}
                </NcButton>
            </div>

            <!-- Approved banner (legacy 'decided' rows fall in here) -->
            <div v-if="decisionStatus === 'approved' || decisionStatus === 'decided'" class="decision-banner decision-banner--approved" role="status">
                <CheckCircle :size="ICON_BODY" />
                <div class="decision-banner__body">
                    <strong>{{ t('teamhub', 'Approved') }}</strong>
                    <span v-if="decision.resolvedBy" class="decision-banner__sub">
                        {{ t('teamhub', 'Approved by {name}', { name: decision.resolvedBy }) }}
                    </span>
                </div>
                <NcButton
                    variant="tertiary"
                    :title="t('teamhub', 'View this decision in the Decisions tab')"
                    :aria-label="t('teamhub', 'View in Decisions tab')"
                    @click="viewInDecisionsTab">
                    {{ t('teamhub', 'View in Decisions tab') }}
                </NcButton>
            </div>

            <!-- Denied banner -->
            <div v-if="decisionStatus === 'denied'" class="decision-banner decision-banner--denied" role="status">
                <Close :size="ICON_BODY" />
                <div class="decision-banner__body">
                    <strong>{{ t('teamhub', 'Denied') }}</strong>
                    <span v-if="decision.withdrawnReason" class="decision-banner__sub">
                        {{ t('teamhub', 'Reason: {reason}', { reason: decision.withdrawnReason }) }}
                    </span>
                </div>
            </div>

            <!-- Withdrawn banner -->
            <div v-if="decisionStatus === 'withdrawn'" class="decision-banner decision-banner--withdrawn" role="status">
                <Close :size="ICON_BODY" />
                <div class="decision-banner__body">
                    <strong>{{ t('teamhub', 'Withdrawn') }}</strong>
                    <span v-if="decision.withdrawnReason" class="decision-banner__sub">
                        {{ t('teamhub', 'Reason: {reason}', { reason: decision.withdrawnReason }) }}
                    </span>
                </div>
            </div>
        </div>

        <!-- Question solved banner -->
        <div v-if="message.messageType === 'question' && isQuestionSolved" class="question-solved-banner">
            <CheckCircle :size="ICON_BODY" />
            <span>{{ t('teamhub', 'Question solved') }}</span>
        </div>

        <!-- v4.9.9 — a post mirrored from OpenProject news names its source
             (Justin's review, 2026-09-14: the two footer lines in the body
             went; this is what replaced them). The pill is the link — to the
             item in OpenProject, built server-side from the configured host
             — and a plain pill when the ledger's connection is no longer
             the current host. -->
        <div v-if="origin" class="message-card__origin">
            <span class="message-card__origin-label">{{ t('teamhub', 'Source:') }}</span>
            <a
                v-if="origin.url"
                class="th-widget__pill th-widget__pill--outline message-card__origin-pill"
                :href="origin.url"
                target="_blank"
                rel="noopener noreferrer"
                :title="t('teamhub', 'Open this news item in OpenProject')">
                {{ t('teamhub', 'OpenProject') }}
                <OpenInNew :size="iconInline" class="message-card__origin-icon" aria-hidden="true" />
            </a>
            <NcChip no-close variant="tertiary" class="message-card__origin-pill" v-else>
                {{ t('teamhub', 'OpenProject') }}
            </NcChip>
        </div>

        <!-- v4.7.4 — an edit is recorded, so it is shown. Deliberately not
             conditional on who made it: a reader of a message that has
             changed since it was posted is entitled to know that, whether
             the author fixed their own typo or a moderator rewrote it. The
             line is the only thing standing between "an owner can edit a
             message" and "an owner can silently rewrite history". -->
        <div v-if="editedLine" class="message-card__edited">
            {{ editedLine }}
        </div>

        <!-- Footer: comment toggle.
             v4.5.38 — absent, not disabled, when the team has switched
             commenting off for this message type. A greyed-out count still
             tells you a conversation exists somewhere you can't reach; the
             setting means the reader sees the message only. The role floor is
             the other case and still greys the composer inside the section. -->
        <!-- v4.20.27 — reactions sit in the footer too, and the footer now
             renders for them even where comments are off for this type. -->
        <div class="message-card__footer">
            <ReactionBar
                target-type="message"
                :target-id="message.id"
                :reactions="message.reactions"
                class="message-card__reactions" />
            <NcButton v-if="commentsAllowedForType" variant="tertiary" @click="toggleComments">
                <template #icon><CommentOutline :size="ICON_BODY" /></template>
                {{ commentLabel }}
            </NcButton>
        </div>

        <!-- Comments section -->
        <Transition name="comments">
            <CommentsSection
                v-if="commentsOpen && commentsAllowedForType"
                :message-id="message.id"
                :message-type="message.messageType"
                :is-author="isAuthor"
                :question-solved="isQuestionSolved"
                :solved-comment-id="message.solvedCommentId"
                :decision="decision"
                :can-manage-decision="canManageDecision"
                :can-finalize-decision="canFinalizeDecision"
                @mark-solved="markSolved"
                @unmark-solved="unmarkSolved"
                @mark-decision-best="onMarkDecisionBest" />
        </Transition>

        <!-- Withdraw confirmation dialog -->
        <NcDialog
            v-if="showWithdrawDialog"
            :name="t('teamhub', 'Withdraw decision proposal')"
            :open="showWithdrawDialog"
            size="normal"
            @update:open="showWithdrawDialog = $event">
            <template #default>
                <p class="decision-dialog__intro">
                    {{ t('teamhub', 'Withdrawing closes this proposal. The thread will be locked from new comments. This action cannot be undone.') }}
                </p>
                <label for="withdraw-reason" class="post-form__label">
                    {{ t('teamhub', 'Reason') }}
                    <span class="decision-required" aria-hidden="true">*</span>
                </label>
                <NcTextArea
                    id="withdraw-reason"
                    v-model="withdrawReason"
                    rows="3"
                    maxlength="1000"
                    class="decision-withdraw-textarea"
                    :placeholder="t('teamhub', 'Why is this proposal being withdrawn?')"
                    label-outside />
            </template>
            <template #actions>
                <NcButton variant="tertiary" @click="showWithdrawDialog = false">
                    {{ t('teamhub', 'Cancel') }}
                </NcButton>
                <NcButton
                    variant="error"
                    :disabled="!withdrawReason.trim() || withdrawing"
                    @click="confirmWithdraw">
                    <template #icon>
                        <NcLoadingIcon v-if="withdrawing" :size="ICON_BODY" />
                    </template>
                    {{ t('teamhub', 'Withdraw') }}
                </NcButton>
            </template>
        </NcDialog>

        <!-- Finalize confirmation dialog (Session H — was mark-as-best) -->
        <NcDialog
            v-if="showMarkDialog"
            :name="t('teamhub', 'Finalize decision')"
            :open="showMarkDialog"
            size="normal"
            @update:open="showMarkDialog = $event">
            <template #default>
                <p class="decision-dialog__intro">
                    {{ t('teamhub', 'This will record your comment as the final wording, close the discussion (no more comments), and send the decision to its approver(s) for sign-off. This action cannot be undone.') }}
                </p>
            </template>
            <template #actions>
                <NcButton variant="tertiary" @click="cancelMark">
                    {{ t('teamhub', 'Cancel') }}
                </NcButton>
                <NcButton
                    variant="primary"
                    :disabled="marking"
                    @click="confirmMark">
                    <template #icon>
                        <NcLoadingIcon v-if="marking" :size="ICON_BODY" />
                    </template>
                    <!-- TRANSLATORS: Confirm button in the Finalize dialog. Irreversible: locks discussion and triggers approval. -->
                    {{ t('teamhub', 'Finalize') }}
                </NcButton>
            </template>
        </NcDialog>

        <!-- Insert image by URL dialog (edit toolbar) -->
        <NcDialog
            v-if="imageDialogOpen"
            :name="t('teamhub', 'Insert image')"
            :open="true"
            size="normal"
            @closing="imageDialogOpen = false">
            <div class="teamhub-image-dialog">
                <NcButton
                    variant="secondary"
                    :disabled="imageDialogBrowsing"
                    @click="browseImageFromFiles">
                    <template #icon>
                        <NcLoadingIcon v-if="imageDialogBrowsing" :size="ICON_BODY" />
                        <FolderIcon v-else :size="ICON_BODY" />
                    </template>
                    {{ t('teamhub', 'Browse Files…') }}
                </NcButton>
                <p class="teamhub-image-dialog__divider">
                    {{ t('teamhub', 'or paste a URL') }}
                </p>
                <NcTextField
                    ref="imageUrlField"
                    v-model="imageDialogUrl"
                    :label="t('teamhub', 'Image URL (https://…)')"
                    :placeholder="t('teamhub', 'https://example.com/photo.jpg')"
                    type="url"
                    @keydown.enter="confirmImageDialog" />
                <NcTextField
                    v-model="imageDialogAlt"
                    :label="t('teamhub', 'Alt text (describe the image)')"
                    :placeholder="t('teamhub', 'A short description for accessibility')"
                    @keydown.enter="confirmImageDialog" />
                <NcTextField
                    v-model="imageDialogWidth"
                    :label="t('teamhub', 'Width in pixels (optional)')"
                    type="number"
                    @keydown.enter="confirmImageDialog" />
                <p class="teamhub-image-dialog__hint">
                    {{ t('teamhub', 'Remote images are loaded through a privacy-preserving proxy and scaled to fit without cropping.') }}
                </p>
            </div>
            <template #actions>
                <NcButton variant="tertiary" @click="imageDialogOpen = false">
                    {{ t('teamhub', 'Cancel') }}
                </NcButton>
                <NcButton
                    variant="primary"
                    :disabled="!imageDialogUrl.trim()"
                    @click="confirmImageDialog">
                    {{ t('teamhub', 'Insert') }}
                </NcButton>
            </template>
        </NcDialog>

        <!-- Full-size image lightbox.
             Teleported to <body> so it escapes any parent stacking context
             (NC's widget cards and the team hero/background both create their
             own, and an element only competes within its parent's context —
             a z-index alone is not enough). -->
        <Teleport to="body">
            <div
                v-if="lightboxSrc"
                class="teamhub-lightbox"
                role="dialog"
                aria-modal="true"
                :aria-label="t('teamhub', 'Image preview')"
                tabindex="-1"
                @click="closeLightbox"
                @keydown.esc="closeLightbox">
                <NcButton
                    class="teamhub-lightbox__close"
                    variant="tertiary"
                    :aria-label="t('teamhub', 'Close image preview')"
                    @click.stop="closeLightbox">
                    <template #icon><Close :size="ICON_LARGE" /></template>
                </NcButton>
                <img
                    :src="lightboxSrc"
                    :alt="lightboxAlt"
                    class="teamhub-lightbox__img"
                    referrerpolicy="no-referrer"
                    @click.stop>
            </div>
        </Teleport>
    </div>
</template>

<script>
import { mapState, mapGetters, mapMutations } from 'vuex'
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import { formatDateTime } from '../lib/localDate.js'
import { generateUrl, generateRemoteUrl } from '@nextcloud/router'
import { handleInternalLinkClick } from '../lib/internalLinks.js'
import { renderMarkdown } from '../lib/messageMarkdown.js'
import {
    buildList, editorHasFocus, focusEditorAtEnd, insertIntoEditor,
    listMarker, moveCaretBack, resolveEditorElement, selectedText,
} from '../lib/markdownToolbar.js'
import { showSuccess, showError } from '@nextcloud/dialogs'
import { confirmAction } from '../lib/confirmAction.js'
import { getCurrentUser } from '@nextcloud/auth'
import { NcAvatar, NcButton, NcLoadingIcon, NcRichContenteditable, NcDialog, NcTextField, NcChip, NcTextArea } from '@nextcloud/vue'
import axios from '@nextcloud/axios'
import CommentOutline from 'vue-material-design-icons/CommentOutline.vue'
import ClipboardCheckOutline from 'vue-material-design-icons/ClipboardCheckOutline.vue'
import HelpCircleOutline from 'vue-material-design-icons/HelpCircleOutline.vue'
import CheckCircleOutline from 'vue-material-design-icons/CheckCircleOutline.vue'
import CheckCircle from 'vue-material-design-icons/CheckCircle.vue'
import Lock from 'vue-material-design-icons/Lock.vue'
import Delete from 'vue-material-design-icons/Delete.vue'
import Pencil from 'vue-material-design-icons/Pencil.vue'
import Pin from 'vue-material-design-icons/Pin.vue'
import PinOff from 'vue-material-design-icons/PinOff.vue'
import BellOutline from 'vue-material-design-icons/BellOutline.vue'
import BellOffOutline from 'vue-material-design-icons/BellOffOutline.vue'
import FormatBold from 'vue-material-design-icons/FormatBold.vue'
import FormatItalic from 'vue-material-design-icons/FormatItalic.vue'
import CodeTags from 'vue-material-design-icons/CodeTags.vue'
import CodeBraces from 'vue-material-design-icons/CodeBraces.vue'
import FormatHeader2 from 'vue-material-design-icons/FormatHeader2.vue'
import FormatListBulleted from 'vue-material-design-icons/FormatListBulleted.vue'
import FormatListNumbered from 'vue-material-design-icons/FormatListNumbered.vue'
import LinkVariant from 'vue-material-design-icons/LinkVariant.vue'
import ImageIcon from 'vue-material-design-icons/Image.vue'
import FolderIcon from 'vue-material-design-icons/Folder.vue'
import Close from 'vue-material-design-icons/Close.vue'
import GavelIcon from 'vue-material-design-icons/Gavel.vue'
import OpenInNew from 'vue-material-design-icons/OpenInNew.vue'
import CommentsSection from './CommentsSection.vue'
import QuickTaskButton from './QuickTaskButton.vue'
import { buildPageLink } from '../lib/pageLink.js'
import { taskTitleFrom } from '../lib/quickTask.js'
import ReactionBar from './ReactionBar.vue'
import PaperclipIcon from 'vue-material-design-icons/Paperclip.vue'
// v4.8.7 — new icon sizes come from the shared scale rather than a literal,
// per SKILLS.md § Design tokens. ICON_BODY is 16, which is what the icons
// already in this header use, so nothing shifts visually.
import { ICON_BODY, ICON_INLINE, ICON_LARGE, AVATAR_MD } from '../constants/uiTokens.js'

// Image extensions we can render as inline thumbnails
const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'avif']

function extensionOf(url) {
    try {
        const path = new URL(url).pathname
        return path.split('.').pop().toLowerCase().split('?')[0]
    } catch (e) {
        return ''
    }
}

function isImageUrl(url) {
    return IMAGE_EXTENSIONS.includes(extensionOf(url))
}

function filenameFromUrl(url) {
    try {
        const path = new URL(url).pathname
        return decodeURIComponent(path.split('/').pop()) || url
    } catch (e) {
        return url
    }
}

/**
 * Extract all URLs from message text.
 * Returns array of { url, label, isAttachment } objects.
 * isAttachment = true when the link came from the 📎 attachment markdown pattern.
 */
function extractUrlObjects(text) {
    if (!text) return []
    const results = []
    const seen = new Set()

    // Strip image-markdown spans first so their URLs don't get picked up as
    // preview targets. The image itself is the content — a preview card under
    // it is redundant and ugly. Order matters: do this BEFORE the [..](..)
    // link match below, otherwise the inner ](url) of ![..](..) leaks through.
    const stripped = text.replace(/!\[[^\]]*\]\([^)\s]+\)/g, '')

    // Markdown links (includes 📎 attachment links from PostMessageForm)
    const mdRe = /\[([^\]]+)\]\(([^)]+)\)/g
    let m
    while ((m = mdRe.exec(stripped)) !== null) {
        try {
            const href = new URL(m[2]).href
            if (seen.has(href)) continue
            seen.add(href)
            results.push({ url: href, label: m[1], isAttachment: m[1].startsWith('📎') })
        } catch (e) {}
    }

    // Bare URLs not inside markdown parentheses
    const bareRe = /(?<!\()https?:\/\/[^\s<>"'\)]+/g
    while ((m = bareRe.exec(stripped)) !== null) {
        try {
            const href = new URL(m[0]).href
            if (seen.has(href)) continue
            seen.add(href)
            results.push({ url: href, label: href, isAttachment: false })
        } catch (e) {}
    }

    return results
}

// v4.6.25 — the markdown pipeline (renderMarkdown, its DOMPurify hook, the
// tag/attribute allowlists and the image src policy) moved to
// src/lib/messageMarkdown.js so the What's new feed can render a message
// body without a second copy of the sanitiser. Imported at the top of this
// block; nothing about the output changed.

export default {
    name: 'MessageCard',
    components: {
          NcTextArea, NcChip, NcAvatar,
        ReactionBar,
        QuickTaskButton,
        NcButton,
        NcLoadingIcon,
        NcRichContenteditable,
        NcDialog,
        NcTextField,
        CommentOutline,
        ClipboardCheckOutline,
        HelpCircleOutline,
        CheckCircleOutline,
        CheckCircle,
        GavelIcon,
        OpenInNew,
        Lock,
        Delete,
        Pencil,
        Pin,
        PinOff,
        CommentsSection,
        PaperclipIcon,
        FormatBold,
        FormatItalic,
        CodeTags,
        CodeBraces,
        FormatHeader2,
        FormatListBulleted,
        FormatListNumbered,
        LinkVariant,
        ImageIcon,
        FolderIcon,
        Close,
        BellOutline,
        BellOffOutline,
    },
    props: {
        message:      { type: Object,  required: true },
        // v4.7.4 — was `canPin`. Pinning and moderating a message are one
        // permission now (the team's manageMinLevel), so one prop.
        canManage:    { type: Boolean, default: false },
        isPinnedSlot: { type: Boolean, default: false },
    },
    data() {
        return {
            ICON_BODY,
            ICON_INLINE,
            ICON_LARGE,
            AVATAR_MD,
            commentsOpen: false,
            // v4.8.7 — icon size from the shared scale, exposed the way the
            // rest of the app exposes it (a data field, because MDI's :size
            // prop cannot read a CSS variable).
            iconBody: ICON_BODY,
            iconInline: ICON_INLINE,
            // In-flight guard for the subscribe toggle, so a double click
            // cannot fire two writes that race each other.
            subscriptionSaving: false,
            pollResults: { votes: {}, userVote: null, totalVotes: 0 },
            votingInProgress: false,
            previews: [],
            editing: false,
            editSubject: '',
            editBody: '',
            saving: false,
            // Insert-image-by-URL dialog (edit toolbar)
            imageDialogOpen: false,
            imageDialogUrl: '',
            imageDialogAlt: '',
            imageDialogWidth: '',
            imageDialogBrowsing: false,
            // Full-size image lightbox
            lightboxSrc: '',
            lightboxAlt: '',
            // Decision-flow dialog state
            showWithdrawDialog: false,
            withdrawReason: '',
            withdrawing: false,
            showMarkDialog: false,
            markingCommentId: null,
            marking: false,
        }
    },
    computed: {
        ...mapState(['members', 'allEffectiveMembers']),
        ...mapGetters(['commentsForMessage', 'currentUserIsTeamAdmin', 'commentsEnabledForType', 'canCreateTeamTask']),

        /** v4.20.30 — where a follow-up task on this message points: the message, on Home. */
        followUpLink() {
            return buildPageLink(generateUrl('/apps/teamhub/'), {
                view: 'team',
                teamId: this.$store.state.currentTeamId,
                messageId: this.message.id,
            })
        },

        /** The subject when there is one, else the opening words. */
        followUpTitle() {
            return taskTitleFrom(this.message.subject) || taskTitleFrom(this.message.message)
        },

        isPriority() { return this.message.priority === 'priority' },
        isPollClosed() { return this.message.pollClosed === true },
        isQuestionSolved() { return this.message.questionSolved === true },

        // ── Decision computed properties ────────────────────────────────────

        /** True when this message carries a decision payload. */
        isDecision() {
            return this.message.messageType === 'decision' && !!this.message.decision
        },

        /** The decision payload (or a safe empty shell) — never null in template. */
        decision() {
            return this.message.decision || {}
        },

        decisionStatus() {
            return (this.message.decision && this.message.decision.status) || 'open'
        },

        /**
         * True iff the current user may withdraw OR finalize this open decision.
         * Finalize specifically is proposer-only — we tighten that gate at the
         * gavel button itself; canManageDecision is broader (includes admin
         * for withdraw).
         */
        canManageDecision() {
            if (!this.isDecision) return false
            // Legacy 'proposed' rows behave like 'open'.
            const s = this.decisionStatus
            if (s !== 'open' && s !== 'proposed') return false
            const uid = this.$store.state.currentUser?.uid
            if (uid && this.decision.proposedBy === uid) return true
            return this.currentUserIsTeamAdmin
        },

        /**
         * True iff the current user is the proposer of an open decision — the
         * only case where the gavel-finalize button appears. Admin override
         * does NOT apply here (only the proposer can finalize per spec).
         */
        canFinalizeDecision() {
            if (!this.isDecision) return false
            const s = this.decisionStatus
            if (s !== 'open' && s !== 'proposed') return false
            const uid = this.$store.state.currentUser?.uid
            return !!(uid && this.decision.proposedBy === uid)
        },

        decisionBadgeTitle() {
            if (!this.isDecision) return ''
            return t('teamhub', 'Decision · {impact} impact · {status}', {
                impact: this.impactLabel(this.decision.impact),
                status: this.statusLabel(this.decisionStatus),
            })
        },

        /** { [userId]: displayName } for @mention rendering */
        membersMap() {
            const map = {}
            for (const m of (this.members || [])) {
                map[m.userId] = m.displayName || m.userId
            }
            return map
        },

        renderedMessage() { return renderMarkdown(this.message.message, this.membersMap) },

        /**
         * v4.9.9 — where a mirrored post came from. Only the one origin the
         * server knows how to stamp; the URL is accepted only as https/http,
         * the same rule the feed's external links follow.
         */
        origin() {
            const o = this.message.origin
            if (!o || o.kind !== 'openproject') {
                return null
            }
            let url = null
            if (typeof o.url === 'string' && o.url !== '') {
                try {
                    const parsed = new URL(o.url)
                    if (parsed.protocol === 'https:' || parsed.protocol === 'http:') {
                        url = parsed.href
                    }
                } catch (e) {
                    url = null
                }
            }
            return { url }
        },
        formattedDate() {
            return formatDateTime(this.message.created_at * 1000)
        },
        /**
         * v4.5.38 — whether this team takes comments on this message's type.
         * Reads the current team's settings, which is correct here: the stream
         * only ever renders one team. The cross-team feed cannot use this and
         * is answered per row by the server via `can_view_comments`.
         */
        commentsAllowedForType() {
            return this.commentsEnabledForType(this.message.messageType)
        },
        commentCount() { return this.message.comment_count || 0 },
        commentLabel() {
            // TRANSLATORS: button label to open/add a comment (verb), shown when there are no comments yet
            if (this.commentCount === 0) return t('teamhub', 'Comment')
            // TRANSLATORS: count of comments on a message, e.g. "1 comment" or "5 comments"
            return n('teamhub', '{n} comment', '{n} comments', this.commentCount, { n: this.commentCount })
        },
        pollOptions() {
            if (!this.message.pollOptions) {
                return []
            }
            if (Array.isArray(this.message.pollOptions)) {
                return this.message.pollOptions
            }
            try {
                const options = JSON.parse(this.message.pollOptions)
                return options
            } catch (e) {
                return []
            }
        },
        isAuthor() {
            return this.$store.state.currentUser?.uid === this.message.author_id
        },

        /**
         * May the viewer edit or delete THIS message? (v4.7.4)
         *
         * The author always can. Anyone else needs the team's moderation
         * floor, which is what `canManage` carries. Rendering only — the
         * service checks the same thing before it writes.
         */
        canEditThis() {
            return this.isAuthor || this.canManage
        },

        /**
         * Does the viewer get a notification when somebody comments on THIS
         * message? (v4.8.7, GitHub #95)
         *
         * `subscribed` is stamped onto every row the stream fetches, so this
         * normally just reads it. The fallback covers one real case rather
         * than being defensive padding: a message the viewer has just posted
         * goes into the store straight from the create response, which carries
         * no `subscribed` field. The server's default for a message with no
         * subscription row is "the author is subscribed", so deriving the same
         * answer here shows the bell correctly the moment the message appears,
         * instead of a beat later when the stream is refetched.
         */
        isSubscribed() {
            if (typeof this.message.subscribed === 'boolean') {
                return this.message.subscribed
            }
            return this.isAuthor
        },

        /**
         * "Edited by Inge NC on 28 August 2026 at 14:03", or '' if the
         * message has never been edited.
         *
         * `edited_at` is only ever set by a person's edit — a decision
         * finalisation rewrites the body without stamping it, so this line
         * never claims somebody edited a message the app rewrote itself.
         */
        editedLine() {
            if (!this.message.edited_at) {
                return ''
            }
            const who = this.message.edited_by_display_name || this.message.edited_by
            if (!who) {
                return ''
            }
            // TRANSLATORS: shown under a message that has been changed since posting. {name} is who changed it, {datetime} is when.
            return t('teamhub', 'Edited by {name} on {datetime}', {
                name: who,
                datetime: formatDateTime(this.message.edited_at * 1000),
            })
        },

        /** user-data object for NcRichContenteditable — keyed by userId */
        mentionsObj() {
            const result = {}
            for (const m of (this.members || [])) {
                result[m.userId] = {
                    id:     m.userId,
                    label:  m.displayName || m.userId,
                    source: 'users',
                    icon:   'icon-user',
                    status: null,
                }
            }
            return result
        },
    },
    mounted() {
        if (this.message.messageType === 'poll') {
            this.loadPollResults()
        }
        this.loadPreviews()
    },
    methods: {
        t, n,
        ...mapMutations(['SET_VIEW', 'SET_DECISIONS_TARGET']),

        /**
         * Navigate to the Decisions tab and highlight the row for this message.
         * The SET_DECISIONS_TARGET mutation stores the messageId; TeamDecisionsView
         * watches it and scrolls/expands the matching row on arrival.
         */
        viewInDecisionsTab() {
            const messageId = this.message?.id
            this.SET_DECISIONS_TARGET(messageId)
            this.SET_VIEW('decisions')
        },

        /** Same NC OCS autocomplete approach as PostMessageForm */
        async editMentionAutoComplete(search, callback) {
            try {
                // Ensure we have the full effective member list
                let mentionList = this.allEffectiveMembers.length > 0
                    ? this.allEffectiveMembers
                    : (this.members || [])

                if (mentionList.length === 0) {
                    const teamId = this.$store.state.currentTeamId
                    if (teamId) {
                        try {
                            const { data: allData } = await axios.get(
                                generateUrl(`/apps/teamhub/api/v1/teams/${teamId}/members/all`)
                            )
                            const allList = Array.isArray(allData) ? allData : (Array.isArray(allData?.members) ? allData.members : [])
                            if (allList.length > 0) {
                                this.$store.commit('SET_ALL_EFFECTIVE_MEMBERS', allList)
                                mentionList = allList
                            }
                        } catch (_) { /* non-fatal */ }
                    }
                }

                const ocsUsers = await axios.get(
                    generateUrl('/ocs/v2.php/core/autocomplete/get'),
                    {
                        params: { search: search || '', itemType: 'call', itemId: 'new', limit: 20, format: 'json' },
                        headers: { 'OCS-APIREQUEST': 'true' },
                    }
                ).then(r => r.data?.ocs?.data || []).catch(() => [])

                const memberIds = new Set(mentionList.map(m => m.userId))
                const lower = (search || '').toLowerCase()

                // v4.10.7 — the same subline every picker shows, from the
                // enriched members list; see PostMessageForm.mentionAutoComplete.
                const sublineById = new Map(mentionList.map(m => [m.userId, m.subline || '']))
                const withSubline = row => {
                    const own = sublineById.get(row.id)
                    return own ? { ...row, subline: own } : row
                }

                const filtered = ocsUsers
                    .filter(u => memberIds.has(u.id) || memberIds.has(u.value?.shareWith))
                    .map(withSubline)

                const foundIds = new Set(filtered.map(u => u.id))
                const supplemental = mentionList
                    .filter(m =>
                        !foundIds.has(m.userId) && (
                            (m.displayName || '').toLowerCase().includes(lower) ||
                            (m.userId     || '').toLowerCase().includes(lower)
                        )
                    )
                    .map(m => ({
                        id:      m.userId,
                        label:   m.displayName || m.userId,
                        source:  'users',
                        icon:    'icon-user',
                        subline: m.subline || '',
                        value:   { shareWith: m.userId, shareWithDisplayNameUnique: m.displayName || m.userId },
                    }))

                callback([...filtered, ...supplemental])
            } catch (e) {
                const lower = (search || '').toLowerCase()
                let fallbackList = this.allEffectiveMembers.length > 0
                    ? this.allEffectiveMembers
                    : (this.members || [])

                if (fallbackList.length === 0) {
                    const teamId = this.$store.state.currentTeamId
                    if (teamId) {
                        try {
                            const { data: allData } = await axios.get(
                                generateUrl(`/apps/teamhub/api/v1/teams/${teamId}/members/all`)
                            )
                            const allList = Array.isArray(allData) ? allData : (Array.isArray(allData?.members) ? allData.members : [])
                            if (allList.length > 0) fallbackList = allList
                        } catch (_) { /* give up */ }
                    }
                }

                callback(
                    fallbackList
                        .filter(m =>
                            (m.displayName || '').toLowerCase().includes(lower) ||
                            (m.userId     || '').toLowerCase().includes(lower)
                        )
                        .slice(0, 10)
                        .map(m => ({
                            id:      m.userId,
                            label:   m.displayName || m.userId,
                            source:  'users',
                            icon:    'icon-user',
                            subline: m.subline || '',
                            value:   { shareWith: m.userId, shareWithDisplayNameUnique: m.displayName || m.userId },
                        }))
                )
            }
        },
        /**
         * Flip the comment-notification subscription for this message
         * (v4.8.7, GitHub #95).
         *
         * The store commits the state the *server* returned rather than the
         * one requested, so the toggle can never settle on a value the server
         * did not accept. On failure nothing is committed, which leaves the
         * button showing the state that is actually stored.
         */
        async toggleSubscription() {
            if (this.subscriptionSaving) {
                return
            }
            this.subscriptionSaving = true
            const next = !this.isSubscribed
            try {
                await this.$store.dispatch('setMessageSubscription', {
                    messageId: this.message.id,
                    subscribed: next,
                })
                showSuccess(next
                    ? t('teamhub', 'You will be notified about new comments')
                    : t('teamhub', 'You will no longer be notified about new comments'))
            } catch (e) {
                showError(next
                    ? t('teamhub', 'Failed to subscribe to new comments')
                    : t('teamhub', 'Failed to unsubscribe from new comments'))
            } finally {
                this.subscriptionSaving = false
            }
        },

        async doPin() {
            try {
                await this.$store.dispatch('pinMessage', {
                    teamId: this.$store.state.currentTeamId,
                    messageId: this.message.id,
                })
                showSuccess(t('teamhub', 'Message pinned'))
            } catch (e) {
                showError(t('teamhub', 'Failed to pin message'))
            }
        },
        async doUnpin() {
            try {
                await this.$store.dispatch('unpinMessage', {
                    teamId: this.$store.state.currentTeamId,
                    messageId: this.message.id,
                })
                showSuccess(t('teamhub', 'Message unpinned'))
            } catch (e) {
                showError(t('teamhub', 'Failed to unpin message'))
            }
        },
        /**
         * Build preview cards for all URLs found in the message.
         *
         * Two-tier resolution per URL:
         *  1. Direct image URL (jpg/png/gif/webp/svg/avif) → image thumbnail card
         *  2. Our PHP Open Graph proxy  → title / description / og:image card
         *
         * Named file attachments (📎 links) that cannot be resolved get a fallback
         * file card so the user can still click through to the file.
         * Bare web URLs that yield no metadata are silently dropped — the inline
         * clickable link in the message body is sufficient.
         *
         * Cap: first 5 URLs per message.
         */
        async loadPreviews() {
            const urlObjs = extractUrlObjects(this.message.message || '')
            if (!urlObjs.length) return

            const results = []

            for (const { url, label, isAttachment } of urlObjs.slice(0, 5)) {

                // ── Tier 1: the URL itself is an image ──────────────────
                if (isImageUrl(url)) {
                    results.push({
                        url,
                        title:       filenameFromUrl(url),
                        description: null,
                        image:       url,
                        site_name:   null,
                        type:        'image',
                    })
                    continue
                }

                // ── Tier 2: PHP Open Graph proxy ────────────────────────
                try {
                    const resp = await axios.get(
                        generateUrl('/apps/teamhub/api/v1/preview'),
                        { params: { url } }
                    )
                    const d = resp.data
                    if (d && (d.title || d.image)) {
                        results.push({
                            url,
                            title:       d.title || filenameFromUrl(url),
                            description: d.description || null,
                            image:       d.image || null,
                            site_name:   d.site_name || null,
                            type:        d.is_image ? 'image' : 'og',
                        })
                        continue
                    }
                } catch (e) {
                    // 204 no content or network error — fall through to fallback
                }

                // ── Fallback: file card for named attachments only ───────
                // Bare web URLs that resolve to nothing are silently dropped —
                // their clickable inline link is already visible in the body.
                if (isAttachment) {
                    results.push({
                        url,
                        title:       filenameFromUrl(url),
                        description: null,
                        image:       null,
                        site_name:   null,
                        type:        'file',
                    })
                }
            }

            this.previews = results
        },

        toggleComments() {
            this.commentsOpen = !this.commentsOpen
            if (this.commentsOpen) {
                this.$store.dispatch('fetchComments', this.message.id)
            }
        },
        async confirmDelete() {
            // v4.22.27: Nextcloud's dialog, not window.confirm() (src/lib/confirmAction.js).
            if (!await confirmAction({
                name: t('teamhub', 'Delete message'),
                text: t('teamhub', 'Are you sure you want to delete this message?'),
                labelConfirm: t('teamhub', 'Delete message'),
            })) {
                return
            }
            
            try {
                await this.$store.dispatch('deleteMessage', {
                    teamId: this.$store.state.currentTeamId,
                    messageId: this.message.id
                })
                showSuccess(t('teamhub', 'Message deleted'))
            } catch (error) {
                showError(t('teamhub', 'Failed to delete message'))
            }
        },

        startEdit() {
            this.editSubject = this.message.subject || ''
            this.editBody = this.message.message || ''
            this.editing = true
        },

        cancelEdit() {
            this.editing = false
        },

        // ── Markdown toolbar for edit mode ───────────────────────────────
        // The mechanics live in src/lib/markdownToolbar.js, shared with the
        // composer and the comment box.
        //
        // v4.7.18 — these used to address the edit body as a <textarea>,
        // through selectionStart / selectionEnd. It is an NcRichContenteditable
        // and has neither property, so `el.selectionStart ?? this.editBody.length`
        // resolved to "caret at the end of the text" on every press: the
        // buttons always appended, and a selection was never seen. The `??`
        // hid it for as long as the buttons still did something visible.
        //
        // @mousedown.prevent on the toolbar buttons keeps the editor's
        // selection alive while the click fires.

        /**
         * Insert markdown syntax around the current selection.
         *
         * v4.7.17 — no placeholder text. This inserted `**bold text**` when
         * nothing was selected; the example was never what anyone wanted to
         * keep, so every use began by deleting it.
         *
         * @param {string} before Markdown prefix (e.g. '**')
         * @param {string} after  Markdown suffix (e.g. '**'), empty for line prefixes
         */
        applyEditMarkdown(before, after) {
            const editorEl = resolveEditorElement(this.$refs.editBodyRef)

            if (!editorHasFocus(editorEl)) {
                this.editBody += (this.editBody && !this.editBody.endsWith('\n') ? '\n' : '') + before + after
                this.$nextTick(() => {
                    focusEditorAtEnd(editorEl)
                    moveCaretBack(after.length)
                })
                return
            }

            const selection = selectedText(editorEl)
            insertIntoEditor(editorEl, before + selection + after)
            if (!selection) {
                moveCaretBack(after.length)
            }
        },

        /**
         * Turn the selection into a bullet or numbered list, one item per line.
         *
         * @param {boolean} ordered `1. 2. 3.` when true, `- ` when false
         */
        applyEditList(ordered = false) {
            const editorEl = resolveEditorElement(this.$refs.editBodyRef)

            if (!editorHasFocus(editorEl)) {
                this.editBody += (this.editBody && !this.editBody.endsWith('\n') ? '\n' : '') + listMarker(1, ordered)
                this.$nextTick(() => focusEditorAtEnd(editorEl))
                return
            }

            const selection = selectedText(editorEl)
            insertIntoEditor(editorEl, selection ? buildList(selection, ordered) : listMarker(1, ordered))
        },

        /**
         * Insert a Markdown link, using the current selection as the label.
         *
         * v4.7.17 — no `link text` / `url` placeholders. The caret lands where
         * the missing half goes: inside the parentheses when a label came from
         * the selection, inside the brackets when it did not.
         */
        applyEditLink() {
            const editorEl = resolveEditorElement(this.$refs.editBodyRef)
            const label = selectedText(editorEl)

            if (!editorHasFocus(editorEl)) {
                this.editBody += `[]()`
                this.$nextTick(() => {
                    focusEditorAtEnd(editorEl)
                    moveCaretBack(3)
                })
                return
            }

            insertIntoEditor(editorEl, `[${label}]()`)
            moveCaretBack(label ? 1 : 3)
        },

        // ── Insert image by URL (edit toolbar) ───────────────────────────────
        /**
         * Open the insert-image dialog. The actual src safety (https→proxy,
         * same-origin passthrough, everything else dropped) is enforced at
         * render time by the DOMPurify hook — this dialog only composes the
         * `![alt|width](url)` markdown.
         */
        openImageDialog() {
            this.imageDialogUrl = ''
            this.imageDialogAlt = ''
            this.imageDialogWidth = ''
            this.imageDialogOpen = true
            this.$nextTick(() => this.$refs.imageUrlField?.$el?.querySelector('input')?.focus())
        },

        confirmImageDialog() {
            const url = this.imageDialogUrl.trim()
            if (!url) return
            const alt = this.imageDialogAlt.trim()
            const w = parseInt(this.imageDialogWidth, 10)
            const widthSeg = (Number.isFinite(w) && w >= 1 && w <= 2000) ? `|${w}` : ''
            const snippet = `![${alt}${widthSeg}](${url})`

            // v4.7.18 — this carried the same stale <textarea> assumption as
            // the toolbar did, and it was the worse of the two: `el` is the
            // NcRichContenteditable component, so `el.focus()` and
            // `el.setSelectionRange()` are not functions and the $nextTick
            // callback threw every time an image was inserted while editing.
            // Confirming the dialog means focus is in the dialog, not the
            // editor, so appending and then focusing is also the honest
            // behaviour — there is no caret to insert at.
            const editorEl = resolveEditorElement(this.$refs.editBodyRef)
            if (editorHasFocus(editorEl)) {
                insertIntoEditor(editorEl, snippet)
            } else {
                this.editBody += (this.editBody && !this.editBody.endsWith('\n') ? '\n' : '') + snippet
                this.$nextTick(() => focusEditorAtEnd(editorEl))
            }
            this.imageDialogOpen = false
        },

        /**
         * Open the NC FilePicker filtered to images, then resolve the chosen
         * file's numeric id and pre-fill the URL field with the core preview URL.
         * Identical to the PostMessageForm path — kept in lockstep so the two
         * insertion points behave the same.
         */
        async browseImageFromFiles() {
            this.imageDialogBrowsing = true
            try {
                const { getFilePickerBuilder } = await import('@nextcloud/dialogs')
                const picker = getFilePickerBuilder(t('teamhub', 'Choose an image'))
                    .setMimeTypeFilter(['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/svg+xml', 'image/avif'])
                    .setMultiSelect(false)
                    .allowDirectories(false)
                    .addButton({
                        // @nextcloud/dialogs v7 requires at least one button — otherwise
                        // the picker renders with no confirm action and selections cannot
                        // be applied. pick() resolves with the path on click; callback no-op.
                        label: t('teamhub', 'Choose'),
                        variant: 'primary',
                        callback: () => {},
                    })
                    .build()
                const result = await picker.pick()

                let path = null
                if (Array.isArray(result)) {
                    const first = result[0]
                    path = typeof first === 'string' ? first : (first?.path || null)
                } else if (typeof result === 'string') {
                    path = result
                } else if (result && typeof result === 'object') {
                    path = result.path || null
                }
                if (!path) return

                const uid = getCurrentUser()?.uid
                if (!uid) return
                const propUrl = generateRemoteUrl(`dav/files/${uid}${path}`)
                const propResp = await axios({
                    method: 'PROPFIND',
                    url: propUrl,
                    headers: { Depth: '0', 'Content-Type': 'application/xml' },
                    data:
                        '<?xml version="1.0"?>'
                        + '<d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns">'
                        + '<d:prop><oc:fileid/></d:prop></d:propfind>',
                })
                const idMatch = String(propResp.data).match(/<oc:fileid>(\d+)<\/oc:fileid>/)
                const fileId = idMatch ? idMatch[1] : null
                if (!fileId) {
                    showError(t('teamhub', 'Could not resolve the file'))
                    return
                }

                const basename = path.split('/').filter(Boolean).pop() || ''
                this.imageDialogUrl = generateUrl('/core/preview') + `?fileId=${fileId}&x=1024&y=1024&a=true`
                if (!this.imageDialogAlt) {
                    this.imageDialogAlt = basename
                }
            } catch (e) {
                // User cancelled or picker failed silently
            } finally {
                this.imageDialogBrowsing = false
            }
        },
        /**
         * Open the lightbox when an inline image in the rendered body is clicked.
         * Uses event delegation on the body container so dynamically rendered
         * images don't each need a listener. The src reused here is the already
         * sanitised (proxied / same-origin) value — no second trust path.
         */
        onBodyClick(event) {
            // v4.5.6, generalised v4.5.11 — an attachment or a pasted link
            // pointing at something one of our tabs owns (file, Deck card,
            // calendar event, wiki page) opens there instead of a new browser
            // tab. Anything else — external links, old share-landing attachment
            // URLs, tabs this team does not have — is left alone.
            if (this.openInternalLink(event)) return

            const img = event.target.closest && event.target.closest('img.teamhub-inline-image')
            if (!img) return
            event.preventDefault()
            this.lightboxSrc = img.getAttribute('src') || ''
            this.lightboxAlt = img.getAttribute('alt') || ''
            this.$nextTick(() => {
                const box = document.querySelector('.teamhub-lightbox')
                box?.focus()
            })
        },

        /**
         * If the click landed on a link this instance owns, open it in the tab
         * that owns it instead of a new browser tab, and report that we handled
         * it (v4.5.6, generalised to all tab types in v4.5.11).
         *
         * Covers both the rendered message body and the attachment preview
         * cards. Attachments posted before 4.5.7 carry a share-landing or DAV
         * URL with no file id in it — those do not match and keep working as
         * external links.
         *
         * @param {MouseEvent} event
         * @return {boolean} true when the click was taken over
         */
        openInternalLink(event) {
            return handleInternalLinkClick(event, this.$store)
        },

        closeLightbox() {
            this.lightboxSrc = ''
            this.lightboxAlt = ''
        },

        /** Keyboard activation (Enter / Space) for a focused inline image. */
        onBodyKeydown(event) {
            if (event.key !== 'Enter' && event.key !== ' ') return
            const img = event.target.closest && event.target.closest('img.teamhub-inline-image')
            if (!img) return
            event.preventDefault()
            this.lightboxSrc = img.getAttribute('src') || ''
            this.lightboxAlt = img.getAttribute('alt') || ''
            this.$nextTick(() => {
                const box = document.querySelector('.teamhub-lightbox')
                box?.focus()
            })
        },        async saveEdit() {
            if (!this.editSubject.trim() || !this.editBody.trim()) return
            this.saving = true
            try {
                await this.$store.dispatch('updateMessage', {
                    teamId: this.$store.state.currentTeamId,
                    messageId: this.message.id,
                    subject: this.editSubject.trim(),
                    message: this.editBody.trim(),
                })
                this.editing = false
                showSuccess(t('teamhub', 'Message updated'))
            } catch (error) {
                showError(t('teamhub', 'Failed to update message'))
            } finally {
                this.saving = false
            }
        },
        async loadPollResults() {
            try {
                const response = await axios.get(
                    generateUrl(`/apps/teamhub/api/v1/messages/${this.message.id}/poll-results`)
                )
                this.pollResults = response.data
            } catch (error) {
            }
        },
        async vote(optionIndex) {
            if (this.votingInProgress || this.pollResults.userVote === optionIndex || this.isPollClosed) return
            
            this.votingInProgress = true
            try {
                const response = await axios.post(
                    generateUrl(`/apps/teamhub/api/v1/messages/${this.message.id}/vote`),
                    { optionIndex }
                )
                this.pollResults = response.data
                showSuccess(t('teamhub', 'Vote recorded'))
            } catch (error) {
                showError(t('teamhub', 'Failed to vote'))
            } finally {
                this.votingInProgress = false
            }
        },
        async closePoll() {
            // v4.22.27: Nextcloud's dialog, not window.confirm(). Closing a
            // poll ends the vote but deletes nothing, so the button is primary.
            if (!await confirmAction({
                name: t('teamhub', 'Close poll'),
                text: t('teamhub', 'Close this poll? No more votes will be accepted.'),
                labelConfirm: t('teamhub', 'Close poll'),
                destructive: false,
            })) {
                return
            }
            
            try {
                await axios.post(
                    generateUrl(`/apps/teamhub/api/v1/messages/${this.message.id}/close-poll`)
                )
                this.message.pollClosed = true
                showSuccess(t('teamhub', 'Poll closed'))
            } catch (error) {
                const errorMsg = error?.response?.data?.error || error?.message || 'Unknown error'
                showError(t('teamhub', 'Failed to close poll: {error}', { error: errorMsg }))
            }
        },
        async markSolved(commentId) {
            try {
                await axios.post(
                    generateUrl(`/apps/teamhub/api/v1/messages/${this.message.id}/mark-solved`),
                    { commentId }
                )
                this.message.questionSolved = true
                this.message.solvedCommentId = commentId
                showSuccess(t('teamhub', 'Question marked as solved'))
                // Refresh to show updated state
                this.$store.dispatch('fetchComments', this.message.id)
            } catch (error) {
                const errorMsg = error?.response?.data?.error || error?.message || 'Unknown error'
                showError(t('teamhub', 'Failed to mark question as solved: {error}', { error: errorMsg }))
            }
        },
        async unmarkSolved() {
            try {
                await axios.post(
                    generateUrl(`/apps/teamhub/api/v1/messages/${this.message.id}/unmark-solved`)
                )
                this.message.questionSolved = false
                this.message.solvedCommentId = null
                showSuccess(t('teamhub', 'Question unmarked'))
                // Refresh to show updated state
                this.$store.dispatch('fetchComments', this.message.id)
            } catch (error) {
                const errorMsg = error?.response?.data?.error || error?.message || 'Unknown error'
                showError(t('teamhub', 'Failed to unmark question: {error}', { error: errorMsg }))
            }
        },

        // ── Decision flow ───────────────────────────────────────────────────

        impactLabel(impact) {
            if (impact === 'high')   return t('teamhub', 'High')
            if (impact === 'medium') return t('teamhub', 'Medium')
            if (impact === 'low')    return t('teamhub', 'Low')
            return t('teamhub', 'Unknown')
        },

        statusLabel(status) {
            // TRANSLATORS: status pill — proposer finalized; awaiting approver decision
            if (status === 'finalized')  return t('teamhub', 'Awaits approval')
            if (status === 'approved')   return t('teamhub', 'Approved')
            if (status === 'denied')     return t('teamhub', 'Denied')
            if (status === 'withdrawn')  return t('teamhub', 'Withdrawn')
            // Legacy fallback for stale rows
            if (status === 'decided')    return t('teamhub', 'Approved')
            // 'open' / 'proposed' / unknown
            return t('teamhub', 'Open')
        },

        openWithdrawDialog() {
            this.withdrawReason = ''
            this.showWithdrawDialog = true
        },

        async confirmWithdraw() {
            const reason = this.withdrawReason.trim()
            if (!reason) return
            this.withdrawing = true
            try {
                await this.$store.dispatch('withdrawDecision', {
                    decisionId: this.decision.id,
                    reason,
                    messageId: this.message.id,
                })
                showSuccess(t('teamhub', 'Decision withdrawn'))
                this.showWithdrawDialog = false
                this.withdrawReason = ''
                // Refresh comments view to update lock state.
                this.$store.dispatch('fetchComments', this.message.id)
            } catch (error) {
                const errorMsg = error?.response?.data?.error || error?.message || 'Unknown error'
                showError(t('teamhub', 'Failed to withdraw: {error}', { error: errorMsg }))
            } finally {
                this.withdrawing = false
            }
        },

        /**
         * Called by CommentsSection when the user clicks "Mark as best answer"
         * on a specific comment. We open a confirmation dialog before actually
         * calling the API — the action is irreversible.
         */
        onMarkDecisionBest(commentId) {
            this.markingCommentId = commentId
            this.showMarkDialog = true
        },

        cancelMark() {
            this.showMarkDialog = false
            this.markingCommentId = null
        },

        async confirmMark() {
            if (!this.markingCommentId) return
            this.marking = true
            try {
                // Session H: dispatch the new finalizeDecision action.
                // (markDecisionBest is still available as a backward-compat alias.)
                await this.$store.dispatch('finalizeDecision', {
                    decisionId: this.decision.id,
                    commentId: this.markingCommentId,
                    messageId: this.message.id,
                })
                showSuccess(t('teamhub', 'Decision finalized: awaiting approval'))
                this.showMarkDialog = false
                this.markingCommentId = null
                this.$store.dispatch('fetchComments', this.message.id)
            } catch (error) {
                const errorMsg = error?.response?.data?.error || error?.message || 'Unknown error'
                showError(t('teamhub', 'Failed to finalize: {error}', { error: errorMsg }))
            } finally {
                this.marking = false
            }
        },
        getPercentage(index) {
            if (this.pollResults.totalVotes === 0) return 0
            const votes = this.pollResults.votes[index] || 0
            return Math.round((votes / this.pollResults.totalVotes) * 100)
        },
        getPollVotes(index) {
            const votes = this.pollResults.votes[index] || 0
            // TRANSLATORS: vote count for a single poll option, e.g. "1 vote" / "5 votes"
            return n('teamhub', '{n} vote', '{n} votes', votes, { n: votes })
        },
    },
}
</script>

<style scoped>
.message-card {
    background: var(--color-main-background);
    border: 1px solid var(--color-border);
    border-radius: var(--border-radius-element);
    padding: 20px;
    width: 100%;
    box-sizing: border-box;
    box-shadow: 0 1px 3px var(--color-box-shadow);
    transition: box-shadow var(--animation-quick) ease;
}

.message-card:hover {
    box-shadow: 0 2px 8px var(--color-box-shadow);
}

/* A neutral separator, not a state background: the state is said by the
   priority badge, the solved banner and the *Pinned* heading. A state fill
   on the whole message would swamp the feed. */
.message-card--priority {
    background: var(--color-background-dark);
}

.message-card--question-solved {
    background: var(--color-background-dark);
}

.message-card--pinned {
    background: var(--color-background-dark);
}

.message-card__header {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px 12px;
    margin-bottom: 16px;
}

.message-card__meta {
    display: flex;
    flex-direction: column;
    gap: 4px;
    /* Room for a date and time on one line; below it the buttons wrap. */
    flex: 1 1 180px;
    min-width: 0;
}

.message-card__actions {
    display: flex;
    align-items: center;
    gap: var(--th-space-xs);
    margin-inline-start: auto;
}

.message-card__author {
    font-weight: 600;
    font-size: var(--th-font-body);
    color: var(--color-main-text);
}

.message-card__date {
    font-size: var(--th-font-meta);
    color: var(--color-text-maxcontrast);
}

.message-card__priority-badge {
    font-size: var(--th-font-micro);
    padding: 4px 8px;
    border-radius: var(--border-radius-pill);
    background: var(--color-error);
    color: white;
    font-weight: 600;
    white-space: nowrap;
    margin-inline-start: auto;
    flex-shrink: 0;
}

.message-card__question-badge-subtle {
    display: flex;
    align-items: center;
    color: var(--color-primary-element);
    opacity: 0.8;
    margin-inline-start: auto;
    flex-shrink: 0;
}

.message-card__subject {
    font-size: 1.1em;
    font-weight: 700;
    margin: 0 0 12px;
    color: var(--color-main-text);
    word-break: break-word;
    line-height: 1.4;
}

.message-card__body {
    color: var(--color-main-text);
    font-size: var(--th-font-body);
    line-height: 1.7;
    word-break: break-word;
    overflow-wrap: anywhere;
    margin-bottom: 16px;
}

.message-card__body :deep(code) {
    background: var(--color-background-dark);
    padding: 4px 8px;
    border-radius: var(--border-radius-small);
    font-family: monospace;
    font-size: var(--th-font-meta);
}

.message-card__body :deep(pre) {
    background: var(--color-background-dark);
    padding: 12px;
    border-radius: var(--border-radius-element);
    overflow-x: auto;
    margin: 12px 0;
}

.message-card__body :deep(a) {
    color: var(--color-primary-element);
    text-decoration: underline;
}

/* NC's global styles reset font-style/list-style on these tags — restore them
   so markdown italics and bullet lists render as users expect. */
.message-card__body :deep(em) {
}

.message-card__body :deep(strong) {
    font-weight: 700;
}

.message-card__body :deep(ul),
.message-card__body :deep(ol) {
    margin: 8px 0;
    padding-inline-start: 28px;
}

.message-card__body :deep(ul) {
    list-style: disc outside;
}

.message-card__body :deep(ol) {
    list-style: decimal outside;
}

.message-card__body :deep(li) {
    margin: 4px 0;
}

/* @mention rendered pill in message body */
.message-card__body :deep(.teamhub-mention) {
    display: inline-block;
    padding: 0 4px;
    border-radius: var(--border-radius-small);
    background: var(--color-primary-light);
    color: var(--color-primary-element);
    font-weight: 500;
    cursor: default;
}

/* v4.7.4 — the edit provenance line. Quiet by design: it is a fact about
   the message, not part of it, so it takes the muted meta treatment rather
   than competing with the body. Sits above the comment toggle, so it reads
   as the last word on the message itself. */
.message-card__edited {
    margin-top: 12px;
    color: var(--color-text-maxcontrast);
    font-size: var(--th-font-micro);
    line-height: var(--th-line-height-body);
}

/* v4.9.9 — the Source line of a mirrored OpenProject news item: the same
   muted meta treatment as the edited line, the pill in the feed's
   OpenProject ink so the two places the item appears agree. */
.message-card__origin {
    display: flex;
    align-items: center;
    gap: var(--th-space-xs);
    margin-top: var(--th-space-md);
    color: var(--color-text-maxcontrast);
    font-size: var(--th-font-micro);
    line-height: var(--th-line-height-body);
}

.message-card__origin-pill {
    display: inline-flex;
    align-items: center;
    gap: var(--th-space-xxs);
    color: var(--color-main-text);
    text-decoration: none;
}

a.message-card__origin-pill:hover,
a.message-card__origin-pill:focus-visible {
    background: var(--color-background-hover);
}

a.message-card__origin-pill:focus-visible {
    outline: 2px solid var(--color-primary-element);
    outline-offset: 2px;
}

.message-card__origin-icon {
    display: inline-flex;
}

.message-card__footer {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: var(--th-space-sm);
    margin-top: 16px;
    padding-top: 12px;
    border-top: 1px solid var(--color-border);
}

.message-card__reactions {
    flex: 1 1 auto;
    min-width: 0;
}

.comments-enter-active, .comments-leave-active {
    transition: opacity var(--animation-quick), transform var(--animation-quick);
}
.comments-enter, .comments-leave-to {
    opacity: 0;
    transform: translateY(-4px);
}

/* ── Link / attachment preview cards ──────────────────────────────────── */
.message-card__previews {
    display: flex;
    flex-direction: column;
    gap: 8px;
    margin-bottom: 16px;
}

/* Base card — shared by all three types */
.message-preview {
    display: flex;
    align-items: stretch;
    border: 1px solid var(--color-border);
    border-radius: var(--border-radius-element);
    overflow: hidden;
    text-decoration: none;
    color: inherit;
    background: var(--color-background-hover);
    transition: box-shadow var(--animation-quick), border-color var(--animation-quick);
}

.message-preview:hover {
    border-color: var(--color-primary-element);
    box-shadow: 0 2px 8px var(--color-box-shadow);
}

/* ── Image thumbnail card ──────────────────────────────────────────────── */
.message-preview--image-only {
    flex-direction: column;
    align-items: flex-start;
    max-width: 360px;
    background: var(--color-background-dark);
}

.message-preview__thumbnail {
    width: 100%;
    max-height: 220px;
    object-fit: cover;
    display: block;
    border-radius: var(--border-radius-element) var(--border-radius-element) 0 0;
}

.message-preview__image-caption {
    display: block;
    padding: 8px 8px;
    font-size: var(--th-font-meta);
    color: var(--color-text-maxcontrast);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    max-width: 100%;
    box-sizing: border-box;
}

/* ── OG / rich link card ───────────────────────────────────────────────── */
.message-preview--og {
    max-height: 110px;
}

.message-preview__og-image {
    width: 130px;
    min-width: 130px;
    object-fit: cover;
    flex-shrink: 0;
    background: var(--color-background-dark);
}

/* ── File fallback card ────────────────────────────────────────────────── */
.message-preview--file {
    align-items: center;
    padding: 8px 16px;
    gap: 12px;
}

.message-preview__file-icon {
    flex-shrink: 0;
    color: var(--color-text-maxcontrast);
}

/* ── Shared body / text ────────────────────────────────────────────────── */
.message-preview__body {
    display: flex;
    flex-direction: column;
    justify-content: center;
    gap: 4px;
    padding: 8px 16px;
    overflow: hidden;
    flex: 1;
}

.message-preview--file .message-preview__body {
    padding: 0;
}

.message-preview__provider {
    font-size: var(--th-font-micro);
    font-weight: 600;
    color: var(--color-primary-element);
}

.message-preview__title {
    font-size: var(--th-font-meta);
    font-weight: 600;
    color: var(--color-main-text);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.message-preview__desc {
    font-size: var(--th-font-meta);
    color: var(--color-text-maxcontrast);
    overflow: hidden;
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    line-height: 1.4;
}

/* v4.14.1: the poll block was built at card scale (16px padding on the
   frame, 16px on every option, a 2px border and 16px footer gutters), so a
   four-option poll stood twice as tall as the Decisions or Members widget
   beside it on the dashboard. Everything here is the same poll at widget
   density: one grid step of padding on the frame, a 1px hairline per option
   and half the footer gutter. Nothing about the text size changed — the
   options still read at body size. */
.poll-widget {
    display: flex;
    flex-direction: column;
    gap: var(--th-space-xs);
    margin-top: var(--th-space-md);
    margin-bottom: var(--th-space-xs);
    border: 1px solid var(--color-border);
    border-radius: var(--border-radius-element);
    padding: var(--th-space-sm);
    background: var(--color-background-hover);
}

.poll-option {
    position: relative;
    padding: var(--th-space-xs) var(--th-space-sm);
    border-radius: var(--border-radius-element);
    background: var(--color-main-background);
    border: 1px solid var(--color-border);
    overflow: hidden;
    transition: all var(--animation-quick);
}

.poll-option--clickable {
    cursor: pointer;
}

.poll-option--clickable:hover {
    border-color: var(--color-primary-element);
    transform: translateX(3px);
}

/* v3.100.14: full-saturation voted state per SKILLS.md
   (was --color-primary-element-light). */
.poll-option--voted {
    border-color: var(--color-primary-element);
    background: var(--color-primary-element);
    color: var(--color-primary-element-text);
}

.poll-option__bar {
    position: absolute;
    inset-inline-start: 0;
    top: 0;
    bottom: 0;
    background: var(--color-primary-element);
    opacity: 0.15;
    transition: width var(--animation-slow) ease;
}

.poll-option__content {
    position: relative;
    display: flex;
    justify-content: space-between;
    align-items: center;
    z-index: 1;
}

.poll-option__text {
    font-weight: 500;
    font-size: var(--th-font-body);
}

/* Right-side cluster: checkmark + vote count */
.poll-option__right {
    display: flex;
    align-items: center;
    gap: 4px;
}

/* Checkmark shown on voted option — non-color indicator (WCAG 1.4.1) */
.poll-option__voted-icon {
    color: var(--color-primary-element);
    flex-shrink: 0;
}

.poll-option__votes {
    font-size: var(--th-font-meta);
    color: var(--color-text-maxcontrast);
    font-weight: 600;
}

.poll-footer {
    display: flex;
    align-items: center;
    gap: var(--th-space-sm);
    margin-top: var(--th-space-xs);
    padding-top: var(--th-space-sm);
    border-top: 1px solid var(--color-border);
    font-size: var(--th-font-meta);
    color: var(--color-text-maxcontrast);
}

.poll-closed-label {
    font-weight: 600;
    color: var(--color-text-maxcontrast);
}

/* Question solved banner */
.question-solved-banner {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-top: 16px;
    padding: 12px 16px;
    background: var(--color-success);
    color: var(--color-main-background);
    border-radius: var(--border-radius-element);
    font-size: var(--th-font-body);
    font-weight: 600;
}

/* ── Decision card ──────────────────────────────────────────────────────── */
.message-card--decision {
    padding-inline-start: var(--default-clickable-area, 16px);
}

.message-card--decision-denied {
    opacity: 0.95;
}

.message-card--decision-withdrawn {
    opacity: 0.92;
}

/* Decision badge in header */
/* v3.100.14: full-saturation decision badge per SKILLS.md
   (was --color-primary-element-light). */
.message-card__decision-badge {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 4px 8px;
    border-radius: var(--border-radius-pill);
    font-size: var(--th-font-meta);
    font-weight: 600;
    background: var(--color-primary-element);
    color: var(--color-primary-element-text);
}

/* v3.100.14: impact badges — full-saturation state per SKILLS.md
   (were 16% color-mix soft tints). */
.message-card__decision-badge--high {
    background: var(--color-error);
    color: var(--color-error-text);
}

.message-card__decision-badge--medium {
    background: var(--color-warning);
    color: var(--color-warning-text);
}

.message-card__decision-badge--low {
    background: var(--color-success);
    color: var(--color-success-text);
}

.message-card__decision-badge-dot {
    opacity: 0.5;
    padding: 0 4px;
}

.message-card__decision-badge-impact,
.message-card__decision-badge-status {
    white-space: nowrap;
}

/* Decision body block */
.decision-block {
    display: flex;
    flex-direction: column;
    gap: 8px;
    margin-top: 12px;
}

.decision-meta {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    font-size: var(--th-font-meta);
    color: var(--color-text-maxcontrast);
}

.decision-meta__category {
    padding: 4px 8px;
    border: 1px solid var(--color-border);
    border-radius: var(--border-radius-pill);
    color: var(--color-main-text);
}

.decision-actions {
    display: flex;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
    padding: 8px 8px;
    background: var(--color-background-hover);
    border-radius: var(--border-radius-small);
}

.decision-actions__hint {
    font-size: var(--th-font-meta);
    color: var(--color-text-maxcontrast);
    flex: 1;
    min-width: 200px;
}

.decision-banner {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 12px 16px;
    border-radius: var(--border-radius-element);
    font-size: var(--th-font-body);
}

.decision-banner__body {
    display: flex;
    flex-direction: column;
    gap: 4px;
    flex: 1;
}

.decision-banner__sub {
    font-size: var(--th-font-meta);
    font-weight: normal;
    opacity: 0.85;
}

/* v3.100.14: decision banners — full-saturation state per SKILLS.md
   § "State-coloured backgrounds" (were 10-14% color-mix soft tints
   with fallback #hex values that also violated the theme-token rule).
   The comment on --approved referenced an older interpretation of the
   rule; SKILLS.md's canonical pattern is fill + matching -text token. */
.decision-banner--finalized {
    background: var(--color-warning);
    border: 1px solid var(--color-warning);
    color: var(--color-warning-text);
}

.decision-banner--approved {
    background: var(--color-success);
    border: 1px solid var(--color-success);
    color: var(--color-success-text);
}

.decision-banner--approved :deep(button:disabled) {
    color: var(--color-text-success);
    opacity: 0.7;
}

.decision-banner--denied {
    background: var(--color-error);
    border: 1px solid var(--color-error);
    color: var(--color-error-text);
}

.decision-banner--withdrawn {
    background: var(--color-background-dark);
    color: var(--color-text-maxcontrast);
    border: 1px solid var(--color-border);
}

/* Withdraw dialog */
.decision-dialog__intro {
    margin: 0 0 12px 0;
    color: var(--color-text-maxcontrast);
}

.decision-withdraw-textarea {
    width: 100%;
    box-sizing: border-box;
}

.decision-required {
    color: var(--color-text-error);
    margin-inline-start: 4px;
}

.message-card__edit {
    display: flex;
    flex-direction: column;
    gap: 8px;
    margin: 8px 0;
}

.message-card__edit-label {
    font-size: var(--th-font-meta);
    font-weight: 500;
    color: var(--color-text-maxcontrast);
    margin-bottom: -4px; /* tighten gap between label and its input */
}

.message-card__edit-subject,
.message-card__edit-body {
    width: 100%;
    padding: 8px 8px;
    border: 1px solid var(--color-border-dark);
    border-radius: var(--border-radius-small);
    background: var(--color-main-background);
    color: var(--color-main-text);
    font-size: var(--th-font-body);
    font-family: inherit;
    box-sizing: border-box;
    resize: vertical;
}

.message-card__edit-subject:focus,
.message-card__edit-body:focus {
    border-color: var(--color-primary-element);
}

/* Explicit keyboard focus ring — suppressed for pointer/touch (2.4.7) */
.message-card__edit-subject:focus-visible,
.message-card__edit-body:focus-visible {
    outline: 2px solid var(--color-primary-element);
    outline-offset: 2px;
}

/* Voted poll option focus ring */
.poll-option:focus-visible {
    outline: 2px solid var(--color-primary-element);
    outline-offset: 2px;
    border-radius: var(--border-radius-small);
}

.message-card__edit-actions {
    display: flex;
    gap: 8px;
}

/* Markdown toolbar beneath the edit textarea — same border treatment as
   PostMessageForm's toolbar so the chrome reads consistently. */
.message-card__edit-md-toolbar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 4px;
    padding: 4px 4px;
    border: 1px solid var(--color-border);
    border-top: none;
    border-radius: 0 0 var(--border-radius-small) var(--border-radius-small);
    background: var(--color-background-hover);
    margin-top: -8px; /* close the gap from the textarea above */
}

/* ── Inline images in the message body (the "smart frame") ──────────────────
   Scale to fit the column without cropping. max-width keeps wide images inside
   the card even if an explicit width="" was larger; object-fit: contain means
   a width/height combination never distorts or crops. */
.message-card__body :deep(img.teamhub-inline-image) {
    display: block;
    max-width: 100%;
    height: auto;
    max-height: 400px;
    object-fit: contain;
    border-radius: var(--border-radius-small);
    margin: 8px 0;
    cursor: zoom-in;
    background: var(--color-background-dark);
}

.message-card__body :deep(img.teamhub-inline-image):focus-visible {
    outline: 2px solid var(--color-primary-element);
    outline-offset: 2px;
}

/* ── Full-size image lightbox ─────────────────────────────────────────────
   z-index above NcModal (~10000) and NC toast/notification layers. The
   element is teleported to <body> so it escapes any parent stacking
   context — z-index alone wouldn't have been enough. */
.teamhub-lightbox {
    position: fixed;
    inset: 0;
    z-index: 100000;
    display: flex;
    align-items: center;
    justify-content: center;
    background: var(--color-box-shadow);
    cursor: zoom-out;
}

.teamhub-lightbox__img {
    max-width: 92vw;
    max-height: 92vh;
    object-fit: contain;
    border-radius: var(--border-radius-small);
    cursor: default;
}

/* Doubled to outrank NcButton's own `position: relative` (v4.22.52). */
.teamhub-lightbox__close.teamhub-lightbox__close {
    position: absolute;
    top: 16px;
    inset-inline-end: 16px;
    color: white;
}

/* ── Insert-image dialog ────────────────────────────────────────────────── */
.teamhub-image-dialog {
    display: flex;
    flex-direction: column;
    gap: 12px;
    padding: 4px 0;
    min-width: 320px;
}

.teamhub-image-dialog__hint {
    font-size: var(--th-font-meta);
    color: var(--color-text-maxcontrast);
    margin: 0;
}

.teamhub-image-dialog__divider {
    font-size: var(--th-font-meta);
    color: var(--color-text-maxcontrast);
    text-align: center;
    margin: 0;
    position: relative;
}
.teamhub-image-dialog__divider::before,
.teamhub-image-dialog__divider::after {
    content: "";
    position: absolute;
    top: 50%;
    width: calc(50% - 60px);
    height: 1px;
    background: var(--color-border);
}
.teamhub-image-dialog__divider::before { left: 0; }
.teamhub-image-dialog__divider::after  { right: 0; }
</style>
