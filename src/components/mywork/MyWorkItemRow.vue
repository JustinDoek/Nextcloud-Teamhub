<template>
	<li class="mywork-row" :class="rowClasses">
		<!-- ── Column 1: type glyph + title + resource name ─────────────── -->
		<div class="mywork-row__main">
			<!-- The same glyph the team tab bar uses for this resource's tab,
			     so the row says "this lives in Deck" before a word is read.
			     v4.5.28 — tinted with its team's own colour, the one the team
			     pill in the team column already carries, and with the grey
			     chip behind it removed. Two things on a row that belong to the
			     same team now say so in the same colour. -->
			<span
				v-if="!brief"
				class="mywork-row__glyph"
				aria-hidden="true">
				<component :is="resourceIcon" :size="iconToolbar" />
			</span>

			<span class="mywork-row__text">
				<NcButton
					class="mywork-row__title"
					:title="t('teamhub', 'Open {title}', { title: item.title })"
					@click="$emit('open', item)"
					variant="tertiary">
					{{ item.title }}
				</NcButton>
				<span v-if="!brief" class="mywork-row__sub">
					<!-- Which source this came from, as a real chip rather
					     than trailing grey text. With three providers this is
					     the fastest way to tell a Deck card from a decision,
					     and it carries the same glyph as the tab it opens. -->
					<span class="mywork-row__source">
						<component :is="providerIcon" :size="iconInline" aria-hidden="true" />
						{{ providerName }}
					</span>
					<span v-if="item.subtitle" class="mywork-row__resource">{{ item.subtitle }}</span>
					<!-- v4.10.20 — a row that is a step of a workflow between
					     people says the word. It used to say it only through
					     the branch glyph on the standalone workflow rows, and
					     a glyph is not a label: the two kinds of row sit in
					     one list, so the same chip marks both. Justin,
					     2026-09-22: "the icon only is not enough." -->
					<NcChip
						v-if="workflow"
						no-close
						variant="tertiary"
						class="mywork-row__flag"
						:text="t('teamhub', 'Workflow')">
						<template #icon><SourceBranch :size="iconInline" /></template>
					</NcChip>
					<!-- Only when the deadline column is not already saying it.
					     On an overdue row "URGENT" beside "Overdue by 16 days"
					     is the same fact twice, and it was the loudest thing
					     on every row in Justin's screenshot. -->
					<span
						v-if="item.priority === 'urgent' && due.tone !== 'overdue'"
						class="mywork-row__flag mywork-row__flag--urgent">
						{{ priorityLabel(item.priority) }}
					</span>
					<span v-if="isSnoozed" class="mywork-row__flag" :title="snoozedLabel">
						<AlarmSnooze :size="iconInline" aria-hidden="true" />
						{{ t('teamhub', 'Snoozed') }}
					</span>
					<!-- v4.9.7 — a row that leaves TeamHub says so before it is
					     opened. Generic on `metadata.opensIn` (the app's name,
					     set by the provider): OpenProject is the first source
					     whose rows open in another application entirely. -->
					<span
						v-if="opensIn"
						class="mywork-row__flag mywork-row__flag--external"
						:title="t('teamhub', 'Opens in {app}, in a new tab', { app: opensIn })">
						<OpenInNew :size="iconInline" aria-hidden="true" />
						{{ opensIn }}
					</span>
					<!-- v4.20.29 — the page a quick task was made on. The row's
					     title opens the task; this opens what the task is about,
					     so whoever picks it up lands where the problem was.
					     Generic on `metadata.sourceUrl`; the server only sends
					     one that points into this instance. -->
					<a
						v-if="sourceUrl"
						class="mywork-row__flag mywork-row__flag--page"
						:href="sourceUrl"
						:title="t('teamhub', 'Open the page this task was made on')">
						<LinkVariant :size="iconInline" aria-hidden="true" />
						{{ t('teamhub', 'Open page') }}
					</a>
					<!-- v4.8.19 — who has answered, on any row whose source
					     sends a roster. The provider has always put it in
					     metadata; until now nothing rendered it, so "waiting
					     for others" could not say which others. Generic on
					     `metadata.reviewers`, not a file-review branch: the
					     next source with a per-person roster gets it free. -->
					<NcButton
						v-if="roster.length"
						class="mywork-row__flag mywork-row__roster-toggle"
						:aria-expanded="rosterOpen ? 'true' : 'false'"
						:title="rosterSummary"
						@click="rosterOpen = !rosterOpen"
						variant="tertiary">
						<template #icon>
							<ChevronDown v-if="!rosterOpen" :size="iconInline" aria-hidden="true" />
							<ChevronUp v-else :size="iconInline" aria-hidden="true" />
						</template>
						{{ rosterSummary }}
					</NcButton>
					<!-- v4.10.1 — a procedure on the row, on any row whose
					     source sends one as `metadata.steps` (translated
					     sentences, in order). The team-space administrator
					     items are the first: the work they describe is done
					     by somebody else's hands in Files and Manage team, so
					     the row has to say what to do rather than offer a
					     button. Same disclosure pattern as the roster. -->
					<!-- v4.10.2 — a row that is one step of a workflow between
					     people (`metadata.workflow`) says which step it is at,
					     and folds out the whole workflow. One disclosure for
					     the workflow and the procedure together: the tracker
					     says where we are, the steps say what to do here. -->
					<NcButton
						v-if="steps.length || workflow"
						class="mywork-row__flag mywork-row__roster-toggle"
						:aria-expanded="stepsOpen ? 'true' : 'false'"
						:title="stepsSummary"
						@click="stepsOpen = !stepsOpen"
						variant="tertiary">
						<template #icon>
							<ChevronDown v-if="!stepsOpen" :size="iconInline" aria-hidden="true" />
							<ChevronUp v-else :size="iconInline" aria-hidden="true" />
						</template>
						{{ stepsSummary }}
					</NcButton>
				</span>
			</span>
		</div>

		<!-- ── Column 2: team badge ─────────────────────────────────────── -->
		<div class="mywork-row__cell mywork-row__cell--team">
			<!-- v4.21.10 — a personal row (a setup task) has no team to open. -->
			<NcButton
				v-if="item.teamId"
				class="mywork-row__team"
				:title="t('teamhub', 'Open team {team}', { team: item.teamName })"
				@click="$emit('open-team', item)"
				variant="tertiary">
				{{ item.teamName }}
			</NcButton>
			<span
				v-if="extraTeamCount > 0"
				class="mywork-row__team-more"
				:title="t('teamhub', 'This resource is also linked to other teams you are in.')">
				{{ n('teamhub', '+{n} other team', '+{n} other teams', extraTeamCount, { n: extraTeamCount }) }}
			</span>
		</div>

		<!-- ── Column 3: why is this here, and who is it on ─────────────── -->
		<div v-if="!brief" class="mywork-row__cell mywork-row__cell--reason">
			<NcAvatar
				v-if="reasonAvatarUid"
				:user="reasonAvatarUid"
				:display-name="reasonAvatarName"
				:size="AVATAR_SM"
				:hide-status="true"
				:disable-menu="true"
				class="mywork-row__avatar" />
			<span v-else class="mywork-row__reason-glyph" aria-hidden="true">
				<InformationOutline :size="iconInline" />
			</span>
			<span class="mywork-row__reason-text" :title="fullReason">{{ shortReason }}</span>
		</div>

		<!-- ── Column 4: deadline ───────────────────────────────────────── -->
		<div v-if="!brief" class="mywork-row__cell mywork-row__cell--due">
			<span
				v-if="due.text"
				class="mywork-row__due"
				:class="'mywork-row__due--' + due.tone"
				:title="dueTitle">
				<AlertCircleOutline v-if="due.tone === 'overdue'" :size="iconInline" aria-hidden="true" />
				{{ due.text }}
			</span>
			<span v-else class="mywork-row__due mywork-row__due--none">—</span>
		</div>

		<!-- ── Column 5: actions ────────────────────────────────────────────
		     v4.5.25 — one button and a menu, per Justin's mockup. Up to three
		     labelled action buttons used to sit here; with four sources and
		     twenty rows that was the loudest part of the page, and every row
		     shouting equally is the same as no row shouting. Open is the only
		     thing promoted because it is the only action every row has, and it
		     is the one that leads to all the others. Nothing was removed —
		     Approve, Reject and Complete are one click further away, in the
		     menu, where the deliberate actions belong. -->
		<div class="mywork-row__actions">
			<!-- v4.13.60 — in the compact view the button carries the verb
			     instead of the glyph: a row with no second line cannot show
			     what else is possible, so the one action worth taking is the
			     one thing that says itself. Open goes back into the menu,
			     which `visibleMenuActions` handles, so no row loses it. -->
			<NcButton
				v-if="compact && !brief"
				class="mywork-row__primary"
				variant="secondary"
				:disabled="busy"
				:aria-label="compactActionName"
				:title="compactActionName"
				@click="runAction(compactAction)">
				<template #icon><component :is="actionIcon(compactAction)" :size="iconBody" /></template>
				{{ actionLabel(compactAction) }}
			</NcButton>
			<NcButton
				v-else
				variant="secondary"
				:disabled="busy"
				:aria-label="t('teamhub', 'Open {title}', { title: item.title })"
				:title="t('teamhub', 'Open {title}', { title: item.title })"
				@click="$emit('open', item)">
				<template #icon><OpenInNew :size="iconBody" /></template>
			</NcButton>

			<NcActions
				v-if="visibleMenuActions.length || canSnooze"
				:aria-label="t('teamhub', 'More actions for {title}', { title: item.title })"
				:disabled="busy">
				<template v-for="action in visibleMenuActions" :key="action">
					<NcActionButton
						v-if="action !== 'snooze'"
						close-after-click
						@click="runAction(action)">
						<template #icon>
							<component :is="actionIcon(action)" :size="iconNav" />
						</template>
						{{ actionLabel(action) }}
					</NcActionButton>
				</template>

				<template v-if="canSnooze">
					<NcActionSeparator v-if="visibleMenuActions.length" />
					<NcActionCaption :name="t('teamhub', 'Snooze until')" />
					<NcActionButton
						v-for="preset in snoozeOptions"
						:key="preset.key"
						close-after-click
						@click="$emit('snooze', { item, preset: preset.key })">
						<template #icon><AlarmSnooze :size="iconNav" /></template>
						{{ preset.label }}
					</NcActionButton>
				</template>
			</NcActions>
		</div>

		<!-- ── Full-width roster panel (v4.8.19) ────────────────────────────
		     Spans every column so the names line up under the title rather
		     than inside the 200px reason cell. Only rendered when open, so a
		     list of twenty rows costs nothing until somebody asks. -->
		<ul v-if="rosterOpen && roster.length" class="mywork-row__roster">
			<li
				v-for="person in roster"
				:key="person.uid"
				class="mywork-row__roster-item">
				<NcAvatar
					:user="person.uid"
					:display-name="person.displayName"
					:size="AVATAR_SM"
					:hide-status="true"
					:disable-menu="true"
					class="mywork-row__avatar" />
				<span class="mywork-row__roster-name">{{ person.displayName }}</span>
				<span
					v-if="person.completedAt"
					class="mywork-row__roster-state mywork-row__roster-state--done">
					<Check :size="iconInline" aria-hidden="true" />
					{{ t('teamhub', 'Completed {date}', { date: formatAbsolute(person.completedAt) }) }}
				</span>
				<span v-else class="mywork-row__roster-state">
					{{ t('teamhub', 'Not yet') }}
				</span>
				<!-- The remark is the reviewer's own words and the only part
				     of their reasoning that outlives the review's chat room,
				     so it is shown in full rather than truncated. -->
				<span v-if="person.remark" class="mywork-row__roster-remark">
					“{{ person.remark }}”
				</span>
			</li>
		</ul>

		<!-- ── Full-width workflow tracker (v4.10.2) ────────────────────────
		     Every step of the workflow this row is part of, in order, with
		     the ones already done, the one we are at, and the ones to come —
		     so either party sees where the whole thing is, not only their
		     own row. Rendered from `metadata.workflow` alone; any provider
		     that attaches the same shape gets it. -->
		<ol
			v-if="stepsOpen && workflow"
			class="mywork-row__workflow"
			:aria-label="t('teamhub', 'Workflow: step {current} of {total}', { current: workflow.current, total: workflow.steps.length })">
			<li
				v-for="(step, index) in workflow.steps"
				:key="index"
				class="mywork-row__workflow-step"
				:class="'mywork-row__workflow-step--' + step.state"
				:aria-current="step.state === 'current' ? 'step' : null">
				<span class="mywork-row__workflow-marker" aria-hidden="true">
					<Check v-if="step.state === 'done'" :size="iconInline" />
					<span v-else class="mywork-row__workflow-dot" />
				</span>
				<span class="mywork-row__workflow-label">{{ step.label }}</span>
				<span v-if="step.state === 'done' && (step.actor || step.at)" class="mywork-row__workflow-meta">
					<template v-if="step.actor && step.at">{{ t('teamhub', '{actor}, {date}', { actor: step.actor, date: formatAbsolute(step.at) }) }}</template>
					<template v-else-if="step.actor">{{ step.actor }}</template>
					<template v-else>{{ formatAbsolute(step.at) }}</template>
				</span>
				<span v-else-if="step.state === 'current'" class="mywork-row__workflow-meta">{{ t('teamhub', 'Now') }}</span>
			</li>
		</ol>

		<!-- ── Full-width steps panel (v4.10.1) ─────────────────────────────
		     An ordered list: the numbers are the point, because the steps
		     are a sequence somebody follows, not a set of facts. A row with
		     both a roster and steps shows them one under the other. -->
		<ol v-if="stepsOpen && steps.length" class="mywork-row__steps">
			<li
				v-for="(step, index) in steps"
				:key="index"
				class="mywork-row__step">
				{{ step }}
			</li>
		</ol>
	</li>
