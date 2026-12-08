<script setup lang="ts">
import { Link, usePage } from "@inertiajs/vue3";
import { PauseCircle, Plus } from "lucide-vue-next";
import { computed, nextTick, ref } from "vue";

import AdminReportSection from "@/components/admin/AdminReportSection.vue";
import BookingServiceStatusDialog, {
  type BookingServiceDialogMode,
} from "@/components/admin/BookingServiceStatusDialog.vue";
import BookingStatusDialog from "@/components/admin/BookingStatusDialog.vue";
import { useLanguage } from "@/composables/useLanguage";
import AdminLayout from "@/layouts/admin/AdminLayout.vue";
import {
  addMinutes,
  formatDay,
  formatPrice,
  packageName,
  timeAgo,
  timezoneLabel,
} from "@/lib/adminBooking";
import type {
  AdminBookingSummaryData,
  AdminReportData,
  AdminRoomSummaryData,
  AppPageProps,
  BookingStatus,
} from "@/types";

const props = withDefaults(
  defineProps<{
    queue: AdminBookingSummaryData[];
    queueTotal: number;
    today: AdminBookingSummaryData[];
    nextAppointments?: AdminBookingSummaryData[];
    roomSummary?: AdminRoomSummaryData | null;
    pricingUnverified: number | null;
    roomSchedulingEnabled: boolean;
    canCreate: boolean;
    report?: AdminReportData | null;
  }>(),
  {
    nextAppointments: () => [],
    roomSummary: null,
    report: null,
  },
);

const { language, tr } = useLanguage();
const page = usePage<AppPageProps>();
const bookingService = computed(() => page.props.adminBookingService ?? null);
const serviceDialogMode = ref<BookingServiceDialogMode | null>(null);
const serviceDialogTrigger = ref<HTMLElement | null>(null);
const canPauseOnlineBooking = computed(
  () =>
    bookingService.value?.canToggle === true &&
    bookingService.value?.isPaused === false,
);
const hasHeaderActions = computed(
  () => props.canCreate || canPauseOnlineBooking.value,
);

function openPauseDialog(event: MouseEvent): void {
  serviceDialogTrigger.value = event.currentTarget as HTMLElement | null;
  serviceDialogMode.value = "pause";
}

function closePauseDialog(changed: boolean): void {
  serviceDialogMode.value = null;
  if (!changed) {
    void nextTick(() => {
      if (serviceDialogTrigger.value?.isConnected) {
        serviceDialogTrigger.value.focus();
      }
    });
  }
}
const answering = ref<{
  booking: AdminBookingSummaryData;
  next: BookingStatus;
} | null>(null);
const answerTrigger = ref<HTMLElement | null>(null);
const answeredIndex = ref<number | null>(null);
const queueHeading = ref<HTMLElement | null>(null);
const queueList = ref<HTMLUListElement | null>(null);

const todayLabel = computed(() =>
  new Intl.DateTimeFormat(language.value === "id" ? "id-ID" : "en-GB", {
    weekday: "long",
    day: "numeric",
    month: "long",
    year: "numeric",
    timeZone: "Asia/Jakarta",
  }).format(new Date()),
);

// On a phone the day's visits come first, so it shows only the next three that
// have not finished yet; the full day is one tap away on Jadwal.
// ponytail: "now" is read once per page load, like the date above.
const nowMinutes = minutesOf(
  new Intl.DateTimeFormat("en-GB", {
    timeZone: "Asia/Jakarta",
    hour: "2-digit",
    minute: "2-digit",
    hourCycle: "h23",
  }).format(new Date()),
);
function minutesOf(time: string): number {
  const [hours, minutes] = time.split(":").map(Number);
  return hours * 60 + minutes;
}
const nextVisits = computed(
  () =>
    new Set(
      props.today
        .filter(
          (booking) =>
            booking.status !== "completed" &&
            booking.status !== "no_show" &&
            minutesOf(booking.appointment.time) + booking.totalDurationMinutes >
              nowMinutes,
        )
        .slice(0, 3)
        .map((booking) => booking.reference),
    ),
);
const nowLabel = `${String(Math.floor(nowMinutes / 60)).padStart(2, "0")}:${String(nowMinutes % 60).padStart(2, "0")}`;

