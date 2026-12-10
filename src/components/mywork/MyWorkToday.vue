<template>
	<!-- v4.21.3 — the Today day overview (DESIGN §2.292). Justin,
	     2026-12-01: it should tell you about today. Where do I work, who can
	     I meet there, what did I miss, what is due today and how far am I,
	     what is tomorrow, which appointments do I have. Read top to bottom:
	     the day in one line and four numbers, then place and agenda side by
	     side, then the work, then tomorrow.

	     v4.21.5 — on the home screen (TodayHome), no longer a My Work tab
	     (DESIGN §2.294). The `message` slot under the four numbers holds the
	     administrators' welcome message. The rows are the same MyWorkItemRow
	     as To do and hand their events to the host, which runs them through
	     MyWorkItemActions. -->
	<div class="mywork-today">
		<NcNoteCard v-if="queueError" type="error">
			<p>{{ t('teamhub', 'Could not load your work for today.') }}</p>
			<NcButton variant="secondary" @click="load">
				{{ t('teamhub', 'Try again') }}
			</NcButton>
		</NcNoteCard>

		<!-- v4.21.6 — the place for TodayHome's layout controls. -->
		<slot name="toolbar" />

		<!-- ── The widgets (v4.21.6, DESIGN §2.295) ───────────────────────
		     Each person arranges these themselves: the team home's grid
		     (grid-layout-plus, 12 columns, rows of 80 pixels, vertical
		     compaction), laid out by TodayHome's `layout`. Below the grid's
		     width (`gridded` false) they stack in reading order. A widget this
		     person cannot use is not drawn: no People, no calendar, no team
		     with Shifts, no administrators' message. One template for both:
		     the grid's own components, or plain divs.

		     v4.21.20 — the greeting with its four numbers (`day`) and the
		     administrators' message (`message`) are widgets as well, placed
		     and sized like the rest. The day has no heading bar outside edit
		     mode: the greeting is its heading. -->
		<component
			:is="gridded ? 'GridLayout' : 'div'"
			v-bind="gridded ? gridProps : {}"
			class="mywork-today__grid"
			:class="{ 'mywork-today__grid--stacked': !gridded, 'mywork-today__grid--editing': editMode }"
			@layout-updated="onGridMoved">
			<component
				:is="gridded ? 'GridItem' : 'div'"
				v-for="item in cells"
				:key="item.i"
				v-bind="gridded ? item : {}"
				class="mywork-today__cell">
				<section class="mywork-today__card" :aria-labelledby="cardLabelId(item.i)">
					<div v-if="item.i !== 'day' || editMode" class="mywork-today__head">
						<!-- The keyboard's drag handle, as on the team home. -->
						<div
							v-if="editMode"
							class="mywork-today__handle"
							tabindex="0"
							role="button"
							:aria-label="t('teamhub', 'Move {widget} with the arrow keys', { widget: widgetName(item.i) })"
							:title="t('teamhub', 'Move {widget} with the arrow keys', { widget: widgetName(item.i) })"
							@keydown.up.prevent="moveCell(item.i, 'up')"
							@keydown.down.prevent="moveCell(item.i, 'down')"
							@keydown.left.prevent="moveCell(item.i, 'left')"
							@keydown.right.prevent="moveCell(item.i, 'right')">
							<DragVariant :size="iconBody" aria-hidden="true" />
						</div>
						<component :is="widgetIcon(item.i)" :size="iconBody" aria-hidden="true" />
						<h3 :id="'mywork-today-' + item.i" class="mywork-today__title">
							<span>{{ widgetTitle(item.i) }}</span>
							<span v-if="item.i === 'due' && queueLoaded" class="mywork-today__count">{{ deadlines.today.length }}</span>
						</h3>
						<!-- v4.21.50 (DESIGN §2.313) — the card's commands in a ⋯ menu at
						     the end of its head, as every team dashboard widget has
						     them (TeamWidgetGrid .teamhub-widget-actions). Not in edit
						     mode, where the head holds the hide button. Today's
						     changes not on a public holiday: the server refuses a
						     change there. v4.21.51 (§2.314): the usual week, always. -->
						<NcActions
							v-if="item.i === 'where' && !editMode && workplaceLoaded"
							class="mywork-today__actions"
							force-menu
							:aria-label="t('teamhub', 'Actions for {widget}', { widget: widgetName(item.i) })"
							:title="t('teamhub', 'Actions for {widget}', { widget: widgetName(item.i) })">
							<NcActionButton
								v-if="canChangeToday"
								close-after-click
								:disabled="restoringWorkplace"
								@click="workplaceDialogOpen = true">
								<template #icon>
									<MapMarkerOutline :size="iconBody" />
								</template>
								{{ t('teamhub', 'Change for today') }}
							</NcActionButton>
							<NcActionButton
								v-if="canChangeToday && changedTodayHalves.length"
								close-after-click
								:disabled="restoringWorkplace"
								@click="restoreTodayWorkplace">
								<template #icon>
									<Restore :size="iconBody" />
								</template>
								{{ t('teamhub', 'Restore usual workplace') }}
							</NcActionButton>
							<NcActionSeparator v-if="canChangeToday" />
							<NcActionButton close-after-click @click="$emit('open-workplace-settings')">
								<template #icon>
									<CalendarEdit :size="iconBody" />
								</template>
								<!-- TRANSLATORS: menu item on Today's People card; opens TeamHub settings at the person's weekly workplace pattern -->
								{{ t('teamhub', 'Edit usual week') }}
							</NcActionButton>
						</NcActions>
						<!-- Every widget hides, the administrators' message too:
						     DESIGN §2.296, full control over Today's widgets. -->
						<NcButton
							v-if="editMode"
							class="mywork-today__hide"
							variant="tertiary"
							:aria-label="t('teamhub', 'Hide {widget}', { widget: widgetName(item.i) })"
							:title="t('teamhub', 'Hide {widget}', { widget: widgetName(item.i) })"
							@click="hideCell(item.i)">
							<template #icon><EyeOffOutline :size="iconBody" /></template>
						</NcButton>
					</div>

					<div class="mywork-today__cell-body">
						<!-- ── The day: date, greeting, four numbers ────── -->
						<div v-if="item.i === 'day'" class="mywork-today__hero">
							<p class="mywork-today__date">{{ todayLabel }}</p>
							<h2 id="mywork-today-greeting" class="mywork-today__greeting">{{ greeting }}</h2>

							<!-- Four numbers. Missed opens To do on its Overdue band.
							     v4.21.20 — Missed is what My Work shows under Overdue and
							     Action required together: Justin, 2026-12-08. Upcoming is
							     left out; it comes to Today on its due date. -->
							<div class="mywork-today__stats">
								<!-- Raw <button>: a My Work summary card, a multi-line card
								     row (carve-out in /ui-standards). -->
								<button
									v-if="queueLoaded && !queueError && missedCount > 0"
									type="button"
									class="mywork-today__stat mywork-today__stat--link"
									:aria-label="n('teamhub', 'Show the %n item that needs your action in To do', 'Show the %n items that need your action in To do', missedCount, { n: missedCount })"
									@click="$emit('show-overdue')">
									<span class="mywork-today__stat-value mywork-today__stat-value--error">{{ missedCount }}</span>
									<span class="mywork-today__stat-label">
										<AlertCircleOutline :size="iconInline" class="mywork-today__icon-error" aria-hidden="true" />
										<!-- TRANSLATORS: home screen Today, the number of items that are overdue or need your action, as My Work's Overdue and Action required show them -->
										{{ t('teamhub', 'Missed') }}
									</span>
									<span class="mywork-today__stat-hint">{{ t('teamhub', 'Open To do') }}</span>
								</button>
								<div v-else class="mywork-today__stat">
									<span class="mywork-today__stat-value">{{ queueLoaded && !queueError ? 0 : '' }}</span>
									<span class="mywork-today__stat-label">
										<CheckCircleOutline :size="iconInline" class="mywork-today__icon-success" aria-hidden="true" />
										{{ t('teamhub', 'Missed') }}
									</span>
									<span class="mywork-today__stat-hint">{{ t('teamhub', 'Nothing needs your action') }}</span>
								</div>

								<!-- v4.21.23 — unread team messages, the same count as the
								     badges in the sidebar, opening What's new (Justin,
								     2026-12-08). Raw <button>: a My Work summary card. -->
								<button
									type="button"
									class="mywork-today__stat mywork-today__stat--link"
									:aria-label="n('teamhub', '%n unread message. Open What’s new', '%n unread messages. Open What’s new', unreadCount, { n: unreadCount })"
									@click="$emit('show-whats-new')">
									<span class="mywork-today__stat-value">{{ unreadCount }}</span>
									<span class="mywork-today__stat-label">
										<MessageTextOutline :size="iconInline" aria-hidden="true" />
										<!-- TRANSLATORS: home screen Today, the number of team messages the user has not read yet -->
										{{ t('teamhub', 'Unread messages') }}
									</span>
									<span class="mywork-today__stat-hint">{{ t('teamhub', 'Open What’s new') }}</span>
								</button>

								<div class="mywork-today__stat">
									<span class="mywork-today__stat-value">
										{{ queueLoaded && !queueError ? t('teamhub', '{done} of {total}', { done: progress.done, total: progress.total }) : '' }}
									</span>
									<span class="mywork-today__stat-label">
										<CalendarCheck :size="iconInline" aria-hidden="true" />
										<!-- TRANSLATORS: My Work Today tab, how many of today's due items are done, shown under "2 of 5" -->
										{{ t('teamhub', 'Done today') }}
									</span>
									<NcProgressBar
										v-if="progress.total"
										class="mywork-today__progress"
										:value="progress.percent"
										:aria-label="t('teamhub', '{done} of {total} items due today are done', { done: progress.done, total: progress.total })" />
									<span v-else class="mywork-today__stat-hint">{{ t('teamhub', 'Nothing is due today.') }}</span>
								</div>

								<!-- v4.21.21 — Appointments opens the Calendar app, as an
								     appointment's own title does; Due tomorrow opens To do
								     on its Upcoming section (Justin, 2026-12-08). Without a
								     calendar, or before the numbers are in, they are plain. -->
								<component
									:is="calendarAvailable && agendaLoaded && !agendaError ? 'a' : 'div'"
									class="mywork-today__stat"
									:class="{ 'mywork-today__stat--link': calendarAvailable && agendaLoaded && !agendaError }"
									v-bind="calendarAvailable && agendaLoaded && !agendaError ? calendarLinkProps : {}">
									<span class="mywork-today__stat-value">{{ agendaLoaded && !agendaError ? todayEvents.length : '' }}</span>
									<span class="mywork-today__stat-label">
										<CalendarMonth :size="iconInline" aria-hidden="true" />
										<!-- TRANSLATORS: My Work Today tab, the number of calendar appointments today -->
										{{ t('teamhub', 'Appointments') }}
									</span>
									<span v-if="remainingEvents > 0" class="mywork-today__stat-hint">
										{{ n('teamhub', '%n still to come', '%n still to come', remainingEvents, { n: remainingEvents }) }}
									</span>
								</component>

								<!-- Raw <button>: a My Work summary card (carve-out in /ui-standards). -->
								<button
									v-if="queueLoaded && !queueError"
									type="button"
									class="mywork-today__stat mywork-today__stat--link"
									:aria-label="t('teamhub', 'Show upcoming work in To do')"
									:title="t('teamhub', 'Show upcoming work in To do')"
									@click="$emit('show-upcoming')">
									<span class="mywork-today__stat-value">{{ deadlines.tomorrow.length }}</span>
									<span class="mywork-today__stat-label">
										<CalendarArrowRight :size="iconInline" aria-hidden="true" />
										<!-- TRANSLATORS: My Work Today tab, the number of items due tomorrow -->
										{{ t('teamhub', 'Due tomorrow') }}
									</span>
								</button>
								<div v-else class="mywork-today__stat">
									<span class="mywork-today__stat-value" />
									<span class="mywork-today__stat-label">
										<CalendarArrowRight :size="iconInline" aria-hidden="true" />
										{{ t('teamhub', 'Due tomorrow') }}
									</span>
								</div>
							</div>
						</div>

						<!-- ── The administrators' message (TodayHome) ──── -->
						<slot v-else-if="item.i === 'message'" name="message" />

						<!-- ── Where you work, and who is there ─────────── -->
						<template v-else-if="item.i === 'where'">
							<div v-if="!workplaceLoaded" class="mywork-today__loading">
								<NcLoadingIcon :size="iconBody" />
							</div>
							<div v-else class="mywork-today__body">
								<p class="hidden-visually" role="status" aria-live="polite">{{ workplaceAnnouncement }}</p>
								<p v-if="!todayRows.length" class="mywork-today__muted">
									{{ t('teamhub', 'Nothing is planned for today in your People schedule.') }}
								</p>
								<ul v-else class="mywork-today__places">
									<li v-for="row in todayRows" :key="row.half" class="mywork-today__place">
										<span class="mywork-today__place-when">{{ halfLabel(row.half) }}</span>
										<span class="mywork-today__place-what">
											<span
												class="mywork-today__swatch"
												:style="swatchStyle(row.slot)"
												aria-hidden="true" />
											<strong>{{ row.slot.label || t('teamhub', 'Planned') }}</strong>
											<span v-if="placeText(row.slot)" class="mywork-today__muted">{{ placeText(row.slot) }}</span>
											<NcChip
												v-if="rowChanged(row)"
												no-close
												variant="tertiary"
												:text="t('teamhub', 'Changed for today')" />
										</span>
									</li>
								</ul>

								<!-- Who you can meet: teammates at your place, or at the
									 office when you are not at one. -->
								<template v-if="colleagues.mode !== 'none'">
									<h4 class="mywork-today__subtitle">
										{{ colleagues.mode === 'office' ? t('teamhub', 'At the office today') : t('teamhub', 'Who you can meet there') }}
										<span class="mywork-today__count">{{ colleagues.total }}</span>
									</h4>
									<p v-if="!colleagues.people.length" class="mywork-today__muted">
										{{ colleagues.mode === 'office'
											? t('teamhub', 'None of your teammates are at the office today.')
											: t('teamhub', 'None of your teammates are there today.') }}
									</p>
									<ul v-else class="mywork-today__people">
										<li
											v-for="person in visiblePeople"
											:key="person.userId"
											class="mywork-today__person"
											:title="personTitle(person)">
											<NcAvatar
												:user="person.userId"
												:display-name="person.displayName"
												:size="avatarMd"
												:hide-status="true" />
											<span class="mywork-today__person-name">{{ person.displayName }}</span>
											<span v-if="person.halves.length === 1" class="mywork-today__person-half">{{ halfLabel(person.halves[0] === 0 ? 'morning' : 'afternoon') }}</span>
										</li>
									</ul>
									<NcButton
										v-if="hiddenPeople > 0"
										variant="tertiary"
										@click="showAllPeople = true">
										{{ n('teamhub', 'Show %n more', 'Show %n more', hiddenPeople, { n: hiddenPeople }) }}
									</NcButton>
									<p v-if="colleagues.truncated" class="mywork-today__muted">
										{{ t('teamhub', 'Only part of your teams is shown.') }}
									</p>
								</template>

								<!-- v4.21.23 — birthdays today and this week, by the
								     department birthday widget's rules (Justin,
								     2026-12-08). Not drawn when there are none. -->
								<template v-if="birthdays.length">
									<h4 class="mywork-today__subtitle">
										<CakeVariantOutline :size="iconInline" aria-hidden="true" />
										{{ t('teamhub', 'Birthdays') }}
										<span class="mywork-today__count">{{ birthdays.length }}</span>
									</h4>
									<ul class="mywork-today__birthdays">
										<li
											v-for="person in birthdays"
											:key="'birthday-' + person.userId"
											class="mywork-today__birthday"
											:class="{ 'mywork-today__birthday--today': person.today }">
											<NcAvatar
												:user="person.userId"
												:display-name="person.displayName"
												:size="avatarMd"
												:hide-status="true" />
											<span class="mywork-today__birthday-name">{{ person.displayName }}</span>
											<span class="mywork-today__muted">{{ birthdayWhen(person) }}</span>
										</li>
									</ul>
								</template>
							</div>
						</template>

						<!-- ── Today's appointments ─────────────────────── -->
						<template v-else-if="item.i === 'appointments'">
							<NcNoteCard v-if="agendaError" type="error" class="mywork-today__note">
								<p>{{ t('teamhub', 'Could not load your calendar.') }}</p>
								<NcButton variant="secondary" @click="load">
									{{ t('teamhub', 'Try again') }}
								</NcButton>
							</NcNoteCard>
							<div v-else-if="!agendaLoaded" class="mywork-today__loading">
								<NcLoadingIcon :size="iconBody" />
							</div>
							<p v-else-if="!todayEvents.length" class="mywork-today__muted mywork-today__body">
								{{ t('teamhub', 'No appointments today.') }}
							</p>
							<ol v-else class="mywork-today__list">
								<li
									v-for="event in todayEvents"
									:key="event.id"
									class="mywork-today__event"
									:class="{
										'mywork-today__event--past': isPast(event),
										'mywork-today__event--now': isCurrent(event),
									}">
									<span class="mywork-today__time">
										<template v-if="event.allDay">{{ t('teamhub', 'All day') }}</template>
										<template v-else>
											<span>{{ timeOf(event.start) }}</span>
											<span v-if="event.end > event.start" class="mywork-today__muted">{{ timeOf(event.end) }}</span>
										</template>
									</span>
									<div class="mywork-today__event-main">
										<a
											v-if="calendarHref(event)"
											:href="calendarHref(event)"
											target="_blank"
											rel="noopener noreferrer"
											class="mywork-today__event-title">{{ event.title }}</a>
										<span v-else class="mywork-today__event-title">{{ event.title }}</span>
										<span class="mywork-today__event-meta">{{ eventMeta(event) }}</span>
									</div>
									<div class="mywork-today__event-side">
										<NcChip
											v-if="isCurrent(event)"
											no-close
											variant="primary"
											:text="t('teamhub', 'Now')" />
										<NcChip
											v-if="responseLabel(event)"
											no-close
											:variant="event.response === 'needs_action' ? 'warning' : 'tertiary'"
											:text="responseLabel(event)" />
										<NcButton
											v-if="talkHref(event) && !isPast(event)"
											variant="secondary"
											:href="talkHref(event)"
											target="_blank"
											:aria-label="t('teamhub', 'Join {title}', { title: event.title })"
											:title="t('teamhub', 'Join {title}', { title: event.title })">
											<template #icon><Video :size="iconBody" /></template>
											<!-- TRANSLATORS: button to join a Talk video call of a calendar appointment -->
											{{ t('teamhub', 'Join') }}
										</NcButton>
									</div>
								</li>
							</ol>
						</template>

						<!-- ── Due today ────────────────────────────────── -->
						<template v-else-if="item.i === 'due'">
							<div v-if="!queueLoaded" class="mywork-today__loading">
								<NcLoadingIcon :size="iconBody" />
							</div>
							<div v-else-if="progress.allDone" class="mywork-today__done">
								<PartyPopper :size="iconLarge" class="mywork-today__icon-success" aria-hidden="true" />
								<div>
									<p class="mywork-today__done-title">{{ t('teamhub', 'Everything due today is done') }}</p>
									<p class="mywork-today__muted">
										<template v-if="deadlines.tomorrow.length">
											{{ n('teamhub', 'Tomorrow %n item is due.', 'Tomorrow %n items are due.', deadlines.tomorrow.length, { n: deadlines.tomorrow.length }) }}
										</template>
										<template v-else>
											{{ t('teamhub', 'Nothing is due tomorrow.') }}
										</template>
									</p>
								</div>
							</div>
							<p v-else-if="!deadlines.today.length" class="mywork-today__muted mywork-today__body">
								{{ t('teamhub', 'Nothing is due today.') }}
							</p>
							<ul v-else class="mywork-today__list">
								<!-- v4.21.21 — one line a row: subject, team, Open,
								     the menu. The rest is on My Work. -->
								<MyWorkItemRow
									v-for="row in deadlines.today"
									:key="row.id"
									:item="row"
									:provider-names="providerNames"
									brief
									:compact="compact"
									:busy="busyItemId === row.id"
									@open="$emit('open', $event)"
									@open-team="$emit('open-team', $event)"
									@action="$emit('action', $event)"
									@snooze="$emit('snooze', $event)" />
							</ul>
						</template>

						<!-- ── Tomorrow ─────────────────────────────────── -->
						<template v-else-if="item.i === 'tomorrow'">
							<ul class="mywork-today__facts">
								<li v-if="workplaceAvailable && workplaceLoaded" class="mywork-today__fact">
									<MapMarkerOutline :size="iconInline" aria-hidden="true" />
									<span v-if="!tomorrowRows.length" class="mywork-today__muted">{{ t('teamhub', 'Nothing planned') }}</span>
									<span v-else>
										<template v-for="(row, i) in tomorrowRows" :key="row.half">
											<span v-if="i > 0">, </span>
											<span v-if="row.half !== 'day'" class="mywork-today__muted mywork-today__half">{{ halfLabel(row.half) }}</span>
											<strong>{{ row.slot.label || t('teamhub', 'Planned') }}</strong>
											<span v-if="placeText(row.slot)" class="mywork-today__muted"> ({{ placeText(row.slot) }})</span>
										</template>
									</span>
								</li>
								<li v-if="queueLoaded && !queueError" class="mywork-today__fact">
									<ClipboardCheckOutline :size="iconInline" aria-hidden="true" />
									<span v-if="deadlines.tomorrow.length">
										{{ n('teamhub', '%n item is due tomorrow', '%n items are due tomorrow', deadlines.tomorrow.length, { n: deadlines.tomorrow.length }) }}
									</span>
									<span v-else class="mywork-today__muted">{{ t('teamhub', 'Nothing is due tomorrow.') }}</span>
								</li>
								<!-- v4.21.22 — your shifts tomorrow, here rather than in
								     the Shifts widget (Justin, 2026-12-08). -->
								<li v-for="shift in tomorrowShifts" :key="'shift-' + shift.id" class="mywork-today__fact">
									<AccountSwitch :size="iconInline" aria-hidden="true" />
									<span>
										<strong class="mywork-today__fact-lead">{{ shiftLabel(shift) }}</strong>
										<!-- TRANSLATORS: Today's Tomorrow widget, a shift's times and team, e.g. "08:00 to 12:00, Finance" -->
										<span class="mywork-today__muted">{{ t('teamhub', '{start} to {end}, {team}', { start: shift.startTime, end: shift.endTime, team: shift.teamName }) }}</span>
									</span>
									<NcChip
										v-if="shift.handoverRequestId"
										no-close
										variant="warning"
										:text="t('teamhub', 'You asked to be replaced')" />
								</li>
								<li v-if="calendarAvailable && agendaLoaded && !agendaError" class="mywork-today__fact">
									<CalendarClock :size="iconInline" aria-hidden="true" />
									<span v-if="!tomorrowEvents.length" class="mywork-today__muted">{{ t('teamhub', 'No appointments tomorrow.') }}</span>
									<span v-else>
										{{ n('teamhub', '%n appointment', '%n appointments', tomorrowEvents.length, { n: tomorrowEvents.length }) }}
									</span>
								</li>
							</ul>
							<ol v-if="calendarAvailable && agendaLoaded && !agendaError && tomorrowEvents.length" class="mywork-today__list">
								<li v-for="event in tomorrowEvents" :key="event.id" class="mywork-today__event">
									<span class="mywork-today__time">
										<template v-if="event.allDay">{{ t('teamhub', 'All day') }}</template>
										<template v-else>
											<span>{{ timeOf(event.start) }}</span>
											<span v-if="event.end > event.start" class="mywork-today__muted">{{ timeOf(event.end) }}</span>
										</template>
									</span>
									<div class="mywork-today__event-main">
										<a
											v-if="calendarHref(event)"
											:href="calendarHref(event)"
											target="_blank"
											rel="noopener noreferrer"
											class="mywork-today__event-title">{{ event.title }}</a>
										<span v-else class="mywork-today__event-title">{{ event.title }}</span>
										<span class="mywork-today__event-meta">{{ eventMeta(event) }}</span>
									</div>
									<div class="mywork-today__event-side">
										<NcChip
											v-if="responseLabel(event)"
											no-close
											:variant="event.response === 'needs_action' ? 'warning' : 'tertiary'"
											:text="responseLabel(event)" />
									</div>
								</li>
							</ol>
						</template>

						<!-- ── Shifts (v4.21.6) ─────────────────────────── -->
						<TodayShifts
							v-else-if="item.i === 'shifts' && shifts"
							:shifts="shifts"
							:now-secs="nowSecs"
							@changed="load"
							@open-roster="$emit('open-roster', $event)" />
					</div>
				</section>
			</component>
		</component>

		<!-- v4.21.45 — *Change for today*, from the Where you work card. -->
		<TodayWorkplaceDialog
			v-if="workplaceDialogOpen"
			:open="workplaceDialogOpen"
			:date="bounds.todayIso"
			:day="workplace?.today || null"
			@changed="onWorkplaceChanged"
			@close="workplaceDialogOpen = false" />
	</div>
