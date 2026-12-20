<template>
	<div class="th-fed">
		<!-- A result is announced, not only shown. -->
		<div class="th-fed__status" role="status" aria-live="polite">
			<p v-if="notice" class="th-fed__notice">{{ notice }}</p>
			<p v-if="error" class="th-fed__error">
				<AlertCircleOutlineIcon :size="iconInline" aria-hidden="true" />
				{{ error }}
			</p>
		</div>

		<!-- TeamHub's own switch. Saved by the page with its other settings. -->
		<div class="th-fed__row">
			<div class="th-fed__row-text">
				<span class="th-fed__row-name">{{ t('teamhub', 'Teams from other servers') }}</span>
				<InfoHint
					controls="th-fed-teams-hint"
					:open="hintOpen"
					:label="t('teamhub', 'About teams from other servers')"
					@toggle="hintOpen = !hintOpen" />
			</div>
			<NcCheckboxRadioSwitch
				class="th-fed__row-control"
				type="switch"
				:model-value="teamsEnabled"
				:aria-label="t('teamhub', 'Teams from other servers')"
				:aria-describedby="licensed ? undefined : 'th-fed-license-note'"
				@update:model-value="$emit('update:teamsEnabled', $event)">
				{{ teamsEnabled ? t('teamhub', 'Enabled') : t('teamhub', 'Disabled') }}
			</NcCheckboxRadioSwitch>
		</div>
		<!-- The switch stays usable without a license: it also opens the teams
		     other servers own, and that asks for the owner's license only. -->
		<p v-if="!licensed" id="th-fed-license-note" class="th-fed__note">
			{{ t('teamhub', 'Sharing teams owned by this server needs a license. Opening teams from other servers does not.') }}
		</p>
		<div v-if="hintOpen" id="th-fed-teams-hint" class="th-fed__hint">
			<p>{{ t('teamhub', 'Show teams owned by another Nextcloud server to the people here who belong to them.') }}</p>
			<p>{{ t('teamhub', 'Members on another server can open a team owned here, read its modules and post messages, when both servers have this switch on. Talk, calendars and Deck boards reach them only when that app shares across servers, on both servers.') }}</p>
			<p>{{ t('teamhub', 'Only the server that owns the team needs a TeamHub license.') }}</p>
			<p>{{ t('teamhub', 'TeamHub also checks daily whether such a team still exists on its own server, and removes the local copy once that server says it is gone. A server that cannot be reached is left alone.') }}</p>
		</div>

		<!-- Each app's own switch. Not rendered for a delegated TeamHub
		     administrator, who may not change another app's settings. -->
		<template v-if="!forbidden">
			<ExplainedTitle
				class="th-fed__section"
				hint-id="th-fed-apps-about"
				:topic="t('teamhub', 'Federation per app')"
				:texts="[t('teamhub', 'These are the settings of the apps themselves. They apply to the whole server, not only to TeamHub.')]">
				<h3 class="th-fed__heading">{{ t('teamhub', 'Federation per app') }}</h3>
			</ExplainedTitle>

			<NcLoadingIcon v-if="loading" :size="iconBody" />
			<NcNoteCard v-else-if="loadError" type="error">
				{{ t('teamhub', 'Could not read the federation settings of the other apps.') }}
				<template #actions>
					<NcButton variant="secondary" @click="load">{{ t('teamhub', 'Retry') }}</NcButton>
				</template>
			</NcNoteCard>
			<ul v-else class="th-fed__list">
				<li v-for="row in rows" :key="row.key">
					<div class="th-fed__row">
						<div class="th-fed__row-text">
							<span class="th-fed__row-name">{{ row.label }}</span>
						</div>
						<NcCheckboxRadioSwitch
							v-if="row.installed && row.needs !== 'files'"
							class="th-fed__row-control"
							type="switch"
							:model-value="row.enabled"
							:disabled="saving"
							:aria-label="row.label"
							:aria-describedby="row.note ? `th-fed-note-${row.key}` : undefined"
							@update:model-value="save(row.key, $event)">
							{{ row.enabled ? t('teamhub', 'Enabled') : t('teamhub', 'Disabled') }}
						</NcCheckboxRadioSwitch>
						<span v-else class="th-fed__missing">{{ t('teamhub', 'Not available') }}</span>
					</div>
					<p v-if="row.note" :id="`th-fed-note-${row.key}`" class="th-fed__note">
						{{ row.note }}
						<a v-if="row.needs === 'app'" :href="appsUrl" class="th-fed__link">{{ t('teamhub', 'Open Apps') }}</a>
						<a v-if="row.needs === 'address'" :href="sharingSettingsUrl" class="th-fed__link">{{ t('teamhub', 'Open the sharing settings') }}</a>
					</p>
				</li>
			</ul>
		</template>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import { NcButton, NcCheckboxRadioSwitch, NcLoadingIcon, NcNoteCard } from '@nextcloud/vue'
