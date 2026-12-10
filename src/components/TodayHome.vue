<template>
	<!-- v4.21.5 — TeamHub's home screen on a licensed instance (DESIGN
	     §2.294). Justin, 2026-12-02: Today moves from My Work to the home
	     screen, with the welcome message Nextcloud administrators write for
	     their users fitted in. Unlicensed, App.vue shows the welcome message
	     alone, as before.

	     The day overview is MyWorkToday; the welcome message sits under its
	     greeting and four numbers, where the admin's words are read before
	     the work but do not push the day itself off the top. A row's actions
	     go through MyWorkItemActions, the same dialogs as in My Work.

	     v4.21.6 — the widgets under it are a grid each person arranges
	     themselves (DESIGN §2.295), kept per person on the server.

	     v4.21.20 — the greeting and the welcome message are widgets in
	     that grid too, and the message's heading reads Admin message
	     (Justin, 2026-12-08). Its heading bar is MyWorkToday's, like every
	     widget's; this slot holds only the body. -->
	<div class="today-home">
		<!-- Drawn once this person's layout is known, so the grid does not
		     jump from the default to theirs. -->
		<MyWorkToday
			v-if="layout"
			ref="today"
			:provider-names="providerNames"
			:busy-item-id="busyItemId"
			:layout="layout"
			:edit-mode="editMode && gridded"
			:gridded="gridded"
			:has-message="!!renderedMessage"
			@update:layout="layout = $event"
			@available="available = $event"
			@open-roster="$emit('open-roster', $event)"
			@open="$emit('open-item', $event)"
			@open-team="$emit('open-team', $event.teamId)"
			@action="onAction"
			@snooze="onSnooze"
			@show-overdue="$emit('show-overdue')"
			@show-upcoming="$emit('show-upcoming')"
			@open-workplace-settings="$emit('open-workplace-settings')"
			@show-whats-new="$emit('show-whats-new')"
			@license-gated="$emit('license-gated')">
			<template v-if="renderedMessage" #message>
				<!-- Sanitised by `renderMarkdown`, the team-message renderer:
				     DOMPurify with a fixed tag allowlist and an img-src hook.
				     The author is a Nextcloud administrator (Admin → TeamHub
				     → Welcome page message), who can already run markdown
				     through this app in a team message. -->
				<div class="today-home__message-body" v-html="renderedMessage" />
			</template>

			<!-- v4.21.6 — each person arranges their own Today, as they do a
			     team home. Only where the grid is drawn: stacked on a narrow
			     screen there is nothing to arrange. -->
			<template v-if="gridded" #toolbar>
				<div v-if="!editMode" class="today-home__toolbar">
					<NcButton variant="tertiary" @click="editMode = true">
						<template #icon>
							<ViewDashboardEdit :size="iconBody" />
						</template>
						{{ t('teamhub', 'Edit layout') }}
					</NcButton>
				</div>
				<div v-else class="today-home__banner">
					<ViewDashboardEdit :size="iconBody" aria-hidden="true" />
					<span class="today-home__banner-text">{{ t('teamhub', 'Drag widgets to rearrange. Use the resize icon in the bottom-right corner of each widget to resize.') }}</span>
					<div class="today-home__banner-actions">
						<!-- Only the hidden widgets this person can use; with
						     none hidden there is no menu. -->
						<NcActions
							v-if="hiddenWidgets.length"
							:menu-name="t('teamhub', 'Add widget')"
							:aria-label="t('teamhub', 'Add widget')"
							variant="tertiary"
							:force-menu="true">
							<template #icon>
								<Plus :size="iconBody" />
							</template>
							<NcActionButton
								v-for="id in hiddenWidgets"
								:key="id"
								close-after-click
								@click="addWidget(id)">
								{{ widgetName(id) }}
							</NcActionButton>
						</NcActions>
						<NcButton variant="tertiary" :disabled="layoutBusy" @click="resetLayout">
							{{ t('teamhub', 'Back to the layout TeamHub ships') }}
						</NcButton>
						<NcButton variant="primary" :disabled="layoutBusy" @click="saveLayout">
							{{ t('teamhub', 'Done editing layout') }}
						</NcButton>
					</div>
				</div>
			</template>
		</MyWorkToday>

		<MyWorkItemActions
			ref="actions"
			:refresh="reload"
			@open="$emit('open-item', $event)"
			@busy="busyItemId = $event" />
	</div>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { showError } from '@nextcloud/dialogs'