</template>

<script>
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import { NcButton, NcActions, NcActionButton, NcActionSeparator, NcActionCaption, NcAvatar, NcChip } from '@nextcloud/vue'

import AlarmSnooze from 'vue-material-design-icons/AlarmSnooze.vue'
import AlarmOff from 'vue-material-design-icons/AlarmOff.vue'
import AlertCircleOutline from 'vue-material-design-icons/AlertCircleOutline.vue'
import Check from 'vue-material-design-icons/Check.vue'
import CheckCircleOutline from 'vue-material-design-icons/CheckCircleOutline.vue'
import Close from 'vue-material-design-icons/Close.vue'
import CommentEditOutline from 'vue-material-design-icons/CommentEditOutline.vue'
import CommentOutline from 'vue-material-design-icons/CommentOutline.vue'
import AccountArrowRight from 'vue-material-design-icons/AccountArrowRight.vue'
// v4.5.45 — Team admin rows (resource review).
import ShieldAccountOutline from 'vue-material-design-icons/ShieldAccountOutline.vue'
// v4.6.13 — team expiration rows, and requests to extend one.
import CalendarClock from 'vue-material-design-icons/CalendarClock.vue'
// v4.6.17 — somebody asking to join a team.
import AccountPlusOutline from 'vue-material-design-icons/AccountPlusOutline.vue'
// v4.8.18 — file reviews: the provider's own glyph, and the requester's
// Close review action.
import FileEyeOutline from 'vue-material-design-icons/FileEyeOutline.vue'
import BriefcaseOutline from 'vue-material-design-icons/BriefcaseOutline.vue'
// v4.9.7 — an OpenProject milestone's glyph.
import FlagOutline from 'vue-material-design-icons/FlagOutline.vue'
import ArchiveCheckOutline from 'vue-material-design-icons/ArchiveCheckOutline.vue'
import HelpCircleOutline from 'vue-material-design-icons/HelpCircleOutline.vue'
// v4.10.20 — the workflow chip's glyph, the same one WorkflowItemRow
// carries, so one mark means one thing across both kinds of row.
import SourceBranch from 'vue-material-design-icons/SourceBranch.vue'
// v4.8.19 — the roster panel's disclosure control.
import ChevronDown from 'vue-material-design-icons/ChevronDown.vue'
import ChevronUp from 'vue-material-design-icons/ChevronUp.vue'
import InformationOutline from 'vue-material-design-icons/InformationOutline.vue'
import OpenInNew from 'vue-material-design-icons/OpenInNew.vue'
import LinkVariant from 'vue-material-design-icons/LinkVariant.vue'
import VideoOutline from 'vue-material-design-icons/VideoOutline.vue'
import FileDocumentOutline from 'vue-material-design-icons/FileDocumentOutline.vue'
// v4.6.16 — the Email owner action on an expiring-team row.
import EmailOutline from 'vue-material-design-icons/EmailOutline.vue'
// Resource-type + provider glyphs — the SAME components the team tab bar
// uses, so an item's icon in My Work is the icon of the tab it opens.
import CardText from 'vue-material-design-icons/CardText.vue'
import Folder from 'vue-material-design-icons/Folder.vue'
// v4.10.1 — team spaces (Nextcloud 35): a folder that belongs to somebody.
import FolderAccountOutline from 'vue-material-design-icons/FolderAccountOutline.vue'
import Gavel from 'vue-material-design-icons/Gavel.vue'
import Calendar from 'vue-material-design-icons/Calendar.vue'
// v4.11.15 — team tasks. A ticked checkbox: a plain Calendar would read
// as a meeting, and tasks sit next to meetings in the queue.
import CheckboxMarkedOutline from 'vue-material-design-icons/CheckboxMarkedOutline.vue'
import RocketLaunchOutline from 'vue-material-design-icons/RocketLaunchOutline.vue'
import Puzzle from 'vue-material-design-icons/Puzzle.vue'
// v4.13.17 — a membership recertification: people, with a check.
import AccountCheckOutline from 'vue-material-design-icons/AccountCheckOutline.vue'

