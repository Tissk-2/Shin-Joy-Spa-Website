<script setup lang="ts">
import { computed, nextTick, ref, watch } from "vue";
import { useLanguage } from "@/composables/useLanguage";
import { latestBookingDate, todayIso } from "@/lib/booking";
import type { TimeState } from "@/lib/roomAvailability";

// The booking step's date and time: a month calendar that is always open, the
// time list beside it, and the typed date field kept as a fallback under the
// calendar. Shared by the customer booking page and the staff "new booking" page.
const props = withDefaults(
  defineProps<{
    date: string;
    time: string;
    times: readonly string[];
    dateId: string;
    timeId: string;
    dateLabel: string;
    timeLabel: string;
    dateInvalid?: boolean;
    timeInvalid?: boolean;
    dateDescribedBy?: string;
    timeDescribedBy?: string;
    // Why the time list is empty, when the page knows better than "nothing free".
    emptyText?: string;
    tone?: "site" | "admin";
    // From room availability: a time with one room left, or none. Plain times have no entry.
    timeStates?: Readonly<Record<string, TimeState>>;
    // Bookable dates in the visible month that have zero free rooms left.
    fullDates?: readonly string[];
    // Furthest number of days ahead a booking can be placed (defaults to 365).
    maxAdvanceDays?: number;
    // Show the native <input type="date"> fallback under the calendar (admin keeps it).
    showDateInput?: boolean;
    // Group start times into morning, afternoon and evening bands.
    groupTimes?: boolean;
  }>(),
  {
    tone: "site",
    timeStates: () => ({}),
    fullDates: () => [],
    showDateInput: true,
    groupTimes: false,
  },
);
const emit = defineEmits<{
  "update:date": [value: string];
  "update:time": [value: string];
  "update:month": [value: string];
}>();
const { language, tr } = useLanguage();

// Calendar days are handled as UTC midnights so no time zone can shift a day.
const DAY = 86_400_000;
const toMs = (iso: string) => Date.parse(`${iso}T00:00:00Z`);
const toIso = (ms: number) => new Date(ms).toISOString().slice(0, 10);
const isDate = (value: string) =>
  /^\d{4}-\d{2}-\d{2}$/.test(value) && toIso(toMs(value)) === value;
const addDays = (iso: string, days: number) => toIso(toMs(iso) + days * DAY);
const monthOf = (iso: string) => `${iso.slice(0, 8)}01`;
const addMonths = (iso: string, months: number) => {
  const [year, month, day] = iso.split("-").map(Number);
  const last = new Date(Date.UTC(year, month - 1 + months + 1, 0)).getUTCDate();
  return toIso(Date.UTC(year, month - 1 + months, Math.min(day, last)));
};
const weekday = (iso: string) => (new Date(toMs(iso)).getUTCDay() + 6) % 7; // Monday = 0

const today = todayIso();
const latest = computed(() => latestBookingDate(today, props.maxAdvanceDays));
// A date already in the past (an old draft) still shows with its times; the form's
// own validation reports it. Only new picks are kept between today and the latest date.
const chosen = computed(() => (isDate(props.date) ? props.date : ""));
const view = ref(monthOf(chosen.value || today));
const focusDate = ref(
  chosen.value && chosen.value >= today ? chosen.value : today,
);
watch(chosen, (value) => {
  if (!value) return;
  view.value = monthOf(value);
  focusDate.value = value;
});
watch(
  () => view.value.slice(0, 7),
  (month) => emit("update:month", month),
);
const fullSet = computed(() => new Set(props.fullDates));
const isFullDay = (day: {
  iso: string;
  inMonth: boolean;
  unavailable: boolean;
}) => day.inMonth && !day.unavailable && fullSet.value.has(day.iso);