import axios from '@nextcloud/axios'
import { NcActionButton, NcActions, NcButton } from '@nextcloud/vue'
import Plus from 'vue-material-design-icons/Plus.vue'
import ViewDashboardEdit from 'vue-material-design-icons/ViewDashboardEdit.vue'
import MyWorkToday from './mywork/MyWorkToday.vue'
import MyWorkItemActions from './mywork/MyWorkItemActions.vue'
import { renderMarkdown } from '../lib/messageMarkdown.js'
import { resolveLayout, showWidget } from '../lib/todayLayout.js'
import { todayWidgetName } from '../constants/todayWidgets.js'
import { ICON_BODY } from '../constants/uiTokens.js'

/** Below this the widgets stack, as the team home stops its grid on a tablet. */
const STACKED_QUERY = '(max-width: 1024px)'

const LAYOUT_URL = '/apps/teamhub/api/v1/mywork/today-layout'

export default {
	name: 'TodayHome',
	components: {
		MyWorkItemActions,
		MyWorkToday,
		NcActionButton,
		NcActions,
		NcButton,
		Plus,
		ViewDashboardEdit,
	},
	props: {
		/** The administrators' welcome message, as markdown; '' when none is set. */
		welcomeMessage: { type: String, default: '' },
	},
	emits: ['open-item', 'open-team', 'show-overdue', 'show-upcoming', 'show-whats-new', 'license-gated', 'changed', 'open-roster', 'open-workplace-settings'],

	data() {
		return {
			busyItemId: null,
			// v4.21.6 — `{ items, hidden }` once read; null until then.
			layout: null,
			editMode: false,
			gridded: true,
			// The widgets this person can use, from MyWorkToday.
			available: [],
			layoutBusy: false,
		}
	},

	computed: {
		iconBody() { return ICON_BODY },

		renderedMessage() {
			return this.welcomeMessage ? renderMarkdown(this.welcomeMessage) : ''
		},

		/** id → translated provider name, for the source label on each row. */
		providerNames() {
			const map = {}
			;(this.$store.state.myWork.providers || []).forEach(p => { map[p.id] = p.name })
			return map
		},

		/** v4.21.6 — what *Add widget* offers: hidden, and usable by this person. */
		hiddenWidgets() {
			if (!this.layout) {
				return []
			}
			return this.layout.hidden.filter((id) => this.available.includes(id))
		},
	},

	mounted() {
		this.loadProviders()
		this.loadLayout()
		if (typeof window !== 'undefined' && window.matchMedia) {
			this._stackedMql = window.matchMedia(STACKED_QUERY)
			this.gridded = !this._stackedMql.matches
			this._stackedHandler = (e) => { this.gridded = !e.matches }
			this._stackedMql.addEventListener('change', this._stackedHandler)
		}
	},

	beforeUnmount() {
		this._stackedMql?.removeEventListener('change', this._stackedHandler)
	},

	methods: {
		t,

		/**
		 * The source names on the rows. My Work loads them too and keeps
		 * them in the store; asked here only when it has not run yet.
		 */
		async loadProviders() {
			if ((this.$store.state.myWork.providers || []).length) {
				return
			}
			try {
				const { data } = await axios.get(generateUrl('/apps/teamhub/api/v1/mywork/providers'))
				this.$store.commit('SET_MYWORK_PROVIDERS', data?.providers || [])
			} catch (e) {
				// The rows show without a source label. Not worth a toast.
			}
		},

		widgetName(id) {
			return todayWidgetName(id)
		},

		addWidget(id) {
			this.layout = showWidget(this.layout, id)
		},

		/**
		 * v4.21.6 — this person's arrangement, or the one TeamHub ships.
		 * A failed read is not worth a toast: the default is a good day.
		 */
		async loadLayout() {
			let stored = null
			try {
				const { data } = await axios.get(generateUrl(LAYOUT_URL))
				stored = data?.layout || null
			} catch (e) {
				if (e?.response?.status === 403 && e?.response?.data?.licenseGate) {
					this.$emit('license-gated')
					return
				}
			}
			this.layout = resolveLayout(stored)
		},

		/** Done editing: kept on the server, so it follows the person. */
		async saveLayout() {
			this.layoutBusy = true
			try {
				const { data } = await axios.put(generateUrl(LAYOUT_URL), {
					items: this.layout.items,
					hidden: this.layout.hidden,
				})
				this.layout = resolveLayout(data?.layout || this.layout)
				this.editMode = false
			} catch (e) {
				showError(t('teamhub', 'Could not save the home layout.'))
			} finally {
				this.layoutBusy = false
			}
		},

		async resetLayout() {
			this.layoutBusy = true
			try {
				await axios.delete(generateUrl(LAYOUT_URL))
				this.layout = resolveLayout(null)
			} catch (e) {
				showError(t('teamhub', 'Failed to reset layout'))
			} finally {
				this.layoutBusy = false
			}
		},

		onAction(event) {
			this.$refs.actions?.onAction(event)
		},

		onSnooze(event) {
			this.$refs.actions?.onSnooze(event)
		},

		/**
		 * After a row's action: read the day again, and let App renew the
		 * My Work badge in the sidebar, which counts the same work.
		 */
		async reload() {
			await this.$refs.today?.load()
			this.$emit('changed')
		},
	},
}
</script>