import {
	ACTION,
	ACTION_ICONS,
	CATEGORY,
	FALLBACK_ICON,
	PRIMARY_ACTIONS,
	PROVIDER_ICONS,
	RESOURCE_TYPE_ICONS,
	actionLabel,
	formatAbsolute,
	formatDue,
	priorityLabel,
	snoozePresets,
} from '../../constants/myWork.js'
import { ICON_INLINE, ICON_BODY, ICON_TOOLBAR, ICON_NAV, AVATAR_SM } from '../../constants/uiTokens.js'

/**
 * One row in the My Work queue.
 *
 * Laid out as four aligned columns — item, team, reason, deadline — plus
 * actions, so a queue of twenty rows scans vertically instead of forcing the
 * eye to re-parse each card. The columns collapse to a stacked block below
 * the tablet breakpoint, where alignment buys nothing and vertical space is
 * the scarce resource.
 *
 * Renders from the normalized work-item model only: there is no provider
 * branch anywhere in this component, which is what makes a new backend
 * provider free at the UI layer.
 */
export default {
	name: 'MyWorkItemRow',
	components: {
		LinkVariant,
		NcButton, NcActions, NcActionButton, NcActionSeparator, NcActionCaption, NcAvatar, NcChip,
		AlarmSnooze, AlarmOff, AlertCircleOutline,
		Check, CheckCircleOutline,
		Close, CommentEditOutline, CommentOutline, AccountArrowRight,
		InformationOutline, OpenInNew, VideoOutline, FileDocumentOutline, EmailOutline,
		CardText, Folder, FolderAccountOutline, Gavel, Calendar, CheckboxMarkedOutline, Puzzle, ShieldAccountOutline, CalendarClock,
		RocketLaunchOutline,
		AccountCheckOutline,
		AccountPlusOutline, FileEyeOutline, ArchiveCheckOutline, BriefcaseOutline, FlagOutline, HelpCircleOutline,
		ChevronDown, ChevronUp, SourceBranch,
	},
	props: {
		item: { type: Object, required: true },
		/** id → translated provider name, so the row can label its source. */
		providerNames: { type: Object, default: () => ({}) },
		/** True while an action on this row is in flight. */
		busy: { type: Boolean, default: false },
		/**
		 * The compact view (v4.13.60): one line per item — the subject,
		 * where it came from, the one action worth a button and the menu.
		 * The team, the reason and the deadline are what it trades away;
		 * all three are on the item itself once it is open.
		 */
		compact: { type: Boolean, default: false },
		/**
		 * v4.21.21 — the home screen's Due today (Justin, 2026-12-08): the
		 * subject, the team, Open and the menu, on one line. Everything
		 * else is on My Work, which this overview leads to.
		 */
		brief: { type: Boolean, default: false },
	},
	emits: ['open', 'open-team', 'action', 'snooze'],

	data() {
		return {
			/** v4.8.19 — the roster panel starts collapsed. */
			rosterOpen: false,
			/** v4.10.1 — so does the steps panel. */
			stepsOpen: false,
		}
	},

	computed: {
		iconInline() { return ICON_INLINE },
		iconBody() { return ICON_BODY },
		/** v4.5.30 — the row's type glyph stepped up one notch on the scale. */
		iconToolbar() { return ICON_TOOLBAR },
		iconNav() { return ICON_NAV },
		/**
		 * v4.20.2 — the template has bound `:size="AVATAR_SM"` while only the
		 * import existed, so the size was undefined and NcAvatar fell back to
		 * its own default. Found by `check:vue-names`.
		 */
		AVATAR_SM() { return AVATAR_SM },

		rowClasses() {
			return {
				'mywork-row--snoozed': this.isSnoozed,
				'mywork-row--completed': this.item.category === CATEGORY.COMPLETED,
				'mywork-row--compact': this.compact,
				'mywork-row--brief': this.brief,
			}
		},

		due() {
			return formatDue(this.item.dueAt)
		},

		/**
		 * When the date is TeamHub's own derived expiry rather than a real
		 * deadline in the source app, say so — presenting an invented
		 * deadline as the source's would be misleading.
		 */
		dueTitle() {
			if (!this.item.dueAt) {
				return ''
			}
			const absolute = formatAbsolute(this.item.dueAt)
			if (this.item.metadata?.dueAtIsDerived) {
				return t('teamhub', 'Expected by {date}. This is a TeamHub reminder, not a deadline set in the source app.', { date: absolute })
			}
			return t('teamhub', 'Due {date}', { date: absolute })
		},

		resourceIcon() {
			return RESOURCE_TYPE_ICONS[this.item.resourceType] || FALLBACK_ICON
		},

		providerIcon() {
			return PROVIDER_ICONS[this.item.providerId] || FALLBACK_ICON
		},

		providerName() {
			return this.providerNames[this.item.providerId] || this.item.providerId
		},

		isSnoozed() { return !!this.item.metadata?.snoozed },

		/**
		 * v4.20.29 — the page a task was made on. Checked again here, not
		 * only on the server: an `href` is the one place a bad value would
		 * do harm, and it must be on this origin.
		 */
		sourceUrl() {
			const url = this.item.metadata?.sourceUrl
			if (typeof url !== 'string' || !url.startsWith(window.location.origin + '/')) {
				return ''
			}
			return url
		},

		/** v4.9.7 — the name of the app a row opens in, when it is not TeamHub. */
		opensIn() {
			const app = this.item.metadata?.opensIn
			return typeof app === 'string' && app !== '' ? app : ''
		},

		/**
		 * v4.8.19 — the per-person roster a source may attach to an item.
		 *
		 * Shape: `[{ uid, displayName, completedAt, remark }]`. File reviews
		 * are the first source to send one; nothing here knows that, which is
		 * the point — a provider that attaches the same key gets the panel
		 * without a change in this file.
		 */
		roster() {
			const list = this.item.metadata?.reviewers
			return Array.isArray(list) ? list : []
		},

		rosterDone() {
			return this.roster.filter(r => !!r.completedAt).length
		},

		/**
		 * v4.10.1 — the procedure a source attached to the row, as
		 * `metadata.steps`: translated sentences in order. Only strings are
		 * kept, so a malformed entry drops out rather than rendering
		 * "[object Object]".
		 */
		steps() {
			const list = this.item.metadata?.steps
			return Array.isArray(list) ? list.filter(s => typeof s === 'string' && s !== '') : []
		},

		/**
		 * v4.10.2 — the workflow this row is one step of, as
		 * `metadata.workflow = { steps: [{ label, state, actor, at }], current }`
		 * with `state` one of done / current / pending. Validated to that
		 * shape; anything else is treated as absent.
		 */
		workflow() {
			const wf = this.item.metadata?.workflow
			if (!wf || !Array.isArray(wf.steps) || wf.steps.length === 0) {
				return null
			}
			const steps = wf.steps
				.filter(s => s && typeof s.label === 'string')
				.map(s => ({
					label: s.label,
					state: ['done', 'current', 'pending'].includes(s.state) ? s.state : 'pending',
					actor: typeof s.actor === 'string' && s.actor !== '' ? s.actor : null,
					at: Number.isFinite(s.at) && s.at > 0 ? s.at : null,
				}))
			if (steps.length === 0) {
				return null
			}
			const current = Number.isInteger(wf.current) && wf.current >= 1 && wf.current <= steps.length
				? wf.current
				: Math.max(1, steps.findIndex(s => s.state === 'current') + 1)
			return { steps, current }
		},

		stepsSummary() {
			if (this.workflow) {
				// TRANSLATORS: disclosure on a My Work row — which step of a multi-person workflow this row is at
				return t('teamhub', 'Step {current} of {total}', { current: this.workflow.current, total: this.workflow.steps.length })
			}
			return this.item.category === CATEGORY.COMPLETED
				? n('teamhub', '{n} detail', '{n} details', this.steps.length, { n: this.steps.length })
				: n('teamhub', '{n} step', '{n} steps', this.steps.length, { n: this.steps.length })
		},

		/**
		 * "2 of 4 reviewed". Not `n()`: both numbers vary independently, so
		 * there is no single count to pluralise on, and every language in the
		 * project renders this as one phrase with two placeholders.
		 */
		rosterSummary() {
			return t('teamhub', '{done} of {total} reviewed', {
				done: this.rosterDone,
				total: this.roster.length,
			})
		},

		snoozedLabel() {
			const until = this.item.metadata?.snoozedUntil
			return until
				? t('teamhub', 'Snoozed until {date}', { date: formatAbsolute(until) })
				: t('teamhub', 'Snoozed')
		},

		extraTeamCount() {
			return (this.item.metadata?.additionalTeamIds || []).length
		},

		/**
		 * The reason column shows a person where there is one — a requester,
		 * an approver, the assignee of a blocking card — because "who" is the
		 * fastest way to recognise an item you already know about.
		 */
		reasonAvatarUid() {
			return this.item.waitingFor?.type === 'user'
				? this.item.waitingFor.id
				: (this.item.metadata?.requester?.uid
					|| this.item.metadata?.blockedBy?.[0]?.assignee?.uid
					|| null)
		},

		reasonAvatarName() {
			return this.item.waitingFor?.type === 'user'
				? this.item.waitingFor.displayName
				: (this.item.metadata?.requester?.displayName
					|| this.item.metadata?.blockedBy?.[0]?.assignee?.displayName
					|| '')
		},

		/**
		 * A short label for the column, with the provider's full sentence kept
		 * on the tooltip. The full reason is often a whole clause ("You have
		 * been designated as an approver") which would wrap to three lines in
		 * a table cell and destroy the row rhythm.
		 */
		shortReason() {
			const party = this.item.waitingFor
			if (party?.displayName) {
				if (party.type === 'group') {
					return t('teamhub', 'Waiting for the group {name}', { name: party.displayName })
				}
				if (party.type === 'circle') {
					return t('teamhub', 'Waiting for the team {name}', { name: party.displayName })
				}
				return t('teamhub', 'Waiting for {name}', { name: party.displayName })
			}
			const blocker = this.item.metadata?.blockedBy?.[0]
			if (blocker) {
				return t('teamhub', 'Blocked by “{title}”', { title: blocker.title })
			}
			return this.item.reason
		},

		fullReason() {
			return this.item.reason
		},

		/**
		 * Everything the row can do, minus the two that are not menu items:
		 * Open has its own button, and Snooze has its own preset submenu below.
		 *
		 * Ordered by PRIMARY_ACTIONS first so the menu opens with the most
		 * consequential verb at the top — the ordering that used to decide
		 * which buttons were promoted now decides which entry the eye lands on.
		 */
		menuActions() {
			const available = this.item.availableActions || []
			const ranked = [
				...PRIMARY_ACTIONS.filter(a => available.includes(a)),
				...available.filter(a => !PRIMARY_ACTIONS.includes(a)),
			]
			return ranked.filter(a => a !== ACTION.SNOOZE && a !== ACTION.OPEN)
		},

		/**
		 * The compact view's one button (v4.13.60): the most consequential
		 * verb this row actually offers, or Open when it offers none.
		 *
		 * The full view promotes Open because it is the one action every
		 * row has and the one that leads to all the others (v4.5.25). A
		 * compact row has no second line to say what else is possible, so
		 * it promotes the verb instead and keeps Open in the menu — the
		 * same trade in the other direction.
		 */
		compactAction() {
			return this.menuActions[0] || ACTION.OPEN
		},

		/**
		 * What the menu holds, which depends on which view promoted what:
		 * whichever action is a button is not also an entry. Nothing is
		 * ever lost — Open rejoins the menu in compact, because that is
		 * the button the verb took.
		 */
		/**
		 * The compact button's accessible name: the verb *and* the subject.
		 *
		 * The visible label is the verb alone, which is the right length for
		 * a one-line row and useless on its own to anybody reading the page
		 * through a screen reader — twenty rows of "Approve, button" names
		 * no row. The full view's Open button has said "Open {title}" since
		 * v4.5.25 for the same reason; this is that, for a verb that varies.
		 */
		compactActionName() {
			// TRANSLATORS: accessible name of the one action button on a
			// compact My Work row. {action} is a verb already translated
			// ("Approve", "Complete", "Open"), {title} is the item's subject.
			return this.t('teamhub', '{action}: {title}', {
				action: this.actionLabel(this.compactAction),
				title: this.item.title,
			})
		},

		visibleMenuActions() {
			if (!this.compact) {
				return this.menuActions
			}
			const rest = this.menuActions.filter(a => a !== this.compactAction)
			return this.compactAction === ACTION.OPEN ? rest : [...rest, ACTION.OPEN]
		},

		canSnooze() {
			return (this.item.availableActions || []).includes(ACTION.SNOOZE)
		},

		/**
		 * Evaluated in a computed rather than at module scope, so `t()` runs
		 * after Nextcloud's l10n bundle has loaded.
		 */
		snoozeOptions() {
			return snoozePresets()
		},
	},

	methods: {
		t,
		n,
		priorityLabel,
		// v4.8.19 — the roster panel formats each completion time in the
		// template. Options API: a helper is only callable from the template
		// if it is exposed here (SKILLS.md § Exposing `t` and `n`).
		formatAbsolute,

		/**
		 * v4.10.1 — a source may give a shared verb its own words on one row
		 * (`metadata.actionLabels`, translated server-side): the team-space
		 * hand-over is DELEGATE and COMPLETE underneath, but reads "Hand to
		 * team owner" and "Close" on the row, because that is what those two
		 * clicks do there. Generic: any provider can do the same.
		 */
		actionLabel(action) {
			const own = this.item.metadata?.actionLabels?.[action]
			return typeof own === 'string' && own !== '' ? own : actionLabel(action)
		},

		actionIcon(action) {
			return ACTION_ICONS[action] || FALLBACK_ICON
		},

		/**
		 * Take one action, from the button or from the menu (v4.13.60).
		 *
		 * Open is not an action the parent performs — it opens the item — so
		 * it has always had its own event. Both views can now put Open in
		 * either place, so the choice of event belongs here rather than at
		 * each call site, where one of the four would have got it wrong.
		 *
		 * @param {string} action One of the ACTION values.
		 */
		runAction(action) {
			if (action === ACTION.OPEN) {
				this.$emit('open', this.item)
				return
			}
			this.$emit('action', { item: this.item, action })
		},

	},
}
</script>