const locale = computed(() => (language.value === "id" ? "id-ID" : "en-GB"));
const longDateFormatter = computed(
  () =>
    new Intl.DateTimeFormat(locale.value, {
      timeZone: "UTC",
      weekday: "long",
      day: "numeric",
      month: "long",
      year: "numeric",
    }),
);
const monthFormatter = computed(
  () =>
    new Intl.DateTimeFormat(locale.value, {
      timeZone: "UTC",
      month: "long",
      year: "numeric",
    }),
);
const weekdayShortFormatter = computed(
  () =>
    new Intl.DateTimeFormat(locale.value, {
      timeZone: "UTC",
      weekday: "short",
    }),
);
const weekdayLongFormatter = computed(
  () =>
    new Intl.DateTimeFormat(locale.value, {
      timeZone: "UTC",
      weekday: "long",
    }),
);
const longDate = (iso: string) =>
  longDateFormatter.value.format(new Date(toMs(iso)));
const monthLabel = computed(() =>
  monthFormatter.value.format(new Date(toMs(view.value))),
);
// 7 to 13 January 2025 run Monday to Sunday.
const weekdayDates = Array.from(
  { length: 7 },
  (_, index) => new Date(Date.UTC(2025, 0, 6 + index)),
);
const weekdays = computed(() =>
  weekdayDates.map((date) => ({
    short: weekdayShortFormatter.value.format(date),
    long: weekdayLongFormatter.value.format(date),
  })),
);
// Render only the weeks the month actually spans (4, 5, or 6) so trailing next-month rows do not clutter mobile calendars.
const days = computed(() => {
  const lead = weekday(view.value);
  const [year, month] = view.value.split("-").map(Number);
  const daysInMonth = new Date(Date.UTC(year, month, 0)).getUTCDate();
  const totalCells = Math.ceil((lead + daysInMonth) / 7) * 7;
  const startMs = toMs(view.value) - lead * DAY;
  const viewMonth = view.value.slice(0, 7);
  const formatter = longDateFormatter.value;
  return Array.from({ length: totalCells }, (_, index) => {
    const ms = startMs + index * DAY;
    const iso = toIso(ms);
    return {
      iso,
      number: Number(iso.slice(8)),
      inMonth: iso.slice(0, 7) === viewMonth,
      unavailable: iso < today || iso > latest.value,
      label: formatter.format(new Date(ms)),
    };
  });
});
const weeks = computed(() => {
  const count = days.value.length / 7;
  return Array.from({ length: count }, (_, week) =>
    days.value.slice(week * 7, week * 7 + 7),
  );
});
const hasFullInView = computed(() => days.value.some((day) => isFullDay(day)));
// One day in the grid takes Tab focus; the arrow keys move it (roving tabindex).
const tabbable = computed(
  () =>
    days.value.find((day) => day.iso === focusDate.value && !day.unavailable)
      ?.iso ?? days.value.find((day) => day.inMonth && !day.unavailable)?.iso,
);
const canGoBack = computed(() => view.value > monthOf(today));
const canGoForward = computed(() => view.value < monthOf(latest.value));

const grid = ref<HTMLTableElement>();
function choose(iso: string): void {
  if (iso < today || iso > latest.value) return;
  focusDate.value = iso;
  view.value = monthOf(iso);
  emit("update:date", iso);
}
function showMonth(months: number): void {
  view.value = addMonths(view.value, months);
}
async function onKey(event: KeyboardEvent): Promise<void> {
  const from = tabbable.value ?? today;
  const moves: Record<string, () => string> = {
    ArrowLeft: () => addDays(from, -1),
    ArrowRight: () => addDays(from, 1),
    ArrowUp: () => addDays(from, -7),
    ArrowDown: () => addDays(from, 7),
    Home: () => addDays(from, -weekday(from)),
    End: () => addDays(from, 6 - weekday(from)),
    PageUp: () => addMonths(from, -1),
    PageDown: () => addMonths(from, 1),
  };
  const move = moves[event.key];
  if (!move) return;
  event.preventDefault();
  const target = move();
  const next =
    target < today ? today : target > latest.value ? latest.value : target;
  focusDate.value = next;
  view.value = monthOf(next);
  await nextTick();
  grid.value?.querySelector<HTMLElement>(`[data-date="${next}"]`)?.focus();
}
function typed(event: Event): void {
  emit("update:date", (event.target as HTMLInputElement).value);
}
function pickTime(slot: string, event: Event): void {
  if (props.timeStates[slot] === "full") return;
  emit("update:time", slot);
  // Lift the chosen time clear of the scrolling column's fade (see its scroll-padding).
  (event.target as HTMLElement).scrollIntoView?.({ block: "nearest" });
}