// Where each visit stands against "now": finished ones fade, the one under way
// stands out, and the first one still to come carries the "now" marker.
type VisitPhase = "past" | "current" | "upcoming";
function visitPhase(booking: AdminBookingSummaryData): VisitPhase {
  const start = minutesOf(booking.appointment.time);
  const end = start + booking.totalDurationMinutes;
  if (
    booking.status === "completed" ||
    booking.status === "no_show" ||
    booking.status === "cancelled" ||
    end <= nowMinutes
  ) {
    return "past";
  }
  return start <= nowMinutes ? "current" : "upcoming";
}
const firstUpcoming = computed(
  () =>
    props.today.find((booking) => visitPhase(booking) === "upcoming")
      ?.reference ?? null,
);

const roomStats = computed(() => {
  const summary = props.roomSummary;
  if (!summary) return [];
  return [
    { key: "free", count: summary.free, label: "ad.today.roomsFree" },
    {
      key: "occupied",
      count: summary.occupied,
      label: "ad.today.roomsOccupied",
    },
    {
      key: "cleaning",
      count: summary.cleaning,
      label: "ad.today.roomsCleaning",
    },
    { key: "blocked", count: summary.blocked, label: "ad.today.roomsBlocked" },
  ];
});

const canTriageQueue = computed(() =>
  props.queue.some((booking) =>
    booking.allowedTransitions.includes("confirmed"),
  ),
);

const isTodayQuiet = computed(
  () =>
    props.queue.length === 0 &&
    props.today.length === 0 &&
    props.nextAppointments.length === 0,
);

function bookingHref(booking: AdminBookingSummaryData): string {
  return `/admin/bookings/${encodeURIComponent(booking.reference)}`;
}

function queueRows(): HTMLElement[] {
  return Array.from(
    queueList.value?.querySelectorAll<HTMLElement>(
      ":scope > li[data-booking-row]",
    ) ?? [],
  );
}

function focusQueueRow(index: number): boolean {
  const rows = queueRows();
  if (!rows.length) return false;
  const clamped = Math.max(0, Math.min(index, rows.length - 1));
  rows[clamped].querySelector<HTMLElement>(".admin-row-link")?.focus();
  return true;
}

function openAnswer(
  booking: AdminBookingSummaryData,
  next: BookingStatus,
  trigger: HTMLElement | null,
): void {
  answerTrigger.value = trigger;
  const index = props.queue.findIndex(
    (item) => item.reference === booking.reference,
  );
  answeredIndex.value = index >= 0 ? index : null;
  answering.value = { booking, next };
}

function answer(
  booking: AdminBookingSummaryData,
  next: BookingStatus,
  event: MouseEvent,
): void {
  openAnswer(booking, next, event.currentTarget as HTMLElement);
}

// Keep keyboard triage moving: cancelling returns to the trigger, while an
// answered request advances focus to the next waiting item (or the heading when empty).
function answered(changed: boolean): void {
  const previousIndex = answeredIndex.value;
  answering.value = null;
  answeredIndex.value = null;
  void nextTick(() => {
    if (!changed) {
      const target = answerTrigger.value;
      if (target?.isConnected) target.focus();
      else if (previousIndex !== null && focusQueueRow(previousIndex)) return;
      else queueHeading.value?.focus();
      return;
    }

    if (previousIndex !== null && focusQueueRow(previousIndex)) return;
    queueHeading.value?.focus();
  });
}

function onQueueKeydown(event: KeyboardEvent): void {
  if (answering.value || event.ctrlKey || event.metaKey || event.altKey) return;
  const rawTarget = event.target as HTMLElement | null;
  const target =
    rawTarget === queueList.value
      ? (document.activeElement as HTMLElement | null)
      : rawTarget;
  if (!target || target.closest("input, textarea, select, [contenteditable]"))
    return;
  const row = target.closest<HTMLElement>("[data-booking-row]");
  if (!row || !queueList.value?.contains(row)) return;

  const rows = queueRows();
  const index = rows.indexOf(row);
  if (index < 0) return;

  const key = event.key;
  if (key === "ArrowDown" || key === "j" || key === "J") {
    event.preventDefault();
    focusQueueRow(index + 1);
    return;
  }
  if (key === "ArrowUp" || key === "k" || key === "K") {
    event.preventDefault();
    focusQueueRow(index - 1);
    return;
  }
  if (key === "Home") {
    event.preventDefault();
    focusQueueRow(0);
    return;
  }
  if (key === "End") {
    event.preventDefault();
    focusQueueRow(rows.length - 1);
    return;
  }

  if (event.repeat) return;
  const booking = props.queue[index];
  if (!booking || !booking.allowedTransitions.includes("confirmed")) return;

  if (key === "a" || key === "A") {
    event.preventDefault();
    openAnswer(
      booking,
      "confirmed",
      row.querySelector<HTMLElement>("[data-answer='confirmed']") ?? target,
    );
  } else if (key === "d" || key === "D") {
    event.preventDefault();
    openAnswer(
      booking,
      "cancelled",
      row.querySelector<HTMLElement>("[data-answer='cancelled']") ?? target,
    );
  }
}
</script>