<style scoped lang="scss">
/* Four content columns + actions. The template is shared with the section
   header in MyWorkView so the column captions line up with the cells. */
/* Column widths come from the parent (.mywork__groups) through the cascade,
   so the section header's captions and these cells cannot drift apart. The
   fallbacks keep the row usable if it is ever mounted outside that wrapper. */
.mywork-row {
	display: grid;
	grid-template-columns:
		minmax(0, 1fr)
		var(--th-mywork-col-team, 128px)
		var(--th-mywork-col-reason, minmax(0, 200px))
		var(--th-mywork-col-due, 148px)
		var(--th-mywork-col-actions, 236px);
	align-items: center;
	gap: 12px;
	padding: 8px 16px;
	border-top: 1px solid var(--color-border);
	background: var(--color-main-background);

	&:hover {
		background: var(--color-background-hover);
	}
}

/* ── The compact view (v4.5.25, rebuilt v4.13.60) ─────────────────────────
   One line per item: the subject, where it came from, the one action worth a
   button and the menu. That is Justin's list and it is four things, so the
   three cells that are not on it — the team, the reason and the deadline —
   are not hidden text but gone from the grid, which is what lets the title
   have the width they were using.

   `display: none` rather than `visibility`, so the cells give up their grid
   tracks too and the two-column template below is what the row actually
   lays out. The narrow-viewport rules at the foot of this file turn the row
   into a wrapping flex container and give those cells an `order`; one class
   more here (0,2,0 against 0,1,0) is what keeps compact compact on a phone
   without an `!important`.

   Everything the full row can do, the compact row can still do: the second
   line's disclosures move into nothing, but the roster and the workflow
   tracker are both on the item once it is open, and the menu holds every
   verb either view promoted. */