const timeLabelId = computed(() => `${props.timeId}-label`);
const timeGroups = computed(() => {
  if (!props.groupTimes) {
    return props.times.length
      ? [{ key: "all", label: "", slots: props.times }]
      : [];
  }
  const morning = props.times.filter((slot) => slot < "12:00");
  const midday = props.times.filter(
    (slot) => slot >= "12:00" && slot < "15:00",
  );
  const afternoon = props.times.filter(
    (slot) => slot >= "15:00" && slot < "18:00",
  );
  const evening = props.times.filter((slot) => slot >= "18:00");
  return [
    { key: "morning", label: tr("dtp.morning"), slots: morning },
    { key: "midday", label: tr("dtp.midday"), slots: midday },
    { key: "afternoon", label: tr("dtp.afternoon"), slots: afternoon },
    { key: "evening", label: tr("dtp.evening"), slots: evening },
  ].filter((group) => group.slots.length > 0);
});
const selectedGroupKey = ref("");
const defaultGroupKey = computed(() => {
  if (!timeGroups.value.length) return "";
  if (props.time) {
    const containing = timeGroups.value.find((group) =>
      group.slots.includes(props.time),
    );
    if (containing) return containing.key;
  }
  const firstAvailable = timeGroups.value.find((group) =>
    group.slots.some((slot) => props.timeStates[slot] !== "full"),
  );
  return firstAvailable?.key ?? timeGroups.value[0].key;
});
const activeGroupKey = computed(() => {
  if (
    selectedGroupKey.value &&
    timeGroups.value.some((group) => group.key === selectedGroupKey.value)
  ) {
    return selectedGroupKey.value;
  }
  return defaultGroupKey.value;
});
watch(
  () => props.time,
  (time) => {
    if (!time) return;
    const containing = timeGroups.value.find((group) =>
      group.slots.includes(time),
    );
    if (containing) selectedGroupKey.value = containing.key;
  },
  { immediate: true },
);
watch(
  () => props.date,
  () => {
    selectedGroupKey.value = "";
  },
);
function chooseGroup(key: string): void {
  selectedGroupKey.value = key;
}
function groupAllFull(slots: readonly string[]): boolean {
  return (
    slots.length > 0 && slots.every((slot) => props.timeStates[slot] === "full")
  );
}
const summary = computed(() =>
  chosen.value && props.time
    ? `${longDate(chosen.value)}, ${props.time} WIB`
    : "",
);
</script>

