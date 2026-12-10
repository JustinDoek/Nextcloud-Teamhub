<template>
	<!-- v4.21.6 — the body of Today's Shifts widget (DESIGN §2.295). Your
	     published shifts today and tomorrow (and last night's when it runs
	     into today), and the hand-over requests in your teams you could take
	     over. MyWorkToday draws the card around it and reads the data
	     (`GET /api/v1/mywork/shifts`); taking over and withdrawing go through
	     the roster's own routes, which check everything again.

	     v4.21.22 — Justin, 2026-12-08: your shifts are today's (tomorrow's
	     are in the Tomorrow widget); shift requests and open shifts run to
	     the end of this week, and a shift that is already over is not
	     listed, so an unanswered request does not linger. -->
	<div class="today-shifts">
		<h4 class="today-shifts__subtitle">{{ t('teamhub', 'Your shifts') }}</h4>
		<p v-if="!mine.length" class="today-shifts__muted">
			{{ t('teamhub', 'You have no shift today.') }}
		</p>
		<ul v-else class="today-shifts__list">
			<li v-for="shift in mine" :key="'mine-' + shift.id" class="today-shifts__row">
				<span class="today-shifts__swatch" :style="swatchStyle(shift)" aria-hidden="true" />
				<div class="today-shifts__main">
					<strong class="today-shifts__label">{{ shiftLabel(shift) }}</strong>
					<span class="today-shifts__muted">{{ whenText(shift) }}</span>
					<a
						class="today-shifts__team"
						:href="rosterHref(shift.teamId)"
						:aria-label="t('teamhub', 'Open the roster of {team}', { team: shift.teamName })"
						@click.prevent="$emit('open-roster', shift.teamId)">{{ shift.teamName }}</a>
				</div>
				<div v-if="shift.handoverRequestId" class="today-shifts__side">
					<NcChip
						no-close
						variant="warning"
						:text="t('teamhub', 'You asked to be replaced')" />
					<NcButton
						variant="tertiary"
						:disabled="busy"
						@click="withdraw(shift)">
						{{ t('teamhub', 'Withdraw the request') }}
					</NcButton>
				</div>
			</li>
		</ul>

		<h4 class="today-shifts__subtitle">
			{{ t('teamhub', 'Shift requests') }}
			<span class="today-shifts__count">{{ requests.length }}</span>
		</h4>
		<p v-if="!requests.length" class="today-shifts__muted">
			{{ t('teamhub', 'Nobody in your teams has asked to be replaced this week.') }}
		</p>
		<ul v-else class="today-shifts__list">
			<li v-for="request in requests" :key="'request-' + request.id" class="today-shifts__row">
				<NcAvatar
					:user="request.requesterUid"
					:display-name="request.requesterName"
					:size="avatarSm"
					:hide-status="true" />
				<div class="today-shifts__main">
					<strong class="today-shifts__label">{{ shiftLabel(request.shift) }}</strong>
					<span class="today-shifts__muted">{{ whenText(request.shift) }}</span>
					<span>{{ t('teamhub', '{name} asks to be replaced', { name: request.requesterName }) }}</span>
					<span class="today-shifts__muted">{{ request.reason || t('teamhub', 'No reason given') }}</span>
					<a
						class="today-shifts__team"
						:href="rosterHref(request.teamId)"
						:aria-label="t('teamhub', 'Open the roster of {team}', { team: request.teamName })"
						@click.prevent="$emit('open-roster', request.teamId)">{{ request.teamName }}</a>
				</div>
				<div class="today-shifts__side">
					<NcButton
						variant="secondary"
						:disabled="busy"
						:aria-label="takeOverLabel(request)"
						:title="takeOverLabel(request)"
						@click="takeOver(request)">
						<template #icon><AccountSwitch :size="iconBody" /></template>
						<!-- TRANSLATORS: button on Today to take over a shift a colleague asked to be replaced on -->
						{{ t('teamhub', 'Take over') }}
					</NcButton>
				</div>
			</li>
		</ul>
		<p v-if="truncated" class="today-shifts__muted">
			{{ t('teamhub', 'More requests are on the roster.') }}
		</p>

		<!-- v4.21.22 — places nobody holds yet, as the roster's Take this
		     shift offers them. -->
		<h4 class="today-shifts__subtitle">
			<!-- TRANSLATORS: Today's Shifts widget, published shifts this week that still need people -->
			{{ t('teamhub', 'Open shifts') }}
			<span class="today-shifts__count">{{ open.length }}</span>
		</h4>
		<p v-if="!open.length" class="today-shifts__muted">
			{{ t('teamhub', 'There are no open shifts in your teams this week.') }}
		</p>
		<ul v-else class="today-shifts__list">
			<li v-for="shift in open" :key="'open-' + shift.id" class="today-shifts__row">
				<span class="today-shifts__swatch" :style="swatchStyle(shift)" aria-hidden="true" />
				<div class="today-shifts__main">
					<strong class="today-shifts__label">{{ shiftLabel(shift) }}</strong>
					<span class="today-shifts__muted">{{ whenText(shift) }}</span>
					<span>{{ n('teamhub', '{count} more person needed', '{count} more people needed', shift.openCount, { count: shift.openCount, n: shift.openCount }) }}</span>
					<a
						class="today-shifts__team"
						:href="rosterHref(shift.teamId)"
						:aria-label="t('teamhub', 'Open the roster of {team}', { team: shift.teamName })"
						@click.prevent="$emit('open-roster', shift.teamId)">{{ shift.teamName }}</a>
				</div>
				<div class="today-shifts__side">
					<NcButton
						variant="secondary"
						:disabled="busy"
						:aria-label="t('teamhub', 'Take the {shift} shift on {when}', { shift: shiftLabel(shift), when: whenText(shift) })"
						:title="t('teamhub', 'Take the {shift} shift on {when}', { shift: shiftLabel(shift), when: whenText(shift) })"
						@click="claim(shift)">
						{{ t('teamhub', 'Take this shift') }}
					</NcButton>
				</div>
			</li>
		</ul>
		<p v-if="openTruncated" class="today-shifts__muted">
			{{ t('teamhub', 'More open shifts are on the roster.') }}
		</p>
	</div>