<style scoped lang="scss">
.today-home {
	display: block;
	min-height: 100%;
	box-sizing: border-box;
	/* The inline start clears NC's sidebar toggle, as on My Work. */
	padding-block: var(--th-space-lg) var(--th-space-xl);
	padding-inline: calc(12 * var(--default-grid-baseline)) var(--th-space-xl);
	/* The canvas a team page and My Work use: the cards read as cards. */
	background: var(--color-background-dark);

	/* MyWorkItemRow reads its column widths through the cascade; My Work
	   declares the same four on .mywork__groups. */
	--th-mywork-col-team: calc(32 * var(--default-grid-baseline));
	--th-mywork-col-reason: minmax(0, calc(50 * var(--default-grid-baseline)));
	--th-mywork-col-due: calc(37 * var(--default-grid-baseline));
	--th-mywork-col-actions: calc(25 * var(--default-grid-baseline));
}

.today-home__toolbar {
	display: flex;
	justify-content: flex-end;
}

/* The team home's edit banner. */
.today-home__banner {
	display: flex;
	align-items: center;
	flex-wrap: wrap;
	gap: var(--th-space-sm);
	padding: var(--th-space-sm) var(--th-space-md);
	background: var(--color-main-background);
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-element);
	font-size: var(--th-font-meta);
}

.today-home__banner-text {
	flex: 1 1 calc(70 * var(--default-grid-baseline));
	min-width: 0;
}

.today-home__banner-actions {
	display: flex;
	flex-wrap: wrap;
	justify-content: flex-end;
	align-items: center;
	gap: var(--th-space-xs);
	margin-inline-start: auto;
}

/* An administrator who writes a list wants a list; a measure keeps a long
   message readable on a wide screen. */
.today-home__message-body {
	max-width: 72ch;
	padding: var(--th-space-md) var(--th-space-lg);
	font-size: var(--th-font-body);
	line-height: var(--th-line-height-relaxed);
}

.today-home__message-body :deep(p) { margin: 0 0 var(--th-space-sm); }
.today-home__message-body :deep(p:last-child) { margin-block-end: 0; }

.today-home__message-body :deep(ul),
.today-home__message-body :deep(ol) {
	margin: 0 0 var(--th-space-sm);
	padding-inline-start: var(--th-space-xl);
}

.today-home__message-body :deep(a) {
	color: var(--color-primary-element);
	text-decoration: underline;
}

.today-home__message-body :deep(a:focus-visible) {
	outline: 2px solid var(--color-primary-element);
	outline-offset: 2px;
	border-radius: var(--border-radius-small);
}

@media (max-width: 900px) {
	.today-home {
		padding-inline: var(--th-space-md);
		padding-block-start: calc(14 * var(--default-grid-baseline));
	}
}
</style>