<template>
  <div class="dtp" :class="`dtp--${tone}`">
    <div
      :id="showDateInput ? undefined : dateId"
      class="dtp__calendar"
      :tabindex="showDateInput ? undefined : -1"
      :aria-invalid="!showDateInput && dateInvalid ? 'true' : undefined"
      :aria-describedby="
        !showDateInput && dateDescribedBy ? dateDescribedBy : undefined
      "
    >
      <label v-if="showDateInput" :for="dateId" class="dtp__label">{{
        dateLabel
      }}</label>
      <p v-else :id="`${dateId}-label`" class="dtp__label">{{ dateLabel }}</p>
      <div class="dtp__head">
        <button
          type="button"
          class="dtp__nav"
          data-picker-previous
          :aria-label="tr('dtp.previous')"
          :disabled="!canGoBack"
          @click="showMonth(-1)"
        >
          <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
            <path d="M10 3 5 8l5 5" />
          </svg>
        </button>
        <p :id="`${dateId}-month`" class="dtp__month" aria-live="polite">
          {{ monthLabel }}
        </p>
        <button
          type="button"
          class="dtp__nav"
          data-picker-next
          :aria-label="tr('dtp.next')"
          :disabled="!canGoForward"
          @click="showMonth(1)"
        >
          <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
            <path d="m6 3 5 5-5 5" />
          </svg>
        </button>
      </div>
      <table
        ref="grid"
        class="dtp__grid"
        role="grid"
        :aria-labelledby="`${dateId}-month`"
        @keydown="onKey"
      >
        <thead>
          <tr>
            <th
              v-for="name in weekdays"
              :key="name.long"
              scope="col"
              :abbr="name.long"
            >
              {{ name.short }}
            </th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="(week, index) in weeks" :key="index">
            <td
              v-for="day in week"
              :key="day.iso"
              role="gridcell"
              :aria-selected="day.iso === chosen ? 'true' : 'false'"
            >
              <button
                type="button"
                class="dtp__day"
                :class="{
                  'dtp__day--other': !day.inMonth,
                  'dtp__day--chosen': day.iso === chosen,
                  'dtp__day--full': isFullDay(day),
                }"
                :data-date="day.iso"
                :tabindex="day.iso === tabbable ? 0 : -1"
                :disabled="day.unavailable"
                :aria-label="
                  isFullDay(day) ? `${day.label}, ${tr('dtp.full')}` : day.label
                "
                :aria-current="day.iso === today ? 'date' : undefined"
                @click="choose(day.iso)"
              >
                {{ day.number }}
              </button>
            </td>
          </tr>
        </tbody>
      </table>
      <p
        v-if="hasFullInView && showDateInput"
        class="dtp__legend"
        data-picker-full-legend
      >
        <span class="dtp__legend-swatch" aria-hidden="true" />
        <span>{{ tr("dtp.full") }}</span>
      </p>
      <div
        class="dtp__foot"
        :class="{
          'dtp__foot--compact': !showDateInput,
          'dtp__foot--with-legend': !showDateInput,
        }"
      >
        <div
          v-if="!showDateInput"
          class="dtp__legends"
        >
          <p class="dtp__legend dtp__legend--inline">
            <span class="dtp__legend-dot" aria-hidden="true" />
            <span>{{ tr("dtp.today") }}</span>
          </p>
          <p
            v-if="hasFullInView"
            class="dtp__legend dtp__legend--inline"
            data-picker-full-legend
          >
            <span class="dtp__legend-swatch" aria-hidden="true" />
            <span>{{ tr("dtp.full") }}</span>
          </p>
        </div>
        <input
          v-if="showDateInput"
          :id="dateId"
          class="dtp__input"
          type="date"
          :value="date"
          :min="today"
          :max="latest"
          :aria-invalid="dateInvalid ? 'true' : undefined"
          :aria-describedby="dateDescribedBy || undefined"
          @input="typed"
        />
        <button
          type="button"
          class="dtp__today"
          data-picker-today
          @click="choose(today)"
        >
          {{ tr("dtp.today") }}
        </button>
      </div>
    </div>
    <div class="dtp__times">
      <p :id="timeLabelId" class="dtp__label">{{ timeLabel }}</p>
      <div v-if="$slots['times-top-status']" class="dtp__status-slot">
        <slot name="times-top-status" />
      </div>
      <div
        v-if="times.length && groupTimes && timeGroups.length > 1"
        class="dtp__band-tabs"
        role="group"
        :aria-label="timeLabel"
        data-picker-band-tabs
      >
        <button
          v-for="group in timeGroups"
          :key="group.key"
          type="button"
          class="dtp__band-tab"
          :class="{
            'dtp__band-tab--active': activeGroupKey === group.key,
            'dtp__band-tab--full': groupAllFull(group.slots),
            'dtp__band-tab--selected':
              Boolean(time) &&
              group.slots.includes(time) &&
              activeGroupKey !== group.key,
          }"
          :aria-pressed="activeGroupKey === group.key ? 'true' : 'false'"
          :aria-label="
            groupAllFull(group.slots)
              ? `${group.label}, ${tr('dtp.full')}`
              : Boolean(time) &&
                  group.slots.includes(time) &&
                  activeGroupKey !== group.key
                ? `${group.label}, ${time}`
                : undefined
          "
          :data-picker-tab="group.key"
          @click="chooseGroup(group.key)"
        >
          {{ group.label }}
        </button>
      </div>
      <div
        :id="timeId"
        role="radiogroup"
        tabindex="-1"
        :aria-labelledby="timeLabelId"
        :aria-invalid="timeInvalid ? 'true' : undefined"
        :aria-describedby="timeDescribedBy || undefined"
      >
        <!-- Times show whenever the page has some: opening hours do not depend on the day. -->
        <p v-if="!times.length" class="dtp__empty">
          {{ emptyText ?? tr(chosen ? "dtp.noTimes" : "dtp.pickDay") }}
        </p>
        <div
          v-else-if="groupTimes"
          class="dtp__groups"
          :class="{ 'dtp__groups--tabbed': timeGroups.length > 1 }"
          data-picker-time-groups
        >
          <div
            v-for="group in timeGroups"
            :key="group.key"
            class="dtp__group"
            :class="{
              'dtp__group--inactive':
                timeGroups.length > 1 && activeGroupKey !== group.key,
            }"
            :data-picker-group="group.key"
          >
            <p class="dtp__group-label">{{ group.label }}</p>
            <div class="dtp__slots">
              <label
                v-for="slot in group.slots"
                :key="slot"
                class="dtp__slot"
                :class="{ 'dtp__slot--full': timeStates[slot] === 'full' }"
              >
                <input
                  type="radio"
                  :name="timeId"
                  :value="slot"
                  :checked="slot === time"
                  :disabled="timeStates[slot] === 'full'"
                  @change="pickTime(slot, $event)"
                />
                <span>{{ slot }}</span>
                <span v-if="timeStates[slot]" class="dtp__state">{{
                  tr(timeStates[slot] === "full" ? "dtp.full" : "dtp.lastRoom")
                }}</span>
              </label>
            </div>
            <div
              v-if="
                $slots['selected-time-status'] &&
                time &&
                group.slots.includes(time)
              "
              class="dtp__group-status"
              data-picker-group-status
            >
              <slot name="selected-time-status" />
            </div>
          </div>
        </div>
        <div v-else class="dtp__slots">
        <label
          v-for="slot in times"
          :key="slot"
          class="dtp__slot"
          :class="{ 'dtp__slot--full': timeStates[slot] === 'full' }"
        >
          <input
            type="radio"
            :name="timeId"
            :value="slot"
            :checked="slot === time"
            :disabled="timeStates[slot] === 'full'"
            @change="pickTime(slot, $event)"
          />
          <span>{{ slot }}</span>
          <span v-if="timeStates[slot]" class="dtp__state">{{
            tr(timeStates[slot] === "full" ? "dtp.full" : "dtp.lastRoom")
          }}</span>
        </label>
        </div>
      </div>
    </div>
    <p class="dtp__summary" aria-live="polite">{{ summary }}</p>
  </div>