.mywork-row--compact {
	grid-template-columns: minmax(0, 1fr) auto;
	padding-top: 4px;
	padding-bottom: 4px;
	row-gap: 0;

	.mywork-row__cell,
	.mywork-row__roster,
	.mywork-row__workflow {
		display: none;
	}

	/* One line, so the glyph sits on it rather than at the top of a
	   two-line block. */
	.mywork-row__main {
		align-items: center;
	}

	/* Title and source on one line, not two: the second line *is* the thing
	   this view gives up, so the one piece of it worth keeping comes up
	   beside the title rather than under it. */
	.mywork-row__text {
		flex-direction: row;
		align-items: center;
		gap: var(--th-space-sm, 8px);
	}

	.mywork-row__sub {
		flex: 0 0 auto;
	}

	/* The source, and nothing else from that line. v4.8.20 kept the roster
	   disclosure here when compact was a density toggle and the row still had
	   a second line to keep it on; this view has one line and four things on
	   it, and "2 of 4 reviewed" is on the item it opens. */
	.mywork-row__sub > *:not(.mywork-row__source) {
		display: none;
	}

	/* The whole slack goes to the subject, which is the one thing a reader
	   scans a compact list for. */
	.mywork-row__title {
		flex: 0 1 auto;
		white-space: nowrap;
	}

	/* A labelled button, so it must not be squeezed to its ellipsis by a long
	   title in the column beside it. */
	.mywork-row__primary {
		flex: 0 0 auto;
		white-space: nowrap;
	}
}