</template>

<script>
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { getCurrentUser } from '@nextcloud/auth'
import axios from '@nextcloud/axios'
import { showError } from '@nextcloud/dialogs'
import { NcActionButton, NcActions, NcActionSeparator, NcAvatar, NcButton, NcChip, NcLoadingIcon, NcNoteCard, NcProgressBar } from '@nextcloud/vue'
import { GridLayout, GridItem } from 'grid-layout-plus'
import AccountGroup from 'vue-material-design-icons/AccountGroup.vue'
import AccountMultipleOutline from 'vue-material-design-icons/AccountMultipleOutline.vue'
import AccountSwitch from 'vue-material-design-icons/AccountSwitch.vue'
import AlertCircleOutline from 'vue-material-design-icons/AlertCircleOutline.vue'
import CalendarArrowRight from 'vue-material-design-icons/CalendarArrowRight.vue'
import CalendarCheck from 'vue-material-design-icons/CalendarCheck.vue'
import CalendarClock from 'vue-material-design-icons/CalendarClock.vue'
import CalendarMonth from 'vue-material-design-icons/CalendarMonth.vue'
import CalendarToday from 'vue-material-design-icons/CalendarToday.vue'
import CakeVariantOutline from 'vue-material-design-icons/CakeVariantOutline.vue'
import CheckCircleOutline from 'vue-material-design-icons/CheckCircleOutline.vue'
import ClipboardCheckOutline from 'vue-material-design-icons/ClipboardCheckOutline.vue'
import DragVariant from 'vue-material-design-icons/DragVariant.vue'
import EyeOffOutline from 'vue-material-design-icons/EyeOffOutline.vue'
import HandWave from 'vue-material-design-icons/HandWave.vue'
import MapMarkerOutline from 'vue-material-design-icons/MapMarkerOutline.vue'
import Restore from 'vue-material-design-icons/Restore.vue'
import CalendarEdit from 'vue-material-design-icons/CalendarEdit.vue'
import MessageTextOutline from 'vue-material-design-icons/MessageTextOutline.vue'
import PartyPopper from 'vue-material-design-icons/PartyPopper.vue'
import Video from 'vue-material-design-icons/Video.vue'
import MyWorkItemRow from './MyWorkItemRow.vue'
import TodayShifts from './TodayShifts.vue'
import TodayWorkplaceDialog from './TodayWorkplaceDialog.vue'
import { todayWidgetName } from '../../constants/todayWidgets.js'
import { hideWidget, mergeMoved, moveWidget, stackOrder, TODAY_COLUMNS, visibleItems } from '../../lib/todayLayout.js'
import { formatDate, formatTime } from '../../lib/localDate.js'
import { categoriesParam, MY_WORK_TAB } from '../../lib/myWorkTabs.js'
import {
	dayBounds, dueProgress, eventsForDay, greetingPart, isCurrentEvent, isPastEvent,
	placeParts, safeCalendarPath, safeTalkUrl, splitDeadlines, workplaceRows,
	canChangeWorkplace, changedHalves, restorePart,
} from '../../lib/myWorkToday.js'
import { AVATAR_MD, ICON_BODY, ICON_INLINE, ICON_LARGE } from '../../constants/uiTokens.js'

