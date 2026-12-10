<template>
	<!-- v4.21.5 — the dialogs and the request behind a My Work row's actions
	     (DESIGN §2.294). Moved out of MyWorkView unchanged, because a row now
	     lives in two places: My Work's lists and the Today overview on the
	     home screen. Renders nothing until an action needs a form; the host
	     calls `onAction` / `onSnooze` with the row's events and passes a
	     `refresh` that reads its own rows again after the action. -->
	<div class="mywork-actions">
		<!-- ── Custom snooze ────────────────────────────────────────────── -->
		<NcModal v-if="snoozeTarget" :name="t('teamhub', 'Snooze until')" @close="snoozeTarget = null">
			<div class="mywork-actions__modal">
				<h3 class="mywork-actions__title">{{ t('teamhub', 'Snooze until') }}</h3>
				<p class="mywork-actions__body">
					{{ t('teamhub', 'This hides the item from My Work until the moment you choose. It does not change the due date in the source application.') }}
				</p>
				<label class="mywork-actions__field">
					<span>{{ t('teamhub', 'Date and time') }}</span>
					<input v-model="snoozeCustomValue" type="datetime-local" class="mywork-actions__input">
				</label>
				<div class="mywork-actions__buttons">
					<NcButton variant="tertiary" @click="snoozeTarget = null">{{ t('teamhub', 'Cancel') }}</NcButton>
					<NcButton variant="primary" :disabled="!snoozeCustomValue" @click="confirmCustomSnooze">
						{{ t('teamhub', 'Snooze') }}
					</NcButton>
				</div>
			</div>
		</NcModal>

		<!-- ── Request an extension (v4.6.17) ───────────────────────────────
		     The row used to send the reader to Manage team → Maintenance to
		     fill this in. Two fields do not justify leaving the queue. -->
		<NcModal
			v-if="extensionTarget"
			:name="t('teamhub', 'Request an extension')"
			@close="extensionTarget = null">
			<div class="mywork-actions__modal">
				<h3 class="mywork-actions__title">{{ t('teamhub', 'Request an extension') }}</h3>
				<p class="mywork-actions__body">
					{{ t('teamhub', '{team} expires on {date}. A Nextcloud administrator decides on the request.', {
						team: extensionTarget.teamName,
						date: extensionTarget.metadata.expiresOn,
					}) }}
				</p>
				<label class="mywork-actions__field">
					<span>{{ t('teamhub', 'Ask to extend until') }}</span>
					<!-- min is the day after the current date: the server refuses
					     anything at or before it, so refusing here saves a
					     round trip to be told so. -->
					<input
						v-model="extensionDate"
						type="date"
						class="mywork-actions__input"
						:min="extensionMinDate">
				</label>
				<label class="mywork-actions__field">
					<span>{{ t('teamhub', 'Why does this team need more time?') }}</span>
					<NcTextArea
						v-model="extensionReason"
						class="mywork-actions__input"
						rows="3"
						maxlength="1000"
						:placeholder="t('teamhub', 'e.g. The project runs until the end of Q3 and the handover is in September.')"
						label-outside
						:aria-label="t('teamhub', 'Why does this team need more time?')" />
				</label>
				<div class="mywork-actions__buttons">
					<NcButton variant="tertiary" @click="extensionTarget = null">
						{{ t('teamhub', 'Cancel') }}
					</NcButton>
					<NcButton variant="primary" :disabled="!extensionDate" @click="confirmExtension">
						{{ t('teamhub', 'Request extension') }}
					</NcButton>
				</div>
			</div>
		</NcModal>

		<!-- ── Comment ──────────────────────────────────────────────────── -->
		<NcModal v-if="commentTarget" :name="t('teamhub', 'Add a comment')" @close="commentTarget = null">
			<div class="mywork-actions__modal">
				<h3 class="mywork-actions__title">{{ t('teamhub', 'Add a comment') }}</h3>
				<p class="mywork-actions__body">{{ commentTarget.subtitle || commentTarget.title }}</p>
				<label class="mywork-actions__field">
					<span>{{ t('teamhub', 'Comment') }}</span>
					<NcTextArea
						v-model="commentText"
						class="mywork-actions__input"
						rows="4"
						maxlength="1000"
						label-outside
						:aria-label="t('teamhub', 'Comment')" />
				</label>
				<div class="mywork-actions__buttons">
					<NcButton variant="tertiary" @click="commentTarget = null">{{ t('teamhub', 'Cancel') }}</NcButton>
					<NcButton variant="primary" :disabled="!commentText.trim()" @click="confirmComment">
						{{ t('teamhub', 'Post comment') }}
					</NcButton>
				</div>
			</div>
		</NcModal>

		<!-- ── Approve / reject, with a rationale where the source needs one.
		     One modal for both verbs and both cases: the item declares
		     `metadata.requiresReason` and the text field appears. Generic, so
		     a future provider whose actions need free text gets it free. -->
		<NcModal v-if="confirmTarget" :name="confirmTitle" @close="confirmTarget = null">
			<div class="mywork-actions__modal">
				<h3 class="mywork-actions__title">{{ confirmTitle }}</h3>
				<p class="mywork-actions__body">
					{{ confirmBody }}
				</p>
				<label v-if="confirmNeedsReason || confirmAllowsReason" class="mywork-actions__field">
					<span>{{ confirmReasonLabel }}</span>
					<NcTextArea
						v-model="confirmReason"
						class="mywork-actions__input"
						rows="3"
						maxlength="1000"
						label-outside
						:aria-label="confirmReasonLabel" />
				</label>
				<div class="mywork-actions__buttons">
					<NcButton variant="tertiary" @click="confirmTarget = null">{{ t('teamhub', 'Cancel') }}</NcButton>
					<NcButton
						:variant="confirmIsDestructive ? 'error' : 'primary'"
						:disabled="confirmNeedsReason && !confirmReason.trim()"
						@click="confirmDestructive">
						{{ actionLabel(confirmTarget.action) }}
					</NcButton>
				</div>
			</div>
		</NcModal>
	</div>