<template>
  <div class="admin-shell">
    <AdminLayout :title="tr('ad.today.title')" :subtitle="todayLabel">
      <template v-if="hasHeaderActions" #actions>
        <button
          v-if="canPauseOnlineBooking"
          type="button"
          class="admin-button admin-button--danger"
          data-pause-booking-service
          @click="openPauseDialog"
        >
          <PauseCircle aria-hidden="true" />{{
            tr("ad.servicePause.pauseButton")
          }}
        </button>
        <Link
          v-if="canCreate"
          href="/admin/bookings/create"
          class="admin-button admin-button--primary"
          data-new-booking
        >
          <Plus aria-hidden="true" />{{ tr("ad.manual.new") }}
        </Link>
      </template>
      <div class="admin-content">
        <p
          v-if="page.props.flash.status"
          class="admin-flash"
          role="status"
          aria-live="polite"
        >
          {{ page.props.flash.status }}
        </p>
        <p
          v-if="pricingUnverified"
          class="admin-callout admin-callout--warning"
          data-pricing-alert
        >
          {{ tr("ad.today.pricing", { n: pricingUnverified }) }}
          <Link href="/admin/catalog" class="admin-callout__link">{{
            tr("ad.today.pricingLink")
          }}</Link>
        </p>

        <!-- One page: the owner's report panels continue the same two columns
             as the requests and the day's visits, with no break between them. -->
        <div
          class="admin-today"
          :class="{ 'admin-today--quiet': isTodayQuiet }"
        >
          <!-- The numbers band, as in an agent dashboard: rooms right now, and
               for the owner the report's period and totals. -->
          <div v-if="roomSummary || report" class="admin-statband">
            <section
              v-if="roomSummary"
              class="admin-statgroup admin-statgroup--rooms"
              aria-labelledby="today-rooms-title"
              data-room-summary
            >
              <header class="admin-statgroup__head">
                <div class="admin-statgroup__title">
                  <h2 id="today-rooms-title">
                    {{ tr("ad.today.roomsTitle") }}
                  </h2>
                </div>
                <Link href="/admin/rooms" class="admin-statgroup__link">
                  {{ tr("ad.today.roomsLink") }}
                </Link>
              </header>
              <ul class="admin-statgroup__stats" role="list">
                <li
                  v-for="stat in roomStats"
                  :key="stat.key"
                  class="admin-stat"
                  :class="[
                    `admin-stat--${stat.key}`,
                    { 'admin-stat--zero': stat.count === 0 },
                  ]"
                >
                  <span class="admin-stat__value">{{ stat.count }}</span
                  >{{ " "
                  }}<span class="admin-stat__label">{{ tr(stat.label) }}</span>
                </li>
              </ul>
              <p class="admin-statgroup__foot">
                {{
                  tr("ad.today.roomsOfTotal", { n: roomSummary.totalActive })
                }}
              </p>
            </section>
            <AdminReportSection v-if="report" :report="report" part="stats" />
          </div>

          <div class="admin-today__main">
            <section
              class="admin-panel admin-today__queue"
              :class="{ 'admin-panel--quiet': isTodayQuiet }"
              aria-labelledby="today-queue-title"
              data-queue
            >
              <header class="admin-panel__head">
                <h2 id="today-queue-title" ref="queueHeading" tabindex="-1">
                  {{ tr("ad.today.queue")
                  }}<span
                    class="admin-tab__count"
                    :class="{
                      'admin-tab__count--alert': queueTotal > 0,
                      'admin-tab__count--zero': queueTotal === 0,
                    }"
                    >{{ queueTotal }}</span
                  >
                </h2>
                <p v-if="queue.length">{{ tr("ad.today.queueNote") }}</p>
              </header>
              <p v-if="!queue.length" class="admin-panel__empty">
                {{ tr("ad.today.queueEmpty") }}
              </p>
              <ul
                v-else
                ref="queueList"
                class="admin-queue"
                role="list"
                @keydown="onQueueKeydown"
              >
                <li
                  v-for="booking in queue"
                  :key="booking.reference"
                  :data-booking-row="booking.reference"
                >
                  <div class="admin-queue__body">
                    <div class="admin-queue__top">
                      <Link
                        class="admin-row-link"
                        :href="bookingHref(booking)"
                        :title="booking.reference"
                        ><span class="admin-row-link__name">{{
                          booking.customer.name
                        }}</span></Link
                      >
                      <span
                        v-if="booking.requestedAt"
                        class="admin-record-secondary admin-nowrap"
                        >{{
                          tr("ad.list.requested", {
                            when: timeAgo(booking.requestedAt, language),
                          })
                        }}</span
                      >
                    </div>
                    <!-- Each "·" stays with the item before it, so no line starts with one. -->
                    <p class="admin-booking-list__meta">
                      <span class="admin-queue__day">{{
                        formatDay(booking.appointment.date, language, "short")
                      }}</span
                      >&nbsp;·
                      <span class="admin-queue__time"
                        >{{ booking.appointment.time }}
                        {{ timezoneLabel(booking.appointment.timezone) }}</span
                      >&nbsp;·
                      <span class="admin-booking-list__package">{{
                        packageName(booking, language)
                      }}</span
                      >&nbsp;·
                      <span>{{
                        tr("ad.list.guests", { n: booking.guests })
                      }}</span
                      >&nbsp;·
                      <span class="admin-price">{{
                        formatPrice(booking.totalPriceIdr)
                      }}</span>
                    </p>
                  </div>
                  <div
                    v-if="booking.allowedTransitions.includes('confirmed')"
                    class="admin-booking-list__actions"
                  >
                    <button
                      type="button"
                      class="admin-button admin-button--compact"
                      data-answer="cancelled"
                      aria-keyshortcuts="d"
                      :aria-label="`${tr(`ad.action.${booking.status}.cancelled`)} ${booking.customer.name}`"
                      @click="answer(booking, 'cancelled', $event)"
                    >
                      {{ tr(`ad.action.${booking.status}.cancelled`) }}
                    </button>
                    <button
                      type="button"
                      class="admin-button admin-button--primary admin-button--compact"
                      data-answer="confirmed"
                      aria-keyshortcuts="a"
                      :aria-label="`${tr(`ad.action.${booking.status}.confirmed`)} ${booking.customer.name}`"
                      @click="answer(booking, 'confirmed', $event)"
                    >
                      {{ tr(`ad.action.${booking.status}.confirmed`) }}
                    </button>
                  </div>
                </li>
              </ul>
              <p
                v-if="queue.length"
                class="admin-queue__hint"
                data-queue-shortcuts
              >
                <kbd>↑</kbd><kbd>↓</kbd> {{ tr("ad.today.keyMove") }} ·
                <template v-if="canTriageQueue">
                  <kbd>A</kbd> {{ tr("ad.today.keyApprove") }} · <kbd>D</kbd>
                  {{ tr("ad.today.keyDecline") }} ·
                </template>
                <kbd>Enter</kbd>
                {{ tr("ad.today.keyOpen") }}
              </p>
              <Link
                v-if="queueTotal > queue.length"
                href="/admin/bookings?scope=pending"
                class="admin-panel__more"
                >{{ tr("ad.today.queueMore", { n: queueTotal }) }}</Link
              >
            </section>
            <AdminReportSection v-if="report" :report="report" part="main" />
          </div>

          <div class="admin-today__side">
            <section
              class="admin-panel admin-today__agenda"
              :class="{ 'admin-panel--quiet': isTodayQuiet }"
              aria-labelledby="today-agenda-title"
              data-agenda
            >
              <header class="admin-panel__head">
                <h2 id="today-agenda-title">
                  {{ tr("ad.today.schedule")
                  }}<span
                    class="admin-tab__count"
                    :class="{ 'admin-tab__count--zero': today.length === 0 }"
                    >{{ today.length }}</span
                  >
                </h2>
              </header>
              <template v-if="!today.length">
                <p class="admin-panel__empty">
                  {{ tr("ad.today.scheduleEmpty") }}
                </p>
                <div
                  v-if="!queue.length && !nextAppointments.length"
                  class="admin-quiet-links"
                  data-quiet-links
                >
                  <Link href="/admin/schedule" class="admin-button">{{
                    tr("ad.today.openSchedule")
                  }}</Link>
                  <Link href="/admin/bookings?scope=all" class="admin-button">{{
                    tr("ad.today.openBookings")
                  }}</Link>
                </div>
                <div
                  v-if="nextAppointments.length"
                  class="admin-next-upcoming"
                  data-next-appointments
                >
                  <h3 class="admin-next-upcoming__title">
                    {{ tr("ad.today.nextHeading") }}
                  </h3>
                  <ol class="admin-agenda admin-agenda--upcoming">
                    <li
                      v-for="booking in nextAppointments"
                      :key="booking.reference"
                      :data-booking-row="booking.reference"
                    >
                      <div class="admin-agenda__when">
                        <span class="admin-agenda__day">{{
                          formatDay(booking.appointment.date, language, "short")
                        }}</span>
                        <time class="admin-agenda__time">{{
                          booking.appointment.time
                        }}</time>
                      </div>
                      <div class="admin-agenda__body">
                        <Link
                          class="admin-row-link"
                          :href="bookingHref(booking)"
                          :title="booking.reference"
                          ><span class="admin-row-link__name">{{
                            booking.customer.name
                          }}</span></Link
                        >
                        <span class="admin-record-secondary"
                          >{{ packageName(booking, language) }} ·
                          {{ booking.totalDurationMinutes }}
                          {{ tr("bookings.minutes") }} ·
                          {{
                            tr("ad.list.guests", { n: booking.guests })
                          }}</span
                        >
                      </div>
                      <span
                        class="admin-status"
                        :class="`admin-status--${booking.status}`"
                        >{{ tr(`ad.status.${booking.status}`) }}</span
                      >
                    </li>
                  </ol>
                  <Link
                    href="/admin/bookings?scope=upcoming"
                    class="admin-panel__more"
                    >{{ tr("ad.today.nextAll") }}</Link
                  >
                </div>
              </template>
              <p
                v-else-if="!nextVisits.size"
                class="admin-panel__empty admin-agenda__done"
              >
                {{ tr("ad.today.scheduleDone") }}
              </p>
              <ol
                v-if="today.length"
                class="admin-agenda admin-agenda--timeline"
              >
                <li
                  v-for="booking in today"
                  :key="booking.reference"
                  :data-booking-row="booking.reference"
                  :data-now="
                    booking.reference === firstUpcoming
                      ? tr('ad.today.now', { time: nowLabel })
                      : undefined
                  "
                  :class="[
                    `admin-agenda__item--${visitPhase(booking)}`,
                    {
                      'admin-agenda__later': !nextVisits.has(booking.reference),
                      'admin-agenda__first-upcoming':
                        booking.reference === firstUpcoming,
                    },
                  ]"
                >
                  <div class="admin-agenda__when">
                    <time class="admin-agenda__time">{{
                      booking.appointment.time
                    }}</time>
                    <span class="admin-agenda__until">{{
                      addMinutes(
                        booking.appointment.time,
                        booking.totalDurationMinutes,
                      )
                    }}</span>
                  </div>
                  <div class="admin-agenda__body">
                    <Link
                      class="admin-row-link"
                      :href="bookingHref(booking)"
                      :title="booking.reference"
                      ><span class="admin-row-link__name">{{
                        booking.customer.name
                      }}</span></Link
                    >
                    <span class="admin-record-secondary"
                      >{{ packageName(booking, language) }} ·
                      {{ booking.totalDurationMinutes }}
                      {{ tr("bookings.minutes") }} ·
                      {{ tr("ad.list.guests", { n: booking.guests }) }}</span
                    >
                  </div>
                  <span
                    v-if="visitPhase(booking) === 'current'"
                    class="admin-status admin-status--live"
                    >{{ tr("ad.today.inProgress") }}</span
                  >
                  <span
                    v-else
                    class="admin-status"
                    :class="`admin-status--${booking.status}`"
                    >{{ tr(`ad.status.${booking.status}`) }}</span
                  >
                </li>
              </ol>
              <Link
                v-if="today.length > nextVisits.size"
                href="/admin/schedule"
                class="admin-panel__more admin-agenda__all"
                >{{ tr("ad.today.scheduleAll") }}</Link
              >
            </section>
            <AdminReportSection v-if="report" :report="report" part="side" />
          </div>
        </div>
      </div>
    </AdminLayout>
    <BookingStatusDialog
      :booking="answering?.booking ?? null"
      :next-status="answering?.next ?? null"
      :room-scheduling-enabled="roomSchedulingEnabled"
      return-to="today"
      @close="answered"
    />
    <BookingServiceStatusDialog
      :mode="serviceDialogMode"
      :current-reason="bookingService?.reason ?? null"
      @close="closePauseDialog"
    />
  </div>
</template>