/** Rows asked for today and tomorrow together; a two-day list is never this long. */
const DEADLINE_LIMIT = 200

/** How often the clock moves on: past and current events, the greeting, a new day. */
const TICK_MS = 60000

/** Avatars shown before "Show more". */
const PEOPLE_PREVIEW = 12

const NO_COLLEAGUES = Object.freeze({ mode: 'none', people: [], total: 0, truncated: false })

/** v4.21.6 — each widget's icon, by component name. */
const WIDGET_ICONS = Object.freeze({
	day: 'HandWave',
	message: 'AccountGroup',
	where: 'AccountMultipleOutline',
	appointments: 'CalendarClock',
	due: 'CalendarToday',
	tomorrow: 'CalendarArrowRight',
	shifts: 'AccountSwitch',
})

/** A settled request the server refused for want of a licence (`MyWorkController::licenseGate`). */
function isLicenseGate(result) {
	return result.status === 'rejected'
		&& result.reason?.response?.status === 403
		&& !!result.reason?.response?.data?.licenseGate
}

export default {
	name: 'MyWorkToday',
	components: {
		NcActionButton, NcActions, NcActionSeparator, NcAvatar, NcButton, NcChip, NcLoadingIcon, NcNoteCard, NcProgressBar,
		AccountGroup, AccountMultipleOutline, AccountSwitch, AlertCircleOutline, CalendarArrowRight, CalendarCheck, CalendarClock, CalendarMonth, CalendarToday,
		CakeVariantOutline, CheckCircleOutline, ClipboardCheckOutline, DragVariant, EyeOffOutline, HandWave, MapMarkerOutline, Restore, CalendarEdit,
		MessageTextOutline, PartyPopper, Video,
		GridLayout, GridItem,
		MyWorkItemRow, TodayShifts, TodayWorkplaceDialog,
	},
	props: {
		/** id → translated provider name, for the source label on each row. */
		providerNames: { type: Object, default: () => ({}) },
		/** The page's compact view. */
		compact: { type: Boolean, default: false },
		/** The row whose action is in flight. */
		busyItemId: { type: [String, Number], default: null },
		/** v4.21.6 — `{ items, hidden }`, from `resolveLayout()` in TodayHome. */
		layout: { type: Object, required: true },
		/** v4.21.6 — widgets can be dragged, resized, moved with the keys and hidden. */
		editMode: { type: Boolean, default: false },
		/** v4.21.6 — wide enough for the grid; otherwise the widgets stack. */
		gridded: { type: Boolean, default: true },
		/** v4.21.20 — TodayHome fills the `message` slot; the widget shows only then. */
		hasMessage: { type: Boolean, default: false },
	},
	emits: ['open', 'open-team', 'action', 'snooze', 'show-overdue', 'show-upcoming', 'show-whats-new', 'license-gated', 'update:layout', 'available', 'open-roster', 'open-workplace-settings'],

	data() {
		return {
			bounds: dayBounds(),
			nowSecs: Math.floor(Date.now() / 1000),
			// v4.21.20 — the queue's Action required, overdue rows included.
			actionRequiredCount: 0,
			doneToday: 0,
			deadlineItems: [],
			queueLoaded: false,
			queueError: false,
			events: [],
			agendaLoaded: false,
			agendaError: false,
			calendarAvailable: true,
			workplace: null,
			workplaceLoaded: false,
			workplaceAvailable: true,
			// v4.21.6 — `GET /mywork/shifts`; null until it answered available.
			shifts: null,
			showAllPeople: false,
			// v4.21.45 — *Change for today* and *Restore usual workplace*.
			workplaceDialogOpen: false,
			restoringWorkplace: false,
			// v4.22.0 — said to screen readers after a change or a restore:
			// the row changes in place and the menu has closed, so nothing
			// else tells them it worked (WCAG 4.1.3).
			workplaceAnnouncement: '',
		}
	},

	computed: {
		iconBody() { return ICON_BODY },
		iconInline() { return ICON_INLINE },
		iconLarge() { return ICON_LARGE },
		avatarMd() { return AVATAR_MD },

		/** v4.21.6 — the team home's grid settings, so the two feel the same. */
		gridProps() {
			return {
				layout: this.cells,
				colNum: TODAY_COLUMNS,
				rowHeight: 80,
				isDraggable: this.editMode,
				isResizable: this.editMode,
				margin: [12, 12],
				useCssTransforms: true,
				responsive: false,
				verticalCompact: true,
			}
		},

		/**
		 * v4.21.6 — the widgets this person can use. A part that is off or
		 * could not be read is not drawn, as before the grid: no People,
		 * no calendar, the work could not be loaded, no team with Shifts.
		 */
		availableWidgets() {
			const out = ['day', 'tomorrow']
			if (this.hasMessage) out.push('message')
			if (this.workplaceAvailable) out.push('where')
			if (this.calendarAvailable) out.push('appointments')
			if (!this.queueError) out.push('due')
			if (this.shifts) out.push('shifts')
			return out
		},

		/** v4.21.6 — the cells drawn: in the grid as placed, stacked in reading order. */
		cells() {
			const items = visibleItems(this.layout, this.availableWidgets)
			return this.gridded ? items : stackOrder(items)
		},

		/**
		 * v4.21.20 — Missed: what My Work lists under Overdue and Action
		 * required, the same sum as the sidebar badge (App's
		 * `refreshMyWorkCount`): the queue's Action required plus the
		 * workflow steps waiting on this person. Justin, 2026-12-08: until
		 * then it counted only rows dated before today, from every To do
		 * category, which matched none of the numbers on My Work.
		 */
		missedCount() {
			return this.actionRequiredCount + (Number(this.$store.getters['workflows/actionRequiredCount']) || 0)
		},

		/** v4.21.21 — the Appointments number: the Calendar app, in a new tab like an appointment's title. */
		calendarLinkProps() {
			return {
				href: generateUrl('/apps/calendar/'),
				target: '_blank',
				rel: 'noopener noreferrer',
				'aria-label': t('teamhub', 'Open the Calendar app'),
				title: t('teamhub', 'Open the Calendar app'),
			}
		},

		todayLabel() {
			return formatDate(this.bounds.todayStart * 1000, { weekday: 'long', day: 'numeric', month: 'long' })
		},

		tomorrowLabel() {
			return formatDate(this.bounds.tomorrowStart * 1000, { weekday: 'long', day: 'numeric', month: 'long' })
		},

		/** Good morning / afternoon / evening, with the first name when known. */
		greeting() {
			const name = getCurrentUser()?.displayName || ''
			const part = greetingPart(new Date(this.nowSecs * 1000).getHours())
			if (part === 'morning') {
				return name ? t('teamhub', 'Good morning, {name}', { name }) : t('teamhub', 'Good morning')
			}
			if (part === 'afternoon') {
				return name ? t('teamhub', 'Good afternoon, {name}', { name }) : t('teamhub', 'Good afternoon')
			}
			return name ? t('teamhub', 'Good evening, {name}', { name }) : t('teamhub', 'Good evening')
		},

		deadlines() {
			return splitDeadlines(this.deadlineItems, this.bounds)
		},

		progress() {
			return dueProgress(this.deadlines.today.length, this.doneToday)
		},

		todayEvents() {
			return eventsForDay(this.events, this.bounds.todayStart, this.bounds.tomorrowStart, this.bounds.todayIso)
		},

		tomorrowEvents() {
			return eventsForDay(this.events, this.bounds.tomorrowStart, this.bounds.dayAfterStart, this.bounds.tomorrowIso)
		},

		remainingEvents() {
			return this.todayEvents.filter(e => !e.allDay && !isPastEvent(e, this.nowSecs)).length
		},

		/**
		 * v4.21.23 — unread team messages: the sum of the per-team counts
		 * the sidebar badges show (`teams[].unread`, kept current by App's
		 * 60-second poll). Opening a team clears its part.
		 */
		unreadCount() {
			return (this.$store.state.teams || []).reduce((sum, team) => sum + (Number(team.unread) || 0), 0)
		},

		/** v4.21.23 — this week's birthdays, from the workplace answer. */
		birthdays() {
			return Array.isArray(this.workplace?.birthdays) ? this.workplace.birthdays : []
		},

		/** v4.21.22 — the viewer's published shifts tomorrow, for the Tomorrow widget. */
		tomorrowShifts() {
			const mine = Array.isArray(this.shifts?.mine) ? this.shifts.mine : []
			return mine.filter(shift => shift.day === 'tomorrow')
		},

		todayRows() {
			return workplaceRows(this.workplace?.today)
		},

		tomorrowRows() {
			return workplaceRows(this.workplace?.tomorrow)
		},

		/** v4.21.45 — today may be changed: not on a public holiday. */
		canChangeToday() {
			return canChangeWorkplace(this.workplace?.today)
		},

		/** v4.21.45 — today's half-days whose workplace was changed for the date. */
		changedTodayHalves() {
			return changedHalves(this.workplace?.today)
		},

		colleagues() {
			return this.workplace?.colleagues || NO_COLLEAGUES
		},

		visiblePeople() {
			return this.showAllPeople ? this.colleagues.people : this.colleagues.people.slice(0, PEOPLE_PREVIEW)
		},

		hiddenPeople() {
			return this.colleagues.people.length - this.visiblePeople.length
		},
	},

	watch: {
		/** TodayHome offers only the hidden widgets this person can use. */
		availableWidgets: {
			handler(value) { this.$emit('available', value) },
			immediate: true,
		},
	},

	/*
	 * v4.21.5 — loads on mount: on the home screen nothing else reads the
	 * queue for it, as MyWorkView did when this was a tab. The host calls
	 * `load()` again after a row's action.
	 */
	mounted() {
		this._tick = setInterval(this.tick, TICK_MS)
		this.load()
	},

	beforeUnmount() {
		clearInterval(this._tick)
	},

	methods: {
		t,
		n,

		/** Past and current move with the clock; at midnight the page is a new day. */
		tick() {
			this.nowSecs = Math.floor(Date.now() / 1000)
			if (this.nowSecs >= this.bounds.tomorrowStart) {
				this.load()
			}
		},

		/**
		 * Six requests side by side, each part failing on its own: the
		 * Action required number and the done-today number (pages of one,
		 * their totals are the counts), the rows due today and tomorrow, the
		 * agenda, and the workplace. An answer to an older load is dropped.
		 *
		 * v4.21.5 — every one of them answers the licence gate. A 403 with
		 * `licenseGate` (the licence lapsed while the page was open) is told
		 * to the host, which then shows the home screen without Today.
		 */
		async load() {
			const seq = (this._seq || 0) + 1
			this._seq = seq
			this.bounds = dayBounds()
			this.nowSecs = Math.floor(Date.now() / 1000)
			const b = this.bounds
			const categories = categoriesParam(MY_WORK_TAB.TODO)
			const queueUrl = generateUrl('/apps/teamhub/api/v1/mywork')

			// The workflow half of Missed. App loads the list for the sidebar
			// badge and again after every change; asked here only when it
			// has not answered yet.
			if (!this.$store.state.workflows?.loaded) {
				this.$store.dispatch('workflows/load')
			}
			const [actionRequired, due, done, agenda, workplace, shifts] = await Promise.allSettled([
				axios.get(queueUrl, { params: { categories: 'action_required', limit: 1 } }),
				axios.get(queueUrl, { params: { categories, dueFrom: b.todayStart, dueTo: b.dayAfterStart - 1, limit: DEADLINE_LIMIT, sortBy: 'deadline' } }),
				axios.get(queueUrl, { params: { categories: 'completed', dueFrom: b.todayStart, dueTo: b.tomorrowStart - 1, limit: DEADLINE_LIMIT } }),
				axios.get(generateUrl('/apps/teamhub/api/v1/mywork/agenda'), { params: { from: b.todayStart, to: b.dayAfterStart } }),
				axios.get(generateUrl('/apps/teamhub/api/v1/mywork/workplace'), { params: { date: b.todayIso } }),
				axios.get(generateUrl('/apps/teamhub/api/v1/mywork/shifts'), { params: { date: b.todayIso } }),
			])
			if (seq !== this._seq) {
				return
			}
			if ([actionRequired, due, done, agenda, workplace, shifts].some(isLicenseGate)) {
				this.$emit('license-gated')
				return
			}

			if (actionRequired.status === 'fulfilled' && due.status === 'fulfilled') {
				this.actionRequiredCount = Number(actionRequired.value.data?.total) || 0
				this.deadlineItems = Array.isArray(due.value.data?.items) ? due.value.data.items : []
				this.queueError = false
			} else {
				this.queueError = true
			}
			// Meetings are on the agenda; a finished one is not "work done".
			this.doneToday = done.status === 'fulfilled' && Array.isArray(done.value.data?.items)
				? done.value.data.items.filter(item => item.providerId !== 'meetings').length
				: 0
			this.queueLoaded = true

			if (agenda.status === 'fulfilled') {
				this.calendarAvailable = agenda.value.data?.available !== false
				this.events = Array.isArray(agenda.value.data?.events) ? agenda.value.data.events : []
				this.agendaError = false
			} else {
				this.agendaError = true
			}
			this.agendaLoaded = true

			// The workplace is a bonus: if it cannot be read, the card goes.
			if (workplace.status === 'fulfilled' && workplace.value.data?.available) {
				this.workplace = workplace.value.data
				this.workplaceAvailable = true
			} else {
				this.workplace = null
				this.workplaceAvailable = false
			}
			this.workplaceLoaded = true

			// v4.21.6 — Shifts, like the workplace, is a widget or nothing.
			this.shifts = shifts.status === 'fulfilled' && shifts.value.data?.available
				? shifts.value.data
				: null
		},

		// ── The grid (v4.21.6) ──────────────────────────────────────────

		/**
		 * The grid moved or resized the visible cells. v4.21.7: bound to
		 * grid-layout-plus's `layout-updated` (drag end, resize end), not
		 * `update:layout`, which 1.1.1 emits only on a breakpoint or column
		 * change. On `update:layout` a drag only moved the grid's own copies
		 * of `cells`, so *Done editing layout* saved the old places.
		 */
		onGridMoved(moved) {
			if (!this.gridded || !Array.isArray(moved)) {
				return
			}
			// The grid also answers when nothing moved (on mount, after a new
			// layout came in); passing that up would only go round again.
			const next = mergeMoved(this.layout, moved)
			const same = next.items.every((cell, i) => {
				const was = this.layout.items[i]
				return was && cell.x === was.x && cell.y === was.y && cell.w === was.w && cell.h === was.h
			})
			if (!same) {
				this.$emit('update:layout', next)
			}
		},

		moveCell(id, direction) {
			this.$emit('update:layout', moveWidget(this.layout, id, direction))
		},

		hideCell(id) {
			this.$emit('update:layout', hideWidget(this.layout, id))
		},

		/** The widget's name, for the hide and move labels and TodayHome's menu. */
		widgetName(id) {
			return todayWidgetName(id)
		},

		/** The heading on the widget: Tomorrow carries its date. */
		widgetTitle(id) {
			return id === 'tomorrow'
				? t('teamhub', 'Tomorrow, {date}', { date: this.tomorrowLabel })
				: todayWidgetName(id)
		},

		/** The card's name: its heading, or for the day the greeting. */
		cardLabelId(id) {
			return id === 'day' && !this.editMode ? 'mywork-today-greeting' : 'mywork-today-' + id
		},

		widgetIcon(id) {
			return WIDGET_ICONS[id] || 'CalendarToday'
		},

		/** v4.21.23 — Today, Tomorrow, or the weekday's name. */
		birthdayWhen(person) {
			if (person.today) {
				return t('teamhub', 'Today')
			}
			if (person.date === this.bounds.tomorrowIso) {
				return t('teamhub', 'Tomorrow')
			}
			return formatDate(new Date(person.date + 'T12:00:00').getTime(), { weekday: 'long' })
		},

		/** The role when the shift has one, as on the roster card, else the type. */
		shiftLabel(shift) {
			const role = String(shift.role || '').trim()
			return role !== '' ? role : shift.typeLabel
		},

		isPast(event) { return isPastEvent(event, this.nowSecs) },
		isCurrent(event) { return isCurrentEvent(event, this.nowSecs) },

		timeOf(secs) {
			return formatTime(secs * 1000, { hour: '2-digit', minute: '2-digit' })
		},

		calendarHref(event) {
			const path = safeCalendarPath(event.url)
			return path ? generateUrl(path) : ''
		},

		talkHref(event) {
			return safeTalkUrl(event.talkUrl)
		},

		/** Whose calendar, and where. */
		eventMeta(event) {
			const whose = event.source === 'team' && event.teamName
				? event.teamName
				: t('teamhub', 'Personal calendar')
			return event.location
				// TRANSLATORS: second line of a calendar appointment: whose calendar it is on (a team name or "Personal calendar"), then where it takes place
				? t('teamhub', '{calendar}, {location}', { calendar: whose, location: event.location })
				: whose
		},

		responseLabel(event) {
			switch (event.response) {
			case 'needs_action':
				// TRANSLATORS: chip on a calendar appointment whose invitation the user has not answered
				return t('teamhub', 'Not answered')
			case 'tentative':
				// TRANSLATORS: chip on a calendar appointment the user answered with "maybe"
				return t('teamhub', 'Tentative')
			case 'organiser':
				// TRANSLATORS: chip on a calendar appointment the user organised
				return t('teamhub', 'Organiser')
			default:
				return ''
			}
		},

		halfLabel(half) {
			if (half === 'morning') {
				// TRANSLATORS: My Work Today tab, the first half of the working day in the People schedule
				return t('teamhub', 'Morning')
			}
			if (half === 'afternoon') {
				// TRANSLATORS: My Work Today tab, the second half of the working day in the People schedule
				return t('teamhub', 'Afternoon')
			}
			return t('teamhub', 'All day')
		},

		/** v4.21.45 — a row of the card that was changed for today. */
		rowChanged(row) {
			const halves = row.half === 'day' ? [0, 1] : [row.half === 'morning' ? 0 : 1]
			return halves.some(half => this.changedTodayHalves.includes(half))
		},

		/**
		 * v4.21.45 — after *Change for today*: only the workplace is read
		 * again (who you can meet depends on it), not the whole page.
		 */
		/** After *Change for today* saved: read the card again and say so. */
		async onWorkplaceChanged() {
			await this.reloadWorkplace()
			this.announceWorkplace(t('teamhub', 'Your workplace for today is changed.'))
		},

		/** Clear first, so the same sentence twice is announced twice. */
		announceWorkplace(text) {
			this.workplaceAnnouncement = ''
			this.$nextTick(() => { this.workplaceAnnouncement = text })
		},

		async reloadWorkplace() {
			try {
				const { data } = await axios.get(generateUrl('/apps/teamhub/api/v1/mywork/workplace'), { params: { date: this.bounds.todayIso } })
				if (data?.available) {
					this.workplace = data
				}
			} catch (e) {
				// The card keeps what it had; the next load corrects it.
			}
		},

		/**
		 * v4.21.45 — back to the weekly workplace, for the changed half-days
		 * only: time off set in My presence is left alone.
		 */
		async restoreTodayWorkplace() {
			const part = restorePart(this.changedTodayHalves)
			if (!part || this.restoringWorkplace) {
				return
			}
			this.restoringWorkplace = true
			try {
				await axios.put(generateUrl('/apps/teamhub/api/v1/presence/slots/override-range'), {
					from_date: this.bounds.todayIso,
					to_date: this.bounds.todayIso,
					part,
					restore: true,
				})
				await this.reloadWorkplace()
				this.announceWorkplace(t('teamhub', 'Your usual workplace is restored for today.'))
			} catch (e) {
				// The server's reason is English and for the log; the
				// person gets one sentence.
				showError(t('teamhub', 'Your usual workplace could not be restored. Try again.'))
			} finally {
				this.restoringWorkplace = false
			}
		},

		placeText(slot) {
			return placeParts(slot).join(', ')
		},

		/**
		 * The type's own colour, as the People schedule shows it. An
		 * administrator-set colour from the server; only a #rgb or #rrggbb
		 * value is bound, anything else falls back to the border colour.
		 */
		swatchStyle(slot) {
			const color = typeof slot?.color === 'string' && /^#[0-9a-fA-F]{3}([0-9a-fA-F]{3})?$/.test(slot.color)
				? slot.color
				: 'var(--color-border-dark)'
			return { background: color }
		},

		personTitle(person) {
			return person.teams?.length
				? t('teamhub', '{name}, {teams}', { name: person.displayName, teams: person.teams.join(', ') })
				: person.displayName
		},
	},
}
</script>

