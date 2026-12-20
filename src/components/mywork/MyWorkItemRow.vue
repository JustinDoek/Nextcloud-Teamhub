<template>
	<li class="mywork-row" :class="rowClasses">
		<!-- v4.22.36 — the row has the shape of a What's new card. Row one:
		     the type glyph, the subject with its source beside it, then the
		     person, the deadline, Open and the menu. Row two: what the item is
		     about (resource, flags, the roster and steps disclosures), then
		     the team on the right. The ⓘ behind the subject holds the reason
		     and the rest of the detail (v4.22.37). It was five fixed columns (item, a 128px team,
		     a 200px reason, deadline, actions): on a tablet the title ran into
		     the team, and the reason was cut off mid-sentence. The layout
		     follows the row's own width (a container query at the end of the
		     styles), so it holds whatever sits beside the list. -->
		<div class="mywork-row__grid">
			<!-- The same glyph the team tab bar uses for this resource's tab,
			     so the row says "this lives in Deck" before a word is read. -->
			<span
				v-if="!brief"
				class="mywork-row__glyph"
				aria-hidden="true">
				<component :is="resourceIcon" :size="iconToolbar" />
			</span>

			<div class="mywork-row__head">
				<!-- The subject and its ⓘ stay together on one line; on a
				     narrow row the source chip wraps under them instead. -->
				<span class="mywork-row__subject">
					<NcButton
						class="mywork-row__title"
						:title="t('teamhub', 'Open {title}', { title: item.title })"
						@click="$emit('open', item)"
						variant="tertiary">
						{{ item.title }}
					</NcButton>
					<!-- v4.22.37 — the ⓘ sits right behind the subject, where a
					     reader looks for more about the item (Justin, 2026-12-18).
					     It holds what a reader looks up rather than scans for: why
					     the item is here, the exact deadline, where it opens. The
					     compact view keeps it, so the reason and the deadline it
					     drops are one click away. Escape on the trigger and in the
					     panel, as in PresencePlaceInfo: NcPopover never focuses a
					     panel with nothing focusable in it. -->
					<NcPopover
						v-if="!brief && detailLines.length"
						popup-role="dialog"
						:shown="detailsOpen"
						@update:shown="v => (detailsOpen = v)">
						<template #trigger>
							<NcButton
								variant="tertiary"
								size="small"
								class="mywork-row__info"
								:aria-label="detailsLabel"
								:title="detailsLabel"
								@click.stop
								@keydown.esc="detailsOpen = false">
								<template #icon>
									<InformationOutline :size="iconInline" />
								</template>
							</NcButton>
						</template>
						<ul class="mywork-row__details" @keydown.esc="detailsOpen = false">
							<li v-for="(line, index) in detailLines" :key="index">{{ line }}</li>
						</ul>
					</NcPopover>
				</span>
				<!-- Which source this came from, as a chip beside the subject:
				     where What's new puts the kind of a card. With several
				     providers this is the fastest way to tell a Deck card from
				     a decision, and it carries the same glyph as the tab it
				     opens. -->
				<span v-if="!brief" class="mywork-row__source">
					<component :is="providerIcon" :size="iconInline" aria-hidden="true" />
					{{ providerName }}
				</span>
			</div>

			<div v-if="!brief && !compact && hasSubLine" class="mywork-row__sub">
				<!-- v4.22.38 — the deadline as a label, first on the line under
				     the subject (Justin, 2026-12-18). No icon: the label's
				     colour and its words say it. Under the Overdue heading it
				     is the count alone ("118 days"), because the heading says
				     the rest; a screen reader still hears the whole phrase. -->
				<NcChip
					v-if="due.text"
					no-close
					:variant="dueVariant"
					class="mywork-row__due"
					:title="dueTitle">
					<span v-if="dueShort" class="hidden-visually">{{ due.text }}</span>
					<span :aria-hidden="dueShort ? 'true' : null">{{ dueShort || due.text }}</span>
				</NcChip>
				<span v-if="item.subtitle" class="mywork-row__resource">{{ item.subtitle }}</span>
				<!-- v4.10.20 — a row that is a step of a workflow between
				     people says the word. Justin, 2026-09-22: "the icon only
				     is not enough." -->
				<NcChip
					v-if="workflow"
					no-close
					variant="tertiary"
					class="mywork-row__flag"
					:text="t('teamhub', 'Workflow')">
					<template #icon><SourceBranch :size="iconInline" /></template>
				</NcChip>
				<!-- Only when the deadline is not already saying it. On an
				     overdue row "URGENT" beside "Overdue by 16 days" is the
				     same fact twice. -->
				<span
					v-if="item.priority === 'urgent' && due.tone !== 'overdue'"
					class="mywork-row__flag mywork-row__flag--urgent">
					{{ priorityLabel(item.priority) }}
				</span>
				<span v-if="isSnoozed" class="mywork-row__flag" :title="snoozedLabel">
					<AlarmSnooze :size="iconInline" aria-hidden="true" />
					{{ t('teamhub', 'Snoozed') }}
				</span>
				<!-- v4.20.29 — the page a quick task was made on. The title
				     opens the task; this opens what the task is about. The
				     server only sends one that points into this instance. -->
				<a
					v-if="sourceUrl"
					class="mywork-row__flag mywork-row__flag--page"
					:href="sourceUrl"
					:title="t('teamhub', 'Open the page this task was made on')">
					<LinkVariant :size="iconInline" aria-hidden="true" />
					{{ t('teamhub', 'Open page') }}
				</a>
				<!-- v4.8.19 — who has answered, on any row whose source sends
				     a roster (`metadata.reviewers`). -->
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
					<span class="mywork-row__toggle-label">{{ rosterSummary }}</span>
				</NcButton>
				<!-- v4.10.1 / v4.10.2 — the procedure (`metadata.steps`) and
				     the workflow (`metadata.workflow`) behind one disclosure:
				     the tracker says where we are, the steps what to do. -->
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
					<span class="mywork-row__toggle-label">{{ stepsSummary }}</span>
				</NcButton>
			</div>

			<!-- v4.22.36 — the team, quiet, where What's new puts it: plain
			     regular text on the right of the second line. Open team is in
			     the menu. -->
			<div v-if="!compact" class="mywork-row__teamline">
				<!-- v4.21.10 — a personal row (a setup task) has no team. -->
				<AccountGroup v-if="item.teamId" :size="iconInline" aria-hidden="true" />
				<span v-if="item.teamId" class="mywork-row__team">{{ item.teamName }}</span>
				<span
					v-if="item.teamId && extraTeamCount > 0"
					class="mywork-row__team-more"
					:title="t('teamhub', 'This resource is also linked to other teams you are in.')">
					{{ n('teamhub', '+{n} other team', '+{n} other teams', extraTeamCount, { n: extraTeamCount }) }}
				</span>
			</div>

			<div class="mywork-row__aside">
				<!-- Who the item is about or waiting on, where What's new
				     shows the author. Their name is on the avatar and the
				     sentence is behind the ⓘ. The deadline moved to the
				     start of the second line in v4.22.38. -->
				<NcAvatar
					v-if="!brief && !compact && reasonAvatarUid"
					:user="reasonAvatarUid"
					:display-name="reasonAvatarName"
					:size="AVATAR_SM"
					:hide-status="true"
					:disable-menu="true"
					class="mywork-row__avatar" />

				<!-- v4.5.25 — one button and a menu. Open is the only thing
				     promoted because it is the only action every row has.
				     v4.13.60 — in the compact view the button carries the verb
				     instead, and Open goes back into the menu. -->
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
					v-if="visibleMenuActions.length || canSnooze || item.teamId"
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

					<!-- v4.22.36 — the team name is no longer a button, so the
					     way to the team is here, as on a What's new card. -->
					<NcActionButton
						v-if="item.teamId"
						close-after-click
						@click="$emit('open-team', item)">
						<template #icon><AccountGroup :size="iconNav" /></template>
						{{ t('teamhub', 'Open team') }}
					</NcActionButton>

					<template v-if="canSnooze">
						<NcActionSeparator />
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

			<div
				v-if="!compact && ((rosterOpen && roster.length) || (stepsOpen && (workflow || steps.length)))"
				class="mywork-row__panels">
				<!-- ── Roster panel (v4.8.19) ─────────────────────────────
				     Only rendered when open, so a list of twenty rows costs
				     nothing until somebody asks. -->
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
						<!-- The reviewer's own words, in full. -->
						<span v-if="person.remark" class="mywork-row__roster-remark">
							“{{ person.remark }}”
						</span>
					</li>
				</ul>

				<!-- ── Workflow tracker (v4.10.2) ─────────────────────────
				     Every step of the workflow this row is part of, in order,
				     from `metadata.workflow` alone. -->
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

				<!-- ── Steps panel (v4.10.1) ──────────────────────────────
				     An ordered list: the numbers are the point. -->
				<ol v-if="stepsOpen && steps.length" class="mywork-row__steps">
					<li
						v-for="(step, index) in steps"
						:key="index"
						class="mywork-row__step">
						{{ step }}
					</li>
				</ol>
			</div>
		</div>
	</li>