/* ── The brief row (v4.21.21) ─────────────────────────────────────────────
   Today's Due today: subject, team, Open and the menu. The glyph, the second
   line, the reason and the deadline are not rendered at all (v-if), so the
   grid has three tracks: the subject takes the slack, the team its own
   width up to the column My Work gives it. */
.mywork-row--brief {
	grid-template-columns: minmax(0, 1fr) minmax(0, max-content) auto;
	padding-block: var(--th-space-xs);

	.mywork-row__main {
		align-items: center;
	}

	.mywork-row__title {
		flex: 0 1 auto;
		min-width: 0;
		white-space: nowrap;
	}

	.mywork-row__cell--team {
		max-width: var(--th-mywork-col-team, 128px);
	}
}

/* ── Roster panel (v4.8.19) ──────────────────────────────────────────────
   `grid-column: 1 / -1` is what puts it under the whole row rather than in
   one cell: the row is a five-column grid, and a sixth child would otherwise
   start a second implicit row of columns. */
.mywork-row__roster-toggle {
	/* A raw <button> rather than NcButton: this sits inside the row's second
	   line among other flag chips, and NcButton's 44px touch target would
	   double the row height for a disclosure control. SKILLS.md § "NcButton is
	   the default" — the carve-out is the same one the chip-remove buttons use. */
	display: inline-flex;
	align-items: center;
	gap: 4px;
	margin: 0;

	&:hover { color: var(--color-main-text); }

}