<style scoped lang="scss">
.mywork-today {
	display: flex;
	flex-direction: column;
	gap: var(--th-space-lg);
}

/* ── The day ─────────────────────────────────────────────────────────── */

.mywork-today__hero {
	display: flex;
	flex-direction: column;
	gap: var(--th-space-sm);
	/* v4.21.20 — a widget now: the card draws the border and background. */
	padding: var(--th-space-lg) var(--th-space-xl);
}

.mywork-today__date {
	margin: 0;
	color: var(--color-text-maxcontrast);
	font-size: var(--th-font-body);
}

.mywork-today__greeting {
	margin: 0;
	font-size: var(--th-font-title);
	font-weight: var(--th-font-weight-bold);
	line-height: 1.2;
}

.mywork-today__stats {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(calc(40 * var(--default-grid-baseline)), 1fr));
	gap: var(--th-space-md);
	margin-block-start: var(--th-space-md);
}

.mywork-today__stat {
	display: flex;
	flex-direction: column;
	gap: var(--th-space-xs);
	min-height: calc(24 * var(--default-grid-baseline));
	margin: 0;
	padding: var(--th-space-md) var(--th-space-lg);
	box-sizing: border-box;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-container);
	background: var(--color-background-hover);
	color: var(--color-main-text);
	font-size: var(--th-font-body);
	/* NC's server.css makes a raw <button> bold (/ui-standards). */
	font-weight: var(--th-font-weight-regular);
	text-align: start;
}