</template>

<script>
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import { NcButton, NcActions, NcActionButton, NcActionSeparator, NcActionCaption, NcAvatar, NcChip, NcPopover } from '@nextcloud/vue'

import AccountGroup from 'vue-material-design-icons/AccountGroup.vue'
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
 * v4.22.36 — laid out like a What's new card: subject and source, then the
 * person, deadline and actions on the first line; what it is about, then the
 * team and an ⓘ with the reason on the second. A narrow row (measured on the
 * row, not the window) moves the team and the actions under the subject.
 *
 * Renders from the normalized work-item model only: there is no provider
 * branch anywhere in this component, which is what makes a new backend
 * provider free at the UI layer.
 */
export default {
	name: 'MyWorkItemRow',
	components: {
		LinkVariant,
		NcButton, NcActions, NcActionButton, NcActionSeparator, NcActionCaption, NcAvatar, NcChip, NcPopover,
		AccountGroup, AlarmSnooze, AlarmOff, AlertCircleOutline,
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
		/**
		 * v4.22.38 — the row sits under the Overdue heading, so its deadline
		 * label can say the count alone.
		 */
		overdueSection: { type: Boolean, default: false },
	},
	emits: ['open', 'open-team', 'action', 'snooze'],

	data() {
		return {
			/** v4.8.19 — the roster panel starts collapsed. */
			rosterOpen: false,
			/** v4.10.1 — so does the steps panel. */
			stepsOpen: false,
			/** v4.22.36 — the ⓘ popover with the reason and the detail. */
			detailsOpen: false,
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
		 * v4.22.38 — the label's colour, as an NcChip variant: red when late,
		 * the warning colour for today, neutral otherwise.
		 */
		dueVariant() {
			if (this.due.tone === 'overdue') return 'error'
			if (this.due.tone === 'today') return 'warning'
			return 'tertiary'
		},

		/** v4.22.38 — "118 days" under the Overdue heading; empty elsewhere. */
		dueShort() {
			if (!this.overdueSection || this.due.tone !== 'overdue' || !this.due.days) {
				return ''
			}
			return n('teamhub', '{n} day', '{n} days', this.due.days, { n: this.due.days })
		},

		/** v4.22.36 — whether the second line has anything on it. */
		hasSubLine() {
			return !!this.due.text
				|| !!this.item.subtitle
				|| !!this.workflow
				|| (this.item.priority === 'urgent' && this.due.tone !== 'overdue')
				|| this.isSnoozed
				|| !!this.sourceUrl
				|| this.roster.length > 0
				|| this.steps.length > 0
		},

		/**
		 * v4.22.36 — what the ⓘ says, one sentence a line: who or what it is
		 * waiting on, the provider's full reason (the 200px column cut it off
		 * mid-sentence), the exact deadline, the snooze, where it opens, and
		 * the other teams it is linked to. Each line is a string the row
		 * already had on a tooltip, so nothing new to translate.
		 */
		detailLines() {
			const lines = []
			const reason = typeof this.fullReason === 'string' ? this.fullReason : ''
			const short = this.shortReason
			if (short && short !== reason) lines.push(short)
			if (reason) lines.push(reason)
			if (this.dueTitle) lines.push(this.dueTitle)
			if (this.isSnoozed) lines.push(this.snoozedLabel)
			if (this.opensIn) {
				lines.push(t('teamhub', 'Opens in {app}, in a new tab', { app: this.opensIn }))
			}
			if (this.item.teamId && this.extraTeamCount > 0) {
				lines.push(t('teamhub', 'This resource is also linked to other teams you are in.'))
			}
			return lines
		},

		/** The ⓘ's accessible name: twenty rows of "Details" would name none. */
		detailsLabel() {
			return t('teamhub', '{action}: {title}', {
				action: t('teamhub', 'Details'),
				title: this.item.title,
			})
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
/* v4.22.36 — the row is the container; the grid inside it reads the row's
   width (a query cannot read the element it styles, hence the inner grid).
   The parent's --th-mywork-col-* variables still size the section header;
   the row no longer uses them. */
.mywork-row {
	container-type: inline-size;
	padding: var(--th-space-sm) var(--th-space-lg);
	border-top: 1px solid var(--color-border);
	background: var(--color-main-background);

	&:hover {
		background: var(--color-background-hover);
	}
}

/* v4.22.36 — the What's new card's grid: glyph | subject, what it is about
   | person, deadline, actions, and the team with its ⓘ. */
.mywork-row__grid {
	display: grid;
	grid-template-columns: auto minmax(0, 1fr) auto;
	grid-template-areas:
		"glyph head  aside"
		"glyph sub   team"
		".     panel panel";
	column-gap: var(--th-space-md);
	row-gap: var(--th-space-xs);
	align-items: center;
}

/* ── The compact view (v4.5.25, rebuilt v4.13.60) ─────────────────────────
   One line per item: the subject, where it came from, the one action worth a
   button and the menu. The second line, the team, the person, the deadline
   and the panels are not rendered (v-if), so the grid has one row. */
.mywork-row--compact {
	padding-block: var(--th-space-xs);

	.mywork-row__grid {
		grid-template-areas: "glyph head aside";
	}

	.mywork-row__glyph {
		align-self: center;
		margin-top: 0;
	}

	.mywork-row__head {
		flex-wrap: nowrap;
	}

	/* A labelled button, so it must not be squeezed to its ellipsis by a long
	   title beside it. */
	.mywork-row__primary {
		flex: 0 0 auto;
		white-space: nowrap;
	}
}

/* ── The brief row (v4.21.21) ─────────────────────────────────────────────
   Today's Due today: subject, team, Open and the menu, on one line. No glyph,
   no source, no second line, no ⓘ (v-if). */
.mywork-row--brief {
	padding-block: var(--th-space-xs);

	.mywork-row__grid {
		grid-template-columns: minmax(0, 1fr) minmax(0, max-content) auto;
		grid-template-areas: "head team aside";
	}

	.mywork-row__head {
		flex-wrap: nowrap;
	}

	.mywork-row__teamline {
		flex-wrap: nowrap;
		max-inline-size: var(--th-mywork-col-team, 128px);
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

/* ── Glyph ─────────────────────────────────────────────────────────── */

/* Six locks on the box because NC's global button rule sets both min-width
   and min-height to 44px, and per spec min-* beats an unqualified
   width/height (/ui-standards, round shapes): this is a span today, but the
   pattern is the one that survives someone turning it into a button. */
.mywork-row__glyph {
	grid-area: glyph;
	align-self: start;
	flex: 0 0 auto;
	box-sizing: border-box;
	display: inline-flex;
	align-items: center;
	justify-content: center;
	width: var(--th-icon-large);
	height: var(--th-icon-large);
	min-width: var(--th-icon-large);
	min-height: var(--th-icon-large);
	max-width: var(--th-icon-large);
	max-height: var(--th-icon-large);
	padding: 0;
	border-radius: var(--th-radius-chip, var(--border-radius-element));
	/* Level with the title button's text rather than its 34px box top. */
	margin-top: var(--th-space-xs);
	background: var(--color-background-dark);
	color: var(--color-text-maxcontrast);
}

/* ── Row one: subject and source ──────────────────────────────────── */

.mywork-row__head {
	grid-area: head;
	display: flex;
	align-items: center;
	flex-wrap: wrap;
	gap: var(--th-space-xs) var(--th-space-sm);
	min-width: 0;
}

/* v4.22.37 — the subject and its ⓘ, kept on one line. */
.mywork-row__subject {
	display: inline-flex;
	align-items: center;
	flex: 0 1 auto;
	min-width: 0;
	max-width: 100%;
}

/* A tertiary NcButton; the class is layout only. It may shrink, so a long
   subject ends in an ellipsis instead of running into the next column. */
.mywork-row__title {
	flex: 0 1 auto;
	min-width: 0;
	max-width: 100%;
	margin: 0;
}

/* Source chip: bordered, so it reads as a label rather than as more meta
   text, and regular weight, so the subject beside it keeps the emphasis. */
.mywork-row__source {
	display: inline-flex;
	align-items: center;
	gap: var(--th-space-xs);
	flex: 0 0 auto;
	padding: 0 var(--th-space-sm);
	border: 1px solid var(--color-border-dark, var(--color-border));
	border-radius: var(--th-radius-pill, var(--border-radius-pill));
	color: var(--color-text-maxcontrast);
	font-size: var(--th-font-meta);
	font-weight: var(--th-font-weight-regular);
	line-height: 1.5;
	white-space: nowrap;
}

/* ── Row two: what it is about ────────────────────────────────────── */

.mywork-row__sub {
	grid-area: sub;
	display: flex;
	align-items: center;
	flex-wrap: wrap;
	gap: var(--th-space-xs) var(--th-space-sm);
	min-width: 0;
	font-size: var(--th-font-meta);
	color: var(--color-text-maxcontrast);
}

.mywork-row__resource {
	min-width: 0;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.mywork-row__flag {
	display: inline-flex;
	align-items: center;
	gap: var(--th-space-xs);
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

/* v4.22.36 — the disclosure labels are our own slot content, not NcButton's
   chrome: meta size, regular weight, muted, like Reply on a What's new card. */
.mywork-row__toggle-label {
	color: var(--color-text-maxcontrast);
	font-size: var(--th-font-meta);
	font-weight: var(--th-font-weight-regular);
}

/* ── Row two, right: the team and the ⓘ ───────────────────────────── */

.mywork-row__teamline {
	grid-area: team;
	justify-self: end;
	display: flex;
	align-items: center;
	justify-content: flex-end;
	flex-wrap: wrap;
	gap: var(--th-space-xs);
	min-width: 0;
	max-inline-size: 20em;
	color: var(--color-text-maxcontrast);
	font-size: var(--th-font-meta);
	font-weight: var(--th-font-weight-regular);
	text-align: end;
}

.mywork-row__team {
	min-width: 0;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.mywork-row__team-more {
	flex: 0 0 auto;
	white-space: nowrap;
}

.mywork-row__info {
	flex: 0 0 auto;
}

/* The popover panel, as PresencePlaceInfo's. */
.mywork-row__details {
	list-style: none;
	margin: 0;
	max-inline-size: calc(var(--th-space-xxl, 32px) * 10);
	padding: var(--th-space-sm) var(--th-space-md);
	display: flex;
	flex-direction: column;
	gap: var(--th-space-xs);
	font-size: var(--th-font-body);
	color: var(--color-main-text);
}

/* ── Row one, right: person, deadline, actions ────────────────────── */

.mywork-row__aside {
	grid-area: aside;
	justify-self: end;
	display: flex;
	align-items: center;
	justify-content: flex-end;
	gap: var(--th-space-sm);
}

.mywork-row__avatar { flex: 0 0 auto; }

/* v4.22.38 — the deadline label: an NcChip, so its fill and ink are
   Nextcloud's error / warning / neutral pairs. The class is layout only. */
.mywork-row__due {
	flex: 0 0 auto;
}

/* The full phrase for a screen reader when the label shows only the count.
   Scoped rather than a bare `.hidden-visually` so it cannot collide with the
   server's own copy of the class (AddOpenProjectWorkPackageModal's pattern). */
.mywork-row__due .hidden-visually {
	position: absolute;
	width: 1px;
	height: 1px;
	overflow: hidden;
	clip: rect(0 0 0 0);
	white-space: nowrap;
}

/* ── Panels ───────────────────────────────────────────────────────── */

.mywork-row__panels {
	grid-area: panel;
	min-width: 0;
}

/* ── Narrow ───────────────────────────────────────────────────────── */

/* v4.22.36 — measured on the row, so it is right whether the narrowness is a
   tablet, a split window or the navigation beside the list. The subject and
   what it is about get the full width; the team goes under them on the left
   with the person, deadline and actions on the same line on the right. */
@container (max-width: 640px) {
	.mywork-row:not(.mywork-row--compact):not(.mywork-row--brief) .mywork-row__grid {
		grid-template-areas:
			"glyph head  head"
			"glyph sub   sub"
			".     team  aside"
			".     panel panel";
		row-gap: var(--th-space-xs);
	}

	.mywork-row:not(.mywork-row--brief) .mywork-row__teamline {
		justify-self: start;
		justify-content: flex-start;
		max-inline-size: none;
		text-align: start;
	}
}

/* A phone: one thing a line, the actions last, left-aligned under the team. */
@container (max-width: 420px) {
	.mywork-row:not(.mywork-row--compact):not(.mywork-row--brief) .mywork-row__grid {
		grid-template-columns: auto minmax(0, 1fr);
		grid-template-areas:
			"glyph head"
			"glyph sub"
			".     team"
			".     aside"
			".     panel";
	}

	.mywork-row:not(.mywork-row--compact):not(.mywork-row--brief) .mywork-row__aside {
		justify-self: start;
		justify-content: flex-start;
		flex-wrap: wrap;
	}
}

</style>