</template>

<script>
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { showError, showSuccess } from '@nextcloud/dialogs'
import axios from '@nextcloud/axios'
import { NcButton, NcModal, NcTextArea } from '@nextcloud/vue'
import { shiftIsoDate } from '../../lib/localDate.js'
import {
	ACTION,
	DESTRUCTIVE_ACTIONS,
	FORM_ACTIONS,
	NAVIGATION_ACTIONS,
	actionLabel,
	resolveSnoozePreset,
} from '../../constants/myWork.js'

export default {
	name: 'MyWorkItemActions',
	components: { NcButton, NcModal, NcTextArea },
	props: {
		/**
		 * Reads the host's rows again after an action: `(userInitiated) =>
		 * Promise`. Awaited before the row stops being busy, so the row that
		 * just changed never shows its old state with its buttons enabled.
		 */
		refresh: { type: Function, required: true },
	},
	emits: ['open', 'busy'],

	data() {
		return {
			busyItemId: null,
			snoozeTarget: null,
			snoozeCustomValue: '',
			commentTarget: null,
			commentText: '',
			confirmTarget: null,
			confirmReason: '',
			extensionTarget: null,
			extensionDate: '',
			extensionReason: '',
		}
	},

	computed: {
		/**
		 * v4.6.17 — earliest date the extension picker accepts: the day after
		 * the team's current expiration. `TeamExpiryService::requestExtension`
		 * refuses anything at or before it, so the browser refusing first saves
		 * a round trip to be told so — the same rule `expiryMinProposal` applies
		 * to the form in Manage team.
		 */
		extensionMinDate() {
			const on = this.extensionTarget?.metadata?.expiresOn
			if (!on) {
				return ''
			}
			return shiftIsoDate(on, { days: 1 })
		},

		/**
		 * v4.10.1 — a source may script the confirmation of one of its actions
		 * itself: `metadata.confirm[action] = { title, body, reasonLabel? }`,
		 * translated server-side. Absent → the generic copy below.
		 */
		confirmSpec() {
			const spec = this.confirmTarget?.item?.metadata?.confirm?.[this.confirmTarget?.action]
			return spec && typeof spec === 'object' ? spec : null
		},

		/** The source told us its action needs free text before it will run. */
		confirmNeedsReason() {
			return !!this.confirmTarget?.item?.metadata?.requiresReason
		},

		/**
		 * v4.8.18 — the source offers free text but does not require it (a
		 * file reviewer's optional remark). Optional, so the button stays
		 * enabled.
		 */
		confirmAllowsReason() {
			return !!this.confirmTarget?.item?.metadata?.allowsReason
				|| typeof this.confirmSpec?.reasonLabel === 'string'
		},

		confirmReasonLabel() {
			if (typeof this.confirmSpec?.reasonLabel === 'string' && this.confirmSpec.reasonLabel !== '') {
				return this.confirmSpec.reasonLabel
			}
			return this.confirmNeedsReason
				? t('teamhub', 'Reason')
				// TRANSLATORS: label of an optional free-text field shown when finishing a file review
				: t('teamhub', 'Remark (optional)')
		},

		/** Red button: the action destroys something or cannot be undone. */
		confirmIsDestructive() {
			return this.confirmTarget?.action === ACTION.REJECT
				|| this.confirmTarget?.action === ACTION.CLOSE
		},

		confirmTitle() {
			if (!this.confirmTarget) {
				return ''
			}
			if (typeof this.confirmSpec?.title === 'string' && this.confirmSpec.title !== '') {
				return this.confirmSpec.title
			}
			const label = this.confirmTarget.item.subtitle || this.confirmTarget.item.title
			switch (this.confirmTarget.action) {
			case ACTION.REJECT:
				return t('teamhub', 'Reject “{title}”?', { title: label })
			case ACTION.CLOSE:
				return t('teamhub', 'Close the review of “{title}”?', { title: label })
			case ACTION.COMPLETE:
				return t('teamhub', 'Complete the review of “{title}”?', { title: label })
			default:
				return t('teamhub', 'Approve “{title}”?', { title: label })
			}
		},

		/**
		 * v4.8.18 — closing a file review says all three of its consequences
		 * out loud, because two of them are invisible and neither is
		 * reversible.
		 */
		confirmBody() {
			if (!this.confirmTarget) {
				return ''
			}
			if (typeof this.confirmSpec?.body === 'string') {
				return this.confirmSpec.body
			}
			if (this.confirmTarget.action === ACTION.CLOSE) {
				const pending = (this.confirmTarget.item.metadata?.reviewers || [])
					.filter(r => !r.completedAt)
					.map(r => r.displayName)
				if (pending.length === 0) {
					return t('teamhub', 'Everyone has completed this review. The file’s chat is not affected.')
				}
				return t('teamhub', 'These people have not completed it yet: {names}. Closing removes the request from their My Work without them answering. The file’s chat is not affected.', { names: pending.join(', ') })
			}
			if (this.confirmTarget.action === ACTION.COMPLETE) {
				return t('teamhub', 'This tells the person who asked that you are done. Anything you add here is kept with the review and posted in the file’s chat.')
			}
			if (this.confirmNeedsReason) {
				return t('teamhub', 'This is recorded in the source application together with your reason, and cannot be undone from My Work.')
			}
			return t('teamhub', 'This is recorded in the source application and cannot be undone from My Work.')
		},
	},

	watch: {
		busyItemId(value) {
			this.$emit('busy', value)
		},
	},

	methods: {
		t,
		n,

		/**
		 * v4.10.1 — the confirm button wears the row's own word for the verb
		 * when the source gave one (`metadata.actionLabels`).
		 */
		actionLabel(action) {
			const own = this.confirmTarget?.item?.metadata?.actionLabels?.[action]
			return typeof own === 'string' && own !== '' ? own : actionLabel(action)
		},

		/**
		 * v4.5.25 — navigation actions never reach the server: the item
		 * carries the URL and this opens it. v4.6.16 — `mailto:` joins
		 * http(s) and goes through `location.href`, never `window.open`.
		 * Every other scheme is refused.
		 */
		openNavigationAction(item, action) {
			const url = item.metadata?.[NAVIGATION_ACTIONS[action]]
			if (!url) {
				return
			}
			let parsed
			try {
				parsed = new URL(url, window.location.origin)
			} catch (e) {
				return
			}
			if (parsed.protocol === 'mailto:') {
				window.location.href = parsed.href
				return
			}
			if (parsed.protocol !== 'https:' && parsed.protocol !== 'http:') {
				return
			}
			window.open(parsed.href, '_blank', 'noopener,noreferrer')
		},

		/** A row's `action` event: `{ item, action }`. */
		onAction({ item, action }) {
			if (action === ACTION.OPEN) {
				this.$emit('open', item)
				return
			}
			// v4.6.17 — needs a form first, and the form opens here.
			if (FORM_ACTIONS.includes(action)) {
				this.extensionTarget = item
				// Prefill nothing: any default we picked would be a length of
				// extension we invented on the requester's behalf.
				this.extensionDate = ''
				this.extensionReason = ''
				return
			}
			if (NAVIGATION_ACTIONS[action]) {
				this.openNavigationAction(item, action)
				return
			}
			if (action === ACTION.COMMENT) {
				this.commentTarget = item
				this.commentText = ''
				return
			}
			// Confirm when the action is destructive, whenever the source
			// needs or offers a rationale, and whenever the source scripted
			// this action's confirmation itself.
			if (DESTRUCTIVE_ACTIONS.includes(action)
				|| item.metadata?.requiresReason
				|| item.metadata?.allowsReason
				|| item.metadata?.confirm?.[action]) {
				this.confirmTarget = { item, action }
				this.confirmReason = ''
				return
			}
			this.execute(item, action, {})
		},

		confirmDestructive() {
			const { item, action } = this.confirmTarget
			const reason = this.confirmReason.trim()
			this.confirmTarget = null
			this.confirmReason = ''
			this.execute(item, action, reason ? { reason } : {})
		},

		/** v4.6.17 — submit the extension request and stay put. */
		confirmExtension() {
			const item = this.extensionTarget
			const params = {
				proposedOn: this.extensionDate,
				reason: this.extensionReason.trim(),
			}
			this.extensionTarget = null
			this.extensionDate = ''
			this.extensionReason = ''
			this.execute(item, ACTION.REQUEST_EXTENSION, params)
		},

		/** A row's `snooze` event: `{ item, preset }`. */
		onSnooze({ item, preset }) {
			if (preset === 'custom') {
				this.snoozeTarget = item
				this.snoozeCustomValue = ''
				return
			}
			// v4.5.24 — resolved here rather than server-side: "Tomorrow 09:00"
			// means the user's tomorrow morning, and the browser is the only
			// party that knows which one that is. An unknown key still goes to
			// the server's own preset handling.
			const until = resolveSnoozePreset(preset)
			this.execute(item, ACTION.SNOOZE, until === null ? { preset } : { preset: 'custom', until })
		},

		confirmCustomSnooze() {
			const item = this.snoozeTarget
			// `datetime-local` gives a local wall-clock string with no zone;
			// Date parses it in the browser's zone, which is what the user meant.
			const until = Math.floor(new Date(this.snoozeCustomValue).getTime() / 1000)
			this.snoozeTarget = null
			if (!until || Number.isNaN(until)) {
				showError(t('teamhub', 'That is not a valid date and time.'))
				return
			}
			this.execute(item, ACTION.SNOOZE, { preset: 'custom', until })
		},

		confirmComment() {
			const item = this.commentTarget
			const message = this.commentText.trim()
			this.commentTarget = null
			this.execute(item, ACTION.COMMENT, { message })
		},

		async execute(item, action, params) {
			if (this.busyItemId) {
				return
			}
			this.busyItemId = item.id
			try {
				const { data } = await axios.post(generateUrl('/apps/teamhub/api/v1/mywork/action'), {
					providerId: item.providerId,
					itemId: item.providerItemId,
					action,
					params,
				})
				if (data?.message) {
					showSuccess(data.message)
				}
				// Acting invalidates this user's cache server-side, but ask for
				// a fresh read anyway — the row that just changed is the one
				// the user is looking at.
				await this.refresh(true)
			} catch (e) {
				// The server sends a translated, specific message for every
				// refusal — surface it rather than replacing it with a generic
				// failure, because "someone else already completed this card"
				// is the useful sentence.
				const msg = e?.response?.data?.message || e?.response?.data?.error
				showError(msg || t('teamhub', 'That action could not be completed.'))
				if ([404, 409].includes(e?.response?.status)) {
					await this.refresh(false)
				}
			} finally {
				this.busyItemId = null
			}
		},
	},
}
</script>