import AlertCircleOutlineIcon from 'vue-material-design-icons/AlertCircleOutline.vue'
import ExplainedTitle from '../ExplainedTitle.vue'
import InfoHint from './InfoHint.vue'
import { ICON_BODY, ICON_INLINE } from '../../constants/uiTokens.js'

/**
 * Admin → TeamHub → Getting started → Federation (v4.22.45, DESIGN §2.334).
 *
 * TeamHub's own switch on top, then one switch per app that carries a team to
 * another server. Those belong to the apps: the server writes the value the
 * app's own settings page writes, and only when somebody uses the switch.
 */
export default {
	name: 'FederationSettingsPanel',

	components: { NcButton, NcCheckboxRadioSwitch, NcLoadingIcon, NcNoteCard, AlertCircleOutlineIcon, ExplainedTitle, InfoHint },

	props: {
		/** TeamHub's own *Teams from other servers* switch. */
		teamsEnabled: {
			type: Boolean,
			default: false,
		},
		/** This server has a license, so its own teams can be shared. */
		licensed: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['update:teamsEnabled'],

	data() {
		return {
			iconBody: ICON_BODY,
			iconInline: ICON_INLINE,
			hintOpen: false,
			loading: true,
			loadError: false,
			forbidden: false,
			saving: false,
			apps: [],
			notice: '',
			error: '',
		}
	},

	computed: {
		rows() {
			const labels = {
				// TRANSLATORS: switch label. "Nextcloud Teams" is the Nextcloud app that holds teams (also called Circles); whether its teams can have members on other Nextcloud servers
				circles: t('teamhub', 'Nextcloud Teams across servers'),
				// TRANSLATORS: switch label: whether files and folders can be shared with people on other Nextcloud servers, and received from them
				files: t('teamhub', 'Files across servers'),
				talk: t('teamhub', 'Talk across servers'),
				calendar: t('teamhub', 'Calendars across servers'),
				deck: t('teamhub', 'Deck boards across servers'),
				// TRANSLATORS: switch label: whether tables from the Tables app can be shared with people on other Nextcloud servers
				tables: t('teamhub', 'Tables across servers'),
			}
			const notes = {
				// TRANSLATORS: shown under an app that reads "Not available". "Files across servers" is the label of a switch in the same list
				files: t('teamhub', 'Needs Files across servers, which is off. The app keeps its own setting.'),
				app: t('teamhub', 'The app is not enabled on this server. Enable it under Apps first.'),
				address: t('teamhub', 'Has no effect until this server has an address under Federated Teams.'),
				// TRANSLATORS: shown under the "Files across servers" switch when the server only sends files to other servers, or only receives them
				both_ways: t('teamhub', 'Only sending or only receiving is on. Switching this on allows both.'),
			}
			// Nextcloud mounts an accepted share whatever the switch says, and
			// keeps copies of calendars and tables. TeamHub closes the team's,
			// the apps do not. Talk and Deck refuse by themselves.
			const off = t('teamhub', 'Stops new shares, and closes what teams from other servers share this way in TeamHub. What somebody already accepted stays in the app itself until that share is removed.')
			return this.apps
				.filter(app => labels[app.key])
				.map(app => ({
					...app,
					label: labels[app.key],
					note: notes[app.needs]
						|| (['files', 'calendar', 'tables'].includes(app.key) && app.installed && !app.enabled ? off : ''),
				}))
		},
		/** Where Nextcloud's Teams app has its Federated Teams address. */
		sharingSettingsUrl() {
			return generateUrl('/settings/admin/sharing')
		},
		appsUrl() {
			return generateUrl('/settings/apps')
		},
	},

	mounted() {
		this.load()
	},

	methods: {
		t,
		n,

		async load() {
			this.loading = true
			this.loadError = false
			try {
				const { data } = await axios.get(generateUrl('/apps/teamhub/api/v1/admin/federation/status'))
				this.apps = Array.isArray(data?.apps) ? data.apps : []
			} catch (e) {
				this.forbidden = e?.response?.status === 403
				this.loadError = !this.forbidden
			} finally {
				this.loading = false
			}
		},

		async save(key, enabled) {
			this.saving = true
			this.notice = ''
			this.error = ''
			try {
				// Every row comes back: one switch can change what another needs.
				const { data } = await axios.put(
					generateUrl('/apps/teamhub/api/v1/admin/federation/status/{key}', { key }),
					{ enabled: !!enabled },
				)
				this.apps = Array.isArray(data?.apps) ? data.apps : this.apps
				this.notice = t('teamhub', 'Saved')
			} catch {
				this.error = t('teamhub', 'Could not change the federation setting.')
				// Show what the server has, not what was clicked.
				await this.load()
			} finally {
				this.saving = false
			}
		},
	},
}
</script>

<style scoped>
.th-fed__status {
	min-height: var(--th-space-lg);
}

.th-fed__notice,
.th-fed__error {
	margin: 0;
	font-size: var(--th-font-meta);
}

.th-fed__notice {
	color: var(--color-text-maxcontrast);
}

.th-fed__error {
	display: flex;
	align-items: center;
	gap: var(--th-space-xs);
	color: var(--color-text-error);
}

/* The admin page's compact row, as in TeamsFrontendSwitch.vue: the setting on
   the start side, its switch on the end side. */
.th-fed__row {
	display: flex;
	align-items: center;
	gap: var(--th-space-md);
	flex-wrap: wrap;
	min-height: var(--default-clickable-area);
}

.th-fed__row-text {
	display: flex;
	align-items: center;
	gap: var(--th-space-xs);
	flex: 1 1 320px;
	min-width: 0;
}

.th-fed__row-name {
	font-size: var(--th-font-body);
	font-weight: var(--th-font-weight-bold);
}

.th-fed__row-control,
.th-fed__missing {
	flex: 0 0 auto;
}

.th-fed__missing {
	color: var(--color-text-maxcontrast);
}

.th-fed__hint {
	display: flex;
	flex-direction: column;
	gap: var(--th-space-sm);
	padding: var(--th-space-md);
	border-radius: var(--th-radius-card);
	background: var(--color-background-hover);
	font-size: var(--th-font-meta);
	color: var(--color-text-maxcontrast);
	line-height: var(--th-line-height-body);
}

.th-fed__hint p {
	margin: 0;
}

.th-fed__section {
	margin-block: var(--th-space-lg) var(--th-space-sm);
}

.th-fed__heading {
	margin: 0;
	font-size: var(--th-font-heading);
	font-weight: var(--th-font-weight-bold);
}

.th-fed__list {
	display: flex;
	flex-direction: column;
	gap: var(--th-space-sm);
	margin: 0;
	padding: 0;
	list-style: none;
}

.th-fed__note {
	margin: 0;
	font-size: var(--th-font-meta);
	color: var(--color-text-maxcontrast);
}

.th-fed__link {
	color: var(--color-main-text);
	text-decoration: underline;
}
</style>