</template>

<script>
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { showError } from '@nextcloud/dialogs'
import axios from '@nextcloud/axios'
import { NcAvatar, NcButton, NcChip } from '@nextcloud/vue'
import AccountSwitch from 'vue-material-design-icons/AccountSwitch.vue'
import { AVATAR_SM, ICON_BODY } from '../../constants/uiTokens.js'
import { formatDate } from '../../lib/localDate.js'

export default {
	name: 'TodayShifts',
	components: { NcAvatar, NcButton, NcChip, AccountSwitch },
	props: {
		/** The answer of `GET /api/v1/mywork/shifts`, `available: true`. */
		shifts: { type: Object, required: true },
		/** v4.21.22 — MyWorkToday's clock, so a shift that ended leaves the lists. */
		nowSecs: { type: Number, required: true },
	},
	emits: ['changed', 'open-roster'],

	data() {
		return {
			busy: false,
		}
	},

	computed: {
		iconBody() { return ICON_BODY },
		avatarSm() { return AVATAR_SM },
		/** v4.21.22 — today's and last night's; tomorrow's are in the Tomorrow widget. */
		mine() {
			const list = Array.isArray(this.shifts.mine) ? this.shifts.mine : []
			return list.filter(shift => shift.day !== 'tomorrow' && !this.isOver(shift))
		},
		requests() {
			const list = Array.isArray(this.shifts.requests) ? this.shifts.requests : []
			return list.filter(request => !this.isOver(request.shift))
		},
		truncated() { return !!this.shifts.truncated },
		open() {
			const list = Array.isArray(this.shifts.open) ? this.shifts.open : []
			return list.filter(shift => !this.isOver(shift))
		},
		openTruncated() { return !!this.shifts.openTruncated },

		/** The browser's time as `HH:MM`, to compare with a shift's end. */
		nowTime() {
			const d = new Date(this.nowSecs * 1000)
			return String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0')
		},
	},

	methods: {
		t,
		n,

		/**
		 * v4.21.22 — a shift that has already ended: today's past its end
		 * time, or last night's once it ended this morning. Later days
		 * never are; the server sends nothing before today.
		 */
		isOver(shift) {
			if (!shift?.endTime) {
				return false
			}
			if (shift.day === 'today' && !shift.endsNextDay) {
				return shift.endTime <= this.nowTime
			}
			if (shift.day === 'yesterday') {
				return shift.endTime <= this.nowTime
			}
			return false
		},

		/** The role when the shift has one, as on the roster card, else the type. */
		shiftLabel(shift) {
			const role = String(shift.role || '').trim()
			return role !== '' ? role : shift.typeLabel
		},

		dayLabel(shift) {
			if (shift.day === 'yesterday') {
				// TRANSLATORS: Today's Shifts widget, a night shift that started yesterday and is still running
				return t('teamhub', 'Last night')
			}
			if (shift.day === 'later') {
				// v4.21.22 — later this week: the weekday's name.
				return formatDate(new Date(shift.date + 'T12:00:00').getTime(), { weekday: 'long' })
			}
			return shift.day === 'tomorrow' ? t('teamhub', 'Tomorrow') : t('teamhub', 'Today')
		},

		whenText(shift) {
			// TRANSLATORS: Today's Shifts widget, e.g. "Tomorrow, 07:00 to 15:00"
			return t('teamhub', '{day}, {start} to {end}', {
				day: this.dayLabel(shift),
				start: shift.startTime,
				end: shift.endTime,
			})
		},

		takeOverLabel(request) {
			return t('teamhub', 'Take the {shift} shift over from {name}', {
				shift: this.shiftLabel(request.shift),
				name: request.requesterName,
			})
		},

		/** A real address for a new tab; a plain click stays in TeamHub. */
		rosterHref(teamId) {
			return generateUrl('/apps/teamhub/') + '?team=' + encodeURIComponent(teamId) + '&roster'
		},

		/**
		 * The shift type's colour, as the roster shows it. Set by an
		 * administrator; only #rgb or #rrggbb is bound.
		 */
		swatchStyle(shift) {
			const color = typeof shift?.color === 'string' && /^#[0-9a-fA-F]{3}([0-9a-fA-F]{3})?$/.test(shift.color)
				? shift.color
				: 'var(--color-border-dark)'
			return { background: color }
		},

		async takeOver(request) {
			await this.send(
				generateUrl(`/apps/teamhub/api/v1/teams/${encodeURIComponent(request.teamId)}/roster/handovers/${Number(request.id)}/claim`),
				t('teamhub', 'Could not take over the shift.'),
			)
		},

		/** v4.21.22 — an open place, through the roster's own claim route. */
		async claim(shift) {
			await this.send(
				generateUrl(`/apps/teamhub/api/v1/teams/${encodeURIComponent(shift.teamId)}/roster/shifts/${Number(shift.id)}/claim`),
				t('teamhub', 'Could not take the shift.'),
			)
		},

		async withdraw(shift) {
			await this.send(
				generateUrl(`/apps/teamhub/api/v1/teams/${encodeURIComponent(shift.teamId)}/roster/handovers/${Number(shift.handoverRequestId)}/withdraw`),
				t('teamhub', 'Could not withdraw the request.'),
			)
		},

		/**
		 * The roster's own refusal is the useful sentence ("You are already
		 * on a shift at that time"), so it is shown when there is one.
		 */
		async send(url, fallback) {
			if (this.busy) {
				return
			}
			this.busy = true
			try {
				await axios.post(url)
				this.$emit('changed')
			} catch (e) {
				showError(e?.response?.data?.error || fallback)
				this.$emit('changed')
			} finally {
				this.busy = false
			}
		},
	},
}
</script>