.mywork-row__roster {
	grid-column: 1 / -1;
	list-style: none;
	margin: 4px 0 4px;
	padding: 8px 12px;
	border-radius: var(--border-radius-element);
	background: var(--color-background-hover);
	display: flex;
	flex-direction: column;
	gap: 8px;
}

.mywork-row__roster-item {
	display: flex;
	align-items: center;
	flex-wrap: wrap;
	gap: 8px;
	font-size: var(--th-font-meta, 12px);
}

.mywork-row__roster-name { font-weight: 600; }

.mywork-row__roster-state {
	display: inline-flex;
	align-items: center;
	gap: 4px;
	color: var(--color-text-maxcontrast);
}

/* Not colour alone: the state also carries a check glyph and its own words,
   so it survives a monochrome or colour-blind reading (WCAG 1.4.1). */
.mywork-row__roster-state--done { color: var(--color-text-success); }

.mywork-row__roster-remark {
	flex-basis: 100%;
	margin-inline-start: 28px;
	color: var(--color-text-maxcontrast);
}

/* ── Workflow tracker (v4.10.2) ────────────────────────────────────────
   The whole workflow as a vertical list of steps: a check for what is
   done, a filled dot for where we are, a hollow one for what is to come.
   Not colour alone — the marker's shape and the "Now" word carry the
   state too (WCAG 1.4.1). Same surface as the roster and the steps. */
.mywork-row__workflow {
	grid-column: 1 / -1;
	list-style: none;
	margin: 4px 0 4px;
	padding: 8px 12px;
	border-radius: var(--border-radius-element);
	background: var(--color-background-hover);
	display: flex;
	flex-direction: column;
	gap: 8px;
	font-size: var(--th-font-meta, 12px);
}

.mywork-row__workflow-step {
	display: flex;
	align-items: center;
	flex-wrap: wrap;
	gap: 8px;
	color: var(--color-text-maxcontrast);
}

.mywork-row__workflow-step--current {
	color: var(--color-main-text);
	font-weight: 600;
}

.mywork-row__workflow-step--done {
	color: var(--color-main-text);
}

.mywork-row__workflow-marker {
	display: inline-flex;
	align-items: center;
	justify-content: center;
	width: var(--th-icon-inline, 16px);
	height: var(--th-icon-inline, 16px);
	color: var(--color-text-success);
}

.mywork-row__workflow-dot {
	display: inline-block;
	width: 10px;
	height: 10px;
	border-radius: 50%;
	border: 2px solid var(--color-text-maxcontrast);
	box-sizing: border-box;
}

.mywork-row__workflow-step--current .mywork-row__workflow-dot {
	border-color: var(--color-primary-element);
	background: var(--color-primary-element);
}

.mywork-row__workflow-meta {
	color: var(--color-text-maxcontrast);
	font-weight: 400;
}

/* ── Steps panel (v4.10.1) ─────────────────────────────────────────────
   Same surface and placement as the roster; an ordered list keeps the
   browser's numbering, which is the one thing a procedure needs. */
.mywork-row__steps {
	grid-column: 1 / -1;
	margin: 4px 0 4px;
	padding: 8px 12px 8px 32px;
	border-radius: var(--border-radius-element);
	background: var(--color-background-hover);
	display: flex;
	flex-direction: column;
	gap: 8px;
	font-size: var(--th-font-meta, 12px);
}

.mywork-row__step {
	padding-inline-start: 4px;
	line-height: 1.45;
}

.mywork-row--snoozed { opacity: 0.62; }

/* ── Column 1 ──────────────────────────────────────────────────────── */

/* v4.5.27 — top-aligned, not centred. Against a two-line row the centred
   glyph floated between the title and the sub-line, belonging to neither;
   Justin asked for it level with the subject. */
.mywork-row__main {
	display: flex;
	align-items: flex-start;
	gap: 8px;
	min-width: 0;
}

/* v4.5.30 — the glyph wears its team's pill: the same soft fill and the same
   ink the team chip in the team column uses, from the same deterministic tone.
   Two things on a row that belong to the same team now say so the same way.
   This supersedes 4.5.22's "deliberately uncoloured", 4.5.27's flat primary,
   and 4.5.28's fill-less version.

   Six locks on the box because NC's global button rule sets both min-width and
   min-height to 44px, and per spec min-* beats an unqualified width/height
   (SKILLS.md § UI shapes) — this is a span today, but the pattern is the one
   that survives someone turning it into a button. */
.mywork-row__glyph {
	flex: 0 0 auto;
	box-sizing: border-box;
	display: inline-flex;
	align-items: center;
	justify-content: center;
	width: 32px;
	height: 32px;
	min-width: 32px;
	min-height: 32px;
	max-width: 32px;
	max-height: 32px;
	padding: 0;
	border-radius: var(--th-radius-chip, 10px);
	/* Optical alignment against the title *button*, not against its line box.
	   The chip is a filled shape, so its visible top is its box top; the
	   title's visible top is its cap height, which sits ~4px below the top of a
	   14px/1.2 line box (half-leading plus the ascender gap). At the old 1px
	   the chip started above the text it is meant to line up with, which is
	   what Justin's screenshot showed. Compact rows are 12px/1.2, where the
	   same offset is ~3px — under a pixel of difference, not worth a second
	   rule. */
	margin-top: 4px;
	/* Fallbacks for a row with no team — the tone class is data-driven, and a
	   gap would otherwise render as transparent-on-black. */
	background: var(--color-background-dark);
	color: var(--color-text-maxcontrast);
}