.mywork-today__stat--link {
	cursor: pointer;
	/* v4.21.21 — Appointments is a link: no underline, the card's own ink. */
	text-decoration: none;
}

.mywork-today__stat--link:hover {
	background: var(--color-background-dark);
}

.mywork-today__stat--link:focus-visible {
	background: var(--color-background-dark);
	outline: 2px solid var(--color-primary-element);
	outline-offset: 2px;
}

.mywork-today__stat-value {
	min-height: var(--th-font-display);
	font-size: var(--th-font-display);
	font-weight: var(--th-font-weight-bold);
	line-height: 1;
	font-variant-numeric: tabular-nums;
}

.mywork-today__stat-value--error {
	color: var(--color-text-error);
}

.mywork-today__stat-label {
	display: inline-flex;
	align-items: center;
	gap: var(--th-space-xs);
	font-weight: var(--th-font-weight-semibold);
}

.mywork-today__stat-hint {
	color: var(--color-text-maxcontrast);
	font-size: var(--th-font-meta);
}

.mywork-today__progress {
	margin-block-start: var(--th-space-xs);
}

.mywork-today__icon-error {
	color: var(--color-element-error);
}

.mywork-today__icon-success {
	color: var(--color-element-success);
}

/* ── Cards ───────────────────────────────────────────────────────────── */