</template>

<style scoped>
/* Colours come from the page the picker sits on: the public site or the admin. */
.dtp--site {
  --dtp-ink: var(--ink);
  --dtp-muted: var(--text-muted);
  --dtp-line: var(--line);
  --dtp-control-border: var(--field-border);
  --dtp-paper: var(--paper);
  --dtp-accent: var(--rose);
  --dtp-on-accent: var(--panel);
  --dtp-soft: var(--rose-soft);
  --dtp-mark: var(--gold-deep);
}
.dtp--admin {
  --dtp-ink: var(--admin-ink);
  --dtp-muted: var(--admin-muted);
  --dtp-line: var(--admin-line);
  --dtp-control-border: var(--admin-line);
  --dtp-paper: transparent;
  --dtp-accent: var(--admin-action);
  --dtp-on-accent: var(--admin-on-action);
  --dtp-soft: var(--admin-selected);
  --dtp-mark: var(--admin-gold);
  padding: 0;
  border: 0;
  border-radius: 0;
}
.dtp {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 1rem;
  padding: 1rem;
  border: 1px solid var(--dtp-line);
  border-radius: 0.875rem;
  background: var(--dtp-paper);
  color: var(--dtp-ink);
}
.dtp__label {
  display: block;
  margin-bottom: 0.5rem;
  font-size: 0.8125rem;
  font-weight: 700;
  color: var(--dtp-muted);
}
.dtp__head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
}
.dtp__month {
  margin: 0;
  font-family: var(--font-display);
  font-size: 1.125rem;
}
/* The admin uses one UI font; the serif belongs to the public site. */
.dtp--admin .dtp__month {
  font-family: var(--font-body);
  font-size: 1rem;
  font-weight: 700;
}
.dtp__nav,
.dtp__day,
.dtp__today {
  cursor: pointer;
}
.dtp__nav {
  display: grid;
  place-items: center;
  width: 2.75rem;
  height: 2.75rem;
  border: 1px solid var(--dtp-control-border);
  border-radius: 0.625rem;
  background: transparent;
  color: var(--dtp-ink);
}
.dtp__nav svg {
  width: 1rem;
  height: 1rem;
  fill: none;
  stroke: currentColor;
  stroke-width: 1.6;
  stroke-linecap: round;
  stroke-linejoin: round;
}
@media (hover: hover) {
  .dtp__nav:hover:not(:disabled) {
    background: var(--dtp-soft);
  }
}
.dtp__nav:disabled {
  cursor: not-allowed;
  color: color-mix(in srgb, var(--dtp-muted) 65%, var(--dtp-paper));
  opacity: 0.72;
}
.dtp__grid {
  width: 100%;
  margin-top: 0.5rem;
  border-collapse: collapse;
  table-layout: fixed;
}
.dtp__grid th {
  padding: 0.375rem 0;
  font-size: 0.75rem;
  font-weight: 700;
  color: var(--dtp-muted);
  text-align: center;
}
.dtp__grid td {
  padding: 0.125rem;
  text-align: center;
}
.dtp__day {
  position: relative;
  width: 100%;
  max-width: 2.75rem;
  aspect-ratio: 1;
  border: 0;
  border-radius: 0.625rem;
  background: transparent;
  color: var(--dtp-ink);
  font: inherit;
  font-size: 0.9375rem;
  font-variant-numeric: tabular-nums;
}
.dtp__day--other:not(:disabled) {
  color: var(--dtp-muted);
  background: color-mix(in srgb, var(--dtp-line) 28%, transparent);
  font-weight: 400;
}
.dtp__day--other:disabled {
  color: color-mix(in srgb, var(--dtp-muted) 42%, var(--dtp-paper));
}
@media (hover: hover) {
  .dtp__day:hover:not(:disabled):not(.dtp__day--chosen) {
    background: var(--dtp-soft);
  }
}
.dtp__day:active:not(:disabled) {
  box-shadow: inset 0 0 0 2px var(--dtp-accent);
}
.dtp__day:disabled {
  cursor: not-allowed;
  color: color-mix(in srgb, var(--dtp-muted) 45%, var(--dtp-paper));
}
/* Today keeps a small mark, whether or not it is the chosen day. */
.dtp__day[aria-current="date"]::after {
  content: "";
  position: absolute;
  left: 50%;
  bottom: 0.3rem;
  width: 0.25rem;
  height: 0.25rem;
  border-radius: 50%;
  background: var(--dtp-mark);
  transform: translateX(-50%);
}
.dtp__day--chosen {
  background: var(--dtp-accent);
  color: var(--dtp-on-accent);
  font-weight: 700;
}
.dtp__day--chosen[aria-current="date"]::after {
  background: var(--dtp-on-accent);
}
/* Full day: still clickable so guests can inspect the full times or refresh. */
.dtp__day--full {
  border: 1px dashed var(--dtp-control-border);
  color: var(--dtp-muted);
  text-decoration: line-through;
  text-decoration-thickness: 1.5px;
}
.dtp__day--full.dtp__day--chosen {
  border-color: var(--dtp-accent);
  color: var(--dtp-on-accent);
}
.dtp__legend {
  display: flex;
  align-items: center;
  gap: 0.45rem;
  margin: 0.5rem 0 0;
  font-size: 0.75rem;
  color: var(--dtp-muted);
}
.dtp__legend-swatch {
  position: relative;
  display: inline-block;
  width: 1rem;
  height: 1rem;
  border: 1px dashed var(--dtp-control-border);
  border-radius: 0.25rem;
}
.dtp__legend-swatch::after {
  content: "";
  position: absolute;
  inset-inline: 0.15rem;
  top: 50%;
  height: 1.5px;
  background: var(--dtp-muted);
  transform: translateY(-50%);
}
.dtp__legends {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.35rem 0.75rem;
}
.dtp__legend-dot {
  display: inline-block;
  width: 0.375rem;
  height: 0.375rem;
  border-radius: 50%;
  background: var(--dtp-mark);
}
.dtp__legend--inline {
  margin: 0;
}
.dtp__foot {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  margin-top: 0.6rem;
}
.dtp__foot--compact {
  justify-content: flex-end;
  margin-top: 0.45rem;
}
.dtp__foot--with-legend {
  justify-content: space-between;
}
.dtp__groups {
  display: grid;
  gap: 0.65rem;
}
.dtp__band-tabs {
  display: none;
}
.dtp__band-tab {
  position: relative;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-height: 44px;
  padding: 0.45rem 0.5rem;
  border: 1px solid transparent;
  border-radius: 0.5rem;
  background: transparent;
  color: var(--dtp-muted);
  font: inherit;
  font-size: 0.875rem;
  font-weight: 700;
  cursor: pointer;
  transition:
    background-color 140ms ease,
    color 140ms ease,
    border-color 140ms ease;
}
.dtp__band-tab--active {
  border-color: var(--dtp-accent);
  background: var(--dtp-accent);
  color: var(--dtp-on-accent);
}
.dtp__band-tab--full:not(.dtp__band-tab--active) {
  border-color: var(--dtp-control-border);
  border-style: dashed;
  text-decoration: line-through;
  text-decoration-thickness: 1.2px;
}
.dtp__band-tab--selected::after {
  content: "";
  position: absolute;
  bottom: 0.35rem;
  left: 50%;
  width: 0.3rem;
  height: 0.3rem;
  border-radius: 50%;
  background: var(--dtp-accent);
  transform: translateX(-50%);
}
.dtp__band-tab:focus-visible {
  outline: 2px solid var(--dtp-accent);
  outline-offset: 2px;
}
.dtp__group {
  display: grid;
  gap: 0.4rem;
}
.dtp__group-label {
  margin: 0;
  font-size: 0.75rem;
  font-weight: 700;
  color: var(--dtp-muted);
  letter-spacing: 0.02em;
}
.dtp__status-slot {
  margin-bottom: 0.65rem;
}
.dtp__group-status {
  margin-top: 0.25rem;
  scroll-margin-bottom: 7rem;
}
.dtp__input {
  flex: 1;
  min-width: 0;
  min-height: 2.75rem;
  padding: 0.5rem 0.75rem;
  border: 1px solid var(--dtp-control-border);
  border-radius: 0.625rem;
  background: transparent;
  color: var(--dtp-ink);
  font: inherit;
}
.dtp__input[aria-invalid="true"] {
  border-color: var(--dtp-accent);
}
.dtp__today {
  min-height: 2.75rem;
  padding: 0 1rem;
  border: 1px solid var(--dtp-control-border);
  border-radius: 0.625rem;
  background: transparent;
  color: var(--dtp-ink);
  font: inherit;
  font-weight: 700;
}
@media (hover: hover) {
  .dtp__today:hover {
    background: var(--dtp-soft);
  }
}
.dtp__times {
  min-width: 0;
  scroll-margin-top: 92px;
}
.dtp__times[aria-invalid="true"] .dtp__label {
  color: var(--dtp-accent);
}
.dtp__empty {
  margin: 0;
  font-size: 0.875rem;
  color: var(--dtp-muted);
}
.dtp__slots {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(5.25rem, 1fr));
  gap: 0.5rem;
}
/* Each time is a native radio, stretched invisibly over its button so a click or tap lands on it. */
.dtp__slot {
  position: relative;
  display: grid;
  place-items: center;
  min-height: 2.75rem;
  border: 1px solid var(--dtp-control-border);
  border-radius: 0.625rem;
  font-weight: 700;
  font-variant-numeric: tabular-nums;
}
.dtp__slot input {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  margin: 0;
  opacity: 0;
  cursor: pointer;
}
@media (hover: hover) {
  .dtp__slot:hover {
    background: var(--dtp-soft);
  }
}
.dtp__state {
  font-size: 0.75rem;
  font-weight: 600;
  line-height: 1.1;
}
/* No room left: still listed so guests see it is taken, but not selectable. */
.dtp__slot--full {
  border-style: dashed;
  color: var(--dtp-muted);
}
@media (hover: hover) {
  .dtp__slot--full:hover {
    background: none;
  }
}
.dtp__slot--full input {
  cursor: not-allowed;
}
.dtp__slot:has(input:checked) {
  border-color: var(--dtp-accent);
  background: var(--dtp-accent);
  color: var(--dtp-on-accent);
}
.dtp__slot:has(input:focus-visible) {
  outline: 2px solid var(--dtp-accent);
  outline-offset: 2px;
}
.dtp__summary {
  grid-column: 1 / -1;
  min-height: 1.25rem;
  margin: 0;
  font-weight: 700;
}
@media (max-width: 719px) {
  .dtp__band-tabs {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(0, 1fr));
    gap: 0.2rem;
    margin-bottom: 0.65rem;
    padding: 0.2rem;
    border: 1px solid var(--dtp-control-border);
    border-radius: 0.6875rem;
    background: var(--surface, var(--dtp-soft));
  }
  .dtp__groups--tabbed .dtp__group-label {
    display: none;
  }
  .dtp__group--inactive {
    display: none;
  }
}
@media (max-width: 420px) {
  .dtp__band-tab {
    padding: 0.4rem 0.2rem;
    font-size: 0.76rem;
    white-space: nowrap;
  }
  .dtp--site {
    gap: 0.75rem;
    padding: 0.65rem 0.5rem;
  }
  .dtp--site .dtp__grid td {
    padding: 0;
  }
  .dtp--site .dtp__day {
    max-width: none;
    min-height: 2.75rem;
    aspect-ratio: auto;
  }
}
@media (max-width: 360px) {
  .dtp--site {
    margin-inline: -1rem;
    padding: 0.65rem 0.0625rem;
    border-radius: 0.75rem;
  }
  .dtp--site .dtp__calendar > .dtp__label,
  .dtp--site .dtp__head,
  .dtp--site .dtp__foot,
  .dtp--site .dtp__times,
  .dtp--site .dtp__summary {
    padding-inline: 0.5rem;
  }
}
@media (min-width: 720px) {
  .dtp {
    grid-template-columns: minmax(0, 1.6fr) minmax(0, 1fr);
    padding: 1.25rem;
    column-gap: 1.25rem;
  }
  /* Beside the calendar the times scroll in a column of the calendar's height. */
  .dtp__times {
    display: flex;
    flex-direction: column;
    padding-left: 1.25rem;
    border-left: 1px solid var(--dtp-line);
  }
  .dtp__slots {
    grid-template-columns: minmax(0, 1fr);
    align-content: start;
    max-height: 22rem;
    overflow-y: auto;
    padding: 0.25rem 0.25rem 2.5rem;
    scroll-padding-block: 0.25rem 2.5rem;
    /* The last visible time fades out to say the list scrolls; the bottom padding
       lets the final time scroll clear of the fade. */
    mask-image: linear-gradient(
      to bottom,
      #000 calc(100% - 2.5rem),
      transparent
    );
  }
  .dtp__groups {
    max-height: 22rem;
    overflow-y: auto;
    padding: 0.25rem 0.25rem 2.5rem;
    scroll-padding-block: 0.25rem 2.5rem;
    mask-image: linear-gradient(
      to bottom,
      #000 calc(100% - 2.5rem),
      transparent
    );
  }
  .dtp__groups .dtp__slots {
    max-height: none;
    overflow: visible;
    padding: 0;
    mask-image: none;
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
</style>