.mywork-row__text {
	display: flex;
	flex-direction: column;
	gap: 1px;
	min-width: 0;
}

/* Raw <button>: a full-width text affordance inside a card row — the
   documented carve-out in SKILLS.md § "NcButton is the default". */
.mywork-row__title {
	margin: 0;
	overflow: hidden;
	text-overflow: ellipsis;

	&:hover { text-decoration: underline; }
	/* Split from :hover on purpose — grouping them is what silently kills
	   the keyboard focus ring (SKILLS.md § Focus visibility standard). */
}

.mywork-row__sub {
	display: flex;
	align-items: center;
	gap: 8px;
	min-width: 0;
	font-size: var(--th-font-micro, 11px);
	color: var(--color-text-maxcontrast);
}

.mywork-row__resource {
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

/* Source chip — bordered so it reads as a label rather than as more meta
   text. Sits first in the sub-line because "which app is this from" is the
   question the eye asks before the document name. */
.mywork-row__source {
	display: inline-flex;
	align-items: center;
	gap: 4px;
	flex: 0 0 auto;
	padding: 1px 8px;
	border: 1px solid var(--color-border-dark, var(--color-border));
	border-radius: var(--th-radius-pill, 999px);
	color: var(--color-text-maxcontrast);
	font-weight: var(--th-font-weight-semibold, 600);
	line-height: 1.5;
}

.mywork-row__flag {
	display: inline-flex;
	align-items: center;
	gap: 4px;
	flex: 0 0 auto;
}

/* v4.20.29 — "Open page": a link, so it reads as one, with a focus ring. */
.mywork-row__flag--page {
	color: var(--color-main-text);
	text-decoration: underline;
	border-radius: var(--border-radius-small);
}

.mywork-row__flag--page:hover {
	color: var(--color-primary-element);
}

.mywork-row__flag--page:focus-visible {
	outline: 2px solid var(--color-primary-element);
	outline-offset: 2px;
}

/* v4.9.7 — "opens in OpenProject": quiet, bordered, the same weight as the
   source chip beside it — a fact about the row, not an alarm. */

/* ── Shared cell ───────────────────────────────────────────────────── */

.mywork-row__cell {
	display: flex;
	align-items: center;
	gap: 8px;
	min-width: 0;
	font-size: var(--th-font-micro, 11px);
	color: var(--color-text-maxcontrast);
}

/* ── Column 2: team badge ──────────────────────────────────────────── */

/* v4.10.10: one neutral NC surface for every team. The six deterministic
   brand tints (teamBadgeTone) were TeamHub-local colour the theme could not
   follow; the team is identified by its name in words. */
.mywork-row__team {
	max-width: 100%;
	overflow: hidden;
	text-overflow: ellipsis;

	&:hover { filter: brightness(0.96); }
}

.mywork-row__team-more {
	flex: 0 0 auto;
	white-space: nowrap;
}

/* ── Column 3: reason ──────────────────────────────────────────────── */

.mywork-row__avatar { flex: 0 0 auto; }

.mywork-row__reason-glyph {
	flex: 0 0 auto;
	display: inline-flex;
	opacity: 0.7;
}

.mywork-row__reason-text {
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

/* ── Column 4: deadline ────────────────────────────────────────────── */

.mywork-row__due {
	display: inline-flex;
	align-items: center;
	gap: 4px;
	white-space: nowrap;
	font-weight: var(--th-font-weight-medium, 500);
}

/* Overdue and today also carry an icon and their own words, so colour is
   never the only carrier (WCAG 1.4.1). */
.mywork-row__due--overdue {
	color: var(--color-text-error);
	font-weight: var(--th-font-weight-semibold, 600);
}

.mywork-row__due--today {
	color: var(--color-warning-text);
	font-weight: var(--th-font-weight-semibold, 600);
}

.mywork-row__due--none { opacity: 0.5; }

/* ── Column 5: actions ─────────────────────────────────────────────── */

.mywork-row__actions {
	display: flex;
	align-items: center;
	justify-content: flex-end;
	gap: 4px;
}

/* ── Narrow: two lines, not five ───────────────────────────────────── */

/* v4.5.39 — the four desktop columns used to stack into four rows, which gave
   the team pill a line of its own with nothing else on it. Justin asked for it
   to join the information already below the title.

   Flex, not grid, because the three meta cells want to flow and wrap against
   each other rather than sit in fixed tracks: on a phone "You are an approver
   for this decision" and "Overdue by 32 days" are very different widths and
   any track wide enough for one wastes the row for the other. Nothing is
   dropped — every cell that exists on desktop is still here. */
@media (max-width: 900px) {
	.mywork-row {
		display: flex;
		flex-wrap: wrap;
		align-items: flex-start;
		gap: 8px 8px;
		padding: 12px 16px;
	}

	.mywork-row__main    { order: 0; flex: 1 1 auto; min-width: 0; }
	.mywork-row__actions { order: 1; flex: 0 0 auto; margin-inline-start: auto; }

	/* A zero-height full-width flex item: the standard way to force a line
	   break in a wrapping flex container, so the meta cells always start a
	   fresh line instead of squeezing in beside the actions. */
	.mywork-row::after {
		content: '';
		order: 2;
		flex-basis: 100%;
		height: 0;
	}

	.mywork-row__cell         { order: 3; flex: 0 1 auto; max-width: none; }
	.mywork-row__cell--team   { order: 3; }
	/* Takes the slack, gives it up first — it is the longest and the most
	   compressible of the three. */
	.mywork-row__cell--reason { order: 4; flex: 1 1 auto; min-width: 0; }
	.mywork-row__cell--due    { order: 5; }

	/* The brief row stays one line: no break before the team. */
	.mywork-row--brief {
		flex-wrap: nowrap;
		align-items: center;
	}

	.mywork-row--brief::after {
		display: none;
	}

	.mywork-row--brief .mywork-row__cell--team { order: 1; flex: 0 1 auto; min-width: 0; }
	.mywork-row--brief .mywork-row__actions    { order: 2; }
}
</style>