.mywork-today__grid--stacked {
	display: flex;
	flex-direction: column;
	gap: var(--th-space-lg);
}

/* In the grid a widget has the height of its cell and scrolls inside it, as
   on the team home; stacked, it has the height of what it holds. The grid
   draws its own 12px gutters; the canvas around it supplies the edge. */
.mywork-today__grid:not(.mywork-today__grid--stacked) {
	margin-inline: calc(-3 * var(--default-grid-baseline));
}

.mywork-today__grid:not(.mywork-today__grid--stacked) .mywork-today__card {
	display: flex;
	flex-direction: column;
	height: 100%;
	box-sizing: border-box;
}

.mywork-today__grid:not(.mywork-today__grid--stacked) .mywork-today__cell-body {
	flex: 1 1 auto;
	min-height: 0;
	overflow-y: auto;
}

.mywork-today__grid--editing .mywork-today__card {
	border-style: dashed;
	border-color: var(--color-primary-element);
}

.mywork-today__handle {
	display: inline-flex;
	align-items: center;
	cursor: grab;
	border-radius: var(--border-radius-small);
}

.mywork-today__handle:focus-visible {
	outline: 2px solid var(--color-primary-element);
	outline-offset: 2px;
}

.mywork-today__hide,
.mywork-today__actions {
	margin-inline-start: auto;
	flex-shrink: 0;
}