<style scoped lang="scss">
.mywork-actions__modal {
	display: flex;
	flex-direction: column;
	gap: var(--th-space-md);
	padding: var(--th-space-lg) var(--th-space-xl);
	min-width: 0;
}

.mywork-actions__title {
	margin: 0;
	font-size: var(--th-font-heading);
	font-weight: var(--th-font-weight-bold);
}

.mywork-actions__body {
	margin: 0;
	font-size: var(--th-font-body);
	color: var(--color-text-light);
	line-height: var(--th-line-height-body);
}

.mywork-actions__field {
	display: flex;
	flex-direction: column;
	gap: var(--th-space-xs);
	font-size: var(--th-font-meta);
	color: var(--color-text-maxcontrast);
}

/* The two native inputs (date and datetime-local, the documented carve-out
   in /ui-standards). NcTextArea draws its own field; this only stretches it. */
.mywork-actions__input {
	width: 100%;
}

input.mywork-actions__input {
	padding: var(--th-space-sm);
	font-size: var(--th-font-body);
	color: var(--color-main-text);
	background: var(--color-main-background);
	border: 1px solid var(--color-border-dark, var(--color-border));
	border-radius: var(--th-radius-control, var(--border-radius-small));
	outline: none;

	&:focus { border-color: var(--color-primary-element); }
	&:focus-visible {
		outline: 2px solid var(--color-primary-element);
		outline-offset: 1px;
	}
}

.mywork-actions__buttons {
	display: flex;
	justify-content: flex-end;
	gap: var(--th-space-sm);
}
</style>