<style scoped lang="scss">
.today-shifts {
	padding: var(--th-space-sm) var(--th-space-lg) var(--th-space-md);
}

.today-shifts__subtitle {
	display: flex;
	align-items: baseline;
	gap: var(--th-space-sm);
	margin: var(--th-space-sm) 0;
	font-size: var(--th-font-body);
	font-weight: var(--th-font-weight-semibold);
}

.today-shifts__count {
	color: var(--color-text-maxcontrast);
	font-size: var(--th-font-meta);
	font-weight: var(--th-font-weight-regular);
}

.today-shifts__list {
	list-style: none;
	margin: 0;
	padding: 0;
}

.today-shifts__row {
	display: flex;
	align-items: flex-start;
	gap: var(--th-space-md);
	padding-block: var(--th-space-sm);
	border-block-end: 1px solid var(--color-border);
}

.today-shifts__row:last-child {
	border-block-end: none;
}

.today-shifts__swatch {
	flex: 0 0 auto;
	width: calc(3 * var(--default-grid-baseline));
	height: calc(3 * var(--default-grid-baseline));
	margin-block-start: var(--th-space-xs);
	border-radius: 50%;
}

.today-shifts__main {
	display: flex;
	flex-direction: column;
	flex: 1 1 auto;
	min-width: 0;
	font-size: var(--th-font-body);
}

.today-shifts__label {
	font-weight: var(--th-font-weight-semibold);
}

.today-shifts__muted {
	margin: 0;
	color: var(--color-text-maxcontrast);
	font-size: var(--th-font-meta);
}

.today-shifts__team {
	align-self: flex-start;
	color: var(--color-primary-element);
	font-size: var(--th-font-meta);
}

.today-shifts__team:hover {
	text-decoration: underline;
}

.today-shifts__team:focus-visible {
	outline: 2px solid var(--color-primary-element);
	outline-offset: 2px;
	border-radius: var(--border-radius-small);
}

.today-shifts__side {
	display: flex;
	flex-direction: column;
	align-items: flex-end;
	flex: 0 0 auto;
	gap: var(--th-space-xs);
}
</style>