/* grid-layout-plus draws a resize triangle with ::before, as on the team
   home; its own placeholder shows where the widget will land. */
.mywork-today__grid :deep(.vgl-item__resizer::before) {
	border-color: var(--color-text-maxcontrast);
}

.mywork-today__grid :deep(.vgl-item--placeholder) {
	background: var(--color-primary-element-light);
	border-radius: var(--border-radius-container);
	opacity: 1;
}

.mywork-today__card {
	background: var(--color-main-background);
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-container);
	overflow: hidden;
}

.mywork-today__head {
	display: flex;
	align-items: center;
	gap: var(--th-space-md);
	padding: var(--th-space-sm) var(--th-space-lg);
	border-block-end: 1px solid var(--color-border);
	color: var(--color-text-maxcontrast);
}

.mywork-today__title {
	display: flex;
	align-items: baseline;
	gap: var(--th-space-sm);
	margin: 0;
	color: var(--color-main-text);
	font-size: var(--th-font-heading);
	font-weight: var(--th-font-weight-semibold);
}

.mywork-today__subtitle {
	display: flex;
	align-items: baseline;
	gap: var(--th-space-sm);
	margin: var(--th-space-md) 0 var(--th-space-sm);
	font-size: var(--th-font-body);
	font-weight: var(--th-font-weight-semibold);
}

.mywork-today__count {
	color: var(--color-text-maxcontrast);
	font-size: var(--th-font-meta);
	font-weight: var(--th-font-weight-regular);
}

.mywork-today__body {
	margin: 0;
	padding: var(--th-space-md) var(--th-space-lg);
}

.mywork-today__loading {
	display: flex;
	justify-content: center;
	padding: var(--th-space-lg);
}

.mywork-today__muted {
	color: var(--color-text-maxcontrast);
}

p.mywork-today__muted {
	margin: 0;
}

.mywork-today__note {
	margin: var(--th-space-md) var(--th-space-lg);
}

.mywork-today__list,
.mywork-today__places,
.mywork-today__people,
.mywork-today__facts {
	list-style: none;
	margin: 0;
	padding: 0;
}

/* ── Where you work ──────────────────────────────────────────────────── */

.mywork-today__place {
	display: flex;
	align-items: baseline;
	gap: var(--th-space-md);
	padding-block: var(--th-space-xs);
}

.mywork-today__place-when {
	flex: 0 0 auto;
	min-width: calc(20 * var(--default-grid-baseline));
	color: var(--color-text-maxcontrast);
	font-size: var(--th-font-meta);
}

.mywork-today__place-what {
	display: inline-flex;
	flex-wrap: wrap;
	align-items: center;
	gap: var(--th-space-sm);
	font-size: var(--th-font-body);
}

.mywork-today__swatch {
	display: inline-block;
	flex: 0 0 auto;
	width: calc(3 * var(--default-grid-baseline));
	height: calc(3 * var(--default-grid-baseline));
	border-radius: 50%;
}

.mywork-today__people {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(calc(22 * var(--default-grid-baseline)), 1fr));
	gap: var(--th-space-sm);
}

.mywork-today__person {
	display: flex;
	flex-direction: column;
	align-items: center;
	gap: var(--th-space-xs);
	min-width: 0;
	text-align: center;
}

.mywork-today__person-name {
	max-width: 100%;
	overflow: hidden;
	font-size: var(--th-font-meta);
	text-overflow: ellipsis;
	white-space: nowrap;
}

.mywork-today__person-half {
	color: var(--color-text-maxcontrast);
	font-size: var(--th-font-meta);
}

/* ── Agenda ──────────────────────────────────────────────────────────── */

.mywork-today__event {
	display: flex;
	align-items: center;
	gap: var(--th-space-lg);
	padding: var(--th-space-sm) var(--th-space-lg);
	border-block-end: 1px solid var(--color-border);
}

.mywork-today__event:last-child {
	border-block-end: none;
}

.mywork-today__event--past {
	color: var(--color-text-maxcontrast);
}

.mywork-today__event--now {
	background: var(--color-primary-element-light);
}

.mywork-today__time {
	display: flex;
	flex-direction: column;
	flex: 0 0 auto;
	min-width: calc(14 * var(--default-grid-baseline));
	font-size: var(--th-font-meta);
	font-variant-numeric: tabular-nums;
}

.mywork-today__event-main {
	display: flex;
	flex-direction: column;
	flex: 1 1 auto;
	min-width: 0;
}

.mywork-today__event-title {
	overflow: hidden;
	color: inherit;
	font-size: var(--th-font-body);
	font-weight: var(--th-font-weight-medium);
	text-overflow: ellipsis;
	white-space: nowrap;
}

a.mywork-today__event-title:hover {
	text-decoration: underline;
}

a.mywork-today__event-title:focus-visible {
	outline: 2px solid var(--color-primary-element);
	outline-offset: 2px;
	border-radius: var(--border-radius-small);
}

.mywork-today__event-meta {
	overflow: hidden;
	color: var(--color-text-maxcontrast);
	font-size: var(--th-font-meta);
	text-overflow: ellipsis;
	white-space: nowrap;
}

.mywork-today__event-side {
	display: flex;
	align-items: center;
	flex: 0 0 auto;
	gap: var(--th-space-sm);
}

/* ── Due today, all done ─────────────────────────────────────────────── */

.mywork-today__done {
	display: flex;
	align-items: center;
	gap: var(--th-space-lg);
	padding: var(--th-space-lg);
}

.mywork-today__done-title {
	margin: 0;
	font-size: var(--th-font-heading);
	font-weight: var(--th-font-weight-semibold);
}

/* ── Tomorrow ────────────────────────────────────────────────────────── */

.mywork-today__facts {
	display: flex;
	flex-direction: column;
	gap: var(--th-space-xs);
	padding: var(--th-space-md) var(--th-space-lg);
	border-block-end: 1px solid var(--color-border);
}

.mywork-today__facts:last-child {
	border-block-end: none;
}

.mywork-today__birthdays {
	display: flex;
	flex-direction: column;
	gap: var(--th-space-xs);
	margin: 0;
	padding: 0;
	list-style: none;
}

.mywork-today__birthday {
	display: flex;
	align-items: center;
	gap: var(--th-space-sm);
	font-size: var(--th-font-body);
}

.mywork-today__birthday-name {
	flex: 1 1 auto;
	min-width: 0;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.mywork-today__birthday--today .mywork-today__birthday-name {
	font-weight: var(--th-font-weight-semibold);
}

.mywork-today__fact {
	display: flex;
	align-items: center;
	gap: var(--th-space-sm);
	font-size: var(--th-font-body);
}

/* v4.21.22 — "Morning Office", not "MorningOffice": the template's own
   whitespace is condensed away between the two elements. */
.mywork-today__half,
.mywork-today__fact-lead {
	margin-inline-end: var(--th-space-xs);
}
</style>
